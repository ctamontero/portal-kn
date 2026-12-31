<?php

namespace App\Http\Controllers\Ftth;

use App\Domain\Ftth\FtthNetwork;
use App\Domain\Ftth\FtthService;
use App\Domain\Identity\AccessControlException;
use App\Http\Controllers\Controller;
use App\Models\FtthElement;
use App\Models\FtthPhoto;
use App\Models\FtthProject;
use App\Models\FtthSetting;
use App\Models\FtthSplice;
use App\Models\FtthStrand;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** 2.25 · Registro de la red (editor web y app) y documentación: despliegues, hilos, empalmes, fotos, diagrama. */
class NetworkController extends Controller
{
    public function __construct(private readonly FtthNetwork $network, private readonly FtthService $ftth) {}

    /* ------------------------------------------------------------------ editor */

    public function editor(Request $request): View
    {
        $s = FtthSetting::current();
        $types = collect(FtthElement::UNIT_TYPES)->map(fn ($t) => ['key' => $t, 'label' => FtthElement::TYPES[$t], 'color' => FtthElement::COLORS[$t],
            'ports' => in_array($t, ['nap', 'distribucion', 'odf', 'olt', 'splitter', 'equipo'], true), 'splices' => in_array($t, FtthElement::SPLICE_POINTS, true)])->values();

        return view('ftth.editor', [
            'config' => [
                'center' => [(float) $s->center_lat, (float) $s->center_lng], 'zoom' => (int) $s->zoom,
                'data' => route('ftth.register.data'), 'register' => route('ftth.register.store'), 'show' => route('ftth.elements.show', 0),
                'canView' => $request->user()->hasPermission('ftth.view'),
                'photo' => route('ftth.photos.store', 0), 'snap' => FtthNetwork::SNAP_M,
                'types' => $types, 'cableTypes' => FtthElement::CABLE_TYPES, 'fiberCounts' => FtthElement::FIBER_COUNTS,
                'levels' => FtthElement::LEVELS, 'mountings' => FtthElement::MOUNTINGS, 'statuses' => FtthElement::STATUSES,
                'colors' => FtthElement::COLORS, 'feeders' => array_values(FtthSetting::current()->feederList()),   // 2.40
                'fiberColors' => array_values(FtthElement::FIBER_COLORS),   // 2.41
                'projects' => FtthProject::where('status', '<>', 'done')->orderBy('name')->get(['id', 'code', 'name'])
                    ->map(fn ($p) => ['id' => $p->id, 'label' => $p->label()])->values(),
                'app' => (bool) $request->session()->get('kamsys_app'),
                // 2.26 · caja de herramientas: popup, mover, quitar, modo grabar
                'me' => $request->user()->id, 'manage' => $request->user()->hasPermission('ftth.manage'),
                'element' => route('ftth.register.element', 0), 'batch' => route('ftth.register.batch'),
                'secureUrl' => config('portalkn.secure_url') ? config('portalkn.secure_url').'/ftth/registrar' : null,
                // 2.27 · dentro del Dashboard FTTH (sección «Mapa de red») no se repite la barra de arriba
                'embed' => $request->boolean('embed'), 'dashboard' => route('ftth.dashboard'),
            ],
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate($this->registerRules());
        try {
            $e = $this->network->register($request->user(), $data);
        } catch (AccessControlException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }

        return response()->json([
            'id' => $e->id, 'label' => $e->label(), 'type' => $e->type, 'url' => route('ftth.elements.show', $e),
            'length_m' => $e->length_m, 'poles' => count($e->poles ?? []),
            'from' => $e->fromElement?->label(), 'to' => $e->toElement?->label(),
            'element' => $this->compact($e),
            'message' => $e->typeLabel().' '.$e->label().' registrado'.($e->isCable() ? ': '.$e->length_m.' m'.($e->poles ? ', '.count($e->poles).' postes' : '') : '').'.',
        ], 201);
    }

    /** @return array<string, mixed> */
    private function registerRules(): array
    {
        return [
            'type' => ['required', Rule::in(array_merge(FtthElement::UNIT_TYPES, ['cable']))],
            'project_id' => ['nullable', 'integer', 'exists:ftth_projects,id'],
            'code' => ['nullable', 'string', 'max:80'],
            'name' => ['nullable', 'string', 'max:190'],
            'status' => ['nullable', Rule::in(array_keys(FtthElement::STATUSES))],
            'notes' => ['nullable', 'string', 'max:5000'],
            'address' => ['nullable', 'string', 'max:500'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'captured_with' => ['nullable', 'in:gps,mapa'],
            'points' => ['nullable', 'array', 'max:2000'],
            'points.*' => ['array', 'size:2'],
            'points.*.*' => ['numeric'],
            'snap' => ['nullable', 'boolean'],
            'create_poles' => ['nullable', 'boolean'],
            'snap_m' => ['nullable', 'numeric', 'min:1', 'max:25'],
            'total_ports' => ['nullable', 'integer', 'min:0', 'max:4096'],
            'reserved_ports' => ['nullable', 'integer', 'min:0', 'max:256'],
            'splitter' => ['nullable', 'string', 'max:40'],
            'network_level' => ['nullable', Rule::in(array_keys(FtthElement::LEVELS))],
            'feeder_no' => ['nullable', 'integer', 'min:1', 'max:48'],   // 2.40 · troncal (feeder)
            'strand_no' => ['nullable', 'integer', 'min:1', 'max:144'],   // 2.41 · hilo (color) de la NAP o splitter
            'street' => ['nullable', 'string', 'max:160'],
            'brand' => ['nullable', 'string', 'max:80'],
            'model' => ['nullable', 'string', 'max:80'],
            'cable_type' => ['nullable', Rule::in(array_keys(FtthElement::CABLE_TYPES))],
            'fiber_count' => ['nullable', 'integer', 'min:1', 'max:864'],
            'slack_m' => ['nullable', 'integer', 'min:0', 'max:5000'],
            'splice_capacity' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'mounting' => ['nullable', Rule::in(array_keys(FtthElement::MOUNTINGS))],
        ];
    }

    /** Elemento en el formato compacto del mapa. */
    private function compact(FtthElement $e): array
    {
        return ['id' => $e->id, 'l' => $e->ftth_layer_id, 't' => $e->type, 'n' => $e->label(), 'cd' => $e->code, 's' => $e->status, 'g' => $e->geometry_type,
            'c' => $e->geometry, 'k' => $e->color, 'p' => $e->total_ports ? [0, $e->total_ports, $e->reserved_ports, 'ok'] : null,
            'sp' => $e->splitter, 'm' => $e->length_m, 'cb' => $e->created_by];
    }

    /* ------------------------------------------------------------------ 2.26 · popup: ver, editar, mover, quitar */

    public function element(Request $request, FtthElement $element): JsonResponse
    {
        $e = $element->loadCount(['photos', 'strands']);

        return response()->json([
            'id' => $e->id, 'type' => $e->type, 'type_label' => $e->typeLabel(), 'label' => $e->label(), 'geometry' => $e->geometry_type,
            'url' => $request->user()->hasPermission('ftth.view') ? route('ftth.elements.show', $e) : null,
            'can_edit' => $this->network->canEdit($request->user(), $e),
            'fields' => $e->only(FtthNetwork::EDITABLE),
            'length_m' => $e->length_m, 'latitude' => $e->latitude, 'longitude' => $e->longitude,
            'photos' => $e->photos_count, 'strands' => $e->strands_count,
            'created_by' => $e->creator?->name, 'created_at' => $e->created_at?->format('d/m/Y H:i'),
        ]);
    }

    public function updateElement(Request $request, FtthElement $element): JsonResponse
    {
        $rules = array_intersect_key($this->registerRules(), array_flip(FtthNetwork::EDITABLE));
        $rules['ftth_project_id'] = ['nullable', 'integer', 'exists:ftth_projects,id'];
        $rules['parent_id'] = ['nullable', 'integer', 'exists:ftth_elements,id', Rule::notIn([$element->id])];
        $data = $request->validate($rules);
        try {
            $e = $this->network->updateProps($request->user(), $element, $data);
        } catch (AccessControlException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }

        return response()->json(['element' => $this->compact($e), 'message' => $e->typeLabel().' '.$e->label().' actualizado.']);
    }

    public function moveElement(Request $request, FtthElement $element): JsonResponse
    {
        $data = $request->validate([
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'points' => ['nullable', 'array', 'min:2', 'max:2000'],
            'points.*' => ['array', 'size:2'],
            'points.*.*' => ['numeric'],
        ]);
        try {
            $e = $this->network->move($request->user(), $element, isset($data['latitude']) ? (float) $data['latitude'] : null,
                isset($data['longitude']) ? (float) $data['longitude'] : null, $data['points'] ?? null);
        } catch (AccessControlException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }

        return response()->json(['element' => $this->compact($e), 'message' => $e->typeLabel().' '.$e->label().' movido.']);
    }

    /** 2.53 · Dashboard: unir dos elementos con una fibra (arrastrando de uno a otro con el mouse). */
    public function connect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from_id' => ['required', 'integer', 'exists:ftth_elements,id'], 'to_id' => ['required', 'integer', 'exists:ftth_elements,id', 'different:from_id'],
            'code' => ['nullable', 'string', 'max:80'], 'name' => ['nullable', 'string', 'max:190'],
            'cable_type' => ['nullable', Rule::in(array_keys(FtthElement::CABLE_TYPES))], 'fiber_count' => ['nullable', 'integer', 'min:1', 'max:864'],
            'network_level' => ['nullable', Rule::in(array_keys(FtthElement::LEVELS))], 'allow_parallel' => ['nullable', 'boolean'],
        ]);
        try {
            $c = $this->network->connect($request->user(), FtthElement::findOrFail($data['from_id']), FtthElement::findOrFail($data['to_id']), $data);
        } catch (AccessControlException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }

        return response()->json(['element' => $this->compact($c), 'id' => $c->id,
            'message' => 'Fibra '.$c->label().' creada: '.$c->fromElement?->label().' → '.$c->toElement?->label().' ('.$c->length_m.' m en línea recta).'], 201);
    }

    public function destroyElement(Request $request, FtthElement $element): JsonResponse
    {
        $label = $element->typeLabel().' '.$element->label();
        try {
            $this->network->remove($request->user(), $element);
        } catch (AccessControlException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }

        return response()->json(['message' => $label.' eliminado.']);
    }

    /** Modo grabar: todo lo marcado en el recorrido, de una vez (todo o nada). */
    public function registerBatch(Request $request): JsonResponse
    {
        $request->validate(['items' => ['required', 'array', 'min:1', 'max:500']]);
        $items = [];
        foreach (array_values((array) $request->input('items')) as $i => $item) {
            $v = Validator::make(is_array($item) ? $item : [], $this->registerRules());
            if ($v->fails()) {
                return response()->json(['message' => '#'.($i + 1).': '.$v->errors()->first()], 422);
            }
            $items[] = $v->validated();
        }
        try {
            $saved = $this->network->registerMany($request->user(), $items);
        } catch (AccessControlException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }

        return response()->json([
            'elements' => array_map(fn (FtthElement $e) => $this->compact($e), $saved),
            'message' => count($saved).' elemento(s) guardado(s).',
        ], 201);
    }

    /* ------------------------------------------------------------------ fotos */

    public function storePhoto(Request $request, FtthElement $element): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'photo' => ['required', 'file', 'image', 'max:15360'],
            'caption' => ['nullable', 'string', 'max:190'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);
        $photo = $this->network->addPhoto($request->user(), $element, $request->file('photo'), $data['caption'] ?? null,
            isset($data['latitude']) ? (float) $data['latitude'] : null, isset($data['longitude']) ? (float) $data['longitude'] : null);

        return $request->expectsJson() ? response()->json(['id' => $photo->id], 201) : back()->with('status', 'Foto agregada.');
    }

    public function photo(FtthPhoto $photo): Response
    {
        abort_unless(Storage::disk('local')->exists($photo->path), 404);

        return response()->file(Storage::disk('local')->path($photo->path), ['Cache-Control' => 'private, max-age=86400']);
    }

    public function destroyPhoto(Request $request, FtthPhoto $photo): RedirectResponse
    {
        $this->network->deletePhoto($request->user(), $photo);

        return back()->with('status', 'Foto eliminada.');
    }

    /* ------------------------------------------------------------------ hilos y empalmes */

    public function strand(Request $request, FtthStrand $strand): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(FtthStrand::STATUSES))],
            'destination' => ['nullable', 'string', 'max:190'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        $this->network->updateStrand($request->user(), $strand, $data);

        return back()->with('status', "Hilo {$strand->number} actualizado.");
    }

    public function storeSplice(Request $request, FtthElement $element): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(FtthSplice::KINDS))],
            'in_cable_id' => ['nullable', 'integer'], 'in_strand' => ['nullable', 'integer', 'min:1', 'max:864'],
            'out_cable_id' => ['nullable', 'integer'], 'out_strand' => ['nullable', 'integer', 'min:1', 'max:864'],
            'tray' => ['nullable', 'integer', 'min:1', 'max:99'], 'loss_db' => ['nullable', 'numeric'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        try {
            $this->network->addSplice($request->user(), $element, $data);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['splice' => $e->getMessage()]);
        }

        return back()->with('status', 'Empalme registrado.');
    }

    /** 2.41 · Derivar varios hilos de una vez (automático o eligiendo los colores libres). */
    public function deriveSplices(Request $request, FtthElement $element): RedirectResponse
    {
        $data = $request->validate([
            'in_cable_id' => ['required', 'integer'], 'out_cable_id' => ['required', 'integer'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:144'], 'mode' => ['required', Rule::in(['auto', 'manual'])],
            'strands' => ['nullable', 'array'], 'strands.*' => ['integer', 'min:1', 'max:864'],
            'kind' => ['nullable', Rule::in(array_keys(FtthSplice::KINDS))],
        ], [], ['in_cable_id' => 'cable que entra', 'out_cable_id' => 'cable que sale', 'quantity' => 'cantidad de hilos']);
        if (! $element->isSplicePoint()) {
            return back()->withErrors(['derive' => 'Aquí no se registran empalmes.']);
        }
        if ($data['mode'] === 'manual' && empty($data['strands'])) {
            return back()->withInput()->withErrors(['derive' => 'Marque los colores (hilos) que siguen.']);
        }
        try {
            $pairs = $this->network->deriveStrands($request->user(), $element, (int) $data['in_cable_id'], (int) $data['out_cable_id'],
                (int) ($data['quantity'] ?? 0), $data['mode'] === 'manual' ? $data['strands'] : null, $data['kind'] ?? null);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['derive' => $e->getMessage()]);
        }
        $txt = collect($pairs)->map(fn ($p) => $p[0].' ('.FtthElement::fiberColor($p[0])[0].') → '.$p[1])->implode(', ');

        return back()->with('status', count($pairs).' hilo(s) derivado(s): '.$txt.'.');
    }

    public function destroySplice(Request $request, FtthSplice $splice): RedirectResponse
    {
        $this->network->deleteSplice($request->user(), $splice);

        return back()->with('status', 'Empalme eliminado.');
    }

    /* ------------------------------------------------------------------ documentación */

    public function docs(): View
    {
        $projects = FtthProject::withCount('elements')->orderByRaw("case status when 'building' then 0 when 'planned' then 1 else 2 end")->orderBy('name')->get();
        $all = $this->network->elements(null);

        return view('ftth.docs.index', ['projects' => $projects, 'summary' => $this->network->summary($all), 'unassigned' => $all->whereNull('ftth_project_id')->count()]);
    }

    public function project(Request $request, string $project): View
    {
        $p = $project === 'red' ? null : FtthProject::findOrFail((int) $project);
        $elements = $this->network->elements($p);
        foreach ($elements->where('type', 'cable') as $c) {
            $this->network->ensureStrands($c);
        }

        return view('ftth.docs.project', [
            'project' => $p, 'elements' => $elements, 'summary' => $this->network->summary($elements),
            'materials' => $this->network->materials($elements), 'diagram' => $this->network->diagram($elements),
            'mapData' => $elements->map(fn (FtthElement $e) => ['id' => $e->id, 't' => $e->type, 'n' => $e->label(), 'g' => $e->geometry_type, 'c' => $e->geometry,
                'k' => $e->displayColor()])->values(),
            'showUrl' => route('ftth.elements.show', 0),
            'canManage' => $request->user()->hasPermission('ftth.manage'),
        ]);
    }

    public function diagramSvg(string $project): Response
    {
        $p = $project === 'red' ? null : FtthProject::findOrFail((int) $project);
        $svg = $this->network->diagram($this->network->elements($p)) ?: '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>';

        return response($svg, 200, ['Content-Type' => 'image/svg+xml', 'Content-Disposition' => 'attachment; filename="diagrama-red-'.($p?->code ?: ($p?->id ?? 'completa')).'.svg"']);
    }

    public function storeProject(Request $request): RedirectResponse
    {
        try {
            $p = $this->network->saveProject($request->user(), $request->validate(self::projectRules()));
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['name' => $e->getMessage()]);
        }

        return redirect()->route('ftth.docs.project', $p->id)->with('status', 'Despliegue creado. Elíjalo en «Registrar en la red» para que lo que marque quede en él.');
    }

    public function updateProject(Request $request, FtthProject $project): RedirectResponse
    {
        try {
            $this->network->saveProject($request->user(), $request->validate(self::projectRules()), $project);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['name' => $e->getMessage()]);
        }

        return back()->with('status', 'Despliegue actualizado.');
    }

    /** Asigna elementos sueltos a un despliegue. */
    public function assign(Request $request, FtthProject $project): RedirectResponse
    {
        $ids = $request->validate(['elements' => ['required', 'array', 'max:2000'], 'elements.*' => ['integer']])['elements'];
        $n = FtthElement::whereIn('id', $ids)->update(['ftth_project_id' => $project->id, 'updated_by' => $request->user()->id]);

        return back()->with('status', "{$n} elemento(s) pasados a {$project->label()}.");
    }

    private static function projectRules(): array
    {
        return [
            'code' => ['nullable', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:190'],
            'zone' => ['nullable', 'string', 'max:190'],
            'status' => ['required', Rule::in(array_keys(FtthProject::STATUSES))],
            'started_on' => ['nullable', 'date'],
            'finished_on' => ['nullable', 'date', 'after_or_equal:started_on'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
