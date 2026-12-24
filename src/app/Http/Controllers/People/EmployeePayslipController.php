<?php

namespace App\Http\Controllers\People;

use App\Domain\Audit\AuditLogger;
use App\Domain\SelfService\LegacyPayslips;
use App\Domain\SelfService\PayslipDocument;
use App\Domain\SelfService\PayslipMailer;
use App\Domain\SelfService\PayslipService;
use App\Http\Controllers\Controller;
use App\Integration\Mail\MailSettings;
use App\Models\Employee;
use App\Models\PayslipMail;
use Illuminate\Http\RedirectResponse;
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
    public function __construct(private readonly PayslipService $sicf, private readonly LegacyPayslips $legacy, private readonly AuditLogger $audit) {}

    /** Todos los empleados con sus comprobantes y los períodos para imprimir en lote. */
    public function index(Request $request): View
    {
        $status = $request->query('estado') === 'todos' ? 'todos' : 'active';
        $q = trim((string) $request->query('q', ''));
        $employees = Employee::query()->with('user')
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
            $rows[] = ['employee' => $e, 'linked' => (bool) $e->sicf_employee_id, 'count' => count($s['data']) + count($l), 'last' => $last, 'email' => PayslipMailer::emailFor($e),
                'status' => $s['status'], 'message' => $s['status'] === 'not_linked' ? 'Sin enlazar con la nómina' : null];
        }
        usort($periods, fn ($a, $b) => strcmp($b['sort'], $a['sort']));

        $batches = PayslipMailer::recentBatches();
        $failed = PayslipMail::with('employee')->whereIn('batch', $batches->pluck('batch'))->whereIn('status', ['failed', 'skipped'])->orderBy('id')->get();

        return view('people.payslips.index', ['rows' => $rows, 'periods' => $periods, 'status' => $status, 'q' => $q, 'sicfMessage' => $sicfMessage,
            'mailReady' => MailSettings::enabled(), 'batches' => $batches, 'failed' => $failed]);
    }

    /** Los comprobantes de un empleado. */
    public function employee(Employee $employee): View
    {
        return view('people.payslips.employee', ['employee' => $employee, 'result' => $this->sicf->list($employee), 'legacy' => $this->legacy->list($employee),
            'email' => PayslipMailer::emailFor($employee->loadMissing('user')), 'mailReady' => MailSettings::enabled(),
            'sent' => PayslipMail::where('employee_id', $employee->id)->latest('id')->limit(15)->get()]);
    }

    /** Un comprobante de la nómina (SICF), listo para imprimir. */
    public function show(Request $request, Employee $employee, int $payslip): View
    {
        $result = $this->sicf->show($employee, $payslip, $request->query('parte'));
        abort_if($result['status'] === 'not_found', 404);
        if ($result['status'] === 'ok') {
            $this->audit->record('payroll.payslip_viewed', $request->user(), $employee, null, ['payslip' => $payslip, 'period' => $result['data']['period'] ?? null]);
        }

        return view('people.payslips.show', ['result' => $result, 'employee' => $employee, 'email' => PayslipMailer::emailFor($employee->loadMissing('user')),
            'mailReady' => MailSettings::enabled()]);
    }

    /** 2.39 · El comprobante de la nómina en PDF (el mismo que se envía por correo). */
    public function pdf(Request $request, Employee $employee, int $payslip): Response
    {
        $result = $this->sicf->show($employee, $payslip, $request->query('parte'));
        abort_if($result['status'] === 'not_found', 404);
        abort_unless($result['status'] === 'ok', 503, (string) $result['message']);
        $doc = PayslipDocument::pdf($employee, $result['data']);
        $this->audit->record('payroll.payslip_viewed', $request->user(), $employee, null, ['payslip' => $payslip, 'period' => $result['data']['period'] ?? null, 'pdf' => true]);

        return response($doc['pdf'], 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$doc['name'].'"',
            'Cache-Control' => 'private, no-store']);
    }

    /** 2.39 · Enviar por correo un comprobante a su empleado (nómina o portal anterior). */
    public function send(Request $request, PayslipMailer $mailer, Employee $employee, string $source, int $ref): RedirectResponse
    {
        abort_unless(in_array($source, ['sicf', 'anterior', 'vacaciones'], true), 404);   // 2.42 · vacaciones = volante de vacaciones del SICF
        if (! MailSettings::enabled()) {
            return back()->withErrors(['correo' => 'Primero configure el servidor de correo en Configuraciones → Correo electrónico.']);
        }
        if (! PayslipMailer::emailFor($employee->loadMissing('user'))) {
            return back()->withErrors(['correo' => $employee->fullName().' no tiene correo en su ficha ni en su usuario.']);
        }
        $row = $mailer->sendNow($request->user(), $employee, $source, $ref);

        return $row->status === 'sent'
            ? back()->with('status', 'Comprobante enviado a '.PayslipMailer::shownEmail($row->email, $request->user()).'.')
            : back()->withErrors(['correo' => 'No se envió: '.$row->error]);
    }

    /** 2.39 · Enviar por correo los comprobantes de un período a todos los empleados que lo tengan. */
    public function sendBatch(Request $request, PayslipMailer $mailer): RedirectResponse
    {
        $data = $request->validate(['periodo' => ['required', 'string', 'max:200'], 'estado' => ['nullable', 'in:todos,active']]);
        if (! MailSettings::enabled()) {
            return back()->withErrors(['correo' => 'Primero configure el servidor de correo en Configuraciones → Correo electrónico.']);
        }
        try {
            $r = $mailer->queuePeriod($request->user(), $data['periodo'], ($data['estado'] ?? 'active') !== 'todos');
        } catch (\InvalidArgumentException $e) {
            abort(404);
        }
        if ($r['queued'] > 0) {
            // Se envían justo después de responder (la tarea de cada minuto termina lo que quede)
            app()->terminating(function () use ($mailer, $r) {
                ignore_user_abort(true);
                @set_time_limit(0);
                $mailer->processPending($r['batch']);
            });
        }

        return redirect()->route('people.payslips.index', ['estado' => $data['estado'] ?? 'active'])->with('status',
            $r['queued'] + $r['skipped'] === 0 ? 'Ningún empleado tiene comprobante en ese período.'
                : "Envío iniciado: {$r['queued']} comprobante(s) en camino".($r['skipped'] ? " · {$r['skipped']} sin correo" : '').'. Vea el avance abajo.');
    }

    /** Un volante del portal anterior en PDF (2.39: con el mismo formato electrónico y su QR). */
    public function legacy(Request $request, Employee $employee, int $entry): Response
    {
        $p = $this->legacy->find($employee, $entry);
        abort_unless($p, 404);
        $doc = PayslipDocument::pdf($employee, self::fromLegacy($p) + ['source_ref' => 'Portal anterior'], 'Portal anterior');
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
                $one = $this->sicf->show($e, (int) $head['id'], $head['part'] ?? null);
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
        if (PayslipDocument::isChristmas($p)) {
            return trim((string) ($p['period'] ?? ''));   // 2.39 · la regalía va solo con su concepto
        }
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
