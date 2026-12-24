<?php

namespace App\Http\Controllers\Recruitment;

use App\Domain\Audit\AuditLogger;
use App\Domain\Recruitment\Assessments;
use App\Domain\Recruitment\Instrument;
use App\Http\Controllers\Controller;
use App\Models\Recruitment\Assessment;
use App\Models\Recruitment\Candidate;
use App\Models\Recruitment\TestVersion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** 2.45 · Selección de personal: crear enlaces de evaluación, seguirlos y ver o imprimir los resultados. */
class RecruitmentController extends Controller
{
    public function __construct(private readonly Assessments $assessments)
    {
    }

    public function index(Request $request): View
    {
        $this->assessments->expireOverdue();
        $q = trim((string) $request->query('q', ''));
        $status = (string) $request->query('estado', '');
        $list = Assessment::with(['candidate', 'version.test'])
            ->when($status !== '', fn ($w) => $w->where('status', $status))
            ->when($q !== '', fn ($w) => $w->whereHas('candidate', fn ($c) => $c->where('name', 'like', '%'.$q.'%')->orWhere('code', 'like', '%'.$q.'%')->orWhere('position', 'like', '%'.$q.'%')))
            ->orderByDesc('id')->paginate(30)->withQueryString();
        $versions = TestVersion::with('test')->where('status', 'published')->whereHas('test', fn ($t) => $t->where('is_active', true))->get()->sortBy(fn ($v) => $v->test->name);

        return view('recruitment.index', ['list' => $list, 'versions' => $versions, 'q' => $q, 'status' => $status]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'code' => ['nullable', 'digits:6'],
            'position' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:190'],
            'test_version_id' => ['required', 'integer', 'exists:recruitment_test_versions,id'],
        ], ['code.digits' => 'El código debe tener 6 dígitos.']);
        $version = TestVersion::findOrFail($data['test_version_id']);
        $code = $data['code'] ?? null;
        $candidate = ($code ? Candidate::where('code', $code)->where('name', $data['name'])->first() : null)
            ?? Candidate::create(['name' => trim($data['name']), 'code' => $code ?? self::freeCode(), 'position' => $data['position'] ?? null,
                'phone' => $data['phone'] ?? null, 'email' => $data['email'] ?? null, 'created_by' => $request->user()->id]);
        try {
            $a = $this->assessments->create($request->user(), $candidate, $version);
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['test_version_id' => $e->getMessage()]);
        }

        return redirect()->route('recruitment.index')->with('created', $a->id)->with('status', 'Enlace creado para '.$candidate->name.'.');
    }

    public function show(Assessment $assessment): View
    {
        $this->assessments->expireIfOverdue($assessment);
        $assessment->load(['candidate', 'version.test', 'creator']);
        if ($assessment->isFinished() && ! $assessment->result) {
            $this->assessments->grade($assessment);
        }

        return view('recruitment.report', ['a' => $assessment, 'd' => $assessment->version->definition, 'items' => Instrument::itemsById($assessment->version->definition)]);
    }

    public function cancel(Request $request, Assessment $assessment): RedirectResponse
    {
        try {
            $this->assessments->cancel($request->user(), $assessment);
        } catch (\DomainException $e) {
            return back()->withErrors(['estado' => $e->getMessage()]);
        }

        return back()->with('status', 'Evaluación anulada: el enlace ya no funciona.');
    }

    /** Enlace que se le envía al candidato (la página pública si está configurada; si no, la del portal). */
    public static function linkFor(Assessment $a): string
    {
        $public = rtrim((string) config('portalkn.recruitment.public_url'), '/');

        return $public !== '' ? $public.'/candidato/'.$a->token : route('recruitment.take', $a->token);
    }

    private static function freeCode(): string
    {
        do {
            $c = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
        } while (Candidate::where('code', $c)->exists());

        return $c;
    }
}
