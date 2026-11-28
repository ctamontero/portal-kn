<?php

namespace App\Domain\SelfService;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Integration\Push\PushNotifier;
use App\Models\IncidentEvent;
use App\Models\IncidentFile;
use App\Models\IncidentReport;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Reportes de incidentes (2.6): avería, accidente, situación personal o general,
 * con fotos, videos y documentos. Los accidentes avisan de inmediato a gerencia.
 */
class IncidentService
{
    public const PHOTO = ['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif'];

    public const VIDEO = ['mp4', 'm4v', '3gp', 'mov', 'webm', 'mkv'];

    public const DOCUMENT = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'odt', 'ods', 'txt', 'csv'];

    public function __construct(private readonly AuditLogger $audit, private readonly PushNotifier $push)
    {
    }

    /** Reglas de validación para los archivos (la API y la web usan las mismas). */
    public static function fileRules(): array
    {
        $maxKb = max((int) config('portalkn.incidents.max_video_kb'), (int) config('portalkn.incidents.max_photo_kb'), (int) config('portalkn.incidents.max_document_kb'));

        return [
            'files' => ['nullable', 'array', 'max:'.(int) config('portalkn.incidents.max_files', 10)],
            'files.*' => ['file', 'max:'.$maxKb, 'mimes:'.implode(',', array_merge(self::PHOTO, self::VIDEO, self::DOCUMENT))],
        ];
    }

    public function report(User $user, array $data, array $files = [], ?array $gps = null): IncidentReport
    {
        $this->checkFiles($files);
        $occurred = isset($data['occurred_at']) ? Carbon::parse($data['occurred_at'])->setTimezone(config('app.timezone')) : now();
        if ($occurred->gt(now()->addMinutes(10))) {
            throw new AccessControlException('La fecha del incidente no puede ser futura.');
        }
        $stored = [];
        try {
            $report = DB::transaction(function () use ($user, $data, $files, $gps, $occurred, &$stored) {
                $report = IncidentReport::create([
                    'user_id' => $user->id, 'employee_id' => $user->employee_id, 'type' => $data['type'],
                    'title' => mb_substr(trim($data['title']), 0, 150), 'description' => trim($data['description']),
                    'occurred_at' => $occurred, 'status' => 'open',
                    'latitude' => $gps['lat'] ?? null, 'longitude' => $gps['lng'] ?? null, 'gps_accuracy' => $gps['acc'] ?? null,
                ]);
                $names = $this->store($user, $report, $files, $stored);
                $this->event($report, $user, 'created', null, 'open', null, $names ? ['files' => $names] : null);
                $this->audit->record('incident.reported', $user, $report, null, ['type' => $report->type, 'files' => count($names)]);

                return $report;
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }
        if ($report->type === 'accidente') {
            $this->notifyManagers($report);
        }

        return $report;
    }

    /** Comentario (y archivos) del que reportó o de quien lo atiende. */
    public function comment(User $user, IncidentReport $report, ?string $comment, array $files = []): void
    {
        if (! $report->canBeSeenBy($user)) {
            throw new AccessControlException('No tiene acceso a este reporte.');
        }
        if ($report->isClosed()) {
            throw new AccessControlException('El reporte está cerrado.');
        }
        $comment = trim((string) $comment);
        if ($comment === '' && ! $files) {
            throw new AccessControlException('Escriba un comentario o adjunte un archivo.');
        }
        $this->checkFiles($files);
        $stored = [];
        try {
            DB::transaction(function () use ($user, $report, $comment, $files, &$stored) {
                $names = $this->store($user, $report, $files, $stored);
                $this->event($report, $user, $comment !== '' ? 'comment' : 'files_added', null, null, $comment ?: null, $names ? ['files' => $names] : null);
                $report->touch();
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }
        if ($report->user_id !== $user->id) {
            $this->safePush($report->user_id, 'Respuesta a su reporte', $report->code().' · '.$report->title, $report);
        }
    }

    public function setStatus(User $user, IncidentReport $report, string $status, ?string $note): void
    {
        if (! $report->canBeManagedBy($user)) {
            throw new AccessControlException('No puede atender este tipo de reporte.');
        }
        if (! array_key_exists($status, IncidentReport::STATUSES) || $status === $report->status) {
            throw new AccessControlException('Estado no válido.');
        }
        if ($status === 'closed' && mb_strlen(trim((string) $note)) < 5) {
            throw new AccessControlException('Escriba qué se hizo para cerrar el reporte.');
        }
        DB::transaction(function () use ($user, $report, $status, $note) {
            $from = $report->status;
            $report->update(['status' => $status] + ($status === 'closed'
                ? ['closed_by' => $user->id, 'closed_at' => now()] : ['closed_by' => null, 'closed_at' => null]));
            $this->event($report, $user, 'status_changed', $from, $status, $note ? trim($note) : null);
            $this->audit->record('incident.status_changed', $user, $report, ['status' => $from], ['status' => $status], $note);
        });
        if ($report->user_id !== $user->id) {
            $this->safePush($report->user_id, 'Reporte '.mb_strtolower($report->statusLabel()), $report->code().' · '.$report->title, $report);
        }
    }

    /* ------------------------------------------------------------------ apoyo */

    public static function kindOf(UploadedFile $file): ?string
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: (string) $file->guessExtension());
        $mime = (string) $file->getMimeType();

        return match (true) {
            str_starts_with($mime, 'image/') && in_array($ext, self::PHOTO, true) => 'photo',
            str_starts_with($mime, 'video/') && in_array($ext, self::VIDEO, true) => 'video',
            in_array($ext, self::DOCUMENT, true) && ! str_starts_with($mime, 'image/') && ! str_starts_with($mime, 'video/') => 'document',
            default => null,
        };
    }

    private function checkFiles(array $files): void
    {
        if (count($files) > (int) config('portalkn.incidents.max_files', 10)) {
            throw new AccessControlException('Máximo '.config('portalkn.incidents.max_files', 10).' archivos por envío.');
        }
        foreach ($files as $file) {
            $kind = self::kindOf($file);
            if (! $kind) {
                throw new AccessControlException('Tipo de archivo no permitido: '.$file->getClientOriginalName());
            }
            $limitKb = (int) config('portalkn.incidents.max_'.$kind.'_kb');
            if ($file->getSize() > $limitKb * 1024) {
                throw new AccessControlException($file->getClientOriginalName().' pasa del límite de '.round($limitKb / 1024).' MB.');
            }
        }
    }

    /** @param  array<int, string>  $stored  rutas guardadas (para limpiar si falla la transacción) */
    private function store(User $user, IncidentReport $report, array $files, array &$stored): array
    {
        $names = [];
        foreach ($files as $file) {
            $path = $file->store('incidents/'.$report->id, 'local');
            if (! $path) {
                throw new \RuntimeException('No se pudo guardar el archivo.');
            }
            $stored[] = $path;
            $name = mb_substr($file->getClientOriginalName() ?: 'archivo', 0, 190);
            IncidentFile::create([
                'incident_report_id' => $report->id, 'user_id' => $user->id, 'kind' => self::kindOf($file),
                'path' => $path, 'original_name' => $name, 'mime' => (string) $file->getMimeType(),
                'size' => (int) $file->getSize(), 'sha256' => hash_file('sha256', Storage::disk('local')->path($path)),
            ]);
            $names[] = $name;
        }

        return $names;
    }

    private function event(IncidentReport $report, ?User $user, string $type, ?string $from, ?string $to, ?string $comment = null, ?array $details = null): void
    {
        IncidentEvent::create([
            'incident_report_id' => $report->id, 'user_id' => $user?->id, 'type' => $type,
            'from_status' => $from, 'to_status' => $to, 'comment' => $comment, 'details' => $details,
        ]);
    }

    private function notifyManagers(IncidentReport $report): void
    {
        $who = $report->employee?->fullName() ?? $report->user?->label();
        User::where('is_active', true)->get()
            ->filter(fn (User $u) => $u->id !== $report->user_id && $u->hasPermission('incidents.view_sensitive'))
            ->each(fn (User $u) => $this->safePush($u->id, '⚠️ Accidente reportado', trim($who.' · '.$report->title), $report));
    }

    private function safePush(int $userId, string $title, string $body, IncidentReport $report): void
    {
        try {
            $this->push->toUser($userId, $title, $body, ['type' => 'incident', 'incident_id' => (string) $report->id], 'avisos');
        } catch (\Throwable) {
            // un aviso fallido nunca impide guardar el reporte
        }
    }
}
