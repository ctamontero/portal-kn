<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 2.52 · Datos de la empresa para los contratos y las hojas de servicio, y el catálogo de planes (una sola fila). */
class CompanySetting extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['plans' => 'array', 'require_documents' => 'boolean', 'install_cost' => 'decimal:2', 'reconnection_fee' => 'decimal:2',
            'temp_suspension_fee' => 'decimal:2', 'deposit' => 'decimal:2'];
    }

    public static function current(): self
    {
        return self::query()->orderBy('id')->first() ?? self::create([
            'legal_name' => config('portalkn.company.name'), 'brand' => config('portalkn.company.brand'), 'rnc' => config('portalkn.company.rnc'),
            'address' => config('portalkn.company.address'), 'city' => config('portalkn.company.city'), 'phone' => config('portalkn.company.phone'),
        ]);
    }

    /** Lo que va en los documentos. */
    public function forDocuments(): array
    {
        return [
            'legal_name' => (string) ($this->legal_name ?: config('portalkn.company.name', 'Soluciones Liven, S.R.L.')),
            'brand' => (string) ($this->brand ?? ''), 'rnc' => (string) ($this->rnc ?? ''), 'address' => (string) ($this->address ?? ''),
            'city' => (string) ($this->city ?? ''), 'representative' => (string) ($this->representative ?? ''),
            'representative_title' => (string) ($this->representative_title ?? ''), 'phone' => (string) ($this->phone ?? ''),
            'whatsapp' => (string) ($this->whatsapp ?? ''), 'email' => (string) ($this->email ?? ''),
            'support_hours' => (string) ($this->support_hours ?? ''), 'indotel' => (string) ($this->indotel ?? ''),
        ];
    }

    /** @return list<array{name: string, down: int, up: int, price: float}> */
    public function planList(): array
    {
        return array_values(array_filter(array_map(fn ($p) => is_array($p) && trim((string) ($p['name'] ?? '')) !== ''
            ? ['name' => trim((string) $p['name']), 'down' => (int) ($p['down'] ?? 0), 'up' => (int) ($p['up'] ?? 0), 'price' => (float) ($p['price'] ?? 0)] : null,
            $this->plans ?? [])));
    }

    /** El plan del catálogo que corresponde al nombre que trae DomISP (igual, o el que contiene el otro). */
    public function matchPlan(?string $name): ?array
    {
        $n = mb_strtolower(trim((string) $name));
        if ($n === '') {
            return null;
        }
        $plans = $this->planList();
        foreach ($plans as $p) {
            if (mb_strtolower($p['name']) === $n) {
                return $p;
            }
        }
        foreach ($plans as $p) {
            $pn = mb_strtolower($p['name']);
            if (str_contains($n, $pn) || str_contains($pn, $n)) {
                return $p;
            }
        }

        return null;
    }
}
