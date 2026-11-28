<?php

namespace Database\Seeders;

use App\Models\WorkOrderType;
use Illuminate\Database\Seeder;

/**
 * Tipos de orden de campo (Fase 3). Tiempos límite tomados del portal anterior:
 * soporte técnico 24 h, instalación 48 h. Solo se crean; después los ajusta la empresa.
 */
class WorkOrderTypeSeeder extends Seeder
{
    public function run(): void
    {
        WorkOrderType::firstOrCreate(['slug' => 'soporte'], [
            'name' => 'Soporte técnico', 'domisp_type' => 'repair', 'domisp_closable' => true, 'sla_minutes' => 1440,
        ]);
        WorkOrderType::firstOrCreate(['slug' => 'instalacion'], [
            'name' => 'Instalación de cliente', 'domisp_type' => 'installation', 'domisp_closable' => false, 'sla_minutes' => 2880,
        ]);
    }
}
