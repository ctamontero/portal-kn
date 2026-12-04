<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** 2.28 · Un recorrido de mapeo FTTH (carpeta «Elementos y Recorridos FTTH»). */
class FtthSurvey extends Model
{
    public const FORMATS = [
        'kmz' => 'application/vnd.google-earth.kmz',
        'kml' => 'application/vnd.google-earth.kml+xml',
        'csv' => 'text/csv',
        'pdf' => 'application/pdf',
    ];

    /** Lo que se puede marcar en el mapeo (la «manga» es la caja de empalme / mufa). */
    public const TYPES = ['poste', 'nap', 'mufa', 'distribucion', 'splitter', 'reserva', 'registro', 'odf', 'cliente', 'otro'];

    protected $fillable = ['name', 'user_id', 'started_at', 'finished_at', 'duration_s', 'distance_m', 'element_count', 'items', 'track', 'files', 'notes'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime', 'finished_at' => 'datetime', 'imported_at' => 'datetime',
            'items' => 'array', 'track' => 'array', 'files' => 'array',
            'duration_s' => 'integer', 'distance_m' => 'integer', 'element_count' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    public static function typeLabel(string $type): string
    {
        return $type === 'mufa' ? 'Manga (caja de empalme)' : (FtthElement::TYPES[$type] ?? $type);
    }

    /** Formatos que tienen archivo guardado. */
    public function formats(): array
    {
        return array_values(array_filter(array_keys(self::FORMATS), fn ($f) => ! empty($this->files[$f]) && Storage::disk('local')->exists($this->files[$f])));
    }

    /** «3 postes · 1 caja NAP · 1 manga» */
    public function itemSummary(): string
    {
        $count = [];
        foreach ((array) $this->items as $it) {
            $t = (string) ($it['type'] ?? 'otro');
            $count[$t] = ($count[$t] ?? 0) + 1;
        }
        arsort($count);
        $names = ['poste' => ['poste', 'postes'], 'nap' => ['caja NAP', 'cajas NAP'], 'mufa' => ['manga', 'mangas'], 'distribucion' => ['caja de distribución', 'cajas de distribución'],
            'splitter' => ['splitter', 'splitters'], 'reserva' => ['reserva', 'reservas'], 'registro' => ['registro', 'registros'], 'odf' => ['ODF', 'ODF'],
            'cliente' => ['cliente', 'clientes'], 'otro' => ['otro', 'otros']];

        return collect($count)->map(fn ($n, $t) => $n.' '.($names[$t][$n === 1 ? 0 : 1] ?? $t))->join(' · ') ?: 'Sin elementos';
    }

    public function durationLabel(): string
    {
        $s = (int) $this->duration_s;

        return $s >= 3600 ? sprintf('%d h %02d min', intdiv($s, 3600), intdiv($s % 3600, 60)) : sprintf('%d min %02d s', intdiv($s, 60), $s % 60);
    }

    public function fileBase(): string
    {
        $slug = trim(preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $this->name) ?: 'recorrido'), '-');

        return 'recorrido-'.$this->id.'-'.strtolower(substr($slug, 0, 60) ?: 'ftth');
    }
}
