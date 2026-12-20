<?php
/**
 * Contratos por vencer: licitaciones adjudicadas del rubro cuyo contrato termina pronto. Es la señal más
 * temprana de una nueva licitación (o de una renovación) para prepararse antes que la competencia.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require_once __DIR__ . '/../../config/inteligencia.php';
require __DIR__ . '/../../config/vistas_mercado.php';
require __DIR__ . '/../../config/senales.php';
require __DIR__ . '/../../config/vistas_cuentas.php';
require_once __DIR__ . '/../../config/cuentas.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$texto = static fn (string $k): string => is_string($_GET[$k] ?? null) ? mb_substr(trim($_GET[$k]), 0, 80) : '';
$opciones = opcionesMercado($cuenta);
$horizontes = [3 => 'Próximos 3 meses', 6 => 'Próximos 6 meses', 12 => 'Próximos 12 meses', 18 => 'Próximos 18 meses'];
$f = [
    'q' => $texto('q'),
    'region' => in_array($texto('region'), $opciones['regiones'], true) ? $texto('region') : '',
    'tipo' => isset($opciones['tipos'][$texto('tipo')]) ? $texto('tipo') : '',
    'meses' => isset($horizontes[(int) $texto('meses')]) ? (int) $texto('meses') : 12,
    // Solo los compradores que el equipo eligió como cuentas objetivo ("Ver todos" de Contratos para arrebatar).
    'cuentas' => $texto('cuentas') === 'objetivo' ? 'objetivo' : '',
    // Por defecto se incluyen los que terminaron hace poco (re-licitación probable); con '1' solo los que siguen vigentes.
    'ocultar_vencidos' => $texto('ocultar_vencidos') === '1' ? '1' : '',
];
$porPagina = 25;
$pagina = max(1, (int) $texto('p'));
$datos = contratosPorVencer($cuenta, $f + ($f['cuentas'] ? ['organismos' => array_keys(nivelesPorOrganismo($cuenta))] : []), $porPagina, ($pagina - 1) * $porPagina);
$paginas = max(1, (int) ceil($datos['total'] / $porPagina));
$estado = estadoMercado($cuenta);
$enSeguimiento = senalesPorContrato($cuenta);
$n = static fn (int $x): string => number_format($x, 0, ',', '.');
$url = static fn (array $cambios = []): string => '?' . http_build_query(array_filter(array_merge($f, ['meses' => $f['meses'] === 12 ? '' : $f['meses']], $cambios),
    static fn ($v): bool => $v !== '' && $v !== null && $v !== 1));
$conFiltros = $f['q'] !== '' || $f['region'] !== '' || $f['tipo'] !== '' || $f['cuentas'] !== '';

shellInicio('vencimientos', 'Contratos por vencer', $u);
?>
<div class="cabecera">
  <div>
    <span class="eyebrow">RADAR DE DEMANDA</span>
    <h1>Contratos <b>por vencer</b><span class="titulo-punto">.</span></h1>
    <p>Contratos de tu rubro que terminan pronto: el organismo tendrá que volver a licitar o renovar. Llega antes que la competencia y prepara tu propuesta desde ya.</p>
  </div>
</div>

<?= avisoEstadoMercado($estado) ?>

<section class="kpis indicadores-seg" aria-label="Resumen">
  <div class="kpi kpi-destacado"><span class="kpi-ico ambar"><?= icono('calendario', 21) ?></span>
    <span class="kpi-txt"><small>Contratos por vencer</small><strong><?= $n($datos['total']) ?></strong><span><?= e(mb_strtolower($horizontes[$f['meses']])) ?><?= $f['ocultar_vencidos'] ? '' : ' (y vencidos hace poco)' ?></span></span></div>
  <div class="kpi"><span class="kpi-ico verde"><?= icono('objetivo', 21) ?></span>
    <span class="kpi-txt"><small>Monto de esos contratos</small><strong><?= e(montoONada($datos['monto'])) ?></strong><span>lo que se pagó la vez anterior</span></span></div>
</section>

<section class="resultados" aria-labelledby="vencimientos-titulo">
<h2 id="vencimientos-titulo" class="sr">Contratos</h2>
<div class="lista-cab lista-filtros">
  <form class="herramientas" method="get" data-autoenvio>
    <label class="buscador"><?= icono('lupa', 16) ?><span class="sr">Buscar</span><input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Servicio u organismo"></label>
    <select name="meses" aria-label="Horizonte"><?php foreach ($horizontes as $k => $r): ?><option value="<?= $k ?>"<?= $k === $f['meses'] ? ' selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?></select>
    <?= selectorRegion($opciones['regiones'], $f['region']) ?>
    <?= selectorTipoComprador($opciones['tipos'], $f['tipo']) ?>
    <select name="cuentas" aria-label="Cuentas objetivo"><option value="">Todos los organismos</option><option value="objetivo"<?= $f['cuentas'] ? ' selected' : '' ?>>Solo mis cuentas objetivo</option></select>
    <select name="ocultar_vencidos" aria-label="Contratos ya vencidos"><option value="">Incluir vencidos hace poco</option><option value="1"<?= $f['ocultar_vencidos'] ? ' selected' : '' ?>>Ocultar ya vencidos</option></select>
    <button class="btn primario" type="submit">Aplicar</button>
  </form>
</div>
<div class="resultados-info"><span>Fin estimado = fecha de adjudicación + duración del contrato (es una proyección, no el término oficial). <?= $f['ocultar_vencidos'] ? 'Mostrando solo contratos aún vigentes.' : 'La lista incluye contratos vencidos hace poco, porque también implican una re-licitación próxima.' ?></span><?php if ($conFiltros): ?><a href="?">Limpiar filtros</a><?php endif; ?></div>

<?php if (!$datos['filas']): ?>
  <div class="vacio"><span class="vacio-icono"><?= icono('calendario', 28) ?></span>
    <h2><?= $conFiltros ? 'No hay contratos con estos filtros' : 'No hay contratos por vencer en este horizonte' ?></h2>
    <p>Prueba con un horizonte más largo. Solo cuentan los contratos que informan su duración (cerca de la mitad).</p></div>
<?php else: ?>
  <div class="lista">
  <?php foreach ($datos['filas'] as $v): $vencido = strtotime($v['fin']) < time(); ?>
    <article class="res vencimiento<?= $vencido ? ' vencido' : '' ?>">
      <div class="res-cuerpo">
        <div class="op-identidad"><span><?= e($v['codigo_externo']) ?></span><span>Contrato de <?= e(textoDuracion((float) $v['duracion_meses'])) ?></span><span>adjudicado <?= e(fechaCorta($v['fecha_adjudicacion'], false)) ?></span></div>
        <h3><a href="licitacion.php?codigo=<?= e(rawurlencode($v['codigo_externo'])) ?>"><?= e(tituloLegible($v['nombre'])) ?></a></h3>
        <div class="op-meta">
          <span><?= icono('edificio', 15) ?><?= enlaceComprador($v['organismo_codigo'], $v['organismo_nombre']) ?></span>
          <?php if ($v['region']): ?><span><?= icono('mapa', 15) ?><?= e(regionCorta($v['region'])) ?></span><?php endif; ?>
          <?php if ($v['ganador']): ?><span title="Es el último proveedor que ganó este contrato, según los datos públicos; su vigencia actual puede diferir de la fecha estimada."><?= icono('trofeo', 15) ?>Último adjudicatario: <?= enlaceCompetidor($v['ganador_id'] !== null ? (int) $v['ganador_id'] : null, $v['ganador']) ?></span><?php endif; ?>
        </div>
        <?php if ($v['posible_relicitacion']): ?><p class="res-nota"><?= icono('info', 13) ?>El organismo ya publicó otra licitación de tu rubro: <a href="licitacion.php?codigo=<?= e(rawurlencode($v['posible_relicitacion'])) ?>"><?= e($v['posible_relicitacion']) ?></a>. Revisa si es la renovación.</p><?php endif; ?>
      </div>
      <div class="res-lado">
        <span class="pill punto <?= $vencido ? 'rojo' : (strtotime($v['fin']) < strtotime('+3 months') ? 'ambar' : '') ?>"><?= e(ucfirst(textoFinContrato($v['fin']))) ?></span>
        <div class="monto"><?= e(montoONada($v['monto_adjudicado_clp'] !== null ? (float) $v['monto_adjudicado_clp'] : null)) ?><small>fin estimado <?= e(fechaCorta($v['fin'], false)) ?></small></div>
        <?php $estadoSenal = $enSeguimiento[$v['id']] ?? null;
        if ($estadoSenal === 'abierta' || $estadoSenal === 'convertida'): ?><a class="pill agua" href="<?= $estadoSenal === 'abierta' ? e('plan_cuenta.php?codigo=' . rawurlencode($v['organismo_codigo'])) : 'seguimiento.php' ?>"><?= icono('radar', 13) ?><?= $estadoSenal === 'abierta' ? 'Señal en seguimiento' : 'Ya es oportunidad' ?></a>
        <?php else: ?><?= formAccionCuenta('crear_senal', ['contrato' => $v['codigo_externo']], icono('radar', 14) . 'Seguir como señal', 'btn chico', 'La verás en el plan de la cuenta y te avisaremos cuando se publique la nueva licitación') ?><?php endif; ?>
      </div>
    </article>
  <?php endforeach; ?>
  </div>
  <?= paginacionSimple($pagina, $paginas, static fn (int $p): string => $url(['p' => $p])) ?>
<?php endif; ?>
</section>
<?php shellFin();
