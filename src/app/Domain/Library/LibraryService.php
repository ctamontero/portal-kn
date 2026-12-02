<?php

namespace App\Domain\Library;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Integration\Push\PushNotifier;
use App\Models\LibraryAcknowledgment;
use App\Models\LibraryDocument;
use App\Models\LibraryVersion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** 2.11 · Biblioteca: publicar documentos, nuevas versiones, archivar y constancia de lectura. */
class LibraryService
{
    public const MAX_MB = 25;

    public function __construct(private readonly AuditLogger $audit, private readonly PushNotifier $push)
    {
    }

    /**
     * @param  array<string, mixed>  $data  title, code, category, description, audience, roles[], requires_ack
     */
    public function save(User $by, array $data, ?LibraryDocument $doc = null, ?UploadedFile $file = null, ?string $notes = null): LibraryDocument
    {
        $code = isset($data['code']) && trim((string) $data['code']) !== '' ? mb_strtoupper(trim((string) $data['code'])) : null;
        if ($code && LibraryDocument::where('code', $code)->when($doc, fn ($q) => $q->whereKeyNot($doc->id))->exists()) {
            throw new AccessControlException("Ya existe un documento con el código {$code}.");
        }
        $audience = ($data['audience'] ?? 'all') === 'roles' ? 'roles' : 'all';
        $roles = $audience === 'roles' ? array_values(array_unique(array_filter((array) ($data['roles'] ?? [])))) : null;
        if ($audience === 'roles' && ! $roles) {
            throw new AccessControlException('Elija al menos un rol que pueda ver el documento.');
        }
        if (! $doc && ! $file) {
            throw new AccessControlException('Suba el archivo del documento.');
        }

        $doc = DB::transaction(function () use ($by, $data, $doc, $code, $audience, $roles) {
            $before = $doc?->only(['title', 'code', 'category', 'audience', 'roles', 'requires_ack']);
            $doc ??= new LibraryDocument(['created_by' => $by->id, 'status' => 'missing_file', 'version' => 0]);
            $doc->fill([
                'title' => trim((string) $data['title']), 'code' => $code, 'category' => trim((string) $data['category']),
                'description' => isset($data['description']) ? trim((string) $data['description']) ?: null : null,
                'audience' => $audience, 'roles' => $roles, 'requires_ack' => (bool) ($data['requires_ack'] ?? false), 'updated_by' => $by->id,
            ])->save();
            $this->audit->record($before ? 'library.updated' : 'library.created', $by, $doc, $before,
                $doc->only(['title', 'code', 'category', 'audience', 'roles', 'requires_ack']));

            return $doc;
        });

        return $file ? $this->upload($by, $doc, $file, $notes) : $doc;
    }

    /** Sube una versión nueva (la anterior queda en el historial). Quien debía aceptarla, la acepta otra vez. */
    public function upload(User $by, LibraryDocument $doc, UploadedFile $file, ?string $notes = null): LibraryDocument
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, LibraryDocument::EXTENSIONS, true)) {
            throw new AccessControlException('Tipo de archivo no permitido: use PDF, Word, Excel, PowerPoint o imagen.');
        }
        if ($file->getSize() > self::MAX_MB * 1048576) {
            throw new AccessControlException('El archivo pasa de '.self::MAX_MB.' MB.');
        }
        $sha = hash_file('sha256', $file->getRealPath());
        if ($doc->sha256 === $sha) {
            throw new AccessControlException('Ese archivo es igual a la versión actual.');
        }

        return DB::transaction(function () use ($by, $doc, $file, $notes, $ext, $sha) {
            $doc = LibraryDocument::whereKey($doc->id)->lockForUpdate()->firstOrFail();
            $version = $doc->version + 1;
            $path = Storage::disk('local')->putFileAs('library/'.$doc->id, $file, 'v'.$version.'-'.substr($sha, 0, 10).'.'.$ext);
            $name = mb_substr(preg_replace('/[^\pL\pN ._()-]+/u', '_', $file->getClientOriginalName()), 0, 190);
            LibraryVersion::create(['library_document_id' => $doc->id, 'version' => $version, 'file_path' => $path, 'file_name' => $name,
                'mime' => $file->getMimeType(), 'size' => $file->getSize(), 'sha256' => $sha, 'notes' => $notes ? mb_substr($notes, 0, 500) : null,
                'uploaded_by' => $by->id]);
            $doc->forceFill(['version' => $version, 'file_path' => $path, 'file_name' => $name, 'mime' => $file->getMimeType(),
                'size' => $file->getSize(), 'sha256' => $sha, 'status' => 'active', 'published_at' => now(), 'updated_by' => $by->id])->save();
            $this->audit->record('library.version_uploaded', $by, $doc, null, ['version' => $version, 'sha256' => $sha, 'file' => $name]);
            if ($doc->requires_ack) {
                DB::afterCommit(fn () => $this->notify($doc));
            }

            return $doc;
        });
    }

    public function archive(User $by, LibraryDocument $doc, bool $archived): void
    {
        $to = $archived ? 'archived' : ($doc->file_path || $doc->isGuide() ? 'active' : 'missing_file');
        $before = $doc->status;
        $doc->forceFill(['status' => $to, 'updated_by' => $by->id])->save();
        $this->audit->record('library.status_changed', $by, $doc, ['status' => $before], ['status' => $to]);
    }

    public function acknowledge(User $user, LibraryDocument $doc, string $channel = 'web', ?string $ip = null): LibraryAcknowledgment
    {
        if (! $doc->isFor($user) || $doc->status !== 'active' || ! $doc->version) {
            throw new AccessControlException('Ese documento no está disponible.');
        }

        return LibraryAcknowledgment::firstOrCreate(
            ['library_document_id' => $doc->id, 'version' => $doc->version, 'user_id' => $user->id],
            ['channel' => $channel, 'ip' => $ip, 'acknowledged_at' => now()],
        );
    }

    /** Documentos publicados que el usuario aún debe leer y aceptar. */
    public function pendingFor(User $user): int
    {
        return LibraryDocument::query()->where('status', 'active')->where('requires_ack', true)
            ->where(function ($q) use ($user) {
                $q->where('audience', 'all');
                foreach ($user->roles->pluck('slug') as $slug) {
                    $q->orWhereJsonContains('roles', $slug);
                }
            })
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('library_acknowledgments as a')
                ->whereColumn('a.library_document_id', 'library_documents.id')->whereColumn('a.version', 'library_documents.version')
                ->where('a.user_id', $user->id))
            ->count();
    }

    /**
     * Quiénes deben aceptarlo y si ya lo hicieron (versión actual).
     *
     * @return array<int, array{user: User, ack: ?LibraryAcknowledgment}>
     */
    public function report(LibraryDocument $doc): array
    {
        $acks = $doc->acknowledgments()->where('version', $doc->version)->get()->keyBy('user_id');

        return $this->audienceUsers($doc)->map(fn (User $u) => ['user' => $u, 'ack' => $acks->get($u->id)])
            ->sortBy(fn ($r) => [$r['ack'] ? 1 : 0, $r['user']->label()])->values()->all();
    }

    /** @return \Illuminate\Support\Collection<int, User> */
    public function audienceUsers(LibraryDocument $doc): \Illuminate\Support\Collection
    {
        return User::with('roles')->where('is_active', true)->get()
            ->filter(fn (User $u) => $doc->audience !== 'roles' || $u->roles->pluck('slug')->intersect($doc->roles ?? [])->isNotEmpty())
            ->values();
    }

    /* --------------------------- 2.24 · KB: guías interactivas --------------------------- */

    /**
     * Crea o actualiza una guía (pasos con imagen, lista de chequeo, errores comunes y video).
     * Cada guardado es una versión nueva: si pide constancia, se vuelve a aceptar.
     *
     * @param  array<string, mixed>  $data  title, code, section, category, description, audience, roles[], requires_ack, sort,
     *                                       summary, duration, level, tools, checklist, mistakes, steps[i][title|text|tip|warning|image|remove_image]
     * @param  array<int, UploadedFile>  $stepImages  imagen nueva de cada paso (por índice)
     */
    public function saveGuide(User $by, array $data, ?LibraryDocument $doc = null, array $stepImages = [], ?UploadedFile $video = null, bool $removeVideo = false): LibraryDocument
    {
        $code = isset($data['code']) && trim((string) $data['code']) !== '' ? mb_strtoupper(trim((string) $data['code'])) : null;
        if ($code && LibraryDocument::where('code', $code)->when($doc, fn ($q) => $q->whereKeyNot($doc->id))->exists()) {
            throw new AccessControlException("Ya existe un documento con el código {$code}.");
        }
        $audience = ($data['audience'] ?? 'all') === 'roles' ? 'roles' : 'all';
        $roles = $audience === 'roles' ? array_values(array_unique(array_filter((array) ($data['roles'] ?? [])))) : null;
        if ($audience === 'roles' && ! $roles) {
            throw new AccessControlException('Elija al menos un rol que pueda ver la guía.');
        }
        if (! isset(LibraryDocument::SECTIONS[$data['section'] ?? ''])) {
            throw new AccessControlException('Elija la sección del KB.');
        }
        if ($video) {
            $this->checkVideo($video);
        }
        $lines = fn ($v) => array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $v) ?: []), fn ($l) => $l !== ''));

        return DB::transaction(function () use ($by, $data, $doc, $code, $audience, $roles, $stepImages, $video, $removeVideo, $lines) {
            $doc = $doc ? LibraryDocument::whereKey($doc->id)->lockForUpdate()->firstOrFail() : new LibraryDocument(['created_by' => $by->id, 'version' => 0]);
            $creating = ! $doc->exists;
            $doc->fill([
                'title' => trim((string) $data['title']), 'code' => $code, 'kind' => 'guide', 'section' => $data['section'],
                'category' => trim((string) ($data['category'] ?? '')) ?: (LibraryDocument::SECTIONS[$data['section']][0]),
                'sort' => (int) ($data['sort'] ?? 0),
                'description' => isset($data['description']) ? trim((string) $data['description']) ?: null : null,
                'audience' => $audience, 'roles' => $roles, 'requires_ack' => (bool) ($data['requires_ack'] ?? false), 'updated_by' => $by->id,
            ]);
            if ($creating) {
                $doc->status = 'active';
                $doc->save();
            }

            $steps = [];
            foreach (array_values((array) ($data['steps'] ?? [])) as $i => $st) {
                $title = trim((string) ($st['title'] ?? ''));
                $text = trim((string) ($st['text'] ?? ''));
                if ($title === '' && $text === '') {
                    continue;
                }
                $image = ! empty($st['remove_image']) ? null : (isset($st['image']) && $st['image'] !== '' ? (int) $st['image'] : null);
                if ($image && ! $doc->assets()->whereKey($image)->exists()) {
                    $image = null;
                }
                if (isset($stepImages[$i]) && $stepImages[$i] instanceof UploadedFile) {
                    $image = $this->storeAsset($doc, $stepImages[$i])->id;
                }
                $steps[] = array_filter(['title' => mb_substr($title, 0, 160), 'text' => mb_substr($text, 0, 4000), 'image' => $image,
                    'tip' => trim((string) ($st['tip'] ?? '')) ?: null, 'warning' => trim((string) ($st['warning'] ?? '')) ?: null], fn ($v) => $v !== null && $v !== '');
            }
            if (! $steps) {
                throw new AccessControlException('La guía necesita al menos un paso.');
            }
            $mistakes = array_map(function ($l) {
                [$p, $f] = array_pad(array_map('trim', explode('|', $l, 2)), 2, '');

                return ['problem' => $p, 'fix' => $f];
            }, $lines($data['mistakes'] ?? ''));

            $doc->body = array_filter([
                'summary' => trim((string) ($data['summary'] ?? '')) ?: null,
                'duration' => trim((string) ($data['duration'] ?? '')) ?: null,
                'level' => trim((string) ($data['level'] ?? '')) ?: null,
                'tools' => $lines($data['tools'] ?? ''),
                'steps' => $steps,
                'checklist' => $lines($data['checklist'] ?? ''),
                'mistakes' => $mistakes,
            ], fn ($v) => $v !== null && $v !== []);

            if ($removeVideo && $doc->video_path) {
                Storage::disk('local')->delete($doc->video_path);
                $doc->forceFill(['video_path' => null, 'video_name' => null, 'video_mime' => null, 'video_size' => null]);
            }
            if ($video) {
                if ($doc->video_path) {
                    Storage::disk('local')->delete($doc->video_path);
                }
                $ext = strtolower($video->getClientOriginalExtension()) ?: 'mp4';
                $path = Storage::disk('local')->putFileAs('library/'.$doc->id, $video, 'video-'.now()->format('YmdHis').'.'.$ext);
                $doc->forceFill(['video_path' => $path, 'video_name' => mb_substr($video->getClientOriginalName(), 0, 190),
                    'video_mime' => $video->getMimeType() ?: 'video/mp4', 'video_size' => $video->getSize()]);
            }

            $doc->forceFill(['version' => $doc->version + 1, 'status' => $doc->status === 'archived' ? 'archived' : 'active', 'published_at' => now()])->save();
            $this->audit->record($creating ? 'library.guide_created' : 'library.guide_updated', $by, $doc, null,
                ['version' => $doc->version, 'steps' => count($steps), 'video' => (bool) $doc->video_path]);
            if ($doc->requires_ack) {
                DB::afterCommit(fn () => $this->notify($doc));
            }

            return $doc;
        });
    }

    public function storeAsset(LibraryDocument $doc, UploadedFile $file): \App\Models\LibraryAsset
    {
        $mime = $file->getMimeType();
        if (str_ends_with(strtolower($file->getClientOriginalName()), '.svg') && in_array($mime, ['text/plain', 'text/xml', 'application/xml', 'image/svg'], true)) {
            $mime = 'image/svg+xml';
        }
        if (! in_array($mime, \App\Models\LibraryAsset::MIMES, true)) {
            throw new AccessControlException('Imagen no permitida: use JPG, PNG, WEBP, GIF o SVG.');
        }
        if ($file->getSize() > 8 * 1048576) {
            throw new AccessControlException('La imagen pasa de 8 MB.');
        }
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/svg+xml' => 'svg'][$mime];
        $path = Storage::disk('local')->putFileAs('library/'.$doc->id.'/img', $file, bin2hex(random_bytes(8)).'.'.$ext);

        return $doc->assets()->create(['path' => $path, 'name' => mb_substr($file->getClientOriginalName(), 0, 190), 'mime' => $mime, 'size' => $file->getSize()]);
    }

    private function checkVideo(UploadedFile $video): void
    {
        $ext = strtolower($video->getClientOriginalExtension());
        if (! in_array($ext, ['mp4', 'webm', 'mov', 'm4v'], true) || ! str_starts_with((string) $video->getMimeType(), 'video/')) {
            throw new AccessControlException('Video no permitido: use MP4 (recomendado), WEBM o MOV.');
        }
        if ($video->getSize() > LibraryDocument::VIDEO_MB * 1048576) {
            throw new AccessControlException('El video pasa de '.LibraryDocument::VIDEO_MB.' MB: grábelo más corto o en 720p.');
        }
    }

    private function notify(LibraryDocument $doc): void
    {
        foreach ($this->audienceUsers($doc) as $u) {
            try {
                $this->push->toUser($u->id, '📄 Documento para leer', $doc->title.' (versión '.$doc->version.')', ['type' => 'library', 'document_id' => (string) $doc->id], 'avisos');
            } catch (\Throwable) {
                // un aviso fallido no impide publicar
            }
        }
    }
}
