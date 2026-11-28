<?php

namespace App\Domain\Ftth;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Models\FtthElement;
use App\Models\FtthImport;
use App\Models\FtthLayer;
use App\Models\User;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * 2.10 · Importación de Google Earth (KML o KMZ): lee carpetas y marcas (puntos, líneas y polígonos),
 * propone el tipo de cada grupo (NAP, OLT, mufa, poste, ruta de fibra, zona de cobertura…) y, tras la
 * vista previa, crea o actualiza los elementos. Volver a importar el mismo archivo no duplica nada.
 */
class KmlImporter
{
    public const MAX_PLACEMARKS = 20000;

    private const DIR = 'ftth-imports';

    /** Tipos que se identifican por su nombre (código), para actualizar su ubicación al reimportar. */
    private const CODED = ['olt', 'nap', 'distribucion', 'mufa', 'splitter'];

    /** @var array<string, array<string, string>> estilo → color por geometría */
    private array $styles = [];

    /** @var array<string, string> */
    private array $styleMaps = [];

    private array $items = [];

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /* ------------------------------ lectura ------------------------------ */

    /**
     * Lee el archivo y deja la vista previa guardada. Devuelve el identificador de la vista previa.
     */
    public function preview(string $path, string $originalName): string
    {
        $items = $this->parse($path, $originalName);
        if (! $items) {
            throw new AccessControlException('El archivo no tiene puntos, líneas ni polígonos.');
        }
        $this->prune();
        $token = (string) Str::uuid();
        Storage::disk('local')->put(self::DIR.'/'.$token.'.json', json_encode(['file' => $originalName, 'items' => $items], JSON_UNESCAPED_UNICODE));

        return $token;
    }

    /** @return array{file: string, items: array<int, array<string, mixed>>}|null */
    public function load(string $token): ?array
    {
        if (! Str::isUuid($token) || ! Storage::disk('local')->exists(self::DIR.'/'.$token.'.json')) {
            return null;
        }

        return json_decode((string) Storage::disk('local')->get(self::DIR.'/'.$token.'.json'), true) ?: null;
    }

    public function discard(string $token): void
    {
        if (Str::isUuid($token)) {
            Storage::disk('local')->delete(self::DIR.'/'.$token.'.json');
        }
    }

    /**
     * Grupos de la vista previa: carpeta + geometría + tipo propuesto, con ejemplos.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function groups(array $items): array
    {
        $groups = [];
        foreach ($items as $it) {
            $key = self::groupKey($it);
            $groups[$key] ??= ['key' => $key, 'folder' => $it['folder'], 'g' => $it['g'], 'count' => 0, 'examples' => [], 'type' => $it['type']];
            $groups[$key]['count']++;
            if (count($groups[$key]['examples']) < 4 && $it['name']) {
                $groups[$key]['examples'][] = $it['name'];
            }
        }
        uasort($groups, fn ($a, $b) => [$a['folder'], $a['g'], $a['type']] <=> [$b['folder'], $b['g'], $b['type']]);

        return $groups;
    }

    public static function groupKey(array $it): string
    {
        return md5($it['folder'].'|'.$it['g'].'|'.$it['type']);
    }

    /** Tipos permitidos para una geometría. */
    public static function typesFor(string $g): array
    {
        return array_keys(array_filter(FtthElement::TYPES, fn ($label, $type) => in_array(FtthElement::geometryFor($type), [$g, null], true), ARRAY_FILTER_USE_BOTH));
    }

    /** @return array<int, array<string, mixed>> */
    public function parse(string $path, string $originalName): array
    {
        $xml = $this->readXml($path, $originalName);
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $xml)) {
            throw new AccessControlException('El archivo KML no es válido.');
        }
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $ok || ! $dom->documentElement) {
            throw new AccessControlException('No se pudo leer el archivo KML (¿está dañado?).');
        }
        $this->styles = [];
        $this->styleMaps = [];
        $this->items = [];
        $this->readStyles($dom);
        $this->walk($dom->documentElement, []);

        return $this->items;
    }

    private function readXml(string $path, string $name): string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === 'kml') {
            return (string) file_get_contents($path);
        }
        if ($ext !== 'kmz') {
            throw new AccessControlException('Suba un archivo .kml o .kmz de Google Earth.');
        }
        if (! class_exists(\ZipArchive::class)) {
            throw new AccessControlException('El servidor no puede abrir KMZ (falta php-zip). En Google Earth use «Guardar como KML» y suba el .kml.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new AccessControlException('No se pudo abrir el KMZ.');
        }
        try {
            $pick = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat && str_ends_with(strtolower($stat['name']), '.kml')) {
                    if ($pick === null || strtolower(basename($stat['name'])) === 'doc.kml') {
                        $pick = $stat;
                    }
                }
            }
            if (! $pick) {
                throw new AccessControlException('El KMZ no trae ningún KML adentro.');
            }
            if ($pick['size'] > 60 * 1024 * 1024) {
                throw new AccessControlException('El KML dentro del KMZ es demasiado grande.');
            }

            return (string) $zip->getFromIndex($pick['index']);
        } finally {
            $zip->close();
        }
    }

    private function readStyles(DOMDocument $dom): void
    {
        foreach ($dom->getElementsByTagNameNS('*', 'Style') as $style) {
            $id = $style->getAttribute('id');
            if ($id === '') {
                continue;
            }
            $colors = [];
            foreach (['LineStyle' => 'LineString', 'PolyStyle' => 'Polygon', 'IconStyle' => 'Point'] as $tag => $g) {
                $node = $this->child($style, $tag);
                $color = $node ? $this->text($this->child($node, 'color')) : null;
                if ($color && ($hex = self::kmlColor($color))) {
                    $colors[$g] = $hex;
                }
            }
            $this->styles['#'.$id] = $colors;
        }
        foreach ($dom->getElementsByTagNameNS('*', 'StyleMap') as $map) {
            foreach ($this->children($map, 'Pair') as $pair) {
                if ($this->text($this->child($pair, 'key')) === 'normal') {
                    $this->styleMaps['#'.$map->getAttribute('id')] = (string) $this->text($this->child($pair, 'styleUrl'));
                }
            }
        }
    }

    /** aabbggrr (KML) → #rrggbb */
    public static function kmlColor(string $c): ?string
    {
        $c = strtolower(trim($c));

        return preg_match('/^[0-9a-f]{8}$/', $c) ? '#'.substr($c, 6, 2).substr($c, 4, 2).substr($c, 2, 2) : null;
    }

    private function walk(DOMElement $node, array $path): void
    {
        foreach ($node->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = $child->localName;
            if ($tag === 'Folder') {
                $name = $this->text($this->child($child, 'name'));
                $this->walk($child, $name ? [...$path, $name] : $path);
            } elseif ($tag === 'Document') {
                $this->walk($child, $path);
            } elseif ($tag === 'Placemark') {
                $this->placemark($child, $path);
            }
            if (count($this->items) > self::MAX_PLACEMARKS) {
                throw new AccessControlException('El archivo tiene más de '.self::MAX_PLACEMARKS.' elementos: divídalo en partes.');
            }
        }
    }

    private function placemark(DOMElement $pm, array $path): void
    {
        $name = trim((string) $this->text($this->child($pm, 'name')));
        $description = trim(html_entity_decode(strip_tags(str_ireplace(['<br>', '<br/>', '<br />'], "\n", (string) $this->text($this->child($pm, 'description')))), ENT_QUOTES | ENT_HTML5));
        $data = [];
        foreach ($pm->getElementsByTagNameNS('*', 'Data') as $d) {
            $data[$d->getAttribute('name')] = trim((string) $this->text($this->child($d, 'value')));
        }
        foreach ($pm->getElementsByTagNameNS('*', 'SimpleData') as $d) {
            $data[$d->getAttribute('name')] = trim($d->textContent);
        }
        $styleUrl = (string) $this->text($this->child($pm, 'styleUrl'));
        $styleUrl = $this->styleMaps[$styleUrl] ?? $styleUrl;
        $inline = $this->child($pm, 'Style');

        $geometries = [];
        foreach ($pm->getElementsByTagNameNS('*', 'Point') as $p) {
            $pts = $this->coords($p);
            if ($pts) {
                $geometries[] = ['Point', $pts[0]];
            }
        }
        foreach ($pm->getElementsByTagNameNS('*', 'LineString') as $l) {
            $pts = $this->coords($l);
            if (count($pts) >= 2) {
                $geometries[] = ['LineString', $pts];
            }
        }
        foreach ($pm->getElementsByTagNameNS('*', 'Polygon') as $poly) {
            $rings = [];
            foreach (['outerBoundaryIs', 'innerBoundaryIs'] as $b) {
                foreach ($this->children($poly, $b) as $boundary) {
                    $ring = $this->child($boundary, 'LinearRing');
                    $pts = $ring ? $this->coords($ring) : [];
                    if (count($pts) >= 3) {
                        $rings[] = $pts;
                    }
                }
            }
            if ($rings) {
                $geometries[] = ['Polygon', $rings];
            }
        }

        $folder = $path ? implode(' / ', $path) : '(sin carpeta)';
        foreach ($geometries as $i => [$g, $c]) {
            $color = $this->styles[$styleUrl][$g] ?? null;
            if ($inline) {
                $tag = ['LineString' => 'LineStyle', 'Polygon' => 'PolyStyle', 'Point' => 'IconStyle'][$g];
                $node = $this->child($inline, $tag);
                $color = ($node && ($hex = self::kmlColor((string) $this->text($this->child($node, 'color'))))) ? $hex : $color;
            }
            $item = [
                'folder' => mb_substr($folder, 0, 255), 'name' => mb_substr($name.(count($geometries) > 1 ? ' ('.($i + 1).')' : ''), 0, 190),
                'description' => mb_substr($description, 0, 2000), 'g' => $g, 'c' => $c, 'color' => $color,
            ];
            [$item['ports'], $item['splitter']] = self::portsFrom(implode(' | ', [$name, $description, ...array_values($data)]));
            $item['type'] = self::guessType($name, $path, $g);
            $this->items[] = $item;
        }
    }

    /** Tipo propuesto según el nombre/carpeta y la geometría. */
    public static function guessType(string $name, array $folders, string $g): string
    {
        if ($g === 'Polygon') {
            return 'cobertura';
        }
        if ($g === 'LineString') {
            return 'cable';
        }
        // Primero el nombre; si no dice nada, la carpeta más cercana y luego las de arriba
        foreach ([$name, ...array_reverse($folders)] as $text) {
            $type = self::typeFromText($text);
            if ($type !== 'otro') {
                return $type;
            }
        }

        return 'otro';
    }

    private static function typeFromText(string $text): string
    {
        $t = Str::lower(Str::ascii($text));

        return match (true) {
            (bool) preg_match('/\bolt\b/', $t) => 'olt',
            (bool) preg_match('/\b(fdb|fdh|odf|distribucion)\b|caja de distribucion/', $t) => 'distribucion',
            (bool) preg_match('/\b(nap|cto|fat|caja|terminal|tap)\b|\bnap[-_ ]?\d/', $t) => 'nap',
            (bool) preg_match('/\b(mufa|empalme|manga|splice|cierre)\b/', $t) => 'mufa',
            (bool) preg_match('/\b(splitter|spliter|divisor)\b/', $t) => 'splitter',
            (bool) preg_match('/\b(poste|postes|pole)\b/', $t) => 'poste',
            default => 'otro',
        };
    }

    /** [puertos, splitter] encontrados en el texto («16 puertos», «1x8», «1:16»). */
    public static function portsFrom(string $text): array
    {
        $ports = null;
        $splitter = null;
        if (preg_match('/\b1\s*[x:\/]\s*(2|4|8|16|32|64)\b/i', $text, $m)) {
            $splitter = '1x'.$m[1];
            $ports = (int) $m[1];
        }
        if (preg_match('/\b(\d{1,2})\s*(puertos|ptos|pto|pts|port|ports)\b/i', $text, $m) && (int) $m[1] > 0 && (int) $m[1] <= 64) {
            $ports = (int) $m[1];
        }

        return [$ports, $splitter];
    }

    /** @return array<int, array{0: float, 1: float}> */
    private function coords(DOMElement $geom): array
    {
        $node = $this->child($geom, 'coordinates');
        $out = [];
        foreach (preg_split('/\s+/', trim((string) $node?->textContent)) ?: [] as $tuple) {
            $p = explode(',', $tuple);
            if (count($p) >= 2 && is_numeric($p[0]) && is_numeric($p[1])) {
                $lng = (float) $p[0];
                $lat = (float) $p[1];
                if ($lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180) {
                    $out[] = [round($lat, 7), round($lng, 7)];
                }
            }
        }

        return $out;
    }

    private function child(DOMElement $node, string $name): ?DOMElement
    {
        foreach ($node->childNodes as $c) {
            if ($c instanceof DOMElement && $c->localName === $name) {
                return $c;
            }
        }

        return null;
    }

    /** @return array<int, DOMElement> */
    private function children(DOMElement $node, string $name): array
    {
        $out = [];
        foreach ($node->childNodes as $c) {
            if ($c instanceof DOMElement && $c->localName === $name) {
                $out[] = $c;
            }
        }

        return $out;
    }

    private function text(?DOMElement $node): ?string
    {
        return $node ? trim($node->textContent) : null;
    }

    private function prune(): void
    {
        $disk = Storage::disk('local');
        foreach ($disk->files(self::DIR) as $f) {
            if ($disk->lastModified($f) < now()->subDay()->getTimestamp()) {
                $disk->delete($f);
            }
        }
    }

    /* ------------------------------ importación ------------------------------ */

    /**
     * @param  array<string, string>  $types  grupo → tipo (o «skip» para no importar)
     * @return array{created: int, updated: int, skipped: int}
     */
    public function import(User $by, string $token, string $layerName, array $types, ?string $color = null): array
    {
        $preview = $this->load($token);
        if (! $preview) {
            throw new AccessControlException('La vista previa venció: suba el archivo otra vez.');
        }
        $layerName = trim($layerName) ?: pathinfo($preview['file'], PATHINFO_FILENAME);

        $stats = DB::transaction(function () use ($by, $preview, $layerName, $types, $color) {
            $layer = FtthLayer::firstOrCreate(['name' => mb_substr($layerName, 0, 160)],
                ['color' => $color && preg_match('/^#[0-9a-f]{6}$/i', $color) ? strtolower($color) : '#008dd4', 'visible' => true]);
            $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'by_type' => []];
            foreach ($preview['items'] as $it) {
                $type = $types[self::groupKey($it)] ?? $it['type'];
                if ($type === 'skip' || ! in_array($type, self::typesFor($it['g']), true)) {
                    $stats['skipped']++;

                    continue;
                }
                try {
                    $geometry = FtthElement::normalize($it['g'], $it['c']);
                } catch (\InvalidArgumentException) {
                    $stats['skipped']++;

                    continue;
                }
                $fingerprint = hash('sha256', $it['g'].'|'.json_encode($geometry).'|'.Str::lower($it['name']));
                if (FtthElement::where('source_fingerprint', $fingerprint)->exists()) {
                    $stats['skipped']++;

                    continue;
                }
                $code = in_array($type, self::CODED, true) && $it['name'] !== '' ? mb_strtoupper(mb_substr(trim($it['name']), 0, 80)) : null;
                $existing = $code ? FtthElement::where('code', $code)->first() : null;
                if ($existing && $existing->type !== $type) {
                    $existing = null;
                    $code = null;
                }
                $attrs = [
                    'ftth_layer_id' => $layer->id, 'type' => $type, 'geometry_type' => $it['g'], 'geometry' => $geometry,
                    'source_fingerprint' => $fingerprint, 'updated_by' => $by->id,
                ] + FtthElement::derived($it['g'], $geometry);
                if ($existing) {
                    $existing->fill($attrs)->save();
                    $stats['updated']++;
                } else {
                    FtthElement::create($attrs + [
                        'code' => $code, 'name' => $it['name'] ?: null, 'status' => 'active', 'color' => $it['color'],
                        'total_ports' => $type === 'nap' || $type === 'splitter' ? $it['ports'] : null,
                        'splitter' => $it['splitter'], 'notes' => $it['description'] ?: null, 'created_by' => $by->id,
                    ]);
                    $stats['created']++;
                }
                $stats['by_type'][$type] = ($stats['by_type'][$type] ?? 0) + 1;
            }
            FtthImport::create(['file_name' => mb_substr($preview['file'], 0, 255), 'ftth_layer_id' => $layer->id,
                'created_count' => $stats['created'], 'updated_count' => $stats['updated'], 'skipped_count' => $stats['skipped'],
                'summary' => $stats['by_type'], 'user_id' => $by->id]);
            $this->audit->record('ftth.imported', $by, $layer, null, $stats + ['file' => $preview['file']]);

            return $stats;
        });
        $this->discard($token);

        return $stats;
    }
}
