<?php
/**
 * Tu mercado: el análisis del rubro de la cuenta en tres pestañas con un mismo filtro (región y tipo de comprador)
 * que se conserva al cambiar de pestaña. ?vista= resumen (Panorama: cuánto vale, hacia dónde va, quién se lo lleva,
 * dónde está el dinero y cuándo se compra), competir (Dónde competir con ventaja) o precios (Precios para ganar, con
 * el simulador de precios.js). Las páginas antiguas (panorama.php, donde_competir.php, precios.php) redirigen aquí.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require_once __DIR__ . '/../../config/inteligencia.php';
require __DIR__ . '/../../config/vistas_mercado.php';
require __DIR__ . '/../../config/cuentas.php';
require __DIR__ . '/../../config/vistas_cuentas.php';
require __DIR__ . '/../../config/panorama.php';
require __DIR__ . '/../../config/precios.php';
require __DIR__ . '/../../config/vistas_tu_mercado.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$vista = is_string($_GET['vista'] ?? null) && isset(PESTANAS_MERCADO[$_GET['vista']]) ? $_GET['vista'] : 'resumen';
$opciones = opcionesMercado($cuenta);
$f = filtrosAnalisis($opciones);
$estado = estadoMercado($cuenta);
[, $titulo, $descripcion] = PESTANAS_MERCADO[$vista];
// La pestaña de entrada no se escribe en la URL.
$ocultos = $vista === 'resumen' ? [] : ['vista' => $vista];

// Las pestañas pesadas (resumen, competir) hacen varias agregaciones que tardan: se pintan como esqueleto y su
// contenido llega por fetch (?parcial=1), sin dejar la pantalla en blanco. 'precios' sigue síncrona (usa precios.js).
// ?parcial=full fuerza el render síncrono completo (respaldo para navegadores sin JavaScript).
$parcial = is_string($_GET['parcial'] ?? null) ? $_GET['parcial'] : '';
$deferible = in_array($vista, ['resumen', 'competir'], true);
$render = static function () use ($vista, $cuenta, $f): void {
    match ($vista) {
        'competir' => pestanaDondeCompetir($cuenta, $f),
        'precios' => pestanaPrecios($cuenta, $f),
        default => pestanaResumen($cuenta, $f),
    };
};
if ($parcial === '1') {
    header('Content-Type: text/html; charset=utf-8');
    $render();
    exit;
}

shellInicio('mercado', strip_tags($titulo), $u);
?>
<style>
/* Esqueleto de carga de Tu mercado (contenido diferido por fetch). Scoped a esta página para no tocar panel.css. */
.mercado-defer[aria-busy="true"] .esqueleto-mercado{display:block}
.mercado-defer .esqueleto-mercado{display:none}
.esqueleto-fila{display:grid;gap:14px;margin-top:16px}
.esqueleto-bloque{height:96px;border-radius:14px;background:linear-gradient(90deg,rgba(0,0,0,.05) 25%,rgba(0,0,0,.09) 37%,rgba(0,0,0,.05) 63%);background-size:400% 100%;animation:esqueleto-brillo 1.3s ease-in-out infinite}
.esqueleto-bloque.alto{height:260px}
.esqueleto-aviso{display:flex;align-items:center;gap:8px;margin-top:14px;color:var(--texto-suave,#667085);font-size:14px}
@keyframes esqueleto-brillo{0%{background-position:100% 0}100%{background-position:-100% 0}}
@media (prefers-reduced-motion: reduce){.esqueleto-bloque{animation:none}}
</style>
<div class="vista-estilos vista-panorama vista-mercado<?= $vista === 'precios' ? ' vista-precios' : '' ?>">
<div class="cabecera">
  <div>
    <span class="eyebrow">TU MERCADO</span>
    <h1><?= $titulo ?><span class="titulo-punto">.</span></h1>
    <p><?= e($descripcion) ?> Licitaciones de tu rubro de los últimos <?= MESES_MERCADO ?> meses.</p>
  </div>
</div>

<nav class="pestanas pestanas-mercado" aria-label="Análisis de tu mercado">
  <?php foreach (PESTANAS_MERCADO as $clave => [$rotulo, , , $ico]): ?>
  <a href="<?= e(urlMercado('mercado.php', $f, $clave === 'resumen' ? [] : ['vista' => $clave])) ?>"<?= $clave === $vista ? ' class="activa" aria-current="page"' : '' ?>><?= icono($ico, 17) ?><?= e($rotulo) ?></a>
  <?php endforeach; ?>
</nav>

<?= avisoEstadoMercado($estado) ?>
<?= panelFiltrosAnalisis($opciones, $f, $ocultos) ?>

<?php if ($deferible && $parcial !== 'full'): ?>
  <div id="mercado-contenido" class="mercado-defer" data-parcial-url="<?= e(urlMercado('mercado.php', $f, $ocultos + ['parcial' => '1'])) ?>" aria-busy="true" aria-live="polite">
    <div class="esqueleto-mercado" aria-hidden="true">
      <div class="esqueleto-fila"><div class="esqueleto-bloque"></div><div class="esqueleto-bloque alto"></div><div class="esqueleto-bloque"></div></div>
      <p class="esqueleto-aviso"><?= icono('reloj', 16) ?>Calculando el análisis de tu rubro…</p>
    </div>
    <noscript><p class="suave" style="margin-top:12px"><a class="btn" href="<?= e(urlMercado('mercado.php', $f, $ocultos + ['parcial' => 'full'])) ?>"><?= icono('actualizar', 16) ?>Cargar el análisis</a></p></noscript>
  </div>
<?php else: $render(); endif; ?>
</div>
<?php shellFin($vista === 'precios' ? ['panel.js', 'precios.js'] : ['panel.js', 'mercado.js']);
