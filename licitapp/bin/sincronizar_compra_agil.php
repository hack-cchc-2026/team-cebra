<?php
/**
 * Sincroniza las Compras Ágiles desde la API v2 (cron cada 15 minutos, de 07:00 a 23:00). La lógica está en
 * config/compra_agil.php: novedades por ventanas de publicación, detalle de las candidatas, estado de las que se
 * siguen y purga diaria. Usa el mismo ticket y el mismo tope diario que la API de licitaciones.
 *
 * Uso: php bin/sincronizar_compra_agil.php [--max-paginas=40] [--max-detalles=15] [--max-estados=15]
 *      [--desde="2026-10-05 08:00"] [--sin-novedades] [--sin-detalles] [--sin-estados]
 */

require __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/compra_agil.php';
soloCli();

$args = argumentos($argv);
if (!tomarLock('licitapp_compra_agil')) {
    logMsg('info', 'Otra sincronización de Compra Ágil está en curso; se omite esta ejecución');
    exit(0);
}
if (!env('CHILECOMPRA_TICKET')) {
    logMsg('error', 'Falta CHILECOMPRA_TICKET en .env: no se puede consultar la API de Compra Ágil');
    exit(1);
}
$desde = isset($args['desde']) ? strtotime((string) $args['desde']) : null;
if ($desde === false) {
    fwrite(STDERR, "--desde no es una fecha válida\n");
    exit(1);
}

$resumen = sincronizarCompraAgil([
    'max_paginas' => $args['max-paginas'] ?? null,
    'max_detalles' => $args['max-detalles'] ?? null,
    'max_estados' => $args['max-estados'] ?? null,
    'desde' => $desde !== null ? date('Y-m-d H:i:s', $desde) : null,
    'sin_novedades' => isset($args['sin-novedades']),
    'sin_detalles' => isset($args['sin-detalles']),
    'sin_estados' => isset($args['sin-estados']),
]);
logMsg('info', 'Sincronización de Compra Ágil terminada', $resumen);
