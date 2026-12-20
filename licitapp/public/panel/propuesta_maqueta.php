<?php
/**
 * MAQUETA de la propuesta comercial (Fase 2, incremento 10): versión sobria y legible de la versión en validación (o de
 * la actual si aún está en la Fase 1, marcada como vista previa), para revisar contenido, datos, precios y condiciones.
 * HTML imprimible («Guardar como PDF»). Solo la empresa dueña (la propuesta se busca con la cuenta de la sesión).
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require_once __DIR__ . '/../../config/ofertas.php';
require_once __DIR__ . '/../../config/vistas_propuesta_comercial.php';
require_once __DIR__ . '/../../config/propuesta_fases.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$codigo = is_string($_GET['codigo'] ?? null) ? mb_substr(trim($_GET['codigo']), 0, 40) : '';
try {
    $l = licitacionDeOferta($cuenta, $codigo);
    $p = propuestaComercialOError($cuenta, $l['id']);
    $flujo = flujoPropuesta($cuenta, $p);
    $ver = $flujo['fase'] === 2 && $flujo['version_en_validacion'] !== null ? $flujo['version_en_validacion'] : $p['version_actual'];
    $v = versionComercial($cuenta, $p['id'], $ver);
    if ($v === null || $v['estructura'] === null) {
        throw new InvalidArgumentException('Esa versión no tiene el borrador estructurado.');
    }
} catch (InvalidArgumentException $ex) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit($ex->getMessage());
}
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: private, no-store');
$css = versionAsset('propuesta-maqueta.css');
$nota = $flujo['fase'] === 2 ? 'MAQUETA en validación · versión ' . (int) $v['version'] . ' · texto ' . substr((string) $flujo['hash_en_validacion'], 0, 12) . '…'
    : 'Vista previa de la maqueta (la propuesta está en ' . nombreFase($flujo['fase']) . ') · versión ' . (int) $v['version'];
$html = htmlPropuestaComercial($v['estructura'], ['version' => (int) $v['version'], 'estado' => 'en_revision', 'aprobada_version' => null, 'publica' => false, 'modo' => 'maqueta',
    'logo_url' => null, 'fase' => nombreFase($flujo['fase'])]);
echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
    . '<title>Maqueta ' . e($l['codigo_externo']) . '</title><link rel="stylesheet" href="' . e($css) . '"></head><body class="pc-cuerpo">'
    . '<div class="pc-barra" role="note"><span>' . e($nota) . ' · <a style="color:#fff" href="propuesta_comercial.php?codigo=' . e(rawurlencode($l['codigo_externo'])) . '#fases">volver al panel</a></span>'
    . '<button type="button" data-imprimir>Guardar como PDF</button></div><main>' . $html . '</main><script src="' . e(versionAsset('propuesta-vivo.js')) . '"></script></body></html>';
