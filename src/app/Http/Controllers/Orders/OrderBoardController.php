<?php

namespace App\Http\Controllers\Orders;

use App\Domain\Orders\Brigades;
use App\Domain\Orders\OrderClock;
use App\Http\Controllers\Controller;
use App\Models\EmployeeLocation;
use App\Models\WorkOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 2.34 · Tablero en vivo de las órdenes en ejecución: mapa con la posición real de los técnicos (si quien mira tiene
 * permiso de ver ubicaciones), cada orden en su punto unida a su técnico, y la lista con estado, tiempos y SLA.
 */
class OrderBoardController extends Controller
{
    public function index(): View
    {
        return view('orders.board');
    }

    public function data(Request $request, Brigades $brigades): JsonResponse
    {
        $clock = new OrderClock;
        $orders = WorkOrder::with(['technician', 'members', 'type'])->whereNotNull('assigned_employee_id')
            ->whereIn('status', ['assigned', 'en_route', 'in_progress'])->get();
        $since = fn ($t) => $t ? (int) floor($t->diffInMinutes(now())) : null;
        $list = $orders->map(function (WorkOrder $o) use ($clock, $since) {
            $overdue = $o->isOverdue();
            $unstarted = $o->status === 'assigned' && $clock->isUnstarted($o);

            return [
                'id' => $o->id, 'code' => $o->code, 'client' => $o->client_name ?? $o->title, 'type' => $o->type?->name,
                'address' => trim(implode(' · ', array_filter([$o->address, $o->zone]))),
                'lat' => $o->latitude, 'lng' => $o->longitude, 'status' => $o->status, 'status_label' => $o->statusLabel(),
                'technician_id' => $o->assigned_employee_id, 'crew' => $o->crewLabel(), 'technician' => $o->technician?->fullName(),
                // 2.37 · para ordenar, compartir la ubicación y escribirle al técnico (a la flota que usa ahora)
                'opened_ts' => ($o->opened_at ?? $o->created_at)?->getTimestamp(), 'opened' => ($o->opened_at ?? $o->created_at)?->format('d/m h:i A'),
                'maps_url' => $o->mapsUrl(),
                'whatsapp' => collect([$o->technician])->concat($o->members)->filter()->map(fn ($e) => ['name' => $e->first_name,
                    'fleet' => $e->fleetToday(), 'link' => $e->whatsappLink('Hola '.$e->first_name.', sobre la orden '.$o->code.' ('.($o->client_name ?? $o->title).'): ')])
                    ->filter(fn ($w) => $w['link'])->values(),
                'workers' => collect([$o->assigned_employee_id])->concat($o->members->pluck('id'))->values(),
                'minutes' => $since($o->step_at ?? $o->assigned_at), 'started' => $o->started_at?->format('h:i A'),
                'en_route' => $o->en_route_at?->format('h:i A'), 'due' => $o->due_at?->format('d/m h:i A'),
                'due_minutes' => $o->due_at ? (int) floor(now()->diffInMinutes($o->due_at, false)) : null,
                'overdue' => $overdue, 'unstarted' => $unstarted, 'url' => route('orders.show', $o),
            ];
        })->sortBy(fn ($r) => [$r['overdue'] ? 0 : 1, $r['unstarted'] ? 0 : 1, ['in_progress' => 0, 'en_route' => 1, 'assigned' => 2][$r['status']] ?? 3])->values();

        $techs = [];
        if ($request->user()->hasPermission('locations.view')) {
            foreach ($brigades->technicians() as $e) {
                if (! \App\Domain\Tracking\LocationTracker::canSee($request->user(), $e)) {
                    continue;   // 2.35 · la ubicación de un superusuario solo la ve otro superusuario
                }
                $loc = EmployeeLocation::where('employee_id', $e->id)->where('recorded_at', '>=', today())->orderByDesc('recorded_at')->first();
                if (! $loc) {
                    continue;
                }
                $current = $list->first(fn ($r) => in_array($r['status'], ['in_progress', 'en_route'], true) && $r['workers']->contains($e->id));
                $techs[] = [
                    'id' => $e->id, 'name' => $e->fullName(), 'lat' => $loc->latitude, 'lng' => $loc->longitude, 'acc' => $loc->accuracy,
                    'ago' => (int) floor($loc->recorded_at->diffInMinutes(now())), 'at' => $loc->recorded_at->format('h:i A'),
                    'order_id' => $current['id'] ?? null, 'order_code' => $current['code'] ?? null, 'state' => $current['status'] ?? 'libre',
                    'overdue' => (bool) ($current['overdue'] ?? false),
                    // 2.55 · teléfono (flota) que usa y su recorrido de hoy en vivo
                    'fleet' => $e->fleet_label, 'route_url' => route('people.employees.route', [$e, 'vivo' => 1]),
                ];
            }
        }

        return response()->json([
            'at' => now()->format('h:i:s A'),
            'counts' => [
                'execution' => $list->count(), 'en_route' => $list->where('status', 'en_route')->count(),
                'in_progress' => $list->where('status', 'in_progress')->count(), 'overdue' => $list->where('overdue', true)->count(),
                'unstarted' => $list->where('unstarted', true)->count(),
            ],
            'orders' => $list, 'technicians' => $techs, 'locations' => $request->user()->hasPermission('locations.view'),
        ]);
    }
}
