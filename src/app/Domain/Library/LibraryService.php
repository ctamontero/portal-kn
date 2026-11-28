<?php

namespace App\Domain\Library;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Integration\Push\PushNotifier;
use App\Models\LibraryAcknowledgment;
use App\Models\LibraryDocument;
use App\Models\LibraryVersion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** 2.11 · Biblioteca: publicar documentos, nuevas versiones, archivar y constancia de lectura. */
class LibraryService
{
    public const MAX_MB = 25;

    public function __construct(private readonly AuditLogger $audit, private readonly PushNotifier $push)
    {
    }

    /**
     * @param  array<string, mixed>  $data  title, code, category, description, audience, roles[], requires_ack
     */
    public function save(User $by, array $data, ?LibraryDocument $doc = null, ?UploadedFile $file = null, ?string $notes = null): LibraryDocument
    {
        $code = isset($data['code']) && trim((string) $data['code']) !== '' ? mb_strtoupper(trim((string) $data['code'])) : null;
        if ($code && LibraryDocument::where('code', $code)->when($doc, fn ($q) => $q->whereKeyNot($doc->id))->exists()) {
            throw new AccessControlException("Ya existe un documento con el código {$code}.");
        }
        $audience = ($data['audience'] ?? 'all') === 'roles' ? 'roles' : 'all';
        $roles = $audience === 'roles' ? array_values(array_unique(array_filter((array) ($data['roles'] ?? [])))) : null;
        if ($audience === 'roles' && ! $roles) {
            throw new AccessControlException('Elija al menos un rol que pueda ver el documento.');
        }
        if (! $doc && ! $file) {
            throw new AccessControlException('Suba el archivo del documento.');
        }

        $doc = DB::transaction(function () use ($by, $data, $doc, $code, $audience, $roles) {
            $before = $doc?->only(['title', 'code', 'category', 'audience', 'roles', 'requires_ack']);
            $doc ??= new LibraryDocument(['created_by' => $by->id, 'status' => 'missing_file', 'version' => 0]);
            $doc->fill([
                'title' => trim((string) $data['title']), 'code' => $code, 'category' => trim((string) $data['category']),
                'description' => isset($data['description']) ? trim((string) $data['description']) ?: null : null,
                'audience' => $audience, 'roles' => $roles, 'requires_ack' => (bool) ($data['requires_ack'] ?? false), 'updated_by' => $by->id,
            ])->save();
            $this->audit->record($before ? 'library.updated' : 'library.created', $by, $doc, $before,
                $doc->only(['title', 'code', 'category', 'audience', 'roles', 'requires_ack']));

            return $doc;
        });

        return $file ? $this->upload($by, $doc, $file, $notes) : $doc;
    }

    /** Sube una versión nueva (la anterior queda en el historial). Quien debía aceptarla, la acepta otra vez. */
    public function upload(User $by, LibraryDocument $doc, UploadedFile $file, ?string $notes = null): LibraryDocument
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, LibraryDocument::EXTENSIONS, true)) {
            throw new AccessControlException('Tipo de archivo no permitido: use PDF, Word, Excel, PowerPoint o imagen.');
        }
        if ($file->getSize() > self::MAX_MB * 1048576) {
            throw new AccessControlException('El archivo pasa de '.self::MAX_MB.' MB.');
        }
        $sha = hash_file('sha256', $file->getRealPath());
        if ($doc->sha256 === $sha) {
            throw new AccessControlException('Ese archivo es igual a la versión actual.');
        }

        return DB::transaction(function () use ($by, $doc, $file, $notes, $ext, $sha) {
            $doc = LibraryDocument::whereKey($doc->id)->lockForUpdate()->firstOrFail();
            $version = $doc->version + 1;
            $path = Storage::disk('local')->putFileAs('library/'.$doc->id, $file, 'v'.$version.'-'.substr($sha, 0, 10).'.'.$ext);
            $name = mb_substr(preg_replace('/[^\pL\pN ._()-]+/u', '_', $file->getClientOriginalName()), 0, 190);
            LibraryVersion::create(['library_document_id' => $doc->id, 'version' => $version, 'file_path' => $path, 'file_name' => $name,
                'mime' => $file->getMimeType(), 'size' => $file->getSize(), 'sha256' => $sha, 'notes' => $notes ? mb_substr($notes, 0, 500) : null,
                'uploaded_by' => $by->id]);
            $doc->forceFill(['version' => $version, 'file_path' => $path, 'file_name' => $name, 'mime' => $file->getMimeType(),
                'size' => $file->getSize(), 'sha256' => $sha, 'status' => 'active', 'published_at' => now(), 'updated_by' => $by->id])->save();
            $this->audit->record('library.version_uploaded', $by, $doc, null, ['version' => $version, 'sha256' => $sha, 'file' => $name]);
            if ($doc->requires_ack) {
                DB::afterCommit(fn () => $this->notify($doc));
            }

            return $doc;
        });
    }

    public function archive(User $by, LibraryDocument $doc, bool $archived): void
    {
        $to = $archived ? 'archived' : ($doc->file_path ? 'active' : 'missing_file');
        $before = $doc->status;
        $doc->forceFill(['status' => $to, 'updated_by' => $by->id])->save();
        $this->audit->record('library.status_changed', $by, $doc, ['status' => $before], ['status' => $to]);
    }

    public function acknowledge(User $user, LibraryDocument $doc, string $channel = 'web', ?string $ip = null): LibraryAcknowledgment
    {
        if (! $doc->isFor($user) || $doc->status !== 'active' || ! $doc->version) {
            throw new AccessControlException('Ese documento no está disponible.');
        }

        return LibraryAcknowledgment::firstOrCreate(
            ['library_document_id' => $doc->id, 'version' => $doc->version, 'user_id' => $user->id],
            ['channel' => $channel, 'ip' => $ip, 'acknowledged_at' => now()],
        );
    }

    /** Documentos publicados que el usuario aún debe leer y aceptar. */
    public function pendingFor(User $user): int
    {
        return LibraryDocument::query()->where('status', 'active')->where('requires_ack', true)
            ->where(function ($q) use ($user) {
                $q->where('audience', 'all');
                foreach ($user->roles->pluck('slug') as $slug) {
                    $q->orWhereJsonContains('roles', $slug);
                }
            })
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('library_acknowledgments as a')
                ->whereColumn('a.library_document_id', 'library_documents.id')->whereColumn('a.version', 'library_documents.version')
                ->where('a.user_id', $user->id))
            ->count();
    }

    /**
     * Quiénes deben aceptarlo y si ya lo hicieron (versión actual).
     *
     * @return array<int, array{user: User, ack: ?LibraryAcknowledgment}>
     */
    public function report(LibraryDocument $doc): array
    {
        $acks = $doc->acknowledgments()->where('version', $doc->version)->get()->keyBy('user_id');

        return $this->audienceUsers($doc)->map(fn (User $u) => ['user' => $u, 'ack' => $acks->get($u->id)])
            ->sortBy(fn ($r) => [$r['ack'] ? 1 : 0, $r['user']->label()])->values()->all();
    }

    /** @return \Illuminate\Support\Collection<int, User> */
    public function audienceUsers(LibraryDocument $doc): \Illuminate\Support\Collection
    {
        return User::with('roles')->where('is_active', true)->get()
            ->filter(fn (User $u) => $doc->audience !== 'roles' || $u->roles->pluck('slug')->intersect($doc->roles ?? [])->isNotEmpty())
            ->values();
    }

    private function notify(LibraryDocument $doc): void
    {
        foreach ($this->audienceUsers($doc) as $u) {
            try {
                $this->push->toUser($u->id, '📄 Documento para leer', $doc->title.' (versión '.$doc->version.')', ['type' => 'library', 'document_id' => (string) $doc->id], 'avisos');
            } catch (\Throwable) {
                // un aviso fallido no impide publicar
            }
        }
    }
}
