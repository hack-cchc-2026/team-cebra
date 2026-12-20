<?php
/**
 * Agente de WhatsApp (Fase 1): normalización del número, resolución número -> usuario/cuenta/rol,
 * configuración por cuenta, registro de conversación y la pantalla del panel (números + config).
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/agente_wa.php';

limpiarBase();

$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$otra = crearCuentaConPerfil('Otra agencia', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$beto = crearUsuario($cebra['id'], 'beto@cebra.test', 'Beto Rojas'); // miembro
$zoe = crearUsuario($otra['id'], 'zoe@otra.test', 'Zoe', 'admin');

$setWa = static function (int $id, ?string $numero, int $activo): void {
    getDB()->prepare('UPDATE usuarios SET whatsapp_phone = ?, whatsapp_activo = ? WHERE id = ?')->execute([$numero, $activo, $id]);
};

seccion('Normalización del número (E.164 solo dígitos)');
check(normalizarWhatsapp('+569 1234 5678') === '56912345678', 'quita +, espacios y signos');
check(normalizarWhatsapp('56912345678@c.us') === '56912345678', 'corta el sufijo de WhatsApp');
check(normalizarWhatsapp('  56912345678  ') === '56912345678', 'recorta e ignora espacios');
check(normalizarWhatsapp('123') === null, 'muy corto -> null');
check(normalizarWhatsapp('abc') === null, 'sin dígitos -> null');
check(normalizarWhatsapp(null) === null, 'null -> null');

seccion('Resolución número -> usuario/cuenta/rol');
$setWa($ana['id'], '56911111111', 1);
$setWa($beto['id'], '56922222222', 0);       // número puesto pero agente apagado
$setWa($zoe['id'], '56933333333', 1);
$r = resolverUsuarioPorWhatsapp('56911111111');
check($r !== null && $r['account_id'] === $cebra['id'] && $r['usuario']['id'] === $ana['id']
    && $r['usuario']['rol'] === 'admin', 'número activo -> su usuario, cuenta y rol');
check(resolverUsuarioPorWhatsapp('56922222222') === null, 'número con agente apagado -> sin match');
check(resolverUsuarioPorWhatsapp('56999999999') === null, 'número no registrado -> sin match');
$r = resolverUsuarioPorWhatsapp('56933333333');
check($r !== null && $r['account_id'] === $otra['id'], 'número de otra cuenta resuelve a SU cuenta (aislamiento)');

// Usuario desactivado no resuelve aunque tenga el agente encendido.
getDB()->prepare('UPDATE usuarios SET activo = 0 WHERE id = ?')->execute([$zoe['id']]);
check(resolverUsuarioPorWhatsapp('56933333333') === null, 'usuario sin acceso al panel -> sin match');
getDB()->prepare('UPDATE usuarios SET activo = 1 WHERE id = ?')->execute([$zoe['id']]);

// Cuenta suspendida no resuelve.
getDB()->prepare("UPDATE accounts SET estado = 'suspendida' WHERE id = ?")->execute([$otra['id']]);
check(resolverUsuarioPorWhatsapp('56933333333') === null, 'cuenta suspendida -> sin match');
getDB()->prepare("UPDATE accounts SET estado = 'activa' WHERE id = ?")->execute([$otra['id']]);

seccion('Unicidad del número');
$duplico = false;
try {
    getDB()->prepare('UPDATE usuarios SET whatsapp_phone = ? WHERE id = ?')->execute(['56911111111', $beto['id']]);
} catch (PDOException) {
    $duplico = true;
}
check($duplico, 'dos personas no pueden compartir el mismo número');

seccion('Configuración del agente por cuenta');
check(agenteConfig($cebra['id']) === ['contexto_empresa' => null, 'comportamiento' => null], 'sin fila -> campos null');
guardarAgenteConfig($cebra['id'], '  Somos una agencia.  ', 'Responde breve.');
$c = agenteConfig($cebra['id']);
check($c['contexto_empresa'] === 'Somos una agencia.' && $c['comportamiento'] === 'Responde breve.', 'guarda y recorta espacios');
guardarAgenteConfig($cebra['id'], '', '   ');
check(agenteConfig($cebra['id']) === ['contexto_empresa' => null, 'comportamiento' => null], 'vacío -> null (no cadena vacía)');

seccion('Registro de conversación');
registrarConversacionWa($cebra['id'], $ana['id'], '56911111111', 'in', 'hola');
registrarConversacionWa($cebra['id'], $ana['id'], '56911111111', 'out', 'respuesta');
registrarConversacionWa($cebra['id'], $ana['id'], '56911111111', 'otro', 'se ignora'); // dirección inválida
$n = (int) valor('SELECT COUNT(*) FROM agente_conversacion WHERE account_id = ?', [$cebra['id']]);
check($n === 2, 'guarda in/out y descarta direcciones inválidas');

// -------- Pantalla del panel --------
function paginaWa(string $script, int $usuario, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_panel.php') . ' ' . escapeshellarg($script) . ' '
        . escapeshellarg(json_encode(['usuario' => $usuario] + $opciones)));
    return json_decode((string) $salida, true) ?: ['status' => 0, 'cuerpo' => (string) $salida, 'flashes' => [], 'sesion' => []];
}
$postWa = static fn (int $usuario, array $datos): array => paginaWa('agente_wa.php', $usuario, ['metodo' => 'POST', 'post' => $datos]);
$waDe = static fn (int $id): array => getDB()->query('SELECT whatsapp_phone, whatsapp_activo FROM usuarios WHERE id = ' . $id)->fetch();

seccion('Panel: acceso y edición');
check(paginaWa('agente_wa.php', $beto['id'])['status'] === 403, 'un miembro no entra al Agente de WhatsApp');
$p = paginaWa('agente_wa.php', $ana['id']);
check($p['status'] === 200 && str_contains($p['cuerpo'], 'Números del equipo') && str_contains($p['cuerpo'], 'name="contexto_empresa"'),
    'el administrador ve la configuración y los números del equipo');

$postWa($ana['id'], ['accion' => 'guardar_numero', 'id' => $beto['id'], 'whatsapp_phone' => '+569 4444 4444']);
check(($waDe($beto['id'])['whatsapp_phone'] ?? '') === '56944444444', 'guarda el número normalizado');

$r = $postWa($ana['id'], ['accion' => 'guardar_numero', 'id' => $beto['id'], 'whatsapp_phone' => '56911111111']);
check(($waDe($beto['id'])['whatsapp_phone'] ?? '') === '56944444444'
    && str_contains(json_encode($r['flashes'], JSON_UNESCAPED_UNICODE), 'asignado a otra persona'), 'rechaza un número ya usado por otra persona');

$r = $postWa($ana['id'], ['accion' => 'activar', 'id' => $ana['id']]); // Ana ya tenía número
check((int) ($waDe($ana['id'])['whatsapp_activo'] ?? 0) === 1, 'enciende el agente para quien tiene número');

$r = $postWa($zoe['id'], ['accion' => 'activar', 'id' => $zoe['id']]); // Zoe es de otra cuenta
// (control cruzado) Ana no puede tocar a Zoe: el UPDATE lleva account_id, así que no cambia nada.
$r = $postWa($ana['id'], ['accion' => 'guardar_numero', 'id' => $zoe['id'], 'whatsapp_phone' => '56955555555']);
check(($waDe($zoe['id'])['whatsapp_phone'] ?? null) !== '56955555555', 'un admin no edita números de otra empresa');

// Primero enciende a Beto (tiene número) para comprobar que vaciar también apaga.
$postWa($ana['id'], ['accion' => 'activar', 'id' => $beto['id']]);
check((int) ($waDe($beto['id'])['whatsapp_activo'] ?? 0) === 1, 'enciende a Beto antes de vaciar');
$postWa($ana['id'], ['accion' => 'guardar_numero', 'id' => $beto['id'], 'whatsapp_phone' => '']);
$waBeto = $waDe($beto['id']);
check($waBeto['whatsapp_phone'] === null && (int) $waBeto['whatsapp_activo'] === 0,
    'vaciar el número también apaga el agente');

$postWa($ana['id'], ['accion' => 'guardar_config', 'contexto_empresa' => 'Ctx', 'comportamiento' => 'Comp']);
$c = agenteConfig($cebra['id']);
check($c['contexto_empresa'] === 'Ctx' && $c['comportamiento'] === 'Comp', 'guarda la configuración del agente desde el panel');

// -------- Fase 2: historial de conversación --------
seccion('Historial de conversación (memoria del agente)');
registrarConversacionWa($cebra['id'], $ana['id'], '56911111111', 'in', 'hola de nuevo');
registrarConversacionWa($cebra['id'], $ana['id'], '56911111111', 'out', 'hola, ¿en qué te ayudo?');
$h = historialConversacionWa($cebra['id'], '56911111111', 10);
check(count($h) >= 2 && $h[count($h) - 1]['direccion'] === 'out' && $h[count($h) - 1]['texto'] === 'hola, ¿en qué te ayudo?',
    'devuelve el historial del número en orden cronológico');
check(historialConversacionWa($cebra['id'], '56900000000', 10) === [], 'un número sin conversación -> historial vacío');

// -------- Fase 2: alertas proactivas --------
seccion('Alertas proactivas: suscripción, revisión y confirmación');
$numAna = '56911111111';           // número de Ana (cuenta Cebra)
// Consentimiento explícito (journey, paso 2): sin opt-in vigente el agente NO envía avisos proactivos.
// Ana dio su consentimiento, así que sus alertas fluyen (abajo se prueba el caso sin consentimiento).
registrarConsentimientoWa($cebra['id'], $ana['id'], $numAna, 'opt_in', 'test');
$cierreProximo = date('Y-m-d H:i:s', strtotime('+10 hours'));
$cierreLejano = date('Y-m-d H:i:s', strtotime('+40 days'));
getDB()->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, organismo_nombre, region, moneda, monto_estimado, fecha_publicacion, fecha_cierre, huella, fuente_ultima, ingested_at)
    VALUES ('9999-1-LE26', 'Licitación de prueba alerta', 5, 'Publicada', 'MUNICIPALIDAD X', 'Región Metropolitana', 'CLP', 1000000, NOW(), ?, 'h1', 'api', NOW())")->execute([$cierreLejano]);
getDB()->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, organismo_nombre, region, moneda, monto_estimado, fecha_publicacion, fecha_cierre, huella, fuente_ultima, ingested_at)
    VALUES ('9999-2-LE26', 'Licitación que cierra pronto', 5, 'Publicada', 'MUNICIPALIDAD Y', 'Región Metropolitana', 'CLP', 1000000, NOW(), ?, 'h2', 'api', NOW())")->execute([$cierreProximo]);
$licId1 = (int) valor("SELECT id FROM licitaciones WHERE codigo_externo = '9999-1-LE26'");

// Suscripción de estado: captura el estado actual como referencia (no hay decisión -> 'nueva').
$r = crearAlertaWa($cebra['id'], $ana['id'], $numAna, '9999-1-LE26', 'estado');
check($r['alerta']['tipo'] === 'estado' && $r['alerta']['estado_referencia'] === 'nueva' && $r['licitacion']['codigo'] === '9999-1-LE26',
    'crea la suscripción de estado y captura la referencia actual');
check(count(listarAlertasWa($cebra['id'], $numAna)) === 1, 'listarAlertasWa muestra la suscripción activa');
check(revisarAlertasWa() === [], 'sin cambios todavía -> no hay avisos pendientes');

// Cambia el estado de seguimiento -> aparece un cambio pendiente.
getDB()->prepare("INSERT INTO decisiones (account_id, licitacion_id, seguimiento) VALUES (?, ?, 'interesa')")->execute([$cebra['id'], $licId1]);
$cambios = revisarAlertasWa();
check(count($cambios) === 1 && $cambios[0]['tipo'] === 'estado' && $cambios[0]['antes'] === 'nueva' && $cambios[0]['ahora'] === 'interesa'
    && $cambios[0]['numero'] === $numAna && $cambios[0]['nueva_referencia']['estado_referencia'] === 'interesa',
    'detecta el cambio de estado con antes/ahora y la nueva referencia');

// Confirmar (como hace el agente tras enviar el WhatsApp) marca la referencia -> no se repite.
check(confirmarAlertaWa($cambios[0]['id'], $cebra['id'], $numAna, $cambios[0]['nueva_referencia']) === true, 'confirmarAlertaWa marca la referencia');
check(revisarAlertasWa() === [], 'tras confirmar, el mismo cambio ya no se avisa');

// Suscripción de cierre: la licitación 9999-2 cierra en 10 h (dentro de la ventana por defecto, 48 h).
crearAlertaWa($cebra['id'], $ana['id'], $numAna, '9999-2-LE26', 'cierre');
$cambios = revisarAlertasWa();
check(count($cambios) === 1 && $cambios[0]['tipo'] === 'cierre' && $cambios[0]['motivo'] === 'proximo'
    && $cambios[0]['nueva_referencia']['aviso_cierre_enviado'] === 1, 'avisa un cierre próximo (dentro de la ventana)');
confirmarAlertaWa($cambios[0]['id'], $cebra['id'], $numAna, $cambios[0]['nueva_referencia']);
check(revisarAlertasWa() === [], 'tras avisar el cierre próximo, no se repite');

// Gate de consentimiento (journey, paso 2): sin opt-in vigente el agente NO envía avisos proactivos.
getDB()->prepare("UPDATE decisiones SET seguimiento = 'preparando' WHERE account_id = ? AND licitacion_id = ?")->execute([$cebra['id'], $licId1]);
registrarConsentimientoWa($cebra['id'], $ana['id'], $numAna, 'opt_out', 'test');
check(revisarAlertasWa() === [], 'con el consentimiento revocado (opt-out) no se detecta ningún aviso proactivo');
check(tieneConsentimientoWaVigente($cebra['id'], $numAna) === false, 'tieneConsentimientoWaVigente refleja el opt-out');
registrarConsentimientoWa($cebra['id'], $ana['id'], $numAna, 'opt_in', 'test');
$tras = revisarAlertasWa();
check(tieneConsentimientoWaVigente($cebra['id'], $numAna) === true && count($tras) === 1 && $tras[0]['ahora'] === 'preparando',
    'al volver a dar el consentimiento (opt-in) el aviso vuelve a aparecer');
confirmarAlertaWa($tras[0]['id'], $cebra['id'], $numAna, $tras[0]['nueva_referencia']);

// Aislamiento: otro número no ve ni cancela las alertas de Ana.
check(listarAlertasWa($cebra['id'], '56900000000') === [], 'otro número no ve las alertas de Ana');
check(cancelarAlertaWa($cebra['id'], '56900000000', null, '9999-1-LE26') === 0, 'otro número no cancela las alertas de Ana');

// Cancelación por código.
check(cancelarAlertaWa($cebra['id'], $numAna, null, '9999-1-LE26') === 1, 'cancela por código');
check(count(listarAlertasWa($cebra['id'], $numAna)) === 1, 'queda solo la alerta de cierre');

// Errores controlados.
$errCodigo = false;
try { crearAlertaWa($cebra['id'], $ana['id'], $numAna, 'NO-EXISTE-0', 'estado'); } catch (InvalidArgumentException) { $errCodigo = true; }
check($errCodigo, 'una licitación fuera del índice no se puede vigilar');
$errTipo = false;
try { crearAlertaWa($cebra['id'], $ana['id'], $numAna, '9999-1-LE26', 'otro'); } catch (InvalidArgumentException) { $errTipo = true; }
check($errTipo, 'un tipo de alerta inválido se rechaza');

// -------- Fase 2: endpoint de servicio agente_wa_alertas.php (HTTP, token de servicio) --------
seccion('Endpoint de alertas (token de servicio, sobre HTTP simulado)');
$servicio = static function (string $ruta, array $opciones): array {
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_agente_servicio.php') . ' ' . escapeshellarg($ruta) . ' '
        . escapeshellarg(json_encode($opciones)));
    return json_decode((string) $salida, true) ?: ['ok' => false, 'error' => ['codigo' => 'respuesta_invalida', 'mensaje' => (string) $salida]];
};
$tok = 'token-de-servicio-de-prueba';
$r = $servicio('agente_wa_alertas.php', ['metodo' => 'POST', 'token' => 'token-malo', 'cuerpo' => ['accion' => 'crear']]);
check(($r['error']['codigo'] ?? '') === 'credenciales_invalidas', 'sin el token correcto -> 401');
$r = $servicio('agente_wa_alertas.php', ['metodo' => 'POST', 'token' => $tok,
    'cuerpo' => ['accion' => 'crear', 'account_id' => $cebra['id'], 'usuario_id' => $ana['id'], 'numero' => $numAna, 'codigo' => '9999-1-LE26', 'tipo' => 'estado']]);
check(($r['ok'] ?? false) === true && ($r['data']['alerta']['codigo'] ?? '') === '9999-1-LE26', 'POST accion=crear crea la suscripción');
$r = $servicio('agente_wa_alertas.php', ['metodo' => 'GET', 'token' => $tok, 'get' => ['accion' => 'listar', 'account_id' => $cebra['id'], 'numero' => $numAna]]);
check(($r['ok'] ?? false) === true && is_array($r['data']['alertas'] ?? null) && count($r['data']['alertas']) >= 1, 'GET accion=listar devuelve las suscripciones');
$r = $servicio('agente_wa_alertas.php', ['metodo' => 'GET', 'token' => $tok, 'get' => ['accion' => 'revisar']]);
check(($r['ok'] ?? false) === true && array_key_exists('cambios', $r['data'] ?? []), 'GET accion=revisar responde la lista de cambios');
$r = $servicio('agente_wa_alertas.php', ['metodo' => 'POST', 'token' => $tok,
    'cuerpo' => ['accion' => 'crear', 'account_id' => $cebra['id'], 'numero' => $numAna, 'codigo' => 'NO-EXISTE-0', 'tipo' => 'estado']]);
check(($r['error']['codigo'] ?? '') === 'alerta_invalida', 'crear sobre una licitación inexistente -> 422');

terminar();
