<?php

namespace App\Http\Controllers\Recruitment;

use App\Domain\Audit\AuditLogger;
use App\Domain\Recruitment\Bank;
use App\Domain\Recruitment\Instrument;
use App\Http\Controllers\Controller;
use App\Models\Recruitment\Test;
use App\Models\Recruitment\TestVersion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** 2.45 · Banco de preguntas: pruebas, versiones, borradores editables y publicación. */
class BankController extends Controller
{
    public function __construct(private readonly Bank $bank)
    {
    }

    public function index(): View
    {
        $tests = Test::with(['versions' => fn ($q) => $q->orderByDesc('id'), 'position'])->withCount('versions')->orderBy('name')->get();

        return view('recruitment.bank', ['tests' => $tests, 'positions' => \App\Models\JobPosition::orderBy('sort')->orderBy('name')->get(['id', 'code', 'name'])]);
    }

    public function storeTest(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/', 'unique:recruitment_tests,code'], 'name' => ['required', 'string', 'max:200']]);
        $test = $this->bank->newTest($request->user(), $data['code'], $data['name']);

        return redirect()->route('recruitment.bank.version', $test->versions()->first())->with('status', 'Prueba creada: agregue sus secciones y preguntas, y publíquela.');
    }

    public function importTest(Request $request): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:4096']]);
        $d = json_decode((string) file_get_contents($request->file('file')->getRealPath()), true);
        try {
            $v = $this->bank->importTest($request->user(), is_array($d) ? $d : []);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }

        return redirect()->route('recruitment.bank.version', $v)->with('status', 'Prueba importada como borrador. Revísela y publíquela.');
    }

    public function toggle(Request $request, Test $test): RedirectResponse
    {
        $test->update(['is_active' => ! $test->is_active]);

        return back()->with('status', $test->is_active ? 'Prueba activa: se puede aplicar.' : 'Prueba desactivada: ya no aparece al crear enlaces.');
    }

    public function draft(Request $request, Test $test): RedirectResponse
    {
        return redirect()->route('recruitment.bank.version', $this->bank->draft($request->user(), $test));
    }

    public function version(TestVersion $version): View
    {
        $version->load(['test', 'creator', 'publisher'])->loadCount('assessments');
        $d = $version->definition;

        return view('recruitment.version', ['v' => $version, 'd' => $d, 'max' => Instrument::sectionMax($d), 'total' => Instrument::totalMax($d),
            'errors_list' => $version->status === 'draft' ? Instrument::validate($d) : []]);
    }

    public function settings(Request $request, TestVersion $version): RedirectResponse
    {
        $this->assertDraft($version);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'time_limit_minutes' => ['required', 'integer', 'between:5,240'],
            'shuffle_questions' => ['required', 'in:section,all,none'],
            'shuffle_options' => ['nullable', 'boolean'],
            'sections' => ['required', 'array', 'min:1'],
            'sections.*.id' => ['required', 'string', 'max:4', 'regex:/^[A-Z0-9]+$/'],
            'sections.*.name' => ['required', 'string', 'max:160'],
            'sections.*.min' => ['nullable', 'numeric', 'min:0'],
            'bands' => ['array'],
            'bands.*.min' => ['nullable', 'numeric', 'min:0'],
            'bands.*.label' => ['nullable', 'string', 'max:300'],
            'pairs' => ['nullable', 'string', 'max:500'],
            'gap' => ['required', 'numeric', 'min:0', 'max:100'],
            'note' => ['nullable', 'string', 'max:1000'],
        ], ['sections.*.id.regex' => 'La letra de la sección va en mayúsculas (A, B, C…).']);
        $d = $version->definition;
        $d['title'] = $data['title'];
        $d['time_limit_minutes'] = (int) $data['time_limit_minutes'];
        $d['shuffle'] = ['questions' => $data['shuffle_questions'], 'options' => $request->boolean('shuffle_options')];
        $d['sections'] = [];
        $mins = [];
        foreach ($data['sections'] as $s) {
            $d['sections'][] = ['id' => $s['id'], 'name' => $s['name']];
            if (($s['min'] ?? '') !== '' && $s['min'] !== null) {
                $mins[$s['id']] = (float) $s['min'];
            }
        }
        $d['interpretation']['minimums'] = $mins;
        $d['interpretation']['bands'] = collect($data['bands'] ?? [])->filter(fn ($b) => trim((string) ($b['label'] ?? '')) !== '' && ($b['min'] ?? '') !== '')
            ->map(fn ($b) => ['min' => (float) $b['min'], 'label' => trim($b['label'])])->sortByDesc('min')->values()->all();
        $d['interpretation']['note'] = (string) ($data['note'] ?? '');
        $d['interpretation']['consistency_gap'] = (float) $data['gap'];
        preg_match_all('/(\d+)\s*[-–y,:]\s*(\d+)/u', (string) ($data['pairs'] ?? ''), $m, PREG_SET_ORDER);
        $d['consistency_pairs'] = array_map(fn ($p) => [(int) $p[1], (int) $p[2]], $m);
        $this->bank->save($version, $d);

        return back()->with('status', 'Configuración guardada en el borrador.');
    }

    public function saveItem(Request $request, TestVersion $version): RedirectResponse
    {
        $this->assertDraft($version);
        $data = $request->validate([
            'id' => ['nullable', 'integer', 'min:1'],
            'section' => ['required', 'string', 'max:4'],
            'text' => ['required', 'string', 'max:2000'],
            'critical' => ['nullable', 'boolean'],
            'options' => ['required', 'array', 'min:2', 'max:8'],
            'options.*.text' => ['nullable', 'string', 'max:600'],
            'options.*.score' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);
        $d = $version->definition;
        $opts = [];
        foreach (array_values(array_filter($data['options'], fn ($o) => trim((string) ($o['text'] ?? '')) !== '')) as $i => $o) {
            $opts[] = ['key' => chr(65 + $i), 'text' => trim($o['text']), 'score' => (float) ($o['score'] ?? 0)];
        }
        if (count($opts) < 2) {
            return back()->withInput()->withErrors(['options' => 'Escriba al menos dos opciones.']);
        }
        $id = (int) ($data['id'] ?? 0);
        $item = ['id' => $id, 'section' => $data['section'], 'text' => trim($data['text']), 'critical' => $request->boolean('critical'), 'options' => $opts];
        $pos = collect($d['items'])->search(fn ($it) => (int) $it['id'] === $id);
        if ($id > 0 && $pos !== false) {
            $d['items'][$pos] = $item;
        } else {
            $item['id'] = (int) collect($d['items'])->max('id') + 1;
            $d['items'][] = $item;
        }
        $this->bank->save($version, $d);

        return redirect()->to(route('recruitment.bank.version', $version).'#p'.$item['id'])->with('status', 'Pregunta '.$item['id'].' guardada en el borrador.');
    }

    public function deleteItem(TestVersion $version, int $item): RedirectResponse
    {
        $this->assertDraft($version);
        $d = $version->definition;
        $d['items'] = array_values(array_filter($d['items'], fn ($it) => (int) $it['id'] !== $item));
        $d['consistency_pairs'] = array_values(array_filter($d['consistency_pairs'] ?? [], fn ($p) => ! in_array($item, $p, true)));
        $this->bank->save($version, $d);

        return back()->with('status', 'Pregunta '.$item.' quitada del borrador.');
    }

    public function publish(Request $request, TestVersion $version): RedirectResponse
    {
        $this->assertDraft($version);
        $errors = $this->bank->publish($request->user(), $version, $request->input('notes'));
        if ($errors) {
            return back()->withErrors(['publicar' => 'No se puede publicar: '.implode(' ', $errors)]);
        }

        return redirect()->route('recruitment.bank')->with('status', 'Versión '.$version->version.' publicada. Los enlaces nuevos la usan; las evaluaciones anteriores conservan la suya.');
    }

    public function destroy(TestVersion $version): RedirectResponse
    {
        $this->assertDraft($version);
        $version->delete();

        return redirect()->route('recruitment.bank')->with('status', 'Borrador descartado.');
    }

    public function export(TestVersion $version): Response
    {
        $d = ['code' => $version->test->code, 'version' => $version->version] + $version->definition;

        return response(json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.Str::slug($version->test->code).'-'.$version->version.'.json"',
        ]);
    }

    public function import(Request $request, TestVersion $version, AuditLogger $audit): RedirectResponse
    {
        $this->assertDraft($version);
        $request->validate(['file' => ['required', 'file', 'max:2048']]);
        $d = json_decode((string) file_get_contents($request->file('file')->getRealPath()), true);
        if (! is_array($d) || ! isset($d['items'], $d['sections'])) {
            return back()->withErrors(['file' => 'El archivo no es una prueba válida (JSON con sections e items).']);
        }
        $this->bank->save($version, Bank::normalize($d + ['interpretation' => []]));
        $audit->record('recruitment.version_imported', $request->user(), $version, null, ['items' => count($d['items'])]);

        return back()->with('status', 'Archivo cargado en el borrador. Revíselo y publíquelo.');
    }

    private function assertDraft(TestVersion $v): void
    {
        abort_unless($v->status === 'draft', 422, 'Solo se editan los borradores. Cree una versión nueva.');
    }
}
