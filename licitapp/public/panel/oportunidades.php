<?php
/**
 * Oportunidades: la bandeja única de lo que calza con el perfil, licitaciones y Compras Ágiles.
 *   · tipo=todas (por defecto): ambas juntas por cierre más próximo, con estados equivalentes (Por revisar, Me
 *     interesan, No aplican) y la etiqueta del tipo en cada tarjeta.
 *   · tipo=licitaciones / tipo=compra_agil: cada una con sus estados y filtros propios (la Compra Ágil suma región,
 *     llamado y cuentas objetivo).
 * Cada "Me sirve / No aplica" alimenta la calibración del perfil; las decisiones de Compra Ágil van a
 * compra_agil_accion.php y vuelven aquí. compra_agil.php redirige a esta página (tipo=compra_agil).
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require __DIR__ . '/../../config/vistas_mercado.php';
require __DIR__ . '/../../config/vistas_compra_agil.php';
require __DIR__ . '/../../config/oportunidades.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$perfil = cargarPerfil($cuenta);
$texto = static fn (string $k, int $max = 100): string => is_string($_GET[$k] ?? null) ? mb_substr(trim($_GET[$k]), 0, $max) : '';

$tipo = isset(TIPOS_OPORTUNIDAD[$texto('tipo')]) ? $texto('tipo') : 'todas';
$vistas = match ($tipo) {
    'licitaciones' => VISTAS_LICITACION,
    'compra_agil' => VISTAS_CA,
    default => array_map(static fn (array $v): string => $v[0], VISTAS_BANDEJA),
};
$vista = isset($vistas[$texto('vista')]) ? $texto('vista') : array_key_first($vistas);
$umbralPerfil = (int) ($perfil['umbral'] ?? 50);
$niveles = ['perfil' => "Tu perfil ($umbralPerfil+)", '70' => 'Alta afinidad (70+)', '30' => 'Desde 30 puntos'];
$nivel = isset($niveles[$texto('nivel')]) ? $texto('nivel') : 'perfil';
$umbral = $nivel === 'perfil' ? $umbralPerfil : (int) $nivel;
// Lo que cierra antes manda, salvo en licitaciones, donde se revisa por afinidad (como siempre).
$orden = in_array($texto('orden'), ['cierre', 'score'], true) ? $texto('orden') : ($tipo === 'licitaciones' ? 'score' : 'cierre');
$q = $texto('q');
$plazo = $texto('plazo') === '3' ? 3 : 0;
$region = (int) $texto('region');
$fCa = array_filter([
    'q' => $q,
    'cierre_dias' => $plazo,
    'region' => $tipo === 'compra_agil' && isset(REGIONES_CA[$region]) ? $region : 0,
    'llamado' => $tipo === 'compra_agil' && in_array($texto('llamado'), ['1', '2'], true) ? $texto('llamado') : '',
    'cuentas' => $tipo === 'compra_agil' && $texto('cuentas') === '1',
]);
$fLic = ['q' => $q, 'plazo' => $plazo];
$conFiltros = $q !== '' || $nivel !== 'perfil' || $plazo || count(array_diff_key($fCa, ['q' => 1, 'cierre_dias' => 1])) > 0;
$porPagina = 20;
$pagina = max(1, (int) $texto('p'));

// Resumen y selector de tipo: siempre el total de la empresa (como el contador del menú), no lo filtrado.
$kLic = conteosLicitaciones($cuenta, $umbralPerfil, []);
$kCa = conteosComprasAgiles($cuenta, $umbralPerfil, []);
$uCa = urgentesYNuevasCa($cuenta, $umbralPerfil);
$porRevisarTipo = ['licitaciones' => $kLic['pendientes'] ?? 0, 'compra_agil' => $kCa['abiertas'] ?? 0];
$porRevisarTipo['todas'] = array_sum($porRevisarTipo);

// Pestañas del tipo elegido, con los filtros aplicados.
$cLic = $tipo !== 'compra_agil' ? conteosLicitaciones($cuenta, $umbral, $fLic) : [];
$cCa = $tipo !== 'licitaciones' ? conteosComprasAgiles($cuenta, $umbral, $fCa) : [];
$conteos = match ($tipo) {
    'licitaciones' => $cLic,
    'compra_agil' => $cCa,
    default => array_map(static fn (array $v): int => ($cLic[$v[1]] ?? 0) + ($cCa[$v[2]] ?? 0), VISTAS_BANDEJA),
};
$total = (int) ($conteos[$vista] ?? 0);
$paginas = max(1, (int) ceil($total / $porPagina));
$pagina = min($pagina, $paginas);
$offset = ($pagina - 1) * $porPagina;
if ($tipo === 'todas') {
    [$filas, $hayMas] = listarBandeja($cuenta, $umbral, $fLic, $vista, $orden, $porPagina, $offset);
} else {
    $filas = $tipo === 'licitaciones'
        ? listarLicitacionesCuenta($cuenta, $umbral, $fLic, $vista, $orden, $porPagina + 1, $offset)
        : listarComprasAgilesCuenta($cuenta, $vista, $umbral, $fCa, $orden, $porPagina + 1, $offset);
    $hayMas = count($filas) > $porPagina;
    $filas = array_slice($filas, 0, $porPagina);
}
$estadoCa = estadoCompraAgil();

function enlace(array $cambios): string
{
    $actual = array_intersect_key($_GET, array_flip(['tipo', 'vista', 'nivel', 'q', 'orden', 'plazo', 'region', 'llamado', 'cuentas']));
    return '?' . http_build_query(array_filter(array_merge($actual, $cambios), static fn ($v): bool => $v !== '' && $v !== null));
}
$volver = 'oportunidades.php' . enlace(['p' => $pagina > 1 ? $pagina : null]);
$unidad = match ($tipo) { 'licitaciones' => ['licitación', 'licitaciones'], 'compra_agil' => ['Compra Ágil', 'Compras Ágiles'], default => ['oportunidad', 'oportunidades'] };

shellInicio('oportunidades', 'Oportunidades', $u);
?>
<div class="cabecera hero-marca hero-foto">
  <picture class="hero-foto-img">
    <source media="(max-width: 700px)" srcset="<?= e(versionAsset('img/banner-oportunidades-foto-movil.webp')) ?>" type="image/webp">
    <img src="<?= e(versionAsset('img/banner-oportunidades-foto.webp')) ?>" width="1640" height="624" fetchpriority="high"
      alt="Una profesional y un profesional de la construcción, con casco blanco y chaleco reflectante, revisan los planos y la carpeta de bases de una licitación en la oficina técnica de una obra.">
  </picture>
  <div class="hero-foto-texto">
    <span class="hero-foto-sello"><img src="<?= e(versionAsset('img/cchc-logo.png')) ?>" width="210" height="55" alt="Cámara Chilena de la Construcción (CChC)"></span>
    <span class="eyebrow">Tu próxima oportunidad empieza aquí</span>
    <h1>Encuentra dónde <b>crecer</b><span class="titulo-punto">.</span></h1>
    <p>Licitaciones y Compras Ágiles seleccionadas para <?= e($u['cuenta']) ?>, en un solo lugar. Menos búsqueda, mejores decisiones.</p>
    <div class="acciones">
      <a class="btn primario" href="buscar.php"><?= icono('lupa', 20) ?>Explorar todo Mercado Público</a>
      <a class="btn" href="perfil.php"><?= icono('perfil', 20) ?>Ajustar mi perfil</a>
    </div>
  </div>
</div>

<section class="kpis" aria-label="Resumen">
  <a class="kpi kpi-destacado" href="<?= e(enlace(['tipo' => null, 'vista' => null, 'plazo' => null, 'p' => null])) ?>"><span class="kpi-ico verde"><?= icono('pendiente', 21) ?></span>
    <span class="kpi-txt"><small>Por revisar</small><strong><?= $porRevisarTipo['todas'] ?></strong><span><?= $porRevisarTipo['licitaciones'] ?> licitaciones · <?= $porRevisarTipo['compra_agil'] ?> Compras Ágiles</span></span><span class="kpi-ir"><?= icono('flecha', 18) ?></span></a>
  <a class="kpi" href="<?= e(enlace(['tipo' => null, 'vista' => null, 'orden' => 'cierre', 'plazo' => '3', 'p' => null])) ?>"><span class="kpi-ico ambar"><?= icono('reloj', 21) ?></span>
    <span class="kpi-txt"><small>Cierran en 3 días</small><strong><?= ($kLic['urgentes'] ?? 0) + $uCa['urgentes'] ?></strong><span>Sin revisar: decide primero estas</span></span><span class="kpi-ir"><?= icono('flecha', 18) ?></span></a>
  <a class="kpi" href="<?= e(enlace(['tipo' => null, 'vista' => 'interesan', 'plazo' => null, 'p' => null])) ?>"><span class="kpi-ico violeta"><?= icono('objetivo', 21) ?></span>
    <span class="kpi-txt"><small>Me interesan</small><strong><?= ($kLic['interesan'] ?? 0) + ($kCa['cotizando'] ?? 0) ?></strong><span>Me sirven, en seguimiento o cotizando</span></span><span class="kpi-ir"><?= icono('flecha', 18) ?></span></a>
  <div class="kpi"><span class="kpi-ico agua"><?= icono('nuevo', 21) ?></span>
    <span class="kpi-txt"><small>Recién publicadas</small><strong><?= ($kLic['nuevas'] ?? 0) + $uCa['nuevas'] ?></strong><span>Desde ayer, por revisar</span></span></div>
</section>

<?php if (!$perfil): ?>
  <div class="aviso alerta"><?= icono('info', 18) ?><div>Tu cuenta aún no tiene perfil comercial. <a href="perfil.php">Configúralo</a> para ver oportunidades.</div></div>
<?php else: ?>
  <?php if ($tipo !== 'licitaciones' && $estadoCa['detenida']): ?>
    <div class="aviso alerta"><?= icono('info', 18) ?><div>La consulta a Compra Ágil quedó en pausa hasta mañana: <?= e($estadoCa['detenida']) ?>. Lo ya cargado sigue disponible.</div></div>
  <?php elseif ($tipo !== 'licitaciones' && !$estadoCa['leidas_hasta']): ?>
    <div class="aviso alerta"><?= icono('info', 18) ?><div>Aún no se cargan Compras Ágiles: se actualizan cada 15 minutos desde la API oficial de ChileCompra.</div></div>
  <?php endif; ?>
<?php endif; ?>

<section class="resultados" aria-labelledby="resultados-titulo">
<div class="resultados-cab"><div><h2 id="resultados-titulo">Seleccionadas para <b>tu empresa</b></h2>
  <p><?= match ($tipo) {
      'compra_agil' => 'Hasta 100 UTM y se deciden en uno o dos días. En el primer llamado solo cotizan empresas de menor tamaño; si se abre un segundo, cualquiera.',
      'licitaciones' => 'Revisa la afinidad, compara los plazos y decide cuáles seguir.',
      default => 'Licitaciones y Compras Ágiles juntas, la que cierra antes primero. La etiqueta de cada tarjeta dice de qué tipo es.',
  } ?></p></div><span class="pill"><?= $total ?> <?= $total === 1 ? 'resultado' : 'resultados' ?></span></div>

<nav class="selector-tipo" aria-label="Tipo de oportunidad">
  <?php foreach (TIPOS_OPORTUNIDAD as $clave => $rotulo): ?>
    <a href="<?= e(enlace(['tipo' => $clave === 'todas' ? null : $clave, 'vista' => null, 'orden' => null, 'region' => null, 'llamado' => null, 'cuentas' => null, 'p' => null])) ?>"<?= $clave === $tipo ? ' aria-current="page"' : '' ?>>
      <?= $clave === 'compra_agil' ? icono('rayo', 16) : ($clave === 'licitaciones' ? icono('tablero', 16) : icono('radar', 16)) ?><span><?= e($rotulo) ?></span><span class="selector-tipo-n" title="Pendientes por revisar" aria-label="<?= $porRevisarTipo[$clave] ?> por revisar"><?= $porRevisarTipo[$clave] ?></span></a>
  <?php endforeach; ?>
</nav>
<p class="ayuda selector-tipo-ayuda"><?= icono('info', 14) ?>El número de cada pestaña es lo que te queda <strong>por revisar</strong>, no el total; al marcar «Me sirve» o «No aplica» deja de contar aquí.</p>

<?php
// Filtros en tarjeta: búsqueda, afinidad, cierre y orden; la Compra Ágil suma región, llamado y compradores.
$limpiar = $conFiltros ? enlace(['q' => null, 'nivel' => null, 'plazo' => null, 'region' => null, 'llamado' => null, 'cuentas' => null, 'p' => null]) : null;
$campos = [
    campoFiltroTexto('q', 'Buscar', $q, 'Nombre u organismo'),
    campoFiltro('nivel', 'Afinidad', $niveles, $nivel),
    campoFiltro('plazo', 'Fecha de cierre', ['' => 'Cualquier fecha', '3' => 'Cierran en 3 días'], $plazo ? '3' : ''),
];
if ($tipo === 'compra_agil') {
    $campos[] = campoFiltro('region', 'Región', ['' => 'Todo Chile'] + REGIONES_CA, isset($fCa['region']) ? (string) $fCa['region'] : '');
    $campos[] = campoFiltro('llamado', 'Llamado', ['' => 'Ambos', '1' => 'Solo empresas de menor tamaño', '2' => 'Abierta a todas'], (string) ($fCa['llamado'] ?? ''));
    $campos[] = campoFiltro('cuentas', 'Compradores', ['' => 'Todos', '1' => 'Solo cuentas objetivo'], !empty($fCa['cuentas']) ? '1' : '');
}
$campos[] = campoFiltro('orden', 'Ordenar', ['cierre' => 'Cierre más próximo', 'score' => 'Mayor afinidad'], $orden);
$estados = [];
foreach ($vistas as $clave => $rotulo) {
    $estados[$clave] = [$rotulo, enlace(['vista' => $clave, 'p' => null]), (int) ($conteos[$clave] ?? 0)];
}
?>
<form method="get" data-autoenvio role="search" aria-label="Filtrar oportunidades">
  <?php if ($tipo !== 'todas'): ?><input type="hidden" name="tipo" value="<?= e($tipo) ?>"><?php endif; ?>
  <input type="hidden" name="vista" value="<?= e($vista) ?>">
  <?= panelFiltros($campos, $limpiar) ?>
</form>

<?= pestanasEstado($estados, $vista, 'Filtrar por estado') ?>
<div class="resultados-info"><span><?= $total ? ($offset + 1) . '–' . min($offset + $porPagina, $total) . ' de ' . $total : '0' ?> <?= $total === 1 ? $unidad[0] : $unidad[1] ?> · <?= $orden === 'cierre' ? 'Cierre más próximo primero' : 'Mayor afinidad primero' ?></span>
</div>

<?php if (!$filas): ?>
  <div class="vacio">
    <span class="vacio-icono"><?= icono($conFiltros ? 'lupa' : 'radar', 28) ?></span>
    <h2><?= !$perfil ? 'Hagamos espacio a tus oportunidades' : ($conFiltros ? 'No hay coincidencias con estos filtros'
        : (in_array($vista, ['pendientes', 'revisar', 'abiertas'], true) ? 'Ya revisaste tus oportunidades' : 'Aún no hay nada en esta vista')) ?></h2>
    <p><?= !$perfil ? 'Cuéntanos qué vende tu empresa para encontrar licitaciones y Compras Ágiles afines.'
        : ($conFiltros ? 'Prueba con otras palabras o amplía la afinidad y el plazo de cierre.' : 'Puedes explorar todo Mercado Público o ajustar tu perfil para descubrir nuevas coincidencias.') ?></p>
    <a class="btn" href="<?= !$perfil ? 'perfil.php' : ($conFiltros ? e(enlace(['q' => null, 'nivel' => null, 'plazo' => null, 'region' => null, 'llamado' => null, 'cuentas' => null])) : 'buscar.php') ?>"><?= !$perfil ? 'Configurar mi perfil' : ($conFiltros ? 'Limpiar filtros' : 'Explorar Mercado Público') ?><?= icono('flecha', 16) ?></a>
  </div>
<?php else: ?>
  <div class="lista">
  <?php foreach ($filas as $f): ?>
    <?= ($f['tipo_bandeja'] ?? ($tipo === 'compra_agil' ? 'compra_agil' : 'licitacion')) === 'compra_agil'
        ? tarjetaCompraAgil($f, $volver, [], null, $tipo === 'todas')
        : tarjetaLicitacion($f, $tipo === 'todas') ?>
  <?php endforeach; ?>
  </div>
  <?= paginacionSimple($pagina, $paginas, static fn (int $p): string => enlace(['p' => $p])) ?>
<?php endif; ?>
</section>
<?php shellFin();
