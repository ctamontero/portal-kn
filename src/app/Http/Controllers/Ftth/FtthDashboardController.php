<?php

namespace App\Http\Controllers\Ftth;

use App\Domain\Ftth\FtthDashboard;
use App\Domain\Ftth\FtthNetwork;
use App\Http\Controllers\Controller;
use App\Models\FtthElement;
use App\Models\FtthProject;
use App\Models\FtthSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** 2.27 · Dashboard FTTH: une la documentación de la red y el registro en el mapa. */
class FtthDashboardController extends Controller
{
    public function __construct(private readonly FtthDashboard $dashboard, private readonly FtthNetwork $network)
    {
    }

    public function index(Request $request): View
    {
        $u = $request->user();
        $s = FtthSetting::current();
        $canRegister = $u->hasPermission('ftth.manage') || $u->hasPermission('ftth.register');
        $canView = $u->hasPermission('ftth.view');
        $all = $this->network->elements(null);

        return view('ftth.dashboard', ['config' => [
            'user' => $u->name, 'me' => $u->id, 'manage' => $u->hasPermission('ftth.manage'), 'register' => $canRegister, 'view' => $canView,
            'import' => $u->hasPermission('ftth.import'),
            'center' => [(float) $s->center_lat, (float) $s->center_lng], 'zoom' => (int) $s->zoom,
            'types' => collect(FtthElement::TYPES)->map(fn ($l, $k) => ['label' => $l, 'color' => FtthElement::COLORS[$k] ?? '#607d8b'])->all(),
            'statuses' => FtthElement::STATUSES,
            'cableTypes' => FtthElement::CABLE_TYPES, 'levels' => FtthElement::LEVELS,
            'urls' => [
                'data' => route('ftth.dashboard.data'), 'home' => route('dashboard'), 'portal' => route('dashboard'), 'logout' => route('logout'),
                'editor' => $canRegister ? route('ftth.register', ['embed' => 1]) : null,
                'element' => $canRegister ? route('ftth.register.element', 0) : null,
                'connect' => $canRegister ? route('ftth.register.connect') : null,   // 2.53 · conectar arrastrando
                'show' => $canView ? route('ftth.elements.show', 0) : null,
                'docs' => $canView ? route('ftth.docs.manage') : null,
                'project' => $canView ? route('ftth.docs.project', 'red') : null,
                'diagram' => $canView ? route('ftth.docs.diagram', 'red') : null,
                'map' => $canView ? route('ftth.map') : null,
                'dossier' => $u->hasPermission('ftth.import') ? route('ftth.dossier') : null,
                'surveys' => route('ftth.surveys.index'),
            ],
            'projects' => $canView ? $this->dashboard->projects()->map(fn (FtthProject $p) => ['id' => $p->id, 'code' => $p->code, 'name' => $p->name,
                'zone' => $p->zone, 'status' => $p->statusLabel(), 'elements' => $p->elements_count,
                'url' => route('ftth.docs.project', $p->id), 'diagram' => route('ftth.docs.diagram', $p->id)])->values() : [],
            'summary' => $this->network->summary($all),
            'csrf' => csrf_token(),
        ]]);
    }

    public function data(): JsonResponse
    {
        return response()->json($this->dashboard->build());
    }
}
