<?php
/**
 * POST /api/v1/completar_oferta.php — el agente completa la carpeta de oferta de una vez (al leer las bases): datos
 * (resumen, recomendacion, recomendacion_motivo, monto_oferta, garantia_seriedad_monto, garantia_seriedad_vence) y
 * listas requisitos, criterios, fechas y riesgos (cada ítem: titulo, detalle, tipo, excluyente, ponderacion,
 * autoevaluacion, fecha, responsable, fuente_archivo, fuente_pagina, fuente_cita). Un ítem con el mismo título se
 * actualiza, no se duplica. crear_tareas: una tarea por requisito pendiente. Se aplica directo y queda en la bitácora.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';

$autor = autorApi($cuenta);
$d = cuerpoJson();
$l = licitacionApi($cuenta, is_string($d['codigo'] ?? null) ? $d['codigo'] : null);
try {
    foreach (['requisitos', 'criterios', 'fechas', 'riesgos'] as $lista) {
        foreach ((array) ($d[$lista] ?? []) as $k => $item) {
            if (is_array($item) && array_key_exists('responsable', $item)) {
                $d[$lista][$k]['responsable_id'] = responsableApi($cuenta['account_id'], $item['responsable']);
            }
        }
    }
    $r = completarOferta($cuenta['account_id'], $l['id'], $d, $autor);
} catch (InvalidArgumentException $e) {
    errorEscrituraApi($e);
}
jsonOk(['resultado' => $r, 'carpeta' => ofertaParaApi($cuenta['account_id'], licitacionDeOferta($cuenta['account_id'], $l['codigo_externo']))], [
    'nota' => 'Carpeta actualizada a nombre de ' . $cuenta['usuario'] . ' (vía Claude). ' . NOTA_ESCRITURA_API,
]);
