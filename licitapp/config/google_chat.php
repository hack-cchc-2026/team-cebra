<?php
/**
 * Avisos a un espacio de Google Chat por webhook (patrón config/chat_alerts.php de la referencia).
 * Solo se aceptan webhooks https://chat.googleapis.com/v1/spaces/…: así el panel no puede usarse
 * para hacer que el servidor llame a direcciones internas.
 */

function chatUrlValida(string $url): bool
{
    $p = parse_url(trim($url));
    return is_array($p) && ($p['scheme'] ?? '') === 'https' && strcasecmp($p['host'] ?? '', 'chat.googleapis.com') === 0
        && str_starts_with($p['path'] ?? '', '/v1/spaces/');
}

/** Transporte reemplazable en tests: fn(string $url, array $cuerpo): array{ok:bool, error:string}. */
function transporteChat(?callable $nuevo = null): callable
{
    static $transporte = null;
    if ($nuevo !== null) {
        $transporte = $nuevo;
    }
    return $transporte ?? 'httpPostChat';
}

function httpPostChat(string $url, array $cuerpo): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($cuerpo, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=UTF-8'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
    ]);
    $respuesta = curl_exec($ch);
    $codigo = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $fallo = curl_error($ch);
    curl_close($ch);
    if ($fallo !== '') {
        return ['ok' => false, 'error' => "No se pudo conectar: $fallo"];
    }
    if ($codigo === 404) {
        return ['ok' => false, 'error' => 'El espacio ya no existe o el webhook fue borrado'];
    }
    if ($codigo < 200 || $codigo >= 300) {
        $detalle = json_decode((string) $respuesta, true)['error']['message'] ?? '';
        return ['ok' => false, 'error' => trim("Google respondió $codigo. $detalle")];
    }
    return ['ok' => true, 'error' => ''];
}

function enviarChat(string $url, array $cuerpo): array
{
    if (!chatUrlValida($url)) {
        return ['ok' => false, 'error' => 'La dirección no es un webhook de Google Chat'];
    }
    return (transporteChat())($url, $cuerpo);
}
