<?php
/**
 * Limpia los montos en pesos absurdos en TODAS las monedas (la migración 022 solo pudo cubrir las licitaciones en
 * pesos: convertir UF, UTM, USD o EUR necesita las tasas del .env). Aplica la misma regla que la ingesta
 * (montoPlausibleSegun): más de FACTOR_MAXIMO_SOBRE_ESTIMADO veces el estimado en pesos (con un estimado de al menos
 * ESTIMADO_MINIMO_COMPARABLE) o el máximo del tramo de su tipo de licitación. Deja nulos los montos en pesos; los
 * originales se conservan.
 * Idempotente. Después recalcula el resumen de proveedores.
 *
 * Uso: php bin/limpiar_montos.php [--simular]
 */

require __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/inteligencia.php';
require_once __DIR__ . '/../config/proveedores.php';
soloCli();

$args = argumentos($argv);
$db = getDB();
$estimado = sqlMontoClp();
// Máximo del tramo del tipo de licitación en pesos (solo los tipos con tope).
$casos = '';
foreach (TRAMOS_UTM_POR_TIPO as $tipo => [, $maximo]) {
    if ($maximo !== null) {
        $casos .= ' WHEN ' . $db->quote($tipo) . ' THEN ' . ($maximo * (float) env('VALOR_UTM', '69000'));
    }
}
$condicion = "(($estimado >= " . ESTIMADO_MINIMO_COMPARABLE . ' AND %1$s > ' . FACTOR_MAXIMO_SOBRE_ESTIMADO . " * $estimado)"
    . ' OR %1$s > ' . FACTOR_MAXIMO_SOBRE_ESTIMADO . " * (CASE l.tipo$casos ELSE NULL END))";
$cambios = [
    'ofertas adjudicadas' => ['ofertas o JOIN licitaciones l ON l.id = o.licitacion_id', 'o.total_adjudicado_clp'],
    'ofertas (monto ofertado)' => ['ofertas o JOIN licitaciones l ON l.id = o.licitacion_id', 'o.total_ofertado_clp'],
    'licitaciones adjudicadas' => ['licitaciones l', 'l.monto_adjudicado_clp'],
];
foreach ($cambios as $rotulo => [$tablas, $columna]) {
    $where = sprintf($condicion, $columna);
    $n = (int) $db->query("SELECT COUNT(*) FROM $tablas WHERE $where")->fetchColumn();
    if (!isset($args['simular']) && $n > 0) {
        $db->exec("UPDATE $tablas SET $columna = NULL WHERE $where");
    }
    echo str_pad($rotulo, 28) . ($args['simular'] ?? false ? 'se limpiarían ' : 'limpiadas ') . $n . "\n";
}
if (!isset($args['simular'])) {
    $filas = resumenProveedoresMercado(true);
    echo "Resumen de proveedores recalculado ($filas filas).\n";
}
