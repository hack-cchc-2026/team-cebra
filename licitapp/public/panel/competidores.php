<?php
/**
 * Competidores: proveedores que ofertan en lo que vende la cuenta (En tu rubro), en todo Mercado Público (desde el
 * resumen precalculado proveedores_mercado, para no recorrer 2 millones de ofertas en cada visita) o los que el
 * equipo sigue. Cuánto ganan, en cuántos compradores y cuándo fue su última adjudicación. En tu rubro, arriba, cuánto
 * concentran los 10 que más ganan y el puesto de la empresa (lo que antes mostraba Panorama del rubro).
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require_once __DIR__ . '/../../config/inteligencia.php';
require_once __DIR__ . '/../../config/competidores.php';
require_once __DIR__ . '/../../config/proveedores.php';
require __DIR__ . '/../../config/vistas_mercado.php';
require_once __DIR__ . '/../../config/panorama.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$texto = static fn (string $k): string => is_string($_GET[$k] ?? null) ? mb_substr(trim($_GET[$k]), 0, 80) : '';
$ordenes = ['monto' => 'Más monto ganado', 'ganadas' => 'Más adjudicaciones', 'ofertas' => 'Más participación', 'tasa' => 'Mejor tasa de éxito (3+ ofertas)'];
$mercado = $texto('alcance') === 'mercado' && $texto('seguidos') !== '1';
$opciones = $mercado ? ['regiones' => regionesProveedoresMercado(), 'tipos' => []] : opcionesMercado($cuenta);
$f = [
    'q' => $texto('q'),
    'region' => in_array($texto('region'), $opciones['regiones'], true) ? $texto('region') : '',
    'tipo' => isset($opciones['tipos'][$texto('tipo')]) ? $texto('tipo') : '',
    'orden' => isset($ordenes[$texto('orden')]) ? $texto('orden') : 'monto',
    'seguidos' => $texto('seguidos') === '1' ? '1' : '',
    'alcance' => $mercado ? 'mercado' : '',
];
$seguidos = competidoresSeguidos($cuenta);
$porPagina = 25;
$pagina = max(1, (int) $texto('p'));
$datos = $mercado ? competidoresMercado($f, $porPagina, ($pagina - 1) * $porPagina) : competidoresRubro($cuenta, $f, $porPagina, ($pagina - 1) * $porPagina);
$fechaResumen = $mercado ? fechaResumenProveedores() : null;
$paginas = max(1, (int) ceil($datos['total'] / $porPagina));
$estado = estadoMercado($cuenta);
$tu = proveedorDeCuenta($cuenta);
$maxMonto = $datos['filas'] ? max(array_column($datos['filas'], 'monto')) : 0;
$n = static fn (int $x): string => number_format($x, 0, ',', '.');
$url = static fn (array $cambios = []): string => '?' . http_build_query(array_filter(array_merge($f, ['orden' => $f['orden'] === 'monto' ? '' : $f['orden']], $cambios),
    static fn ($v): bool => $v !== '' && $v !== null && $v !== 1));
$conFiltros = $f['q'] !== '' || $f['region'] !== '' || $f['tipo'] !== '' || $f['orden'] !== 'monto';
// Concentración del rubro (con la región y el tipo elegidos): solo en la vista En tu rubro.
$cuota = !$mercado && !$f['seguidos'] ? cuotaMercado($cuenta, ['region' => $f['region'], 'tipo' => $f['tipo']]) : null;

shellInicio('competidores', 'Competidores', $u);
?>
<div class="vista-estilos vista-competidores">
<div class="cabecera">
  <div>
    <span class="eyebrow">MERCADO</span>
    <h1><?= $f['seguidos'] ? 'Competidores que sigues' : ($mercado ? 'Proveedores de <b>todo Mercado Público</b>' : 'Competidores de <b>tu rubro</b>') ?><span class="titulo-punto">.</span></h1>
    <p><?= $f['seguidos'] ? 'La lista de seguimiento compartida con tu equipo. Las cifras muestran su actividad en tu rubro durante los últimos ' . MESES_MERCADO . ' meses.'
        : ($mercado ? 'Todos los proveedores que ofertaron en Mercado Público en los últimos ' . MESES_MERCADO . ' meses, en cualquier rubro. Busca a cualquier empresa por su nombre, razón social o RUT.'
        : 'Quién oferta en lo que vendes, cuánto gana y en qué organismos, según las ofertas publicadas en los últimos ' . MESES_MERCADO . ' meses.') ?></p>
  </div>
</div>

<nav class="pestanas" aria-label="Vistas de competidores">
  <a href="<?= e($url(['seguidos' => '', 'alcance' => '', 'region' => '', 'tipo' => '', 'p' => null])) ?>"<?= !$f['seguidos'] && !$mercado ? ' class="activa" aria-current="page"' : '' ?>>En tu rubro</a>
  <a href="<?= e($url(['seguidos' => '', 'alcance' => 'mercado', 'region' => '', 'tipo' => '', 'p' => null])) ?>"<?= $mercado ? ' class="activa" aria-current="page"' : '' ?>>Todo Mercado Público</a>
  <a href="<?= e($url(['seguidos' => '1', 'alcance' => '', 'region' => '', 'tipo' => '', 'p' => null])) ?>"<?= $f['seguidos'] ? ' class="activa" aria-current="page"' : '' ?>>Seguidos <span><?= count($seguidos) ?></span></a>
</nav>

<?php if ($mercado): ?>
  <div class="aviso"><?= icono('info', 18) ?><div><?= $fechaResumen ? 'Cifras de todo Mercado Público actualizadas el ' . e(fechaCorta($fechaResumen)) . '. Se recalculan cada día después de la descarga de ChileCompra.'
      : 'El resumen de todo Mercado Público se está preparando: estará disponible después de la próxima actualización de datos.' ?></div></div>
<?php else: ?>
  <?= avisoEstadoMercado($estado) ?>
<?php endif; ?>
<?php if ($tu === null && !$mercado): ?>
  <div class="aviso"><?= icono('info', 18) ?><div>Agrega el <strong>RUT de tu empresa</strong> en <a href="perfil.php">Perfil de empresa</a> para ver tu propio historial y cuántas veces te has enfrentado a cada competidor.</div></div>
<?php endif; ?>

<?php if ($cuota && $cuota['top']): $tuCuota = $cuota['tu']; ?>
<section class="panel competidores-cuota" aria-labelledby="cuota-titulo">
  <div class="competidores-cuota-cab">
    <h2 id="cuota-titulo" class="comprador-titulo-icono"><span><?= icono('trofeo', 20) ?></span>Quién se lleva el rubro</h2>
    <p><strong>Los 10 primeros se llevan el <?= $cuota['concentracion'] ?> %</strong> de lo adjudicado en <?= MESES_MERCADO ?> meses (<?= e(montoONada($cuota['monto'])) ?>, <?= $n($cuota['ganadores']) ?> proveedores con alguna adjudicación). <?= e(lecturaConcentracion($cuota['concentracion'])) ?></p>
  </div>
  <div class="panorama-concentracion"><div class="panorama-concentracion-barra" role="img" aria-label="Los 10 primeros se llevan el <?= $cuota['concentracion'] ?> %"><span style="width:<?= max(2, $cuota['concentracion']) ?>%"></span></div></div>
  <?php if ($tuCuota && $tuCuota['monto'] > 0): ?>
  <p class="competidores-cuota-tu"><?= icono('cuenta', 16) ?><span><strong>Tu empresa:</strong> puesto <?= $n($tuCuota['posicion']) ?> de <?= $n($cuota['ganadores']) ?>, con el <?= number_format($tuCuota['pct'], $tuCuota['pct'] < 10 ? 1 : 0, ',', '.') ?> % del rubro.</span></p>
  <?php endif; ?>
</section>
<?php endif; ?>

<section class="resultados" aria-labelledby="competidores-titulo">
<h2 id="competidores-titulo" class="sr">Competidores</h2>
<form method="get" data-autoenvio>
  <?php if ($f['seguidos']): ?><input type="hidden" name="seguidos" value="1"><?php endif; ?>
  <?php if ($mercado): ?><input type="hidden" name="alcance" value="mercado"><?php endif; ?>
  <?= panelFiltros(array_filter([
      campoFiltroTexto('q', 'Proveedor', $f['q'], 'Nombre o RUT'),
      campoFiltro('region', 'Región', opcionesRegion($opciones['regiones']), $f['region']),
      $mercado ? null : campoFiltro('tipo', 'Tipo de comprador', opcionesTipoComprador($opciones['tipos']), $f['tipo']),
      campoFiltro('orden', 'Ordenar por', $ordenes, $f['orden'], ['data-defecto' => 'monto']),
  ]), $conFiltros ? ($f['seguidos'] ? '?seguidos=1' : ($mercado ? '?alcance=mercado' : '?')) : null, 'Filtrar competidores') ?>
  <noscript><button class="btn chico" type="submit">Aplicar</button></noscript>
</form>
<div class="resultados-info"><span><?= $n($datos['total']) ?> <?= $datos['total'] === 1 ? 'proveedor' : 'proveedores' ?> · <?= e($ordenes[$f['orden']]) ?></span></div>

<?php if (!$datos['filas']): ?>
  <div class="vacio"><span class="vacio-icono"><?= icono('usuarios', 28) ?></span>
    <h2><?= $conFiltros || $f['orden'] === 'tasa' ? 'No hay proveedores con estos filtros' : ($f['seguidos'] ? 'Aún no sigues competidores' : ($mercado ? 'El resumen de todo el mercado aún no está listo' : 'Aún no hay competidores en tu mercado')) ?></h2>
    <p><?= $conFiltros || $f['orden'] === 'tasa' ? 'Prueba con otro nombre, región, tipo de comprador u orden.' : ($f['seguidos'] ? 'Abre la ficha de un proveedor y pulsa Seguir competidor para guardarlo aquí.' : 'Cuando se calcule tu mercado, aquí verás quién compite contigo.') ?></p>
    <?php if ($f['seguidos']): ?><a class="btn" href="competidores.php">Explorar competidores<?= icono('flecha', 16) ?></a><?php endif; ?></div>
<?php else: ?>
  <div class="tabla-env"><table class="tabla-mercado">
    <thead><tr><th>Proveedor</th><th>Monto ganado</th><th>Adjudicaciones</th><th class="ocultar-movil">Compradores</th><th class="ocultar-movil">Última</th></tr></thead>
    <tbody>
    <?php foreach ($datos['filas'] as $p): $esTu = $tu !== null && $tu['rut'] === $p['rut']; ?>
      <tr<?= $esTu ? ' class="fila-propia"' : '' ?>>
        <td><a href="competidor.php?<?= e(http_build_query(['id' => (int) $p['id']] + ($mercado ? ['alcance' => 'mercado'] : []))) ?>"><?= e(nombrePropio($p['nombre'])) ?></a><?= $esTu ? ' <span class="pill verde">Tu empresa</span>' : '' ?><?php if (isset($seguidos[(int) $p['id']])): ?> <span class="pill verde"><?= icono('check', 13) ?>Siguiendo</span><?php endif; ?>
          <small><?= !empty($p['razon_social']) ? e(nombrePropio($p['razon_social'])) . ' · ' : '' ?>RUT <?= e($p['rut']) ?></small><?php if (!$p['ofertas']): ?><small>Sin actividad reciente en tu rubro</small><?php endif; ?></td>
        <td class="col-barra"><?= barraRelativa($p['monto'], $maxMonto, montoONada($p['monto'])) ?></td>
        <td class="numero"><?= $n($p['ganadas']) ?> de <?= $n($p['ofertas']) ?><small><?= $p['tasa'] ?> % de éxito</small></td>
        <td class="ocultar-movil numero"><?= $n($p['compradores']) ?></td>
        <td class="ocultar-movil"><?= $p['ultima'] ? e(fechaCorta($p['ultima'], false)) : '—' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?= paginacionSimple($pagina, $paginas, static fn (int $p): string => $url(['p' => $p])) ?>
<?php endif; ?>
</section>
</div>
<?php shellFin();
