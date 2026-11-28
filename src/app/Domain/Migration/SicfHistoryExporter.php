<?php

namespace App\Domain\Migration;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2.14 · Archivos para cargar en el SICF-RD lo pagado y cerrado en el portal anterior, con las columnas exactas de sus
 * pantallas de importación (texto separado por tabuladores). El SICF revisa cada línea antes de importar.
 *  - Quincenas pagadas → Nómina → Importar quincenas del portal anterior (luego enviar, aprobar, contabilizar: ahí se publican los volantes).
 *  - Cierres de caja → Tesorería → Cierres de caja.
 */
class SicfHistoryExporter
{
    public const PAYROLL_COLUMNS = ['Mes (AAAA-MM)', 'Quincena (1 o 2)', 'Fecha de pago (dd/mm/aaaa)', 'Cédula', 'Días trabajados', 'Salario ordinario',
        'Otros ingresos', 'Bruto', 'SFS empleado', 'AFP empleado', 'ISR', 'Otros descuentos', 'Neto', 'SFS patronal', 'AFP patronal',
        'SRL patronal', 'INFOTEP patronal', 'Referencia en el portal'];

    public const CLOSING_COLUMNS = ['Fecha (dd/mm/aaaa)', 'Tickets abiertos', 'Tickets cerrados', 'Ingresos por transferencia', 'Ingresos en efectivo',
        'Ingresos totales', 'Gastos de oficina', 'Gastos de caja chica', 'Gastos totales', 'Balance', 'Notas', 'Estado en el portal'];

    /**
     * Quincenas aprobadas o pagadas (frecuencia quincenal) desde $from.
     *
     * @return array{text: string, runs: int, lines: int, skipped: list<string>}
     */
    public function payroll(Carbon $from): array
    {
        $db = $this->db();
        $skipped = [];
        $out = [implode("\t", self::PAYROLL_COLUMNS)];
        $runs = 0;
        $lines = 0;
        if (! Schema::connection('legacy')->hasTable('payroll_runs')) {
            return ['text' => $out[0]."\n", 'runs' => 0, 'lines' => 0, 'skipped' => ['El portal anterior no tiene nóminas.']];
        }
        // 2.17 · aprobadas o pagadas (en el portal anterior muchas quincenas se contabilizaron desde «aprobada» sin marcarse pagadas);
        // si un período tiene varias corridas, va una sola: la pagada o la más reciente.
        $rows = $db->table('payroll_runs as r')->join('payroll_periods as p', 'p.id', '=', 'r.period_id')
            ->whereIn('r.status', ['approved', 'paid'])->where('p.starts_on', '>=', $from->toDateString())
            ->orderBy('p.starts_on')->orderByDesc('r.id')
            ->get(['r.id', 'r.period_id', 'p.period_code', 'p.pay_frequency', 'p.period_type', 'p.starts_on', 'p.ends_on', 'p.payment_date', 'r.paid_at', 'r.status'])
            ->sortBy(fn ($r) => [$r->starts_on, $r->status === 'paid' ? 0 : 1, -$r->id])->unique('period_id')->values();
        foreach ($db->table('payroll_runs as r')->join('payroll_periods as p', 'p.id', '=', 'r.period_id')->whereNotIn('r.status', ['approved', 'paid'])
            ->where('p.starts_on', '>=', $from->toDateString())->get(['p.period_code', 'r.status']) as $o) {
            $skipped[] = "{$o->period_code}: corrida en estado «{$o->status}» en el portal anterior; no se exporta.";
        }
        foreach ($rows as $run) {
            $start = Carbon::parse($run->starts_on);
            if ($run->pay_frequency !== 'biweekly' || ($run->period_type ?? 'regular') !== 'regular') {
                $skipped[] = "{$run->period_code}: no es una quincena regular ({$run->pay_frequency}); cárguela a mano en el SICF.";

                continue;
            }
            $runs++;
            $pay = Carbon::parse($run->payment_date ?: $run->paid_at ?: $run->ends_on);
            $entries = $db->table('payroll_entries as e')->join('employees as emp', 'emp.id', '=', 'e.employee_id')
                ->where('e.payroll_run_id', $run->id)->orderBy('emp.document_number')
                ->get(['e.*', 'emp.document_number', 'emp.first_name', 'emp.last_name']);
            foreach ($entries as $e) {
                $gross = round((float) $e->gross_income, 2);
                if ($gross <= 0) {
                    $skipped[] = "{$run->period_code}: {$e->first_name} {$e->last_name} sin bruto; se omite.";

                    continue;
                }
                $base = min(round((float) $e->ordinary_salary, 2), $gross);
                $sfs = round((float) $e->employee_sfs, 2);
                $afp = round((float) $e->employee_afp, 2);
                $isr = round((float) $e->employee_isr, 2);
                $net = round((float) $e->net_pay, 2);
                // otros descuentos = lo que cuadra bruto − TSS − ISR − neto (el SICF lo verifica igual)
                $other = round($gross - $sfs - $afp - $isr - $net, 2);
                if ($other < 0) {
                    $skipped[] = "{$run->period_code}: {$e->first_name} {$e->last_name} tiene un neto mayor que el bruto menos descuentos; revíselo a mano.";

                    continue;
                }
                $out[] = implode("\t", [
                    $start->format('Y-m'), $start->day <= 15 ? '1' : '2', $pay->format('d/m/Y'), (string) $e->document_number,
                    self::n((float) $e->days_worked ?: 15), self::n($base), self::n($gross - $base), self::n($gross), self::n($sfs), self::n($afp), self::n($isr),
                    self::n($other), self::n($net), self::n((float) $e->employer_sfs), self::n((float) $e->employer_afp), self::n((float) $e->employer_srl),
                    self::n((float) $e->employer_infotep), 'PORTAL-'.$run->id,
                ]);
                $lines++;
            }
        }

        return ['text' => implode("\n", $out)."\n", 'runs' => $runs, 'lines' => $lines, 'skipped' => $skipped];
    }

    /** 2.17 · Cuántas corridas de nómina hay en el portal anterior por estado, y desde/hasta qué fecha. */
    public function payrollSummary(): array
    {
        try {
            if (! config('database.connections.legacy') || ! Schema::connection('legacy')->hasTable('payroll_runs')) {
                return [];
            }

            $db = $this->db();
            $g = $db->getQueryGrammar();   // la conexión legacy lleva prefijo: nada de alias sin envolver

            return $db->table('payroll_runs as r')->join('payroll_periods as p', 'p.id', '=', 'r.period_id')
                ->groupBy('r.status')->orderBy('r.status')->select('r.status')
                ->selectRaw('count(*) as total, min('.$g->wrap('p.starts_on').') as desde, max('.$g->wrap('p.ends_on').') as hasta')->get()
                ->map(fn ($r) => (array) $r)->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array{text: string, days: int} */
    public function closings(Carbon $from): array
    {
        $out = [implode("\t", self::CLOSING_COLUMNS)];
        if (! Schema::connection('legacy')->hasTable('portal_daily_closings')) {
            return ['text' => $out[0]."\n", 'days' => 0];
        }
        $rows = $this->db()->table('portal_daily_closings')->where('report_date', '>=', $from->toDateString())->orderBy('report_date')->get();
        foreach ($rows as $c) {
            $notes = trim(preg_replace('/\s+/u', ' ', (string) $c->notes));
            $out[] = implode("\t", [Carbon::parse($c->report_date)->format('d/m/Y'), (int) $c->tickets_opened, (int) $c->tickets_closed,
                self::n((float) $c->transfer_income), self::n((float) $c->cash_income), self::n((float) $c->gross_income), self::n((float) $c->office_expenses),
                self::n((float) $c->petty_cash_expenses), self::n((float) $c->total_expenses), self::n((float) $c->balance), mb_substr($notes, 0, 2000),
                $c->status === 'closed' ? 'Cerrado' : 'Borrador']);
        }

        return ['text' => implode("\n", $out)."\n", 'days' => $rows->count()];
    }

    private static function n(float $v): string
    {
        return number_format(round($v, 2), 2, '.', '');
    }

    private function db(): ConnectionInterface
    {
        return DB::connection('legacy');
    }
}
