<?php
/**
 * Historial de Compra Ágil desde el ZIP mensual de cotizaciones de ChileCompra (cron diario; solo procesa si el
 * archivo cambió). La lógica está en config/ingesta_cot.php.
 *
 * Uso:
 *   php bin/ingesta_cot.php                     los tres meses anteriores (el del mes en curso se publica al terminar)
 *   php bin/ingesta_cot.php --mes=2026-09       un mes
 *   php bin/ingesta_cot.php --desde=2025-10     varios meses, hasta el anterior (o hasta --hasta=AAAA-MM)
 *   Opciones: --forzar (aunque no haya cambiado)  --archivo=ruta.zip (con --mes)
 */

require __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/ingesta_cot.php';
soloCli();

$args = argumentos($argv);
if (!tomarLock('licitapp_ingesta_cot')) {
    logMsg('info', 'Otra ingesta de cotizaciones está en curso; se omite esta ejecución');
    exit(0);
}

$anterior = new DateTimeImmutable('first day of last month');
$meses = [];
if (isset($args['mes'])) {
    $meses[] = validarMes((string) $args['mes']);
} elseif (isset($args['desde'])) {
    $hasta = isset($args['hasta']) ? min($anterior, new DateTimeImmutable(validarMes((string) $args['hasta']) . '-01')) : $anterior;
    for ($m = new DateTimeImmutable(validarMes((string) $args['desde']) . '-01'); $m <= $hasta; $m = $m->modify('+1 month')) {
        $meses[] = $m->format('Y-m');
    }
} else {
    $meses = [$anterior->modify('-2 months')->format('Y-m'), $anterior->modify('-1 month')->format('Y-m'), $anterior->format('Y-m')];
}

$codigoSalida = 0;
foreach ($meses as $mes) {
    $inicio = microtime(true);
    try {
        $r = ingestarCotizacionesMes($mes, ['forzar' => isset($args['forzar']), 'archivo' => isset($args['archivo']) ? (string) $args['archivo'] : null]);
        $r['segundos'] = round(microtime(true) - $inicio, 1);
        $r['memoria_mb'] = round(memory_get_peak_usage() / 1048576, 1);
        logMsg('info', "Cotizaciones de Compra Ágil $mes: {$r['estado']}", $r);
    } catch (Throwable $e) {
        logMsg('error', "Cotizaciones de Compra Ágil $mes fallaron: " . $e->getMessage());
        $codigoSalida = 1;
    }
}
exit($codigoSalida);
