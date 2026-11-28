<?php

namespace App\Domain\SelfService;

use App\Models\Employee;
use App\Support\Pdf\PdfDocument;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * 2.17 · Volantes del portal anterior (HostGator), de solo lectura, desde la copia de su base de datos.
 * Se muestran las quincenas aprobadas o pagadas allá; si un período tuvo varias corridas se toma la pagada
 * (o la más reciente). Los volantes nuevos siguen viniendo del SICF; estos son el histórico.
 */
class LegacyPayslips
{
    public const STATUSES = ['approved', 'paid'];

    public function available(): bool
    {
        try {
            return (bool) config('database.connections.legacy')
                && Schema::connection('legacy')->hasTable('payroll_entries')
                && Schema::connection('legacy')->hasTable('payroll_runs');
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<array<string, mixed>> */
    public function list(?Employee $employee): array
    {
        if (! $employee || ! $this->available()) {
            return [];
        }
        $legacyId = $this->legacyEmployeeId($employee);
        if (! $legacyId) {
            return [];
        }
        $rows = DB::connection('legacy')->table('payroll_entries as e')
            ->join('payroll_runs as r', 'r.id', '=', 'e.payroll_run_id')
            ->join('payroll_periods as p', 'p.id', '=', 'r.period_id')
            ->where('e.employee_id', $legacyId)->whereIn('r.status', self::STATUSES)
            ->orderByDesc('p.starts_on')->orderByDesc('r.id')
            ->get(['e.id', 'e.days_worked', 'e.ordinary_salary', 'e.gross_income', 'e.employee_sfs', 'e.employee_afp', 'e.employee_isr',
                'e.net_pay', 'r.id as run_id', 'r.status', 'p.id as period_id', 'p.period_code', 'p.starts_on', 'p.ends_on', 'p.payment_date', 'r.paid_at']);

        $out = [];
        // por período: la pagada primero, si no la más reciente (sin SQL crudo: la conexión legacy lleva prefijo)
        $rows = $rows->sortBy(fn ($r) => [-strtotime((string) $r->starts_on), $r->status === 'paid' ? 0 : 1, -$r->id]);
        foreach ($rows->unique('period_id') as $r) {
            $out[] = self::map($r);
        }

        return $out;
    }

    public function find(?Employee $employee, int $id): ?array
    {
        foreach ($this->list($employee) as $p) {
            if ($p['id'] === $id) {
                return $p;
            }
        }

        return null;
    }

    /** @return array{name: string, pdf: string} */
    public function pdf(Employee $employee, array $p): array
    {
        $pdf = new PdfDocument('Volante de pago · '.$employee->fullName());
        $pdf->addPage();
        $L = 60;
        $R = $pdf->w - $L;
        $pdf->jpeg(resource_path('pdf-logo.jpg'), $L, 36, 110);
        $pdf->font('B', 10)->color(23, 61, 145)->text($R, 52, (string) config('portalkn.company.name'), 'R');
        $pdf->font('H', 8.5)->color(90, 90, 90);
        if (config('portalkn.company.rnc')) {
            $pdf->text($R, 65, 'RNC '.config('portalkn.company.rnc'), 'R');
        }
        $pdf->color(23, 61, 145, false)->lineWidth(1.2)->line($L, 100, $R, 100)->color(0, 0, 0)->color(0, 0, 0, false);

        $pdf->font('B', 14)->text($L, 128, 'Volante de pago');
        $pdf->font('H', 10)->color(90, 90, 90)->text($R, 128, 'Histórico del portal anterior', 'R')->color(0, 0, 0);

        $y = 160;
        $info = [['Empleado', $employee->fullName()], ['Cédula', $employee->document_number ?: '—'], ['Puesto', $employee->position_title ?: '—'],
            ['Período', $p['period'].' ('.self::d($p['period_start']).' al '.self::d($p['period_end']).')'], ['Fecha de pago', self::d($p['pay_date'])],
            ['Días', rtrim(rtrim(number_format((float) $p['days'], 2), '0'), '.')]];
        $pdf->color(244, 246, 250)->rect($L, $y - 13, $R - $L, count($info) * 16 + 8, 'F')->color(0, 0, 0);
        foreach ($info as [$k, $v]) {
            $pdf->font('B', 10)->text($L + 10, $y, $k.':')->font('H', 10)->text($L + 120, $y, (string) $v);
            $y += 16;
        }
        $y += 24;

        $rows = [['Salario ordinario', $p['salary'], false], ['Otros ingresos', number_format(round((float) $p['gross'] - (float) $p['salary'], 2), 2, '.', ''), false],
            ['Total bruto', $p['gross'], true], ['SFS (seguro de salud)', '-'.$p['sfs'], false], ['AFP (pensión)', '-'.$p['afp'], false],
            ['ISR (impuesto sobre la renta)', '-'.$p['isr'], false], ['Otros descuentos', '-'.$p['other'], false], ['Neto pagado', $p['net'], true]];
        foreach ($rows as [$label, $amount, $bold]) {
            if ($bold) {
                $pdf->lineWidth(0.5)->line($L, $y - 12, $R, $y - 12);
            }
            $pdf->font($bold ? 'B' : 'H', 11)->text($L + 10, $y, $label)->text($R - 10, $y, 'RD$ '.number_format((float) $amount, 2), 'R');
            $y += $bold ? 24 : 18;
        }

        $pdf->font('I', 8)->color(120, 120, 120)->text($L, $pdf->h - 36,
            'Portal KN · Copia del volante del portal anterior (corrida '.$p['run_id'].') · generado el '.now()->format('d/m/Y H:i'));

        return ['name' => 'volante-'.Str::slug($p['period']).'-'.Str::slug($employee->fullName()).'.pdf', 'pdf' => $pdf->output()];
    }

    private function legacyEmployeeId(Employee $employee): ?int
    {
        $doc = preg_replace('/\D/', '', (string) $employee->document_number);
        if ($doc === '') {
            return null;
        }
        $id = DB::connection('legacy')->table('employees')
            ->whereRaw("REPLACE(REPLACE(document_number, '-', ''), ' ', '') = ?", [$doc])->value('id');

        return $id ? (int) $id : null;
    }

    private static function map(object $r): array
    {
        $m = fn ($v) => number_format(round((float) $v, 2), 2, '.', '');
        // otros descuentos = lo que cuadra bruto − TSS − ISR − neto (igual que el archivo para el SICF)
        $other = max(0, round((float) $r->gross_income - (float) $r->employee_sfs - (float) $r->employee_afp - (float) $r->employee_isr - (float) $r->net_pay, 2));

        return ['id' => (int) $r->id, 'run_id' => (int) $r->run_id, 'status' => $r->status, 'period' => (string) $r->period_code,
            'period_start' => $r->starts_on, 'period_end' => $r->ends_on, 'pay_date' => $r->payment_date ?: ($r->paid_at ? substr((string) $r->paid_at, 0, 10) : $r->ends_on),
            'days' => (float) $r->days_worked, 'salary' => $m(min((float) $r->ordinary_salary, (float) $r->gross_income)), 'gross' => $m($r->gross_income),
            'sfs' => $m($r->employee_sfs), 'afp' => $m($r->employee_afp), 'isr' => $m($r->employee_isr), 'other' => $m($other),
            'deductions' => $m((float) $r->employee_sfs + (float) $r->employee_afp + (float) $r->employee_isr + $other),
            'net' => $m($r->net_pay)];
    }

    private static function d(?string $date): string
    {
        return $date ? Carbon::parse($date)->format('d/m/Y') : '—';
    }
}
