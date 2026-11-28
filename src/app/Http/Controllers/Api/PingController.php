<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Prueba de conexión firmada para el SICF-RD. */
class PingController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'system' => 'portal-kn',
            'version' => config('portalkn.version'),
            'client' => $request->header('X-KN-Client'),
            'time' => now()->toIso8601String(),
        ]);
    }
}
