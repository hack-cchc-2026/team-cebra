<?php
/**
 * GET /api/v1/agente_wa_resolver.php?numero=569XXXXXXXX
 *
 * Servicio del agente de WhatsApp (Fase 1): resuelve un número entrante al usuario del panel que lo tiene
 * asignado y con el agente encendido, y entrega su cuenta, su rol y la configuración del agente de esa cuenta.
 *
 * Autenticación: token de servicio compartido con el puente/agente (Authorization: Bearer <AGENTE_WA_TOKEN>).
 * NO usa el modelo de api key por empresa porque la resolución es por naturaleza cruzada entre cuentas.
 *
 * Respuestas:
 *   200 {account_id, cuenta, tipo:"ofertante"|"demandante", usuario:{id,nombre,rol,es_superadmin}, config:{contexto_empresa, comportamiento},
 *        consentimiento_wa: bool (opt-in vigente del número)}
 *   404 sin_usuario  -> el número no está registrado o el agente está apagado para esa persona.
 *                       El agente debe IGNORAR (no responder nada) en este caso.
 *   400 numero_invalido, 401 sin/credenciales inválidas, 503 agente_no_configurado, 429 límite.
 */

require __DIR__ . '/../../../config/bootstrap.php';
require __DIR__ . '/../../../config/http.php';
require __DIR__ . '/../../../config/api_auth.php';
require __DIR__ . '/../../../config/agente_wa.php';

registrarManejadorErrores();
soloGet();
autenticarAgenteWa();

$numero = normalizarWhatsapp(parametro('numero'));
if ($numero === null) {
    jsonError(400, 'numero_invalido', 'Indicar numero en formato E.164 (solo dígitos, 8 a 15).');
}

$resuelto = resolverUsuarioPorWhatsapp($numero);
if ($resuelto === null) {
    // 404 explícito: el agente lo interpreta como "ignorar" (sin respuesta al remitente).
    jsonError(404, 'sin_usuario', 'No hay un usuario activo con el agente encendido para ese número.');
}

jsonOk([
    'account_id' => $resuelto['account_id'],
    'cuenta' => $resuelto['cuenta'],
    'tipo' => $resuelto['tipo'],
    'usuario' => $resuelto['usuario'],
    'config' => agenteConfig($resuelto['account_id']),
    // Opt-in de WhatsApp vigente: el agente lo exige antes de enviar una nota de voz a transcribir (ElevenLabs).
    'consentimiento_wa' => tieneConsentimientoWaVigente((int) $resuelto['account_id'], $numero),
]);
