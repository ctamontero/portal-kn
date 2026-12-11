<?php

namespace App\Http\Controllers\Ftth;

use App\Domain\Ftth\FtthReports;
use App\Domain\Ftth\FtthService;
use App\Domain\Ftth\NapChecks;
use App\Domain\Identity\AccessControlException;
use App\Http\Controllers\Controller;
use App\Models\FtthElement;
use App\Models\FtthNapCheck;
use App\Models\FtthReport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** 2.38 · «Reportes FTTH de técnicos»: lo que documentan desde la factibilidad, para revisar e incorporar al mapa. */
class FtthReportController extends Controller
{
    public function index(Request $request): View
    {
        $status = in_array($request->query('estado'), ['pending', 'approved', 'rejected', 'all'], true) ? $request->query('estado') : 'pending';

        return view('ftth.reports.index', [
            'reports' => FtthReport::with(['element', 'employee', 'user', 'result'])->when($status !== 'all', fn ($q) => $q->where('status', $status))
                ->latest('id')->paginate(30)->withQueryString(),
            'status' => $status,
            'counts' => ['pending' => FtthReport::where('status', 'pending')->count(),
                'checks' => FtthNapCheck::whereNotNull('discrepancies')->whereNull('resolved_at')->count()],
        ]);
    }

    public function show(FtthReport $report, FtthService $ftth, NapChecks $checks): View
    {
        $report->load(['element', 'employee', 'user', 'reviewer', 'result']);
        $lat = $report->latitude ?? $report->element?->latitude;
        $lng = $report->longitude ?? $report->element?->longitude;
        // de qué se conecta: elementos de la red cerca (OLT, ODF, mufas, splitters, distribución y otras NAP)
        $parents = $lat !== null && $lng !== null
            ? FtthElement::whereIn('type', ['central', 'olt', 'odf', 'mufa', 'distribucion', 'splitter', 'nap', 'cable'])->where('status', '!=', 'retired')
                ->whereKeyNot($report->ftth_element_id ?? 0)
                ->whereBetween('latitude', [$lat - 0.03, $lat + 0.03])->whereBetween('longitude', [$lng - 0.03, $lng + 0.03])
                ->get()->map(function (FtthElement $e) use ($lat, $lng) {
                    $e->distance_m = (int) round(6371000 * 2 * asin(sqrt(sin(deg2rad($e->latitude - $lat) / 2) ** 2
                        + cos(deg2rad($lat)) * cos(deg2rad($e->latitude)) * sin(deg2rad($e->longitude - $lng) / 2) ** 2)));

                    return $e;
                })->sortBy('distance_m')->take(25)->values()
            : collect();

        return view('ftth.reports.show', [
            'report' => $report, 'parents' => $parents,
            'registeredPorts' => $report->element ? $checks->ports($report->element) : [],
            'near' => $report->kind === 'new' && $lat !== null ? $ftth->nearbyNaps($lat, $lng, 100, 5) : collect(),
        ]);
    }

    public function approve(Request $request, FtthReport $report, FtthReports $reports): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:60'], 'name' => ['nullable', 'string', 'max:120'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'], 'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'total_ports' => ['nullable', 'integer', 'min:1', 'max:64'], 'splitter' => ['nullable', 'string', 'max:20'],
            'parent_id' => ['nullable', 'integer', 'exists:ftth_elements,id'], 'apply' => ['nullable', 'array'], 'apply.*' => ['in:name,location,ports,capacity,condition,power'],
            'review_note' => ['nullable', 'string', 'max:500'],
        ]);
        try {
            $nap = $reports->approve($request->user(), $report, $data);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['report' => $e->getMessage()]);
        }

        return redirect()->route('ftth.reports.show', $report)->with('status', 'Reporte aprobado: '.$nap->label().' quedó actualizada en el mapa FTTH.');
    }

    public function reject(Request $request, FtthReport $report, FtthReports $reports): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        try {
            $reports->reject($request->user(), $report, $data['reason']);
        } catch (AccessControlException $e) {
            return back()->withErrors(['report' => $e->getMessage()]);
        }

        return redirect()->route('ftth.reports', ['estado' => 'pending'])->with('status', 'Reporte rechazado. El técnico recibió el motivo.');
    }

    public function photo(FtthReport $report): StreamedResponse
    {
        abort_unless($report->photo_path && Storage::disk('local')->exists($report->photo_path), 404);

        return Storage::disk('local')->response($report->photo_path, 'reporte-'.$report->id.'.jpg', ['X-Content-Type-Options' => 'nosniff'], 'inline');
    }
}
