<?php

namespace App\Domain\SelfService;

use App\Domain\Audit\AuditLogger;
use App\Http\Controllers\People\EmployeePayslipController;
use App\Integration\Mail\MailSettings;
use App\Models\Employee;
use App\Models\PayslipMail;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * 2.39 · Envío de los comprobantes de pago por correo, con el PDF electrónico (QR) adjunto.
 * Individual: se envía en el momento. Masivo: se encola uno por empleado y se envía justo después de responder
 * (y, si algo quedó en cola, la tarea programada de cada minuto lo termina). Cada envío se reclama de forma atómica
 * para que nunca salga dos veces.
 */
class PayslipMailer
{
    public function __construct(private readonly PayslipService $sicf, private readonly LegacyPayslips $legacy, private readonly AuditLogger $audit) {}

    public static function emailFor(Employee $employee): ?string
    {
        foreach ([$employee->email, $employee->user?->email] as $e) {
            $e = trim((string) $e);
            if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)) {
                return $e;
            }
        }

        return null;
    }

    /** El correo tal cual para quien puede ver datos personales; si no, enmascarado (j•••@dominio.com). */
    public static function shownEmail(?string $email, ?User $viewer = null): string
    {
        if (! $email) {
            return '';
        }
        $viewer ??= auth()->user();
        if ($viewer?->hasPermission('employees.view_personal')) {
            return $email;
        }
        [$user, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($user, 0, 1).'•••@'.$domain;
    }

    /** Envía ya un comprobante a un empleado. */
    public function sendNow(User $by, Employee $employee, string $source, int $ref): PayslipMail
    {
        $row = PayslipMail::create(['employee_id' => $employee->id, 'source' => $source, 'payslip_ref' => $ref, 'period' => '',
            'email' => self::emailFor($employee), 'status' => 'pending', 'requested_by' => $by->id]);
        $this->deliver($row);
        $row->refresh();
        $this->audit->record('payroll.payslip_emailed', $by, $employee, null, ['source' => $source, 'payslip' => $ref, 'status' => $row->status, 'email' => $row->email]);

        return $row;
    }

    /**
     * Encola los comprobantes de un período para todos los empleados que lo tengan.
     *
     * @return array{batch: string, queued: int, skipped: int}
     */
    public function queuePeriod(User $by, string $periodKey, bool $onlyActive = true): array
    {
        [$source, $period] = array_pad(explode('|', $periodKey, 2), 2, '');
        if (! in_array($source, ['sicf', 'anterior'], true) || $period === '') {
            throw new \InvalidArgumentException('Período no válido.');
        }
        $batch = (string) Str::uuid();
        $queued = $skipped = 0;
        $employees = Employee::with('user')->when($onlyActive, fn ($q) => $q->where('status', 'active'))->orderBy('first_name')->orderBy('last_name')->get();
        foreach ($employees as $e) {
            $head = $source === 'sicf'
                ? collect($this->sicf->list($e)['data'])->first(fn ($p) => EmployeePayslipController::periodKey($p) === $period)
                : collect($this->legacy->list($e))->first(fn ($p) => $p['period'] === $period);
            if (! $head) {
                continue;
            }
            $email = self::emailFor($e);
            PayslipMail::create(['batch' => $batch, 'employee_id' => $e->id, 'source' => ($head['part'] ?? null) === PayslipService::VACATION ? 'vacaciones' : $source, 'payslip_ref' => (int) $head['id'],
                'period' => $period, 'concept' => EmployeePayslipController::periodLabel($head), 'net' => $head['net'] ?? null, 'email' => $email,
                'status' => $email ? 'pending' : 'skipped', 'error' => $email ? null : 'El empleado no tiene correo en su ficha ni en su usuario.',
                'requested_by' => $by->id]);
            $email ? $queued++ : $skipped++;
        }
        $this->audit->record('payroll.payslips_email_batch', $by, null, null, ['source' => $source, 'period' => $period, 'queued' => $queued, 'skipped' => $skipped]);

        return ['batch' => $batch, 'queued' => $queued, 'skipped' => $skipped];
    }

    /** Envía lo que esté en cola (de un lote o de todos). @return int enviados */
    /**
     * 2.44 · Envía por correo, una sola vez, cada volante de vacaciones que la nómina aprobó en los últimos días.
     *
     * @return array{queued: int, skipped: int}
     */
    public function queueApprovedVacations(int $days = 3): array
    {
        $queued = $skipped = 0;
        $r = $this->sicf->approvedVacations(now()->subDays($days)->toDateString());
        if ($r['status'] !== 'ok') {
            return ['queued' => 0, 'skipped' => 0];
        }
        foreach ($r['data'] as $v) {
            $employee = Employee::where('sicf_employee_id', $v['employee_id'])->first();
            if (! $employee || PayslipMail::where('employee_id', $employee->id)->where('source', 'vacaciones')->where('payslip_ref', $v['id'])->exists()) {
                continue;
            }
            $email = self::emailFor($employee);
            PayslipMail::create(['batch' => 'vacaciones-auto', 'employee_id' => $employee->id, 'source' => 'vacaciones', 'payslip_ref' => $v['id'],
                'period' => 'Pago de vacaciones', 'concept' => 'Pago de vacaciones', 'email' => $email, 'status' => $email ? 'pending' : 'skipped',
                'error' => $email ? null : 'El empleado no tiene correo en su ficha ni en su usuario.']);
            $email ? $queued++ : $skipped++;
        }
        if ($queued) {
            $this->processPending('vacaciones-auto');
        }

        return ['queued' => $queued, 'skipped' => $skipped];
    }

    public function processPending(?string $batch = null, int $limit = 200): int
    {
        $sent = 0;
        $ids = PayslipMail::where('status', 'pending')->when($batch, fn ($q) => $q->where('batch', $batch))->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            $row = PayslipMail::find($id);
            if ($row && $this->deliver($row)) {
                $sent++;
            }
        }
        // Lo que se quedó «enviando» por un corte: se marca para que la oficina lo reenvíe (no se repite solo)
        PayslipMail::where('status', 'sending')->where('updated_at', '<', now()->subMinutes(30))
            ->update(['status' => 'failed', 'error' => 'El envío se interrumpió. Reenvíelo.', 'updated_at' => now()]);

        return $sent;
    }

    /** @return Collection<int, object> los últimos lotes con sus conteos */
    public static function recentBatches(int $limit = 6): Collection
    {
        return PayslipMail::query()->whereNotNull('batch')
            ->selectRaw("batch, MAX(concept) as concept, MIN(created_at) as created_at, MAX(requested_by) as requested_by, COUNT(*) as total,
                SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) as sent, SUM(CASE WHEN status IN ('pending','sending') THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed, SUM(CASE WHEN status = 'skipped' THEN 1 ELSE 0 END) as skipped")
            ->groupBy('batch')->orderByDesc('created_at')->limit($limit)->get();
    }

    /** Reclama el envío, arma el PDF y lo manda. */
    private function deliver(PayslipMail $row): bool
    {
        $claimed = PayslipMail::whereKey($row->id)->where('status', 'pending')->update(['status' => 'sending', 'attempts' => $row->attempts + 1, 'updated_at' => now()]);
        if (! $claimed) {
            return false;
        }
        $fail = function (string $why, string $status = 'failed') use ($row) {
            $row->forceFill(['status' => $status, 'error' => mb_substr($why, 0, 500)])->save();

            return false;
        };
        $employee = $row->employee()->with('user')->first();
        if (! $employee) {
            return $fail('Empleado no encontrado.', 'skipped');
        }
        $email = $row->email ?: self::emailFor($employee);
        if (! $email) {
            return $fail('El empleado no tiene correo en su ficha ni en su usuario.', 'skipped');
        }
        if (! MailSettings::enabled()) {
            return $fail('El servidor de correo no está configurado (Configuraciones → Correo electrónico).');
        }

        if ($row->source === 'sicf' || $row->source === 'vacaciones') {
            $r = $this->sicf->show($employee, (int) $row->payslip_ref, $row->source === 'vacaciones' ? PayslipService::VACATION : null);
            if ($r['status'] !== 'ok') {
                return $fail('Nómina (SICF): '.($r['message'] ?? 'no disponible'));
            }
            $p = $r['data'];
            $sourceLabel = 'Nómina (SICF)';
        } else {
            $legacy = $this->legacy->find($employee, (int) $row->payslip_ref);
            if (! $legacy) {
                return $fail('Comprobante del portal anterior no encontrado.');
            }
            $p = EmployeePayslipController::fromLegacy($legacy) + ['source_ref' => 'Portal anterior'];
            $sourceLabel = 'Portal anterior';
        }
        $concept = PayslipDocument::concept($p);
        $doc = PayslipDocument::pdf($employee, $p, $sourceLabel);
        $company = (string) config('portalkn.company.name', 'Soluciones Liven, S.R.L.');
        $html = view('people.payslips.email', ['employee' => $employee, 'p' => $p, 'concept' => $concept, 'company' => $company])->render();

        try {
            MailSettings::apply();
            Mail::send([], [], fn ($m) => $m->to($email, $employee->fullName())->subject(PayslipDocument::title($p).' · '.$concept.' · '.$company)
                ->html($html)->attachData($doc['pdf'], $doc['name'], ['mime' => 'application/pdf']));
        } catch (\Throwable $e) {
            Log::warning('Portal KN comprobante por correo: '.$e->getMessage());

            return $fail('No se pudo enviar: '.$e->getMessage());
        }
        $row->forceFill(['status' => 'sent', 'error' => null, 'email' => $email, 'sent_at' => now(), 'concept' => $concept,
            'period' => $row->period ?: (string) ($p['period'] ?? ''), 'net' => $p['net'] ?? $row->net])->save();

        return true;
    }
}
