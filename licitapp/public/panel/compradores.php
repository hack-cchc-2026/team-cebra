<?php
/**
 * Compradores del rubro: organismos que compraron lo que vende la cuenta en los últimos 36 meses, con gasto adjudicado,
 * competencia, contratos por vencer y licitaciones abiertas. Vistas rápidas (?vista=): poca competencia (la regla de
 * Dónde competir), con contratos por vencer y con licitaciones abiertas, cada una con su conteo.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require_once __DIR__ . '/../../config/inteligencia.php';
require __DIR__ . '/../../config/vistas_mercado.php';
require __DIR__ . '/../../config/cuentas.php';
require __DIR__ . '/../../config/vistas_cuentas.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$texto = static fn (string $k): string => is_string($_GET[$k] ?? null) ? mb_substr(trim($_GET[$k]), 0, 80) : '';
$opciones = opcionesMercado($cuenta);
$ordenes = ['monto' => 'Mayor gasto', 'licitaciones' => 'Más licitaciones', 'por_vencer' => 'Más contratos por vencer', 'competencia' => 'Menos competencia'];
$f = [
    'q' => $texto('q'),
    'region' => in_array($texto('region'), $opciones['regiones'], true) ? $texto('region') : '',
    'tipo' => isset($opciones['tipos'][$texto('tipo')]) ? $texto('tipo') : '',
    'vista' => isset(VISTAS_COMPRADORES[$texto('vista')]) ? $texto('vista') : '',
    'orden' => isset($ordenes[$texto('orden')]) ? $texto('orden') : 'monto',
];
$porPagina = 25;
$pagina = max(1, (int) $texto('p'));
$datos = compradoresRubro($cuenta, $f, $porPagina, ($pagina - 1) * $porPagina);
$paginas = max(1, (int) ceil($datos['total'] / $porPagina));
$conteos = conteosVistasCompradores($cuenta, $f);
$estado = estadoMercado($cuenta);
$niveles = nivelesPorOrganismo($cuenta);
$maxMonto = $datos['filas'] ? max(array_column($datos['filas'], 'monto')) : 0;
$n = static fn (int $x): string => number_format($x, 0, ',', '.');
$url = static fn (array $cambios = []): string => '?' . http_build_query(array_filter(array_merge($f, ['orden' => $f['orden'] === 'monto' ? '' : $f['orden']], $cambios),
    static fn ($v): bool => $v !== '' && $v !== null && $v !== 1));
$conFiltros = $f['q'] !== '' || $f['region'] !== '' || $f['tipo'] !== '' || $f['orden'] !== 'monto';
$vistas = ['todos' => ['Todos', $url(['vista' => '', 'p' => null]), $conteos['todos']]];
foreach (VISTAS_COMPRADORES as $clave => $rotulo) {
    $vistas[$clave] = [$rotulo, $url(['vista' => $clave, 'p' => null]), $conteos[$clave]];
}

shellInicio('compradores', 'Compradores', $u);
?>
<div class="vista-estilos vista-compradores">
<div class="cabecera">
  <div>
    <span class="eyebrow">MERCADO</span>
    <h1>Compradores de <b>tu rubro</b><span class="titulo-punto">.</span></h1>
    <p>Organismos que compraron lo que vendes en los últimos <?= MESES_MERCADO ?> meses: cuánto gastaron, cuánta competencia hay y qué contratos vencen. Cada uno es una cuenta que puedes trabajar.</p>
  </div>
  <div class="acciones"><a class="btn" href="vencimientos.php"><?= icono('calendario', 18) ?>Contratos por vencer</a></div>
</div>

<?= avisoEstadoMercado($estado) ?>

<section class="resultados" aria-labelledby="compradores-titulo">
<h2 id="compradores-titulo" class="sr">Compradores</h2>
<form method="get" data-autoenvio>
  <?php if ($f['vista'] !== ''): ?><input type="hidden" name="vista" value="<?= e($f['vista']) ?>"><?php endif; ?>
  <?= panelFiltros([
      campoFiltroTexto('q', 'Organismo', $f['q'], 'Buscar organismo'),
      campoFiltro('region', 'Región', opcionesRegion($opciones['regiones']), $f['region']),
      campoFiltro('tipo', 'Tipo de comprador', opcionesTipoComprador($opciones['tipos']), $f['tipo']),
      campoFiltro('orden', 'Ordenar por', $ordenes, $f['orden'], ['data-defecto' => 'monto']),
  ], $conFiltros ? '?' . http_build_query(array_filter(['vista' => $f['vista']])) : null, 'Filtrar compradores') ?>
  <noscript><button class="btn chico" type="submit">Aplicar</button></noscript>
</form>
<?= pestanasEstado($vistas, $f['vista'] ?: 'todos', 'Vistas de compradores') ?>
<div class="resultados-info"><span><?= $n($datos['total']) ?> <?= $datos['total'] === 1 ? 'comprador' : 'compradores' ?> · <?= e($ordenes[$f['orden']]) ?></span></div>

<?php if (!$datos['filas']): ?>
  <div class="vacio"><span class="vacio-icono"><?= icono('edificio', 28) ?></span>
    <h2><?= $conFiltros || $f['vista'] !== '' ? 'No hay compradores ' . ($f['vista'] !== '' ? 'en «' . e(VISTAS_COMPRADORES[$f['vista']]) . '»' : '') . ($conFiltros ? ' con estos filtros' : '') : 'Aún no hay compradores en tu mercado' ?></h2>
    <p><?= $conFiltros || $f['vista'] !== '' ? 'Prueba con otra vista, región o tipo de comprador.' : 'Cuando se calcule tu mercado, aquí verás los organismos que compran lo que vendes.' ?></p></div>
<?php else: ?>
  <div class="tabla-env" role="region" aria-label="Compradores de tu rubro" tabindex="0"><table class="tabla-mercado">
    <caption class="sr">Compradores y gasto adjudicado en tu rubro</caption>
    <thead><tr><th>Comprador</th><th>Gasto adjudicado</th><th class="ocultar-movil">Licitaciones</th><th class="ocultar-movil">Oferentes</th><th>Señales</th></tr></thead>
    <tbody>
    <?php foreach ($datos['filas'] as $c): ?>
      <tr<?= isset($niveles[$c['codigo']]) ? ' class="fila-objetivo"' : '' ?>>
        <td><div class="comprador-fila-identidad"><?= emblemaComprador((string) $c['codigo'], $c['nombre']) ?><div><?php if (isset($niveles[$c['codigo']])): ?><div class="cuenta-fila"><?= pillNivel($niveles[$c['codigo']]) ?><?= enlaceComprador($c['codigo'], $c['nombre']) ?></div><?php else: ?><?= enlaceComprador($c['codigo'], $c['nombre']) ?><?php endif; ?><small><?= e(TIPOS_COMPRADOR[$c['tipo']] . ' · Última actividad ' . fechaCorta($c['ultima'], false)) ?></small></div></div></td>
        <td class="col-barra"><?= barraRelativa($c['monto'], $maxMonto, montoONada($c['monto'])) ?></td>
        <td class="ocultar-movil numero"><?= $n($c['licitaciones']) ?><small><?= $n($c['adjudicadas']) ?> adjudicadas</small></td>
        <td class="ocultar-movil numero"><?= $c['oferentes'] !== null ? number_format($c['oferentes'], 1, ',', '.') : '—' ?><?php if ((int) $c['con_oferentes'] > 0): ?><small><?= (int) round(100 * (int) $c['un_oferente'] / (int) $c['con_oferentes']) ?> % con uno solo</small><?php endif; ?></td>
        <td class="senales">
          <?php if ($c['por_vencer']): ?><span class="pill ambar" title="Contratos de tu rubro que terminan en los próximos 12 meses"><?= icono('calendario', 13) ?><?= $c['por_vencer'] ?> por vencer</span><?php endif; ?>
          <?php if ($c['abiertas']): ?><span class="pill verde"><?= icono('radar', 13) ?><?= $c['abiertas'] ?> <?= $c['abiertas'] === 1 ? 'abierta' : 'abiertas' ?></span><?php endif; ?>
          <?php if (!$c['por_vencer'] && !$c['abiertas']): ?><span class="tenue">—</span><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?= paginacionSimple($pagina, $paginas, static fn (int $p): string => $url(['p' => $p])) ?>
<?php endif; ?>
</section>
</div>
<?php shellFin();
