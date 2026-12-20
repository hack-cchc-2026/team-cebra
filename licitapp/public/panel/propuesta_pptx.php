<?php
/**
 * Descarga la propuesta comercial en PowerPoint (?codigo=, opcional &version=). Solo la empresa dueña (la propuesta se
 * busca con la cuenta de la sesión). El archivo lleva la marca de Licitadorapp y el sello BORRADOR si no está aprobada.
 * Con &final=1 (incremento 10, Fase 3) entrega la PIEZA FINAL con el KV oficial: solo si hay una pieza final vigente, y
 * vuelve a verificar en cada descarga que el texto sea idéntico al aprobado (si no, 409 y no entrega nada).
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require_once __DIR__ . '/../../config/ofertas.php';
require_once __DIR__ . '/../../config/pptx_propuesta.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$codigo = is_string($_GET['codigo'] ?? null) ? mb_substr(trim($_GET['codigo']), 0, 40) : '';
$noHay = static function (string $msg): never {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg;
    exit;
};
try {
    $l = licitacionDeOferta($cuenta, $codigo);
} catch (InvalidArgumentException) {
    $noHay('Licitación no encontrada.');
}
$p = propuestaComercialDisponible() ? propuestaComercial($cuenta, $l['id']) : null;
if ($p === null || $p['version_actual'] < 1) {
    $noHay('Aún no hay borrador de propuesta comercial.');
}
if (($_GET['final'] ?? '') === '1') {
    require_once __DIR__ . '/../../config/propuesta_fases.php';
    $f = fasesPropuestaDisponibles() ? flujoPropuesta($cuenta, $p) : null;
    $val = $f && $f['final'] ? validacionPorId($cuenta, $f['final']['validacion_id']) : null;
    if ($f === null || $f['fase'] !== 3 || $f['final'] === null || $val === null) {
        $noHay('Aún no hay pieza final: requiere una validación aprobada y pasar a la Fase 3.');
    }
    $vf = versionComercial($cuenta, $p['id'], $f['final']['version']);
    $opc = opcionesRenderFinal($p, $val);
    $chk = verificarTextoFinal($vf['estructura'], $f['final']['hash_aprobado'], $vf['version'], $opc);
    if (!$chk['ok']) {
        http_response_code(409);
        header('Content-Type: text/plain; charset=utf-8');
        exit('El texto de la pieza final ya no es idéntico al aprobado: reabre la validación.');
    }
    $bin = pptxPropuestaComercial($vf['estructura'], $opc);
    $nombre = 'propuesta-comercial-' . preg_replace('/[^A-Za-z0-9-]+/', '-', $l['codigo_externo']) . '-v' . $vf['version'] . '-final.pptx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.presentationml.presentation');
    header('Content-Disposition: attachment; filename="' . $nombre . '"');
    header('Content-Length: ' . strlen($bin));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Texto-Sha256: ' . $chk['hash_final']);
    echo $bin;
    exit;
}
$ver = (int) ($_GET['version'] ?? 0) ?: $p['version_actual'];
$v = versionComercial($cuenta, $p['id'], $ver);
if ($v === null || $v['estructura'] === null) {
    $noHay('Esa versión no existe o no tiene el borrador estructurado.');
}
$bin = pptxPropuestaComercial($v['estructura'], ['version' => $ver, 'estado' => $p['estado'], 'aprobada_version' => $p['version_aprobada']]);
$aprobada = $p['estado'] === 'aprobada' && $p['version_aprobada'] === $ver;
$nombre = 'propuesta-comercial-' . preg_replace('/[^A-Za-z0-9-]+/', '-', $l['codigo_externo']) . '-v' . $ver . ($aprobada ? '' : '-borrador') . '.pptx';
header('Content-Type: application/vnd.openxmlformats-officedocument.presentationml.presentation');
header('Content-Disposition: attachment; filename="' . $nombre . '"');
header('Content-Length: ' . strlen($bin));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
echo $bin;
