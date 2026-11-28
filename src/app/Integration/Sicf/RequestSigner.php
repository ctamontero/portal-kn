<?php

namespace App\Integration\Sicf;

/**
 * Firma HMAC-SHA256 compartida con el SICF-RD.
 *
 * Cadena firmada:  METHOD \n PATH[?QUERY] \n TIMESTAMP \n NONCE \n SHA256(BODY)
 *                  (la consulta se firma exactamente como viaja en la URL)
 * Cabeceras:       X-KN-Client, X-KN-Timestamp, X-KN-Nonce, X-KN-Signature
 *
 * Cada sistema tiene su propia clave para cada sentido; la petición vale
 * 5 minutos y su nonce solo se acepta una vez (tabla integration_requests).
 */
class RequestSigner
{
    public const WINDOW_SECONDS = 300;

    public static function canonical(string $method, string $path, int $timestamp, string $nonce, string $body): string
    {
        return strtoupper($method)."\n".'/'.ltrim($path, '/')."\n".$timestamp."\n".$nonce."\n".hash('sha256', $body);
    }

    public static function sign(string $secret, string $method, string $path, int $timestamp, string $nonce, string $body): string
    {
        return hash_hmac('sha256', self::canonical($method, $path, $timestamp, $nonce, $body), $secret);
    }

    /** @return array<string,string> */
    public static function headers(string $client, string $secret, string $method, string $path, string $body = ''): array
    {
        $timestamp = time();
        $nonce = bin2hex(random_bytes(16));

        return [
            'X-KN-Client' => $client,
            'X-KN-Timestamp' => (string) $timestamp,
            'X-KN-Nonce' => $nonce,
            'X-KN-Signature' => self::sign($secret, $method, $path, $timestamp, $nonce, $body),
        ];
    }
}
