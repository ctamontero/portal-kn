<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Teléfonos con la app de técnicos conectada. Revocar corta el acceso de ese teléfono al instante. */
class DeviceController extends Controller
{
    public function index(Request $request): View
    {
        $show = $request->query('estado', 'activos');
        $devices = DeviceToken::with('user')
            ->when($show === 'activos', fn ($q) => $q->whereNull('revoked_at'))
            ->orderByRaw('revoked_at IS NULL DESC')->orderByDesc('last_used_at')->paginate(50)->withQueryString();

        return view('admin.devices.index', ['devices' => $devices, 'show' => $show,
            'pushEnabled' => app(\App\Integration\Push\PushNotifier::class)->enabled()]);
    }

    public function revoke(Request $request, DeviceToken $device, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        if ($device->user && $device->user->isSuperuser() && ! $request->user()->isSuperuser()) {
            return back()->withErrors(['access' => 'Solo un superusuario puede revocar el teléfono de otro superusuario.']);
        }
        if ($device->isActive()) {
            $device->forceFill(['revoked_at' => now(), 'revoked_by' => $request->user()->id, 'fcm_token' => null])->save();
            $audit->record('devices.revoked', $request->user(), $device, null,
                ['user' => $device->user?->username, 'device' => $device->name], $data['reason']);
        }

        return redirect()->route('admin.devices.index')->with('status', 'Teléfono desconectado. Deberá iniciar sesión de nuevo en la app.');
    }
}
