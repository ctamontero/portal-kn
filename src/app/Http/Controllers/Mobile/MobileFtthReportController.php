<?php

namespace App\Http\Controllers\Mobile;

use App\Domain\Ftth\DuplicateNapException;
use App\Domain\Ftth\FtthReports;
use App\Domain\Ftth\FtthService;
use App\Domain\Ftth\NapChecks;
use App\Domain\Identity\AccessControlException;
use App\Http\Controllers\Controller;
use App\Models\FtthElement;
use App\Models\FtthReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 2.38 · App: reporte FTTH del técnico desde la factibilidad. */
class MobileFtthReportController extends Controller
{
    public function ports(Request $request, FtthElement $element, FtthService $ftth, NapChecks $checks): JsonResponse
    {
        abort_unless($request->user()->hasPermission('ftth.report') || $request->user()->hasPermission('ftth.view'), 403);
        abort_unless($element->type === 'nap', 404);

        return response()->json(['data' => $ftth->napRow($element) + ['ports' => $checks->ports($element),
            'condition' => $element->condition, 'power_dbm' => $element->power_dbm, 'checked_at' => $element->checked_at?->format('d/m/Y')]]);
    }

    public function store(Request $request, FtthReports $reports): JsonResponse
    {
        abort_unless($request->user()->hasPermission('ftth.report'), 403);
        $data = $request->validate([
            'kind' => ['required', 'in:update,new'], 'ftth_element_id' => ['nullable', 'integer'], 'nap_name' => ['nullable', 'string', 'max:120'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'], 'longitude' => ['nullable', 'numeric', 'between:-180,180'], 'accuracy' => ['nullable', 'numeric'],
            'total_ports' => ['nullable', 'integer', 'min:1', 'max:64'], 'free_ports' => ['nullable', 'integer', 'min:0', 'max:64'],
            'ports' => ['nullable'], 'splitter' => ['nullable', 'string', 'max:20'], 'damage' => ['nullable', 'array'], 'damage.*' => ['string'],
            'damage_notes' => ['nullable', 'string', 'max:500'], 'power_dbm' => ['nullable', 'numeric'], 'power_estimate' => ['nullable', 'in:alta,buena,baja'],
            'feed_hint' => ['nullable', 'string', 'max:190'], 'notes' => ['nullable', 'string', 'max:1000'], 'confirm_new' => ['nullable', 'boolean'],
            'client_uuid' => ['nullable', 'string', 'max:64'], 'photo' => ['nullable', 'image', 'max:12288'],
        ]);
        // los puertos pueden venir como objeto JSON (multipart) o como arreglo
        if (is_string($data['ports'] ?? null)) {
            $data['ports'] = json_decode($data['ports'], true) ?: [];
        }
        try {
            $report = $reports->submit($request->user(), $data, $request->file('photo'));
        } catch (DuplicateNapException $e) {
            return response()->json(['message' => $e->getMessage(), 'duplicates' => $e->candidates], 409);
        } catch (AccessControlException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Reporte enviado: el administrador lo revisará y actualizará el mapa.', 'data' => $report->toApi()], 201);
    }

    public function mine(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission('ftth.report'), 403);

        return response()->json(['data' => FtthReport::with('element')->where('user_id', $request->user()->id)->latest('id')->limit(30)->get()
            ->map->toApi()->values()]);
    }
}
