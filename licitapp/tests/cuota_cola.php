<?php
/**
 * Controlador de cuota (incluida concurrencia real entre procesos) y cola de trabajos.
 */

putenv('CHILECOMPRA_TOPE_DIARIO=5');
putenv('CHILECOMPRA_TOPE_REINTENTOS=2');
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/cuota.php';
require_once __DIR__ . '/../config/cola.php';

limpiarBase();

function lanzaCuota(callable $fn): bool
{
    try {
        $fn();
        return false;
    } catch (CuotaAgotada) {
        return true;
    }
}

seccion('Tope diario');
for ($i = 0; $i < 5; $i++) {
    reservarIntento();
}
check(lanzaCuota(static fn () => reservarIntento()), 'el sexto intento con tope 5 se rechaza');
check(estadoCuota()['intentos'] === 5 && estadoCuota()['disponibles'] === 0, 'contador en 5, sin disponibles');

seccion('Sub-tope de reintentos');
getDB()->exec('TRUNCATE api_cuota');
reservarIntento(true);
reservarIntento(true);
check(lanzaCuota(static fn () => reservarIntento(true)), 'tercer reintento con sub-tope 2 se rechaza');
check(!lanzaCuota(static fn () => reservarIntento()), 'un intento normal sigue permitido');

seccion('Detención del día');
detenerCuotaHoy('HTTP 429 de prueba');
check(lanzaCuota(static fn () => reservarIntento()), 'tras detener, ningún intento pasa');
check(estadoCuota()['detenida_motivo'] === 'HTTP 429 de prueba', 'motivo visible en el estado');

seccion('Concurrencia entre procesos');
getDB()->exec('TRUNCATE api_cuota');
putenv('CHILECOMPRA_TOPE_DIARIO=12');
$procesos = [];
for ($i = 0; $i < 3; $i++) {
    $procesos[] = popen(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_hijo_cuota.php') . ' 10', 'r');
}
$total = 0;
foreach ($procesos as $p) {
    $total += (int) stream_get_contents($p);
    pclose($p);
}
check($total === 12, "3 procesos × 10 intentos con tope 12 obtienen exactamente 12 (obtuvieron $total)");
check((int) valor('SELECT intentos FROM api_cuota') === 12, 'el contador nunca supera el tope');

seccion('Cola: deduplicación y prioridad');
encolarTrabajo('detalle', 'A', 50);
encolarTrabajo('detalle', 'A', 10);
encolarTrabajo('detalle', 'B', 20);
check((int) valor("SELECT COUNT(*) FROM trabajos") === 2, 'sin duplicados por clave');
check((int) valor("SELECT prioridad FROM trabajos WHERE clave = 'A'") === 10, 'conserva la prioridad más urgente');

seccion('Cola: reclamo y reintentos');
$t1 = reclamarTrabajo('detalle');
$t2 = reclamarTrabajo('detalle');
check($t1['clave'] === 'A' && $t2['clave'] === 'B', 'reclama por prioridad');
check(reclamarTrabajo('detalle') === null, 'no reclama trabajos ya tomados');
fallarTrabajo($t1, 'error de prueba');
check(valor("SELECT estado FROM trabajos WHERE clave = 'A'") === 'pendiente'
    && (int) valor("SELECT TIMESTAMPDIFF(MINUTE, NOW(), programado_en) FROM trabajos WHERE clave = 'A'") >= 4, 'falla: reprogramado ~5 min');
check(reclamarTrabajo('detalle') === null, 'no reclama antes de su hora');
completarTrabajo((int) $t2['id']);
encolarTrabajo('detalle', 'B', 30);
check(valor("SELECT estado FROM trabajos WHERE clave = 'B'") === 'pendiente' && (int) valor("SELECT intentos FROM trabajos WHERE clave = 'B'") === 0,
    'reencolar uno terminado lo reabre con intentos en 0');

seccion('Cola: recuperación de colgados y devolución');
$t = reclamarTrabajo('detalle');
getDB()->exec("UPDATE trabajos SET reclamado_at = NOW() - INTERVAL 20 MINUTE WHERE clave = 'B'");
check(recuperarColgados(15) === 1 && valor("SELECT estado FROM trabajos WHERE clave = 'B'") === 'pendiente', 'procesando > 15 min vuelve a pendiente');
$t = reclamarTrabajo('detalle');
devolverTrabajo($t);
check((int) valor("SELECT intentos FROM trabajos WHERE clave = 'B'") === 1, 'devolver no cuenta el intento');
getDB()->exec("UPDATE trabajos SET intentos = 4, programado_en = NOW() WHERE clave = 'A'");
$t = reclamarTrabajo('detalle');
fallarTrabajo($t, 'quinto fallo');
check(valor("SELECT estado FROM trabajos WHERE clave = 'A'") === 'fallido', 'al quinto intento queda fallido');

terminar();
