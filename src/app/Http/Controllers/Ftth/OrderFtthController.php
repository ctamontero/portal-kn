<?php

namespace App\Http\Controllers\Ftth;

use App\Domain\Ftth\FtthService;
use App\Domain\Identity\AccessControlException;
use App\Http\Controllers\Controller;
use App\Models\FtthElement;
use App\Models\FtthPort;
use App\Models\WorkOrder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** 2.10 · Conectar el cliente de una orden a un puerto de NAP (oficina, o el técnico asignado durante el trabajo). */
class OrderFtthController extends Controller
{
    public function __construct(private readonly FtthService $ftth)
    {
    }

    public function connect(Request $request, WorkOrder $order): RedirectResponse
    {
        abort_unless(FtthService::canConnectOrder($request->user(), $order), 403, 'Solo la oficina o el técnico asignado, con la orden en trabajo.');
        // La pantalla envía «nap-puerto» en un solo campo
        if (preg_match('/^(\d+)-(\d+)$/', (string) $request->input('pick'), $m)) {
            $request->merge(['ftth_element_id' => (int) $m[1], 'port' => (int) $m[2]]);
        }
        $data = $request->validate(['ftth_element_id' => ['required', 'integer'], 'port' => ['required', 'integer', 'min:1', 'max:999']], [],
            ['ftth_element_id' => 'NAP', 'port' => 'puerto']);
        $nap = FtthElement::where('type', 'nap')->findOrFail($data['ftth_element_id']);
        try {
            $this->ftth->connect($request->user(), $nap, (int) $data['port'], null, null, $order, null, $request->user()->hasPermission('ftth.manage'));
        } catch (AccessControlException $e) {
            return back()->withErrors(['ftth' => $e->getMessage()]);
        }

        return back()->with('status', 'Cliente conectado a '.$nap->label().', puerto '.$data['port'].'.');
    }

    public function release(Request $request, WorkOrder $order): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('ftth.manage'), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        $port = FtthPort::active()->where('work_order_id', $order->id)->firstOrFail();
        try {
            $this->ftth->release($request->user(), $port, $data['reason']);
        } catch (AccessControlException $e) {
            return back()->withErrors(['ftth' => $e->getMessage()]);
        }

        return back()->with('status', 'Puerto liberado.');
    }
}
