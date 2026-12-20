<?php
/**
 * GET /api/v1/cuentas.php — cuentas objetivo de la empresa (los compradores que el equipo trabaja), con etapa de la
 * relación, puntaje, próxima tarea, tareas atrasadas y ventana de silencio.
 * Filtros: q (nombre del organismo), etapa.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';

$etapa = parametro('etapa');
if ($etapa !== null && !isset(ETAPAS_CUENTA[$etapa])) {
    jsonError(400, 'etapa_invalida', 'Etapas: ' . implode(', ', array_keys(ETAPAS_CUENTA)));
}
$cuentas = cuentasObjetivo($cuenta['account_id'], ['q' => parametro('q')]);
if ($etapa !== null) {
    $cuentas = array_values(array_filter($cuentas, static fn (array $c): bool => $c['etapa'] === $etapa));
}
jsonOk(['cuenta' => $cuenta['cuenta'], 'total' => count($cuentas), 'cuentas' => array_map('cuentaListaParaApi', $cuentas)], [
    'etapas' => array_map(static fn (array $e): string => $e['nombre'], ETAPAS_CUENTA),
    'nota' => 'Usa ver_cuenta con el código para ver el expediente. ' . NOTA_PROBIDAD_API,
]);
