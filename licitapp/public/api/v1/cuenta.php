<?php
/**
 * GET /api/v1/cuenta.php?codigo= — expediente de una cuenta objetivo: plan (objetivo, meta, responsable), por qué es
 * cuenta objetivo, ventana de silencio, cómo evalúa el comprador, contactos, tareas pendientes y sugeridas, registros
 * recientes, señales, contratos por vencer, licitaciones en seguimiento y documentos (solo nombre y tipo).
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';

$c = cuentaApiPorCodigo($cuenta, parametro('codigo'));
jsonOk(expedienteParaApi($cuenta['account_id'], $c), [
    'nota' => 'Datos del equipo y del índice de Mercado Público. ' . NOTA_PROBIDAD_API
        . ' Para escribir: registrar_nota (notas y reuniones) y guardar_tarea.',
]);
