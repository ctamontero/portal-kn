<?php

namespace App\Http\Controllers\Mobile;

use App\Domain\Ftth\FtthService;
use App\Domain\Identity\AccessControlException;
use App\Domain\Orders\WorkOrderService;
use App\Domain\Tracking\LocationTracker;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Orders\WorkOrderController;
use App\Integration\Domisp\DomispClient;
use App\Integration\Domisp\DomispException;
use App\Models\AccessLog;
use App\Models\DeviceToken;
use App\Models\Employee;
use App\Models\FtthElement;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderEvidence;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * API de la app Android de técnicos (Fase 4). Mismas reglas que la pantalla web del técnico:
 * solo sus órdenes, un paso a la vez, dirección y mapa desde «En camino», sin facturación,
 * sin notas, y ubicación en cada paso.
 */
class MobileApiController extends Controller
{
    public function __construct(private readonly WorkOrderService $orders, private readonly LocationTracker $tracker)
    {
    }

    /* ------------------------------ sesión ------------------------------ */

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:190'],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['required', 'string', 'max:120'],
            'app_version' => ['nullable', 'string', 'max:30'],
            'fleet_label' => ['nullable', 'string', 'max:60'],   // 2.36 · etiqueta del teléfono en Kamsys MDM
        ]);
        $identifier = Str::lower(preg_replace('/\s+/u', '', $data['username']));
        $key = 'mobile-login:'.sha1($identifier.'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->log(AccessLog::LOCKED, null, $identifier, $request);

            return response()->json(['message' => 'Demasiados intentos. Espere unos minutos.'], 429);
        }
        $user = User::where(str_contains($identifier, '@') ? 'email' : 'username', $identifier)->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($key, 300);
            $this->log(AccessLog::FAILED, $user, $identifier, $request);

            return response()->json(['message' => 'Usuario o contraseña incorrectos.'], 422);
        }
        if (! $user->is_active) {
            RateLimiter::hit($key, 300);
            $this->log(AccessLog::INACTIVE, $user, $identifier, $request);

            return response()->json(['message' => 'Usuario o contraseña incorrectos.'], 422);
        }
        // 2.13 · Ya no hace falta ser técnico de campo: basta con la ficha de empleado enlazada (o ser superusuario).
        if (! $user->canUseApp()) {
            $this->log(AccessLog::FAILED, $user, $identifier.' (app: sin ficha enlazada)', $request);

            return response()->json(['message' => 'Su usuario no tiene ficha de empleado enlazada. Pida en la oficina que la enlacen (Personal → Empleados → su ficha → Usuario del portal).'], 403);
        }
        // 2.23 · Desde la app 1.7.0 la contraseña temporal se cambia en la misma app (entra solo a esa pantalla).
        if ($user->must_change_password && version_compare((string) ($data['app_version'] ?? '0'), '1.7.0', '<')) {
            return response()->json(['message' => 'Debe cambiar su contraseña temporal en el portal web antes de usar la app (o actualice la app).'], 403);
        }
        if (Hash::needsRehash($user->password)) {
            $user->forceFill(['password' => $data['password']])->save(); // contraseñas del portal anterior
        }
        RateLimiter::clear($key);
        [$device, $plain] = DeviceToken::issue($user, $data['device_name'], $data['app_version'] ?? null);
        $user->forceFill(['last_login_at' => now()])->save();
        \App\Domain\Identity\Face\FaceAuth::passwordLogin($user);   // 2.49
        $this->log(AccessLog::LOGIN, $user, $identifier.' (app: '.$device->name.')', $request);
        app(\App\Domain\Tracking\FleetTracker::class)->seen($user, $device, $data['fleet_label'] ?? $request->header('X-KN-Fleet'), 'inicio de sesión');

        return response()->json(['token' => $plain, 'device_id' => $device->id] + $this->profile($user), 201);
    }

    /* ------------------------------ 2.49 · acceso facial ------------------------------ */

    public function faceChallenge(Request $request, \App\Domain\Identity\Face\FaceAuth $face): JsonResponse
    {
        $data = $request->validate(['username' => ['required', 'string', 'max:190']]);
        $user = $this->findUser($data['username']);
        if ($why = $face->blocker($user)) {
            return response()->json(['message' => $why], 422);
        }
        if (! $user->canUseApp()) {
            return response()->json(['message' => 'Su usuario no tiene ficha de empleado enlazada.'], 403);
        }

        return response()->json($face->challenge($user));
    }

    public function faceLogin(Request $request, \App\Domain\Identity\Face\FaceAuth $face): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:190'],
            'challenge' => ['required', 'string', 'size:40'],
            'frames' => ['required', 'array', 'min:1', 'max:3'], // 2.54 · modo rápido: 1 foto; con poses: 3
            'frames.*' => ['required', 'file', 'image', 'max:4096'],
            'device_name' => ['required', 'string', 'max:120'],
            'app_version' => ['nullable', 'string', 'max:30'],
            'fleet_label' => ['nullable', 'string', 'max:60'],
        ]);
        $identifier = Str::lower(preg_replace('/\s+/u', '', $data['username']));
        $user = $this->findUser($identifier);
        if (! $user || ! $user->canUseApp()) {
            return response()->json(['message' => 'Este usuario no tiene el acceso facial activado. Entre con su contraseña.'], 422);
        }
        try {
            $face->verify($user, $data['challenge'], $request->file('frames'));
        } catch (\App\Domain\Identity\Face\FaceException $e) {
            if ($e->counts) {
                $this->log(AccessLog::FACE_FAILED, $user, $identifier.' (app: rostro) '.json_encode($e->detail), $request);
            }

            return response()->json(['message' => $e->getMessage(), 'locked' => (bool) $user->faceProfile?->fresh()?->isLocked()], 422);
        }
        [$device, $plain] = DeviceToken::issue($user, $data['device_name'], $data['app_version'] ?? null);
        $user->forceFill(['last_login_at' => now()])->save();
        $this->log(AccessLog::FACE_LOGIN, $user, $identifier.' (app: '.$device->name.', rostro)', $request);
        app(\App\Domain\Tracking\FleetTracker::class)->seen($user, $device, $data['fleet_label'] ?? $request->header('X-KN-Fleet'), 'inicio de sesión con rostro');

        return response()->json(['token' => $plain, 'device_id' => $device->id] + $this->profile($user), 201);
    }

    private function findUser(string $username): ?User
    {
        $id = Str::lower(preg_replace('/\s+/u', '', $username));

        return User::where(str_contains($id, '@') ? 'email' : 'username', $id)->first();
    }

    public function logout(Request $request): JsonResponse
    {
        $device = $request->attributes->get('device');
        $device->forceFill(['revoked_at' => now(), 'fcm_token' => null])->save();
        $this->log(AccessLog::LOGOUT, $request->user(), $request->user()->username.' (app)', $request);

        return response()->json(['ok' => true]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->profile($request->user()));
    }

    public function pushToken(Request $request): JsonResponse
    {
        $data = $request->validate(['fcm_token' => ['nullable', 'string', 'max:255'], 'app_version' => ['nullable', 'string', 'max:30']]);
        $request->attributes->get('device')->forceFill(['fcm_token' => $data['fcm_token'] ?? null]
            + (isset($data['app_version']) ? ['app_version' => $data['app_version']] : []))->save();

        return response()->json(['ok' => true]);
    }

    /* ------------------------------ órdenes ------------------------------ */

    public function orders(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isSuperuser()) {
            // 2.8 · Superusuario: todas las órdenes (abiertas, o cerradas hoy) para gestionarlas desde la app.
            $scope = $request->query('scope', 'open');
            $list = WorkOrder::with(['type', 'technician', 'members', 'brigade'])
                ->when($scope === 'mine', fn ($q) => $q->forEmployee($user->employee_id))
                ->when($scope === 'unassigned', fn ($q) => $q->whereNull('assigned_employee_id')->open())
                ->when($scope === 'overdue', fn ($q) => $q->overdue())
                ->when(! in_array($scope, ['overdue', 'unassigned'], true), fn ($q) => $q->technicianVisible())
                ->orderByRaw("CASE status WHEN 'pending' THEN 0 WHEN 'in_progress' THEN 1 WHEN 'en_route' THEN 2 WHEN 'assigned' THEN 3 WHEN 'postponed' THEN 4 ELSE 5 END")
                ->orderBy('due_at')->limit(300)->get();

            return response()->json(['manage' => true, 'data' => $list->map(fn ($o) => $this->summary($o, true))]);
        }
        if (! $user->isFieldTechnician()) {
            return response()->json(['manage' => false, 'field' => false, 'data' => []]);   // 2.13 · usuario de oficina: sin órdenes
        }
        $list = WorkOrder::with(['type', 'technician', 'members'])->forEmployee($user->employee_id)
            ->technicianVisible()
            ->orderByRaw("CASE status WHEN 'in_progress' THEN 0 WHEN 'en_route' THEN 1 WHEN 'assigned' THEN 2 WHEN 'postponed' THEN 3 ELSE 4 END")
            ->orderBy('due_at')->get();

        return response()->json(['manage' => false, 'data' => $list->map(fn ($o) => $this->summary($o))]);
    }

    public function order(Request $request, WorkOrder $order): JsonResponse
    {
        $this->assertMine($request, $order);
        $order->load(['type', 'evidence', 'events.user', 'technician']);
        $manage = $request->user()->isSuperuser();
        $locked = ! $manage && ! $order->isOpen();
        if (! $locked && ($manage || $order->locationRevealed())) {
            app(\App\Domain\Orders\WorkOrderService::class)->ensureClientPhone($order); // 2.11
        }

        return response()->json(['data' => $this->summary($order, $manage) + [
            'description' => $order->description,
            'opened_at' => $order->opened_at?->toIso8601String(),
            'resolution' => $order->resolution,
            'postponed_until' => $order->postponed_until?->toDateString(),
            'postpone_reason' => $order->postpone_reason,
            'evidence' => $locked ? [] : $order->evidence->map(fn ($e) => ['id' => $e->id, 'caption' => $e->caption, 'created_at' => $e->created_at?->toIso8601String()]),
            // Historia sin ubicaciones GPS (solo la oficina las ve)
            'history' => $order->events->map(fn ($e) => [
                'type' => $e->type, 'label' => $e->label(), 'to_status' => $e->to_status, 'comment' => $e->comment,
                'by' => $e->user?->username ?? 'sistema', 'at' => $e->created_at?->toIso8601String(),
            ]),
        ]]);
    }

    /** Un paso: en_route, in_progress, evidence_done, resolution, complete, postpone, resume. */
    public function step(Request $request, WorkOrder $order): JsonResponse
    {
        $this->assertMine($request, $order);
        $data = $request->validate([
            'action' => ['required', Rule::in(['en_route', 'in_progress', 'evidence_done', 'resolution', 'complete', 'postpone', 'resume'])],
            'resolution' => ['required_if:action,resolution', 'nullable', 'string', 'min:5', 'max:2000'],
            'until' => ['required_if:action,postpone', 'nullable', 'date', 'after_or_equal:today'],
            'reason' => ['required_if:action,postpone', 'nullable', 'string', 'min:5', 'max:500'],
        ]);
        $user = $request->user();
        $gps = LocationTracker::fromRequest($request);
        $this->orders->withGps($gps);
        try {
            match ($data['action']) {
                'en_route', 'in_progress' => $this->orders->advance($user, $order, $data['action']),
                'evidence_done' => $this->orders->confirmEvidence($user, $order),
                'resolution' => $this->orders->saveResolution($user, $order, $data['resolution']),
                'complete' => $this->orders->complete($user, $order),
                'postpone' => $this->orders->postpone($user, $order, $data['until'], $data['reason']),
                'resume' => $this->orders->resume($user, $order),
            };
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage(), 'data' => $this->summary($order->fresh('type'))], 409);
        } finally {
            $this->orders->withGps(null);
        }
        if ($gps) {
            $this->tracker->step($user, $order, $data['action'], $gps);
        }

        return response()->json(['data' => $this->summary($order->fresh('type'))]);
    }

    public function evidence(Request $request, WorkOrder $order): JsonResponse
    {
        $this->assertMine($request, $order);
        $data = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:12'],
            'files.*' => ['file', 'max:10240', 'mimes:jpg,jpeg,png,webp,heic,heif'],
            'caption' => ['nullable', 'string', 'max:255'],
        ]);
        $gps = LocationTracker::fromRequest($request);
        $this->orders->withGps($gps);
        try {
            $count = $this->orders->addEvidence($request->user(), $order, $data['files'], $data['caption'] ?? null);
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } finally {
            $this->orders->withGps(null);
        }
        if ($gps) {
            $this->tracker->step($request->user(), $order, 'evidence_photo', $gps);
        }

        return response()->json(['saved' => $count, 'data' => $this->summary($order->fresh('type'))], 201);
    }

    /** 2.35 · Caja NAP de la orden para actualizarla al cerrar (puertos libres, ocupados o dañados). */
    public function napCheck(Request $request, WorkOrder $order): JsonResponse
    {
        $this->assertMine($request, $order);

        return response()->json(['data' => app(\App\Domain\Ftth\NapChecks::class)->forOrder($order, $request->user(), $request->integer('nap_id') ?: null)]);
    }

    public function saveNapCheck(Request $request, WorkOrder $order): JsonResponse
    {
        $this->assertMine($request, $order);
        $data = $request->validate(['nap_id' => ['required', 'integer'], 'ports' => ['nullable', 'array'], 'ports.*' => ['nullable', 'string'],
            'condition' => ['nullable', 'string', 'max:20'], 'notes' => ['nullable', 'string', 'max:500']]);
        $nap = \App\Models\FtthElement::where('type', 'nap')->find($data['nap_id']);
        if (! $nap) {
            return response()->json(['message' => 'Esa caja NAP no existe.'], 404);
        }
        try {
            $check = app(\App\Domain\Ftth\NapChecks::class)->record($request->user(), $order, $nap, $data['ports'] ?? [], $data['condition'] ?? null, $data['notes'] ?? null);
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => 'Caja '.$nap->label().' actualizada: '.$check->summary().'.'
            .($check->discrepancies ? ' '.count($check->discrepancies).' diferencia(s) para la oficina.' : ''),
            'data' => app(\App\Domain\Ftth\NapChecks::class)->forOrder($order, $request->user(), $nap->id)]);
    }

    /** 2.32 · Firma del cliente (imagen) o «cliente no presente» con el motivo. */
    public function signature(Request $request, WorkOrder $order): JsonResponse
    {
        $this->assertMine($request, $order);
        $data = $request->validate([
            'client_absent' => ['nullable', 'boolean'],
            'reason' => ['required_if:client_absent,1,true', 'nullable', 'string', 'min:5', 'max:500'],
            'signature' => ['required_unless:client_absent,1,true', 'nullable', 'file', 'max:3072', 'mimes:jpg,jpeg,png'],
            'signer_name' => ['required_unless:client_absent,1,true', 'nullable', 'string', 'min:3', 'max:120'],
        ]);
        try {
            if ($request->boolean('client_absent')) {
                $this->orders->markClientAbsent($request->user(), $order, (string) $data['reason']);
            } else {
                $this->orders->saveSignature($request->user(), $order, (string) file_get_contents($data['signature']->getRealPath()), (string) $data['signer_name']);
            }
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['data' => $this->summary($order->fresh('type'))]);
    }

    /** 2.52 · Datos del contrato u hoja de servicio para el formulario de la app (lo que trae la orden + lo guardado). */
    public function document(Request $request, WorkOrder $order, \App\Domain\Orders\ServiceDocuments $docs): JsonResponse
    {
        $this->assertMine($request, $order);

        return response()->json(['data' => $docs->draft($order)]);
    }

    public function saveDocument(Request $request, WorkOrder $order, \App\Domain\Orders\ServiceDocuments $docs): JsonResponse
    {
        $this->assertMine($request, $order);
        try {
            $docs->save($request->user(), $order, $request->all());
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $docs->draft($order->fresh())]);
    }

    /** El PDF para mostrárselo al cliente antes de firmar (contrato, resumen u hoja de servicio). */
    public function documentPdf(Request $request, WorkOrder $order, \App\Domain\Orders\ServiceDocuments $docs): \Illuminate\Http\Response
    {
        $this->assertMine($request, $order);
        $doc = $docs->pdf($order, (string) $request->query('doc', 'contract'));

        return response($doc['pdf'], 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$doc['name'].'"']);
    }

    private ?bool $requireDocs = null;

    private ?\App\Domain\Orders\OrderClock $clock = null;

    private function clock(): \App\Domain\Orders\OrderClock
    {
        return $this->clock ??= new \App\Domain\Orders\OrderClock;
    }

    public function evidenceFile(Request $request, WorkOrder $order, WorkOrderEvidence $evidence): StreamedResponse
    {
        $this->assertMine($request, $order);
        abort_if(! $request->user()->isSuperuser() && ! $order->isOpen(), 404); // cerrada: bloqueada para el técnico
        abort_unless($evidence->work_order_id === $order->id && Storage::disk('local')->exists($evidence->path), 404);

        return Storage::disk('local')->response($evidence->path, $evidence->original_name, ['Content-Type' => $evidence->mime]);
    }

    /** Datos técnicos del servicio en DomISP (sin facturación), solo desde «En camino». */
    public function service(Request $request, WorkOrder $order, DomispClient $domisp): JsonResponse
    {
        $this->assertMine($request, $order);
        $manage = $request->user()->isSuperuser();
        if ((! $manage && (! $order->isOpen() || ! $order->locationRevealed())) || ! $order->nic) {
            return response()->json(['message' => 'Disponible al marcar «En camino».'], 409);
        }
        try {
            $service = $domisp->get('services', ['nic' => $order->nic], 10);

            return response()->json(['data' => $manage ? $service : WorkOrderController::technicalOnly($service)]);
        } catch (DomispException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    /* ------------------------------ ubicación ------------------------------ */

    /** Lote de ubicaciones periódicas (la app las guarda sin señal y las envía después). */
    public function locations(Request $request): JsonResponse
    {
        $data = $request->validate([
            'points' => ['required', 'array', 'min:1', 'max:200'],
            'points.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'points.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'points.*.acc' => ['nullable', 'numeric', 'min:0'],
            'points.*.recorded_at' => ['required', 'date'],
        ]);
        $saved = 0;
        if (! $request->user()->isFieldTechnician()) {
            return response()->json(['received' => count($data['points']), 'saved' => 0]);   // 2.13 · solo se rastrea al técnico de campo
        }
        foreach (collect($data['points'])->sortBy('recorded_at') as $p) {
            $gps = ['lat' => round((float) $p['lat'], 7), 'lng' => round((float) $p['lng'], 7), 'acc' => isset($p['acc']) ? (int) $p['acc'] : null];
            $saved += $this->tracker->periodic($request->user(), $gps, Carbon::parse($p['recorded_at'])->setTimezone(config('app.timezone'))) ? 1 : 0;
        }

        return response()->json(['received' => count($data['points']), 'saved' => $saved]);
    }

    /* ------------------------------ apoyo ------------------------------ */

    /** El técnico: solo las suyas, y las cerradas hasta la medianoche del día del cierre. El superusuario: todas. */
    private function assertMine(Request $request, WorkOrder $order): void
    {
        if ($request->user()->isSuperuser()) {
            return;
        }
        abort_unless($order->hasWorker($request->user()->employee_id) && $order->visibleToTechnician(), 404);
    }

    /* ------------------------------ red FTTH (2.10) ------------------------------ */

    /** NAP del cliente y NAP cercanas (al cliente, o a ?lat=&lng= del teléfono). El técnico, desde «En camino». */
    public function orderFtth(Request $request, WorkOrder $order, FtthService $ftth): JsonResponse
    {
        $this->assertMine($request, $order);
        $user = $request->user();
        abort_unless($user->isSuperuser() || ($order->isOpen() && $order->locationRevealed()), 404);
        $data = $request->validate(['lat' => ['nullable', 'numeric', 'between:-90,90'], 'lng' => ['nullable', 'numeric', 'between:-180,180']]);
        $hasGps = isset($data['lat'], $data['lng']);

        return response()->json(['data' => $ftth->forOrder($order->loadMissing('type'), $user,
            $hasGps && $order->latitude === null ? (float) $data['lat'] : null, $hasGps && $order->latitude === null ? (float) $data['lng'] : null)
            + ['installation' => $order->isInstallation()]]);
    }

    public function connectFtth(Request $request, WorkOrder $order, FtthService $ftth): JsonResponse
    {
        $this->assertMine($request, $order);
        $user = $request->user();
        if (! FtthService::canConnectOrder($user, $order)) {
            return response()->json(['message' => 'Registre la NAP con la orden «En trabajo».'], 409);
        }
        $data = $request->validate(['element_id' => ['required', 'integer'], 'port' => ['required', 'integer', 'min:1', 'max:999']]);
        $nap = FtthElement::where('type', 'nap')->find($data['element_id']);
        if (! $nap) {
            return response()->json(['message' => 'Esa NAP no existe.'], 404);
        }
        try {
            $ftth->connect($user, $nap, (int) $data['port'], null, null, $order, null, $user->hasPermission('ftth.manage'));
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['data' => $ftth->forOrder($order->fresh('type'), $user)]);
    }

    /** Factibilidad por coordenadas (oficina y superusuarios). */
    public function feasibility(Request $request, FtthService $ftth): JsonResponse
    {
        abort_unless($request->user()->hasPermission('ftth.view') || $request->user()->hasPermission('ftth.report'), 403);
        $data = $request->validate(['lat' => ['required', 'numeric', 'between:-90,90'], 'lng' => ['required', 'numeric', 'between:-180,180']]);

        return response()->json(['data' => $ftth->feasibility((float) $data['lat'], (float) $data['lng'])]);
    }

    /* ------------------------------ gestión (solo superusuarios, 2.8) ------------------------------ */

    public function technicians(Request $request): JsonResponse
    {
        abort_unless($request->user()->isSuperuser(), 403);

        return response()->json(['data' => Employee::where('status', 'active')->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->orderBy('first_name')->get()->filter(fn ($e) => $e->user?->hasPermission('orders.own'))->values()
            ->map(fn ($e) => ['id' => $e->id, 'name' => $e->fullName(), 'position' => $e->position_title,
                'open_orders' => WorkOrder::forEmployee($e->id)->open()->count()])]);
    }

    public function manage(Request $request, WorkOrder $order): JsonResponse
    {
        abort_unless($request->user()->isSuperuser(), 403);
        $data = $request->validate([
            'action' => ['required', Rule::in(['assign', 'cancel', 'note', 'complete', 'postpone', 'resume'])],
            'employee_id' => ['required_if:action,assign', 'nullable', 'integer', 'exists:employees,id'],
            'reason' => ['required_if:action,cancel', 'required_if:action,postpone', 'nullable', 'string', 'min:5', 'max:500'],
            'text' => ['required_if:action,note', 'nullable', 'string', 'min:2', 'max:2000'],
            'resolution' => ['required_if:action,complete', 'nullable', 'string', 'min:5', 'max:2000'],
            'until' => ['required_if:action,postpone', 'nullable', 'date', 'after_or_equal:today'],
        ]);
        $user = $request->user();
        try {
            match ($data['action']) {
                'assign' => $this->orders->assign($user, $order, Employee::findOrFail($data['employee_id'])),
                'cancel' => $this->orders->cancel($user, $order, $data['reason']),
                'note' => $this->orders->note($user, $order, $data['text']),
                'complete' => $this->orders->complete($user, $order, $data['resolution']),
                'postpone' => $this->orders->postpone($user, $order, $data['until'], $data['reason']),
                'resume' => $this->orders->resume($user, $order),
            };
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage(), 'data' => $this->summary($order->fresh(['type', 'technician']), true)], 409);
        }

        return response()->json(['data' => $this->summary($order->fresh(['type', 'technician']), true)]);
    }

    private function profile(User $user): array
    {
        $employee = $user->employee;

        return [
            'user' => ['id' => $user->id, 'username' => $user->username, 'name' => $user->label()],
            'employee' => $employee ? ['id' => $employee->id, 'name' => $employee->fullName(), 'code' => $employee->code, 'position' => $employee->position_title] : null,
            // 2.8 · El superusuario tiene todos los privilegios en la app (ver y gestionar todas las órdenes; dirección del servidor).
            'superuser' => $user->isSuperuser(),
            // 2.10 · Consultar factibilidad FTTH desde la app (oficina y superusuarios)
            'ftth' => $user->hasPermission('ftth.view') || $user->hasPermission('ftth.report'),
            'ftth_report' => $user->hasPermission('ftth.report'),   // 2.38 · reporte FTTH del técnico
            'chat' => $user->hasPermission('chat.use'),   // 2.42 · KN Chat
            // 2.55 · opciones de gestión (pestaña «Gestión» en la app) según los permisos; superusuarios y administradores con privilegios
            'manage' => \App\Http\Controllers\Mobile\MobileWebLoginController::manageFor($user),
            'admin' => $user->isSuperuser() || $user->hasRole('administrador'),
            'chat_unread' => $user->hasPermission('chat.use') ? app(\App\Domain\Chat\ChatService::class)->unreadTotal($user) : 0,
            // 2.13 · técnico de campo (órdenes y rastreo); el resto entra solo al autoservicio
            'field' => $user->isFieldTechnician(),
            // 2.23 · contraseña temporal: la app pide cambiarla antes de seguir
            'must_change_password' => (bool) $user->must_change_password,
            // 2.25 · registro y documentación de la red FTTH (se abren dentro de la app)
            // 2.28 · «view» y «register» las usa la app 1.11 (Documentación / Registrar): ahora solo para la gerencia.
            // 2.53 · el Dashboard de Documentación de la Red, solo para superusuarios
            'ftth_network' => ['view' => $user->isSuperuser(), 'register' => $user->isSuperuser(),
                'dashboard' => $user->isSuperuser(), 'map' => $user->hasPermission('ftth.view'),
                'survey' => $user->hasPermission('ftth.survey'), 'surveys' => $user->hasPermission('ftth.view') || $user->hasPermission('ftth.survey')],
            'config' => [
                'server_time' => now()->toIso8601String(),
                'step_reminder_minutes' => (int) config('portalkn.orders.reminder_minutes', 5),
                'locations' => ($user->isFieldTechnician() ? $this->tracker->schedule() : ['days' => [], 'from' => 0, 'to' => 0, 'interval' => 5])
                    + ['timezone' => config('app.timezone')],
                'min_app_version' => config('portalkn.mobile.min_app_version'),
                'steps' => WorkOrder::STEPS,
            ],
        ];
    }

    /**
     * Lo que ve el técnico de una orden: dirección, teléfono y mapa solo desde «En camino».
     * Cerrada: bloqueada (solo cliente, NIC, zona y plan). El superusuario lo ve todo.
     */
    private function summary(WorkOrder $o, bool $manage = false): array
    {
        $locked = ! $manage && ! $o->isOpen();
        $revealed = $manage || (! $locked && $o->locationRevealed());

        return [
            'locked' => $locked,
            'zone' => $o->zone, 'plan' => $o->plan_name,
            'technician' => $manage ? $o->technician?->fullName() : null,
            'technician_id' => $manage ? $o->assigned_employee_id : null,
            // 2.33 · brigada: quién va en la orden
            'crew' => $o->crewLabel(), 'brigade' => $o->brigade?->name, 'is_helper' => $o->assigned_employee_id !== request()->user()?->employee_id
                && request()->user()?->employee_id && $o->hasWorker(request()->user()->employee_id),
            'id' => $o->id, 'code' => $o->code, 'type' => $o->type?->name, 'title' => $o->title,
            'client_name' => $o->client_name, 'nic' => $o->nic,
            'status' => $o->status, 'status_label' => $o->statusLabel(),
            'step' => $o->fieldStep(), 'step_number' => $o->stepNumber(), 'step_label' => WorkOrder::STEPS[$o->fieldStep()] ?? null,
            'due_at' => $o->due_at?->toIso8601String(), 'overdue' => $o->isOverdue(),
            // 2.32 · asignada sin salir (horas laborables) y firma del cliente
            'unstarted' => $o->status === 'assigned' && $this->clock()->isUnstarted($o),
            'en_route_at' => $o->en_route_at?->toIso8601String(),
            'requires_signature' => $o->needsSignature(), 'signature' => $o->signatureState(),
            // 2.52 · contrato (instalación) u hoja de servicio (soporte) que se llena antes de la firma
            'document' => ['kind' => \App\Domain\Orders\ServiceDocuments::kindFor($o), 'number' => $o->document?->number,
                'complete' => $o->document ? \App\Domain\Orders\ServiceDocuments::isComplete($o->document->kind, $o->document->data) : false,
                'required' => $this->requireDocs ??= (bool) \App\Models\CompanySetting::current()->require_documents],
            'signer_name' => $o->signer_name, 'client_absent_reason' => $o->client_absent_reason,
            'step_at' => ($o->step_at ?? $o->assigned_at)?->toIso8601String(),
            'evidence_count' => $o->evidence()->count(),
            'location' => $revealed ? [
                'address' => $o->address, 'reference' => $o->location_reference, 'zone' => $o->zone, 'phone' => $o->client_phone,
                'phone_tel' => Phone::tel($o->client_phone), 'phone_whatsapp' => Phone::whatsapp($o->client_phone),
                'plan' => $o->plan_name, 'latitude' => $o->latitude, 'longitude' => $o->longitude,
                'maps_url' => $o->mapsUrl(), 'directions_url' => $o->directionsUrl(),
            ] : null,
        ];
    }

    private function log(string $event, ?User $user, string $identifier, Request $request): void
    {
        AccessLog::create(['user_id' => $user?->id, 'event' => $event, 'identifier' => mb_substr($identifier, 0, 190),
            'ip_address' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 255)]);
    }
}
