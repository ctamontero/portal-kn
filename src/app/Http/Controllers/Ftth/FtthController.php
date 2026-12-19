<?php

namespace App\Http\Controllers\Ftth;

use App\Domain\Audit\AuditLogger;
use App\Domain\Ftth\FtthNetwork;
use App\Domain\Ftth\FtthService;
use App\Domain\Ftth\KmlImporter;
use App\Domain\Identity\AccessControlException;
use App\Http\Controllers\Controller;
use App\Models\FtthElement;
use App\Models\FtthImport;
use App\Models\FtthLayer;
use App\Models\FtthPort;
use App\Models\FtthSetting;
use App\Models\WorkOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Operación → Mapa FTTH: mapa, elementos, puertos de las NAP, factibilidad, importación y ajustes. */
class FtthController extends Controller
{
    public function __construct(private readonly FtthService $ftth) {}

    /* ------------------------------ mapa ------------------------------ */

    public function map(Request $request): View
    {
        // 2.31 · ?cerca=lat,lng[&radio=300]: el mapa abre en ese punto con las NAP a ese radio
        $near = null;
        if (preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', (string) $request->query('cerca'), $m)
            && abs((float) $m[1]) <= 90 && abs((float) $m[2]) <= 180) {
            $near = ['lat' => (float) $m[1], 'lng' => (float) $m[2], 'radius' => max(50, min(1000, $request->integer('radio') ?: 300))];
        }

        return view('ftth.map', [
            'settings' => FtthSetting::current(),
            'canManage' => $request->user()->hasPermission('ftth.manage'),
            'counts' => FtthElement::query()->selectRaw('type, count(*) n')->groupBy('type')->pluck('n', 'type'),
            'focus' => $request->integer('elemento') ?: null,
            'near' => $near,
        ]);
    }

    /** 2.31 · NAP a un radio de un punto (por defecto 300 m), con distancia y puertos libres. */
    public function near(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'], 'lng' => ['required', 'numeric', 'between:-180,180'],
            'radio' => ['nullable', 'integer', 'between:50,1000'],
        ]);
        $radius = (int) ($data['radio'] ?? 300);
        $naps = $this->ftth->nearbyNaps((float) $data['lat'], (float) $data['lng'], $radius, 40);

        return response()->json([
            'latitude' => (float) $data['lat'], 'longitude' => (float) $data['lng'], 'radius_m' => $radius,
            'naps' => $naps->map(fn ($n) => $this->ftth->napRow($n))->all(),
            'free_total' => $naps->sum(fn ($n) => $n->status === 'active' ? $n->freePorts() : 0),
        ]);
    }

    public function data(): JsonResponse
    {
        return response()->json($this->ftth->mapData());
    }

    /** Factibilidad por coordenadas («18.45, -69.68», como las copia Google Maps) o por NIC. */
    public function feasibility(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:160'], 'lat' => ['nullable', 'numeric', 'between:-90,90'], 'lng' => ['nullable', 'numeric', 'between:-180,180']]);
        $lat = $data['lat'] ?? null;
        $lng = $data['lng'] ?? null;
        $client = null;
        $q = trim((string) ($data['q'] ?? ''));
        if (($lat === null || $lng === null) && $q !== '') {
            if (preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*[,;\s]\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', $q, $m)) {
                [$lat, $lng] = [(float) $m[1], (float) $m[2]];
            } else {
                $order = WorkOrder::query()->where('nic', $q)->whereNotNull('latitude')->latest('id')->first();
                $port = FtthPort::active()->with('element')->where('nic', $q)->first();
                // 2.16 · también el código o nombre de un elemento (NAP-012, Mufa Andrés…)
                $element = ! $order && ! $port ? FtthElement::whereNotNull('latitude')->where(fn ($w) => $w->where('code', $q)->orWhere('name', $q))->first() : null;
                if ($element) {
                    return response()->json($this->ftth->feasibility((float) $element->latitude, (float) $element->longitude) + ['client' => null, 'element' => $element->label()]);
                }
                if (! $order && ! $port) {
                    return response()->json(['message' => 'No encontré esa dirección, NIC ni elemento. Pruebe con coordenadas, un código Plus o haga clic en el mapa.'], 404);
                }
                $client = ['nic' => $q, 'name' => $order?->client_name ?? $port?->client_name,
                    'connection' => $port ? ['nap' => $port->element?->label(), 'nap_id' => $port->ftth_element_id, 'port' => $port->port] : null];
                if ($order) {
                    [$lat, $lng] = [(float) $order->latitude, (float) $order->longitude];
                } elseif ($port?->element) {
                    [$lat, $lng] = [(float) $port->element->latitude, (float) $port->element->longitude];
                }
            }
        }
        if ($lat === null || $lng === null || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            return response()->json(['message' => 'Indique coordenadas válidas (latitud, longitud) o un NIC.'], 422);
        }

        return response()->json($this->ftth->feasibility((float) $lat, (float) $lng) + ['client' => $client]);
    }

    /* ------------------------------ elementos ------------------------------ */

    public function index(Request $request): View
    {
        $f = $request->validate(['tipo' => ['nullable', Rule::in(array_keys(FtthElement::TYPES))], 'capa' => ['nullable', 'integer'],
            'estado' => ['nullable', Rule::in(array_keys(FtthElement::STATUSES))], 'q' => ['nullable', 'string', 'max:80'], 'puertos' => ['nullable', Rule::in(['ok', 'few', 'full'])]]);
        $query = FtthElement::query()->with('layer')->withCount(['ports as used_ports_count' => fn ($q) => $q->where('status', 'active')])
            ->when($f['tipo'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->when($f['capa'] ?? null, fn ($q, $v) => $q->where('ftth_layer_id', $v))
            ->when($f['estado'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('code', 'like', "%{$v}%")->orWhere('name', 'like', "%{$v}%")->orWhere('address', 'like', "%{$v}%")
                ->orWhereIn('id', FtthPort::active()->where(fn ($p) => $p->where('nic', $v)->orWhere('client_name', 'like', "%{$v}%"))->select('ftth_element_id'))))
            ->orderBy('type')->orderBy('code')->orderBy('name');
        if ($state = $f['puertos'] ?? null) {
            $all = $query->where('type', 'nap')->get()->filter(fn (FtthElement $e) => $e->portState() === $state)->values();
            $elements = new LengthAwarePaginator($all->forPage($request->integer('page', 1), 50), $all->count(), 50, null, ['path' => $request->url(), 'query' => $request->query()]);
        } else {
            $elements = $query->paginate(50)->withQueryString();
        }

        return view('ftth.index', [
            'elements' => $elements,
            'layers' => FtthLayer::orderBy('name')->get(),
            'filters' => $f,
            'canManage' => $request->user()->hasPermission('ftth.manage'),
        ]);
    }

    public function show(Request $request, FtthElement $element): View
    {
        $element->load(['layer', 'ports.order', 'ports.connector', 'ports.releaser', 'project', 'fromElement', 'toElement', 'photos.user',
            'splices.inCable', 'splices.outCable']);
        // 2.25 · hilos con su código de colores (se crean al verlos, también para las fibras importadas de Google Earth)
        if ($element->isCable()) {
            app(FtthNetwork::class)->ensureStrands($element);
            $element->load('strands');
        }
        $office = $request->user()->hasPermission('ftth.manage');
        $near = $element->latitude !== null ? $this->ftth->nearbyNaps((float) $element->latitude, (float) $element->longitude, 600, 6)
            ->reject(fn ($n) => $n->id === $element->id) : collect();

        return view('ftth.show', [
            'element' => $element,
            'active' => $element->ports->where('status', 'active')->keyBy('port'),
            'history' => $element->ports->where('status', 'released')->sortByDesc('released_at')->take(30),
            'free' => $this->ftth->freePortNumbers($element, true),
            'near' => $near,
            'canManage' => $office,
            // 2.25 · cables que llegan o salen de esta caja (para registrar empalmes) y postes de la ruta
            'cablesHere' => $element->isSplicePoint() ? FtthElement::where('type', 'cable')
                ->where(fn ($q) => $q->where('from_element_id', $element->id)->orWhere('to_element_id', $element->id)->orWhere('parent_id', $element->id))
                ->orderBy('code')->get(['id', 'code', 'name', 'type', 'fiber_count']) : collect(),
            'allCables' => $element->isSplicePoint() ? FtthElement::where('type', 'cable')->orderBy('code')->limit(500)->get(['id', 'code', 'name', 'type', 'fiber_count']) : collect(),
            'routePoles' => $element->poles ? FtthElement::whereIn('id', $element->poles)->get(['id', 'code', 'name', 'type'])->sortBy(fn ($p) => array_search($p->id, $element->poles))->values() : collect(),
        ]);
    }

    public function create(Request $request): View
    {
        $type = array_key_exists((string) $request->query('tipo'), FtthElement::TYPES) ? (string) $request->query('tipo') : 'nap';
        $geometry = $request->query('geometria');

        return view('ftth.form', [
            'parents' => $this->parents(),
            'element' => new FtthElement([
                'type' => $type, 'status' => 'active', 'latitude' => $request->query('lat'), 'longitude' => $request->query('lng'),
                'total_ports' => $type === 'nap' ? 16 : null, 'reserved_ports' => 0,
            ]),
            'geometry' => is_string($geometry) && strlen($geometry) < 60000 ? $geometry : null,
            'layers' => FtthLayer::orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        try {
            $element = $this->ftth->saveElement($request->user(), $request->validate(self::rules()));
            app(FtthNetwork::class)->ensureStrands($element);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['type' => $e->getMessage()]);
        }

        return redirect()->route('ftth.elements.show', $element)->with('status', $element->typeLabel().' '.$element->label().' registrado.');
    }

    public function edit(FtthElement $element): View
    {
        return view('ftth.form', ['element' => $element, 'geometry' => null, 'layers' => FtthLayer::orderBy('name')->get(), 'parents' => $this->parents($element)]);
    }

    public function update(Request $request, FtthElement $element): RedirectResponse
    {
        try {
            $this->ftth->saveElement($request->user(), $request->validate(self::rules()), $element);
            app(FtthNetwork::class)->ensureStrands($element->fresh());
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['type' => $e->getMessage()]);
        }

        return redirect()->route('ftth.elements.show', $element)->with('status', 'Cambios guardados.');
    }

    public function destroy(Request $request, FtthElement $element): RedirectResponse
    {
        try {
            $this->ftth->deleteElement($request->user(), $element);
        } catch (AccessControlException $e) {
            return back()->withErrors(['element' => $e->getMessage()]);
        }

        return redirect()->route('ftth.elements.index')->with('status', 'Elemento quitado del mapa.');
    }

    /* ------------------------------ puertos ------------------------------ */

    public function connect(Request $request, FtthElement $element): RedirectResponse
    {
        $data = $request->validate([
            'port' => ['required', 'integer', 'min:1', 'max:999'],
            'nic' => ['nullable', 'string', 'max:60', 'required_without:client_name'],
            'client_name' => ['nullable', 'string', 'max:190'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $order = ($data['nic'] ?? null) ? WorkOrder::where('nic', $data['nic'])->latest('id')->first() : null;
        try {
            $this->ftth->connect($request->user(), $element, (int) $data['port'], $data['nic'] ?? null, $data['client_name'] ?? $order?->client_name, null, $data['notes'] ?? null, true);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['port' => $e->getMessage()]);
        }

        return back()->with('status', 'Cliente conectado al puerto '.$data['port'].'.');
    }

    public function release(Request $request, FtthPort $port): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        try {
            $this->ftth->release($request->user(), $port, $data['reason']);
        } catch (AccessControlException $e) {
            return back()->withErrors(['port' => $e->getMessage()]);
        }

        return back()->with('status', 'Puerto '.$port->port.' liberado.');
    }

    /* ------------------------------ ajustes e importación ------------------------------ */

    public function settings(): View
    {
        return view('ftth.settings', [
            'settings' => FtthSetting::current(),
            'layers' => FtthLayer::withCount('elements')->orderBy('name')->get(),
            'imports' => FtthImport::with(['layer', 'user'])->latest('id')->limit(15)->get(),
            'zip' => class_exists(\ZipArchive::class),
        ]);
    }

    public function saveSettings(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'center_lat' => ['required', 'numeric', 'between:-90,90'], 'center_lng' => ['required', 'numeric', 'between:-180,180'],
            'zoom' => ['required', 'integer', 'between:3,19'],
            'default_service_radius_m' => ['required', 'integer', 'between:20,5000'],
            'nearby_radius_m' => ['required', 'integer', 'between:50,10000'],
            // 2.40 · troncales (feeder): cuántas y cuántos hilos tiene cada una
            'feeder_count' => ['nullable', 'integer', 'between:0,48'],
            'feeder_name' => ['nullable', 'array'], 'feeder_name.*' => ['nullable', 'string', 'max:20'],
            'feeder_strands' => ['nullable', 'array'], 'feeder_strands.*' => ['nullable', 'integer', Rule::in(FtthElement::FIBER_COUNTS)],
        ], [], ['feeder_strands.*' => 'hilos de la troncal']);
        $withFeeders = $request->has('feeder_count');   // un formulario sin la sección de troncales no las toca
        $count = (int) ($data['feeder_count'] ?? 0);
        $feeders = [];
        for ($n = 1; $n <= $count; $n++) {
            $feeders[] = ['no' => $n, 'name' => trim((string) ($data['feeder_name'][$n] ?? '')) ?: 'F'.$n, 'strands' => (int) ($data['feeder_strands'][$n] ?? 12) ?: 12];
        }
        if ($withFeeders) {
            try {
                app(FtthNetwork::class)->applyFeeders($request->user(), $feeders);
            } catch (AccessControlException $e) {
                return back()->withInput()->withErrors(['feeder_count' => $e->getMessage()]);
            }
        }
        unset($data['feeder_count'], $data['feeder_name'], $data['feeder_strands']);
        if ($withFeeders) {
            $data['feeders'] = $feeders;
        }
        $s = FtthSetting::current();
        $before = $s->only(array_keys($data));
        $s->fill($data + ['updated_by' => $request->user()->id])->save();
        $audit->record('ftth.settings_updated', $request->user(), $s, $before, $data);

        return back()->with('status', 'Ajustes del mapa guardados.');
    }

    /** 2.11 · Puertos para todas las NAP que aún no los tienen (por ejemplo, las traídas del portal anterior). */
    public function bulkPorts(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['total_ports' => ['required', 'integer', Rule::in([2, 4, 8, 16, 32, 64])],
            'reserved_ports' => ['required', 'integer', 'min:0', 'max:8'], 'ftth_layer_id' => ['nullable', 'integer', 'exists:ftth_layers,id']]);
        if ($data['reserved_ports'] >= $data['total_ports']) {
            return back()->withErrors(['total_ports' => 'La reserva debe ser menor que los puertos.']);
        }
        $n = FtthElement::query()->where('type', 'nap')->whereNull('total_ports')
            ->when($data['ftth_layer_id'] ?? null, fn ($q, $v) => $q->where('ftth_layer_id', $v))
            ->update(['total_ports' => $data['total_ports'], 'reserved_ports' => $data['reserved_ports'],
                'splitter' => DB::raw("COALESCE(splitter, '1x".$data['total_ports']."')"), 'updated_by' => $request->user()->id, 'updated_at' => now()]);
        $audit->record('ftth.bulk_ports', $request->user(), null, null, $data + ['naps' => $n]);

        return back()->with('status', "Puertos asignados a {$n} NAP.");
    }

    public function layer(Request $request, AuditLogger $audit, FtthLayer $layer): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160', Rule::unique('ftth_layers', 'name')->ignore($layer->id)],
            'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'], 'visible' => ['nullable', 'boolean'],
        ]);
        $before = $layer->only(['name', 'color', 'visible']);
        $layer->fill(['name' => $data['name'], 'color' => strtolower($data['color']), 'visible' => $request->boolean('visible')])->save();
        $audit->record('ftth.layer_updated', $request->user(), $layer, $before, $layer->only(['name', 'color', 'visible']));

        return back()->with('status', 'Capa actualizada.');
    }

    public function destroyLayer(Request $request, FtthLayer $layer): RedirectResponse
    {
        try {
            $n = $this->ftth->deleteLayer($request->user(), $layer, $request->boolean('with_elements'));
        } catch (AccessControlException $e) {
            return back()->withErrors(['layer' => $e->getMessage()]);
        }

        return back()->with('status', 'Capa quitada'.($n ? " con sus {$n} elementos" : '').'.');
    }

    public function upload(Request $request, KmlImporter $importer): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:30720']], [], ['file' => 'archivo']);
        $file = $request->file('file');
        try {
            $token = $importer->preview($file->getRealPath(), $file->getClientOriginalName());
        } catch (AccessControlException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }

        return redirect()->route('ftth.import.preview', $token);
    }

    public function preview(KmlImporter $importer, string $token): View|RedirectResponse
    {
        $preview = $importer->load($token);
        if (! $preview) {
            return redirect()->route('ftth.settings')->withErrors(['file' => 'La vista previa venció: suba el archivo otra vez.']);
        }

        return view('ftth.import', [
            'token' => $token,
            'file' => $preview['file'],
            'groups' => KmlImporter::groups($preview['items']),
            'total' => count($preview['items']),
            'layers' => FtthLayer::orderBy('name')->pluck('name'),
        ]);
    }

    public function import(Request $request, KmlImporter $importer, string $token): RedirectResponse
    {
        $data = $request->validate([
            'layer' => ['nullable', 'string', 'max:160'], 'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'types' => ['array'], 'types.*' => ['string', Rule::in([...array_keys(FtthElement::TYPES), 'skip'])],
        ]);
        if ($request->boolean('discard')) {
            $importer->discard($token);

            return redirect()->route('ftth.settings')->with('status', 'Importación descartada.');
        }
        try {
            $s = $importer->import($request->user(), $token, (string) ($data['layer'] ?? ''), $data['types'] ?? [], $data['color'] ?? null);
        } catch (AccessControlException $e) {
            return redirect()->route('ftth.settings')->withErrors(['file' => $e->getMessage()]);
        }

        return redirect()->route('ftth.map')->with('status', "Importación lista: {$s['created']} nuevos, {$s['updated']} actualizados, {$s['skipped']} sin cambios u omitidos.");
    }

    /** @return array<string, mixed> */
    /** Elementos que pueden alimentar a otro (para el diagrama unifilar). */
    private function parents(?FtthElement $except = null)
    {
        return FtthElement::whereIn('type', ['olt', 'distribucion', 'mufa', 'splitter', 'nap', 'cable'])->where('status', '<>', 'retired')
            ->when($except, fn ($q) => $q->whereKeyNot($except->id))->orderBy('type')->orderBy('code')->orderBy('name')
            ->get(['id', 'type', 'code', 'name']);
    }

    public static function rules(): array
    {
        return [
            'type' => ['required', Rule::in(array_keys(FtthElement::TYPES))],
            'code' => ['nullable', 'string', 'max:80'],
            'name' => ['nullable', 'string', 'max:190'],
            'status' => ['required', Rule::in(array_keys(FtthElement::STATUSES))],
            'ftth_layer_id' => ['nullable', 'integer', 'exists:ftth_layers,id'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'geometry' => ['nullable', 'string', 'max:60000'],
            'total_ports' => ['nullable', 'integer', 'min:0', 'max:256'],
            'reserved_ports' => ['nullable', 'integer', 'min:0', 'max:256'],
            'splitter' => ['nullable', 'string', 'max:40'],
            'service_radius_m' => ['nullable', 'integer', 'min:10', 'max:5000'],
            'address' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:5000'],
            // 2.16 · datos técnicos para el expediente
            'network_level' => ['nullable', Rule::in(array_keys(FtthElement::LEVELS))],
            'feeder_no' => ['nullable', 'integer', 'min:1', 'max:48'],   // 2.40 · troncal (feeder)
            'strand_no' => ['nullable', 'integer', 'min:1', 'max:144'],   // 2.41 · hilo (color) de la NAP o splitter
            'street' => ['nullable', 'string', 'max:160'],
            'parent_id' => ['nullable', 'integer', 'exists:ftth_elements,id'],
            'brand' => ['nullable', 'string', 'max:80'],
            'model' => ['nullable', 'string', 'max:80'],
            'datasheet_url' => ['nullable', 'url', 'max:300'],
            'cable_type' => ['nullable', Rule::in(array_keys(FtthElement::CABLE_TYPES))],
            'fiber_count' => ['nullable', 'integer', 'min:1', 'max:864'],
            'slack_m' => ['nullable', 'integer', 'min:0', 'max:5000'],
            'splice_capacity' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'splices_used' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'installed_at' => ['nullable', 'date', 'before_or_equal:today'],
            'mounting' => ['nullable', Rule::in(array_keys(FtthElement::MOUNTINGS))],
            'ftth_project_id' => ['nullable', 'integer', 'exists:ftth_projects,id'],   // 2.25 · despliegue
        ];
    }
}
