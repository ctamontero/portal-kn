<?php

namespace App\Http\Controllers\Ftth;

use App\Domain\Identity\AccessControlException;
use App\Domain\Audit\AuditLogger;
use App\Domain\Ftth\FtthNetwork;
use App\Http\Controllers\Controller;
use App\Models\FtthElement;
use App\Models\FtthSetting;
use App\Models\FtthSurvey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * 2.28 · «Elementos y Recorridos FTTH» (carpeta dentro de Mapa FTTH) y «Mapeo de elementos FTTH» (solo en la app):
 * el técnico graba el recorrido, marca mangas, cajas NAP, postes…, y al finalizar se guardan en el servidor los datos y los
 * archivos KMZ, KML, CSV y PDF. Se ven y se descargan desde la app y desde el portal web.
 */
class FtthSurveyController extends Controller
{
    private const DIR = 'ftth-recorridos';

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /* ------------------------------------------------------------------ carpeta */

    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $surveys = FtthSurvey::query()->with('user:id,name')
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', '%'.$q.'%')->orWhereHas('user', fn ($u) => $u->where('name', 'like', '%'.$q.'%'))))
            ->latest()->paginate(20)->withQueryString();
        $u = $request->user();

        return view('ftth.surveys.index', [
            'surveys' => $surveys, 'q' => $q,
            'inApp' => (bool) $request->session()->get('kamsys_app'),
            'canMap' => $u->hasPermission('ftth.survey'),
            'canManage' => $u->hasPermission('ftth.manage'),
            'canSeeMap' => $u->hasPermission('ftth.view'),
            'me' => $u->id,
            'settings' => FtthSetting::current(),
        ]);
    }

    public function show(FtthSurvey $survey): JsonResponse
    {
        return response()->json([
            'id' => $survey->id, 'name' => $survey->name, 'items' => $survey->items ?? [], 'track' => $survey->track ?? [],
            'types' => collect(FtthSurvey::TYPES)->mapWithKeys(fn ($t) => [$t => ['label' => FtthSurvey::typeLabel($t), 'color' => FtthElement::COLORS[$t] ?? '#607d8b']]),
        ]);
    }

    public function download(FtthSurvey $survey, string $format): Response
    {
        abort_unless(isset(FtthSurvey::FORMATS[$format]), 404);
        $path = $survey->files[$format] ?? null;
        if (! $path || ! Storage::disk('local')->exists($path)) {
            // si el archivo no se subió, KML y CSV se arman aquí con los datos guardados
            abort_unless(in_array($format, ['kml', 'csv'], true), 404, 'Ese archivo no se guardó con este recorrido.');
            $body = $format === 'kml' ? $this->kml($survey) : $this->csv($survey);

            return response($body, 200, ['Content-Type' => FtthSurvey::FORMATS[$format].'; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$survey->fileBase().'.'.$format.'"']);
        }

        return response()->download(Storage::disk('local')->path($path), $survey->fileBase().'.'.$format, ['Content-Type' => FtthSurvey::FORMATS[$format]]);
    }

    /* ------------------------------------------------------------------ mapeo (app) */

    public function mapeo(Request $request): View
    {
        $s = FtthSetting::current();
        $u = $request->user();

        return view('ftth.surveys.mapeo', ['config' => [
            'user' => $u->name, 'app' => (bool) $request->session()->get('kamsys_app'),
            'center' => [(float) $s->center_lat, (float) $s->center_lng], 'zoom' => (int) $s->zoom,
            'store' => route('ftth.surveys.store'), 'folder' => route('ftth.surveys.index'), 'map' => $u->hasPermission('ftth.view') ? route('ftth.map') : null,
            'data' => $u->hasPermission('ftth.view') ? route('ftth.data') : null,
            'types' => collect(FtthSurvey::TYPES)->map(fn ($t) => ['key' => $t, 'label' => FtthSurvey::typeLabel($t), 'color' => FtthElement::COLORS[$t] ?? '#607d8b'])->values(),
            'csrf' => csrf_token(),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'started_at' => ['nullable', 'integer', 'min:0'],    // milisegundos (reloj del teléfono)
            'finished_at' => ['nullable', 'integer', 'min:0'],
            'duration_s' => ['nullable', 'integer', 'min:0', 'max:864000'],
            'items' => ['nullable', 'string', 'max:2000000'],    // JSON
            'track' => ['nullable', 'string', 'max:8000000'],    // JSON
            'kmz' => ['nullable', 'file', 'max:30720'],
            'kml' => ['nullable', 'file', 'max:30720'],
            'csv' => ['nullable', 'file', 'max:30720'],
            'pdf' => ['nullable', 'file', 'max:30720'],
        ]);
        $items = $this->items(json_decode((string) ($data['items'] ?? '[]'), true));
        $track = $this->track(json_decode((string) ($data['track'] ?? '[]'), true));
        if (! $items && count($track) < 2) {
            return response()->json(['message' => 'El recorrido no tiene elementos ni ruta GPS.'], 422);
        }
        $ms = fn ($v) => $v ? now()->setTimestamp(intdiv((int) $v, 1000)) : null;

        $survey = DB::transaction(function () use ($request, $data, $items, $track, $ms) {
            $s = FtthSurvey::create([
                'name' => trim($data['name']), 'user_id' => $request->user()->id, 'notes' => $data['notes'] ?? null,
                'started_at' => $ms($data['started_at'] ?? null), 'finished_at' => $ms($data['finished_at'] ?? null) ?? now(),
                'duration_s' => (int) ($data['duration_s'] ?? 0), 'distance_m' => (int) round($this->length($track)),
                'element_count' => count($items), 'items' => $items, 'track' => $track,
            ]);
            $files = [];
            foreach (array_keys(FtthSurvey::FORMATS) as $f) {
                $file = $request->file($f);
                if ($file instanceof UploadedFile && $file->isValid()) {
                    $files[$f] = $file->storeAs(self::DIR.'/'.$s->id, $s->fileBase().'.'.$f, 'local');
                }
            }
            $s->forceFill(['files' => $files])->save();

            return $s;
        });
        $this->audit->record('ftth.survey_saved', $request->user(), $survey, null, ['elements' => $survey->element_count, 'm' => $survey->distance_m]);

        return response()->json([
            'id' => $survey->id, 'message' => 'Recorrido guardado en «Elementos y Recorridos FTTH».',
            'folder' => route('ftth.surveys.index').'#r'.$survey->id,
            'files' => collect(array_keys(FtthSurvey::FORMATS))->mapWithKeys(fn ($f) => [$f => route('ftth.surveys.download', [$survey, $f])]),
        ], 201);
    }

    /* ------------------------------------------------------------------ gerencia */

    public function destroy(Request $request, FtthSurvey $survey): RedirectResponse
    {
        $u = $request->user();
        abort_unless($u->hasPermission('ftth.manage') || (int) $survey->user_id === (int) $u->id, 403);
        Storage::disk('local')->deleteDirectory(self::DIR.'/'.$survey->id);
        $this->audit->record('ftth.survey_deleted', $u, $survey, ['name' => $survey->name], null);
        $survey->delete();

        return redirect()->route('ftth.surveys.index')->with('status', 'Recorrido eliminado.');
    }

    /** Pasa los elementos marcados a la red documentada (todo o nada). */
    public function import(Request $request, FtthSurvey $survey, FtthNetwork $network): RedirectResponse
    {
        abort_if($survey->imported_at, 422, 'Este recorrido ya se agregó a la red.');
        $items = collect($survey->items ?? [])->map(fn ($it) => array_filter([
            'type' => $it['type'], 'code' => $it['code'] ?? null, 'latitude' => $it['lat'], 'longitude' => $it['lng'], 'accuracy' => $it['acc'] ?? null,
            'captured_with' => 'gps', 'status' => 'active', 'mounting' => $it['type'] === 'nap' ? 'poste' : null,
        ], fn ($v) => $v !== null))->all();
        if (! $items) {
            return back()->with('error', 'El recorrido no tiene elementos que agregar.');
        }
        try {
            $saved = $network->registerMany($request->user(), $items);
        } catch (AccessControlException $e) {
            return back()->with('error', 'No se agregó nada: '.$e->getMessage());
        }
        $survey->forceFill(['imported_at' => now(), 'imported_by' => $request->user()->id])->save();
        $this->audit->record('ftth.survey_imported', $request->user(), $survey, null, ['elements' => count($saved)]);

        return back()->with('status', count($saved).' elemento(s) agregado(s) a la red desde «'.$survey->name.'».');
    }

    /* ------------------------------------------------------------------ apoyo */

    private function items(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? array_slice($raw, 0, 2000) : [] as $it) {
            if (! is_array($it) || ! in_array($it['type'] ?? null, FtthSurvey::TYPES, true) || ! is_numeric($it['lat'] ?? null) || ! is_numeric($it['lng'] ?? null)) {
                continue;
            }
            $lat = (float) $it['lat'];
            $lng = (float) $it['lng'];
            if (abs($lat) > 90 || abs($lng) > 180) {
                continue;
            }
            $out[] = ['type' => $it['type'], 'code' => isset($it['code']) && $it['code'] !== '' ? mb_substr(mb_strtoupper(trim((string) $it['code'])), 0, 80) : null,
                'lat' => round($lat, 7), 'lng' => round($lng, 7), 'acc' => is_numeric($it['acc'] ?? null) ? (int) round((float) $it['acc']) : null,
                't' => is_numeric($it['t'] ?? null) ? (int) $it['t'] : null];
        }

        return $out;
    }

    private function track(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? array_slice($raw, 0, 100000) : [] as $p) {
            if (is_array($p) && is_numeric($p[0] ?? null) && is_numeric($p[1] ?? null) && abs((float) $p[0]) <= 90 && abs((float) $p[1]) <= 180) {
                $out[] = [round((float) $p[0], 7), round((float) $p[1], 7), is_numeric($p[2] ?? null) ? (int) round((float) $p[2]) : null, is_numeric($p[3] ?? null) ? (int) $p[3] : null];
            }
        }

        return $out;
    }

    private function length(array $track): float
    {
        $m = 0.0;
        for ($i = 1; $i < count($track); $i++) {
            $m += FtthElement::distance($track[$i - 1][0], $track[$i - 1][1], $track[$i][0], $track[$i][1]);
        }

        return $m;
    }

    private function kml(FtthSurvey $s): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $k = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<kml xmlns="http://www.opengis.net/kml/2.2"><Document><name>'.$e($s->name).'</name>';
        $k .= '<Style id="ruta"><LineStyle><color>ff4417ff</color><width>3</width></LineStyle></Style><Folder><name>Elementos</name>';
        foreach ((array) $s->items as $it) {
            $k .= '<Placemark><name>'.$e($it['code'] ?: FtthSurvey::typeLabel($it['type'])).'</name><description>'.$e(FtthSurvey::typeLabel($it['type'])).'</description>'
                .'<Point><coordinates>'.$it['lng'].','.$it['lat'].',0</coordinates></Point></Placemark>';
        }
        $k .= '</Folder>';
        if (count((array) $s->track) > 1) {
            $k .= '<Placemark><name>Recorrido GPS</name><styleUrl>#ruta</styleUrl><LineString><tessellate>1</tessellate><coordinates>'
                .collect($s->track)->map(fn ($p) => $p[1].','.$p[0].',0')->join(' ').'</coordinates></LineString></Placemark>';
        }

        return $k.'</Document></kml>';
    }

    private function csv(FtthSurvey $s): string
    {
        $rows = [['codigo', 'tipo', 'latitud', 'longitud', 'precision_m']];
        foreach ((array) $s->items as $it) {
            $rows[] = [$it['code'] ?? '', FtthSurvey::typeLabel($it['type']), $it['lat'], $it['lng'], $it['acc'] ?? ''];
        }

        return "\u{FEFF}".collect($rows)->map(fn ($r) => collect($r)->map(fn ($v) => preg_match('/[",\n]/', (string) $v) ? '"'.str_replace('"', '""', (string) $v).'"' : (string) $v)->join(','))->join("\r\n")."\r\n";
    }
}
