<?php

namespace App\Http\Controllers\Recruitment;

use App\Domain\Audit\AuditLogger;
use App\Domain\Recruitment\Relay;
use App\Http\Controllers\Controller;
use App\Models\Recruitment\Assessment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** 2.45 · Configuraciones → Evaluación pública: dirección, clave, paquete para el hosting, prueba y estado. */
class RelaySettingsController extends Controller
{
    public function edit(): View
    {
        $s = Relay::settings();

        return view('recruitment.relay', ['s' => $s, 'ready' => Relay::enabled($s),
            'waiting' => Assessment::whereIn('relay_state', ['pending', 'pushed'])->whereIn('status', ['created', 'started'])->count()]);
    }

    public function update(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['url' => ['nullable', 'url', 'max:190', 'starts_with:https://'], 'enabled' => ['boolean']],
            ['url.starts_with' => 'La dirección debe empezar por https://']);
        $s = Relay::settings();
        $s->config = array_merge($s->config ?? [], ['url' => rtrim((string) ($data['url'] ?? ''), '/')]);
        if (! $s->secret) {
            $s->secret = Relay::newSecret();
        }
        $s->is_enabled = (bool) ($data['enabled'] ?? false) && ! empty($data['url']);
        $s->updated_by = $request->user()->id;
        $s->save();
        $audit->record('recruitment.relay_updated', $request->user(), $s, null, ['url' => $s->option('url'), 'enabled' => $s->is_enabled]);

        return back()->with('status', 'Guardado.'.($s->is_enabled ? ' Los enlaces nuevos usan la página pública.' : ''));
    }

    public function rotate(Request $request, AuditLogger $audit): RedirectResponse
    {
        $s = Relay::settings();
        $s->secret = Relay::newSecret();
        $s->save();
        $audit->record('recruitment.relay_secret_rotated', $request->user(), $s);

        return back()->with('status', 'Clave nueva generada. Descargue el paquete otra vez y reemplace config.php en el hosting.');
    }

    public function package(Request $request, AuditLogger $audit): Response
    {
        $s = Relay::settings();
        if (! $s->secret) {
            $s->secret = Relay::newSecret();
            $s->save();
        }
        $audit->record('recruitment.relay_package', $request->user(), $s);

        return response(Relay::package(), 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="evaluacion-publica-seleccion.zip"',
            'Cache-Control' => 'no-store']);
    }

    public function test(Relay $relay): RedirectResponse
    {
        try {
            $r = $relay->ping();
        } catch (\Throwable $e) {
            return back()->withErrors(['url' => 'No hubo respuesta correcta: '.$e->getMessage()]);
        }

        return back()->with('status', 'Conexión correcta con la página pública (PHP '.($r['php'] ?? '?').').');
    }

    public function sync(Relay $relay): RedirectResponse
    {
        try {
            $r = $relay->sync();
        } catch (\Throwable $e) {
            Relay::recordError($e->getMessage());

            return back()->withErrors(['url' => $e->getMessage()]);
        }

        return back()->with('status', "Sincronizado: enviadas {$r['pushed']}, recogidas {$r['collected']}.");
    }
}
