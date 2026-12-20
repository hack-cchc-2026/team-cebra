<?php
/**
 * POST /api/v1/agente_wa_conversacion.php
 *
 * Guarda la conversación del agente de WhatsApp (memoria/auditoría mínima). Lo llama el agente tras
 * responder: registra el mensaje entrante y su respuesta. Mismo token de servicio que el resolver.
 *
 * Cuerpo JSON:
 *   { "account_id": 2, "usuario_id": 4, "numero": "569XXXXXXXX",
 *     "entrante": "texto del usuario", "saliente": "respuesta del agente" }
 *   (entrante y saliente son opcionales por separado; se guarda lo que venga.)
 *
 * Respuestas: 200 {guardados:N}; 400 datos inválidos; 401/503/429 como el resolver.
 */

require __DIR__ . '/../../../config/bootstrap.php';
require __DIR__ . '/../../../config/http.php';
require __DIR__ . '/../../../config/api_auth.php';
require __DIR__ . '/../../../config/agente_wa.php';

registrarManejadorErrores();
$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($metodo !== 'POST' && $metodo !== 'GET') {
    header('Allow: GET, POST');
    jsonError(405, 'metodo_no_permitido', 'Esta operación requiere GET o POST.');
}
autenticarAgenteWa();

// GET: historial reciente de un número (memoria de conversación para el agente).
if ($metodo === 'GET') {
    $accountId = (int) (parametro('account_id') ?? 0);
    $numero = normalizarWhatsapp(parametro('numero'));
    $limite = (int) (parametro('limit') ?? 10);
    if ($accountId <= 0 || $numero === null) {
        jsonError(400, 'datos_invalidos', 'Indicar account_id y numero válidos.');
    }
    jsonOk(['mensajes' => historialConversacionWa($accountId, $numero, $limite)]);
}

$cuerpo = cuerpoJson();
$accountId = (int) ($cuerpo['account_id'] ?? 0);
$numero = normalizarWhatsapp(isset($cuerpo['numero']) ? (string) $cuerpo['numero'] : null);
$usuarioId = isset($cuerpo['usuario_id']) && $cuerpo['usuario_id'] !== null ? (int) $cuerpo['usuario_id'] : null;

if ($accountId <= 0 || $numero === null) {
    jsonError(400, 'datos_invalidos', 'Indicar account_id y numero válidos.');
}
// La cuenta debe existir y estar activa (coherencia; el token de servicio no acota cuenta por sí mismo).
$existe = getDB()->prepare("SELECT COUNT(*) FROM accounts WHERE id = ? AND estado = 'activa'");
$existe->execute([$accountId]);
if (!(int) $existe->fetchColumn()) {
    jsonError(404, 'cuenta_no_encontrada', 'La cuenta indicada no existe o no está activa.');
}

$guardados = 0;
foreach ([['in', $cuerpo['entrante'] ?? null], ['out', $cuerpo['saliente'] ?? null]] as [$direccion, $texto]) {
    if (is_string($texto) && trim($texto) !== '') {
        registrarConversacionWa($accountId, $usuarioId, $numero, $direccion, $texto);
        $guardados++;
    }
}

jsonOk(['guardados' => $guardados]);
