<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Plantilla de mensaje de WhatsApp con variables {cliente}, {tecnico}, {orden}, {nic}, {empresa}, {telefono}. */
class MessageTemplate extends Model
{
    public const VARIABLES = ['cliente', 'tecnico', 'orden', 'nic', 'empresa', 'telefono', 'fecha'];

    protected $fillable = ['key', 'name', 'body', 'meta_template', 'meta_language', 'auto', 'active', 'updated_by'];

    protected function casts(): array
    {
        return ['auto' => 'boolean', 'active' => 'boolean'];
    }

    /** Texto con las variables reemplazadas (las que falten quedan vacías). */
    public function render(array $vars): string
    {
        return trim(preg_replace_callback('/\{(\w+)\}/u', fn ($m) => (string) ($vars[$m[1]] ?? ''), $this->body));
    }

    /** Variables en el orden en que aparecen (parámetros de la plantilla de Meta). */
    public function parameters(array $vars): array
    {
        preg_match_all('/\{(\w+)\}/u', $this->body, $m);

        return array_map(fn ($k) => (string) ($vars[$k] ?? ''), $m[1]);
    }
}
