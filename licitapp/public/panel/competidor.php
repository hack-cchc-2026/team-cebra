<?php
/**
 * Ficha de un competidor: en el rubro de la cuenta, dónde gana, a qué precio y cómo le va contra la empresa. Con
 * "Ver en todo el mercado" (alcance=mercado) carga, solo entonces, su actividad en todo Mercado Público: totales,
 * compradores y regiones donde gana, y sus participaciones en cualquier rubro.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require_once __DIR__ . '/../../config/inteligencia.php';
require_once __DIR__ . '/../../config/competidores.php';
require __DIR__ . '/../../config/vistas_mercado.php';
require_once __DIR__ . '/../../config/proveedores.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$id = (int) (filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0);
$ordenes = ['recientes' => 'Más recientes', 'monto' => 'Mayor oferta', 'ganadas' => 'Ganadas primero'];
$orden = is_string($_GET['orden'] ?? null) && isset($ordenes[$_GET['orden']]) ? $_GET['orden'] : 'recientes';
$mercado = ($_GET['alcance'] ?? '') === 'mercado';
$urlFicha = 'competidor.php?' . http_build_query(['id' => $id, 'orden' => $orden] + ($mercado ? ['alcance' => 'mercado'] : []));
$urlAlcance = static fn (bool $enMercado): string => 'competidor.php?' . http_build_query(['id' => $id] + ($orden !== 'recientes' ? ['orden' => $orden] : []) + ($enMercado ? ['alcance' => 'mercado'] : []));
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    soloPost();
    try {
        $accion = $_POST['accion'] ?? '';
        if (!in_array($accion, ['seguir', 'dejar_seguir'], true)) {
            throw new InvalidArgumentException('Acción de seguimiento no válida.');
        }
        cambiarSeguimientoCompetidor($cuenta, $id, $accion === 'seguir', (int) $u['id']);
        flash('ok', $accion === 'seguir' ? 'Competidor guardado en Seguidos para tu equipo.' : 'Dejaste de seguir a este competidor.');
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    }
    redirigir('panel/' . $urlFicha);
}
$c = $id > 0 ? fichaCompetidor($cuenta, $id, $orden) : null;

if ($c === null) {
    http_response_code(404);
    shellInicio('competidores', 'Competidor no encontrado', $u); ?>
    <div class="vacio"><span class="vacio-icono"><?= icono('usuarios', 28) ?></span><h2>No encontramos ese proveedor</h2>
      <a class="btn" href="competidores.php">Ver competidores<?= icono('flecha', 16) ?></a></div>
    <?php shellFin();
    exit;
}

$p = $c['proveedor'];
$r = $c['rubro'];
$n = static fn (int $x): string => number_format($x, 0, ',', '.');

[$nombreComercial, $razonSocial] = nombresProveedor($p['nombre'], $p['razon_social']);
$nombre = nombrePropio($nombreComercial !== '' ? $nombreComercial : $p['rut']);
// Todo el mercado se calcula solo cuando se pide.
$m = $mercado ? proveedorEnMercado($id, $orden) : null;
$participaciones = $m['participaciones'] ?? $c['participaciones'];
$compradoresLista = $m['compradores'] ?? $c['compradores'];
$maxComprador = $compradoresLista ? max(array_map(static fn ($x): float => (float) $x['monto'], $compradoresLista)) : 0;
$siguiendo = isset(competidoresSeguidos($cuenta)[$id]);
shellInicio('competidores', $nombre, $u);
?>
<div class="vista-estilos vista-competidor">
<a class="volver" href="competidores.php<?= $mercado ? "?alcance=mercado" : "" ?>"><?= icono('atras', 16) ?>Competidores</a>
<div class="cabecera"><div><h1>Análisis de competidor</h1><p>Revisa su historial de participaciones, montos adjudicados y las instituciones donde más gana.</p></div></div>
<section class="ficha-cab competidor-cab" aria-labelledby="competidor-nombre">
  <span class="entidad-emblema" aria-hidden="true"><?= icono('empresa', 56) ?></span>
  <div class="competidor-identidad">
    <div class="op-identidad"><span>RUT <span id="competidor-rut"><?= e($p['rut']) ?></span></span></div>
    <h2 id="competidor-nombre"><?= e($nombre) ?></h2>
    <?php if ($razonSocial !== null): ?><div class="op-meta"><span><?= icono('edificio', 15) ?>Razón social: <?= e(nombrePropio($razonSocial)) ?></span></div><?php endif; ?>
    <p class="competidor-resumen"><?= $c['total']['ofertas'] ? 'Registra ' . $n($c['total']['ofertas']) . ' participaciones y ' . $n($c['total']['ganadas']) . ' adjudicaciones en Mercado Público durante los últimos ' . MESES_MERCADO . ' meses.' : 'Sin participaciones registradas en Mercado Público durante los últimos ' . MESES_MERCADO . ' meses.' ?></p>
    <div class="competidor-etiquetas">
      <?php if ($siguiendo): ?><span class="pill verde"><?= icono('si', 14) ?>Siguiendo</span><?php endif; ?>
      <?php if (($r['ofertas'] ?? 0) > 0): ?><span class="pill verde punto">Proveedor en tu rubro</span><?php endif; ?>
      <span class="pill"><?= icono('nota', 13) ?>Datos de Mercado Público</span>
    </div>
  </div>
  <div class="competidor-lateral">
    <div class="seguimiento-competidor">
      <form method="post" action="<?= e($urlFicha) ?>">
        <?= campoCsrf() ?><input type="hidden" name="accion" value="<?= $siguiendo ? 'dejar_seguir' : 'seguir' ?>">
        <button type="submit" class="btn <?= $siguiendo ? '' : 'primario' ?>"><?= icono($siguiendo ? 'si' : 'seguir', 18) ?><?= $siguiendo ? 'Dejar de seguir' : 'Seguir competidor' ?></button>
      </form>
      <details class="competidor-menu">
        <summary aria-label="Más opciones del competidor"><?= icono('opciones', 22) ?></summary>
        <div class="competidor-menu-opciones">
          <a href="competidores.php?seguidos=1"><?= icono('usuarios', 17) ?>Ver seguidos</a>
          <button type="button" data-copiar="#competidor-rut"><?= icono('copiar', 17) ?>Copiar RUT</button>
        </div>
      </details>
    </div>
    <ul class="competidor-informacion" aria-label="Información complementaria del proveedor">
      <li><?= icono('mapa', 16) ?><span>Ubicación no disponible</span></li>
      <li><?= icono('web', 16) ?><span>Sin información de sitio web</span></li>
      <li><?= icono('calendario', 16) ?><span>Constitución no disponible</span></li>
    </ul>
  </div>
</section>

<nav class="pestanas competidor-alcance" aria-label="Alcance de la ficha">
  <a href="<?= e($urlAlcance(false)) ?>"<?= !$mercado ? ' class="activa" aria-current="page"' : '' ?>>En tu rubro</a>
  <a href="<?= e($urlAlcance(true)) ?>"<?= $mercado ? ' class="activa" aria-current="page"' : '' ?>><?= icono('radar', 15) ?>Ver en todo el mercado</a>
</nav>

<?php if ($m !== null): ?>
<section class="kpis indicadores-seg" aria-label="En todo Mercado Público">
  <div class="kpi kpi-destacado"><span class="kpi-ico verde"><?= icono('trofeo', 21) ?></span>
    <span class="kpi-txt"><small>Ganado en todo el mercado</small><strong><?= e(montoONada($m['monto'])) ?></strong><span><?= $n($m['ganadas']) ?> adjudicaciones</span></span></div>
  <div class="kpi"><span class="kpi-ico agua"><?= icono('nota', 21) ?></span>
    <span class="kpi-txt"><small>Ofertas en todo el mercado</small><strong><?= $n($m['ofertas']) ?></strong><span><?= $m['tasa'] ?> % de éxito</span></span></div>
  <div class="kpi"><span class="kpi-ico violeta"><?= icono('edificio', 21) ?></span>
    <span class="kpi-txt"><small>Compradores donde gana</small><strong><?= $n($m['compradores_n']) ?></strong><span>en todo el mercado</span></span></div>
  <div class="kpi"><span class="kpi-ico ambar"><?= icono('objetivo', 21) ?></span>
    <span class="kpi-txt"><small>En tu rubro</small><strong><?= e(montoONada($r['monto'] ?? null)) ?></strong><span><?= $n($r['ganadas'] ?? 0) ?> de <?= $n($r['ofertas'] ?? 0) ?> ganadas</span></span></div>
</section>
<?php else: ?>
<section class="kpis indicadores-seg" aria-label="En tu rubro">
  <div class="kpi kpi-destacado"><span class="kpi-ico verde"><?= icono('trofeo', 21) ?></span>
    <span class="kpi-txt"><small>Ganado en tu rubro</small><strong><?= e(montoONada($r['monto'] ?? null)) ?></strong><span><?= $n($r['ganadas'] ?? 0) ?> adjudicaciones</span></span></div>
  <div class="kpi"><span class="kpi-ico agua"><?= icono('nota', 21) ?></span>
    <span class="kpi-txt"><small>Ofertas en tu rubro</small><strong><?= $n($r['ofertas'] ?? 0) ?></strong><span><?= ($r['tasa'] ?? 0) ?> % de éxito</span></span></div>
  <div class="kpi"><span class="kpi-ico violeta"><?= icono('edificio', 21) ?></span>
    <span class="kpi-txt"><small>Compradores donde gana</small><strong><?= $n($r['compradores'] ?? 0) ?></strong><span>en tu rubro</span></span></div>
  <div class="kpi"><span class="kpi-ico ambar"><?= icono('objetivo', 21) ?></span>
    <span class="kpi-txt"><small>Todo Mercado Público</small><strong><?= e(montoONada($c['total']['monto'])) ?></strong><span><?= $n($c['total']['ganadas']) ?> de <?= $n($c['total']['ofertas']) ?> ganadas (todos los rubros)</span></span></div>
</section>
<?php endif; ?>

<?php if ($c['contra_ti'] !== null): $t = $c['contra_ti']; ?>
  <div class="aviso <?= $t['veces'] ? '' : 'ok' ?> relacion"><?= icono('usuarios', 18) ?><div>
    <strong>Contra tu empresa:</strong>
    <?= $t['veces'] ? "se enfrentaron en {$t['veces']} " . ($t['veces'] === 1 ? 'licitación' : 'licitaciones') . ": ganaste {$t['ganaste']} y ganó {$t['gano']}." : 'no han coincidido en ninguna licitación en los últimos ' . MESES_MERCADO . ' meses.' ?>
  </div></div>
<?php endif; ?>

<div class="grilla2">
  <section class="panel">
    <div class="panel-cab competidor-participaciones-cab"><div><h2 class="seccion-titulo"><?= icono('tabla', 22) ?>Participaciones recientes <?= $mercado ? 'en todo el mercado' : 'en tu rubro' ?></h2><p>Lo que ofertó y, si perdió, cuánto se pagó al ganador.</p></div>
      <form method="get" data-autoenvio class="competidor-orden">
        <input type="hidden" name="id" value="<?= $id ?>">
        <?php if ($mercado): ?><input type="hidden" name="alcance" value="mercado"><?php endif; ?>
        <select name="orden" aria-label="Ordenar participaciones"><?php foreach ($ordenes as $valor => $texto): ?><option value="<?= e($valor) ?>"<?= $orden === $valor ? ' selected' : '' ?>><?= e($texto) ?></option><?php endforeach; ?></select>
        <noscript><button class="btn chico" type="submit">Ordenar</button></noscript>
      </form>
    </div>
    <?php if (!$participaciones): ?><p class="suave">Sin participaciones <?= $mercado ? 'en Mercado Público' : 'en tu rubro' ?> en el período.<?= !$mercado && $c['total']['ofertas'] ? ' <a href="' . e($urlAlcance(true)) . '">Ver su actividad en todo el mercado</a>.' : '' ?></p>
    <?php else: ?>
      <div class="tabla-env" role="region" aria-label="Participaciones del competidor" tabindex="0"><table class="tabla-mercado">
        <caption class="sr">Participaciones recientes del competidor <?= $mercado ? 'en todo el mercado' : 'en tu rubro' ?></caption>
        <thead><tr><th>Licitación</th><th>Ofertó</th><th>Resultado</th></tr></thead>
        <tbody>
        <?php foreach ($participaciones as $x): ?>
          <tr>
            <td><a class="enlace-fila" href="licitacion.php?codigo=<?= e(rawurlencode($x['codigo_externo'])) ?>"><?= e(mb_strimwidth(tituloLegible($x['nombre']), 0, 80, '…')) ?></a>
              <small><?= enlaceComprador($x['organismo_codigo'], $x['organismo_nombre']) ?> · <?= e(fechaCorta($x['fecha_publicacion'], false)) ?><?= $x['numero_oferentes'] ? ' · ' . (int) $x['numero_oferentes'] . ' oferentes' : '' ?></small></td>
            <td class="numero"><?= e(montoONada($x['total_ofertado_clp'] !== null ? (float) $x['total_ofertado_clp'] : null)) ?></td>
            <td><?php if ($x['gano']): ?><span class="pill verde"><?= icono('trofeo', 13) ?>Ganó <?= e(montoONada($x['total_adjudicado_clp'] !== null ? (float) $x['total_adjudicado_clp'] : null)) ?></span>
              <?php elseif ($x['monto_ganador']): ?><span class="pill rojo">No ganó</span><small>ganador: <?= e(montoONada((float) $x['monto_ganador'])) ?></small>
              <?php else: ?><span class="pill">Sin adjudicar</span><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>
  <aside class="competidor-ranking">
    <section class="panel">
      <h2 class="seccion-titulo"><?= icono('barras', 22) ?>Dónde gana</h2>
      <p class="ayuda" style="margin-top:4px"><?= $mercado ? 'Compradores de todo el mercado donde más gana.' : 'Compradores de tu rubro donde ofertó.' ?></p>
      <?php if (!$compradoresLista): ?><p class="suave" style="margin-top:10px">Sin datos.</p>
      <?php else: ?>
        <ul class="ranking">
          <?php foreach ($compradoresLista as $x): ?>
            <li><div><?= enlaceComprador($x['codigo'], $x['nombre']) ?><small><?= (int) $x['ganadas'] ?> de <?= (int) $x['ofertas'] ?> ganadas</small></div>
              <?= barraRelativa((float) $x['monto'], $maxComprador, montoONada((float) $x['monto'])) ?></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
    <?php if ($m !== null && $m['regiones']): $maxRegion = max(array_map(static fn ($x): float => (float) $x['monto'], $m['regiones'])); ?>
    <section class="panel">
      <h2 class="seccion-titulo"><?= icono('mapa', 22) ?>Regiones</h2>
      <p class="ayuda" style="margin-top:4px">Dónde concentra lo que gana.</p>
      <ul class="ranking">
        <?php foreach ($m['regiones'] as $x): ?>
          <li><div><span><?= e(regionCorta($x['region'])) ?></span><small><?= (int) $x['ganadas'] ?> de <?= (int) $x['ofertas'] ?> ganadas</small></div>
            <?= barraRelativa((float) $x['monto'], $maxRegion, montoONada((float) $x['monto'])) ?></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>
  </aside>
</div>
</div>
<?php shellFin();
