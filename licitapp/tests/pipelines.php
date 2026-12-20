<?php
/**
 * Pipelines del panel (Seguimiento y Cuentas objetivo) de punta a punta: las páginas cargan en sus dos vistas sin
 * avisos de PHP, tablero y lista muestran lo mismo, y las acciones de cuentas (JSON del tablero y formularios)
 * validan etapa, cuenta archivada, CSRF y empresa.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/cuentas.php';

limpiarBase();

/** Ejecuta una página o acción del panel con la sesión de $usuario (ver _panel.php). */
function pagina(string $script, int $usuario, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_panel.php') . ' ' . escapeshellarg($script) . ' '
        . escapeshellarg(json_encode(['usuario' => $usuario] + $opciones)));
    $r = json_decode((string) $salida, true);
    if (!is_array($r)) {
        return ['status' => 0, 'cuerpo' => (string) $salida, 'flashes' => [], 'json' => null];
    }
    return $r + ['json' => json_decode($r['cuerpo'], true)];
}

function sinAvisosPhp(string $html): bool
{
    return !preg_match('/(Warning|Notice|Deprecated|Fatal error|Uncaught)\b/', $html);
}

$dia = static fn (int $dias): string => date('Y-m-d', strtotime("$dias days")) . 'T15:00:00';
getDB()->beginTransaction();
foreach ([
    ['P-1', 'Campaña de verano', $dia(5), '7000', 'MUNICIPALIDAD DE PRUEBA'],
    ['P-2', 'Sitio web', $dia(12), '7000', 'MUNICIPALIDAD DE PRUEBA'],
    ['P-3', 'Video institucional', $dia(-30), '8000', 'SERVICIO DE PRUEBA'],
    ['P-4', 'Plan de medios', $dia(-60), '9000', 'GOBIERNO REGIONAL DE PRUEBA'],
] as [$codigo, $nombre, $cierre, $org, $orgNombre]) {
    $extra = ['Comprador' => ['CodigoOrganismo' => $org, 'NombreOrganismo' => $orgNombre]];
    if ($codigo === 'P-4') {
        $extra += ['CodigoEstado' => 8, 'Estado' => 'Adjudicada'];
    }
    guardarRegistro(registroDesdeApi(detalleApi($codigo, $nombre, $cierre, $extra)['Listado'][0]), 'api', date('Y-m-d H:i:s'));
}
getDB()->commit();
$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$otra = crearCuentaConPerfil('Otra agencia', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$zoe = crearUsuario($otra['id'], 'zoe@otra.test', 'Zoe');
$id = static fn (string $codigo): int => licitacionIdPorCodigo($codigo);
guardarDecision($cebra['id'], $id('P-1'), $ana['id'], ['seguimiento' => 'interesa']);
guardarDecision($cebra['id'], $id('P-2'), $ana['id'], ['seguimiento' => 'preparando']);
guardarDecision($cebra['id'], $id('P-3'), $ana['id'], ['seguimiento' => 'postulada']);
guardarDecision($cebra['id'], $id('P-4'), $ana['id'], ['seguimiento' => 'ganada']);
// La postulada lleva 70 días en su etapa (el plazo es 60).
getDB()->prepare("UPDATE decisiones_historial SET created_at = NOW() - INTERVAL 70 DAY WHERE licitacion_id = ? AND campo = 'seguimiento'")->execute([$id('P-3')]);

seccion('Seguimiento: tablero y lista');
$s = pagina('seguimiento.php', $ana['id']);
check($s['status'] === 200 && sinAvisosPhp($s['cuerpo']), 'la página carga sin avisos de PHP');
check(substr_count($s['cuerpo'], 'class="tarjeta"') === 4 && substr_count($s['cuerpo'], 'class="fila-pipeline"') === 4, 'tablero y lista muestran las mismas 4 licitaciones');
check(!str_contains($s['cuerpo'], 'data-carril="senal"') && !str_contains($s['cuerpo'], 'Antes de publicarse') && !str_contains($s['cuerpo'], 'data-ver-carril="senal"')
    && str_contains($s['cuerpo'], 'data-carril="interesa"'), 'el tablero empieza en Interesa: sin la columna «Señal» (SENALES_EN_SEGUIMIENTO = false)');
check(preg_match('/data-panel-vista="tablero">/', $s['cuerpo']) && preg_match('/data-panel-vista="lista" hidden>/', $s['cuerpo']), 'por defecto se ve el tablero');
$l = pagina('seguimiento.php', $ana['id'], ['get' => ['vista' => 'lista']]);
check(preg_match('/data-panel-vista="lista">/', $l['cuerpo']) && preg_match('/data-panel-vista="tablero" hidden>/', $l['cuerpo']), '?vista=lista muestra la lista');
check(preg_match('/data-dias-etapa="70" data-limite="60" data-estancada/', $s['cuerpo']) === 1, 'la postulada de hace 70 días queda marcada "sin avanzar"');
$z = pagina('seguimiento.php', $zoe['id']);
check($z['status'] === 200 && !str_contains($z['cuerpo'], 'Campaña de verano'), 'otra empresa no ve mi pipeline');

seccion('Cuentas objetivo: tablero, lista y plan');
$c7 = guardarCuenta($cebra['id'], '7000', ['nivel' => 1]);
$c8 = guardarCuenta($cebra['id'], '8000', ['nivel' => 2, 'etapa' => 'relacion']);
guardarCuenta($cebra['id'], '9000', ['nivel' => 3]);
$c = pagina('cuentas_objetivo.php', $ana['id']);
check($c['status'] === 200 && sinAvisosPhp($c['cuerpo']), 'la página carga sin avisos de PHP');
check(substr_count($c['cuerpo'], 'class="carril"') === 4 && substr_count($c['cuerpo'], 'tarjeta tarjeta-cuenta') === 3 && substr_count($c['cuerpo'], 'class="fila-pipeline"') === 3,
    'cuatro etapas; tablero y lista con las 3 cuentas');
check(substr_count($c['cuerpo'], 'data-sugerencia-cliente') === 2 && str_contains($c['cuerpo'], 'Ganaste 1 licitación suya'),
    'la cuenta con una licitación ganada muestra "¿Ya es cliente?" (en tarjeta y fila)');
$cl = pagina('cuentas_objetivo.php', $ana['id'], ['get' => ['vista' => 'lista', 'q' => 'servicio de prueba']]);
check(substr_count($cl['cuerpo'], 'class="fila-pipeline"') === 1 && preg_match('/data-panel-vista="lista">/', $cl['cuerpo']), 'los filtros del servidor respetan la vista');
$p = pagina('plan_cuenta.php', $ana['id'], ['get' => ['codigo' => '8000']]);
check($p['status'] === 200 && sinAvisosPhp($p['cuerpo']) && preg_match('/<option value="relacion" selected>/', $p['cuerpo']) && str_contains($p['cuerpo'], 'data-etapa-cuenta="relacion"'),
    'el plan muestra y permite cambiar la etapa');
require_once __DIR__ . '/../config/senales.php';
$sp = crearSenal($cebra['id'], ['organismo' => '8000', 'titulo' => 'Señal de prueba del plan'], $ana['id']);
$p = pagina('plan_cuenta.php', $ana['id'], ['get' => ['codigo' => '8000']]);
check(sinAvisosPhp($p['cuerpo']) && str_contains($p['cuerpo'], 'Señal de prueba del plan') && str_contains($p['cuerpo'], 'name="accion" value="estado_senal"')
    && str_contains($p['cuerpo'], 'name="senal_id" value="' . $sp['id'] . '"'), 'las señales se trabajan en el plan de la cuenta (descartar desde ahí)');
$z = pagina('plan_cuenta.php', $zoe['id'], ['get' => ['codigo' => '8000']]);
check(!str_contains($z['cuerpo'], 'Señal de prueba del plan'), 'otra empresa no ve mis señales en el plan');

seccion('Mover cuentas (JSON del tablero)');
$mover = static fn (int $usuario, string $codigo, string $etapa, bool $csrf = true): array => pagina('cuentas_accion.php', $usuario,
    ['metodo' => 'POST', 'json' => true, 'csrf' => $csrf, 'post' => ['accion' => 'guardar_cuenta', 'codigo' => $codigo, 'etapa' => $etapa]]);
$r = $mover($ana['id'], '7000', 'contacto');
check($r['status'] === 200 && $r['json']['ok'] && $r['json']['cuenta']['etapa'] === 'contacto' && cuentaPorId($cebra['id'], $c7['id'])['etapa'] === 'contacto',
    'mueve la cuenta y responde la etapa guardada');
check($mover($ana['id'], '7000', 'ganada')['status'] === 422 && cuentaPorId($cebra['id'], $c7['id'])['etapa'] === 'contacto', 'una etapa desconocida se rechaza (422)');
check($mover($ana['id'], '7000', 'relacion', false)['status'] === 419 && cuentaPorId($cebra['id'], $c7['id'])['etapa'] === 'contacto', 'sin token CSRF no cambia nada (419)');
archivarCuenta($cebra['id'], '9000');
$r = $mover($ana['id'], '9000', 'cliente');
check($r['status'] === 422 && str_contains($r['json']['error'], 'ya no está') && !cuentaPorOrganismo($cebra['id'], '9000')['activa'],
    'mover una cuenta quitada no la reactiva');
$r = $mover($zoe['id'], '8000', 'cliente');
check($r['status'] === 422 && cuentaPorId($cebra['id'], $c8['id'])['etapa'] === 'relacion' && cuentaPorOrganismo($otra['id'], '8000') === null,
    'otra empresa no puede mover mis cuentas (ni crearse una al intentarlo)');

seccion('Formularios del plan');
$f = pagina('cuentas_accion.php', $ana['id'], ['metodo' => 'POST', 'post' => ['accion' => 'guardar_cuenta', 'codigo' => '8000', 'etapa' => 'cliente', 'volver' => 'plan_cuenta.php?codigo=8000']]);
check(($f['flashes'][0]['tipo'] ?? '') === 'ok' && cuentaPorId($cebra['id'], $c8['id'])['etapa'] === 'cliente', 'el formulario del plan cambia la etapa');
guardarCuenta($cebra['id'], '9000', ['nivel' => 3]);
$c9 = cuentaPorOrganismo($cebra['id'], '9000');
$f = pagina('cuentas_accion.php', $ana['id'], ['metodo' => 'POST', 'post' => ['accion' => 'crear_tarea', 'codigo' => '9000', 'titulo' => 'Enviar una guía útil', 'contacto' => '1', 'hecha' => '1']]);
check(str_contains($f['flashes'][0]['mensaje'] ?? '', 'Primer contacto') && cuentaPorId($cebra['id'], $c9['id'])['etapa'] === 'contacto',
    'registrar el primer contacto hecho pasa la cuenta a Primer contacto y lo avisa');

terminar();
