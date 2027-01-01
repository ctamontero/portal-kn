<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * 2.55 · Mosaicos del mapa servidos por el portal (con caché de 30 días). Los usan los mapas de los teléfonos que no
 * tienen salida directa a Internet (solo Tailscale), como el de Kamsys MDM Admin. Solo capas de Esri y coordenadas válidas.
 */
class MapTileController extends Controller
{
    private const LAYERS = [
        'calles' => 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/%d/%d/%d',
        'satelite' => 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/%d/%d/%d',
    ];

    public function __invoke(string $layer, int $z, int $x, int $y): Response
    {
        abort_unless(isset(self::LAYERS[$layer]) && $z >= 0 && $z <= 19 && $x >= 0 && $y >= 0 && $x < (1 << $z) && $y < (1 << $z), 404);
        $path = "tiles/{$layer}/{$z}/{$x}/{$y}.img";
        $disk = Storage::disk('local');
        if ($disk->exists($path) && $disk->lastModified($path) > time() - 30 * 86400) {
            $body = $disk->get($path);
        } else {
            $res = Http::timeout(15)->withHeaders(['User-Agent' => 'PortalKN/'.config('portalkn.version')])
                ->get(sprintf(self::LAYERS[$layer], $z, $y, $x));
            abort_unless($res->successful() && strlen($res->body()) > 0, 502);
            $body = $res->body();
            $disk->put($path, $body);
        }
        $mime = str_starts_with($body, "\x89PNG") ? 'image/png' : 'image/jpeg';

        return response($body, 200, ['Content-Type' => $mime, 'Cache-Control' => 'public, max-age=604800', 'Access-Control-Allow-Origin' => '*']);
    }
}
