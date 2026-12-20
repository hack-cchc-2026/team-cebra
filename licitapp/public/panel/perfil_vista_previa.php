<?php
/**
 * POST (mismos campos que perfil.php) → JSON con el efecto del perfil en borrador. No guarda nada.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require_once __DIR__ . '/../../config/perfil_form.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$u = usuarioActual();
if ($u === null || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Sesión expirada']);
    exit;
}
verificarCsrf();
$borrador = perfilDesdeFormulario($_POST);
if (!$borrador['servicios']) {
    echo json_encode(['ok' => false, 'error' => 'Agrega al menos un servicio']);
    exit;
}
$vp = vistaPreviaPerfil((int) $u['account_id'], $borrador);
$vp['top'] = array_map(static fn ($t) => $t + ['titulo' => tituloLegible($t['nombre'])], $vp['top']);
echo json_encode(['ok' => true] + $vp, JSON_UNESCAPED_UNICODE);
