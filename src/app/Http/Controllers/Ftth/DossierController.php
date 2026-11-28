<?php

namespace App\Http\Controllers\Ftth;

use App\Domain\Audit\AuditLogger;
use App\Domain\Ftth\TechnicalDossier;
use App\Http\Controllers\Controller;
use App\Models\FtthElement;
use App\Models\FtthSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** 2.16 · Mapa FTTH → Expediente técnico (INDOTEL): datos del expediente, resumen de la red y descarga del ZIP. */
class DossierController extends Controller
{
    public function show(): View
    {
        $all = FtthElement::where('status', '<>', 'retired')->get();
        $s = FtthSetting::current();

        return view('ftth.dossier', ['data' => array_merge(TechnicalDossier::defaults(), (array) $s->dossier), 'summary' => TechnicalDossier::summary($all),
            'counts' => $all->countBy('type')->all(), 'zip' => class_exists(\ZipArchive::class)]);
    }

    public function save(Request $request, AuditLogger $audit): RedirectResponse
    {
        $rules = array_fill_keys(array_keys(TechnicalDossier::FIELDS), ['nullable', 'string', 'max:4000']);
        $rules['start_date'] = ['nullable', 'date'];
        $data = $request->validate($rules);
        $s = FtthSetting::current();
        $before = (array) $s->dossier;
        $s->forceFill(['dossier' => $data, 'updated_by' => $request->user()->id])->save();
        $audit->record('ftth.dossier_updated', $request->user(), $s, $before, $data);

        return back()->with('status', 'Datos del expediente guardados.');
    }

    public function download(Request $request, TechnicalDossier $dossier, AuditLogger $audit): BinaryFileResponse|RedirectResponse
    {
        if (! class_exists(\ZipArchive::class)) {
            return back()->withErrors(['dossier' => 'El servidor no tiene la extensión zip de PHP (sudo apt install php8.5-zip).']);
        }
        $r = $dossier->build();
        $audit->record('ftth.dossier_exported', $request->user(), null, null, ['warnings' => count($r['warnings'])]);

        return response()->download($r['path'], $r['name'], ['Content-Type' => 'application/zip'])->deleteFileAfterSend(true);
    }
}
