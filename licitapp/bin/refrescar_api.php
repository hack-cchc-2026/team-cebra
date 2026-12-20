<?php
/**
 * Sincroniza licitaciones abiertas desde la API oficial (cron nocturno 22:00–07:00 + pasada liviana diurna).
 * La lógica está en config/refresco_api.php.
 *
 * Uso: php bin/refrescar_api.php [--max=200] [--sin-listado] [--sin-afinidad]
 */

require __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/refresco_api.php';
soloCli();

$args = argumentos($argv);

if (!tomarLock('licitapp_refresco_api')) {
    logMsg('info', 'Otro refresco de API está en curso; se omite esta ejecución');
    exit(0);
}
if (!env('CHILECOMPRA_TICKET')) {
    logMsg('error', 'Falta CHILECOMPRA_TICKET en .env: no se puede consultar la API (las descargas masivas siguen funcionando)');
    exit(1);
}

$resumen = ejecutarRefrescoApi([
    'max' => $args['max'] ?? null,
    'sin_listado' => isset($args['sin-listado']),
    'sin_afinidad' => isset($args['sin-afinidad']),
]);
logMsg('info', 'Refresco API terminado', $resumen);
