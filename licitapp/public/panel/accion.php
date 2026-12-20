<?php
/**
 * POST JSON {codigo, cambios: {relevancia|motivo|motivo_detalle|seguimiento|nota|preparacion|responsable_id}} → {ok, decision}.
 * La cuenta sale de la sesión; el código solo identifica la licitación (dato público).
 */

require __DIR__ . '/../../config/web.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function responder(int $status, array $cuerpo): void
{
    http_response_code($status);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Solo POST']);
}
$usuario = usuarioActual();
if ($usuario === null) {
    responder(401, ['ok' => false, 'error' => 'La sesión expiró: vuelve a entrar']);
}
$csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (!is_string($csrf) || !hash_equals(tokenCsrf(), $csrf)) {
    responder(419, ['ok' => false, 'error' => 'Sesión inválida: recarga la página']);
}
$entrada = json_decode((string) file_get_contents('php://input'), true);
$codigo = is_array($entrada) ? (string) ($entrada['codigo'] ?? '') : '';
$cambios = is_array($entrada['cambios'] ?? null) ? array_intersect_key($entrada['cambios'],
    array_flip(['relevancia', 'motivo', 'motivo_detalle', 'seguimiento', 'nota', 'preparacion', 'responsable_id'])) : [];
$licitacionId = $codigo !== '' ? licitacionIdPorCodigo($codigo, (int) $usuario['account_id']) : null;
if ($licitacionId === null || !$cambios) {
    responder(400, ['ok' => false, 'error' => 'Solicitud incompleta']);
}
try {
    $decision = guardarDecision((int) $usuario['account_id'], $licitacionId, (int) $usuario['id'], $cambios);
} catch (InvalidArgumentException $e) {
    responder(422, ['ok' => false, 'error' => $e->getMessage()]);
}
responder(200, ['ok' => true, 'decision' => [
    'relevancia' => $decision['relevancia'],
    'motivo' => $decision['motivo'],
    'seguimiento' => $decision['seguimiento'],
    'nota' => $decision['nota'],
    'preparacion' => pasosPreparacion($decision['preparacion']),
    'responsable_id' => $decision['responsable_id'] !== null ? (int) $decision['responsable_id'] : null,
]]);
