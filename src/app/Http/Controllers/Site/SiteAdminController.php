<?php

namespace App\Http\Controllers\Site;

use App\Domain\Audit\AuditLogger;
use App\Domain\Messaging\MessageService;
use App\Domain\Site\SiteService;
use App\Http\Controllers\Controller;
use App\Integration\WhatsApp\WhatsAppClient;
use App\Models\MessageTemplate;
use App\Models\SiteRequest;
use App\Models\SiteSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** 2.11 · Administración del sitio público y bandeja de solicitudes. */
class SiteAdminController extends Controller
{
    public function requests(Request $request): View
    {
        $status = $request->query('estado', 'new');
        $status = $status === 'todas' || array_key_exists($status, SiteRequest::STATUSES) ? $status : 'new';

        return view('site.requests', [
            'requests' => SiteRequest::query()->with('handler')->when($status !== 'todas', fn ($q) => $q->where('status', $status))
                ->latest('id')->paginate(30)->withQueryString(),
            'status' => $status,
            'counts' => SiteRequest::query()->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    public function show(SiteRequest $siteRequest): View
    {
        MessageService::ensureDefaults();

        return view('site.request', [
            'r' => $siteRequest->load('handler'),
            'whatsapp' => [
                'action' => route('site.requests.whatsapp', $siteRequest), 'phone' => $siteRequest->phone,
                'templates' => MessageTemplate::where('active', true)->orderBy('id')->get(),
                'vars' => MessageService::companyVars() + ['cliente' => explode(' ', trim($siteRequest->name))[0]],
                'preferred' => 'solicitud', 'api' => app(WhatsAppClient::class)->enabled(),
            ],
        ]);
    }

    public function update(Request $request, SiteService $site, SiteRequest $siteRequest): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(array_keys(SiteRequest::STATUSES))], 'notes' => ['nullable', 'string', 'max:1000']]);
        $site->update($request->user(), $siteRequest, $data['status'], $data['notes'] ?? null);

        return back()->with('status', 'Solicitud actualizada.');
    }

    public function settings(): View
    {
        return view('site.settings', ['site' => SiteSetting::current()]);
    }

    public function saveSettings(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['boolean'],
            'company' => ['required', 'string', 'max:80'], 'legal_name' => ['nullable', 'string', 'max:120'],
            'tagline' => ['required', 'string', 'max:160'], 'intro' => ['nullable', 'string', 'max:600'],
            'services' => ['nullable', 'string', 'max:300'], 'coverage_text' => ['nullable', 'string', 'max:300'],
            'phone' => ['nullable', 'string', 'max:30'], 'whatsapp' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:190'],
            'address' => ['nullable', 'string', 'max:200'], 'hours' => ['nullable', 'string', 'max:120'],
            'plans' => ['array', 'max:8'],
            'plans.*.name' => ['nullable', 'string', 'max:60'], 'plans.*.speed' => ['nullable', 'string', 'max:40'],
            'plans.*.price' => ['nullable', 'string', 'max:40'], 'plans.*.features' => ['nullable', 'string', 'max:200'],
        ]);
        $content = collect($data)->except(['enabled', 'plans'])->map(fn ($v) => is_string($v) ? trim($v) : $v)->all();
        $content['plans'] = collect($data['plans'] ?? [])->filter(fn ($p) => trim((string) ($p['name'] ?? '')) !== '')
            ->map(fn ($p) => array_map(fn ($v) => trim((string) $v), $p + ['speed' => '', 'price' => '', 'features' => '']))->values()->all();
        $s = SiteSetting::query()->orderBy('id')->first() ?? new SiteSetting();
        $before = ['enabled' => (bool) $s->enabled];
        $s->fill(['enabled' => (bool) ($data['enabled'] ?? false), 'content' => $content, 'updated_by' => $request->user()->id])->save();
        $audit->record('site.settings_updated', $request->user(), $s, $before, ['enabled' => $s->enabled]);

        return back()->with('status', 'Sitio guardado'.($s->enabled ? ' y publicado.' : ' (apagado: solo usted lo ve).'));
    }
}
