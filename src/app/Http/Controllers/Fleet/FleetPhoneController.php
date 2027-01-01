<?php

namespace App\Http\Controllers\Fleet;

use App\Domain\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\FleetPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** 2.55 · Teléfonos de la flota y sus códigos de desbloqueo (solo superusuarios). */
class FleetPhoneController extends Controller
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $phones = FleetPhone::query()
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('short_id', 'like', "%{$q}%")->orWhere('fleet_label', 'like', "%{$q}%")))
            ->orderByRaw('fleet_label IS NULL')->orderBy('fleet_label')->orderBy('short_id')->get();
        $this->audit->record('fleet.codes_viewed', $request->user(), null, null, ['phones' => $phones->count()]);

        return view('fleet.phones', ['phones' => $phones, 'q' => $q, 'until' => FleetPhone::validUntil()]);
    }

    public function destroy(Request $request, FleetPhone $phone): RedirectResponse
    {
        $this->audit->record('fleet.phone_removed', $request->user(), null, ['short_id' => $phone->short_id, 'label' => $phone->fleet_label], null);
        $phone->delete();

        return back()->with('status', 'Se quitó el teléfono '.$phone->short_id.' de la lista (vuelve a aparecer cuando Kamsys Agents lo reporte).');
    }

    /** Lo llama Kamsys Agents en cada teléfono gestionado: el MDM le pasa su ID corto y su secreto de emergencia. */
    public function report(Request $request): JsonResponse
    {
        $data = $request->validate([
            'short_id' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9\-]+$/'],
            'secret' => ['required', 'string', 'min:16', 'max:200'],
            'fleet_label' => ['nullable', 'string', 'max:60'],
            'model' => ['nullable', 'string', 'max:120'],
        ]);
        $phone = FleetPhone::firstOrNew(['short_id' => strtoupper($data['short_id'])]);
        $changed = ! $phone->exists || $phone->emergency_secret !== $data['secret'];
        $phone->fill(['emergency_secret' => $data['secret'], 'fleet_label' => $data['fleet_label'] ?: $phone->fleet_label,
            'model' => $data['model'] ?? $phone->model, 'reported_by' => $request->user()->id, 'last_seen_at' => now()])->save();
        if ($changed) {
            $this->audit->record('fleet.phone_reported', $request->user(), null, null, ['short_id' => $phone->short_id, 'label' => $phone->fleet_label]);
        }

        return response()->json(['ok' => true]);
    }
}
