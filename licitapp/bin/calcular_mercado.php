<?php
/**
 * Marca las licitaciones históricas del rubro de cada cuenta (inteligencia de mercado).
 * Incremental: solo revisa lo nuevo, salvo que el perfil haya cambiado. Corre después de cada ingesta
 * (bin/ingesta_zip.php lo llama al terminar) y por cron cada hora para los perfiles editados. Después crea las
 * señales de los contratos por vencer de las cuentas objetivo y, si el perfil cambió, reevalúa las Compras Ágiles (así un
 * cambio de perfil guardado en el panel se refleja completo sin esperar la próxima sincronización de Compra Ágil).
 * En la pasada general, además, recalcula el resumen de proveedores de todo el mercado si está viejo.
 *
 * Uso: php bin/calcular_mercado.php [--cuenta=ID] [--todo]
 */

require __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/senales.php';
soloCli();

$args = argumentos($argv);
if (!tomarLock('licitapp_mercado')) {
    logMsg('info', 'Otro cálculo de mercado está en curso; se omite');
    exit(0);
}
$inicio = microtime(true);
$resultado = isset($args['cuenta'])
    ? [calcularMercadoCuenta((int) $args['cuenta'], isset($args['todo']))]
    : calcularMercadoTodas(isset($args['todo']));
$senales = isset($args['cuenta']) ? [(int) $args['cuenta'] => sincronizarSenales((int) $args['cuenta'])] : sincronizarSenalesTodas();
// Sin cambio de perfil no hace nada (compara la versión ya evaluada); la escritura es upsert, segura junto a la sincronización.
require_once __DIR__ . '/../config/compra_agil.php';
$perfiles = perfilesActivos();
$comprasAgiles = reevaluarComprasAgiles(isset($args['cuenta']) ? array_intersect_key($perfiles, [(int) $args['cuenta'] => true]) : $perfiles);
// Resumen de proveedores de todo el mercado (Competidores → Todo Mercado Público): solo en la pasada general y si
// tiene más de HORAS_RESUMEN_PROVEEDORES (tarda ~2 min sobre 2 millones de ofertas).
require_once __DIR__ . '/../config/proveedores.php';
$resumen = isset($args['cuenta']) ? null : resumenProveedoresMercado(isset($args['todo']));
logMsg('info', 'Mercado calculado', ['cuentas' => $resultado, 'senales_nuevas' => $senales, 'compras_agiles_reevaluadas' => $comprasAgiles,
    'resumen_proveedores' => $resumen, 'segundos' => round(microtime(true) - $inicio, 1)]);
