<?php
/**
 * Pestañas de Tu mercado (panel/mercado.php): Resumen (antes Panorama del rubro), Dónde competir y Precios para ganar.
 * Cada función calcula lo suyo con el filtro común (región y tipo de comprador) y dibuja el cuerpo de la pestaña; la
 * cabecera, las pestañas y el filtro los pone mercado.php. Requiere inteligencia.php, vistas_mercado.php, cuentas.php,
 * vistas_cuentas.php, panorama.php y precios.php.
 */

/** Pestañas: clave => [rótulo de la pestaña, título (con <b>), descripción, ícono]. La primera es la de entrada. */
const PESTANAS_MERCADO = [
    'resumen' => ['Resumen', 'Panorama de <b>tu rubro</b>', 'Cuánto vale lo que vendes en el Estado, hacia dónde va, quién se lo lleva y cuándo se compra.', 'porcentaje'],
    'competir' => ['Dónde competir', 'Dónde competir <b>con ventaja</b>', 'Compradores donde casi nadie compite, licitaciones que quedaron desiertas y contratos de la competencia que vencen en tus cuentas: los negocios más fáciles de ganar de tu rubro.', 'trofeo'],
    'precios' => ['Precios para ganar', 'Precios <b>para ganar</b>', 'A qué precio se gana en tu rubro, medido como porcentaje del monto que publica el comprador, en licitaciones y en Compra Ágil.', 'dinero'],
];

/** Enlace a una pestaña (o a otra página del mercado) que conserva el filtro común. */
function urlMercado(string $ruta, array $f, array $extra = []): string
{
    $q = http_build_query(array_filter($extra + ['region' => $f['region'], 'tipo' => $f['tipo']], static fn ($v): bool => $v !== '' && $v !== null));
    return $ruta . ($q !== '' ? '?' . $q : '');
}

function pestanaResumen(int $cuenta, array $f): void
{
    $p = panoramaRubro($cuenta, $f);
    $cuota = $p['cuota'];
    $n = static fn (int $x): string => number_format($x, 0, ',', '.');
    $variacionLic = $p['lic_previo'] > 0 ? (int) round(100 * ($p['lic_12'] / $p['lic_previo'] - 1)) : null;

    // Años del gráfico: el primero y el último quedan incompletos dentro de la ventana de análisis.
    $anios = $p['por_anio'];
    $ultimoAnio = (int) date('Y');
    foreach ($anios as $i => $a) {
        if ($i === 0 && count($anios) > 1 || (int) $a['anio'] === $ultimoAnio) {
            $anios[$i]['anio'] = $a['anio'] . '*';
        }
    }

    // Cuándo se compra: meses sobre y bajo el promedio.
    $mesesNombre = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    $mesesCortos = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    $promedioMes = array_sum($p['por_mes']) / 12;
    $porMes = $p['por_mes'];
    arsort($porMes);
    $altos = array_slice(array_keys(array_filter($porMes, static fn (int $v): bool => $v >= $promedioMes * 1.1)), 0, 2);
    $bajo = array_key_last($porMes);
    $caidaBajo = $promedioMes > 0 ? (int) round(100 * (1 - $p['por_mes'][$bajo] / $promedioMes)) : 0;

    $totalRegiones = array_sum(array_map(static fn (array $r): float => (float) $r['monto'], $p['por_region']));
    $regiones = array_slice($p['por_region'], 0, 8);
    $maxRegion = $regiones ? (float) $regiones[0]['monto'] : 0;
    $totalTipos = array_sum(array_column($p['por_tipo'], 'monto'));
    $tipos = array_slice($p['por_tipo'], 0, 8);
    $maxTipo = $tipos ? (float) $tipos[0]['monto'] : 0;
    // El ranking completo vive en Competidores: aquí, los 5 primeros.
    $top = array_slice($cuota['top'], 0, 5);
    $maxCuota = $top ? $top[0]['monto'] : 0;
    $pct = static fn (float $v): string => number_format($v, $v < 10 ? 1 : 0, ',', '.') . ' %';
    ?>
<section class="kpis indicadores-seg" aria-label="Tu mercado en cifras">
  <div class="kpi kpi-destacado"><span class="kpi-ico verde"><?= icono('dinero', 21) ?></span>
    <span class="kpi-txt"><small>Adjudicado en 12 meses</small><strong><?= e(montoONada($p['monto_12'])) ?></strong><span><?= variacionHtml($p['variacion']) ?> frente a los 12 anteriores</span></span></div>
  <div class="kpi"><span class="kpi-ico agua"><?= icono('nota', 21) ?></span>
    <span class="kpi-txt"><small>Licitaciones en 12 meses</small><strong><?= $n($p['lic_12']) ?></strong><span><?= variacionHtml($variacionLic) ?> frente a los 12 anteriores</span></span></div>
  <a class="kpi" href="<?= e(urlMercado('compradores.php', $f)) ?>"><span class="kpi-ico violeta"><?= icono('edificio', 21) ?></span>
    <span class="kpi-txt"><small>Compradores</small><strong><?= $n($p['compradores']) ?></strong><span>organismos compran tu rubro</span></span></a>
  <a class="kpi" href="<?= e(urlMercado('competidores.php', $f)) ?>"><span class="kpi-ico ambar"><?= icono('usuarios', 21) ?></span>
    <span class="kpi-txt"><small>Oferentes por licitación</small><strong><?= $p['oferentes'] !== null ? number_format($p['oferentes'], 1, ',', '.') : '—' ?></strong><span><?= $n($cuota['ganadores']) ?> proveedores ganaron algo</span></span></a>
</section>

<div class="grilla2 panorama-grilla">
  <div>
    <section class="panel">
      <div class="panel-cab"><div><h2>Hacia dónde va</h2><p>Monto adjudicado en tu rubro por año. * Año incompleto dentro del período de <?= MESES_MERCADO ?> meses.</p></div></div>
      <?= graficoBarras(array_column($anios, 'monto', 'anio'), static fn ($v): string => montoCorto((float) $v), 'Monto adjudicado por año') ?>
    </section>

    <section class="panel">
      <div class="panel-cab"><div><h2>Cuándo se compra</h2><p>Licitaciones de tu rubro publicadas en cada mes del año (<?= MESES_MERCADO ?> meses).</p></div></div>
      <?= graficoBarras(array_combine($mesesCortos, array_values($p['por_mes'])), static fn ($v): string => (string) (int) $v, 'Licitaciones por mes del año') ?>
      <?php if (array_sum($p['por_mes']) > 0): ?>
        <p class="panorama-lectura"><?= icono('info', 16) ?><span>
          <?php if ($altos): ?><strong><?= e(ucfirst(implode(' y ', array_map(static fn (int $m): string => $mesesNombre[$m - 1], $altos)))) ?></strong> <?= count($altos) === 1 ? 'es el mes' : 'son los meses' ?> con más publicaciones. <?php endif; ?>
          <?php if ($caidaBajo >= 15): ?>En <strong><?= e($mesesNombre[$bajo - 1]) ?></strong> se publica un <?= $caidaBajo ?> % menos que en un mes promedio: buen momento para preparar las bases y visitar a tus cuentas.<?php endif; ?>
        </span></p>
      <?php endif; ?>
    </section>

    <section class="panel">
      <div class="panel-cab"><div><h2>Dónde está el dinero</h2><p>Monto adjudicado de tu rubro por región y por tipo de comprador.</p></div></div>
      <div class="panorama-reparto">
        <div>
          <h3>Por región</h3>
          <?php if (!$regiones): ?><p class="suave">Sin datos.</p><?php else: ?>
          <ol class="ranking panorama-ranking">
            <?php foreach ($regiones as $r): ?>
              <li><div><span><?= e(etiquetaRegion($r['region'])[0]) ?></span><small><?= $n((int) $r['n']) ?> licitaciones<?= $totalRegiones > 0 ? ' · ' . $pct(100 * (float) $r['monto'] / $totalRegiones) : '' ?></small></div>
                <?= barraRelativa((float) $r['monto'], $maxRegion, montoONada((float) $r['monto'])) ?></li>
            <?php endforeach; ?>
          </ol>
          <?php endif; ?>
        </div>
        <div>
          <h3>Por tipo de comprador</h3>
          <?php if (!$tipos): ?><p class="suave">Sin datos.</p><?php else: ?>
          <ol class="ranking panorama-ranking">
            <?php foreach ($tipos as $t): ?>
              <li><div><a href="compradores.php?tipo=<?= e(rawurlencode($t['tipo'])) ?>"><?= e(TIPOS_COMPRADOR[$t['tipo']]) ?></a><small><?= $n($t['compradores']) ?> <?= $t['compradores'] === 1 ? 'organismo' : 'organismos' ?><?= $totalTipos > 0 ? ' · ' . $pct(100 * $t['monto'] / $totalTipos) : '' ?></small></div>
                <?= barraRelativa($t['monto'], $maxTipo, montoONada($t['monto'])) ?></li>
            <?php endforeach; ?>
          </ol>
          <?php endif; ?>
        </div>
      </div>
    </section>
  </div>

  <aside>
    <section class="panel">
      <h2 class="comprador-titulo-icono"><span><?= icono('trofeo', 20) ?></span>Quién se lleva el rubro</h2>
      <p class="ayuda" style="margin-top:4px">Cuota de lo adjudicado en <?= MESES_MERCADO ?> meses (<?= e(montoONada($cuota['monto'])) ?>).</p>
      <?php if (!$top): ?><p class="suave" style="margin-top:10px">Sin adjudicaciones registradas.</p>
      <?php else: ?>
        <div class="panorama-concentracion">
          <div class="panorama-concentracion-barra" role="img" aria-label="Los 10 primeros se llevan el <?= $cuota['concentracion'] ?> %"><span style="width:<?= max(2, $cuota['concentracion']) ?>%"></span></div>
          <p><strong>Los 10 primeros se llevan el <?= $cuota['concentracion'] ?> %.</strong> <?= e(lecturaConcentracion($cuota['concentracion'])) ?></p>
        </div>
        <ol class="ranking comprador-ranking">
          <?php foreach ($top as $i => $c): ?>
            <li<?= $cuota['tu'] && $cuota['tu']['id'] === $c['id'] ? ' class="es-tu-empresa"' : '' ?>><span class="comprador-posicion" aria-hidden="true"><?= $i + 1 ?></span>
              <div class="comprador-proveedor"><?= enlaceCompetidor($c['id'], $c['nombre']) ?><small><?= $pct($c['pct']) ?> · <?= $n($c['ganadas']) ?> <?= $c['ganadas'] === 1 ? 'adjudicación' : 'adjudicaciones' ?> · <?= $n($c['compradores']) ?> <?= $c['compradores'] === 1 ? 'comprador' : 'compradores' ?></small></div>
              <?= barraRelativa($c['monto'], $maxCuota, montoONada($c['monto'])) ?></li>
          <?php endforeach; ?>
        </ol>
      <?php endif; ?>
      <div class="aviso panorama-tu <?= $cuota['tu'] && $cuota['tu']['monto'] > 0 ? 'ok' : '' ?>"><?= icono('cuenta', 18) ?><div>
        <?php if ($cuota['tu'] === null): ?>
          <strong>¿Y tu empresa?</strong> Agrega el RUT en tu <a href="perfil.php">perfil de empresa</a> para ver tu cuota y tu posición.
        <?php elseif ($cuota['tu']['monto'] <= 0): ?>
          <strong>Tu empresa:</strong> aún no registra adjudicaciones en tu rubro en estos <?= MESES_MERCADO ?> meses. Empieza por <a href="<?= e(urlMercado('mercado.php', $f, ['vista' => 'competir'])) ?>">dónde se compite menos</a>.
        <?php else: ?>
          <strong>Tu empresa:</strong> puesto <?= $n($cuota['tu']['posicion']) ?> de <?= $n($cuota['ganadores']) ?>, con el <?= $pct($cuota['tu']['pct']) ?> del rubro (<?= e(montoONada($cuota['tu']['monto'])) ?> en <?= $n($cuota['tu']['ganadas']) ?> <?= $cuota['tu']['ganadas'] === 1 ? 'adjudicación' : 'adjudicaciones' ?>).
        <?php endif; ?>
      </div></div>
      <a class="btn chico texto" href="<?= e(urlMercado('competidores.php', $f)) ?>">Ver los <?= $n($cuota['ganadores']) ?> competidores<?= icono('flecha', 15) ?></a>
    </section>
  </aside>
</div>
<?php
}

function pestanaDondeCompetir(int $cuenta, array $f): void
{
    $resumen = resumenCompetencia($cuenta, $f);
    $poca = compradoresPocaCompetencia($cuenta, $f);
    $desiertas = desiertasRecientes($cuenta, $f);
    $arrebatar = contratosParaArrebatar($cuenta);
    $niveles = nivelesPorOrganismo($cuenta);
    $n = static fn (int $x): string => number_format($x, 0, ',', '.');
    $maxMonto = $poca['filas'] ? max(array_column($poca['filas'], 'monto')) : 0;
    $verPoca = urlMercado('compradores.php', $f, ['vista' => 'poca']);
    $verArrebatar = 'vencimientos.php?cuentas=objetivo&meses=18';
    ?>
<section class="kpis indicadores-seg" aria-label="Competencia en tu rubro">
  <div class="kpi kpi-destacado"><span class="kpi-ico verde"><?= icono('usuarios', 21) ?></span>
    <span class="kpi-txt"><small>Con un solo oferente</small><strong><?= $resumen['pct_un_oferente'] !== null ? $resumen['pct_un_oferente'] . ' %' : '—' ?></strong><span><?= $n($resumen['un_oferente']) ?> de <?= $n($resumen['con_oferentes']) ?> licitaciones de tu rubro</span></span></div>
  <a class="kpi" href="<?= e($verPoca) ?>"><span class="kpi-ico agua"><?= icono('edificio', 21) ?></span>
    <span class="kpi-txt"><small>Compradores con poca competencia</small><strong><?= $n($poca['total']) ?></strong><span>hasta <?= number_format(MAX_OFERENTES_POCA_COMPETENCIA, 1, ',', '.') ?> oferentes o <?= PCT_UN_OFERENTE_POCA_COMPETENCIA ?> % con uno solo</span></span></a>
  <div class="kpi"><span class="kpi-ico ambar"><?= icono('historial', 21) ?></span>
    <span class="kpi-txt"><small>Desiertas sin volver</small><strong><?= $n($desiertas['pendientes']) ?></strong><span>de <?= $n($desiertas['total']) ?> desiertas o revocadas en 12 meses</span></span></div>
  <a class="kpi" href="<?= e($verArrebatar) ?>"><span class="kpi-ico violeta"><?= icono('objetivo', 21) ?></span>
    <span class="kpi-txt"><small>Contratos para arrebatar</small><strong><?= $n($arrebatar['total']) ?></strong><span>vencen en 18 meses en <?= $n($arrebatar['cuentas']) ?> <?= $arrebatar['cuentas'] === 1 ? 'cuenta objetivo' : 'cuentas objetivo' ?></span></span></a>
</section>

<section class="panel">
  <div class="panel-cab"><div><h2>Compradores con poca competencia</h2>
    <p>Los de mayor gasto en tu rubro donde se presentan pocos oferentes. Si un proveedor se lleva la mitad o más, es el incumbente a desplazar.</p></div>
    <?php if ($poca['total'] > 0): ?><a class="btn chico texto" href="<?= e($verPoca) ?>">Ver los <?= $n($poca['total']) ?> en Compradores<?= icono('flecha', 15) ?></a><?php endif; ?></div>
  <?php if (!$poca['filas']): ?>
    <p class="suave">No hay compradores con poca competencia<?= $f['region'] !== '' || $f['tipo'] !== '' ? ' con estos filtros' : ' en tu rubro' ?>.</p>
  <?php else: ?>
    <div class="tabla-env" role="region" aria-label="Compradores con poca competencia, desplaza para ver todas las columnas" tabindex="0"><table class="tabla-mercado">
      <caption class="sr">Compradores de tu rubro con poca competencia</caption>
      <thead><tr><th scope="col">Comprador</th><th scope="col">Gasto en tu rubro</th><th scope="col">Un solo oferente</th><th scope="col" class="ocultar-movil">Oferentes</th><th scope="col">Proveedor dominante</th></tr></thead>
      <tbody>
      <?php foreach ($poca['filas'] as $c): ?>
        <tr<?= isset($niveles[$c['codigo']]) ? ' class="fila-objetivo"' : '' ?>>
          <td><div class="comprador-fila-identidad"><?= emblemaComprador((string) $c['codigo'], $c['nombre']) ?><div>
            <?php if (isset($niveles[$c['codigo']])): ?><div class="cuenta-fila"><?= pillNivel($niveles[$c['codigo']]) ?><?= enlaceComprador($c['codigo'], $c['nombre']) ?></div><?php else: ?><?= enlaceComprador($c['codigo'], $c['nombre']) ?><?php endif; ?>
            <small><?= e(TIPOS_COMPRADOR[$c['tipo']]) ?><?= $c['abiertas'] ? ' · ' : '' ?></small><?php if ($c['abiertas']): ?><span class="pill verde"><?= icono('radar', 13) ?><?= $c['abiertas'] ?> <?= $c['abiertas'] === 1 ? 'abierta' : 'abiertas' ?></span><?php endif; ?></div></div></td>
          <td class="col-barra"><?= barraRelativa($c['monto'], $maxMonto, montoONada($c['monto'])) ?></td>
          <td class="numero"><strong><?= $c['pct_un_oferente'] ?> %</strong><small><?= $n($c['un_oferente']) ?> de <?= $n($c['licitaciones']) ?></small></td>
          <td class="numero ocultar-movil"><?= $c['oferentes'] !== null ? number_format($c['oferentes'], 1, ',', '.') : '—' ?></td>
          <td><?php if ($c['dominante']): ?><?= enlaceCompetidor($c['dominante']['id'], $c['dominante']['nombre']) ?><small>se lleva el <?= $c['dominante']['pct'] ?> %</small>
            <?php else: ?><span class="tenue">Ninguno: está repartido</span><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>

<div class="grilla2 panorama-grilla">
  <section class="panel">
    <div class="panel-cab"><div><h2>Desiertas que pueden volver</h2>
      <p>Licitaciones de tu rubro desiertas o revocadas en los últimos 12 meses. La necesidad sigue: prepárate antes de que se vuelvan a publicar.</p></div></div>
    <?php if (!$desiertas['filas']): ?><p class="suave">No hubo licitaciones desiertas o revocadas en tu rubro en los últimos 12 meses.</p>
    <?php else: ?>
      <ul class="proximos-avisos">
        <?php foreach ($desiertas['filas'] as $d): ?>
          <li><span class="proximo-cuando"><?= e(str_starts_with((string) $d['estado'], 'Desierta') ? 'Desierta' : ($d['estado'] ?? 'Desierta')) ?> · publicada el <?= e(fechaCorta($d['fecha_publicacion'], false)) ?></span>
            <a href="licitacion.php?codigo=<?= e(rawurlencode($d['codigo_externo'])) ?>"><?= e(mb_strimwidth(tituloLegible($d['nombre']), 0, 90, '…')) ?></a>
            <small><?= enlaceComprador($d['organismo_codigo'], $d['organismo_nombre']) ?><?= $d['monto_estimado'] ? ' · estimado ' . e(montoONada((float) $d['monto_estimado'])) : '' ?></small>
            <?php if ($d['republicada']): ?>
              <small class="panorama-estado <?= $d['republicada']['activa'] ? 'abierta' : '' ?>"><?= icono($d['republicada']['activa'] ? 'radar' : 'ok', 13) ?>Volvió a publicarse: <a href="licitacion.php?codigo=<?= e(rawurlencode($d['republicada']['codigo'])) ?>"><?= e($d['republicada']['codigo']) ?></a><?= $d['republicada']['activa'] ? ' (abierta ahora)' : '' ?></small>
            <?php else: ?>
              <small class="panorama-estado pendiente"><?= icono('reloj', 13) ?>Aún no vuelve a publicarse</small>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php if ($desiertas['total'] > count($desiertas['filas'])): ?><p class="ayuda">Se muestran <?= count($desiertas['filas']) ?> de <?= $n($desiertas['total']) ?>: primero las que aún no vuelven.</p><?php endif; ?>
    <?php endif; ?>
  </section>

  <section class="panel">
    <div class="panel-cab"><div><h2>Contratos para arrebatar</h2>
      <p>Contratos de tu rubro que ganó otro proveedor en tus cuentas objetivo y que terminan en los próximos 18 meses.</p></div></div>
    <?php if (!$arrebatar['cuentas']): ?>
      <p class="suave">Aún no tienes cuentas objetivo. Elige los compradores que quieres ganar y aquí verás los contratos de la competencia que vencen en ellos.</p>
      <a class="btn chico" href="cuentas_objetivo.php"><?= icono('objetivo', 15) ?>Elegir cuentas objetivo</a>
    <?php elseif (!$arrebatar['filas']): ?>
      <p class="suave">Ningún contrato de la competencia vence pronto en tus <?= $n($arrebatar['cuentas']) ?> cuentas objetivo.</p>
    <?php else: ?>
      <ul class="proximos-avisos">
        <?php foreach ($arrebatar['filas'] as $c): ?>
          <li><?php $fin = textoFinContrato((string) $c['fin']); ?><span class="proximo-cuando"><?= e(str_starts_with($fin, 'en ') ? 'Termina ' . $fin : ucfirst($fin)) ?></span>
            <a href="licitacion.php?codigo=<?= e(rawurlencode($c['codigo_externo'])) ?>"><?= e(mb_strimwidth(tituloLegible($c['nombre']), 0, 90, '…')) ?></a>
            <small><?= enlaceComprador($c['organismo_codigo'], $c['organismo_nombre']) ?> · <?= e(montoONada($c['monto_adjudicado_clp'] !== null ? (float) $c['monto_adjudicado_clp'] : null)) ?></small>
            <small>Lo tiene <?= enlaceCompetidor($c['ganador_id'] !== null ? (int) $c['ganador_id'] : null, $c['ganador'] ?? 's/i') ?><?= (int) $c['numero_oferentes'] === 1 ? ' · <strong>lo ganó sin competencia</strong>' : '' ?></small>
            <?php if ($c['posible_relicitacion']): ?><small class="panorama-estado abierta"><?= icono('radar', 13) ?>Posible re-licitación: <a href="licitacion.php?codigo=<?= e(rawurlencode($c['posible_relicitacion'])) ?>"><?= e($c['posible_relicitacion']) ?></a></small><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
      <p class="ayuda"><?= $arrebatar['total'] > count($arrebatar['filas']) ? 'Se muestran ' . count($arrebatar['filas']) . ' de ' . $n($arrebatar['total']) . '. ' : '' ?><a href="<?= e($verArrebatar) ?>">Ver en Contratos por vencer</a></p>
    <?php endif; ?>
  </section>
</div>
<?php
}

function pestanaPrecios(int $cuenta, array $f): void
{
    $precios = preciosRubro($cuenta, $f);
    $lic = $precios['licitaciones'];
    $ca = $precios['compra_agil'];
    $n = static fn (int $x): string => number_format($x, 0, ',', '.');
    $rango = static fn (array $r): string => $r['n'] ? 'rango típico ' . pctPrecio($r['p25']) . ' a ' . pctPrecio($r['p75']) : 'sin casos suficientes';
    $modalidades = ['licitaciones' => ['Licitación', 'monto estimado', 'oferentes', $lic], 'compra_agil' => ['Compra Ágil', 'monto disponible', 'cotizaciones', $ca]];
    $datosSimulador = array_map(static fn (array $r): array => ['proporciones' => $r['proporciones'], 'p25' => $r['p25'], 'mediana' => $r['mediana'], 'p75' => $r['p75'],
        'pct_mas_barato' => $r['pct_mas_barato']], ['licitaciones' => $lic, 'compra_agil' => $ca]);
    ?>
<section class="kpis indicadores-seg" aria-label="Precios ganadores">
  <div class="kpi kpi-destacado"><span class="kpi-ico verde"><?= icono('dinero', 21) ?></span>
    <span class="kpi-txt"><small>Licitación: el ganador ofertó</small><strong><?= pctPrecio($lic['mediana']) ?></strong><span>del estimado (mediana) · <?= e($rango($lic)) ?></span></span></div>
  <div class="kpi"><span class="kpi-ico agua"><?= icono('porcentaje', 21) ?></span>
    <span class="kpi-txt"><small>Licitación: ganó la más barata</small><strong><?= $lic['pct_mas_barato'] !== null ? $lic['pct_mas_barato'] . ' %' : '—' ?></strong><span>de <?= $n($lic['medibles']) ?> licitaciones comparables</span></span></div>
  <div class="kpi"><span class="kpi-ico violeta"><?= icono('rayo', 21) ?></span>
    <span class="kpi-txt"><small>Compra Ágil: la ganadora cotizó</small><strong><?= pctPrecio($ca['mediana']) ?></strong><span>del disponible (mediana) · <?= e($rango($ca)) ?></span></span></div>
  <div class="kpi"><span class="kpi-ico ambar"><?= icono('porcentaje', 21) ?></span>
    <span class="kpi-txt"><small>Compra Ágil: ganó la más barata</small><strong><?= $ca['pct_mas_barato'] !== null ? $ca['pct_mas_barato'] . ' %' : '—' ?></strong><span>de <?= $n($ca['medibles']) ?> con más de una cotización</span></span></div>
</section>

<section class="panel simulador-precio" data-simulador-precio aria-labelledby="simulador-titulo">
  <script type="application/json" id="datos-precios"><?= json_encode($datosSimulador, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
  <div class="panel-cab"><div><h2 id="simulador-titulo">Simula tu oferta</h2>
    <p>Ingresa el monto que publicó el comprador y el precio que piensas ofertar: te mostramos dónde queda frente a los precios que ganaron en tu rubro.</p></div></div>
  <div class="simulador-campos">
    <fieldset class="simulador-modalidad"><legend class="sr">Modalidad</legend>
      <?php foreach ($modalidades as $clave => [$rotulo]): ?>
        <label><input type="radio" name="modalidad" value="<?= e($clave) ?>"<?= $clave === 'licitaciones' ? ' checked' : '' ?>><span><?= e($rotulo) ?></span></label>
      <?php endforeach; ?>
    </fieldset>
    <label class="filtro-campo"><span data-rotulo-monto>Monto estimado</span><input type="text" inputmode="numeric" name="monto" placeholder="$ 10.000.000" autocomplete="off"></label>
    <label class="filtro-campo"><span>Tu oferta</span><input type="text" inputmode="numeric" name="oferta" placeholder="$ 8.500.000" autocomplete="off"></label>
  </div>
  <div class="simulador-escala" aria-hidden="true">
    <div class="simulador-pista"><span class="simulador-banda" data-banda></span><span class="simulador-mediana" data-mediana></span><span class="simulador-marca" data-marca hidden></span></div>
    <div class="simulador-ejes"><span>30 %</span><span>60 %</span><span>90 %</span><span>120 %</span><span>150 %</span></div>
  </div>
  <p class="simulador-resultado" data-resultado aria-live="polite">En licitación, el precio ganador suele estar entre el <?= pctPrecio($lic['p25']) ?> y el <?= pctPrecio($lic['p75']) ?> del monto estimado.</p>
  <p class="ayuda">Es una referencia, no la probabilidad de ganar: en las licitaciones también pesa la evaluación técnica, y la oferta más barata ganó solo el <?= $lic['pct_mas_barato'] ?? '—' ?> % de las veces.</p>
</section>

<div class="grilla2 panorama-grilla">
  <div>
    <section class="panel">
      <div class="panel-cab"><div><h2>Más competencia, precio más bajo</h2><p>Precio ganador (mediana, % del monto publicado) según cuántos compitieron.</p></div></div>
      <div class="tabla-env" role="region" aria-label="Precio ganador según competencia" tabindex="0"><table class="tabla-mercado tabla-precios">
        <caption class="sr">Precio ganador según el número de oferentes o cotizaciones</caption>
        <thead><tr><th scope="col">Competidores</th><th scope="col">Licitación</th><th scope="col">Compra Ágil</th></tr></thead>
        <tbody>
        <?php foreach (TRAMOS_COMPETENCIA as [, , $rotulo]): $tl = $lic['tramos'][$rotulo]; $tc = $ca['tramos'][$rotulo]; ?>
          <tr><th scope="row"><?= e($rotulo) ?></th>
            <?php foreach ([$tl, $tc] as $t): ?>
              <td class="numero"><strong><?= pctPrecio($t['mediana']) ?></strong><small><?= $n($t['n']) ?> casos<?= $t['pct_mas_barato'] !== null ? ' · la más barata ganó el ' . $t['pct_mas_barato'] . ' %' : '' ?></small></td>
            <?php endforeach; ?></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php $baja = $lic['tramos']['1']['mediana'] !== null && $lic['tramos']['7 o más']['mediana'] !== null ? (int) round(100 * ($lic['tramos']['1']['mediana'] - $lic['tramos']['7 o más']['mediana'])) : null; ?>
      <?php if ($baja !== null && $baja > 0): ?>
        <p class="panorama-lectura"><?= icono('info', 16) ?><span>En licitación, con un solo oferente el ganador cobra el <strong><?= pctPrecio($lic['tramos']['1']['mediana']) ?></strong> del estimado; con 7 o más, el <strong><?= pctPrecio($lic['tramos']['7 o más']['mediana']) ?></strong>. Donde compiten pocos (mira <a href="<?= e(urlMercado('mercado.php', $f, ['vista' => 'competir'])) ?>">Dónde competir</a>) hay más margen.</span></p>
      <?php endif; ?>
    </section>

    <section class="panel">
      <div class="panel-cab"><div><h2>Cómo se reparten los precios ganadores</h2><p>Casos por tramo de precio, en % del monto publicado (cada barra va de ese valor a 10 puntos más).</p></div></div>
      <div class="panorama-reparto">
        <?php foreach ($modalidades as [$rotulo, , , $r]): ?>
          <div><h3><?= e($rotulo) ?></h3>
            <?= graficoBarras($r['histograma'], static fn ($v): string => (string) (int) $v, 'Precios ganadores de ' . $rotulo . ' por tramo') ?></div>
        <?php endforeach; ?>
      </div>
      <p class="ayuda">Se dejan fuera los precios bajo el 30 % o sobre el 150 % del monto publicado: casi siempre son precios unitarios o errores de digitación.</p>
    </section>
  </div>

  <aside>
    <section class="panel">
      <h2 class="comprador-titulo-icono"><span><?= icono('edificio', 20) ?></span>Por tipo de comprador</h2>
      <p class="ayuda" style="margin-top:4px">Precio ganador en licitación (mediana, escala de 60 % a 100 % del estimado). Desde el que más descuenta.</p>
      <?php if (!$lic['por_tipo']): ?><p class="suave" style="margin-top:10px">Sin casos suficientes.</p>
      <?php else: ?>
        <ol class="ranking panorama-ranking">
          <?php foreach ($lic['por_tipo'] as $tipo => $t): ?>
            <li><div><a href="compradores.php?tipo=<?= e(rawurlencode($tipo)) ?>"><?= e(TIPOS_COMPRADOR[$tipo]) ?></a><small><?= $n($t['n']) ?> casos<?= $t['pct_mas_barato'] !== null ? ' · la más barata ganó el ' . $t['pct_mas_barato'] . ' %' : '' ?></small></div>
              <?= barraRelativa(max(0.0, (float) $t['mediana'] - 0.6), 0.4, pctPrecio($t['mediana'])) ?></li>
          <?php endforeach; ?>
        </ol>
      <?php endif; ?>
    </section>

    <section class="panel">
      <h2>Cómo leer esto</h2>
      <ul class="lista-ayuda">
        <li>Sale de las ofertas de <strong><?= $n($lic['n']) ?> licitaciones</strong> y las cotizaciones de <strong><?= $n($ca['n']) ?> Compras Ágiles</strong> de tu rubro de los últimos <?= MESES_MERCADO ?> meses.</li>
        <li>En <strong>Compra Ágil</strong> manda el precio: la cotización más baja ganó el <?= $ca['pct_mas_barato'] ?? '—' ?> % de las veces.</li>
        <li>En <strong>licitación</strong> no basta: la más barata ganó el <?= $lic['pct_mas_barato'] ?? '—' ?> % de las veces<?= $lic['margen_mediano'] !== null && $lic['margen_mediano'] < 0 ? ', y el ganador fue en mediana un ' . pctPrecio(-$lic['margen_mediano']) . ' más caro que la mejor oferta que perdió' : '' ?>. La propuesta técnica, la experiencia y los plazos pesan.</li>
        <li>Para el precio de una licitación puntual, revisa los <strong>precios de referencia</strong> en su ficha: compara con licitaciones parecidas.</li>
      </ul>
    </section>
  </aside>
</div>
<?php
}
