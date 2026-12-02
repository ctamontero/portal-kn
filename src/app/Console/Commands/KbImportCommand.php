<?php

namespace App\Console\Commands;

use App\Domain\Library\KbImporter;
use App\Models\User;
use Illuminate\Console\Command;

/** 2.24 · Carga el paquete de contenido del KB (guías, diagramas, manuales). */
class KbImportCommand extends Command
{
    protected $signature = 'portalkn:kb-importar {zip : Ruta del paquete .zip} {--actualizar : Reemplaza las guías que ya existen (nueva versión)}';

    protected $description = 'Importa el paquete del KB (kb.json + imágenes, PDF y videos)';

    public function handle(KbImporter $importer): int
    {
        $by = User::whereHas('roles', fn ($q) => $q->where('slug', User::SUPERUSER_ROLE))->where('is_active', true)->orderBy('id')->first();
        if (! $by) {
            $this->error('No hay un superusuario activo para firmar la carga.');

            return self::FAILURE;
        }
        $r = $importer->import($by, (string) $this->argument('zip'), (bool) $this->option('actualizar'));
        $this->info('Creados: '.count($r['created']).' · Actualizados: '.count($r['updated']).' · Ya existían (sin tocar): '.count($r['skipped']));
        foreach (['created' => 'Nuevo', 'updated' => 'Actualizado'] as $k => $label) {
            foreach ($r[$k] as $code) {
                $this->line("  {$label}: {$code}");
            }
        }

        return self::SUCCESS;
    }
}
