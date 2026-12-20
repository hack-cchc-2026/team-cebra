<?php
/**
 * GET /api/v1/licitacion_documento_contenido.php?id=… — descarga autenticada del archivo (nunca por URL pública).
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/licitaciones_privadas.php';

$id = (int) (parametro('id') ?? 0);
if ($id <= 0) {
    jsonError(400, 'id_requerido', 'Indica id del documento.');
}
$accountId = (int) $cuenta['account_id'];
// Lo puede descargar la cuenta dueña o una cuenta ofertante invitada a la privada publicada (Fase 2).
$doc = documentoLicitacionParaViewer($accountId, $id);
if ($doc === null || $doc['anulado']) {
    jsonError(404, 'no_disponible', 'El documento no existe para esta cuenta o fue retirado.');
}
$ruta = rutaDocumentoLicitacion($doc);
if (!is_file($ruta)) {
    jsonError(404, 'archivo_no_encontrado', 'El contenido del documento no está disponible.');
}
header('Content-Type: ' . $doc['mime']);
header('Content-Length: ' . (string) $doc['bytes']);
header('Content-Disposition: attachment; filename="' . addcslashes($doc['nombre'], '"\\') . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($ruta);
exit;
