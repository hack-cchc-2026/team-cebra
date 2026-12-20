<?php
/**
 * GET /api/v1/precios.php — a qué precio se gana en el rubro: precio ganador como % del monto publicado (estimado de
 * la licitación o disponible de la Compra Ágil), cuántas veces ganó la oferta más baja, por competencia y por tipo de
 * comprador. Con monto (CLP) devuelve también el rango en pesos; modalidad (licitacion | compra_agil) limita a una.
 * Filtros: region, tipo_comprador (texto).
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_mercado.php';

$id = $cuenta['account_id'];
$f = filtrosMercadoApi($id);
$modalidad = parametro('modalidad');
if ($modalidad !== null && !in_array($modalidad, ['licitacion', 'compra_agil'], true)) {
    jsonError(400, 'modalidad_invalida', 'modalidad debe ser "licitacion" o "compra_agil"');
}
$monto = parametro('monto');
if ($monto !== null && (!is_numeric($monto) || (float) $monto <= 0)) {
    jsonError(400, 'monto_invalido', 'monto debe ser un número positivo en pesos');
}

$datos = ['cuenta' => $cuenta['cuenta'], 'filtros' => filtrosMercadoTexto($f) + ['modalidad' => $modalidad, 'monto_clp' => $monto !== null ? (float) $monto : null]];
foreach (['licitacion' => 'casosPrecioLicitaciones', 'compra_agil' => 'casosPrecioComprasAgiles'] as $clave => $casos) {
    if ($modalidad !== null && $modalidad !== $clave) {
        continue;
    }
    $r = resumenPrecios($casos($id, $f));
    $datos[$clave] = resumenPreciosApi($r) + ['rango_en_pesos' => $monto !== null && $r['n'] ? [
        'p25' => round((float) $monto * $r['p25']), 'mediana' => round((float) $monto * $r['mediana']), 'p75' => round((float) $monto * $r['p75']),
    ] : null];
}

jsonOk($datos, metaMercado($id) + [
    'nota' => 'Precio ganador = oferta adjudicada / monto publicado. Se excluyen proporciones bajo 30 % o sobre 150 % (precios unitarios o errores). '
        . 'Es una referencia histórica, no la probabilidad de ganar: en licitación también pesa la evaluación técnica.',
]);
