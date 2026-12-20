<?php
/**
 * POST /api/v1/item_oferta.php — cambia un ítem de la carpeta (estado listo/pendiente/no_aplica, responsable,
 * autoevaluación, fecha, título, detalle, fuente…) o lo quita (quitar: true). Cuerpo: codigo, item_id y los campos.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';

$autor = autorApi($cuenta);
$d = cuerpoJson();
$l = licitacionApi($cuenta, is_string($d['codigo'] ?? null) ? $d['codigo'] : null);
$item = itemOfertaPorId($cuenta['account_id'], (int) ($d['item_id'] ?? 0));
if ($item === null || $item['licitacion_id'] !== $l['id'] || $item['anulado']) {
    jsonError(404, 'item_no_encontrado', 'Ese ítem no está en la carpeta de esta licitación. Usa ver_oferta para ver los ids.');
}
try {
    if (!empty($d['quitar'])) {
        anularItemOferta($cuenta['account_id'], $item['id'], $autor);
        jsonOk(['quitado' => $item['titulo']], ['nota' => 'Se puede deshacer desde la bitácora del panel.']);
    }
    $cambios = array_intersect_key($d, array_flip(['titulo', 'detalle', 'tipo', 'excluyente', 'ponderacion', 'autoevaluacion', 'fecha', 'estado', 'fuente_archivo',
        'fuente_pagina', 'fuente_cita']));
    if (array_key_exists('responsable', $d)) {
        $cambios['responsable_id'] = responsableApi($cuenta['account_id'], $d['responsable']);
    }
    $i = guardarItemOferta($cuenta['account_id'], $l['id'], $cambios, $autor, $item['id']);
    if (($cambios['estado'] ?? null) === 'listo' && $i['tarea_id'] !== null && $i['tarea_estado'] === 'pendiente') {
        actualizarTarea($cuenta['account_id'], $i['tarea_id'], ['estado' => 'hecha'], $autor);
        $i = itemOfertaPorId($cuenta['account_id'], $i['id']);
    }
} catch (InvalidArgumentException $e) {
    errorEscrituraApi($e);
}
jsonOk(['item' => itemOfertaParaApi($i)], ['nota' => NOTA_ESCRITURA_API]);
