<?php

namespace App\Domain\Library;

use App\Domain\Identity\AccessControlException;
use App\Models\LibraryDocument;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use ZipArchive;

/**
 * 2.24 · Importa un paquete del KB (zip con kb.json, imágenes, PDF y videos).
 * El contenido de la empresa viaja en el paquete, no en el código (el repositorio es público).
 * Es idempotente por código: lo que ya existe no se toca, salvo que se pida actualizar.
 */
class KbImporter
{
    public function __construct(private readonly LibraryService $library)
    {
    }

    /** @return array{created: list<string>, updated: list<string>, skipped: list<string>} */
    public function import(User $by, string $zipPath, bool $update = false): array
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new AccessControlException('El paquete no es un zip válido.');
        }
        $dir = storage_path('app/private/kb-import-'.bin2hex(random_bytes(6)));
        @mkdir($dir, 0750, true);
        // Solo se extraen rutas seguras (sin «..» ni rutas absolutas).
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ($name === '' || str_contains($name, '..') || str_starts_with($name, '/') || str_ends_with($name, '/')) {
                continue;
            }
            $target = $dir.'/'.$name;
            @mkdir(dirname($target), 0750, true);
            copy('zip://'.$zipPath.'#'.$name, $target);
        }
        $zip->close();

        try {
            $manifest = json_decode((string) @file_get_contents($dir.'/kb.json'), true);
            if (! is_array($manifest) || ! isset($manifest['items']) || ! is_array($manifest['items'])) {
                throw new AccessControlException('Falta kb.json o no tiene la lista «items».');
            }
            $out = ['created' => [], 'updated' => [], 'skipped' => []];
            foreach ($manifest['items'] as $item) {
                $code = mb_strtoupper(trim((string) ($item['code'] ?? '')));
                if ($code === '') {
                    continue;
                }
                $existing = LibraryDocument::where('code', $code)->first();
                if ($existing && ! $update) {
                    $out['skipped'][] = $code;
                    continue;
                }
                $base = [
                    'title' => (string) $item['title'], 'code' => $code, 'section' => $item['section'] ?? null,
                    'category' => $item['category'] ?? null, 'description' => $item['description'] ?? null, 'sort' => (int) ($item['sort'] ?? 0),
                    'audience' => ! empty($item['roles']) ? 'roles' : 'all', 'roles' => (array) ($item['roles'] ?? []),
                    'requires_ack' => (bool) ($item['requires_ack'] ?? false),
                ];
                if (($item['kind'] ?? 'guide') === 'file') {
                    $file = $this->file($dir, (string) ($item['file'] ?? ''));
                    $doc = $this->library->save($by, array_merge($base, ['category' => $base['category'] ?: 'Manuales']), $existing, $existing && $existing->sha256 === hash_file('sha256', $file->getRealPath()) ? null : $file, 'Paquete KB');
                    $doc->forceFill(['kind' => 'file', 'section' => $base['section'], 'sort' => $base['sort']])->save();
                } else {
                    $doc = $existing ?? null;
                    $images = [];
                    $steps = [];
                    foreach ((array) ($item['steps'] ?? []) as $i => $st) {
                        $steps[$i] = ['title' => $st['title'] ?? '', 'text' => $st['text'] ?? '', 'tip' => $st['tip'] ?? null, 'warning' => $st['warning'] ?? null];
                        if (! empty($st['image'])) {
                            $images[$i] = $this->file($dir, (string) $st['image']);
                        }
                    }
                    $doc = $this->library->saveGuide($by, $base + [
                        'summary' => $item['summary'] ?? null, 'duration' => $item['duration'] ?? null, 'level' => $item['level'] ?? null,
                        'tools' => implode("\n", (array) ($item['tools'] ?? [])),
                        'checklist' => implode("\n", (array) ($item['checklist'] ?? [])),
                        'mistakes' => implode("\n", array_map(fn ($m) => ($m['problem'] ?? '').' | '.($m['fix'] ?? ''), (array) ($item['mistakes'] ?? []))),
                        'steps' => $steps,
                    ], $doc, $images, ! empty($item['video']) ? $this->file($dir, (string) $item['video']) : null);
                }
                $out[$existing ? 'updated' : 'created'][] = $code;
            }

            return $out;
        } finally {
            $this->rmdir($dir);
        }
    }

    private function file(string $dir, string $rel): UploadedFile
    {
        $path = $dir.'/'.ltrim($rel, '/');
        if ($rel === '' || ! is_file($path)) {
            throw new AccessControlException("Falta el archivo «{$rel}» dentro del paquete.");
        }

        return new UploadedFile($path, basename($path), mime_content_type($path) ?: null, null, true);
    }

    private function rmdir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
