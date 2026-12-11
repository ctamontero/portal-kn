<?php

namespace App\Domain\Ftth;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Models\FtthElement;
use App\Models\FtthNapCheck;
use App\Models\FtthPhoto;
use App\Models\FtthReport;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * 2.38 · Reporte FTTH del técnico. Desde la factibilidad, el técnico documenta una NAP existente (puertos, daños, potencia,
 * ubicación y nombre reales) o una NAP nueva. El administrador lo revisa: corrige, elige de qué fibra se conecta, aprueba
 * (se incorpora al mapa FTTH y al Dashboard FTTH) o lo rechaza con un motivo. El técnico recibe el aviso.
 */
class FtthReports
{
    /** Una NAP nueva a menos de esto de una registrada probablemente es la misma. */
    public const DUPLICATE_M = 30;

    public function __construct(
        private readonly FtthService $ftth,
        private readonly FtthNetwork $network,
        private readonly NapChecks $napChecks,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @param  array<string, mixed>  $d  kind, ftth_element_id, nap_name, latitude, longitude, accuracy, total_ports, free_ports, ports{n:state},
     *                                   splitter, damage[], damage_notes, power_dbm, power_estimate, feed_hint, notes, confirm_new, client_uuid
     */
    public function submit(User $by, array $d, ?UploadedFile $photo): FtthReport
    {
        if (! $by->hasPermission('ftth.report')) {
            throw new AccessControlException('Su usuario no puede enviar reportes FTTH.');
        }
        if (! empty($d['client_uuid']) && ($dup = FtthReport::where('client_uuid', $d['client_uuid'])->first())) {
            return $dup;   // reenvío desde la cola sin conexión
        }
        $kind = ($d['kind'] ?? '') === 'new' ? 'new' : 'update';
        $nap = null;
        if ($kind === 'update') {
            $nap = FtthElement::where('type', 'nap')->find((int) ($d['ftth_element_id'] ?? 0));
            if (! $nap) {
                throw new AccessControlException('Elija la NAP que va a reportar.');
            }
        }
        $lat = isset($d['latitude']) && is_numeric($d['latitude']) ? (float) $d['latitude'] : null;
        $lng = isset($d['longitude']) && is_numeric($d['longitude']) ? (float) $d['longitude'] : null;
        $name = trim((string) ($d['nap_name'] ?? ''));
        $total = isset($d['total_ports']) && is_numeric($d['total_ports']) ? (int) $d['total_ports'] : ($nap?->total_ports ?: null);
        if ($kind === 'new') {
            if ($name === '') {
                throw new AccessControlException('Escriba el nombre o código que tiene la caja.');
            }
            if ($lat === null || $lng === null) {
                throw new AccessControlException('Falta la ubicación GPS de la NAP.');
            }
            if (! $total || $total < 1 || $total > 64) {
                throw new AccessControlException('Indique cuántos puertos tiene la caja en total.');
            }
            if (! $photo) {
                throw new AccessControlException('Tome una foto de la caja abierta (que se vean los puertos y la etiqueta).');
            }
            if (empty($d['confirm_new'])) {
                $near = $this->ftth->nearbyNaps($lat, $lng, self::DUPLICATE_M, 3);
                if ($near->isNotEmpty()) {
                    throw new DuplicateNapException($near->map(fn ($n) => $this->ftth->napRow($n))->all());
                }
            }
        }
        // puertos: uno por uno (libre/ocupado/dañado) o solo la cantidad de libres
        $ports = [];
        foreach ((array) ($d['ports'] ?? []) as $p => $state) {
            if (is_numeric($p) && (int) $p >= 1 && (! $total || (int) $p <= $total) && array_key_exists((string) $state, FtthNapCheck::STATES)) {
                $ports[(int) $p] = (string) $state;
            }
        }
        ksort($ports);
        $free = $ports ? count(array_filter($ports, fn ($s) => $s === 'free'))
            : (isset($d['free_ports']) && is_numeric($d['free_ports']) ? max(0, (int) $d['free_ports']) : null);
        if ($free !== null && $total && $free > $total) {
            throw new AccessControlException('No puede haber más puertos libres que puertos en la caja.');
        }
        $dbm = isset($d['power_dbm']) && is_numeric($d['power_dbm']) ? round((float) $d['power_dbm'], 2) : null;
        if ($dbm !== null && ($dbm > 10 || $dbm < -50)) {
            throw new AccessControlException('La potencia medida debe estar en dBm (por ejemplo −22.5).');
        }
        $level = FtthReport::powerLevel($dbm) ?? (in_array($d['power_estimate'] ?? null, ['alta', 'buena', 'baja'], true) ? $d['power_estimate'] : null);
        $damage = array_values(array_intersect(array_keys(FtthReport::DAMAGE), (array) ($d['damage'] ?? [])));
        $clean = fn ($v, $n) => ($t = trim((string) $v)) === '' ? null : mb_substr($t, 0, $n);

        $report = DB::transaction(function () use ($by, $d, $kind, $nap, $name, $lat, $lng, $total, $ports, $free, $dbm, $level, $damage, $clean, $photo) {
            $report = FtthReport::create([
                'client_uuid' => $clean($d['client_uuid'] ?? null, 64), 'kind' => $kind, 'ftth_element_id' => $nap?->id,
                'user_id' => $by->id, 'employee_id' => $by->employee_id, 'nap_name' => $clean($name, 120),
                'latitude' => $lat, 'longitude' => $lng,
                'gps_accuracy_m' => isset($d['accuracy']) && is_numeric($d['accuracy']) ? max(0, min(65000, (int) round((float) $d['accuracy']))) : null,
                'total_ports' => $total, 'free_ports' => $free, 'ports' => $ports ?: null, 'splitter' => $clean($d['splitter'] ?? null, 20),
                'damage' => $damage ?: null, 'damage_notes' => $clean($d['damage_notes'] ?? null, 500),
                'power_dbm' => $dbm, 'power_level' => $level, 'feed_hint' => $clean($d['feed_hint'] ?? null, 190), 'notes' => $clean($d['notes'] ?? null, 1000),
            ]);
            if ($photo) {
                $report->forceFill(['photo_path' => $photo->store('ftth-reports/'.now()->format('Y-m'), 'local')])->save();
            }
            $this->audit->record('ftth.report_sent', $by, $report, null, ['kind' => $kind, 'nap' => $nap?->id ?? $name]);

            return $report;
        });
        $this->notifyReviewers($report);

        return $report;
    }

    /**
     * Aprueba e incorpora al mapa. $edit: code, name, latitude, longitude, total_ports, splitter, parent_id, notes y, para una NAP
     * existente, qué aplicar: apply[] = name, location, ports, capacity, condition, power.
     */
    public function approve(User $by, FtthReport $report, array $edit): FtthElement
    {
        $this->assertReviewer($by, $report);
        $note = 'Reporte FTTH n.º '.$report->id.' de '.$report->reporterName();

        return DB::transaction(function () use ($by, $report, $edit, $note) {
            $lat = isset($edit['latitude']) && is_numeric($edit['latitude']) ? (float) $edit['latitude'] : $report->latitude;
            $lng = isset($edit['longitude']) && is_numeric($edit['longitude']) ? (float) $edit['longitude'] : $report->longitude;
            $parent = ! empty($edit['parent_id']) ? FtthElement::find((int) $edit['parent_id']) : null;
            $apply = $report->kind === 'new' ? ['name', 'location', 'ports', 'capacity', 'condition', 'power'] : (array) ($edit['apply'] ?? []);
            $diff = [];

            if ($report->kind === 'new') {
                $nap = $this->network->register($by, [
                    'type' => 'nap', 'code' => trim((string) ($edit['code'] ?? $report->nap_name)) ?: $report->nap_name,
                    'name' => trim((string) ($edit['name'] ?? '')) ?: null, 'status' => 'active',
                    'latitude' => $lat, 'longitude' => $lng, 'accuracy' => $report->gps_accuracy_m, 'captured_with' => 'gps',
                    'total_ports' => (int) ($edit['total_ports'] ?? $report->total_ports), 'splitter' => ($edit['splitter'] ?? $report->splitter) ?: null,
                    'parent_id' => $parent?->id, 'notes' => trim($note.($report->notes ? ' · '.$report->notes : '')),
                ]);
            } else {
                $nap = $report->element()->lockForUpdate()->firstOrFail();
                $changes = [];
                if (in_array('name', $apply, true)) {
                    $changes['code'] = trim((string) ($edit['code'] ?? $report->nap_name)) ?: $nap->code;
                    if (array_key_exists('name', $edit)) {
                        $changes['name'] = trim((string) $edit['name']) ?: null;
                    }
                }
                if (in_array('capacity', $apply, true)) {
                    $changes['total_ports'] = (int) ($edit['total_ports'] ?? $report->total_ports ?? $nap->total_ports);
                    $changes['splitter'] = ($edit['splitter'] ?? $report->splitter) ?: $nap->splitter;
                }
                if ($parent) {
                    $changes['parent_id'] = $parent->id;
                }
                if ($changes) {
                    $nap = $this->network->updateProps($by, $nap, $changes);
                }
                if (in_array('location', $apply, true) && $lat !== null && $lng !== null) {
                    $nap = $this->network->move($by, $nap, $lat, $lng);
                }
            }
            if (in_array('ports', $apply, true) && $report->ports) {
                $diff = $this->napChecks->applyPorts($by, $nap->fresh(), $report->ports, $note);
            }
            $extra = ['checked_at' => now(), 'checked_by' => $report->user_id];
            if (in_array('condition', $apply, true)) {
                $extra += ['condition' => $report->isDamaged() ? 'damaged' : 'good',
                    'condition_notes' => $report->isDamaged() ? trim($report->damageLabel().($report->damage_notes ? ' · '.$report->damage_notes : '')) : null];
            }
            if (in_array('power', $apply, true) && $report->power_level) {
                $extra += ['power_dbm' => $report->power_dbm, 'power_level' => $report->power_level, 'power_at' => $report->created_at];
            }
            $nap->forceFill($extra)->save();
            if ($report->photo_path && Storage::disk('local')->exists($report->photo_path)) {
                $copy = 'ftth/'.$nap->id.'/reporte-'.$report->id.'.'.pathinfo($report->photo_path, PATHINFO_EXTENSION);
                Storage::disk('local')->copy($report->photo_path, $copy);
                FtthPhoto::create(['ftth_element_id' => $nap->id, 'path' => $copy, 'caption' => mb_substr($note, 0, 190),
                    'latitude' => $report->latitude, 'longitude' => $report->longitude, 'user_id' => $report->user_id]);
            }
            $reviewNote = trim((string) ($edit['review_note'] ?? ''));
            if ($diff) {
                $reviewNote = trim($reviewNote.' · '.count($diff).' puerto(s) con cliente registrado que el técnico vio libres o dañados: revíselos en la NAP.', ' ·');
            }
            $report->forceFill(['status' => 'approved', 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'result_element_id' => $nap->id,
                'review_note' => $reviewNote !== '' ? mb_substr($reviewNote, 0, 500) : null])->save();
            $this->audit->record('ftth.report_approved', $by, $report, null, ['element' => $nap->id, 'apply' => $apply]);
            $this->notifyReporter($report, true);

            return $nap->fresh();
        });
    }

    public function reject(User $by, FtthReport $report, string $reason): void
    {
        $this->assertReviewer($by, $report);
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new AccessControlException('Escriba el motivo del rechazo (al menos 5 caracteres).');
        }
        $report->forceFill(['status' => 'rejected', 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'review_note' => mb_substr($reason, 0, 500)])->save();
        $this->audit->record('ftth.report_rejected', $by, $report, null, ['reason' => $reason]);
        $this->notifyReporter($report, false);
    }

    private function assertReviewer(User $by, FtthReport $report): void
    {
        if (! $by->hasPermission('ftth.reports')) {
            throw new AccessControlException('Solo el administrador o un superusuario revisan los reportes FTTH.');
        }
        if ($report->status !== 'pending') {
            throw new AccessControlException('Este reporte ya fue revisado.');
        }
    }

    private function notifyReviewers(FtthReport $report): void
    {
        try {
            $push = app(\App\Integration\Push\PushNotifier::class);
            if (! $push->enabled()) {
                return;
            }
            User::where('is_active', true)->get()->filter(fn (User $u) => $u->hasPermission('ftth.reports') && $u->id !== $report->user_id)
                ->each(fn (User $u) => $push->toUser($u->id, '📡 Reporte FTTH', $report->reporterName().': '
                    .(FtthReport::KINDS[$report->kind] ?? '').' '.($report->nap_name ?: $report->element?->label()), ['type' => 'ftth_report'], 'avisos'));
        } catch (\Throwable $e) {
            Log::warning('Portal KN reporte FTTH: '.$e->getMessage());
        }
    }

    private function notifyReporter(FtthReport $report, bool $approved): void
    {
        try {
            if ($report->user_id) {
                app(\App\Integration\Push\PushNotifier::class)->toUser($report->user_id, $approved ? '✔ Reporte FTTH aprobado' : '✖ Reporte FTTH rechazado',
                    ($report->nap_name ?: $report->element?->label()).($approved ? ': ya está en el mapa.' : ': '.$report->review_note),
                    ['type' => 'ftth_report'], 'avisos');
            }
        } catch (\Throwable $e) {
            Log::warning('Portal KN reporte FTTH: '.$e->getMessage());
        }
    }
}
