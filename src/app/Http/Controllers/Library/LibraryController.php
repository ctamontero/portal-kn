<?php

namespace App\Http\Controllers\Library;

use App\Domain\Identity\AccessControlException;
use App\Domain\Library\LibraryService;
use App\Http\Controllers\Controller;
use App\Models\LibraryDocument;
use App\Models\LibraryVersion;
use App\Models\Role;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** 2.11 · Biblioteca de documentos: todos ven lo que les toca; la gestión publica y ve quién lo aceptó. */
class LibraryController extends Controller
{
    public function __construct(private readonly LibraryService $library)
    {
    }

    public function index(Request $request): View
    {
        $user = $request->user()->loadMissing('roles');
        $f = $request->validate(['q' => ['nullable', 'string', 'max:80'], 'categoria' => ['nullable', 'string', 'max:80'], 'estado' => ['nullable', Rule::in(array_keys(LibraryDocument::STATUSES))]]);
        $docs = LibraryDocument::query()->visibleTo($user)
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('title', 'like', "%{$v}%")->orWhere('code', 'like', "%{$v}%")))
            ->when($f['categoria'] ?? null, fn ($q, $v) => $q->where('category', $v))
            ->when($f['estado'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->orderBy('category')->orderBy('title')->get();
        $acked = \App\Models\LibraryAcknowledgment::where('user_id', $user->id)->get()
            ->map(fn ($a) => $a->library_document_id.'-'.$a->version)->flip();

        return view('library.index', [
            'groups' => $docs->groupBy('category'),
            'acked' => $acked,
            'filters' => $f,
            'categories' => LibraryDocument::query()->visibleTo($user)->distinct()->orderBy('category')->pluck('category'),
            'canManage' => $user->hasPermission('library.manage'),
            'pending' => $this->library->pendingFor($user),
        ]);
    }

    public function show(Request $request, LibraryDocument $document): View|RedirectResponse
    {
        $user = $request->user()->loadMissing('roles');
        abort_unless($document->isFor($user), 404);
        if ($document->isGuide()) {
            return redirect()->route('kb.guide', $document); // 2.24 · las guías se ven en el KB
        }
        $manage = $user->hasPermission('library.manage');

        return view('library.show', [
            'document' => $document->load(['versions.uploader', 'updater']),
            'ack' => $document->acknowledgedBy($user),
            'canManage' => $manage,
            'report' => $manage && $document->requires_ack && $document->version ? $this->library->report($document) : null,
            'roleNames' => Role::pluck('name', 'slug'),
        ]);
    }

    public function download(Request $request, LibraryDocument $document, ?LibraryVersion $version = null): StreamedResponse
    {
        $user = $request->user()->loadMissing('roles');
        abort_unless($document->isFor($user), 404);
        if ($version) {
            abort_unless($user->hasPermission('library.manage') && $version->library_document_id === $document->id, 404);
        }
        $path = $version?->file_path ?? $document->file_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404);
        $name = $version?->file_name ?? $document->file_name;
        $inline = $request->boolean('ver') && str_ends_with(strtolower((string) $name), '.pdf');

        return Storage::disk('local')->response($path, $name, ['X-Content-Type-Options' => 'nosniff'], $inline ? 'inline' : 'attachment');
    }

    public function acknowledge(Request $request, LibraryDocument $document): RedirectResponse
    {
        try {
            $this->library->acknowledge($request->user()->loadMissing('roles'), $document, 'web', $request->ip());
        } catch (AccessControlException $e) {
            return back()->withErrors(['ack' => $e->getMessage()]);
        }

        return back()->with('status', 'Constancia guardada: leyó y aceptó «'.$document->title.'».');
    }

    /* ------------------------------ gestión ------------------------------ */

    public function create(): View
    {
        return view('library.form', ['document' => new LibraryDocument(['audience' => 'all', 'category' => 'Reglamentos']), 'roles' => Role::orderBy('name')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(self::rules(true));
        try {
            $doc = $this->library->save($request->user(), $data, null, $request->file('file'), $data['notes'] ?? null);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['title' => $e->getMessage()]);
        }

        return redirect()->route('library.show', $doc)->with('status', 'Documento publicado.');
    }

    public function edit(LibraryDocument $document): View|RedirectResponse
    {
        if ($document->isGuide()) {
            return redirect()->route('kb.edit', $document);
        }
        return view('library.form', ['document' => $document, 'roles' => Role::orderBy('name')->get()]);
    }

    public function update(Request $request, LibraryDocument $document): RedirectResponse
    {
        $data = $request->validate(self::rules(false));
        try {
            $this->library->save($request->user(), $data, $document, $request->file('file'), $data['notes'] ?? null);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['title' => $e->getMessage()]);
        }

        return redirect()->route('library.show', $document)->with('status', $request->hasFile('file') ? 'Nueva versión publicada.' : 'Cambios guardados.');
    }

    public function archive(Request $request, LibraryDocument $document): RedirectResponse
    {
        $this->library->archive($request->user(), $document, $request->boolean('archived'));

        return back()->with('status', $request->boolean('archived') ? 'Documento archivado.' : 'Documento publicado de nuevo.');
    }

    /** @return array<string, mixed> */
    private static function rules(bool $creating): array
    {
        return [
            'title' => ['required', 'string', 'max:190'],
            'code' => ['nullable', 'string', 'max:60'],
            'category' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:2000'],
            'audience' => ['required', Rule::in(['all', 'roles'])],
            'roles' => ['array'], 'roles.*' => ['string', 'exists:roles,slug'],
            'requires_ack' => ['nullable', 'boolean'],
            'file' => [$creating ? 'required' : 'nullable', 'file', 'max:'.(LibraryService::MAX_MB * 1024)],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
