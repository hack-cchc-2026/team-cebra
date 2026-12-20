<?php
/**
 * Descarga de un documento del expediente de una cuenta: solo para usuarios de la misma empresa y si no fue retirado.
 * Los archivos viven fuera de public/ (storage/expedientes/{empresa}/{sha256}). PDF e imágenes se abren en el navegador,
 * aislados (CSP sandbox); Word y Excel se descargan.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require_once __DIR__ . '/../../config/expediente.php';

$u = requerirLogin();
$doc = documentoPorId((int) $u['account_id'], (int) ($_GET['id'] ?? 0));
$ruta = $doc && !$doc['anulado'] ? rutaDocumento($doc) : null;
if ($ruta === null || !is_file($ruta)) {
    http_response_code(404);
    exit('Documento no disponible.');
}
$enLinea = in_array($doc['mime'], ['application/pdf', 'image/png', 'image/jpeg'], true);
$nombre = $doc['nombre'];
$extension = array_search($doc['mime'], array_map(static fn (array $m): string => $m[0], FORMATOS_DOCUMENTO), true) ?: '';
if ($extension !== '' && !str_ends_with(mb_strtolower($nombre), '.' . $extension)) {
    $nombre .= '.' . $extension;
}
header('Content-Type: ' . $doc['mime']);
header('Content-Length: ' . filesize($ruta));
header('Content-Disposition: ' . ($enLinea ? 'inline' : 'attachment') . "; filename=\"" . preg_replace('/[^A-Za-z0-9._ -]+/', '_', $nombre) . "\"; filename*=UTF-8''" . rawurlencode($nombre));
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: sandbox');
header('Cache-Control: private, no-store');
readfile($ruta);
