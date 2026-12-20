<?php
/**
 * Incremento 9 del journey: flujo comercial por WhatsApp (config/comercial_wa.php, migración 050).
 * «Vamos por esta» → Interesa (sin duplicar ni retroceder) + oferta; «sí» → borrador (reutilizado o generado) + enlace
 * en vivo HTTPS → SOLO tras la confirmación del puente pasa a «Preparando oferta»; fallos reintentables sin duplicar.
 * Responsable: asignar / avisar / compartir enlace propio, homónimos, consentimiento, cuentas ajenas, borrador pendiente,
 * fallos parciales. Seguimiento: priorización, próxima acción, tareas (crear, cerrar por avance, adelantar, cancelar),
 * avisos proactivos con línea base, horario, un resumen al día y preferencias. Servicio con token.
 */

const COM_WA_TOKEN = 'token-comercial-wa-prueba';
putenv('AGENTE_WA_TOKEN=' . COM_WA_TOKEN);
putenv('URL_PUBLICA=https://demo-licitapp.example.test');
putenv('ENLACE_WA_VERIFICAR=0');

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/comercial_wa.php';

limpiarBase();
$db = getDB();

function servicioCom(array $cuerpo, ?string $token = COM_WA_TOKEN): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_endpoint.php') . ' agente_wa_comercial.php '
        . escapeshellarg(json_encode(['metodo' => 'POST', 'cuerpo' => $cuerpo, 'cabeceras' => $token ? ['Authorization' => 'Bearer ' . $token] : []])));
    return json_decode((string) $salida, true) ?: ['ok' => false, 'error' => ['codigo' => 'respuesta_invalida', 'mensaje' => (string) $salida]];
}
function errorDe(callable $f): ?string
{
    try {
        $f();
    } catch (DomainException $e) {
        return explode('|', $e->getMessage())[0];
    } catch (InvalidArgumentException $e) {
        return 'invalido: ' . $e->getMessage();
    }
    return null;
}
function seguimientoDe(int $acc, int $lic): string
{
    return (string) (valor('SELECT seguimiento FROM decisiones WHERE account_id = ? AND licitacion_id = ?', [$acc, $lic]) ?: 'nueva');
}

/* ------------------------------------------------------------------ datos */

$cebra = crearCuentaConPerfil('Constructora Quillay Andino SpA', perfilCebra());
$otra = crearCuentaConPerfil('Otra constructora', perfilCebra());
$jon = crearUsuario($cebra['id'], 'jon@quillay.test', 'Julián Contreras', 'admin');
$anaP = crearUsuario($cebra['id'], 'ana.perez@quillay.test', 'Ana Pérez', 'admin');
$anaR = crearUsuario($cebra['id'], 'ana.rojas@quillay.test', 'Ana Rojas', 'miembro');
$beto = crearUsuario($cebra['id'], 'beto@quillay.test', 'Beto Lagos', 'miembro');
$caro = crearUsuario($cebra['id'], 'caro@quillay.test', 'Carolina Díaz', 'admin');
$anaO = crearUsuario($otra['id'], 'ana@otra.test', 'Ana Otra', 'admin');
$zoe = crearUsuario($otra['id'], 'zoe@otra.test', 'Zoe', 'admin');
$nums = ['jon' => '56911111111', 'anaP' => '56922222222', 'beto' => '56933333333', 'caro' => '56944444444', 'anaO' => '56955555555', 'zoe' => '56966666666'];
foreach (['jon' => $jon, 'anaP' => $anaP, 'beto' => $beto, 'caro' => $caro, 'anaO' => $anaO, 'zoe' => $zoe] as $k => $u) {
    $db->prepare('UPDATE usuarios SET whatsapp_phone = ?, whatsapp_activo = 1 WHERE id = ?')->execute([$nums[$k], $u['id']]);
}
foreach (['jon' => [$cebra, $jon], 'anaP' => [$cebra, $anaP], 'beto' => [$cebra, $beto], 'anaO' => [$otra, $anaO], 'zoe' => [$otra, $zoe]] as $k => [$c, $u]) {
    registrarConsentimientoWa($c['id'], $u['id'], $nums[$k], 'opt_in', 'test');
}
// Carolina: agente encendido pero sin consentimiento → no se le escribe.
$J = $nums['jon'];
$A = $cebra['id'];
$autor = ['usuario_id' => $jon['id'], 'api_key_id' => null, 'origen' => 'panel'];

$lic = [];
foreach ([['L1', '1001-1-LE26', 'Construcción de empalmes Penco', '+10 days'], ['L2', '1002-2-LE26', 'Mantención de luminarias Tomé', '+30 hours'],
          ['L3', '1003-3-LE26', 'Obra ya cerrada', '-1 day'], ['L4', '1004-4-LE26', 'Reposición de veredas Lota', '+8 days'],
          ['L5', '1005-5-LE26', 'Pavimentación Coronel', '+12 days'], ['L6', '1006-6-LE26', 'Cierre perimetral Hualqui', '+9 days'],
          ['L7', '1007-7-LE26', 'Habilitación sede vecinal', '+15 days'], ['L8', '1008-8-LE26', 'Mejoramiento plaza', '+20 days']] as [$k, $cod, $nom, $cierre]) {
    $db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, descripcion, codigo_estado, estado, organismo_codigo, organismo_nombre, region, moneda, monto_estimado,
            fecha_publicacion, fecha_cierre, huella, fuente_ultima, ingested_at)
        VALUES (?, ?, 'Obras civiles y eléctricas menores.', 5, 'Publicada', '4494', 'I MUNICIPALIDAD DE PENCO', 'Región del Biobío', 'CLP', 20000000, NOW() - INTERVAL 3 DAY, ?, ?, 'api', NOW())")
        ->execute([$cod, $nom, date('Y-m-d H:i:s', strtotime($cierre)), 'h' . $k]);
    $lic[$k] = ['id' => (int) $db->lastInsertId(), 'codigo' => $cod];
}
// L1 queda sin carpeta (guardar ítems ya la marca como «Interesa»): sirve para probar el registro desde «Nueva».
foreach (['L2', 'L4', 'L6', 'L7'] as $k) {
    guardarItemOferta($A, $lic[$k]['id'], ['clase' => 'criterio', 'titulo' => 'Precio', 'detalle' => 'Menor precio', 'ponderacion' => '70'], $autor);
}
cambiarEstadoLicitacion($A, $lic['L5']['id'], 'postulada', $autor, true);
cambiarEstadoLicitacion($A, $lic['L4']['id'], 'preparando', $autor); // genera su borrador (Go)

/* ------------------------------------------------------------------ tests */

seccion('Migración 050 y servicio');
check(comercialWaDisponible(true), 'la 050 crea acciones, seguimiento comercial, preferencias y huellas');
check((servicioCom(['accion' => 'pendiente', 'account_id' => $A, 'numero' => $J], null)['error']['codigo'] ?? '') === 'sin_credenciales', 'sin token de servicio → sin_credenciales');
check((servicioCom(['accion' => 'pendiente', 'account_id' => $A, 'numero' => $J], 'otro')['error']['codigo'] ?? '') === 'credenciales_invalidas', 'token distinto → credenciales_invalidas');
check((servicioCom(['accion' => 'pendiente', 'account_id' => $A, 'numero' => $nums['zoe']])['error']['codigo'] ?? '') === 'usuario_no_coincide', 'un número de OTRA cuenta no opera sobre esta');
check((servicioCom(['accion' => 'pendiente', 'account_id' => $A, 'numero' => $nums['caro']])['error']['codigo'] ?? '') === 'sin_consentimiento', 'sin consentimiento de WhatsApp vigente → sin_consentimiento');
$sp0 = servicioCom(['accion' => 'pendiente', 'account_id' => $A, 'numero' => $J]);
check(($sp0['ok'] ?? false) && array_key_exists('accion', $sp0['data']) && $sp0['data']['accion'] === null, 'sin nada pendiente → accion null');

seccion('1. Interés: registrar o recuperar sin duplicar ni retroceder');
$actividadAntes = (int) valor('SELECT COUNT(*) FROM actividad WHERE account_id = ?', [$A]);
$r1 = registrarInteresWa($A, $J, $lic['L1']['codigo']);
check($r1['resultado'] === 'registrada' && seguimientoDe($A, $lic['L1']['id']) === 'interesa', 'nueva → «Interesa» y queda en decisiones (lo ve el panel)');
check((int) valor("SELECT COUNT(*) FROM actividad WHERE account_id = ? AND licitacion_id = ? AND campo = 'seguimiento' AND despues = 'interesa'", [$A, $lic['L1']['id']]) === 1, 'el cambio queda en la bitácora una vez');
check($r1['oferta'] !== null && str_contains($r1['texto'], '¿Quieres que prepare el borrador comercial y de costos y te envíe el enlace para revisarlo?')
    && str_contains($r1['texto'], 'pasará a «Preparar oferta»'), 'en el mismo turno ofrece preparar el borrador y avisa que al enviarlo pasará a Preparar oferta');
$r1b = registrarInteresWa($A, $J, $lic['L1']['codigo']);
check($r1b['resultado'] === 'ya_estaba' && $r1b['oferta']['accion_id'] === $r1['oferta']['accion_id'], 'repetirlo no duplica: «ya estaba» y reutiliza la MISMA oferta');
check((int) valor("SELECT COUNT(*) FROM actividad WHERE account_id = ? AND licitacion_id = ? AND campo = 'seguimiento'", [$A, $lic['L1']['id']]) === 1, '…ni duplica eventos');
$r5 = registrarInteresWa($A, $J, $lic['L5']['codigo']);
check($r5['resultado'] === 'avanzada' && seguimientoDe($A, $lic['L5']['id']) === 'postulada' && $r5['oferta'] === null, 'una postulada NO retrocede a Interesa ni ofrece preparar');
check(errorDe(fn () => registrarInteresWa($A, $J, $lic['L3']['codigo'])) === 'cerrada' && seguimientoDe($A, $lic['L3']['id']) === 'nueva', 'una licitación cerrada se rechaza sin cambiar nada');
check(errorDe(fn () => registrarInteresWa($A, $nums['beto'], $lic['L6']['codigo'])) === 'permiso_insuficiente', 'un miembro de solo lectura no registra interés');
check(errorDe(fn () => registrarInteresWa($A, $J, '9999-9-XX26')) === 'no_encontrada', 'un código que no existe → no_encontrada');
check(errorDe(fn () => registrarInteresWa($otra['id'], $J, $lic['L6']['codigo'])) === 'usuario_no_coincide', 'el número de Julián no opera en la cuenta ajena');

seccion('Oferta: no, caducidad y una sola abierta por conversación');
$p = accionPendienteWa($A, $J);
check($p !== null && $p['id'] === $r1['oferta']['accion_id'] && $p['estado'] === 'ofrecida', 'la oferta queda pendiente ligada a cuenta, número, persona y licitación');
$no = rechazarAccionWa($A, $J, $p['id']);
check(seguimientoDe($A, $lic['L1']['id']) === 'interesa' && str_contains($no['texto'], 'sigue en «Interesado»'), '«no» mantiene la licitación en Interesado');
check(accionPendienteWa($A, $J) === null, 'tras el «no» no queda nada pendiente');
check(registrarInteresWa($A, $J, $lic['L1']['codigo'])['oferta'] === null, 'no vuelve a preguntar lo que la persona acaba de rechazar');
$r6 = registrarInteresWa($A, $J, $lic['L6']['codigo']);
$r7 = registrarInteresWa($A, $J, $lic['L7']['codigo']);
check(accionWaPorId($A, $r6['oferta']['accion_id'])['estado'] === 'expirada' && accionPendienteWa($A, $J)['id'] === $r7['oferta']['accion_id'],
    'una oferta nueva reemplaza a la anterior: el «sí» vale para lo último preguntado');
check(expirarOfertasWa($A, $J) === 1 && accionPendienteWa($A, $J) === null, 'si la conversación sigue con otro tema, la oferta caduca');
$db->prepare("UPDATE agente_wa_acciones SET estado = 'ofrecida', expira_at = NOW() - INTERVAL 1 MINUTE WHERE id = ?")->execute([$r7['oferta']['accion_id']]);
check(accionPendienteWa($A, $J) === null && accionWaPorId($A, $r7['oferta']['accion_id'])['estado'] === 'expirada', 'una oferta vencida caduca sola');
check(errorDe(fn () => prepararEnvioWa($A, $J, $r7['oferta']['accion_id'])) === 'accion_cerrada', 'un «sí» a una oferta caducada no ejecuta nada');

seccion('2. «Sí»: borrador + enlace; Preparar oferta SOLO tras el envío confirmado');
$r2 = registrarInteresWa($A, $J, $lic['L2']['codigo']);
$aid = $r2['oferta']['accion_id'];
check(errorDe(fn () => prepararEnvioWa($A, $nums['anaP'], $aid)) === 'accion_no_encontrada', 'otra persona (otro número) no puede confirmar la oferta de Julián');
$prep = prepararEnvioWa($A, $J, $aid);
check($prep['borrador']['generado'] && $prep['borrador']['version'] === 1 && $prep['borrador']['estado'] === 'borrador', 'sin borrador previo, lo genera con la funcionalidad existente (v1, sin aprobar)');
check(preg_match('~https://demo-licitapp\.example\.test/propuesta\.php\?t=[A-Za-z0-9_-]{20,}~', $prep['mensaje']) === 1 && $prep['destino'] === $J,
    'el mensaje trae un enlace HTTPS con la URL pública vigente y va al chat del solicitante');
check(str_contains($prep['mensaje'], 'Solo lectura') && str_contains($prep['mensaje'], 'válido hasta') && str_contains($prep['mensaje'], 'Nada se presenta'), 'avisa solo lectura, caducidad y que nada se presenta al mandante');
check(seguimientoDe($A, $lic['L2']['id']) === 'interesa', 'ANTES de la confirmación del puente la licitación sigue en Interesa');
check(errorDe(fn () => prepararEnvioWa($A, $J, $aid)) === 'en_curso', 'un segundo «sí» simultáneo no ejecuta dos veces');
$ok = confirmarEnvioWa($A, $J, $aid, 'wamid.OK1');
check($ok['cambio_estado'] && seguimientoDe($A, $lic['L2']['id']) === 'preparando' && str_contains($ok['texto'], 'pasó a «Preparar oferta»'), 'con la confirmación pasa a Preparando oferta y lo comunica');
check((int) valor("SELECT COUNT(*) FROM oferta_propuesta_versiones v JOIN oferta_propuestas p ON p.id = v.propuesta_id WHERE p.account_id = ? AND p.licitacion_id = ? AND p.tipo = 'comercial'", [$A, $lic['L2']['id']]) === 1,
    'pasar a Preparando no genera un segundo borrador');
check((int) valor("SELECT COUNT(*) FROM actividad WHERE account_id = ? AND entidad = 'enlace' AND accion = 'enviado_wa' AND licitacion_id = ?", [$A, $lic['L2']['id']]) === 1, 'el envío queda en la bitácora');
$ok2 = confirmarEnvioWa($A, $J, $aid, 'wamid.OK1');
check($ok2['repetido'] && (int) valor("SELECT COUNT(*) FROM actividad WHERE account_id = ? AND entidad = 'enlace' AND accion = 'enviado_wa'", [$A]) === 1, 'confirmar dos veces es idempotente (sin eventos duplicados)');
check(str_contains((string) valor('SELECT enlace_token FROM agente_wa_acciones WHERE id = ?', [$aid]), 'https') === false, 'el token del enlace se guarda cifrado, no en claro');

seccion('Fallo del puente y reintento seguro');
$db->prepare("DELETE FROM agente_wa_acciones WHERE licitacion_id = ? AND estado = 'rechazada'")->execute([$lic['L1']['id']]);
$o = registrarInteresWa($A, $J, $lic['L1']['codigo'])['oferta'];
$pa = prepararEnvioWa($A, $J, $o['accion_id']);
$f = falloEnvioWa($A, $J, $o['accion_id'], 'HTTP 502');
check(seguimientoDe($A, $lic['L1']['id']) === 'interesa' && str_contains($f['texto'], 'No pude enviarte') && str_contains($f['texto'], 'reintentar'), 'si falla: no anuncia éxito, conserva Interesa y ofrece reintentar');
$pend = accionPendienteWa($A, $J);
check($pend['id'] === $o['accion_id'] && $pend['estado'] === 'fallida', 'el envío fallido queda reintentable en la conversación');
$pb = reintentarAccionWa($A, $J, $o['accion_id']);
check($pb['client_message_id'] === $pa['client_message_id'] && $pb['mensaje'] === $pa['mensaje'], 'el reintento reusa el MISMO enlace y client_message_id (el puente no duplica)');
check((int) valor('SELECT COUNT(*) FROM propuesta_enlaces WHERE account_id = ? AND propuesta_id = (SELECT id FROM oferta_propuestas WHERE account_id = ? AND licitacion_id = ? AND tipo = \'comercial\')', [$A, $A, $lic['L1']['id']]) === 1
    && (int) valor("SELECT COUNT(*) FROM oferta_propuesta_versiones v JOIN oferta_propuestas p ON p.id = v.propuesta_id WHERE p.account_id = ? AND p.licitacion_id = ?", [$A, $lic['L1']['id']]) === 1,
    '…sin duplicar borradores ni enlaces');
confirmarEnvioWa($A, $J, $o['accion_id'], 'wamid.OK2');
check(seguimientoDe($A, $lic['L1']['id']) === 'preparando' && (int) valor('SELECT intentos FROM agente_wa_acciones WHERE id = ?', [$o['accion_id']]) === 2, 'el reintento exitoso pasa a Preparando (2 intentos registrados)');

seccion('Borrador vigente: se reutiliza sin pisar ediciones; sin URL HTTPS no se envía');
$vAntes = (int) valor("SELECT version_actual FROM oferta_propuestas WHERE account_id = ? AND licitacion_id = ? AND tipo = 'comercial'", [$A, $lic['L4']['id']]);
$o4 = registrarInteresWa($A, $J, $lic['L4']['codigo']);
check($o4['resultado'] === 'ya_preparando' && str_contains($o4['texto'], '¿Quieres que te envíe el enlace'), 'en Preparando ofrece solo el enlace (no retrocede)');
putenv('URL_PUBLICA=http://localhost');
check(errorDe(fn () => prepararEnvioWa($A, $J, $o4['oferta']['accion_id'])) === 'sin_url_publica' && accionWaPorId($A, $o4['oferta']['accion_id'])['enlace_id'] === null,
    'sin URL pública HTTPS no crea enlace ni envía (queda fallida y reintentable)');
putenv('URL_PUBLICA=https://demo-licitapp.example.test');
$p4 = reintentarAccionWa($A, $J, $o4['oferta']['accion_id']);
check(!$p4['borrador']['generado'] && $p4['borrador']['version'] === $vAntes, 'reutiliza el borrador vigente (no crea una versión nueva)');
confirmarEnvioWa($A, $J, $o4['oferta']['accion_id'], 'wamid.OK3');
check(seguimientoDe($A, $lic['L4']['id']) === 'preparando', 'ya estaba en Preparando: sigue igual');
check(registrarInteresWa($A, $J, $lic['L4']['codigo'])['oferta'] === null, 'ya enviado el enlace en Preparando, no vuelve a ofrecerlo');

seccion('3. Responsable: asignar, homónimos y cuentas ajenas');
$amb = asignarResponsableWa($A, $J, $lic['L2']['codigo'], 'Ana', []);
check($amb['resultado'] === 'ambiguo' && $amb['candidatos'] === ['Ana Pérez', 'Ana Rojas'], '«Ana» con dos Anas → pide aclarar, sin asignar ni adivinar');
check(!in_array('Ana Otra', $amb['candidatos'], true) && valor('SELECT responsable_id FROM decisiones WHERE account_id = ? AND licitacion_id = ?', [$A, $lic['L2']['id']]) === null,
    'la Ana de la otra cuenta ni aparece; no se asignó nada');
check(errorDe(fn () => asignarResponsableWa($A, $J, $lic['L2']['codigo'], 'Zoe', [])) === 'persona_no_encontrada', 'alguien de otra cuenta → no encontrado');
check(errorDe(fn () => asignarResponsableWa($A, $nums['beto'], $lic['L2']['codigo'], 'Ana Pérez', [])) === 'permiso_insuficiente', 'un miembro de solo lectura no asigna');
$as = asignarResponsableWa($A, $J, $lic['L2']['codigo'], 'ana perez', []);
check($as['resultado'] === 'asignado' && (int) valor('SELECT responsable_id FROM decisiones WHERE account_id = ? AND licitacion_id = ?', [$A, $lic['L2']['id']]) === $anaP['id'],
    'asignar a «ana perez» (sin tildes) deja a Ana Pérez como responsable en la decisión (la web la muestra)');
check($as['envio'] === null && $as['oferta'] !== null && str_contains($as['texto'], '¿Quieres que le avise a Ana Pérez por WhatsApp y le comparta el enlace del borrador?'), 'si solo asigna, no escribe a nadie y ofrece avisar + enlace en UNA pregunta');
check((int) valor("SELECT COUNT(*) FROM actividad WHERE account_id = ? AND accion = 'responsable' AND licitacion_id = ?", [$A, $lic['L2']['id']]) === 1, 'la asignación queda en la bitácora');
$sa = ejecutarAvisoWa($A, $J, $as['oferta']['accion_id'], 'solo_aviso');
check($sa['envio']['destino'] === $nums['anaP'] && !str_contains($sa['envio']['mensaje'], 'http') && str_contains($sa['envio']['mensaje'], 'te asignó'), '«solo avísale»: aviso a SU número, sin enlace');
$ca = confirmarAvisoWa($A, $J, $as['oferta']['accion_id'], 'wamid.AV1');
check(str_contains($ca['texto'], 'Le avisé a Ana Pérez') && !str_contains($ca['texto'], 'enlace'), 'confirma solo lo hecho (aviso)');

seccion('«Asígnasela a Ana, avísale y mándale el borrador» en una instrucción');
$enlacesAntes = (int) valor('SELECT COUNT(*) FROM propuesta_enlaces WHERE account_id = ?', [$A]);
$todo = asignarResponsableWa($A, $J, $lic['L2']['codigo'], 'Ana Pérez', ['avisar' => true, 'compartir' => true]);
check($todo['resultado'] === 'ya_asignado' && $todo['envio'] !== null && str_contains($todo['envio']['mensaje'], 'te asignó') && preg_match('~https://demo-licitapp\.example\.test/propuesta\.php\?t=~', $todo['envio']['mensaje']) === 1,
    'avisa y comparte el enlace en un solo mensaje al responsable');
check((int) valor('SELECT COUNT(*) FROM propuesta_enlaces WHERE account_id = ?', [$A]) === $enlacesAntes + 1 && !str_contains($todo['envio']['mensaje'], substr($prep['mensaje'], strpos($prep['mensaje'], '?t=') + 3, 20)),
    'el responsable recibe su PROPIO enlace (distinto del de Julián, revocable por separado)');
$ct = confirmarAvisoWa($A, $J, accionPendienteDeTipo($A, 'avisar_responsable'), 'wamid.AV2');
check(str_contains($ct['texto'], 'Le avisé a Ana Pérez y le compartí su propio enlace'), 'confirma aviso y enlace');

seccion('Destinatario sin consentimiento, sin WhatsApp, uno mismo, borrador pendiente y fallo parcial');
$sc = asignarResponsableWa($A, $J, $lic['L6']['codigo'], 'Carolina', ['avisar' => true]);
check($sc['envio'] === null && str_contains($sc['texto'], 'no ha dado su consentimiento') && (int) valor('SELECT responsable_id FROM decisiones WHERE account_id = ? AND licitacion_id = ?', [$A, $lic['L6']['id']]) === $caro['id'],
    'sin consentimiento: asigna, NO le escribe y lo explica');
$sw = asignarResponsableWa($A, $J, $lic['L6']['codigo'], 'Ana Rojas', []);
check($sw['oferta'] === null && str_contains($sw['texto'], 'no tiene un número de WhatsApp'), 'sin WhatsApp registrado: no ofrece avisar');
$yo = asignarResponsableWa($A, $J, $lic['L7']['codigo'], 'Julián', ['avisar' => true]);
check($yo['envio'] === null && str_contains($yo['texto'], 'Como eres tú'), 'asignarse a uno mismo no manda aviso');
// L7 está en Interesa sin borrador: pedir avisar + enlace → sale el aviso y el enlace queda pendiente.
$pb7 = asignarResponsableWa($A, $J, $lic['L7']['codigo'], 'Ana Pérez', ['avisar' => true, 'compartir' => true]);
check($pb7['envio'] !== null && !str_contains($pb7['envio']['mensaje'], 'http'), 'sin borrador: avisa igual, sin enlace y sin generar borrador por su cuenta');
check(propuestaComercial($A, $lic['L7']['id']) === null, '…no se generó ningún borrador');
$c7 = confirmarAvisoWa($A, $J, $pb7['envio']['accion_id'], 'wamid.AV3');
check(str_contains($c7['texto'], 'Aún no hay borrador') && str_contains($c7['texto'], 'mándale el borrador a Ana Pérez'), 'explica que el enlace queda pendiente y cómo pedirlo después');
$fb = asignarResponsableWa($A, $J, $lic['L1']['codigo'], 'Beto', ['avisar' => true, 'compartir' => true]);
$ff = falloEnvioWa($A, $J, $fb['envio']['accion_id'], 'HTTP 500');
check(str_contains($ff['texto'], 'No pude enviarle el mensaje a Beto Lagos') && str_contains($ff['texto'], 'La asignación quedó hecha')
    && (int) valor('SELECT responsable_id FROM decisiones WHERE account_id = ? AND licitacion_id = ?', [$A, $lic['L1']['id']]) === $beto['id'], 'fallo parcial: la asignación se conserva y se ofrece reintentar');
$rb = reintentarAccionWa($A, $J, $fb['envio']['accion_id']);
check($rb['envio']['client_message_id'] === $fb['envio']['client_message_id'], 'el reintento del aviso reusa el mismo client_message_id');
confirmarAvisoWa($A, $J, $fb['envio']['accion_id'], 'wamid.AV4');
check(accionWaPorId($A, $fb['envio']['accion_id'])['datos']['partes'] === ['aviso' => 'enviado', 'enlace' => 'enviado'], 'tras el reintento quedan aviso y enlace enviados');

seccion('4. Seguimiento comercial: prioriza, explica y registra próximas acciones');
$s1 = seguimientoComercialWa($A, $J, true);
$codigos = array_column($s1['items'], 'codigo');
check(!in_array($lic['L3']['codigo'], $codigos, true) && !in_array($lic['L5']['codigo'], $codigos, true), 'no incluye licitaciones cerradas ni ya postuladas');
check($s1['items'][0]['codigo'] === $lic['L2']['codigo'] && str_contains($s1['items'][0]['porque'], 'cierra en'), 'la que cierra en ~30 h queda primera y explica por qué');
$it7 = array_values(array_filter($s1['items'], static fn ($i) => $i['codigo'] === $lic['L7']['codigo']))[0];
check($it7['clave'] === 'borrador' && $it7['responsable'] === 'Ana Pérez', 'L7 (Interesa, con responsable, sin borrador) → próximo paso: preparar el borrador');
$it6 = array_values(array_filter($s1['items'], static fn ($i) => $i['codigo'] === $lic['L6']['codigo']))[0];
check($it6['clave'] === 'borrador', 'L6 (responsable Carolina) → preparar el borrador');
$nT = (int) valor("SELECT COUNT(*) FROM tareas WHERE account_id = ? AND tipo = 'seguimiento' AND estado = 'pendiente'", [$A]);
check($nT === count($s1['items']) && $s1['aplicado']['creadas'] === $nT, 'una tarea de seguimiento por licitación, visible en Tareas del panel');
check((int) valor('SELECT COUNT(*) FROM seguimiento_comercial WHERE account_id = ?', [$A]) === count($s1['items']), 'la próxima acción queda registrada por licitación');
check(str_contains($s1['texto'], 'Próximo paso:') && str_contains($s1['texto'], 'Por qué:') && str_contains($s1['texto'], 'Registré la próxima acción'), 'el texto prioriza, explica y dice qué registró');
$s2 = seguimientoComercialWa($A, $J, true);
check($s2['aplicado']['creadas'] === 0 && (int) valor("SELECT COUNT(*) FROM tareas WHERE account_id = ? AND tipo = 'seguimiento'", [$A]) === $nT, 'repetirlo no duplica tareas');
// Avance: L7 ya tiene borrador → su paso cambia; la tarea anterior se cierra y nace la nueva.
generarBorradorComercial($A, $lic['L7']['id'], $autor, 'manual');
$s3 = seguimientoComercialWa($A, $J, true, $lic['L7']['codigo']);
check(count($s3['items']) === 1 && $s3['items'][0]['clave'] === 'revisar_borrador' && $s3['aplicado']['cerradas'] === 1 && $s3['aplicado']['creadas'] === 1,
    'con avance, la tarea anterior se cierra («hecha») y se crea la del paso siguiente');
check(valor("SELECT resultado FROM tareas WHERE account_id = ? AND idempotencia = ?", [$A, 'seg-' . $lic['L7']['id'] . '-borrador']) === 'Avanzó; ahora toca: Revisar y aprobar el borrador comercial (v1)', 'la tarea cerrada dice por qué');
// La persona cierra la tarea del paso actual desde el panel: no se reabre mientras el paso sea el mismo.
$tid = (int) valor('SELECT id FROM tareas WHERE account_id = ? AND idempotencia = ?', [$A, 'seg-' . $lic['L7']['id'] . '-revisar_borrador']);
actualizarTarea($A, $tid, ['estado' => 'hecha'], $autor);
seguimientoComercialWa($A, $J, true, $lic['L7']['codigo']);
check((int) valor("SELECT COUNT(*) FROM tareas WHERE account_id = ? AND licitacion_id = ? AND tipo = 'seguimiento' AND estado = 'pendiente'", [$A, $lic['L7']['id']]) === 0, 'una tarea que la persona cerró no se reabre');
// Se presentó L6: su tarea de seguimiento se cancela.
cambiarEstadoLicitacion($A, $lic['L6']['id'], 'postulada', $autor, true);
$s4 = seguimientoComercialWa($A, $J, true);
check($s4['aplicado']['canceladas'] >= 1 && valor("SELECT estado FROM tareas WHERE account_id = ? AND licitacion_id = ? AND tipo = 'seguimiento' ORDER BY id DESC LIMIT 1", [$A, $lic['L6']['id']]) === 'cancelada',
    'si la licitación avanzó fuera de preparación, su tarea se cancela');
// Adelantar: si la fecha registrada es posterior a la que exige el cierre, se reprograma.
$tL2 = (int) valor("SELECT id FROM tareas WHERE account_id = ? AND licitacion_id = ? AND tipo = 'seguimiento' AND estado = 'pendiente'", [$A, $lic['L2']['id']]);
$db->prepare("UPDATE tareas SET fecha = CURDATE() + INTERVAL 9 DAY WHERE id = ?")->execute([$tL2]);
$s5 = seguimientoComercialWa($A, $J, true);
check($s5['aplicado']['reprogramadas'] >= 1 && valor('SELECT fecha FROM tareas WHERE id = ?', [$tL2]) <= date('Y-m-d', strtotime('+1 day')), 'el recordatorio se adelanta según el cierre');
$sb = seguimientoComercialWa($A, $nums['beto'], true);
check($sb['aplicado'] === null && str_contains($sb['texto'], 'solo lectura'), 'un miembro ve el seguimiento pero no registra tareas');
check(str_contains(seguimientoComercialWa($A, $J, false, $lic['L3']['codigo'])['texto'], 'ya cerró'), 'no actúa sobre licitaciones cerradas');

seccion('Avisos proactivos: línea base, novedades, horario, uno al día y preferencias');
$diez = new DateTimeImmutable('today 10:00', new DateTimeZone('America/Santiago'));
$base = revisarSeguimientoWa($diez);
check(array_filter($base, static fn ($m) => $m['account_id'] === $A) === [], 'la primera ronda solo toma línea base: sin avisos retroactivos');
check((int) valor('SELECT COUNT(*) FROM agente_wa_seguimiento_avisos WHERE account_id = ? AND usuario_id = ? AND origen = \'base\'', [$A, $jon['id']]) > 0, 'la línea base queda guardada');
check(revisarSeguimientoWa($diez) === [], 'sin novedades no se avisa nada');
// Novedad: una licitación nueva en Interesa sin responsable.
$db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, organismo_codigo, organismo_nombre, region, moneda, monto_estimado, fecha_publicacion, fecha_cierre, huella, fuente_ultima, ingested_at)
    VALUES ('1009-9-LE26', 'Nueva obra de iluminación', 5, 'Publicada', '4494', 'I MUNICIPALIDAD DE PENCO', 'Región del Biobío', 'CLP', 1000000, NOW(), NOW() + INTERVAL 6 DAY, 'h9', 'api', NOW())")->execute();
$l9 = (int) $db->lastInsertId();
cambiarEstadoLicitacion($A, $l9, 'interesa', $autor);
check(revisarSeguimientoWa(new DateTimeImmutable('today 22:00', new DateTimeZone('America/Santiago'))) === [], 'fuera del horario (9 a 19) no avisa');
$nov = array_values(array_filter(revisarSeguimientoWa($diez), static fn ($m) => $m['usuario_id'] === $jon['id']));
check(count($nov) === 1 && str_contains($nov[0]['mensaje'], '1009-9-LE26') && !str_contains($nov[0]['mensaje'], $lic['L2']['codigo']) && $nov[0]['numero'] === $J, 'avisa SOLO la novedad, al número de la persona');
check(!array_filter(revisarSeguimientoWa($diez), static fn ($m) => $m['usuario_id'] === $beto['id'] && str_contains($m['mensaje'], $lic['L2']['codigo'])), 'a cada persona solo sus licitaciones (o sin responsable)');
confirmarSeguimientoWa($A, $jon['id'], $nov[0]['huellas']);
check(!array_filter(revisarSeguimientoWa($diez), static fn ($m) => $m['usuario_id'] === $jon['id']), 'confirmado el envío, no se repite');
$db->prepare('UPDATE decisiones SET responsable_id = NULL WHERE account_id = ? AND licitacion_id = ?')->execute([$A, $lic['L4']['id']]);
$db->prepare("DELETE FROM agente_wa_seguimiento_avisos WHERE account_id = ? AND usuario_id = ? AND huella LIKE ?")->execute([$A, $jon['id'], $lic['L4']['id'] . ':%']);
check(!array_filter(revisarSeguimientoWa($diez), static fn ($m) => $m['usuario_id'] === $jon['id']), 'máximo un resumen al día (salvo cierre en menos de 24 h)');
$pr = preferenciasSeguimientoWa($A, $J, false, null, null);
check(!$pr['preferencias']['proactivo'] && str_contains($pr['texto'], 'pausé'), 'la persona puede pausar los avisos');
$db->prepare('UPDATE agente_wa_seguimiento_pref SET ultimo_resumen_at = NOW() - INTERVAL 2 DAY WHERE account_id = ? AND usuario_id = ?')->execute([$A, $jon['id']]);
check(!array_filter(revisarSeguimientoWa($diez), static fn ($m) => $m['usuario_id'] === $jon['id']), 'con avisos pausados no recibe resúmenes');
check(errorDe(fn () => preferenciasSeguimientoWa($A, $J, true, 20, 8)) === 'horario_invalido', 'horario inválido → error claro');
check(preferenciasSeguimientoWa($A, $J, true, 8, 18)['preferencias']['hora_desde'] === 8, 'ajusta el horario');

seccion('Servicio end-to-end por HTTP (CLI)');
$si = servicioCom(['accion' => 'interes', 'account_id' => $A, 'numero' => $J, 'codigo' => '1009-9-LE26']);
check(($si['data']['resultado'] ?? '') === 'ya_estaba' && isset($si['data']['oferta']['accion_id']), 'interes por el servicio');
$sp = servicioCom(['accion' => 'preparar', 'account_id' => $A, 'numero' => $J, 'accion_id' => $si['data']['oferta']['accion_id']]);
check(str_starts_with((string) ($sp['data']['client_message_id'] ?? ''), 'prop-'), 'preparar por el servicio devuelve mensaje y client_message_id');
$sf = servicioCom(['accion' => 'confirmar_envio', 'account_id' => $A, 'numero' => $J, 'accion_id' => $si['data']['oferta']['accion_id'], 'mensaje_id' => 'wamid.X']);
check(($sf['data']['cambio_estado'] ?? false) === true && seguimientoDe($A, $l9) === 'preparando', 'confirmar_envio por el servicio pasa a Preparando');
check((servicioCom(['accion' => 'asignar', 'account_id' => $A, 'numero' => $J, 'codigo' => '1009-9-LE26', 'persona' => 'Ana'])['data']['resultado'] ?? '') === 'ambiguo', 'asignar ambiguo por el servicio');
check((servicioCom(['accion' => 'nada', 'account_id' => $A, 'numero' => $J])['error']['codigo'] ?? '') === 'accion_invalida', 'acción desconocida → accion_invalida');

seccion('Enlaces: solo URL pública HTTPS (nunca localhost) y reparación de enlaces mal enviados');
foreach (['https://technique-stands.tunel.example.com' => true, 'https://app.licitador.app/x' => true, 'http://ejemplo.cl' => false, 'https://localhost' => false,
          'https://127.0.0.1:8081' => false, 'https://192.168.1.20' => false, 'https://10.0.0.5' => false, 'https://mi-mac.local' => false, 'https://intranet' => false,
          'http://localhost/experimentacion%20licitacion/public' => false, 'https://8.8.8.8' => true] as $u => $esperado) {
    check(esUrlPublica($u) === $esperado, 'esUrlPublica(' . $u . ') = ' . ($esperado ? 'sí' : 'no'));
}
putenv('URL_PUBLICA=http://localhost/licitadorapp/licitapp/public');
$pL4 = propuestaComercial($A, $lic['L4']['id']);
$antesEnl = (int) valor('SELECT COUNT(*) FROM propuesta_enlaces WHERE account_id = ?', [$A]);
check(urlPublicaBase() === '' && str_starts_with((string) errorDe(fn () => crearEnlacePropuesta($A, $pL4['id'], null, 7, $autor)), 'invalido: El enlace no está disponible'),
    'sin URL pública (solo localhost) no se crea el enlace: error claro');
check((int) valor('SELECT COUNT(*) FROM propuesta_enlaces WHERE account_id = ?', [$A]) === $antesEnl, '…y no queda ninguna fila creada');
$o9 = registrarInteresWa($A, $J, $lic['L8']['codigo'])['oferta'];
check(errorDe(fn () => prepararEnvioWa($A, $J, $o9['accion_id'])) === 'sin_url_publica' && seguimientoDe($A, $lic['L8']['id']) === 'interesa'
    && propuestaComercial($A, $lic['L8']['id']) === null, 'el flujo de WhatsApp conserva Interesado, no genera borrador ni enlace y queda reintentable');
// Enlace que salió con localhost (antes del arreglo): «reintentar» reenvía el MISMO token con la URL pública vigente.
putenv('URL_PUBLICA=https://nueva-url.tunel.example.com');
$viejo = crearEnlacePropuesta($A, $pL4['id'], null, 7, $autor);
$rep = repararEnlaceWa($A, $J, $viejo['token']);
check($rep['url'] === 'https://nueva-url.tunel.example.com/propuesta.php?t=' . $viejo['token'] && (int) valor('SELECT COUNT(*) FROM propuesta_enlaces WHERE account_id = ?', [$A]) === $antesEnl + 1,
    'reparar un enlace reusa su token con la URL vigente, sin crear otro');
check(errorDe(fn () => repararEnlaceWa($otra['id'], $nums['zoe'], $viejo['token'])) === 'enlace_no_encontrado', 'otra cuenta no puede reparar (ni ver) ese enlace');
revocarEnlacePropuesta($A, $viejo['enlace']['id'], $autor);
check(errorDe(fn () => repararEnlaceWa($A, $J, $viejo['token'])) === 'enlace_no_vigente', 'un enlace revocado no se reenvía');
putenv('URL_PUBLICA=https://demo-licitapp.example.test');

function accionPendienteDeTipo(int $acc, string $tipo): int
{
    return (int) valor("SELECT id FROM agente_wa_acciones WHERE account_id = ? AND tipo = ? AND estado = 'en_curso' ORDER BY id DESC LIMIT 1", [$acc, $tipo]);
}

terminar();
