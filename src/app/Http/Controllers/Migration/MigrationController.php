<?php

namespace App\Http\Controllers\Migration;

use App\Domain\Migration\LegacyImporter;
use App\Http\Controllers\Controller;
use App\Models\LegacyImportRun;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** 2.11 · Fase 9: pantalla de migración del portal anterior (solo superusuario o gerente). */
class MigrationController extends Controller
{
    public function index(LegacyImporter $importer): View
    {
        return view('migration.index', [
            'available' => $importer->available(),
            'modules' => $importer->status(),
            'notMigrated' => LegacyImporter::NOT_MIGRATED,
            'runs' => LegacyImportRun::with('user')->latest('id')->limit(15)->get(),
        ]);
    }

    /** 2.14 · Archivo para el SICF: quincenas pagadas o cierres de caja del portal anterior (texto separado por tabuladores). */
    public function export(Request $request, LegacyImporter $importer, \App\Domain\Migration\SicfHistoryExporter $exporter, string $what): \Symfony\Component\HttpFoundation\Response
    {
        $data = $request->validate(['desde' => ['required', 'date_format:Y-m-d']]);
        if (! $importer->available()) {
            return back()->withErrors(['module' => 'No hay copia del portal anterior en el servidor.']);
        }
        $from = \Illuminate\Support\Carbon::parse($data['desde']);
        if ($what === 'nomina') {
            $r = $exporter->payroll($from);
            $name = 'sicf-quincenas-portal-anterior-desde-'.$from->format('Ymd').'.txt';
            $note = ['quincenas' => $r['runs'], 'lineas' => $r['lines'], 'omitidas' => count($r['skipped'])];
            if ($r['skipped']) {
                $request->session()->flash('export_notes', $r['skipped']);
            }
        } else {
            $r = $exporter->closings($from);
            $name = 'sicf-cierres-caja-portal-anterior-desde-'.$from->format('Ymd').'.txt';
            $note = ['dias' => $r['days']];
        }
        app(\App\Domain\Audit\AuditLogger::class)->record('legacy.exported', $request->user(), null, null, ['what' => $what, 'from' => $from->toDateString()] + $note);

        return response()->streamDownload(fn () => print($r['text']), $name, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function run(Request $request, LegacyImporter $importer): RedirectResponse
    {
        $data = $request->validate(['module' => ['required', Rule::in(array_keys(LegacyImporter::MODULES))], 'dry_run' => ['nullable', 'boolean']]);
        $dry = $request->boolean('dry_run');
        try {
            $stats = $importer->run($data['module'], $request->user(), $dry);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['module' => $e->getMessage()]);
        }
        $labels = ['created' => 'nuevos', 'skipped' => 'ya estaban', 'invalid' => 'con datos malos', 'naps' => 'NAP', 'layers' => 'capas nuevas',
            'assigned' => 'asignados', 'fuel' => 'cargas de combustible'];

        return back()->with('status', ($dry ? 'Prueba (sin cambios) · ' : 'Listo · ').LegacyImporter::MODULES[$data['module']][0].': '
            .collect($stats)->map(fn ($v, $k) => $v.' '.($labels[$k] ?? $k))->implode(', ').'.');
    }
}
