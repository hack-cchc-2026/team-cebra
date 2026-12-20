<?php
/**
 * POST /api/v1/licitacion_documento.php — sube un documento a la carpeta de oferta de una privada.
 * multipart/form-data:
 *   licitacion_id · archivo (file) · nombre? · tipo? · numero_whatsapp? · origen?
 * Valida que la licitación sea privada de la cuenta, extensión + MIME real, tope 25 MB; dedup por sha256.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/licitaciones_privadas.php';

$autor = autorApi($cuenta);
$accountId = (int) $cuenta['account_id'];

// Sin multipart ni cuerpo, cae en la misma validación de cuerpo que el resto de POSTs.
if (empty($_POST) && empty($_FILES)) {
    cuerpoJson();
}
$licitacionId = isset($_POST['licitacion_id']) ? (int) $_POST['licitacion_id'] : 0;
if ($licitacionId <= 0) {
    jsonError(400, 'licitacion_requerida', 'Indica licitacion_id de la licitación privada.');
}
$archivo = $_FILES['archivo'] ?? null;
if (!is_array($archivo) || !isset($archivo['tmp_name']) || ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    $errores = [
        UPLOAD_ERR_INI_SIZE => 'El archivo supera el tamaño máximo del servidor.',
        UPLOAD_ERR_FORM_SIZE => 'El archivo supera el tamaño permitido.',
        UPLOAD_ERR_PARTIAL => 'La subida se interrumpió; inténtalo de nuevo.',
        UPLOAD_ERR_NO_FILE => 'Adjunta un archivo en el campo "archivo".',
    ];
    jsonError(400, 'archivo_invalido', $errores[(int) ($archivo['error'] ?? UPLOAD_ERR_NO_FILE)] ?? 'No pudimos recibir el archivo.');
}

try {
    $doc = guardarDocumentoLicitacion($accountId, $licitacionId, (string) $archivo['tmp_name'], (string) $archivo['name'], [
        'nombre' => $_POST['nombre'] ?? null,
        'tipo' => $_POST['tipo'] ?? null,
        'numero_whatsapp' => $_POST['numero_whatsapp'] ?? null,
        'origen' => $_POST['origen'] ?? null,
    ], $autor, true);
} catch (InvalidArgumentException $e) {
    jsonError(400, 'datos_invalidos', $e->getMessage());
} catch (RuntimeException $e) {
    jsonError(500, 'error_guardado', $e->getMessage());
}

jsonOk($doc);
