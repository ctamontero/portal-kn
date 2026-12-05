<?php

namespace App\Http\Controllers\People;

use App\Domain\Audit\AuditLogger;
use App\Domain\SelfService\LegacyPayslips;
use App\Domain\SelfService\PayslipService;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * 2.29 · Personal → Empleados → Comprobantes de pago: ver e imprimir los volantes de todos los empleados.
 * Solo con el permiso «payroll.payslips» (los superusuarios lo tienen; a la gerencia se le asigna en Roles).
 * Los volantes vienen en vivo del SICF (nómina) y, los anteriores, de la copia del portal anterior; el portal no guarda copia.
 * Cada consulta de un volante ajeno queda en la auditoría.
 */
class EmployeePayslipController extends Controller
{
    public function __construct(private readonly PayslipService $sicf, private readonly LegacyPayslips $legacy, private readonly AuditLogger $audit)
    {
    }

    /** Todos los empleados con sus comprobantes y los períodos para imprimir en lote. */
    public function index(Request $request): View
    {
        $status = $request->query('estado') === 'todos' ? 'todos' : 'active';
        $q = trim((string) $request->query('q', ''));
        $employees = Employee::query()
            ->when($status === 'active', fn ($w) => $w->where('status', 'active'))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('first_name', 'like', "%{$q}%")->orWhere('last_name', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%")))
            ->orderBy('first_name')->orderBy('last_name')->get();

        $rows = [];
        $periods = [];
        $sicfMessage = null;
        foreach ($employees as $e) {
            $s = $this->sicf->list($e);
            if ($s['status'] !== 'ok' && $s['status'] !== 'not_linked') {
                $sicfMessage = $s['message'];
            }
            $l = $this->legacy->list($e);
            foreach ($s['data'] as $p) {
                $key = 'sicf|'.self::periodKey($p);
                $periods[$key] ??= ['key' => $key, 'label' => self::periodLabel($p), 'source' => 'Nómina (SICF)', 'sort' => (string) ($p['period_start'] ?? $p['pay_date'] ?? ''), 'count' => 0];
                $periods[$key]['count']++;
            }
            foreach ($l as $p) {
                $key = 'anterior|'.$p['period'];
                $periods[$key] ??= ['key' => $key, 'label' => self::periodLabel($p), 'source' => 'Portal anterior', 'sort' => (string) $p['period_start'], 'count' => 0];
                $periods[$key]['count']++;
            }
            $last = $s['data'][0] ?? $l[0] ?? null;
            $rows[] = ['employee' => $e, 'linked' => (bool) $e->sicf_employee_id, 'count' => count($s['data']) + count($l), 'last' => $last,
                'status' => $s['status'], 'message' => $s['status'] === 'not_linked' ? 'Sin enlazar con la nómina' : null];
        }
        usort($periods, fn ($a, $b) => strcmp($b['sort'], $a['sort']));

        return view('people.payslips.index', ['rows' => $rows, 'periods' => $periods, 'status' => $status, 'q' => $q, 'sicfMessage' => $sicfMessage]);
    }

    /** Los comprobantes de un empleado. */
    public function employee(Employee $employee): View
    {
        return view('people.payslips.employee', ['employee' => $employee, 'result' => $this->sicf->list($employee), 'legacy' => $this->legacy->list($employee)]);
    }

    /** Un comprobante de la nómina (SICF), listo para imprimir. */
    public function show(Request $request, Employee $employee, int $payslip): View
    {
        $result = $this->sicf->show($employee, $payslip);
        abort_if($result['status'] === 'not_found', 404);
        if ($result['status'] === 'ok') {
            $this->audit->record('payroll.payslip_viewed', $request->user(), $employee, null, ['payslip' => $payslip, 'period' => $result['data']['period'] ?? null]);
        }

        return view('people.payslips.show', ['result' => $result, 'employee' => $employee]);
    }

    /** Un volante del portal anterior en PDF. */
    public function legacy(Request $request, Employee $employee, int $entry): Response
    {
        $p = $this->legacy->find($employee, $entry);
        abort_unless($p, 404);
        $doc = $this->legacy->pdf($employee, $p);
        $this->audit->record('payroll.payslip_viewed', $request->user(), $employee, null, ['legacy_entry' => $entry, 'period' => $p['period']]);

        return response($doc['pdf'], 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$doc['name'].'"',
            'Cache-Control' => 'private, no-store']);
    }

    /** Todos los comprobantes de un período, uno por página, para imprimir de una vez. */
    public function batch(Request $request): View
    {
        $data = $request->validate(['periodo' => ['required', 'string', 'max:200'], 'estado' => ['nullable', 'in:todos,active']]);
        [$source, $period] = array_pad(explode('|', $data['periodo'], 2), 2, '');
        abort_unless(in_array($source, ['sicf', 'anterior'], true) && $period !== '', 404);
        $employees = Employee::query()->when(($data['estado'] ?? 'active') !== 'todos', fn ($w) => $w->where('status', 'active'))
            ->orderBy('first_name')->orderBy('last_name')->get();

        $slips = [];
        $errors = [];
        $label = null;
        foreach ($employees as $e) {
            if ($source === 'sicf') {
                $list = $this->sicf->list($e);
                $head = collect($list['data'])->first(fn ($p) => self::periodKey($p) === $period);
                if (! $head) {
                    continue;
                }
                $one = $this->sicf->show($e, (int) $head['id']);
                if ($one['status'] !== 'ok') {
                    $errors[] = $e->fullName().': '.$one['message'];

                    continue;
                }
                $slips[] = ['employee' => $e, 'p' => $one['data'], 'source' => 'Nómina (SICF)'];
            } else {
                $p = collect($this->legacy->list($e))->first(fn ($x) => $x['period'] === $period);
                if (! $p) {
                    continue;
                }
                $slips[] = ['employee' => $e, 'p' => self::fromLegacy($p), 'source' => 'Portal anterior'];
            }
            $label ??= self::periodLabel(end($slips)['p']);
        }
        $this->audit->record('payroll.payslips_printed', $request->user(), null, null, ['source' => $source, 'period' => $period, 'employees' => count($slips)]);

        return view('people.payslips.batch', ['slips' => $slips, 'problems' => $errors, 'label' => $label ?? $period, 'source' => $source,
            'total' => collect($slips)->sum(fn ($s) => (float) $s['p']['net'])]);
    }

    /* ------------------------------------------------------------------ apoyo */

    public static function periodKey(array $p): string
    {
        return (string) ($p['period'] ?: (($p['period_start'] ?? '').'–'.($p['period_end'] ?? '')));
    }

    public static function periodLabel(array $p): string
    {
        $d = fn ($v) => $v ? Carbon::parse($v)->format('d/m/Y') : '';
        $range = ($p['period_start'] ?? null) ? $d($p['period_start']).' – '.$d($p['period_end'] ?? null) : '';

        return trim(($p['period'] ?? '').($range && ($p['period'] ?? '') ? ' ('.$range.')' : $range));
    }

    /** El volante del portal anterior con la misma forma que el del SICF (para imprimirlos igual). */
    public static function fromLegacy(array $p): array
    {
        $other = round((float) $p['gross'] - (float) $p['salary'], 2);

        return [
            'id' => $p['id'], 'period' => $p['period'], 'period_start' => $p['period_start'], 'period_end' => $p['period_end'], 'pay_date' => $p['pay_date'],
            'gross' => $p['gross'], 'deductions' => $p['deductions'], 'net' => $p['net'], 'currency' => 'RD$',
            'earnings' => array_values(array_filter([['concept' => 'Salario ordinario', 'amount' => $p['salary']],
                $other > 0 ? ['concept' => 'Otros ingresos', 'amount' => number_format($other, 2, '.', '')] : null])),
            'deductions_detail' => array_values(array_filter([['concept' => 'SFS (seguro de salud)', 'amount' => $p['sfs']], ['concept' => 'AFP (pensión)', 'amount' => $p['afp']],
                ['concept' => 'ISR', 'amount' => $p['isr']], (float) $p['other'] > 0 ? ['concept' => 'Otros descuentos', 'amount' => $p['other']] : null])),
            'notes' => 'Histórico del portal anterior · '.rtrim(rtrim(number_format((float) $p['days'], 2), '0'), '.').' días',
        ];
    }
}
