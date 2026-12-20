<?php
/**
 * Consentimiento explícito de WhatsApp (journey del oferente, paso 2): registro append-only de opt-in/opt-out por
 * número y cuenta (fecha, origen, estado, versión del texto), el consentimiento VIGENTE como último evento, el alta
 * con número (registro/plataforma) que deja el opt-in, y el aislamiento entre empresas.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/agente_wa.php';
require_once __DIR__ . '/../config/plataforma.php';

limpiarBase();

$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$otra = crearCuentaConPerfil('Otra agencia', perfilCebra());
$num = '56911112222';

seccion('Sin registro no hay consentimiento vigente');
check(consentimientoWaVigente($cebra['id'], $num) === null, 'un número sin eventos no tiene consentimiento vigente');
check(tieneConsentimientoWaVigente($cebra['id'], $num) === false, 'sin registro no se envían avisos proactivos');

seccion('Registro append-only y consentimiento vigente = último evento');
registrarConsentimientoWa($cebra['id'], $ana['id'], $num, 'opt_in', 'panel');
$v = consentimientoWaVigente($cebra['id'], $num);
check($v !== null && $v['estado'] === 'opt_in' && $v['origen'] === 'panel' && $v['texto_version'] === CONSENTIMIENTO_WA_VERSION,
    'el opt-in queda con estado, origen y versión del texto');
check(tieneConsentimientoWaVigente($cebra['id'], $num) === true, 'con opt-in vigente sí se puede avisar');
registrarConsentimientoWa($cebra['id'], $ana['id'], $num, 'opt_out', 'panel');
check(tieneConsentimientoWaVigente($cebra['id'], $num) === false, 'el opt-out posterior revoca el consentimiento');
registrarConsentimientoWa($cebra['id'], $ana['id'], $num, 'opt_in', 'whatsapp');
check(tieneConsentimientoWaVigente($cebra['id'], $num) === true && consentimientoWaVigente($cebra['id'], $num)['origen'] === 'whatsapp',
    'un nuevo opt-in vuelve a habilitar y queda el origen del último evento');
check(count(historialConsentimientoWa($cebra['id'], $num)) === 3, 'el historial conserva los 3 eventos (append-only)');

seccion('Número inválido y estado inválido');
registrarConsentimientoWa($cebra['id'], $ana['id'], '123', 'opt_in', 'panel'); // número inválido: no debe registrar ni romper
check(consentimientoWaVigente($cebra['id'], '123') === null, 'un número inválido no deja registro (y no rompe)');
$lanzo = false;
try {
    registrarConsentimientoWa($cebra['id'], $ana['id'], $num, 'quizas', 'panel');
} catch (InvalidArgumentException) {
    $lanzo = true;
}
check($lanzo, 'un estado distinto de opt_in/opt_out se rechaza');

seccion('Alta con número (registro/plataforma) deja el opt-in con fecha');
$r = crearEmpresa('Empresa Nueva', 'piloto', 'Diego', 'diego@nueva.test', 'clave-larga-10', 'activa', 'registro', 'ofertante', '56933334444');
check(tieneConsentimientoWaVigente($r['id'], '56933334444') === true, 'crear la empresa con WhatsApp enciende el agente y registra el opt-in');
$ev = consentimientoWaVigente($r['id'], '56933334444');
check($ev['origen'] === 'registro' && $ev['estado'] === 'opt_in', 'el origen del consentimiento del registro es "registro"');

seccion('Aislamiento entre empresas');
check(consentimientoWaVigente($otra['id'], $num) === null, 'el consentimiento de una cuenta no es visible para otra');

terminar();
