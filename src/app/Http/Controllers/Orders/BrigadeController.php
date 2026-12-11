<?php

namespace App\Http\Controllers\Orders;

use App\Domain\Identity\AccessControlException;
use App\Domain\Orders\Brigades;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/** 2.33 · Brigadas del día (Órdenes → Brigadas del día, y desde la apertura de turno). */
class BrigadeController extends Controller
{
    public function __construct(private readonly Brigades $brigades)
    {
    }

    private function date(Request $request): Carbon
    {
        try {
            return Carbon::parse((string) $request->input('fecha', today()->toDateString()))->startOfDay();
        } catch (\Throwable) {
            return today();
        }
    }

    public function index(Request $request): View
    {
        $date = $this->date($request);
        $list = $this->brigades->forDate($date);

        return view('orders.brigades', [
            'date' => $date, 'brigades' => $list, 'technicians' => $this->brigades->technicians(),
            'editable' => $date->gte(today()), 'rows' => max(4, $list->count() + 2),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $data = $request->validate(['fecha' => ['required', 'date'], 'brigades' => ['nullable', 'array'],
            'brigades.*.leader' => ['nullable', 'integer'], 'brigades.*.members' => ['nullable', 'array'], 'brigades.*.members.*' => ['nullable', 'integer']]);
        $date = Carbon::parse($data['fecha'])->startOfDay();
        try {
            $n = $this->brigades->save($request->user(), $date, $data['brigades'] ?? []);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['brigades' => $e->getMessage()]);
        }

        return redirect()->route('orders.brigades', ['fecha' => $date->toDateString()])->with('status', "Brigadas guardadas: {$n}.");
    }

    public function copy(Request $request): RedirectResponse
    {
        $date = $this->date($request);
        try {
            $n = $this->brigades->copyPrevious($request->user(), $date);
        } catch (AccessControlException $e) {
            return back()->withErrors(['brigades' => $e->getMessage()]);
        }

        return redirect()->route('orders.brigades', ['fecha' => $date->toDateString()])->with('status', "Se copiaron {$n} brigada(s). Revíselas y ajuste quién vino hoy.");
    }
}
