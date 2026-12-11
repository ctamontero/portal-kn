<?php

namespace App\Http\Controllers\Ftth;

use App\Domain\Ftth\FtthService;
use App\Domain\Ftth\NapChecks;
use App\Domain\Identity\AccessControlException;
use App\Http\Controllers\Controller;
use App\Models\FtthElement;
use App\Models\FtthNapCheck;
use App\Models\FtthPort;
use App\Models\WorkOrder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** 2.35 · Actualizar la caja NAP al cerrar la orden (técnico u oficina) y revisión de diferencias en la oficina. */
class NapCheckController extends Controller
{
    public function __construct(private readonly NapChecks $checks)
    {
    }

    public function store(Request $request, WorkOrder $order): RedirectResponse
    {
        $data = $request->validate(['nap_id' => ['required', 'integer'], 'ports' => ['nullable', 'array'], 'ports.*' => ['nullable', 'string'],
            'condition' => ['nullable', 'string', 'max:20'], 'notes' => ['nullable', 'string', 'max:500']]);
        $nap = FtthElement::where('type', 'nap')->findOrFail($data['nap_id']);
        try {
            $check = $this->checks->record($request->user(), $order, $nap, $data['ports'] ?? [], $data['condition'] ?? null, $data['notes'] ?? null);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['nap' => $e->getMessage()]);
        }

        return redirect()->route('orders.show', $order)->with('status', 'Caja '.$nap->label().' actualizada: '.$check->summary().'.'
            .($check->discrepancies ? ' Hay '.count($check->discrepancies).' diferencia(s) con lo registrado: la oficina las revisará.' : ''));
    }

    /** Oficina: revisiones con diferencias pendientes. */
    public function index(Request $request): View
    {
        $all = $request->boolean('todas');

        return view('ftth.nap-checks', [
            'checks' => FtthNapCheck::with(['element', 'order', 'user'])
                ->when(! $all, fn ($q) => $q->whereNotNull('discrepancies')->whereNull('resolved_at'))
                ->latest('id')->paginate(30)->withQueryString(),
            'all' => $all,
        ]);
    }

    public function release(Request $request, FtthPort $port, FtthService $ftth): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        try {
            $ftth->release($request->user(), $port, $data['reason']);
        } catch (AccessControlException $e) {
            return back()->withErrors(['nap' => $e->getMessage()]);
        }

        return back()->with('status', 'Puerto '.$port->port.' de '.($port->element?->label() ?? 'la NAP').' liberado.');
    }

    public function resolve(Request $request, FtthNapCheck $check): RedirectResponse
    {
        try {
            $this->checks->resolve($request->user(), $check);
        } catch (AccessControlException $e) {
            return back()->withErrors(['nap' => $e->getMessage()]);
        }

        return back()->with('status', 'Revisión de '.($check->element?->label() ?? 'la NAP').' marcada como resuelta.');
    }
}
