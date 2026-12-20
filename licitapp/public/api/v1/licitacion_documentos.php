<?php
/**
 * GET /api/v1/licitacion_documentos.php?licitacion_id=… — lista los documentos de la carpeta de oferta.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/licitaciones_privadas.php';

$accountId = (int) $cuenta['account_id'];
$licitacionId = (int) (parametro('licitacion_id') ?? 0);
// Sin licitacion_id devuelve el conjunto vacío: así listados "en blanco" no son errores de autorización.
if ($licitacionId <= 0) {
    jsonOk(['licitacion_id' => null, 'documentos' => []]);
}
if (licitacionPrivadaPorId($accountId, $licitacionId) === null) {
    jsonError(404, 'no_disponible', 'La licitación privada no existe para esta cuenta.');
}

jsonOk(['licitacion_id' => $licitacionId, 'documentos' => documentosLicitacionPrivada($accountId, $licitacionId)]);
