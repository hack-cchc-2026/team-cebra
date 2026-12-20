<?php
/** Vista del comprador compartida por el panel y la galería; solo presenta los datos recibidos. */
function vistaComprador(array $c, ?array $objetivo, ?int $nivelSugerido, array $silencio, array $compras, ?array $perfilEval = null): void
{
$codigo = $c['codigo'];
$r = $c['rubro'];
$n = static fn (int $x): string => number_format($x, 0, ',', '.');
$mesesCortos = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
$totalProveedores = array_sum(array_map(static fn ($p): float => (float) $p['monto'], $c['proveedores']));
$maxProveedor = $c['proveedores'] ? max(array_map(static fn ($p): float => (float) $p['monto'], $c['proveedores'])) : 0;
$tasaDesierta = $r && $r['licitaciones'] ? (int) round(100 * $r['desiertas'] / $r['licitaciones']) : null;
$esObjetivo = $objetivo !== null && $objetivo['activa'];
?>
<div class="comprador-perfil">
<a class="volver" href="compradores.php"><?= icono('atras', 16) ?>Compradores</a>
<section class="ficha-cab comprador-cab" aria-labelledby="comprador-nombre">
  <div class="comprador-identidad">
    <?= emblemaComprador((string) $codigo, $c['nombre'], true) ?>
    <div class="comprador-datos">
    <div class="op-identidad"><span>Código <?= e($c['codigo']) ?></span><span><?= e(TIPOS_COMPRADOR[$c['tipo']]) ?></span></div>
    <h1 id="comprador-nombre"><?= e(nombrePropio($c['nombre'])) ?></h1>
    <div class="op-meta">
      <span><?= icono('pendiente', 15) ?><?= $n($c['licitaciones_total']) ?> licitaciones en <?= MESES_MERCADO ?> meses (todos los rubros)</span>
      <?php if ($c['reclamos'] !== null): ?><span title="Reclamos de proveedores registrados en ChileCompra para este organismo"><?= icono('info', 15) ?><?= $n($c['reclamos']) ?> reclamos en ChileCompra</span><?php endif; ?>
    </div>
    <?php if ($c['unidades']): ?>
      <div class="chips comprador-unidades" aria-label="Unidades de compra"><?php foreach ($c['unidades'] as $un): ?><span class="chip debil" title="<?= $n((int) $un['n']) ?> licitaciones"><?= e(nombrePropio($un['unidad_nombre'] ?? 's/i')) ?><?= $un['region'] ? ' · ' . e(regionCorta($un['region'])) : '' ?></span><?php endforeach; ?></div>
    <?php endif; ?>
    </div>
  </div>
  <div class="ficha-acciones">
    <?php if ($esObjetivo): ?>
      <?= pillNivel($objetivo['nivel']) ?><a class="btn primario" href="plan_cuenta.php?codigo=<?= e(rawurlencode($codigo)) ?>"><?= icono('objetivo', 17) ?>Expediente de la cuenta</a>
    <?php else: ?>
      <form method="post" action="cuentas_accion.php" class="form-en-linea agregar-cuenta"><?= campoCsrf() ?>
        <input type="hidden" name="accion" value="guardar_cuenta"><input type="hidden" name="volver" value="<?= e(volverAqui()) ?>">
        <input type="hidden" name="codigo" value="<?= e($codigo) ?>"><input type="hidden" name="ir_al_plan" value="1">
        <input type="hidden" name="nivel" value="<?= (int) ($nivelSugerido ?? 2) ?>">
        <button class="btn primario" type="submit"><?= icono('objetivo', 17) ?>Trabajar como cuenta objetivo</button></form>
    <?php endif; ?>
  </div>
</section>

<?= avisoSilencio($silencio) ?>

<section class="kpis indicadores-seg comprador-kpis" aria-label="En tu rubro">
  <div class="kpi kpi-destacado"><span class="kpi-ico verde"><?= icono('dinero', 21) ?></span>
    <span class="kpi-txt"><small>Gasto en tu rubro</small><strong><?= e(montoONada($r['monto'] ?? null)) ?></strong><span>adjudicado en <?= MESES_MERCADO ?> meses</span></span></div>
  <div class="kpi"><span class="kpi-ico agua"><?= icono('nota', 21) ?></span>
    <span class="kpi-txt"><small>Licitaciones de tu rubro</small><strong><?= $n($r['licitaciones'] ?? 0) ?></strong><span><?= $n($r['adjudicadas'] ?? 0) ?> adjudicadas</span></span></div>
  <div class="kpi"><span class="kpi-ico violeta"><?= icono('usuarios', 21) ?></span>
    <span class="kpi-txt"><small>Oferentes promedio</small><strong><?= isset($r['oferentes']) && $r['oferentes'] !== null ? number_format($r['oferentes'], 1, ',', '.') : '—' ?></strong><span>por licitación</span></span></div>
  <div class="kpi"><span class="kpi-ico ambar"><?= icono('porcentaje', 21) ?></span>
    <span class="kpi-txt"><small>Desiertas o revocadas</small><strong><?= $tasaDesierta !== null ? $tasaDesierta . '%' : '—' ?></strong><span>de sus licitaciones del rubro</span></span></div>
</section>

<?php if ($c['tu_historial'] !== null): $h = $c['tu_historial']; ?>
  <div class="aviso <?= $h['ofertas'] ? 'ok' : '' ?> relacion"><?= icono('cuenta', 18) ?><div>
    <strong>Tu relación con este comprador:</strong>
    <?= $h['ofertas'] ? $n($h['ofertas']) . ' ' . ($h['ofertas'] === 1 ? 'oferta' : 'ofertas') . ', ' . $n($h['ganadas']) . ' ' . ($h['ganadas'] === 1 ? 'adjudicada' : 'adjudicadas')
        . ($h['monto'] ? ' por ' . montoCorto($h['monto']) : '') . ' · la última, ' . fechaCorta($h['ultima'], false) . '.' : 'aún no le has ofertado (según los datos públicos de los últimos ' . MESES_MERCADO . ' meses).' ?>
  </div></div>
<?php endif; ?>

<div class="grilla2 comprador-grilla">
  <div>
    <section class="panel">
      <div class="panel-cab"><div><h2>Gasto en tu rubro por año</h2><p>Monto adjudicado y número de licitaciones.</p></div></div>
      <?php if ($c['por_anio']): ?>
        <?= graficoGastoComprador($c['por_anio']) ?>
      <?php else: ?><p class="suave">Sin licitaciones de tu rubro en el período.</p><?php endif; ?>
    </section>

    <section class="panel">
      <div class="panel-cab"><div><h2>Cuándo compra</h2><p>Licitaciones de tu rubro publicadas en cada mes (<?= MESES_MERCADO ?> meses). Prepárate antes de su temporada.</p></div></div>
      <?= graficoBarras(array_combine($mesesCortos, array_values($c['por_mes'])), static fn ($v): string => (string) (int) $v, 'Licitaciones por mes del año') ?>
    </section>

    <section class="panel">
      <div class="panel-cab"><div><h2>Licitaciones recientes de tu rubro</h2><p>Últimas <?= count($c['recientes']) ?> licitaciones registradas en el período.</p></div></div>
      <?php if (!$c['recientes']): ?><p class="suave">Sin licitaciones de tu rubro en el período.</p>
      <?php else: ?>
        <div class="tabla-env comprador-tabla" role="region" aria-label="Licitaciones recientes, desplaza para ver todas las columnas" tabindex="0"><table class="tabla-mercado">
          <caption class="sr">Licitaciones recientes de este comprador en tu rubro</caption>
          <thead><tr><th scope="col">Licitación</th><th scope="col">Resultado</th><th scope="col">Monto</th><th scope="col">Oferentes</th><th scope="col">Fecha</th></tr></thead>
          <tbody>
          <?php foreach ($c['recientes'] as $l): ?>
            <tr>
              <td><a class="enlace-fila" href="licitacion.php?codigo=<?= e(rawurlencode($l['codigo_externo'])) ?>"><?= e(mb_strimwidth(tituloLegible($l['nombre']), 0, 90, '…')) ?></a>
                <small><?= e($l['codigo_externo']) ?></small></td>
              <td><?php if ($l['activa']): ?><span class="pill verde">Abierta</span>
                <?php elseif (in_array((int) $l['codigo_estado'], ESTADOS_ADJUDICADA, true)): ?><span class="pill verde">Adjudicada</span>
                <?php else: ?><span class="pill<?= in_array((int) $l['codigo_estado'], ESTADOS_DESIERTA_REVOCADA, true) ? ' ambar' : '' ?>"><?= e($l['estado'] ?? 's/i') ?></span><?php endif; ?></td>
              <td><?php if (in_array((int) $l['codigo_estado'], ESTADOS_ADJUDICADA, true)): ?>
                <strong class="numero comprador-monto"><?= e(montoONada($l['monto_adjudicado_clp'] !== null ? (float) $l['monto_adjudicado_clp'] : null)) ?></strong>
                <?php if ($l['ganador']): ?><small class="comprador-ganador" title="<?= e(nombrePropio($l['ganador'])) ?>"><?= e(nombrePropio($l['ganador'])) ?></small><?php endif; ?>
                <?php else: ?><span class="tenue">—</span><?php endif; ?></td>
              <td class="numero"><?= $l['numero_oferentes'] !== null ? (int) $l['numero_oferentes'] : '—' ?></td>
              <td class="comprador-fecha"><?= e(fechaCorta($l['fecha_publicacion'], false)) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    </section>
  </div>

  <aside>
    <?= $perfilEval !== null ? panelPerfilEvaluacion($perfilEval) : '' ?>
    <?php if ($c['abiertas']): ?>
    <section class="panel">
      <h2>Abiertas ahora</h2>
      <ul class="proximos-avisos">
        <?php foreach ($c['abiertas'] as $a): ?><li><span class="proximo-cuando"><?= (int) $a['score'] ?> pts de afinidad</span>
          <a href="licitacion.php?codigo=<?= e(rawurlencode($a['codigo_externo'])) ?>"><?= e(mb_strimwidth(tituloLegible($a['nombre']), 0, 80, '…')) ?></a><small><?= e(textoCierre($a['fecha_cierre'])) ?></small></li><?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>

    <?php if ($compras): ?>
    <section class="panel">
      <h2>Compras Ágiles abiertas</h2>
      <p class="ayuda" style="margin-top:4px">Pedidos de cotización de hasta 100 UTM que calzan con tu perfil. Cierran en uno o dos días.</p>
      <ul class="proximos-avisos">
        <?php foreach ($compras as $ca): ?><li><span class="proximo-cuando"><?= (int) $ca['score'] ?> pts de afinidad<?= $ca['decision'] ? ' · ' . e(DECISIONES_CA[$ca['decision']] ?? '') : '' ?></span>
          <a href="compra_agil_ficha.php?codigo=<?= e(rawurlencode($ca['codigo'])) ?>"><?= e(mb_strimwidth(tituloLegible($ca['nombre']), 0, 80, '…')) ?></a><small><?= e(textoCierre($ca['fecha_cierre'])) ?></small></li><?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>

    <section class="panel">
      <h2 class="comprador-titulo-icono"><span><?= icono('usuarios', 20) ?></span>Quién le vende</h2>
      <p class="ayuda" style="margin-top:4px">Hasta 10 proveedores de tu rubro, por monto adjudicado.</p>
      <?php if (!$c['proveedores']): ?><p class="suave" style="margin-top:10px">Sin ofertas registradas.</p>
      <?php else: ?>
        <ol class="ranking comprador-ranking">
          <?php foreach ($c['proveedores'] as $posicion => $p): ?>
            <li><span class="comprador-posicion" aria-hidden="true"><?= $posicion + 1 ?></span><div class="comprador-proveedor"><?= enlaceCompetidor((int) $p['id'], $p['nombre']) ?><small><?= (int) $p['ganadas'] ?> de <?= (int) $p['ofertas'] ?> ganadas<?= $totalProveedores > 0 && $p['monto'] > 0 ? ' · ' . round(100 * $p['monto'] / $totalProveedores) . ' % del monto listado' : '' ?></small></div>
              <?= barraRelativa((float) $p['monto'], $maxProveedor, montoONada((float) $p['monto'])) ?></li>
          <?php endforeach; ?>
        </ol>
      <?php endif; ?>
    </section>

    <section class="panel">
      <h2 class="comprador-titulo-icono"><span><?= icono('reloj', 20) ?></span>Contratos por vencer</h2>
      <p class="ayuda" style="margin-top:4px">Fin estimado: adjudicación + duración del contrato.</p>
      <?php if (!$c['por_vencer']): ?><p class="suave" style="margin-top:10px">Ninguno en los próximos 18 meses.</p>
      <?php else: ?>
        <ul class="proximos-avisos">
          <?php foreach ($c['por_vencer'] as $v): ?><li><span class="proximo-cuando<?= strtotime($v['fin']) < time() ? ' ya' : '' ?>"><?= e(ucfirst(textoFinContrato($v['fin']))) ?> · <?= e(fechaCorta($v['fin'], false)) ?></span>
            <a href="licitacion.php?codigo=<?= e(rawurlencode($v['codigo_externo'])) ?>"><?= e(mb_strimwidth(tituloLegible($v['nombre']), 0, 80, '…')) ?></a>
            <small><?= e(montoONada($v['monto_adjudicado_clp'] !== null ? (float) $v['monto_adjudicado_clp'] : null)) ?> · <?= e(textoDuracion((float) $v['duracion_meses'])) ?><?= $v['ganador'] ? ' · hoy: ' . e(nombrePropio($v['ganador'])) : '' ?></small></li><?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>

    <section class="panel consejo-probidad">
      <h2><?= icono('escudo', 20) ?>Cómo acercarte</h2>
      <p>Sin licitación abierta puedes responder sus <strong>consultas al mercado</strong>, pedir una <strong>audiencia por Ley del Lobby</strong> (queda registrada) o compartir contenido útil. Con una licitación abierta, solo por el foro de preguntas: la ley prohíbe el contacto con la comisión evaluadora.</p>
    </section>
  </aside>
</div>

</div>
<?php
}
