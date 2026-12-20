<?php
/**
 * Buscar Compras Ágiles: en todas las guardadas, calcen o no con el perfil. Abarca las abiertas de todo Chile, las
 * cerradas de los últimos 7 días y el historial del rubro de las empresas (ZIP mensual). Sin texto lista las abiertas,
 * la que cierra primero arriba. Las decisiones van a compra_agil_accion.php, igual que en la lista principal.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require __DIR__ . '/../../config/vistas_mercado.php';
require __DIR__ . '/../../config/vistas_compra_agil.php';
require __DIR__ . '/../../config/vistas_busqueda.php';
require_once __DIR__ . '/../../config/busqueda_panel.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];

$region = (int) ($_GET['region'] ?? 0);
$umbral = (int) (cargarPerfil($cuenta)['umbral'] ?? 50);
$f = [
    'q' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100),
    'estado' => isset(ESTADOS_BUSQUEDA_CA[$_GET['estado'] ?? '']) ? $_GET['estado'] : 'abiertas',
    'region' => isset(REGIONES_CA[$region]) ? $region : 0,
    'llamado' => in_array($_GET['llamado'] ?? '', ['1', '2'], true) ? $_GET['llamado'] : '',
    'cuentas' => !empty($_GET['cuentas']),
    'afinidad' => in_array($_GET['afinidad'] ?? '', ['perfil', '70'], true) ? $_GET['afinidad'] : '',
    'umbral' => $umbral,
];
$orden = isset(ORDENES_BUSQUEDA_CA[$_GET['orden'] ?? '']) ? $_GET['orden'] : ($f['estado'] === 'abiertas' ? 'cierre' : 'recientes');
$porPagina = 20;
$pagina = max(1, (int) ($_GET['p'] ?? 1));
$conteos = array_map(static fn (string $e): int => contarBusquedaCa($cuenta, ['estado' => $e] + $f), array_combine(array_keys(ESTADOS_BUSQUEDA_CA), array_keys(ESTADOS_BUSQUEDA_CA)));
$total = $conteos[$f['estado']];
$paginas = max(1, (int) ceil($total / $porPagina));
$pagina = min($pagina, $paginas);
$filas = buscarComprasAgiles($cuenta, $f, $orden, $porPagina + 1, ($pagina - 1) * $porPagina);
$hayMas = count($filas) > $porPagina;
$filas = array_slice($filas, 0, $porPagina);
// En singular, como la búsqueda: «pendones» también resalta «Pendón».
$resaltar = $f['q'] !== '' ? (palabrasNombre($f['q']) ?: palabrasBusqueda($f['q'])) : [];
$nFiltros = ($f['region'] ? 1 : 0) + ($f['llamado'] !== '' ? 1 : 0) + ($f['cuentas'] ? 1 : 0) + ($f['afinidad'] !== '' ? 1 : 0);
$estadoSync = estadoCompraAgil();

function enlaceBusquedaCa(array $cambios): string
{
    $actual = array_intersect_key($_GET, array_flip(['q', 'estado', 'region', 'llamado', 'cuentas', 'afinidad', 'orden']));
    return '?' . http_build_query(array_filter(array_merge($actual, $cambios), static fn ($v): bool => $v !== '' && $v !== null && $v !== '0' && $v !== 0));
}
$volver = 'compra_agil_buscar.php' . enlaceBusquedaCa(['p' => $pagina > 1 ? $pagina : null]);
$ordenDefecto = $f['estado'] === 'abiertas' ? 'cierre' : 'recientes';
$ordenes = array_filter(ORDENES_BUSQUEDA_CA, static fn (string $k): bool => $k !== 'cierre' || $f['estado'] === 'abiertas', ARRAY_FILTER_USE_KEY);
$sugerencias = $f['q'] === '' ? sugerenciasDePerfil(cargarPerfil($cuenta)) : [];
$limpiar = 'compra_agil_buscar.php' . ($f['estado'] !== 'abiertas' ? '?estado=' . $f['estado'] : '');
// Con texto, cuántas licitaciones abiertas hay con lo mismo (en las abiertas la búsqueda es rápida).
$abiertasOtros = $f['q'] !== '' ? ['licitaciones' => contarLicitaciones(filtrosRepositorio(consultaBusqueda(['q' => $f['q']]), 'activas', $cuenta))] : [];

shellInicio('buscar', 'Compras Ágiles', $u, false);
?>
<form class="hero-busqueda<?= $f['q'] !== '' || $nFiltros ? ' con-consulta' : '' ?>" id="form-busqueda" method="get" data-autoenvio role="search" aria-label="Buscar Compras Ágiles">
  <?= alcanceBusqueda('compra_agil', $f['q'], $abiertasOtros) ?>
  <h1>¿Qué quieres venderle al Estado?</h1>
  <p class="hero-sub">Compras Ágiles de hasta 100 UTM: las abiertas de todo Chile, las cerradas de la última semana y el historial de tu rubro, calcen o no con tu perfil.</p>
  <?php if ($f['estado'] !== 'abiertas'): ?><input type="hidden" name="estado" value="<?= e($f['estado']) ?>"><?php endif; ?>
  <div class="hero-campo">
    <label class="buscador"><?= icono('lupa', 20) ?><span class="sr">Qué buscas</span>
      <input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Producto, servicio u organismo" autocomplete="off" enterkeyhint="search" data-busqueda-principal aria-keyshortcuts="/"<?= $f['q'] === '' && !$nFiltros ? ' autofocus' : '' ?>></label>
    <button class="btn primario" type="submit" aria-label="Buscar"><?= icono('lupa', 18) ?><span class="btn-texto">Buscar</span></button>
  </div>
  <?= sugerenciasBusqueda('compra_agil', 'compra_agil_buscar.php', $sugerencias) ?>
</form>

<?php
// Filtros en tarjeta, fuera del encabezado: se envían con el formulario de búsqueda (form="form-busqueda").
$enForm = ['form' => 'form-busqueda'];
$campos = [
    campoFiltro('afinidad', 'Afinidad', ['' => 'Cualquiera', 'perfil' => "Calzan con tu perfil ($umbral+)", '70' => 'Alta (70+)'], $f['afinidad'], $enForm),
    campoFiltro('region', 'Región', ['' => 'Todo Chile'] + REGIONES_CA, $f['region'] ? (string) $f['region'] : '', $enForm),
    campoFiltro('llamado', 'Llamado', ['' => 'Ambos', '1' => 'Solo empresas de menor tamaño', '2' => 'Abierta a todas'], $f['llamado'], $enForm),
    campoFiltro('cuentas', 'Compradores', ['' => 'Todos', '1' => 'Solo cuentas objetivo'], $f['cuentas'] ? '1' : '', $enForm),
];
$estados = [];
foreach (ESTADOS_BUSQUEDA_CA as $clave => $rotulo) {
    $estados[$clave] = [$rotulo, enlaceBusquedaCa(['estado' => $clave === 'abiertas' ? null : $clave, 'orden' => null, 'p' => null]), $conteos[$clave]];
}
?>
<?= panelFiltros($campos, $nFiltros ? enlaceBusquedaCa(['afinidad' => null, 'region' => null, 'llamado' => null, 'cuentas' => null, 'p' => null]) : null) ?>

<section class="resultados" aria-labelledby="resultados-titulo">
<h2 id="resultados-titulo" class="sr">Resultados</h2>
<?= pestanasEstado($estados, $f['estado'], 'Estado de la Compra Ágil', '', 'busqueda-estados') ?>
<div class="resultados-cab2">
  <p class="resultados-total"><?php if ($total): ?><strong><?= number_format($total, 0, ',', '.') ?></strong> <?= $total === 1 ? 'Compra Ágil' : 'Compras Ágiles' ?><?= $f['estado'] !== 'todas' ? ' ' . e(mb_strtolower(ESTADOS_BUSQUEDA_CA[$f['estado']])) : '' ?><?= $f['q'] !== '' ? ' con «' . e($f['q']) . '»' : '' ?><?php if ($paginas > 1): ?><span class="tenue"> · página <?= $pagina ?> de <?= $paginas ?></span><?php endif; ?><?php else: ?>Sin resultados<?php endif; ?>
    <?php if ($f['q'] !== '' || $nFiltros): ?><a class="limpiar-filtros" href="<?= e($limpiar) ?>">Limpiar búsqueda</a><?php endif; ?></p>
  <?= pastillaSelect('orden', 'Ordenar', $ordenes, $orden, ['form' => 'form-busqueda', 'data-enviar' => '1', 'data-defecto' => $ordenDefecto], false) ?>
</div>
<?php if ($f['estado'] !== 'abiertas'): ?>
  <p class="resultados-ayuda"><?= icono('info', 14) ?>Las cerradas incluyen las de la última semana y el historial de tu rubro desde la descarga mensual de ChileCompra; las de otros rubros más antiguas no se guardan.</p>
<?php endif; ?>

<?php if (!$filas): ?>
  <div class="vacio">
    <span class="vacio-icono"><?= icono('lupa', 28) ?></span>
    <h2><?= $f['q'] !== '' ? 'No hay Compras Ágiles ' . e(mb_strtolower(ESTADOS_BUSQUEDA_CA[$f['estado']])) . ' con «' . e($f['q']) . '»' : 'No hay Compras Ágiles ' . e(mb_strtolower(ESTADOS_BUSQUEDA_CA[$f['estado']])) ?></h2>
    <p><?php
        $otro = array_key_first(array_filter($conteos, static fn (int $n, string $e): bool => $n > 0 && $e !== $f['estado'] && $e !== 'todas', ARRAY_FILTER_USE_BOTH));
        echo $otro ? 'Pero hay ' . number_format($conteos[$otro], 0, ',', '.') . ' en «' . e(ESTADOS_BUSQUEDA_CA[$otro]) . '».'
            : ($estadoSync['leidas_hasta'] ? 'Prueba con otras palabras o quita algún filtro.' : 'Aún no se cargan Compras Ágiles: se actualizan cada 15 minutos desde la API oficial.'); ?></p>
    <div class="acciones" style="justify-content:center">
      <?php if ($otro): ?><a class="btn primario" href="<?= e(enlaceBusquedaCa(['estado' => $otro === 'abiertas' ? null : $otro, 'orden' => null, 'p' => null])) ?>">Ver <?= e(mb_strtolower(ESTADOS_BUSQUEDA_CA[$otro])) ?><?= icono('flecha', 16) ?></a><?php endif; ?>
      <?php if (($abiertasOtros['licitaciones'] ?? 0) > 0): ?><a class="btn" href="buscar.php?<?= e(http_build_query(['q' => $f['q']])) ?>"><?= icono('lupa', 16) ?>Ver <?= number_format($abiertasOtros['licitaciones'], 0, ',', '.') ?> <?= $abiertasOtros['licitaciones'] === 1 ? 'licitación abierta' : 'licitaciones abiertas' ?></a><?php endif; ?>
    </div>
  </div>
<?php else: ?>
  <div class="lista">
  <?php foreach ($filas as $ca): ?>
    <?= tarjetaCompraAgil($ca, $volver, $resaltar, $umbral) ?>
  <?php endforeach; ?>
  </div>
  <?= paginacionSimple($pagina, $paginas, static fn (int $p): string => enlaceBusquedaCa(['p' => $p])) ?>
<?php endif; ?>
</section>
<?php shellFin();
