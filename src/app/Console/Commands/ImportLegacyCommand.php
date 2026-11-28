<?php

namespace App\Console\Commands;

use App\Domain\Migration\LegacyImporter;
use Illuminate\Console\Command;

/** 2.11 · Fase 9: trae del portal anterior el mapa FTTH, los vehículos y la lista de documentos. */
class ImportLegacyCommand extends Command
{
    protected $signature = 'portalkn:import-legacy {modules?* : ftth, vehicles, documents, closings (vacío = todos)} {--dry-run : Solo muestra lo que haría} {--once : Salta los módulos que ya se trajeron antes (lo usa el instalador)}';

    protected $description = 'Importa del portal anterior el mapa FTTH, los vehículos y los documentos';

    public function handle(LegacyImporter $importer): int
    {
        if (! $importer->available()) {
            $this->warn('No hay copia del portal anterior (LEGACY_DB_DATABASE). Use: sudo bash deploy/install.sh --import-legacy respaldo.sql.gz');

            return self::SUCCESS;
        }
        $modules = $this->argument('modules') ?: array_keys(LegacyImporter::MODULES);
        foreach ($modules as $module) {
            if ($this->option('once') && \App\Models\LegacyImportRun::where('module', $module)->where('dry_run', false)->exists()) {
                $this->line(LegacyImporter::MODULES[$module][0].': ya se trajo antes (use la pantalla Migración para repetirlo).');

                continue;
            }
            try {
                $stats = $importer->run($module, null, (bool) $this->option('dry-run'));
            } catch (\InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
            $this->info(LegacyImporter::MODULES[$module][0].': '.collect($stats)->map(fn ($v, $k) => "$k=$v")->implode(', ')
                .($this->option('dry-run') ? ' (prueba, sin cambios)' : ''));
        }

        return self::SUCCESS;
    }
}
