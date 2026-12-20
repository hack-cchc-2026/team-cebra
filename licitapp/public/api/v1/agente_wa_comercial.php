<?php
/**
 * Flujo comercial por WhatsApp (journey del oferente, incremento 9; config/comercial_wa.php). Token de servicio
 * AGENTE_WA_TOKEN, como el resolver. Todo se acota al NÚMERO de la conversación: se resuelve su usuario y se exige que
 * sea de la cuenta indicada, ofertante, con consentimiento vigente (y admin para escribir).
 *
 * POST JSON {accion, account_id, numero, ...}:
 *   interes {codigo}                       -> registra/recupera «Interesa» y ofrece preparar el borrador.
 *   pendiente                              -> la acción abierta de esta conversación (oferta o envío fallido) o null.
 *   rechazar {accion_id}                   -> «no»: la oferta se descarta (el estado no cambia).
 *   expirar {excepto?}                     -> la conversación siguió: caducan las ofertas abiertas.
 *   preparar {accion_id}                   -> «sí»: borrador + enlace; devuelve el mensaje a enviar al solicitante.
 *   confirmar_envio {accion_id, mensaje_id}-> el puente confirmó: pasa a «Preparando oferta» y lo registra.
 *   fallo_envio {accion_id, error}         -> el puente falló: queda reintentable, sin cambiar estado.
 *   reintentar {accion_id}                 -> vuelve a armar el mismo mensaje (mismo enlace y client_message_id).
 *   reparar_enlace {token}                 -> el mismo enlace ya enviado, con la URL pública vigente (si salió con localhost).
 *   asignar {codigo, persona, avisar, compartir}  -> asigna responsable y, si se pidió, arma el aviso/enlace al responsable.
 *   avisar {accion_id, modo: todo|solo_aviso}     -> respuesta a «¿le aviso y le comparto?».
 *   confirmar_aviso {accion_id, mensaje_id} / fallo_aviso {accion_id, error}
 *   seguimiento {aplicar, codigo?, solo_mias?}    -> prioriza y (si aplicar) registra próximas acciones como tareas.
 *   preferencias {proactivo?, hora_desde?, hora_hasta?}
 * POST JSON {accion:'revisar_seguimiento'}  -> resúmenes proactivos pendientes de enviar (todas las cuentas).
 * POST JSON {accion:'confirmar_seguimiento', account_id, usuario_id, huellas} -> el puente entregó el resumen.
 * POST JSON {accion:'revisar_avisos_fase'}  -> avisos de fase de la propuesta comercial pendientes (incremento 10):
 *                                             validación/observaciones del cliente y pieza final lista (con su enlace).
 * POST JSON {accion:'confirmar_aviso_fase', evento_id, ok} -> el puente entregó (ok) o falló el aviso.
 */

require __DIR__ . '/../../../config/bootstrap.php';
require __DIR__ . '/../../../config/http.php';
require __DIR__ . '/../../../config/api_auth.php';
require __DIR__ . '/../../../config/agente_wa.php';
require_once __DIR__ . '/../../../config/comercial_wa.php';

registrarManejadorErrores();
autenticarAgenteWa();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    jsonError(405, 'metodo_no_permitido', 'Esta operación requiere POST.');
}
if (!comercialWaDisponible()) {
    jsonError(503, 'no_disponible', 'El flujo comercial por WhatsApp aún no está activado (falta la migración 050).');
}

$d = cuerpoJson();
$accion = (string) ($d['accion'] ?? '');
$texto = static fn (string $k): ?string => isset($d[$k]) && is_scalar($d[$k]) && trim((string) $d[$k]) !== '' ? trim((string) $d[$k]) : null;
$entero = static fn (string $k): int => isset($d[$k]) && is_numeric($d[$k]) ? (int) $d[$k] : 0;
$bool = static fn (string $k): bool => ($d[$k] ?? false) === true || ($d[$k] ?? null) === 1 || ($d[$k] ?? null) === '1' || ($d[$k] ?? null) === 'true';

try {
    if ($accion === 'revisar_seguimiento') {
        jsonOk(['resumenes' => revisarSeguimientoWa()]);
    }
    if ($accion === 'revisar_avisos_fase' || $accion === 'confirmar_aviso_fase') {
        require_once __DIR__ . '/../../../config/propuesta_fases.php';
        if ($accion === 'revisar_avisos_fase') {
            jsonOk(['avisos' => revisarAvisosFase()]);
        }
        if ($entero('evento_id') <= 0) {
            jsonError(400, 'datos_invalidos', 'Indica evento_id.');
        }
        confirmarAvisoFase($entero('evento_id'), $bool('ok'));
        jsonOk(['ok' => true]);
    }
    if ($accion === 'confirmar_seguimiento') {
        $acc = $entero('account_id');
        $uid = $entero('usuario_id');
        if ($acc <= 0 || $uid <= 0 || !is_array($d['huellas'] ?? null)) {
            jsonError(400, 'datos_invalidos', 'Indica account_id, usuario_id y huellas.');
        }
        confirmarSeguimientoWa($acc, $uid, $d['huellas']);
        jsonOk(['ok' => true]);
    }

    $accountId = $entero('account_id');
    $numero = normalizarWhatsapp($texto('numero'));
    if ($numero === null) {
        jsonError(400, 'numero_invalido', 'Indicar numero en formato E.164 (solo dígitos, 8 a 15).');
    }
    $accionId = $entero('accion_id');
    $exigir = static function (?string $v, string $campo): string {
        if ($v === null) {
            jsonError(400, 'datos_invalidos', 'Falta ' . $campo . '.');
        }
        return $v;
    };

    $r = match ($accion) {
        'interes' => registrarInteresWa($accountId, $numero, $exigir($texto('codigo'), 'codigo')),
        'pendiente' => (static function () use ($accountId, $numero): array {
            autorizarComercialWa($accountId, $numero, false);
            return ['accion' => accionPendienteWa($accountId, $numero)];
        })(),
        'rechazar' => rechazarAccionWa($accountId, $numero, $accionId),
        'expirar' => (static function () use ($accountId, $numero, $entero): array {
            autorizarComercialWa($accountId, $numero, false);
            return ['expiradas' => expirarOfertasWa($accountId, $numero, $entero('excepto') ?: null)];
        })(),
        'preparar' => prepararEnvioWa($accountId, $numero, $accionId),
        'reintentar' => reintentarAccionWa($accountId, $numero, $accionId),
        'reparar_enlace' => repararEnlaceWa($accountId, $numero, $exigir($texto('token'), 'token')),
        'confirmar_envio' => confirmarEnvioWa($accountId, $numero, $accionId, $exigir($texto('mensaje_id'), 'mensaje_id')),
        'fallo_envio', 'fallo_aviso' => falloEnvioWa($accountId, $numero, $accionId, $texto('error') ?? 'sin detalle'),
        'asignar' => asignarResponsableWa($accountId, $numero, $exigir($texto('codigo'), 'codigo'), $exigir($texto('persona'), 'persona'),
            ['avisar' => $bool('avisar'), 'compartir' => $bool('compartir'), 'solo_responsable' => $bool('solo_responsable'), 'mensaje' => $texto('mensaje')]),
        'avisar' => ejecutarAvisoWa($accountId, $numero, $accionId, $texto('modo') === 'solo_aviso' ? 'solo_aviso' : 'todo'),
        'confirmar_aviso' => confirmarAvisoWa($accountId, $numero, $accionId, $exigir($texto('mensaje_id'), 'mensaje_id')),
        'seguimiento' => seguimientoComercialWa($accountId, $numero, $bool('aplicar'), $texto('codigo'), $bool('solo_mias')),
        'preferencias' => preferenciasSeguimientoWa($accountId, $numero, array_key_exists('proactivo', $d) ? $bool('proactivo') : null,
            isset($d['hora_desde']) && is_numeric($d['hora_desde']) ? (int) $d['hora_desde'] : null,
            isset($d['hora_hasta']) && is_numeric($d['hora_hasta']) ? (int) $d['hora_hasta'] : null),
        default => jsonError(400, 'accion_invalida', 'Acción inválida.'),
    };
    jsonOk($r);
} catch (DomainException $e) {
    $partes = explode('|', $e->getMessage(), 3);
    if (count($partes) === 3) {
        jsonError((int) $partes[1], $partes[0], $partes[2]);
    }
    jsonError(409, 'conflicto', $e->getMessage());
} catch (InvalidArgumentException $e) {
    jsonError(400, 'datos_invalidos', $e->getMessage());
}
