<?php
/**
 * Ingesta de descargas masivas mensuales (cron, 3 veces al día).
 *
 * Uso:
 *   php bin/ingesta_zip.php                     mes actual y los dos anteriores (ChileCompra sigue
 *                                               actualizándolos con cierres y adjudicaciones)
 *   php bin/ingesta_zip.php --mes=2026-09       un mes
 *   php bin/ingesta_zip.php --desde=2026-07     carga histórica hasta el mes actual (o hasta --hasta=AAAA-MM)
 *   php bin/ingesta_zip.php --historico         últimos INGESTA_MESES_HISTORICO meses
 *   Opciones: --forzar (aunque no haya cambiado)  --dry (solo cuenta)  --archivo=ruta.zip (con --mes)
 */

require __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/ingesta_zip.php';
soloCli();

$args = argumentos($argv);

if (!tomarLock('licitapp_ingesta_zip')) {
    logMsg('info', 'Otra ingesta ZIP está en curso; se omite esta ejecución');
    exit(0);
}

$hoy = new DateTimeImmutable('first day of this month');
$meses = [];
if (isset($args['mes'])) {
    $meses[] = validarMes((string) $args['mes']);
} elseif (isset($args['desde']) || isset($args['historico'])) {
    $desde = isset($args['desde'])
        ? new DateTimeImmutable(validarMes((string) $args['desde']) . '-01')
        : $hoy->modify('-' . max(0, (int) env('INGESTA_MESES_HISTORICO', '3') - 1) . ' months');
    $hasta = isset($args['hasta']) ? min($hoy, new DateTimeImmutable(validarMes((string) $args['hasta']) . '-01')) : $hoy;
    for ($m = $desde; $m <= $hasta; $m = $m->modify('+1 month')) {
        $meses[] = $m->format('Y-m');
    }
} else {
    $meses = [$hoy->modify('-2 months')->format('Y-m'), $hoy->modify('-1 month')->format('Y-m'), $hoy->format('Y-m')];
}

$opciones = [
    'forzar' => isset($args['forzar']),
    'dry' => isset($args['dry']),
    'archivo' => isset($args['archivo']) ? (string) $args['archivo'] : null,
];

$codigoSalida = 0;
foreach ($meses as $mes) {
    $inicio = microtime(true);
    try {
        $r = ingestarMes($mes, $opciones);
        $r['segundos'] = round(microtime(true) - $inicio, 1);
        $r['memoria_mb'] = round(memory_get_peak_usage() / 1048576, 1);
        logMsg('info', "Ingesta $mes: {$r['estado']}", $r);
    } catch (Throwable $e) {
        logMsg('error', "Ingesta $mes falló: " . $e->getMessage());
        $codigoSalida = 1;
    }
}
// Lo recién ingresado se suma al mercado de cada cuenta (incremental) y a las señales de sus cuentas objetivo.
if (empty($opciones['dry']) && tomarLock('licitapp_mercado')) {
    require_once __DIR__ . '/../config/senales.php';
    logMsg('info', 'Mercado actualizado', ['cuentas' => calcularMercadoTodas(), 'senales_nuevas' => sincronizarSenalesTodas()]);
}
exit($codigoSalida);
