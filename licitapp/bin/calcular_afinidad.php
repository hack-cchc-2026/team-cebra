<?php
/**
 * Recalcula oportunidades (afinidad) de las licitaciones abiertas.
 * Por defecto solo lo nuevo o cambiado (versión de licitación o de perfil).
 *
 * Uso: php bin/calcular_afinidad.php [--cuenta=ID] [--todas]
 */

require __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/afinidad.php';
soloCli();

$args = argumentos($argv);
if (!tomarLock('licitapp_afinidad')) {
    logMsg('info', 'Otro cálculo de afinidad está en curso; se omite');
    exit(0);
}
$todas = isset($args['todas']);
$resultado = isset($args['cuenta'])
    ? [recalcularAfinidadCuenta((int) $args['cuenta'], $todas)]
    : recalcularAfinidadTodas($todas);
logMsg('info', 'Afinidad recalculada', ['cuentas' => $resultado]);
