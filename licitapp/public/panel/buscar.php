<?php
/**
 * Búsqueda en todo el índice local (abiertas o histórico), con la afinidad de la cuenta cuando existe.
 * Sin texto muestra todas las del estado elegido. Desde aquí se reportan omisiones: licitaciones
 * que sirven y no aparecieron como oportunidad. Si el texto calza con un proveedor (nombre, razón social o RUT), lo
 * sugiere; con ?proveedor=ID muestra las licitaciones en que ofertó (o ganó, con gano=1) y cuánto.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require __DIR__ . '/../../config/vistas_mercado.php';
require_once __DIR__ . '/../../config/busqueda_panel.php';
require __DIR__ . '/../../config/vistas_busqueda.php';
require_once __DIR__ . '/../../config/inteligencia.php';
require_once __DIR__ . '/../../config/proveedores.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$c = consultaBusqueda($_GET);
// Región y comuna del catálogo oficial: la comuna depende de la región (y de la zona, si hay); una comuna sola fija su región.
$comunas = ubicacionValida($c, $cuenta);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verificarCsrf();
    try {
        $r = reportarOmision($cuenta, (string) ($_POST['codigo'] ?? ''), (int) $u['id']);
        flash($r['estado'] === 'registrada' ? 'ok' : 'alerta', $r['mensaje']);
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    }
    redirigir('panel/buscar.php' . urlBusqueda($c));
}

$porPagina = 20;
// Con texto, contar el histórico puede tardar segundos (una palabra común está en cientos de miles de licitaciones):
// en la pestaña de abiertas esos números llegan después, por JavaScript, sin bloquear los resultados.
if (isset($_GET['conteos'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(contarPorEstado(filtrosRepositorio($c, 'activas', $cuenta), filtrosRepositorio($c, 'todas', $cuenta)));
    exit;
}
$diferirHistorico = $c['estado'] === 'activas' && $c['q'] !== '';
$conteos = $diferirHistorico
    ? ['activas' => contarLicitaciones(filtrosRepositorio($c, 'activas', $cuenta)), 'todas' => null, 'adjudicadas' => null, 'cerradas' => null]
    : contarPorEstado(filtrosRepositorio($c, 'activas', $cuenta), filtrosRepositorio($c, 'todas', $cuenta));
if ($diferirHistorico && $conteos['activas'] === 0) {
    // Sin abiertas hay que sugerir el histórico: se cuenta ahora.
    $conteos = contarPorEstado(filtrosRepositorio($c, 'activas', $cuenta), filtrosRepositorio($c, 'todas', $cuenta));
    $diferirHistorico = false;
}
$total = $conteos[$c['estado']];
$paginas = max(1, (int) ceil($total / $porPagina));
$pagina = min($c['pagina'], $paginas);
$resultados = $total ? buscarLicitaciones(filtrosRepositorio($c, null, $cuenta), $porPagina, ($pagina - 1) * $porPagina)['items'] : [];

// Afinidad, decisión y descripción completa de los resultados de esta página
$extra = [];
if ($resultados) {
    $codigos = array_column($resultados, 'codigo');
    $stmt = getDB()->prepare('SELECT l.codigo_externo, l.descripcion, o.score, o.descartada, d.relevancia FROM licitaciones l
        LEFT JOIN oportunidades o ON o.licitacion_id = l.id AND o.account_id = ?
        LEFT JOIN decisiones d ON d.licitacion_id = l.id AND d.account_id = ?
        WHERE l.codigo_externo IN (' . implode(',', array_fill(0, count($codigos), '?')) . ')');
    $stmt->execute(array_merge([$cuenta, $cuenta], $codigos));
    $extra = array_column($stmt->fetchAll(), null, 'codigo_externo');
}
// Con proveedor: qué ofertó y si ganó en cada licitación de la página.
$ofertasProveedor = [];
$proveedorFiltro = $c['proveedor'] ? proveedorPorId($c['proveedor']) : null;
if ($proveedorFiltro && $resultados) {
    $stmt = getDB()->prepare('SELECT l.codigo_externo, o.total_ofertado_clp, o.total_adjudicado_clp, o.lineas_ganadas > 0 AS gano
        FROM ofertas o JOIN licitaciones l ON l.id = o.licitacion_id WHERE o.proveedor_id = ? AND l.codigo_externo IN (' . implode(',', array_fill(0, count($resultados), '?')) . ')');
    $stmt->execute([$c['proveedor'], ...array_column($resultados, 'codigo')]);
    $ofertasProveedor = array_column($stmt->fetchAll(), null, 'codigo_externo');
}
// Proveedores que calzan con el texto (p. ej. "entel"): el buscador busca en lo que publica el comprador, no en quién oferta.
$proveedoresSugeridos = $c['q'] !== '' && !$c['proveedor'] && $pagina === 1 ? sugerirProveedores($c['q'], 3) : [];
$umbral = (int) (cargarPerfil($cuenta)['umbral'] ?? 50);
$palabras = palabrasBusqueda($c['q']);
$activos = filtrosActivos($c);
$nFiltros = count($activos) - ($c['q'] !== '' ? 1 : 0);
$ordenes = ordenesBusqueda($c);
$regiones = regionesDisponibles();
if ($c['region'] !== '' && !isset($regiones[$c['region']])) {
    $regiones[$c['region']] = $c['region'];
}
$estado = estadoDatos();
// Período de publicación: opcional; sin elegir, todo el índice (desde la primera fecha cargada).
$periodo = periodoEfectivo($c);
$periodoElegido = $c['publicada'];
$opcionesPeriodo = ['' => 'Cualquier fecha'] + PLAZOS_PUBLICACION;
$opcionesRegion = ['' => 'Todo Chile'] + $regiones;
$opcionesTamano = ['' => 'Cualquiera'];
foreach (array_keys(TAMANOS_LICITACION) as $clave) {
    $opcionesTamano[$clave] = etiquetaTamano($clave);
}
$opcionesCierre = ['' => 'Cualquier fecha'] + PLAZOS_CIERRE;
// El orden por defecto no se escribe en la URL: así, al escribir un texto, vuelve a ordenar por relevancia.
$ordenDefecto = $c['q'] !== '' ? 'relevancia' : ($c['estado'] === 'activas' ? 'cierre' : 'recientes');
$sugerencias = $c['q'] === '' ? sugerenciasDePerfil(cargarPerfil($cuenta)) : [];
$limpiar = urlBusqueda($c, ['q' => '', 'region' => '', 'comuna' => '', 'zona' => '', 'tamano' => '', 'cierre' => '', 'publicada' => '', 'organismo' => '', 'orden' => '', 'proveedor' => '', 'gano' => '',
    'estado' => $c['estado'] === 'todas' && $c['proveedor'] ? 'activas' : $c['estado'], 'p' => '']);
// Con texto, cuántas Compras Ágiles abiertas hay con lo mismo (es un conteo sobre unas miles de filas: rápido).
$abiertasOtros = $c['q'] !== '' ? ['compra_agil' => contarBusquedaCa($cuenta, ['q' => $c['q']])] : [];
$rotuloEstado = ['activas' => 'abiertas', 'todas' => 'en el índice', 'adjudicadas' => 'adjudicadas', 'cerradas' => 'cerradas o desiertas'][$c['estado']];
$n = static fn (int $x): string => number_format($x, 0, ',', '.');

shellInicio('buscar', 'Buscar', $u, false);
?>
<form class="hero-busqueda<?= $c['q'] !== '' || $activos ? ' con-consulta' : '' ?>" id="form-busqueda" method="get" data-autoenvio role="search" aria-label="Buscar licitaciones">
  <?= alcanceBusqueda('licitaciones', $c['q'], $abiertasOtros) ?>
  <h1>¿Qué quieres venderle al Estado?</h1>
  <p class="hero-sub">Licitaciones abiertas y todo el histórico desde el <?= e(fechaCorta(fechaMinimaIndice(), false)) ?>, con la afinidad de cada una con tu perfil.</p>
  <?php if ($c['estado'] !== estadoPorDefecto($c['proveedor'])): ?><input type="hidden" name="estado" value="<?= e($c['estado']) ?>"><?php endif; ?>
  <?php if ($c['proveedor']): ?><input type="hidden" name="proveedor" value="<?= (int) $c['proveedor'] ?>"><?php if ($c['gano']): ?><input type="hidden" name="gano" value="1"><?php endif; ?><?php endif; ?>
  <div class="hero-campo">
    <label class="buscador"><?= icono('lupa', 20) ?><span class="sr">Qué buscas</span>
      <input type="search" name="q" value="<?= e($c['q']) ?>" placeholder="Producto, servicio o palabra clave" autocomplete="off" enterkeyhint="search" data-busqueda-principal aria-keyshortcuts="/"<?= $c['q'] === '' && !$activos ? ' autofocus' : '' ?>></label>
    <button class="btn primario" type="submit" aria-label="Buscar"><?= icono('lupa', 18) ?><span class="btn-texto">Buscar</span></button>
  </div>
  <?= sugerenciasBusqueda('licitaciones', 'buscar.php', $sugerencias) ?>
</form>

<?php
// Filtros en tarjeta, fuera del encabezado: se envían con el formulario de búsqueda (form="form-busqueda").
$enForm = ['form' => 'form-busqueda'];
// Al cambiar la región, panel.js preselecciona la comuna homónima (Metropolitana de Santiago → comuna de Santiago,
// Valparaíso → Valparaíso) y marca ubic=auto para explicarlo; sin JavaScript se ve la región completa.
$campos = [
    campoFiltro('region', 'Región', $opcionesRegion, $c['region'], $enForm + ['data-homonimas' => json_encode(homonimasRegiones(), JSON_UNESCAPED_UNICODE)]),
];
// Zona del Gran Santiago: con "Todo Chile" o con la Metropolitana (todas las zonas son de esa región). Al elegirla se
// fija la región y la comuna se acota a las de la zona.
$regionZonas = zonasDisponibles() ? (array_values(catalogoZonas()['zonas'])[0]['region'] ?? '') : '';
if ($regionZonas !== '' && ($c['region'] === '' || $c['region'] === $regionZonas)) {
    $campos[] = campoFiltro('zona', 'Zona de Santiago', ['' => 'Todas las zonas'] + opcionesZonas(), $c['zona'], $enForm);
}
// Comuna: con región, las comunas oficiales de esa región (o de la zona) por provincia; sin región, todas las de Chile
// por región, y al elegir una se fija su región (así "Concepción" lleva al Biobío y a la comuna de Concepción).
if ($c['region'] !== '' && $comunas) {
    $campos[] = campoFiltro('comuna', 'Comuna', ['' => 'Todas las comunas de ' . etiquetaRegion($c['region'])[0]] + $comunas, $c['comuna'], $enForm);
} elseif ($c['region'] === '') {
    $todas = [];
    foreach (geoRegiones() as $r) {
        $todas[$r['corto']] = array_combine($lista = array_values(geoComunasDeRegion($r["cut"])), $lista);
    }
    $campos[] = campoFiltro('comuna', 'Comuna', ['' => 'Todas las comunas'] + $todas, '', $enForm);
}
$campos[] = campoFiltro('tamano', 'Monto', ['' => 'Cualquier monto'] + array_slice($opcionesTamano, 1, null, true), $c['tamano'], $enForm);
if ($c['estado'] === 'activas') {
    $campos[] = campoFiltro('cierre', 'Fecha de cierre', $opcionesCierre, $c['cierre'], $enForm);
}
$campos[] = campoFiltro('publicada', 'Fecha de publicación', $opcionesPeriodo, $periodoElegido, $enForm);
if ($periodo === 'rango') {
    $campos[] = campoFiltroTexto('desde', 'Desde', $c['desde'], '', $enForm + ['min' => fechaMinimaIndice(), 'max' => date('Y-m-d')], 'date');
    $campos[] = campoFiltroTexto('hasta', 'Hasta', $c['hasta'], '', $enForm + ['min' => fechaMinimaIndice(), 'max' => date('Y-m-d')], 'date');
}
$campos[] = campoFiltroTexto('organismo', 'Organismo', $c['organismo'], 'Buscar organismo', $enForm);
$estados = [];
foreach (ESTADOS_BUSQUEDA as $clave => $rotulo) {
    $estados[$clave] = [$rotulo, urlBusqueda($c, ['estado' => $clave, 'cierre' => $clave === 'activas' ? $c['cierre'] : '', 'p' => '']), $conteos[$clave]];
}
?>
<script type="application/json" id="geo-catalogo"><?= json_encode(catalogoUbicacionNavegador(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?= panelFiltros($campos, $nFiltros ? urlBusqueda($c, ['region' => '', 'comuna' => '', 'zona' => '', 'tamano' => '', 'cierre' => '', 'publicada' => '', 'desde' => '', 'hasta' => '', 'organismo' => '', 'p' => '']) : null) ?>
<?php if ($ubicacion = avisoUbicacion($c)): ?>
  <div class="aviso info aviso-ubicacion" role="status"><?= icono('mapa', 18) ?><div><?= e($ubicacion['texto']) ?>
    <?php foreach ($ubicacion['enlaces'] as [$rotulo, $url]): ?> <a href="<?= e($url) ?>"><?= e($rotulo) ?></a><?php endforeach; ?></div></div>
<?php endif; ?>
<?php if ($textoTamano = avisoTamano($c, $cuenta)): ?>
  <div class="aviso info aviso-monto" role="status"><?= icono('dinero', 18) ?><div><?= e($textoTamano) ?></div></div>
<?php endif; ?>
<?php foreach ($c['avisos_ubicacion'] ?? [] as $aviso): ?>
  <div class="aviso alerta"><?= icono('info', 18) ?><div><?= e($aviso) ?></div></div>
<?php endforeach; ?>

<?php if ($proveedoresSugeridos): ?>
  <section class="proveedores-sugeridos" aria-labelledby="proveedores-sugeridos-titulo">
    <h2 id="proveedores-sugeridos-titulo"><?= icono('empresa', 18) ?>Proveedores que coinciden con «<?= e($c['q']) ?>»</h2>
    <p class="ayuda">El buscador encuentra lo que publican los compradores. Para ver dónde oferta una empresa, abre sus licitaciones.</p>
    <ul>
      <?php foreach ($proveedoresSugeridos as $pv): ?>
        <li>
          <div><strong><?= e(nombrePropio($pv['nombre'])) ?></strong>
            <small><?= $pv['razon_social'] ? e(nombrePropio($pv['razon_social'])) . ' · ' : '' ?>RUT <?= e($pv['rut']) ?> · <?= $n($pv['ofertas']) ?> ofertas y <?= $n($pv['ganadas']) ?> adjudicaciones en <?= MESES_MERCADO ?> meses</small></div>
          <div class="acciones">
            <a class="btn chico" href="<?= e(urlBusqueda($c, ['q' => '', 'proveedor' => $pv['id'], 'gano' => '', 'estado' => '', 'orden' => '', 'p' => ''])) ?>"><?= icono('lupa', 15) ?>Ver sus licitaciones</a>

          </div>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
<?php endif; ?>

<?php if ($proveedorFiltro): [$pvNombre, $pvRazon] = nombresProveedor($proveedorFiltro['nombre'], $proveedorFiltro['razon_social']); ?>
  <section class="proveedor-filtro" aria-label="Proveedor">
    <div><span class="eyebrow">LICITACIONES DE UN PROVEEDOR</span>
      <h2><?= e(nombrePropio($pvNombre)) ?></h2>
      <small><?= $pvRazon ? e(nombrePropio($pvRazon)) . ' · ' : '' ?>RUT <?= e($proveedorFiltro['rut']) ?></small></div>
    <div class="acciones">
      <a class="btn chico<?= !$c['gano'] ? ' primario' : '' ?>" href="<?= e(urlBusqueda($c, ['gano' => '', 'p' => ''])) ?>"<?= !$c['gano'] ? ' aria-current="true"' : '' ?>>Todas en que ofertó</a>
      <a class="btn chico<?= $c['gano'] ? ' primario' : '' ?>" href="<?= e(urlBusqueda($c, ['gano' => '1', 'p' => ''])) ?>"<?= $c['gano'] ? ' aria-current="true"' : '' ?>><?= icono('trofeo', 15) ?>Solo las que ganó</a>

    </div>
  </section>
<?php endif; ?>

<section class="resultados" aria-labelledby="resultados-titulo">
<h2 id="resultados-titulo" class="sr">Resultados</h2>
<?= pestanasEstado($estados, $c['estado'], 'Estado de la licitación',
    $diferirHistorico ? ' data-conteos-url="' . e(urlBusqueda($c, ['p' => '']) . '&conteos=1') . '"' : '', 'busqueda-estados') ?>

<?php if ($c['estado'] === 'activas' && ($estado['cola'] ?? 0) > 0): ?>
  <div class="aviso alerta carga-pendiente"><?= icono('reloj', 18) ?><div>
    <strong>Todavía estamos trayendo licitaciones abiertas.</strong> Hay <?= $n($estado['abiertas']) ?> cargadas y faltan <?= $n($estado['cola']) ?>,
    que llegan con la carga nocturna (22:00–07:00). Si no encuentras una, vuelve a buscarla mañana.
    <div class="barra-avance"><div style="width:<?= (int) round(100 * $estado['abiertas'] / max(1, $estado['abiertas'] + $estado['cola'])) ?>%"></div></div>
  </div></div>
<?php endif; ?>

<div class="resultados-cab2">
  <p class="resultados-total"><?php if ($total): ?><strong><?= $n($total) ?></strong> <?= $total === 1 ? 'licitación' : 'licitaciones' ?> <?= e($rotuloEstado) ?><?= $periodo !== 'todo' ? ', publicadas ' . e(textoPeriodo($c)) : '' ?><?php if ($paginas > 1): ?><span class="tenue"> · página <?= $pagina ?> de <?= $n($paginas) ?></span><?php endif; ?><?php else: ?>Sin resultados<?php endif; ?></p>
  <?= pastillaSelect('orden', 'Ordenar', $ordenes, $c['orden'], ['form' => 'form-busqueda', 'data-enviar' => '1', 'data-defecto' => $ordenDefecto], false) ?>
</div>
<?php if ($activos): ?>
  <div class="filtros-activos" aria-label="Filtros aplicados">
    <?php foreach ($activos as [$rotulo, $quitar]): ?>
      <a class="filtro-activo" href="<?= e($quitar) ?>" title="Quitar filtro"><?= e($rotulo) ?><?= icono('no', 13) ?><span class="sr">(quitar)</span></a>
    <?php endforeach; ?>
    <a class="limpiar-filtros" href="<?= e($limpiar) ?>">Limpiar todo</a>
  </div>
<?php endif; ?>
<?php if ($resultados): ?><p class="resultados-ayuda"><?= icono('info', 14) ?>¿Una te sirve y no apareció en tus oportunidades? Márcala con <strong>Me sirve</strong> y afinamos tu perfil.</p><?php endif; ?>

<?php if (!$resultados):
    $alternativa = null;
    foreach (['activas', 'todas'] as $clave) {
        if ($clave !== $c['estado'] && $conteos[$clave] > 0) {
            $alternativa = $clave;
            break;
        }
    } ?>
  <div class="vacio">
    <span class="vacio-icono"><?= icono('lupa', 28) ?></span>
    <h2><?= $activos ? 'No hay licitaciones ' . e($rotuloEstado) . ' con estos filtros' : 'No hay licitaciones ' . e($rotuloEstado) ?></h2>
    <p><?= $alternativa ? 'Pero hay ' . $n($conteos[$alternativa]) . ' en «' . e(ESTADOS_BUSQUEDA[$alternativa]) . '».' : 'Prueba con otras palabras o quita algún filtro.' ?>
      <?= $c['estado'] === 'activas' && ($estado['cola'] ?? 0) > 0 ? ' Recuerda que aún faltan ' . $n($estado['cola']) . ' abiertas por cargar.' : '' ?></p>
    <div class="acciones" style="justify-content:center">
      <?php if (($abiertasOtros['compra_agil'] ?? 0) > 0): ?><a class="btn primario" href="compra_agil_buscar.php?<?= e(http_build_query(['q' => $c['q']])) ?>"><?= icono('rayo', 16) ?>Ver <?= $n($abiertasOtros['compra_agil']) ?> <?= $abiertasOtros['compra_agil'] === 1 ? 'Compra Ágil abierta' : 'Compras Ágiles abiertas' ?></a><?php endif; ?>
      <?php if ($alternativa): ?><a class="btn<?= ($abiertasOtros['compra_agil'] ?? 0) > 0 ? '' : ' primario' ?>" href="<?= e(urlBusqueda($c, ['estado' => $alternativa, 'p' => ''])) ?>">Ver <?= e(mb_strtolower(ESTADOS_BUSQUEDA[$alternativa])) ?><?= icono('flecha', 16) ?></a><?php endif; ?>
      <?php if ($activos): ?><a class="btn" href="<?= e($limpiar) ?>">Limpiar filtros</a><?php endif; ?>
    </div>
  </div>
<?php else: ?>
  <div class="lista">
  <?php foreach ($resultados as $r):
      $x = $extra[$r['codigo']] ?? [];
      $score = isset($x['score']) ? (int) $x['score'] : null;
      $enOportunidades = $score !== null && $score >= $umbral && empty($x['descartada']) && $r['activa'];
      $relevancia = $x['relevancia'] ?? null;
      $monto = montoPartes(['monto_estimado' => $r['monto']['valor'], 'moneda' => $r['monto']['moneda'], 'tipo' => $r['tipo']]);
      $descripcion = tituloLegible(fragmento((string) ($x['descripcion'] ?? ''), $palabras));
      $ficha = 'licitacion.php?codigo=' . rawurlencode($r['codigo']); ?>
    <article class="res">
      <div class="res-cuerpo">
        <div class="op-identidad"><span><?= e($r['codigo']) ?></span>
          <?= $r['activa'] ? '<span class="op-abierta">Abierta</span>' : '<span class="res-estado">' . e($r['estado'] ?? 'Sin estado') . '</span>' ?>
          <?php if ($r['tipo']): ?><span>Licitación <?= e($r['tipo']) ?></span><?php endif; ?></div>
        <h3><a href="<?= e($ficha) ?>"><?= resaltar(tituloLegible($r['nombre']), $palabras) ?></a></h3>
        <div class="op-meta">
          <span><?= icono('edificio', 15) ?><?= enlaceComprador($r['organismo_codigo'], $r['organismo']) ?></span>
          <?php if ($r['region']): ?><span><?= icono('mapa', 15) ?><?= e(geoUbicacionTexto($r['comuna'], $r['region'])) ?></span><?php endif; ?>
          <?php if ($r['fecha_publicacion']): ?><span><?= icono('nuevo', 15) ?>Publicada el <?= e(fechaCorta($r['fecha_publicacion'], false)) ?></span><?php endif; ?>
        </div>
        <?php if ($descripcion !== ''): ?><p class="res-desc"><?= resaltar($descripcion, $palabras) ?></p><?php endif; ?>
        <?php if ($palabras && !str_contains(resaltar(tituloLegible($r['nombre']) . ' ' . $descripcion, $palabras), '<mark>')): ?>
          <p class="res-nota"><?= icono('info', 13) ?>Coincide en los productos o rubros solicitados: revisa el detalle.</p>
        <?php endif; ?>
      </div>
      <div class="res-lado">
        <?= $r['activa'] ? pillCierre($r['fecha_cierre']) : '<span class="pill">' . ($r['fecha_cierre'] ? 'Cerró el ' . e(fechaCorta($r['fecha_cierre'], false)) : 'Sin fecha de cierre') . '</span>' ?>
        <div class="monto" title="<?= e($monto['detalle']) ?>"><?= e($monto['corto']) ?><small><?= $r['monto']['valor'] !== null ? 'Monto estimado' : 'Monto no publicado' ?></small></div>
        <?php if ($score !== null): ?><span class="pill <?= $score >= 70 ? 'verde' : ($score >= 50 ? 'agua' : '') ?>" title="Afinidad con tu perfil (no es probabilidad de adjudicación)">Afinidad <?= $score ?></span><?php endif; ?>
        <?php if ($op = $ofertasProveedor[$r['codigo']] ?? null): ?>
          <?php if ($op['gano']): ?><span class="pill verde"><?= icono('trofeo', 13) ?>Ganó <?= e(montoONada($op['total_adjudicado_clp'] !== null ? (float) $op['total_adjudicado_clp'] : null)) ?></span>
          <?php else: ?><span class="pill">Ofertó <?= e(montoONada($op['total_ofertado_clp'] !== null ? (float) $op['total_ofertado_clp'] : null)) ?></span><?php endif; ?>
        <?php endif; ?>
      </div>
      <div class="res-pie">
        <div class="res-cuenta">
          <?php if ($relevancia === 'relevante'): ?>
            <span class="pill violeta"><?= icono('si', 13) ?>Te sirve</span>
          <?php elseif ($enOportunidades): ?>
            <a class="pill agua" href="<?= e($ficha) ?>" title="Ya aparece en Oportunidades"><?= icono('radar', 13) ?>En tus oportunidades</a>
          <?php else: ?>
            <form method="post" action="<?= e('buscar.php' . urlBusqueda($c)) ?>"><?= campoCsrf() ?><input type="hidden" name="codigo" value="<?= e($r['codigo']) ?>">
              <button class="btn chico" type="submit" title="Te sirve pero no apareció en Oportunidades: queda registrada para afinar tu perfil"><?= icono('si', 15) ?>Me sirve</button></form>
            <?php if ($relevancia === 'no_relevante'): ?><span class="pill">Marcada como «no aplica»</span><?php endif; ?>
          <?php endif; ?>
        </div>
        <div class="op-enlaces">
          <a class="btn chico texto" href="<?= e($ficha) ?>">Ver detalle <?= icono('flecha', 15) ?></a>
          <?php if ($r['link']): ?><a class="btn chico texto" href="<?= e($r['link']) ?>" target="_blank" rel="noopener" title="Abrir en Mercado Público" aria-label="Abrir en Mercado Público"><span class="texto-largo">Mercado Público</span> <?= icono('externo', 15) ?></a><?php endif; ?>
        </div>
      </div>
    </article>
  <?php endforeach; ?>
  </div>
  <?php if ($paginas > 1): ?>
  <?= paginacionSimple($pagina, $paginas, static fn (int $p): string => urlBusqueda($c, ['p' => $p])) ?>
  <?php endif; ?>
<?php endif; ?>
</section>
<?php shellFin();
