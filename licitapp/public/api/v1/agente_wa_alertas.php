<?php
/**
 * Alertas proactivas del agente de WhatsApp (Fase 2). Mismo token de servicio que el resolver/conversación
 * (Authorization: Bearer <AGENTE_WA_TOKEN>). NO usa el modelo de api key por empresa: el poller necesita
 * revisar suscripciones de todas las cuentas, así que es un servicio cruzado como el resolver.
 *
 * Acciones:
 *   GET  ?accion=listar&account_id=&numero=        -> suscripciones activas de ese número.
 *   GET  ?accion=revisar[&account_id=]             -> cambios pendientes de avisar (lo llama el poller).
 *   POST {accion:'crear',   account_id, usuario_id?, numero, codigo, tipo}   -> crea/reactiva una alerta.
 *   POST {accion:'cancelar',account_id, numero, id? | codigo?, tipo?}        -> cancela una alerta.
 *   POST {accion:'confirmar',id, account_id, numero, referencia:{...}}       -> marca referencia tras avisar.
 *
 * tipo: 'estado' | 'cierre'.
 */

require __DIR__ . '/../../../config/bootstrap.php';
require __DIR__ . '/../../../config/http.php';
require __DIR__ . '/../../../config/api_auth.php';
require __DIR__ . '/../../../config/agente_wa.php';
require_once __DIR__ . '/../../../config/licitaciones_repo.php';
require_once __DIR__ . '/../../../config/decisiones.php';

registrarManejadorErrores();
autenticarAgenteWa();

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/** La cuenta debe existir y estar activa (el token de servicio no acota cuenta por sí mismo). */
$exigirCuenta = static function (int $accountId): void {
    if ($accountId <= 0) {
        jsonError(400, 'datos_invalidos', 'Indicar account_id válido.');
    }
    $existe = getDB()->prepare("SELECT COUNT(*) FROM accounts WHERE id = ? AND estado = 'activa'");
    $existe->execute([$accountId]);
    if (!(int) $existe->fetchColumn()) {
        jsonError(404, 'cuenta_no_encontrada', 'La cuenta indicada no existe o no está activa.');
    }
};

if ($metodo === 'GET') {
    $accion = parametro('accion') ?? 'listar';

    if ($accion === 'revisar') {
        $soloAccount = parametro('account_id') !== null ? (int) parametro('account_id') : null;
        jsonOk(['cambios' => revisarAlertasWa($soloAccount)]);
    }

    if ($accion === 'listar') {
        $accountId = (int) (parametro('account_id') ?? 0);
        $numero = normalizarWhatsapp(parametro('numero'));
        $exigirCuenta($accountId);
        if ($numero === null) {
            jsonError(400, 'numero_invalido', 'Indicar numero en formato E.164 (solo dígitos, 8 a 15).');
        }
        jsonOk(['alertas' => listarAlertasWa($accountId, $numero)]);
    }

    jsonError(400, 'accion_invalida', 'Acción GET inválida: usa listar o revisar.');
}

if ($metodo !== 'POST') {
    header('Allow: GET, POST');
    jsonError(405, 'metodo_no_permitido', 'Esta operación requiere GET o POST.');
}

$d = cuerpoJson();
$accion = is_string($d['accion'] ?? null) ? $d['accion'] : '';
$accountId = (int) ($d['account_id'] ?? 0);

if ($accion === 'crear') {
    $numero = normalizarWhatsapp(isset($d['numero']) ? (string) $d['numero'] : null);
    $usuarioId = isset($d['usuario_id']) && $d['usuario_id'] !== null ? (int) $d['usuario_id'] : null;
    $codigo = is_string($d['codigo'] ?? null) ? $d['codigo'] : '';
    $tipo = is_string($d['tipo'] ?? null) ? $d['tipo'] : '';
    $exigirCuenta($accountId);
    if ($numero === null) {
        jsonError(400, 'numero_invalido', 'Indicar numero en formato E.164 (solo dígitos, 8 a 15).');
    }
    try {
        $r = crearAlertaWa($accountId, $usuarioId, $numero, $codigo, $tipo);
    } catch (InvalidArgumentException $e) {
        jsonError(422, 'alerta_invalida', $e->getMessage());
    }
    jsonOk($r);
}

if ($accion === 'cancelar') {
    $numero = normalizarWhatsapp(isset($d['numero']) ? (string) $d['numero'] : null);
    $exigirCuenta($accountId);
    if ($numero === null) {
        jsonError(400, 'numero_invalido', 'Indicar numero en formato E.164 (solo dígitos, 8 a 15).');
    }
    $id = isset($d['id']) && $d['id'] !== null ? (int) $d['id'] : null;
    $codigo = is_string($d['codigo'] ?? null) ? $d['codigo'] : null;
    $tipo = is_string($d['tipo'] ?? null) ? $d['tipo'] : null;
    try {
        $canceladas = cancelarAlertaWa($accountId, $numero, $id, $codigo, $tipo);
    } catch (InvalidArgumentException $e) {
        jsonError(400, 'datos_invalidos', $e->getMessage());
    }
    jsonOk(['canceladas' => $canceladas]);
}

if ($accion === 'confirmar') {
    $id = (int) ($d['id'] ?? 0);
    $numero = normalizarWhatsapp(isset($d['numero']) ? (string) $d['numero'] : null);
    $referencia = is_array($d['referencia'] ?? null) ? $d['referencia'] : [];
    $exigirCuenta($accountId);
    if ($id <= 0 || $numero === null) {
        jsonError(400, 'datos_invalidos', 'Indicar id y numero válidos.');
    }
    $ok = confirmarAlertaWa($id, $accountId, $numero, $referencia);
    jsonOk(['actualizada' => $ok]);
}

jsonError(400, 'accion_invalida', 'Acción POST inválida: usa crear, cancelar o confirmar.');
