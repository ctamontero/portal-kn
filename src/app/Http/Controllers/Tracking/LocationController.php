<?php

namespace App\Http\Controllers\Tracking;

use App\Domain\Tracking\LocationTracker;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Recibe la ubicación periódica que envía el teléfono del técnico mientras el portal está abierto. */
class LocationController extends Controller
{
    public function store(Request $request, LocationTracker $tracker): JsonResponse
    {
        $request->validate([
            'gps_lat' => ['required', 'numeric', 'between:-90,90'],
            'gps_lng' => ['required', 'numeric', 'between:-180,180'],
            'gps_acc' => ['nullable', 'numeric', 'min:0'],
        ]);
        $gps = LocationTracker::fromRequest($request);
        if (! $gps) {
            return response()->json(['saved' => false, 'reason' => 'invalid'], 422);
        }

        return response()->json(['saved' => $tracker->periodic($request->user(), $gps)]);
    }
}
