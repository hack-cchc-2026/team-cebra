<?php
/** Resuelve enlaces públicos al hacer clic, manteniendo rápida la ficha local. */
require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require __DIR__ . '/../../config/fuentes_oficiales.php';

$u = requerirLogin();
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Método no permitido');
}
$codigo = is_string($_GET['codigo'] ?? null) ? strtoupper(trim($_GET['codigo'])) : '';
$recurso = is_string($_GET['recurso'] ?? null) ? $_GET['recurso'] : '';
if (!preg_match('/^[A-Z0-9][A-Z0-9\-]{2,39}$/D', $codigo) || !isset(RECURSOS_MERCADO_PUBLICO[$recurso])) {
    http_response_code(400);
    exit('Acceso inválido');
}
if (licitacionIdPorCodigo($codigo, (int) $u['account_id']) === null) {
    http_response_code(404);
    exit('Licitación no encontrada');
}
$limitado = !rateLimit('fuentes-cuenta:' . (int) $u['account_id'], 30, 300)
    || !rateLimit('fuentes-global', 120, 60);
if (!$limitado) {
    $destino = consultarRecursoOficial($codigo, $recurso);
    if ($destino !== null) {
        header('Location: ' . $destino, true, 302);
        exit;
    }
}
// Si el portal cambia o no habilita el recurso, damos una salida explícita a la ficha oficial.
if ($limitado) {
    http_response_code(429);
    header('Retry-After: 300');
}
shellInicio('oportunidades', RECURSOS_MERCADO_PUBLICO[$recurso]['titulo'], $u);
?>
<section class="panel">
  <h1><?= e(RECURSOS_MERCADO_PUBLICO[$recurso]['titulo']) ?></h1>
  <p class="fuentes-descripcion"><?= $limitado ? 'Se han abierto muchos accesos en poco tiempo. Puedes continuar directamente en Mercado Público.' : 'No pudimos abrir este acceso directo. Puede que Mercado Público aún no lo habilite para esta etapa o que el portal no esté disponible.' ?></p>
  <p class="fuentes-descripcion">En la ficha oficial de <?= e($codigo) ?> puedes revisar los accesos disponibles. Para las bases, busca «Descarga bases» o «Ver adjuntos».</p>
  <div class="fuentes-acciones">
    <a class="btn primario" href="<?= e(urlFichaOficial($codigo)) ?>" rel="noreferrer">Abrir ficha oficial <?= icono('externo', 16) ?></a>
    <a class="btn" href="<?= e(url('panel/licitacion.php?codigo=' . rawurlencode($codigo))) ?>">Volver a Licitador.app</a>
  </div>
</section>
<?php shellFin();
