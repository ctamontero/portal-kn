<?php

namespace App\Http\Controllers\Mobile;

use App\Domain\Attendance\AttendanceService;
use App\Domain\Attendance\PerformanceService;
use App\Domain\Fleet\FleetService;
use App\Domain\Fleet\FuelReceiptReader;
use App\Domain\Identity\AccessControlException;
use App\Domain\Identity\AccessControlService;
use App\Domain\Library\LibraryService;
use App\Domain\SelfService\IncidentService;
use App\Domain\SelfService\LeaveService;
use App\Domain\SelfService\LegacyPayslips;
use App\Domain\SelfService\PayslipService;
use App\Domain\Tracking\LocationTracker;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Fleet\FleetController;
use App\Http\Controllers\Fleet\MyVehicleController;
use App\Http\Controllers\SelfService\AccountController;
use App\Http\Controllers\SelfService\IncidentController;
use App\Models\AttendanceMark;
use App\Models\DeviceToken;
use App\Models\Employee;
use App\Models\IncidentFile;
use App\Models\IncidentReport;
use App\Models\LatePunchWarning;
use App\Models\LeaveRequest;
use App\Models\LibraryAcknowledgment;
use App\Models\LibraryAsset;
use App\Models\LibraryDocument;
use App\Models\Vehicle;
use App\Models\VehicleInspection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Mi cuenta» en la app (2.6): mi ficha, cambiar contraseña, volantes de pago,
 * permisos y vacaciones, y reportes de incidentes. Mismas reglas que el portal web.
 */
class MobileSelfServiceController extends Controller
{
    /* ------------------------------ mi ficha y contraseña ------------------------------ */

    public function profile(Request $request): JsonResponse
    {
        $user = $request->user();
        $e = $user->employee;

        return response()->json(['data' => [
            'username' => $user->username, 'name' => $user->label(), 'email' => $user->email,
            'roles' => $user->roles->pluck('name')->values(),
            'employee' => $e ? [
                'name' => $e->fullName(), 'code' => $e->code, 'position' => $e->position_title, 'department' => $e->department,
                'hire_date' => $e->hire_date?->toDateString(), 'status' => $e->statusLabel(),
                'document_type' => Employee::DOCUMENT_TYPES[$e->document_type] ?? 'Documento', 'document' => $e->formattedDocument(),
                'phone' => $e->phone, 'email' => $e->email, 'address' => $e->address,
            ] : null,
            'library_pending' => app(LibraryService::class)->pendingFor($user->loadMissing('roles')), // 2.11
            // Solo porcentajes de cumplimiento (nunca montos de pago); las bonificaciones son desarrollo futuro.
            'metrics' => [
                'enabled' => (bool) $e, 'message' => config('portalkn.metrics.message'), 'month' => now()->translatedFormat('F Y'),
                'items' => $e ? app(PerformanceService::class)->selfItems($e, now()) : [],
            ],
        ]]);
    }

    /** Cambia la contraseña; este teléfono sigue conectado y los demás se desconectan. */
    public function password(Request $request, AccessControlService $access): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::min(10)->mixedCase()->numbers()],
        ]);
        try {
            $access->changeOwnPassword($request->user(), $data['current_password'], $data['password']);
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['current_password' => [$e->getMessage()]]], 422);
        }
        $current = $request->attributes->get('device');
        $others = DeviceToken::where('user_id', $request->user()->id)->whereNull('revoked_at')->whereKeyNot($current->id)
            ->update(['revoked_at' => now(), 'fcm_token' => null]);

        return response()->json(['ok' => true, 'other_devices_closed' => $others]);
    }

    /* ------------------------------ volantes ------------------------------ */

    public function payslips(Request $request, PayslipService $payslips, LegacyPayslips $legacy): JsonResponse
    {
        $employee = $request->user()->employee;
        // 2.23 · también los del portal anterior (como en la web); cada uno abre su PDF
        $old = array_map(fn ($p) => $p + ['pdf_url' => route('mobile.payslip.legacy', $p['id'])], $legacy->list($employee));

        return response()->json($payslips->list($employee) + ['legacy' => $old]);
    }

    public function legacyPayslip(Request $request, LegacyPayslips $legacy, int $entry): Response
    {
        $employee = $request->user()->employee;
        $p = $legacy->find($employee, $entry);
        abort_unless($employee && $p, 404);
        $doc = $legacy->pdf($employee, $p);

        return response($doc['pdf'], 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$doc['name'].'"',
            'Cache-Control' => 'private, no-store']);
    }

    public function payslip(Request $request, PayslipService $payslips, int $payslip): JsonResponse
    {
        $result = $payslips->show($request->user()->employee, $payslip, $request->query('parte'));   // 2.42 · ?parte=vacaciones
        // 2.42 · la app aún no pide ?parte: si la quincena no está publicada (solo aprobada), se entrega el volante de vacaciones de esa nómina
        if ($result['status'] === 'not_found' && ! $request->query('parte')) {
            $result = $payslips->show($request->user()->employee, $payslip, PayslipService::VACATION);
        }

        return response()->json($result, $result['status'] === 'not_found' ? 404 : 200);
    }

    /* ------------------------------ permisos y vacaciones ------------------------------ */

    public function leave(Request $request, LeaveService $service): JsonResponse
    {
        $employee = $request->user()->employee;

        return response()->json([
            'types' => LeaveRequest::TYPES,
            'balance' => $employee ? $service->balance($employee) : null,
            'data' => $employee ? LeaveRequest::with('decider')->where('employee_id', $employee->id)->latest('start_date')->limit(50)->get()->map->toApi() : [],
        ]);
    }

    public function storeLeave(Request $request, LeaveService $service): JsonResponse
    {
        $data = $request->validate(AccountController::leaveRules());
        try {
            $leave = $service->request($request->user(), $data);
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $leave->load('decider')->toApi()], 201);
    }

    public function cancelLeave(Request $request, LeaveService $service, LeaveRequest $leave): JsonResponse
    {
        abort_unless($leave->user_id === $request->user()->id, 404);
        try {
            $service->cancel($request->user(), $leave);
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['data' => $leave->fresh('decider')->toApi()]);
    }

    /* ------------------------------ incidentes ------------------------------ */

    public function incidents(Request $request): JsonResponse
    {
        $list = IncidentReport::withCount('files')->where('user_id', $request->user()->id)->latest()->limit(50)->get();

        return response()->json(['types' => IncidentReport::TYPES, 'limits' => [
            'max_files' => (int) config('portalkn.incidents.max_files'),
            'photo_mb' => (int) round(config('portalkn.incidents.max_photo_kb') / 1024),
            'document_mb' => (int) round(config('portalkn.incidents.max_document_kb') / 1024),
            'video_mb' => (int) round(config('portalkn.incidents.max_video_kb') / 1024),
        ], 'data' => $list->map(fn ($r) => $this->incidentSummary($r))]);
    }

    public function storeIncident(Request $request, IncidentService $service): JsonResponse
    {
        $data = $request->validate(IncidentController::reportRules());
        try {
            $report = $service->report($request->user(), $data, $request->file('files', []), LocationTracker::fromRequest($request));
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->incidentDetail($report->fresh())], 201);
    }

    public function incident(Request $request, IncidentReport $incident): JsonResponse
    {
        $this->assertOwn($request, $incident);

        return response()->json(['data' => $this->incidentDetail($incident)]);
    }

    public function commentIncident(Request $request, IncidentService $service, IncidentReport $incident): JsonResponse
    {
        $this->assertOwn($request, $incident);
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:2000']] + IncidentService::fileRules());
        try {
            $service->comment($request->user(), $incident, $data['comment'] ?? null, $request->file('files', []));
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->incidentDetail($incident->fresh())], 201);
    }

    public function incidentFile(Request $request, IncidentReport $incident, IncidentFile $file): StreamedResponse
    {
        $this->assertOwn($request, $incident);
        abort_unless($file->incident_report_id === $incident->id && Storage::disk('local')->exists($file->path), 404);

        return Storage::disk('local')->response($file->path, $file->original_name, ['Content-Type' => $file->mime]);
    }

    /* ------------------------------ biblioteca (2.11) ------------------------------ */

    public function library(Request $request, LibraryService $library): JsonResponse
    {
        $user = $request->user()->loadMissing('roles');
        $acked = LibraryAcknowledgment::where('user_id', $user->id)->get()->map(fn ($a) => $a->library_document_id.'-'.$a->version)->flip();
        $docs = LibraryDocument::query()->visibleTo($user)->where('status', 'active')->orderBy('category')->orderBy('title')->get();

        return response()->json(['pending' => $library->pendingFor($user),
            // 2.24 · secciones del KB (la app las muestra como tarjetas)
            'sections' => collect(LibraryDocument::SECTIONS)->map(fn ($s, $k) => ['key' => $k, 'name' => $s[0], 'description' => $s[1], 'icon' => $s[2], 'color' => $s[3]])->values(),
            'data' => $docs->map(fn ($d) => [
                'id' => $d->id, 'title' => $d->title, 'code' => $d->code, 'category' => $d->category, 'description' => $d->description,
                'version' => $d->version, 'file_name' => $d->file_name, 'size' => $d->size, 'mime' => $d->mime,
                'published_at' => $d->published_at?->toIso8601String(), 'requires_ack' => $d->requires_ack,
                'acknowledged' => $acked->has($d->id.'-'.$d->version),
                'kind' => $d->kind ?? 'file', 'section' => $d->section, 'sort' => $d->sort,
                'body' => $d->isGuide() ? $d->body : null,
                'video_size' => $d->video_path ? $d->video_size : null, 'video_mime' => $d->video_path ? $d->video_mime : null,
            ])->values()]);
    }

    public function libraryFile(Request $request, LibraryDocument $document): StreamedResponse
    {
        abort_unless($document->status === 'active' && $document->isFor($request->user()->loadMissing('roles')), 404);
        abort_unless($document->file_path && Storage::disk('local')->exists($document->file_path), 404);

        return Storage::disk('local')->response($document->file_path, $document->file_name, ['Content-Type' => $document->mime ?: 'application/octet-stream']);
    }

    /** 2.24 · Imagen de un paso de una guía del KB. */
    public function libraryAsset(Request $request, LibraryDocument $document, LibraryAsset $asset): BinaryFileResponse
    {
        abort_unless($asset->library_document_id === $document->id && $document->status === 'active' && $document->isFor($request->user()->loadMissing('roles')), 404);
        abort_unless(Storage::disk('local')->exists($asset->path), 404);

        return response()->file(Storage::disk('local')->path($asset->path), ['Content-Type' => $asset->mime, 'Cache-Control' => 'private, max-age=604800']);
    }

    /** 2.24 · Video de una guía del KB (con rangos: la app puede adelantar). */
    public function libraryVideo(Request $request, LibraryDocument $document): BinaryFileResponse
    {
        abort_unless($document->status === 'active' && $document->isFor($request->user()->loadMissing('roles')), 404);
        abort_unless($document->video_path && Storage::disk('local')->exists($document->video_path), 404);

        return response()->file(Storage::disk('local')->path($document->video_path), ['Content-Type' => $document->video_mime ?: 'video/mp4']);
    }

    public function libraryAck(Request $request, LibraryService $library, LibraryDocument $document): JsonResponse
    {
        try {
            $ack = $library->acknowledge($request->user()->loadMissing('roles'), $document, 'app', $request->ip());
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json(['data' => ['acknowledged' => true, 'version' => $ack->version, 'at' => $ack->acknowledged_at->toIso8601String()]]);
    }

    /* ------------------------------ mi vehículo (2.9) ------------------------------ */

    public function vehicle(Request $request): JsonResponse
    {
        $user = $request->user();
        $v = $user->employee_id ? Vehicle::with(['plans', 'documents'])->where('assigned_employee_id', $user->employee_id)->where('status', '!=', 'inactive')->first() : null;
        if (! $v) {
            return response()->json(['data' => null, 'message' => 'No tiene un vehículo asignado.']);
        }

        return response()->json(['data' => [
            'id' => $v->id, 'code' => $v->code, 'plate' => $v->plate, 'name' => trim($v->brand.' '.$v->model), 'kind' => $v->kindLabel(),
            'odometer_km' => $v->odometer_km, 'status' => $v->statusLabel(), 'inspected_today' => $v->inspectedToday(),
            'checklist' => VehicleInspection::ITEMS,
            'maintenance' => $v->plans->where('active', true)->map(fn ($p) => ['name' => $p->name, 'due' => $p->dueText(), 'state' => $p->state($v->odometer_km)])->values(),
            'documents' => $v->documents->map(fn ($d) => ['type' => $d->typeLabel(), 'expires_at' => $d->expires_at?->toDateString(), 'state' => $d->state()])->values(),
            'fuel' => $v->fuelLoads()->where('employee_id', $user->employee_id)->limit(10)->get()->map(fn ($f) => [
                'date' => $f->loaded_at->toIso8601String(), 'gallons' => (string) $f->gallons, 'amount' => (string) $f->amount,
                'odometer_km' => $f->odometer_km, 'status' => $f->statusLabel(), 'km_per_gallon' => $f->kmPerGallon(),
            ]),
        ]]);
    }

    public function vehicleFuel(Request $request, FleetService $service): JsonResponse
    {
        FleetController::prepareReceipt($request);
        $data = $request->validate(FleetController::fuelRules());
        try {
            $f = $service->registerFuel($request->user(), $service->vehicleFor($request->user()), $data, $request->file('receipt'));
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['id' => $f->id, 'status' => $f->statusLabel(), 'message' => 'Carga registrada. La oficina la revisará.'], 201);
    }

    /** 2.12 · Lee el comprobante con la IA del SICF; la app llena el formulario (null = no se pudo leer). */
    public function vehicleFuelRead(Request $request, FleetService $service, FuelReceiptReader $reader): JsonResponse
    {
        try {
            $service->vehicleFor($request->user());
        } catch (AccessControlException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 409);
        }
        $request->validate(['receipt' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:10240']], [], ['receipt' => 'foto del comprobante']);
        [$status, $body] = $reader->read($request->file('receipt'));

        return response()->json($body, $status);
    }

    public function vehicleInspection(Request $request, FleetService $service): JsonResponse
    {
        $data = $request->validate(MyVehicleController::inspectionRules());
        try {
            $i = $service->inspect($request->user(), $service->vehicleFor($request->user()), $data['items'] ?? [], (int) $data['odometer_km'],
                $data['notes'] ?? null, $request->file('photos', []));
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['id' => $i->id, 'has_issues' => $i->has_issues], 201);
    }

    /* ------------------------------ asistencia ------------------------------ */

    public function attendance(Request $request, AttendanceService $service): JsonResponse
    {
        $e = $request->user()->employee;
        abort_unless($e, 404);
        $s = $service->summary($e, now()->startOfMonth(), now()->endOfMonth());

        return response()->json([
            'late_warnings' => LatePunchWarning::pendingFor($request->user())->orderBy('punched_at')->get()->map->toApi()->values(),
            'has_pin' => $e->hasPunchPin(),   // 2.33 · PIN para ponchar en el teléfono de un compañero
            'next' => $service->nextType($e),
            'today' => AttendanceMark::valid()->where('employee_id', $e->id)->whereDate('marked_at', today())->orderBy('marked_at')->get()
                ->map(fn ($m) => ['type' => $m->typeLabel(), 'at' => $m->marked_at->toIso8601String(), 'source' => $m->sourceLabel()]),
            'month' => [
                'label' => now()->translatedFormat('F Y'), 'attendance_pct' => $s['attendance_pct'], 'punctuality_pct' => $s['punctuality_pct'],
                'present' => $s['present'], 'late' => $s['late'], 'absent' => $s['absent'], 'leave' => $s['leave'],
                'days' => $s['days']->reverse()->values()->map(fn ($d) => [
                    'date' => $d['date'], 'status' => $d['status'], 'status_label' => AttendanceService::statusLabel($d['status']),
                    'in' => $d['in']?->format('h:i A'), 'out' => $d['out']?->format('h:i A'), 'late_minutes' => $d['late_minutes'], 'note' => $d['note'],
                ]),
            ],
        ]);
    }

    /** 2.33 · Compañeros que pueden ponchar en este teléfono (activos, que ponchan). */
    public function partners(Request $request): JsonResponse
    {
        $me = $request->user()->employee;
        abort_unless($me, 404);

        return response()->json(['data' => Employee::where('status', 'active')->where('punches', true)->whereKeyNot($me->id)
            ->orderBy('first_name')->orderBy('last_name')->get()
            ->map(fn ($e) => ['id' => $e->id, 'name' => $e->fullName(), 'has_pin' => $e->hasPunchPin()])->values()]);
    }

    /** 2.33 · Ponche del compañero con su PIN y una foto, desde este teléfono. */
    public function markPartner(Request $request, AttendanceService $service): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'pin' => ['required', 'string', 'max:8'],
            'photo' => ['required', 'image', 'max:10240'],
        ], ['photo.required' => 'Tome la foto de su compañero.']);
        $gps = LocationTracker::fromRequest($request);
        if ($gps) {
            $gps['mock'] = $request->boolean('gps_mock');
        }
        try {
            $m = $service->markPartner($request->user(), Employee::findOrFail($data['employee_id']), $data['pin'], $gps, $request->ip(), $request->file('photo'));
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $late = $m->getRelation('lateWarning');

        return response()->json(['type' => $m->type, 'label' => $m->typeLabel(), 'at' => $m->marked_at->toIso8601String(),
            'message' => $m->employee->fullName().': '.mb_strtolower($m->typeLabel()).' registrada a las '.$m->marked_at->format('h:i A').'.'
                .($late ? ' 🚩 Ponchó tarde.' : '')], 201);
    }

    /** 2.33 · Crear o cambiar el PIN de ponche (con la contraseña del usuario). */
    public function setPin(Request $request, AttendanceService $service): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string'], 'pin' => ['required', 'string'], 'pin_confirmation' => ['required', 'same:pin']],
            ['pin_confirmation.same' => 'Los dos PIN no coinciden.']);
        try {
            $service->setPin($request->user(), $data['password'], $data['pin']);
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'PIN de ponche guardado. Con él puede ponchar en el teléfono de un compañero.']);
    }

    public function mark(Request $request, AttendanceService $service): JsonResponse
    {
        $request->validate(['photo' => ['nullable', 'image', 'max:10240']]);
        $gps = LocationTracker::fromRequest($request);
        if ($gps) {
            $gps['mock'] = $request->boolean('gps_mock');
        }
        try {
            $m = $service->mark($request->user(), 'app', $gps, $request->ip(), $request->file('photo'));
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $late = $m->getRelation('lateWarning');
        $message = $m->typeLabel().' registrada a las '.$m->marked_at->format('h:i A').'.';

        return response()->json(['type' => $m->type, 'label' => $m->typeLabel(), 'at' => $m->marked_at->toIso8601String(),
            'message' => $late ? '🚩 '.LatePunchWarning::MESSAGE.' '.$message : $message,
            'warning' => $late?->toApi()], 201);
    }

    /** 2.22 · Avisos de ponche tarde sin leer (la app los muestra en ventana con bandera roja). */
    public function latePunches(Request $request): JsonResponse
    {
        $rows = LatePunchWarning::pendingFor($request->user())->orderBy('punched_at')->get();

        return response()->json(['count' => $rows->count(), 'data' => $rows->map->toApi()->values()]);
    }

    public function latePunchAck(Request $request, LatePunchWarning $warning): JsonResponse
    {
        abort_unless($warning->user_id === $request->user()->id, 404);
        LatePunchWarning::pendingFor($request->user())->where('id', '<=', $warning->id)->update(['acknowledged_at' => now()]);

        return response()->json(['ok' => true]);
    }

    /* ------------------------------ apoyo ------------------------------ */

    /** En la app cada quien ve solo sus reportes (la oficina los atiende en el portal web). */
    private function assertOwn(Request $request, IncidentReport $incident): void
    {
        abort_unless($incident->user_id === $request->user()->id, 404);
    }

    private function incidentSummary(IncidentReport $r): array
    {
        return [
            'id' => $r->id, 'code' => $r->code(), 'type' => $r->type, 'type_label' => $r->typeLabel(), 'title' => $r->title,
            'status' => $r->status, 'status_label' => $r->statusLabel(), 'occurred_at' => $r->occurred_at?->toIso8601String(),
            'created_at' => $r->created_at?->toIso8601String(), 'files_count' => (int) ($r->files_count ?? $r->files()->count()),
        ];
    }

    private function incidentDetail(IncidentReport $r): array
    {
        $r->load(['files', 'events.user']);

        return $this->incidentSummary($r) + [
            'description' => $r->description,
            'files' => $r->files->map(fn ($f) => ['id' => $f->id, 'kind' => $f->kind, 'name' => $f->original_name, 'size' => $f->humanSize(), 'mime' => $f->mime]),
            'history' => $r->events->map(fn ($e) => [
                'label' => $e->label(), 'to_status' => $e->type === 'status_changed' ? (IncidentReport::STATUSES[$e->to_status] ?? $e->to_status) : null,
                'comment' => $e->comment, 'files' => $e->details['files'] ?? [], 'by' => $e->user?->label() ?? 'sistema', 'at' => $e->created_at?->toIso8601String(),
            ]),
        ];
    }
}
