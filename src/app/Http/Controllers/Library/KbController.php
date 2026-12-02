<?php

namespace App\Http\Controllers\Library;

use App\Domain\Identity\AccessControlException;
use App\Domain\Library\KbImporter;
use App\Domain\Library\LibraryService;
use App\Http\Controllers\Controller;
use App\Models\LibraryAsset;
use App\Models\LibraryDocument;
use App\Models\Role;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** 2.24 · KB: base de conocimiento por secciones, con guías interactivas, videos y los manuales de cada puesto. */
class KbController extends Controller
{
    public function __construct(private readonly LibraryService $library)
    {
    }

    public function index(Request $request): View
    {
        $user = $request->user()->loadMissing('roles');
        $q = trim((string) $request->query('q', ''));
        $docs = LibraryDocument::query()->visibleTo($user)->whereNotNull('section')
            ->when(! $user->hasPermission('library.manage'), fn ($x) => $x->where('status', 'active'))
            ->when($q !== '', fn ($x) => $x->where(fn ($x) => $x->where('title', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%")
                ->orWhere('description', 'like', "%{$q}%")->orWhere('body', 'like', "%{$q}%")))
            ->orderBy('sort')->orderBy('title')->get();

        return view('kb.index', [
            'q' => $q,
            'results' => $q !== '' ? $docs : null,
            'counts' => $docs->groupBy('section')->map->count(),
            'recent' => $q === '' ? $docs->sortByDesc('published_at')->take(6) : collect(),
            'pending' => $this->library->pendingFor($user),
            'canManage' => $user->hasPermission('library.manage'),
        ]);
    }

    public function section(Request $request, string $section): View
    {
        abort_unless(isset(LibraryDocument::SECTIONS[$section]), 404);
        $user = $request->user()->loadMissing('roles');
        $acked = \App\Models\LibraryAcknowledgment::where('user_id', $user->id)->get()->map(fn ($a) => $a->library_document_id.'-'.$a->version)->flip();

        return view('kb.section', [
            'key' => $section,
            'info' => LibraryDocument::SECTIONS[$section],
            'docs' => LibraryDocument::query()->visibleTo($user)->where('section', $section)
                ->when(! $user->hasPermission('library.manage'), fn ($x) => $x->where('status', 'active'))
                ->orderBy('sort')->orderBy('title')->get(),
            'acked' => $acked,
            'canManage' => $user->hasPermission('library.manage'),
        ]);
    }

    public function guide(Request $request, LibraryDocument $document): View|RedirectResponse
    {
        $user = $request->user()->loadMissing('roles');
        abort_unless($document->isFor($user), 404);
        if (! $document->isGuide()) {
            return redirect()->route('library.show', $document);
        }
        $manage = $user->hasPermission('library.manage');

        return view('kb.guide', [
            'document' => $document->load('assets'),
            'ack' => $document->acknowledgedBy($user),
            'canManage' => $manage,
            'report' => $manage && $document->requires_ack && $document->version ? $this->library->report($document) : null,
        ]);
    }

    /** Video con soporte de rangos (se puede adelantar sin descargarlo completo). */
    public function video(Request $request, LibraryDocument $document): BinaryFileResponse
    {
        abort_unless($document->isFor($request->user()->loadMissing('roles')) && $document->video_path && Storage::disk('local')->exists($document->video_path), 404);

        return response()->file(Storage::disk('local')->path($document->video_path), [
            'Content-Type' => $document->video_mime ?: 'video/mp4', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    public function asset(Request $request, LibraryDocument $document, LibraryAsset $asset): BinaryFileResponse
    {
        abort_unless($asset->library_document_id === $document->id && $document->isFor($request->user()->loadMissing('roles')), 404);
        abort_unless(Storage::disk('local')->exists($asset->path), 404);

        return response()->file(Storage::disk('local')->path($asset->path), [
            'Content-Type' => $asset->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=604800',
            // Un SVG no puede ejecutar nada aunque se abra solo.
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox",
        ]);
    }

    /* ------------------------------ gestión ------------------------------ */

    public function create(Request $request): View
    {
        $section = $request->query('seccion');

        return view('kb.form', ['document' => new LibraryDocument(['audience' => 'all', 'kind' => 'guide',
            'section' => isset(LibraryDocument::SECTIONS[$section]) ? $section : 'instalaciones', 'body' => ['steps' => [[], [], []]]]),
            'roles' => Role::orderBy('name')->get()]);
    }

    public function edit(LibraryDocument $document): View
    {
        abort_unless($document->isGuide(), 404);

        return view('kb.form', ['document' => $document->load('assets'), 'roles' => Role::orderBy('name')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request, null);
    }

    public function update(Request $request, LibraryDocument $document): RedirectResponse
    {
        abort_unless($document->isGuide(), 404);

        return $this->save($request, $document);
    }

    private function save(Request $request, ?LibraryDocument $document): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:190'], 'code' => ['nullable', 'string', 'max:60'],
            'section' => ['required', Rule::in(array_keys(LibraryDocument::SECTIONS))], 'sort' => ['nullable', 'integer', 'between:0,999'],
            'description' => ['nullable', 'string', 'max:2000'], 'summary' => ['nullable', 'string', 'max:2000'],
            'duration' => ['nullable', 'string', 'max:40'], 'level' => ['nullable', 'string', 'max:40'],
            'tools' => ['nullable', 'string', 'max:3000'], 'checklist' => ['nullable', 'string', 'max:5000'], 'mistakes' => ['nullable', 'string', 'max:5000'],
            'audience' => ['required', Rule::in(['all', 'roles'])], 'roles' => ['array'], 'roles.*' => ['string', 'exists:roles,slug'],
            'requires_ack' => ['nullable', 'boolean'],
            'steps' => ['array', 'max:60'], 'steps.*.title' => ['nullable', 'string', 'max:160'], 'steps.*.text' => ['nullable', 'string', 'max:4000'],
            'steps.*.tip' => ['nullable', 'string', 'max:500'], 'steps.*.warning' => ['nullable', 'string', 'max:500'],
            'steps.*.image' => ['nullable', 'integer'], 'steps.*.remove_image' => ['nullable', 'boolean'],
            'step_images' => ['array'], 'step_images.*' => ['nullable', 'file', 'max:8192'],
            'video' => ['nullable', 'file', 'max:'.(LibraryDocument::VIDEO_MB * 1024)], 'remove_video' => ['nullable', 'boolean'],
        ]);
        try {
            $doc = $this->library->saveGuide($request->user(), $data, $document, $request->file('step_images', []),
                $request->file('video'), $request->boolean('remove_video'));
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['title' => $e->getMessage()]);
        }

        return redirect()->route('kb.guide', $doc)->with('status', $document ? 'Guía actualizada (versión '.$doc->version.').' : 'Guía publicada.');
    }

    /** Clasificar un documento de la Biblioteca en una sección del KB. */
    public function classify(Request $request, LibraryDocument $document): RedirectResponse
    {
        $data = $request->validate(['section' => ['nullable', Rule::in(array_keys(LibraryDocument::SECTIONS))], 'sort' => ['nullable', 'integer', 'between:0,999']]);
        $document->forceFill(['section' => $data['section'] ?? null, 'sort' => (int) ($data['sort'] ?? 0)])->save();

        return back()->with('status', $document->section ? 'Documento agregado al KB ('.LibraryDocument::SECTIONS[$document->section][0].').' : 'Documento quitado del KB.');
    }

    public function import(Request $request, KbImporter $importer): RedirectResponse
    {
        $request->validate(['package' => ['required', 'file', 'mimes:zip', 'max:'.(LibraryDocument::VIDEO_MB * 1024)], 'update' => ['nullable', 'boolean']]);
        try {
            $r = $importer->import($request->user(), $request->file('package')->getRealPath(), $request->boolean('update'));
        } catch (AccessControlException $e) {
            return back()->withErrors(['package' => $e->getMessage()]);
        }

        return back()->with('status', 'Paquete cargado: '.count($r['created']).' nuevos, '.count($r['updated']).' actualizados, '.count($r['skipped']).' ya existían.');
    }
}
