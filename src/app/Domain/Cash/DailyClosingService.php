<?php

namespace App\Domain\Cash;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Models\DailyClosing;
use App\Models\DailyClosingEvent;
use App\Models\FuelLoad;
use App\Models\IncidentReport;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 2.14 · Cierre diario de caja (reemplaza al del portal anterior desde el 26/11/2026).
 * Secretaría, encargado/a y gerencia (closing.manage) guardan el borrador y cierran el turno; solo un superusuario
 * reabre (con motivo). Los totales se calculan aquí, nunca se toman del formulario. Las órdenes del día se toman de
 * la operación real mientras el turno está abierto y quedan fijas al cerrarlo. El SICF-RD trae los turnos cerrados.
 */
class DailyClosingService
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /** Lo que se muestra para un día: el guardado, o uno nuevo con las órdenes del día. */
    public function forDate(Carbon $date): DailyClosing
    {
        $closing = DailyClosing::where('report_date', $date->toDateString())->first();
        if (! $closing) {
            $closing = new DailyClosing(['report_date' => $date->toDateString(), 'status' => 'draft', 'version' => 0]
                + self::metrics($date) + self::fleet($date) + self::incidents($date) + self::pending($date) + array_fill_keys(DailyClosing::MONEY, 0));

            return self::totals($closing);
        }
        if (! $closing->isClosed()) {
            // en borrador, las órdenes, el combustible y los incidentes se refrescan
            $closing->fill(self::metrics($date) + self::fleet($date) + self::incidents($date) + self::pending($date));
            self::totals($closing);
        }

        return $closing;
    }

    /** @param  array{transfer_income?: mixed, cash_income?: mixed, office_expenses?: mixed, petty_cash_expenses?: mixed, notes?: ?string}  $data */
    public function save(User $by, Carbon $date, array $data, bool $close): DailyClosing
    {
        $this->need($by);
        if ($date->isAfter(today())) {
            throw new AccessControlException('No se puede cerrar un día que aún no llega.');
        }

        return DB::transaction(function () use ($by, $date, $data, $close) {
            $closing = DailyClosing::where('report_date', $date->toDateString())->lockForUpdate()->first();
            if ($closing?->isClosed()) {
                throw new AccessControlException('Este turno está cerrado. Solo un superusuario puede reabrirlo antes de modificarlo.');
            }
            $before = $closing?->only(array_merge(DailyClosing::MONEY, ['notes', 'status']));
            $money = [];
            foreach (['transfer_income', 'cash_income', 'office_expenses', 'petty_cash_expenses'] as $f) {
                $money[$f] = round((float) ($data[$f] ?? 0), 2);
            }
            $closing ??= new DailyClosing(['report_date' => $date->toDateString(), 'created_by' => $by->id, 'version' => 0]);
            $closing->fill($money + self::metrics($date) + self::fleet($date) + self::incidents($date) + self::pending($date));
            self::totals($closing);
            $closing->fill(['notes' => trim((string) ($data['notes'] ?? '')) ?: null, 'updated_by' => $by->id,
                'office_expenses_note' => trim((string) ($data['office_expenses_note'] ?? '')) ?: null,
                'petty_cash_note' => trim((string) ($data['petty_cash_note'] ?? '')) ?: null,
                'status' => $close ? 'closed' : 'draft']);
            // 2.19 · cada gasto con monto lleva su justificación: el SICF la usa como descripción al contabilizarlo
            if ($close) {
                foreach (['office_expenses' => ['office_expenses_note', 'caja general'], 'petty_cash_expenses' => ['petty_cash_note', 'caja chica']] as $f => [$note, $label]) {
                    if ((float) $closing->{$f} > 0 && mb_strlen((string) $closing->{$note}) < 5) {
                        throw new AccessControlException("Escriba la justificación de los gastos de {$label} antes de cerrar el turno.");
                    }
                }
            }
            if ($close) {
                $closing->fill(['closed_by' => $by->id, 'closed_at' => now(), 'version' => $closing->version + 1]);
            }
            $closing->save();
            $this->event($closing, $by, $close ? 'closed' : 'saved', $close ? 'Turno terminado y cerrado (versión '.$closing->version.').' : 'Borrador guardado.');
            $this->audit->record($close ? 'cash.closing_closed' : 'cash.closing_saved', $by, $closing, $before,
                $closing->only(array_merge(DailyClosing::MONEY, ['notes', 'status', 'version'])));

            return $closing;
        });
    }

    public function reopen(User $by, Carbon $date, string $reason): DailyClosing
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new AccessControlException('Escriba el motivo para reabrir el turno.');
        }

        return DB::transaction(function () use ($by, $date, $reason) {
            $closing = DailyClosing::where('report_date', $date->toDateString())->lockForUpdate()->first();
            if (! $closing) {
                throw new AccessControlException('No existe un cierre guardado para esa fecha.');
            }
            if (! $closing->isClosed()) {
                throw new AccessControlException('El turno ya está abierto para edición.');
            }
            if (! $closing->canBeReopenedBy($by)) {
                throw new AccessControlException('Solo quien cerró el turno puede reabrirlo, el mismo día y antes de las 7:00 p. m.; después, solo un superusuario.');
            }
            $was = $closing->status;
            $closing->update(['status' => 'draft', 'reopened_by' => $by->id, 'reopened_at' => now(), 'updated_by' => $by->id,
                'approved_by' => null, 'approved_at' => null, 'approval_note' => null]);
            $this->event($closing, $by, 'reopened', mb_substr($reason, 0, 500));
            $this->audit->record('cash.closing_reopened', $by, $closing, ['status' => $was], ['status' => 'draft'], $reason);

            return $closing;
        });
    }

    /**
     * 2.19 · Aprobación del cierre por un gerente, encargado o superusuario: queda como «revisado por» en el reporte y desde
     * ese momento el SICF puede traerlo. Quien hizo el cuadre no lo aprueba, salvo un superusuario (queda anotado).
     */
    public function approve(User $by, Carbon $date, ?string $note): DailyClosing
    {
        return DB::transaction(function () use ($by, $date, $note) {
            $closing = DailyClosing::where('report_date', $date->toDateString())->lockForUpdate()->first();
            if (! $closing || $closing->status !== 'closed') {
                throw new AccessControlException($closing?->isApproved() ? 'Este cierre ya está aprobado.' : 'Solo se aprueba un turno cerrado.');
            }
            if (! $closing->canBeApprovedBy($by)) {
                throw new AccessControlException($by->hasPermission('closing.approve')
                    ? 'Quien hizo el cuadre no puede aprobarlo; debe hacerlo otro gerente, encargado o un superusuario.'
                    : 'No tiene permiso para aprobar cierres.');
            }
            $own = (int) $closing->closed_by === (int) $by->id;
            $note = trim((string) $note) ?: null;
            $closing->update(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now(), 'approval_note' => $note ? mb_substr($note, 0, 500) : null]);
            $this->event($closing, $by, 'approved', trim(($own ? 'Aprobado por el mismo superusuario que lo cerró. ' : '').($note ?? '')) ?: null);
            $this->audit->record('cash.closing_approved', $by, $closing, ['status' => 'closed'], ['status' => 'approved'], $own ? 'Autoaprobación de superusuario' : $note);

            return $closing;
        });
    }

    /**
     * 2.20 · Quien revisa devuelve el cierre a quien hizo el cuadre con lo que debe justificar. No se cambian montos:
     * el cierre queda bloqueado hasta que responda y lo reenvíe. Le sale un aviso en el portal y en la app.
     */
    public function returnToCloser(User $by, Carbon $date, string $reason): DailyClosing
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 10) {
            throw new AccessControlException('Escriba qué debe justificar quien hizo el cuadre (al menos 10 caracteres).');
        }
        $closing = DB::transaction(function () use ($by, $date, $reason) {
            $closing = DailyClosing::where('report_date', $date->toDateString())->lockForUpdate()->first();
            if (! $closing || $closing->status !== 'closed') {
                throw new AccessControlException('Solo se devuelve un turno cerrado y pendiente de aprobación.');
            }
            if (! $closing->canBeReturnedBy($by)) {
                throw new AccessControlException('Quien hizo el cuadre no puede devolvérselo a sí mismo.');
            }
            $closing->update(['status' => 'returned', 'returned_by' => $by->id, 'returned_at' => now(), 'return_reason' => mb_substr($reason, 0, 2000),
                'return_response' => null, 'responded_at' => null, 'return_seen_at' => null]);
            $this->event($closing, $by, 'returned', mb_substr($reason, 0, 500));
            $this->audit->record('cash.closing_returned', $by, $closing, ['status' => 'closed'], ['status' => 'returned'], $reason);

            return $closing;
        });
        if ($closing->closed_by) {
            try {
                app(\App\Integration\Push\PushNotifier::class)->toUser((int) $closing->closed_by, 'Cierre devuelto: '.$date->format('d/m/Y'),
                    DailyClosing::fullName($by).' pide una justificación: '.mb_substr($reason, 0, 120), ['type' => 'closing_returned', 'date' => $date->toDateString()]);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $closing;
    }

    /** 2.20 · Quien hizo el cuadre responde y reenvía; vuelve a quedar «por aprobar» (sin cambiar montos ni versión). */
    public function resend(User $by, Carbon $date, string $response): DailyClosing
    {
        $response = trim($response);
        if (mb_strlen($response) < 10) {
            throw new AccessControlException('Escriba la justificación que le pidieron (al menos 10 caracteres).');
        }

        return DB::transaction(function () use ($by, $date, $response) {
            $closing = DailyClosing::where('report_date', $date->toDateString())->lockForUpdate()->first();
            if (! $closing || ! $closing->canBeResentBy($by)) {
                throw new AccessControlException('Solo quien hizo el cuadre reenvía un cierre devuelto.');
            }
            $closing->update(['status' => 'closed', 'return_response' => mb_substr($response, 0, 2000), 'responded_at' => now(),
                'return_seen_at' => $closing->return_seen_at ?? now()]);
            $this->event($closing, $by, 'resent', mb_substr($response, 0, 500));
            $this->audit->record('cash.closing_resent', $by, $closing, ['status' => 'returned'], ['status' => 'closed'], $response);

            return $closing;
        });
    }

    /** 2.20 · Cierres devueltos que esperan la justificación de este usuario (para el aviso emergente). */
    public static function returnedFor(User $user)
    {
        return DailyClosing::with('returner')->where('status', 'returned')->where('closed_by', $user->id)->orderBy('report_date')->get();
    }

    /** El SICF confirma que tiene la versión indicada (API firmada). */
    public function markSynced(DailyClosing $closing, string $reference, int $version): void
    {
        DB::transaction(function () use ($closing, $reference, $version) {
            $closing->update(['sicf_reference' => mb_substr($reference, 0, 60), 'sicf_version' => $version, 'sicf_synced_at' => now()]);
            $this->event($closing, null, 'sicf', $reference);
            $this->audit->record('cash.closing_sicf', null, $closing, null, ['sicf_reference' => $reference, 'sicf_version' => $version]);
        });
    }

    /** Órdenes del día (definiciones del portal anterior). */
    public static function metrics(Carbon $date): array
    {
        $start = $date->copy()->startOfDay();
        $next = $start->copy()->addDay();
        $active = WorkOrder::OPEN;

        return [
            'tickets_opened' => WorkOrder::whereBetween('created_at', [$start, $next->copy()->subSecond()])->whereIn('status', $active)->count(),
            'tickets_closed' => WorkOrder::whereBetween('completed_at', [$start, $next->copy()->subSecond()])->count(),
            'tickets_pending' => WorkOrder::where('created_at', '<', $next)->whereIn('status', $active)->count(),
            'tickets_total' => WorkOrder::whereBetween('created_at', [$start, $next->copy()->subSecond()])->count(),
        ];
    }

    /** 2.18 · Ingresos menos gastos (oficina, caja chica y combustible de la flotilla); nunca del formulario. */
    public static function totals(DailyClosing $c): DailyClosing
    {
        $c->gross_income = round((float) $c->transfer_income + (float) $c->cash_income, 2);
        $c->total_expenses = round((float) $c->office_expenses + (float) $c->petty_cash_expenses + (float) $c->fuel_expenses, 2);
        $c->balance = round((float) $c->gross_income - (float) $c->total_expenses, 2);

        return $c;
    }

    /**
     * 2.18 · Combustible del día de todos los vehículos de la flotilla (operaciones o asignados a una persona), menos los
     * rechazados y los eliminados. Los pendientes de aprobación cuentan y se marcan.
     */
    public static function fleet(Carbon $date): array
    {
        $start = $date->copy()->startOfDay();
        $loads = FuelLoad::with(['vehicle', 'employee', 'user'])->whereBetween('loaded_at', [$start, $start->copy()->endOfDay()])
            ->where('status', '!=', 'rejected')->orderBy('loaded_at')->get();
        $detail = $loads->map(fn (FuelLoad $f) => [
            'id' => $f->id, 'key' => 'combustible-'.$f->id, 'time' => $f->loaded_at->format('H:i'),
            'vehicle' => trim(($f->vehicle?->code ?? '').' '.($f->vehicle?->plate ? '· '.$f->vehicle->plate : '')),
            'by' => $f->employee?->fullName() ?? $f->user?->label() ?? '—', 'gallons' => (string) $f->gallons, 'amount' => (string) $f->amount,
            'payment' => $f->paymentLabel(), 'station' => (string) $f->station, 'status' => $f->statusLabel(),
        ])->values()->all();

        return ['fuel_expenses' => round((float) $loads->sum(fn ($f) => (float) $f->amount), 2), 'fuel_detail' => $detail];
    }

    /**
     * 2.20.1 · Tickets de DomISP que siguen pendientes al cierre (vencidos, sin asignar o en curso): número de ticket,
     * cliente y el trabajo pendiente. Salen de la sincronización con DomISP (cada 5 minutos) y quedan fijos al cerrar.
     */
    public static function pending(Carbon $date): array
    {
        $next = $date->copy()->startOfDay()->addDay();
        $cut = $date->isSameDay(today()) ? now() : $next->copy()->subSecond();
        $rows = WorkOrder::with('technician')->whereNotNull('domisp_order_id')->whereIn('status', WorkOrder::OPEN)
            ->where('created_at', '<', $next)->limit(300)->get()
            ->map(function (WorkOrder $o) use ($cut) {
                $title = trim((string) $o->title);
                $desc = trim(preg_replace('/\s+/', ' ', (string) $o->description));
                $work = $title !== '' ? $title : $desc;
                if ($desc !== '' && $title !== '' && ! str_contains(mb_strtoupper(preg_replace('/^\[[^\]]*\]\s*/', '', $title)), mb_strtoupper(mb_substr($desc, 0, 40)))) {
                    $work .= ' — '.$desc;
                }
                $overdue = $o->due_at && $o->due_at->lte($cut);
                $unassigned = ! $o->assigned_employee_id;

                return ['id' => $o->id, 'ticket' => (string) $o->domisp_order_id,
                    'client' => mb_substr(trim((string) $o->client_name), 0, 80) ?: '—', 'nic' => (string) ($o->nic ?? ''),
                    'work' => mb_substr($work, 0, 400) ?: '—',
                    'technician' => $o->technician?->fullName(), 'due' => $o->due_at?->format('d/m/Y H:i'),
                    'overdue' => (bool) $overdue, 'unassigned' => $unassigned,
                    'situation' => trim(($overdue ? 'Vencida' : 'Pendiente').($unassigned ? ' · sin asignar' : '')),
                    '_sort' => [$overdue ? 0 : 1, $unassigned ? 0 : 1, $o->due_at?->timestamp ?? PHP_INT_MAX]];
            })->sortBy('_sort')->map(function ($r) {
                unset($r['_sort']);

                return $r;
            })->values()->all();

        return ['pending_detail' => $rows];
    }

    /**
     * 2.18 · Incidentes del día reportados por técnicos de campo. Las situaciones personales no salen en el cierre y de un
     * accidente solo se indica que existe (su detalle es para gerencia).
     */
    public static function incidents(Carbon $date): array
    {
        $start = $date->copy()->startOfDay();
        $end = $start->copy()->endOfDay();
        $rows = IncidentReport::with(['user', 'employee'])->where('type', '!=', 'personal')
            ->where(fn ($q) => $q->whereBetween('occurred_at', [$start, $end])->orWhere(fn ($q) => $q->whereNull('occurred_at')->whereBetween('created_at', [$start, $end])))
            ->orderByRaw('coalesce(occurred_at, created_at)')->get()
            ->filter(fn (IncidentReport $i) => $i->user?->isFieldTechnician());
        $detail = $rows->map(fn (IncidentReport $i) => [
            'id' => $i->id, 'time' => ($i->occurred_at ?? $i->created_at)->format('H:i'), 'type' => $i->typeLabel(),
            'by' => $i->employee?->fullName() ?? $i->user?->label() ?? '—',
            'title' => $i->type === 'accidente' ? 'Accidente reportado (detalle en Incidentes)' : mb_substr((string) $i->title, 0, 120),
            'text' => $i->type === 'accidente' ? '' : mb_substr(trim(preg_replace('/\s+/', ' ', (string) $i->description)), 0, 300),
            'status' => IncidentReport::STATUSES[$i->status] ?? $i->status,
        ])->values()->all();

        return ['incidents_detail' => $detail];
    }

    /**
     * 2.18.1 · Resumen para WhatsApp: secciones separadas por una línea en blanco y montos en bloques ``` (monoespaciados)
     * para que las columnas queden alineadas en el teléfono (28 caracteres de ancho: caben sin cortar).
     */
    public static function text(DailyClosing $c): string
    {
        $row = fn (string $label, $v) => self::pad($label, 13).self::pad('RD$ '.number_format((float) $v, 2), 15, true);
        $out = ['*REPORTE DE CIERRE DIARIO*', '*'.config('portalkn.company.brand', 'Kamsys Network').'*', '',
            '📅 Turno: '.$c->report_date->format('d/m/Y'),
            $c->isClosed() ? '✅ Cuadre: '.(DailyClosing::fullName($c->closer) ?? '—').($c->closed_at ? ' · '.$c->closed_at->format('h:i a') : '') : '📝 Borrador (sin cerrar)',
            $c->isApproved() ? '👤 Aprobado por: '.DailyClosing::fullName($c->approver).($c->approved_at ? ' · '.$c->approved_at->format('d/m h:i a') : '') : ($c->isClosed() ? '⏳ Pendiente de aprobación' : ''),
            '',
            '*INGRESOS*',
            '```',
            $row('Efectivo', $c->cash_income),
            $row('Transferencia', $c->transfer_income),
            str_repeat('-', 28),
            $row('Total', $c->gross_income),
            '```',
            '',
            '*GASTOS*',
            '```',
            $row('Caja general', $c->office_expenses),
            $row('Caja chica', $c->petty_cash_expenses),
            $row('Combustible', $c->fuel_expenses),
            str_repeat('-', 28),
            $row('Total', $c->total_expenses),
            '```',
            ...array_values(array_filter([
                $c->office_expenses_note ? '_Caja general:_ '.$c->office_expenses_note : null,
                $c->petty_cash_note ? '_Caja chica:_ '.$c->petty_cash_note : null])),
            '',
            '*BALANCE*',
            '```',
            $row('Balance', $c->balance),
            '```',
            '',
            '*ÓRDENES*',
            '```',
            self::pad('Creadas', 22).self::pad((string) $c->tickets_total, 6, true),
            self::pad('Completadas', 22).self::pad((string) $c->tickets_closed, 6, true),
            self::pad('Pendientes', 22).self::pad((string) $c->tickets_pending, 6, true),
            '```'];
        if ($c->fuel_detail) {
            $out[] = '';
            $out[] = '*COMBUSTIBLE DE LA FLOTILLA*';
            $out[] = '```';
            foreach ($c->fuel_detail as $i => $f) {
                if ($i > 0) {
                    $out[] = '';
                }
                $out[] = self::pad($f['time'].' '.$f['vehicle'], 16).self::pad(number_format((float) $f['amount'], 2), 12, true);
                $out[] = '  '.mb_substr($f['by'], 0, 26);
                $out[] = '  '.mb_substr(rtrim(rtrim(number_format((float) $f['gallons'], 3), '0'), '.').' gal · '.$f['payment'].' · '.$f['status'], 0, 26);
            }
            $out[] = '```';
        }
        $incidents = $c->incidents_detail ?? [];
        $notes = trim((string) $c->notes);
        if ($incidents || $notes !== '') {
            $out[] = '';
            $out[] = '*NOVEDADES Y OBSERVACIONES*';
            if ($incidents) {
                $out[] = '_Incidentes reportados por los técnicos:_';
                foreach ($incidents as $i) {
                    $out[] = '• '.$i['time'].' · '.$i['type'].' · '.$i['by'];
                    $out[] = '   '.$i['title'].($i['text'] !== '' ? ' — '.$i['text'] : '').' _('.$i['status'].')_';
                }
                $out[] = '────────────────';
                $out[] = '';
            }
            if ($notes !== '') {
                $out[] = $notes;
            }
        }

        $pending = $c->pendingList();
        if ($pending) {
            $out[] = '';
            $out[] = '*TICKETS PENDIENTES EN DOMISP ('.count($pending).')*';
            foreach (array_slice($pending, 0, 15) as $o) {
                $out[] = '• #'.$o['ticket'].' · '.$o['client'].($o['overdue'] || $o['unassigned'] ? ' _('.$o['situation'].')_' : '');
                $out[] = '   '.mb_substr($o['work'], 0, 160);
            }
            if (count($pending) > 15) {
                $out[] = '… y '.(count($pending) - 15).' más (ver el PDF).';
            }
        }

        return implode("\n", $out);
    }

    /** Relleno con espacios que cuenta caracteres (no bytes): «Combustible» y «Órdenes» alinean igual que el resto. */
    private static function pad(string $s, int $width, bool $left = false): string
    {
        if (! $left && mb_strlen($s) > $width) {
            $s = mb_substr($s, 0, $width);     // los textos se recortan; los montos nunca
        }
        $fill = str_repeat(' ', max(0, $width - mb_strlen($s)));

        return $left ? $fill.$s : $s.$fill;
    }

    /** Resumen de un rango (reporte mensual o por fechas). */
    public static function report(Carbon $from, Carbon $to): array
    {
        $rows = DailyClosing::with(['closer', 'approver'])->whereBetween('report_date', [$from->toDateString(), $to->toDateString()])->orderBy('report_date')->get();
        $totals = [];
        foreach (array_merge(DailyClosing::MONEY, ['tickets_opened', 'tickets_closed', 'tickets_total']) as $f) {
            $totals[$f] = $rows->sum(fn ($r) => (float) $r->{$f});
        }

        return ['rows' => $rows, 'totals' => $totals, 'closed' => $rows->whereIn('status', ['closed', 'approved'])->count(), 'approved' => $rows->where('status', 'approved')->count(), 'drafts' => $rows->where('status', 'draft')->count()];
    }

    private function event(DailyClosing $closing, ?User $by, string $event, ?string $details): void
    {
        DailyClosingEvent::create(['daily_closing_id' => $closing->id, 'user_id' => $by?->id, 'event' => $event, 'details' => $details]);
    }

    private function need(User $user): void
    {
        if (! $user->hasPermission('closing.manage')) {
            throw new AccessControlException('No tiene permiso para el cierre diario.');
        }
    }
}
