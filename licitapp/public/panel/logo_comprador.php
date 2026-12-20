<?php
/** JSON de referencias públicas. La imagen jamás se descarga o sirve desde este endpoint. */
require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/http.php';
require __DIR__ . '/../../config/logos_compradores.php';
soloGet();
$u = usuarioActual();
if (!$u) responderJson(401, ['logo' => null]);
session_write_close();
if (!rateLimit('logos-cuenta:' . $u['account_id'], 120, 60)) responderJson(429, ['logo' => null]);
$codigo = is_string($_GET['codigo'] ?? null) ? $_GET['codigo'] : '';
try {
    $nombre = nombreCompradorLogo($codigo);
    if ($nombre === null) responderJson(404, ['logo' => null]);
    responderJson(200, ['logo' => logoComprador($codigo, $nombre)]);
} catch (Throwable $e) {
    logMsg('error', 'Consulta de logo no disponible', ['tipo' => get_class($e)]);
    responderJson(503, ['logo' => null]);
}
