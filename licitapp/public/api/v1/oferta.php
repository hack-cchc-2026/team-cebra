<?php
/**
 * GET /api/v1/oferta.php?codigo= — carpeta de oferta de una licitación: datos públicos, estado, resumen y recomendación,
 * montos y garantía, requisitos, criterios, fechas clave y riesgos (con su fuente), documentos (solo nombre), tareas
 * pendientes, el equipo y los últimos cambios.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';

$l = licitacionApi($cuenta, parametro('codigo'));
jsonOk(ofertaParaApi($cuenta['account_id'], $l), ['nota' => NOTA_ESCRITURA_API . ' Cita siempre archivo y página de las bases al completar la carpeta.']);
