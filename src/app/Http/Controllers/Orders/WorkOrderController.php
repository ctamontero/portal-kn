<?php

namespace App\Http\Controllers\Orders;

use App\Domain\Identity\AccessControlException;
use App\Domain\Orders\DomispSync;
use App\Domain\Orders\WorkOrderService;
use App\Domain\Tracking\LocationTracker;
use App\Http\Controllers\Controller;
use App\Integration\Domisp\DomispClient;
use App\Integration\Domisp\DomispException;
use App\Models\DomispSyncRun;
use App\Models\Employee;
use App\Models\WorkOrder;
use App\Models\WorkOrderEvidence;
use App\Models\WorkOrderType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WorkOrderController extends Controller
{
    public function __construct(private readonly WorkOrderService $orders, private readonly LocationTracker $tracker)
    {
    }

    /** Tablero de la oficina. */
    public function index(Request $request): View
    {
        $clock = new \App\Domain\Orders\OrderClock;
        $tab = (string) $request->query('estado', 'abiertas');
        $tech = $request->integer('tecnico') ?: null;
        $type = $request->integer('tipo') ?: null;
        $q = trim((string) $request->query('q', ''));
        // 2.36 · filtro por fecha (de apertura o de completada)
        $parse = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? \Illuminate\Support\Carbon::parse($v) : null;
        $from = $parse($request->query('desde'));
        $to = $parse($request->query('hasta'));
        if ($from && $to && $to->lt($from)) {
            [$from, $to] = [$to, $from];
        }
        $dateBy = $request->query('fecha_por') === 'completada' ? 'completada' : 'apertura';
        $dateField = $dateBy === 'completada' ? 'completed_at' : 'opened_at';

        $list = WorkOrder::with(['type', 'technician', 'members'])
            ->when($tab === 'abiertas', fn ($w) => $w->open())
            ->when($tab === 'ejecucion', fn ($w) => $w->inExecution())
            ->when($tab === 'vencidas', fn ($w) => $w->overdue())
            ->when($tab === 'por-cerrar', fn ($w) => $w->where('status', 'completed')->whereNull('closed_at'))
            // 2.36 · por fecha: de apertura o de cierre (completada)
            ->when($from, fn ($w) => $w->where($dateField, '>=', $from->copy()->startOfDay()))
            ->when($to, fn ($w) => $w->where($dateField, '<=', $to->copy()->endOfDay()))
            ->when($tab === 'sin-salir', fn ($w) => $w->whereIn('id', $clock->alerts()['unstarted']->pluck('id')->all() ?: [0]))
            ->when(array_key_exists($tab, WorkOrder::STATUSES), fn ($w) => $w->where('status', $tab))
            ->when($tech, fn ($w) => $w->forEmployee($tech))
            ->when($type, fn ($w) => $w->where('work_order_type_id', $type))
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s->where('code', 'like', "%{$q}%")->orWhere('nic', 'like', "%{$q}%")
                ->orWhere('client_name', 'like', "%{$q}%")->orWhere('address', 'like', "%{$q}%")
                ->when(ctype_digit($q), fn ($d) => $d->orWhere('domisp_order_id', (int) $q))))
            ->orderByRaw("CASE WHEN status IN ('pending','assigned','en_route','in_progress') AND due_at < ? THEN 0 ELSE 1 END", [now()])
            ->orderBy('due_at')->orderByDesc('id')
            ->paginate(30)->withQueryString();

        return view('orders.index', [
            'unstartedIds' => $clock->unstartedIds($list), 'unstartedHours' => $clock->settings()->unstarted_hours,
            'from' => $from?->toDateString(), 'to' => $to?->toDateString(), 'dateBy' => $dateBy,
            'orders' => $list, 'tab' => $tab, 'tech' => $tech, 'type' => $type, 'q' => $q,
            'types' => WorkOrderType::orderBy('name')->get(),
            'technicians' => Employee::where('status', 'active')->orderBy('first_name')->get(),
            'counts' => [
                'abiertas' => WorkOrder::open()->count(),
                'ejecucion' => WorkOrder::inExecution()->count(),
                'vencidas' => WorkOrder::overdue()->count(),
                'sin-salir' => $clock->alerts()['unstarted']->count(),
                'por-cerrar' => WorkOrder::where('status', 'completed')->whereNull('closed_at')->count(),
                'pending' => WorkOrder::where('status', 'pending')->count(),
                'postponed' => WorkOrder::where('status', 'postponed')->count(),
            ],
            'lastSync' => DomispSyncRun::latest('id')->first(),
        ]);
    }

    /** Órdenes del técnico conectado. */
    public function mine(Request $request): View
    {
        $employeeId = $request->user()->employee_id;
        $list = WorkOrder::with(['type', 'technician', 'members'])->forEmployee($employeeId)
            ->technicianVisible()
            ->orderByRaw("CASE status WHEN 'in_progress' THEN 0 WHEN 'en_route' THEN 1 WHEN 'assigned' THEN 2 WHEN 'postponed' THEN 3 ELSE 4 END")
            ->orderBy('due_at')->get();

        $clock = new \App\Domain\Orders\OrderClock;

        return view('orders.mine', ['orders' => $list, 'linked' => (bool) $employeeId,
            'unstartedIds' => $clock->unstartedIds($list), 'unstartedHours' => $clock->settings()->unstarted_hours]);
    }

    public function show(Request $request, WorkOrder $order, DomispClient $domisp): View
    {
        $this->assertCanSee($request, $order);
        $order->load(['type', 'technician', 'events.user', 'evidence.user']);

        $office = $request->user()->hasPermission('orders.manage') || $request->user()->hasPermission('orders.view');
        // 2.8 · Cerrada: el técnico solo ve cliente, NIC, zona, plan, el trabajo y la historia; desde medianoche ya no la ve.
        $locked = ! $office && ! $order->isOpen();
        abort_if($locked && ! $order->visibleToTechnician(), 404);
        $revealed = ! $locked && ($office || $order->locationRevealed());
        if ($revealed && ! $order->client_phone) {
            app(WorkOrderService::class)->ensureClientPhone($order);
        }
        $lookup = null;
        if ($revealed && $request->boolean('consultar') && $order->nic) {
            $lookup = ['service' => null, 'debt' => null, 'error' => null];
            try {
                $service = $domisp->get('services', ['nic' => $order->nic], 10);
                // El técnico ve solo datos técnicos y del equipo: nada de facturación.
                $lookup['service'] = $office ? $service : self::technicalOnly($service);
                $lookup['debt'] = $office ? rescue(fn () => $domisp->get('debt', ['nic' => $order->nic], 10), null, false) : null;
            } catch (DomispException $e) {
                $lookup['error'] = $e->getMessage();
            }
        }

        $clock = new \App\Domain\Orders\OrderClock;

        return view('orders.show', [
            'surveyPending' => $order->status === 'completed' && $order->survey_status === 'pending',
            // 2.35 · actualizar la caja NAP al cerrar (técnico en trabajo u oficina de la red)
            'napCheck' => \App\Domain\Ftth\NapChecks::canCheck($request->user(), $order) && $order->isOpen()
                ? app(\App\Domain\Ftth\NapChecks::class)->forOrder($order, $request->user(), $request->integer('nap') ?: null) : null,
            'order' => $order,
            'unstarted' => $clock->isUnstarted($order), 'unstartedHours' => $clock->settings()->unstarted_hours,
            'canManage' => $request->user()->hasPermission('orders.manage'),
            'canWork' => WorkOrderService::canWork($request->user(), $order),
            'technicians' => Employee::where('status', 'active')->orderBy('first_name')->get(),
            'brigades' => app(\App\Domain\Orders\Brigades::class)->forDate(today()),
            'lookup' => $lookup,
            'domispReady' => $domisp->isReady(),
            'office' => $office,
            'revealed' => $revealed,
            'locked' => $locked,
            'seeGps' => $request->user()->hasPermission('locations.view'),
            // 2.11 · WhatsApp al cliente (oficina)
            'whatsapp' => $office && $order->client_phone ? [
                'action' => route('orders.whatsapp', $order), 'phone' => $order->client_phone,
                'templates' => (function () { \App\Domain\Messaging\MessageService::ensureDefaults();

                    return \App\Models\MessageTemplate::where('active', true)->orderBy('id')->get(); })(),
                'vars' => \App\Domain\Messaging\MessageService::orderVars($order),
                'preferred' => match ($order->status) { 'completed' => 'completada', 'postponed' => 'pospuesta', default => 'en_camino' },
                'api' => app(\App\Integration\WhatsApp\WhatsAppClient::class)->enabled(),
            ] : null,
            // 2.10 · Red FTTH: la oficina siempre; el técnico, con la ubicación ya revelada y la orden abierta
            'ftth' => ($request->user()->hasPermission('ftth.view') || (! $locked && $revealed && WorkOrderService::canWork($request->user(), $order)))
                ? app(\App\Domain\Ftth\FtthService::class)->forOrder($order, $request->user()) : null,
            'reminderMinutes' => (int) config('portalkn.orders.reminder_minutes', 5),
        ]);
    }

    public function assign(Request $request, WorkOrder $order): RedirectResponse
    {
        // 2.33 · «assignee»: e:ID (técnico solo) o b:ID (brigada del día: el jefe y sus compañeros)
        if (preg_match('/^([eb]):(\d+)$/', (string) $request->input('assignee'), $m)) {
            $request->merge($m[1] === 'e' ? ['employee_id' => (int) $m[2]] : ['brigade_id' => (int) $m[2]]);
        }
        $data = $request->validate([
            'employee_id' => ['required_without:brigade_id', 'nullable', 'integer', 'exists:employees,id'],
            'brigade_id' => ['nullable', 'integer', 'exists:brigades,id'],
            'comment' => ['nullable', 'string', 'max:500'],
        ], ['employee_id.required_without' => 'Elija un técnico o una brigada.']);
        $brigade = isset($data['brigade_id']) ? \App\Models\Brigade::with(['leader', 'members'])->findOrFail($data['brigade_id']) : null;
        if ($brigade && ! $brigade->work_date->isToday()) {
            return back()->withErrors(['access' => 'Esa brigada no es de hoy.']);
        }
        $tech = $brigade ? $brigade->leader : Employee::findOrFail($data['employee_id']);

        return $this->attempt(fn () => $this->orders->assign($request->user(), $order, $tech, $data['comment'] ?? null, $brigade), $order,
            $brigade ? 'Orden asignada a la '.$brigade->label().'.' : 'Orden asignada.');
    }

    public function advance(Request $request, WorkOrder $order): RedirectResponse
    {
        $data = $request->validate(['to' => ['required', Rule::in(['en_route', 'in_progress'])]]);

        return $this->fieldAction($request, $order, $data['to'], fn () => $this->orders->advance($request->user(), $order, $data['to']), 'Estado actualizado.');
    }

    public function complete(Request $request, WorkOrder $order): RedirectResponse
    {
        $data = $request->validate(['resolution' => ['nullable', 'string', 'min:5', 'max:2000']]);
        // Solo la oficina puede escribir la nota al completar; el técnico usa la que guardó en el paso anterior.
        $resolution = $request->user()->hasPermission('orders.manage') ? ($data['resolution'] ?? null) : null;
        $response = $this->fieldAction($request, $order, 'completed', fn () => $this->orders->complete($request->user(), $order, $resolution), 'Orden completada.');
        $order->refresh();
        // 2.38.1 · el técnico vuelve a su lista de órdenes; la completada queda solo de consulta para él
        if ($order->status === 'completed' && ! $request->user()->hasPermission('orders.manage')) {
            return redirect()->route('orders.mine')->with('status', 'Orden '.$order->code.' completada. La oficina hará la encuesta y la cerrará.');
        }
        if ($order->status === 'completed' && in_array($order->remote_close_state, ['failed', 'mapping_required'], true)) {
            return $response->with('warning', 'La orden quedó completada en el portal, pero DomISP no se pudo cerrar todavía: '.$order->remote_close_error.' Se reintentará solo.');
        }

        return $response;
    }

    public function confirmEvidence(Request $request, WorkOrder $order): RedirectResponse
    {
        return $this->fieldAction($request, $order, 'evidence_done', fn () => $this->orders->confirmEvidence($request->user(), $order), 'Evidencias listas.');
    }

    public function saveResolution(Request $request, WorkOrder $order): RedirectResponse
    {
        $data = $request->validate(['resolution' => ['required', 'string', 'min:5', 'max:2000']]);

        return $this->fieldAction($request, $order, 'resolution', fn () => $this->orders->saveResolution($request->user(), $order, $data['resolution']), 'Guardado.');
    }

    public function postpone(Request $request, WorkOrder $order): RedirectResponse
    {
        $data = $request->validate(['until' => ['required', 'date', 'after_or_equal:today'], 'reason' => ['required', 'string', 'min:5', 'max:500']]);

        return $this->fieldAction($request, $order, 'postponed', fn () => $this->orders->postpone($request->user(), $order, $data['until'], $data['reason']), 'Orden pospuesta.');
    }

    public function resume(Request $request, WorkOrder $order): RedirectResponse
    {
        return $this->fieldAction($request, $order, 'resumed', fn () => $this->orders->resume($request->user(), $order), 'Orden reanudada.');
    }

    public function cancel(Request $request, WorkOrder $order): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);

        return $this->attempt(fn () => $this->orders->cancel($request->user(), $order, $data['reason']), $order, 'Orden cancelada.');
    }

    public function note(Request $request, WorkOrder $order): RedirectResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'min:2', 'max:2000']]);

        return $this->attempt(fn () => $this->orders->note($request->user(), $order, $data['text']), $order, 'Nota agregada.');
    }

    public function evidence(Request $request, WorkOrder $order): RedirectResponse
    {
        $data = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:12'],
            'files.*' => ['file', 'max:10240', 'mimes:jpg,jpeg,png,webp,heic,heif'],
            'caption' => ['nullable', 'string', 'max:255'],
        ], [
            'files.required' => 'Tome al menos una foto.',
            'files.max' => 'Máximo 12 fotos por envío.',
            'files.*.mimes' => 'Solo se aceptan fotos (JPG, PNG, WEBP o HEIC).',
            'files.*.max' => 'Cada foto puede pesar hasta 10 MB.',
        ]);

        return $this->fieldAction($request, $order, 'evidence_photo', fn () => $this->orders->addEvidence($request->user(), $order, $data['files'], $data['caption'] ?? null),
            count($data['files']).' foto(s) guardada(s).');
    }

    public function downloadEvidence(Request $request, WorkOrder $order, WorkOrderEvidence $evidence): StreamedResponse
    {
        $this->assertCanSee($request, $order);
        $office = $request->user()->hasPermission('orders.view') || $request->user()->hasPermission('orders.manage');
        abort_if(! $office && ! $order->isOpen(), 404); // 2.8 · cerrada: bloqueada para el técnico
        abort_unless($evidence->work_order_id === $order->id && Storage::disk('local')->exists($evidence->path), 404);

        return Storage::disk('local')->response($evidence->path, $evidence->original_name, [
            'Content-Type' => $evidence->mime, 'X-Content-Type-Options' => 'nosniff',
        ], $evidence->isImage() || $evidence->mime === 'application/pdf' ? 'inline' : 'attachment');
    }

    /** 2.34 · Encuesta de satisfacción (la secretaría llama al cliente); 2.36: «Guardar y cerrar» cierra también la orden. */
    public function survey(Request $request, WorkOrder $order, \App\Domain\Orders\OrderSurveys $surveys): RedirectResponse
    {
        $action = (string) $request->input('action', 'save');
        try {
            if ($action === 'no_answer') {
                $final = $surveys->noAnswer($request->user(), $order);

                return redirect()->route('orders.show', $order)->with('status', $final
                    ? 'Sin respuesta en 2 intentos: ya puede cerrar la orden sin encuesta.' : 'Anotado: no contestó. Vuelva a llamar más tarde (último intento).');
            }
            if ($action === 'refused') {
                $surveys->refused($request->user(), $order);

                return redirect()->route('orders.show', $order)->with('status', 'Anotado: el cliente no quiso responder. Ya puede cerrar la orden.');
            }
            $rules = ['comment' => ['nullable', 'string', 'max:1000']];
            foreach (\App\Models\OrderSurvey::QUESTIONS as $key => [$kind]) {
                $rules[$key] = $kind === 'yesno' ? ['required', 'in:1,0'] : ['required', 'integer', 'between:1,5'];
            }
            $data = $request->validate($rules, ['*.required' => 'Responda todas las preguntas.']);
            $answers = [];
            foreach (\App\Models\OrderSurvey::QUESTIONS as $key => [$kind]) {
                $answers[$key] = $kind === 'yesno' ? $data[$key] === '1' : (int) $data[$key];
            }
            $survey = $surveys->save($request->user(), $order, $answers, $data['comment'] ?? null);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['survey' => $e->getMessage()]);
        }
        $msg = 'Encuesta guardada: '.\App\Models\OrderSurvey::fmt($survey->score).' de 5.';
        if ($action === 'save_close' && $request->user()->hasPermission('orders.close')) {
            return $this->closeAndReport($request, $order->fresh(), $surveys, $msg);
        }

        return redirect()->route('orders.show', $order)->with('status', $msg.' Falta cerrar la orden.');
    }

    /** 2.36 · Cerrar la orden (secretaría, encargado o superusuario) después de la encuesta: se cierra en DomISP. */
    public function close(Request $request, WorkOrder $order, \App\Domain\Orders\OrderSurveys $surveys): RedirectResponse
    {
        return $this->closeAndReport($request, $order, $surveys, '');
    }

    private function closeAndReport(Request $request, WorkOrder $order, \App\Domain\Orders\OrderSurveys $surveys, string $prefix): RedirectResponse
    {
        try {
            $surveys->close($request->user(), $order);
        } catch (AccessControlException $e) {
            return back()->withErrors(['close' => $e->getMessage()]);
        }
        $order->refresh();
        $msg = trim($prefix.' Orden cerrada.');
        if ($order->remote_close_state === 'closed') {
            $msg .= ' El ticket se cerró en DomISP'.($order->survey ? ' con el resultado de la encuesta en el comentario.' : '.');
        } elseif (in_array($order->remote_close_state, ['failed', 'mapping_required'], true)) {
            return redirect()->route('orders.show', $order)->with('warning', $msg.' DomISP no se pudo cerrar todavía: '.$order->remote_close_error.' Se reintentará solo.');
        }

        return redirect()->route('orders.show', $order)->with('status', $msg);
    }

    /** 2.32 · Firma del cliente desde el navegador (imagen del recuadro de firma). */
    public function signature(Request $request, WorkOrder $order): RedirectResponse
    {
        $data = $request->validate([
            'signature_data' => ['required', 'string', 'max:4000000', 'regex:#^data:image/(jpeg|png);base64,#'],
            'signer_name' => ['required', 'string', 'min:3', 'max:120'],
        ], ['signature_data.required' => 'Falta la firma: pida al cliente que firme en el recuadro.', 'signer_name.required' => 'Escriba el nombre de quien firma.']);
        $image = base64_decode(substr($data['signature_data'], strpos($data['signature_data'], ',') + 1), true);

        return $this->fieldAction($request, $order, 'signature', fn () => $this->orders->saveSignature($request->user(), $order, (string) $image, $data['signer_name']),
            'Firma del cliente guardada.');
    }

    public function clientAbsent(Request $request, WorkOrder $order): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);

        return $this->fieldAction($request, $order, 'client_absent', fn () => $this->orders->markClientAbsent($request->user(), $order, $data['reason']),
            'Anotado: cliente no presente. La oficina debe aprobar la orden sin firma.');
    }

    public function approveNoSignature(Request $request, WorkOrder $order): RedirectResponse
    {
        return $this->attempt(fn () => $this->orders->approveNoSignature($request->user(), $order), $order, 'Orden aprobada sin firma del cliente.');
    }

    public function signatureImage(Request $request, WorkOrder $order): StreamedResponse
    {
        $this->assertCanSee($request, $order);
        abort_unless($order->signature_path && Storage::disk('local')->exists($order->signature_path), 404);

        return Storage::disk('local')->response($order->signature_path, 'firma-'.$order->code.'.'.pathinfo($order->signature_path, PATHINFO_EXTENSION),
            ['X-Content-Type-Options' => 'nosniff'], 'inline');
    }

    /** 2.32 · Constancia de servicio en PDF: orden, trabajo, fotos y firma del cliente. */
    public function receipt(Request $request, WorkOrder $order): \Illuminate\Http\Response
    {
        abort_unless($request->user()->hasPermission('orders.view') || $request->user()->hasPermission('orders.manage'), 403);
        $doc = app(\App\Domain\Orders\ServiceReceiptPdf::class)->make($order);

        return response($doc['pdf'], 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('descargar') ? 'attachment' : 'inline').'; filename="'.$doc['name'].'"']);
    }

    /** 2.32 · Alertas de órdenes para la secretaría (el portal las consulta y las muestra cada N minutos). */
    public function alerts(Request $request): \Illuminate\Http\JsonResponse
    {
        $clock = new \App\Domain\Orders\OrderClock;
        $a = $clock->alerts();
        $row = fn (WorkOrder $o, string $kind) => [
            'code' => $o->code, 'client' => $o->client_name ?? $o->title, 'technician' => $o->technician?->fullName() ?? 'sin técnico',
            'kind' => $kind, 'url' => route('orders.show', $o),
            'since' => $kind === 'unstarted' ? 'asignada hace '.str_replace('.', ',', (string) $clock->hoursWaiting($o)).' h' : 'venció '.$o->due_at?->format('d/m H:i'),
        ];

        return response()->json([
            'working' => $clock->isWorkingTime(),
            'interval' => max(1, $clock->settings()->reminder_minutes),
            'unstarted_hours' => $clock->settings()->unstarted_hours,
            'items' => $a['overdue']->map(fn ($o) => $row($o, 'overdue'))->concat($a['unstarted']->map(fn ($o) => $row($o, 'unstarted')))->values(),
            // 2.36 · flotas en uso hoy (el portal avisa de las nuevas)
            'fleet' => \App\Domain\Tracking\FleetTracker::today()->map(fn ($e) => ['name' => $e->fullName(), 'label' => $e->fleet_label,
                'at' => $e->fleet_at->format('h:i A'), 'ts' => $e->fleet_at->getTimestamp() * 1000])->values(),
        ]);
    }

    public function retryClose(Request $request, WorkOrder $order): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('orders.manage'), 403);
        $ok = $this->orders->closeRemote($order, $request->user());

        return redirect()->route('orders.show', $order)->with($ok ? 'status' : 'warning',
            $ok ? 'Ticket cerrado en DomISP.' : 'DomISP sigue pendiente: '.$order->fresh()->remote_close_error);
    }

    public function sync(Request $request, DomispSync $sync): RedirectResponse
    {
        $run = $sync->run('manual', $request->user());

        return redirect()->route('orders.index')->with($run->errors ? 'warning' : 'status',
            "DomISP: {$run->received} recibidos, {$run->imported} nuevos, {$run->updated} actualizados, {$run->closed_remotely} cerrados allá. {$run->message}");
    }

    /** Quita de la respuesta de DomISP todo lo que sea facturación (saldo, deuda, precios, pagos…). */
    public static function technicalOnly(mixed $data): mixed
    {
        if (! is_array($data)) {
            return $data;
        }
        $billing = '/(balance|saldo|debt|deuda|due|monto|amount|price|precio|tarifa|fee|cost|costo|invoice|factura|pago|payment|paid|charge|cargo|mensualidad|total|currency|moneda|discount|descuento|tax|itbis|credit|credito)/i';
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match($billing, $key)) {
                continue;
            }
            $out[$key] = is_array($value) ? self::technicalOnly($value) : $value;
        }

        return $out;
    }

    /* ---------------------------------------------------------------- */

    private function assertCanSee(Request $request, WorkOrder $order): void
    {
        $user = $request->user();
        abort_unless($user->hasPermission('orders.view') || WorkOrderService::canWork($user, $order), 403, 'Esta orden no está asignada a usted.');
    }

    /** Acción de un paso: guarda también la ubicación del teléfono (si llegó) en la historia y en el perfil del técnico. */
    private function fieldAction(Request $request, WorkOrder $order, string $step, callable $action, string $message): RedirectResponse
    {
        $gps = LocationTracker::fromRequest($request);
        $this->orders->withGps($gps);
        try {
            $action();
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['access' => $e->getMessage()]);
        } finally {
            $this->orders->withGps(null);
        }
        if ($gps) {
            $this->tracker->step($request->user(), $order, $step, $gps);
        }

        return redirect()->route('orders.show', $order)->with('status', $message);
    }

    private function attempt(callable $action, WorkOrder $order, string $message): RedirectResponse
    {
        try {
            $action();
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['access' => $e->getMessage()]);
        }

        return redirect()->route('orders.show', $order)->with('status', $message);
    }
}
