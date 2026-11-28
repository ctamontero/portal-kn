<?php

namespace App\Http\Controllers\Site;

use App\Domain\Site\SiteService;
use App\Http\Controllers\Controller;
use App\Models\FtthSetting;
use App\Models\SiteRequest;
use App\Models\SiteSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** 2.11 · Fase 10: sitio público (sin iniciar sesión). Mientras esté apagado, solo lo ve quien lo administra. */
class PublicSiteController extends Controller
{
    public function __construct(private readonly SiteService $site)
    {
    }

    public function home(Request $request): View
    {
        $settings = $this->open($request);
        $ftth = FtthSetting::current();

        return view('site.home', ['site' => $settings, 'c' => $settings->content, 'center' => [$ftth->center_lat, $ftth->center_lng], 'zoom' => $ftth->zoom,
            'sent' => session('site_sent')]);
    }

    public function coverage(Request $request): JsonResponse
    {
        $this->open($request);
        $data = $request->validate(['lat' => ['required', 'numeric', 'between:-90,90'], 'lng' => ['required', 'numeric', 'between:-180,180']]);

        return response()->json($this->site->coverage((float) $data['lat'], (float) $data['lng']));
    }

    public function submit(Request $request): RedirectResponse
    {
        $this->open($request);
        // Trampa para robots: un campo oculto que una persona no llena
        if (filled($request->input('website'))) {
            return redirect()->route('site.home')->with('site_sent', 'ok');
        }
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(SiteRequest::KINDS))],
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^[0-9+()\-\s]{7,30}$/'],
            'email' => ['nullable', 'email', 'max:190'],
            'address' => ['nullable', 'string', 'max:500'],
            'plan' => ['nullable', 'string', 'max:80'],
            'message' => ['nullable', 'string', 'max:2000'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ], [], ['name' => 'nombre', 'phone' => 'teléfono', 'address' => 'dirección', 'message' => 'mensaje']);
        $req = $this->site->submit($data, $request->ip());

        return redirect()->to(route('site.home').'#solicitud')->with('site_sent', $req->code);
    }

    private function open(Request $request): SiteSetting
    {
        $s = SiteSetting::current();
        abort_unless($s->enabled || $request->user()?->hasPermission('site.manage'), 404);

        return $s;
    }
}
