<?php

namespace App\Console\Commands;

use App\Domain\Admin\ReadinessCheck;
use Illuminate\Console\Command;

/** 2.15 · php artisan portalkn:preflight — lista para producción (solo lectura). Sale con error si algo bloquea. */
class PreflightCommand extends Command
{
    protected $signature = 'portalkn:preflight';

    protected $description = 'Revisa la configuración y los datos antes de producción (no cambia nada)';

    public function handle(ReadinessCheck $check): int
    {
        $items = $check->run();
        $marks = ['ok' => '<info>✔</info>', 'warn' => '<comment>!</comment>', 'bad' => '<error>✕</error>'];
        foreach (collect($items)->groupBy('area') as $area => $rows) {
            $this->line("\n<options=bold>{$area}</>");
            foreach ($rows as $r) {
                $this->line('  '.$marks[$r['level']].' '.$r['label'].': '.$r['detail']);
            }
        }
        $bad = collect($items)->where('level', 'bad')->count();
        $this->line('');
        $bad ? $this->error("{$bad} punto(s) bloquean algo importante.") : $this->info('Nada bloqueante.');

        return $bad ? self::FAILURE : self::SUCCESS;
    }
}
