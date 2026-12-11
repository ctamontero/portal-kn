<?php

namespace App\Http\Controllers\Tracking;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tracking\RouteAnalyzer;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** 2.15 · Personal → empleado → Recorrido: mapa por tiempo, paradas, visita guiada (KML) y video. Solo la oficina (locations.view). */
class RouteController extends Controller
{
    public function __invoke(Request $request, RouteAnalyzer $analyzer, AuditLogger $audit, Employee $employee): Response
    {
        abort_unless(\App\Domain\Tracking\LocationTracker::canSee($request->user(), $employee), 403, 'No puede ver la ubicación de este usuario.');
        $date = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? Carbon::parse($v)->startOfDay() : null;
        $from = $date($request->query('fecha')) ?? today();
        $to = $date($request->query('hasta')) ?? $from->copy();
        if ($to->lt($from)) {
            [$from, $to] = [$to, $from];
        }
        if ($from->diffInDays($to) >= RouteAnalyzer::MAX_DAYS) {
            $to = $from->copy()->addDays(RouteAnalyzer::MAX_DAYS - 1);
        }
        $minStop = max(3, min(240, (int) $request->query('parada', 10)));
        $route = $analyzer->analyze($employee, $from, $to, $minStop);
        $title = 'Recorrido de '.$employee->fullName().' · '.$from->format('d/m/Y').($to->isSameDay($from) ? '' : ' al '.$to->format('d/m/Y'));

        if ($request->query('formato') === 'kml') {
            $audit->record('locations.route_exported', $request->user(), $employee, null, ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'format' => 'kml']);
            $name = 'recorrido-'.Str::slug($employee->fullName()).'-'.$from->format('Ymd').($to->isSameDay($from) ? '' : '-'.$to->format('Ymd')).'.kml';

            return response($analyzer->kml($employee, $title, $route), 200, ['Content-Type' => 'application/vnd.google-earth.kml+xml; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$name.'"']);
        }

        return response()->view('tracking.route', compact('employee', 'from', 'to', 'minStop', 'route', 'title'));
    }
}
