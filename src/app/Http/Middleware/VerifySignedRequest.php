<?php

namespace App\Http\Middleware;

use App\Integration\Sicf\RequestSigner;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Acepta solo peticiones firmadas por un cliente conocido (el SICF-RD). */
class VerifySignedRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $client = (string) $request->header('X-KN-Client');
        $secret = (string) (config('portalkn.integration_clients')[$client] ?? '');
        $timestamp = (int) $request->header('X-KN-Timestamp');
        $nonce = (string) $request->header('X-KN-Nonce');
        $signature = (string) $request->header('X-KN-Signature');

        if ($secret === '' || strlen($secret) < 32) {
            return $this->deny('Cliente de integración desconocido.');
        }
        if (abs(time() - $timestamp) > RequestSigner::WINDOW_SECONDS) {
            return $this->deny('Petición vencida o con reloj desfasado.');
        }
        if (! preg_match('/^[a-f0-9]{32,64}$/', $nonce)) {
            return $this->deny('Nonce inválido.');
        }
        // Ruta completa vista por el cliente, incluida la subcarpeta y la consulta tal cual se envió:
        // /portal/api/v1/employees?status=active
        $path = $request->getBaseUrl().$request->getPathInfo();
        $query = (string) $request->server->get('QUERY_STRING', '');
        if ($query !== '') {
            $path .= '?'.$query;
        }
        $expected = RequestSigner::sign($secret, $request->method(), $path, $timestamp, $nonce, $request->getContent());
        if (! hash_equals($expected, $signature)) {
            return $this->deny('Firma inválida.');
        }
        try {
            $id = DB::table('integration_requests')->insertGetId([
                'client' => $client, 'nonce' => $nonce, 'method' => $request->method(),
                'path' => mb_substr($request->getPathInfo(), 0, 255), 'ip_address' => $request->ip(), 'received_at' => now(),
            ]);
        } catch (QueryException) {
            return $this->deny('Petición repetida.');
        }

        $request->headers->set('Accept', 'application/json'); // errores de validación siempre en JSON
        $response = $next($request);
        DB::table('integration_requests')->where('id', $id)->update(['status' => $response->getStatusCode()]);

        return $response;
    }

    private function deny(string $message): Response
    {
        return response()->json(['success' => false, 'message' => $message], 401);
    }
}
