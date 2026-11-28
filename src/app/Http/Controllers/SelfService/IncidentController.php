<?php

namespace App\Http\Controllers\SelfService;

use App\Domain\Identity\AccessControlException;
use App\Domain\SelfService\IncidentService;
use App\Domain\Tracking\LocationTracker;
use App\Http\Controllers\Controller;
use App\Models\IncidentFile;
use App\Models\IncidentReport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Reportes de incidentes (2.6): los propios en «Mi cuenta» y los de todos en Operación → Incidentes. */
class IncidentController extends Controller
{
    public function mine(Request $request): View
    {
        return view('incidents.mine', ['reports' => IncidentReport::withCount('files')->where('user_id', $request->user()->id)->latest()->paginate(20)]);
    }

    public function create(): View
    {
        return view('incidents.create');
    }

    public function store(Request $request, IncidentService $service): RedirectResponse
    {
        $data = $request->validate(self::reportRules());
        try {
            $report = $service->report($request->user(), $data, $request->file('files', []), LocationTracker::fromRequest($request));
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['files' => $e->getMessage()]);
        }

        return redirect()->route('incidents.show', $report)->with('status', 'Reporte '.$report->code().' enviado.');
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless(IncidentReport::typesFor($user), 403);
        $status = in_array($request->query('estado'), ['open', 'in_review', 'closed', 'todos'], true) ? $request->query('estado') : 'abiertos';
        $type = array_key_exists((string) $request->query('tipo'), IncidentReport::TYPES) ? $request->query('tipo') : null;
        $reports = IncidentReport::with(['user', 'employee'])->withCount('files')->visibleTo($user)
            ->when($status === 'abiertos', fn ($q) => $q->where('status', '!=', 'closed'))
            ->when(! in_array($status, ['abiertos', 'todos'], true), fn ($q) => $q->where('status', $status))
            ->when($type, fn ($q) => $q->where('type', $type))
            ->latest()->paginate(30)->withQueryString();

        return view('incidents.index', ['reports' => $reports, 'status' => $status, 'type' => $type, 'types' => IncidentReport::typesFor($user)]);
    }

    public function show(Request $request, IncidentReport $incident): View
    {
        abort_unless($incident->canBeSeenBy($request->user()), 404);
        $incident->load(['user', 'employee', 'files', 'events.user']);

        return view('incidents.show', ['report' => $incident, 'canManage' => $incident->canBeManagedBy($request->user())]);
    }

    public function comment(Request $request, IncidentService $service, IncidentReport $incident): RedirectResponse
    {
        abort_unless($incident->canBeSeenBy($request->user()), 404);
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:2000']] + IncidentService::fileRules());
        try {
            $service->comment($request->user(), $incident, $data['comment'] ?? null, $request->file('files', []));
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['comment' => $e->getMessage()]);
        }

        return back()->with('status', 'Agregado al reporte.');
    }

    public function status(Request $request, IncidentService $service, IncidentReport $incident): RedirectResponse
    {
        abort_unless($incident->canBeSeenBy($request->user()), 404);
        $data = $request->validate(['status' => ['required', Rule::in(array_keys(IncidentReport::STATUSES))], 'note' => ['nullable', 'string', 'max:2000']]);
        try {
            $service->setStatus($request->user(), $incident, $data['status'], $data['note'] ?? null);
        } catch (AccessControlException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        return back()->with('status', 'Estado: '.$incident->fresh()->statusLabel().'.');
    }

    public function file(Request $request, IncidentReport $incident, IncidentFile $file): StreamedResponse
    {
        abort_unless($incident->canBeSeenBy($request->user()) && $file->incident_report_id === $incident->id
            && Storage::disk('local')->exists($file->path), 404);

        return Storage::disk('local')->response($file->path, $file->original_name, ['Content-Type' => $file->mime],
            $request->boolean('descargar') ? 'attachment' : 'inline');
    }

    public static function reportRules(): array
    {
        return [
            'type' => ['required', Rule::in(array_keys(IncidentReport::TYPES))],
            'title' => ['required', 'string', 'min:3', 'max:150'],
            'description' => ['required', 'string', 'min:5', 'max:5000'],
            'occurred_at' => ['nullable', 'date'],
        ] + IncidentService::fileRules();
    }
}
