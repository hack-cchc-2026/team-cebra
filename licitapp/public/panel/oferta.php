<?php
/**
 * Carpeta de oferta de una licitación (?codigo=): lo que se saca de las bases y se va completando para ofertar.
 * Resumen y recomendación, monto y garantía; requisitos (con estado, si son excluyentes y de dónde salen), criterios de
 * evaluación (ponderación y autoevaluación: puntaje estimado), fechas clave y riesgos; documentos, tareas y bitácora
 * (con deshacer). La completa el equipo o el agente (Claude, con /preparar_oferta y las bases adjuntas).
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require __DIR__ . '/../../config/vistas_mercado.php';
require __DIR__ . '/../../config/vistas_cuentas.php';
require_once __DIR__ . '/../../config/ofertas.php';
require_once __DIR__ . '/../../config/vistas_tareas.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$codigo = is_string($_GET['codigo'] ?? null) ? mb_substr(trim($_GET['codigo']), 0, 40) : '';
try {
    $l = licitacionDeOferta($cuenta, $codigo);
} catch (InvalidArgumentException) {
    http_response_code(404);
    shellInicio('seguimiento', 'Licitación no encontrada', $u); ?>
    <a class="volver" href="seguimiento.php"><?= icono('atras', 16) ?>Seguimiento</a>
    <div class="vacio"><span class="vacio-icono"><?= icono('nota', 28) ?></span><h2>No encontramos esa licitación</h2>
      <p>Revisa el código o búscala en <a href="buscar.php">Buscar</a>.</p></div>
    <?php shellFin();
    exit;
}
$oferta = ofertaDe($cuenta, $l['id']);
$items = itemsOferta($cuenta, $l['id']);
$porClase = array_fill_keys(array_keys(CLASES_ITEM_OFERTA), []);
foreach ($items as $i) {
    $porClase[$i['clase']][] = $i;
}
$resumen = resumenOferta($items);
// Carga y validación documental (journey, paso 13): por requisito, su documento y validación (vigencia respecto del
// cierre, coherencia con lo declarado y cobertura del requisito). Se recalcula al abrir y guarda los resultados que
// cambian (append-only). Alimenta la viabilidad (eje documental) y la auditoría de inadmisibilidad.
require_once __DIR__ . '/../../config/documentos_oferta.php';
$estadoDocs = null;
$validacionPorDoc = [];
$situacionPorItem = [];
try {
    $estadoDocs = estadoDocumentalCarpeta($cuenta, $l['id'], true, autorPanel($u));
    foreach ($estadoDocs['requisitos'] as $rq) {
        $situacionPorItem[$rq['item_id']] = $rq;
        if ($rq['documento'] && $rq['validacion']) {
            $validacionPorDoc[$rq['documento']['id']][] = $rq['validacion'] + ['requisito' => $rq['titulo'], 'item_id' => $rq['item_id']];
        }
    }
    foreach ($estadoDocs['documentos_sueltos'] as $sd) {
        if ($sd['validacion']) {
            $validacionPorDoc[$sd['documento']['id']][] = $sd['validacion'] + ['requisito' => null, 'item_id' => null];
        }
    }
} catch (Throwable) {
    $estadoDocs = null;
}
$claseSituacion = ['cubierto' => 'verde', 'por_vencer' => 'ambar', 'listo_sin_documento' => '', 'no_aplica' => '', 'revisar' => 'ambar',
    'vencido' => 'rojo', 'no_cubre' => 'rojo', 'sin_documento' => ''];
$claseValidacion = ['valido' => 'verde', 'por_vencer' => 'ambar', 'revisar' => 'ambar', 'vencido' => 'rojo', 'no_cubre' => 'rojo'];
// Viabilidad en 4 ejes (journey, paso 9): diagnóstico determinista Go/No-Go, recalculado y persistido al abrir la
// carpeta (con trazabilidad en oferta_datos). El agente lo explica; aquí se muestra con semáforo por eje.
require_once __DIR__ . '/../../config/viabilidad.php';
$viab = null;
try {
    $viab = diagnosticarYGuardarViabilidad($cuenta, $l['codigo_externo'], ['usuario_id' => (int) $u['id'], 'api_key_id' => null, 'origen' => 'panel']);
} catch (Throwable) {
    $viab = null;
}
// Propuestas versionadas y aprobadas (journey, paso 15): técnica/económica/administrativa, cada una con su estado, su
// historial de versiones (no se sobrescribe) y su aprobación explícita.
require_once __DIR__ . '/../../config/propuestas.php';
$propPorTipo = [];
foreach (propuestasDeOferta($cuenta, $l['id']) as $p) {
    $vActual = $p['version_actual'] > 0 ? versionPropuesta($cuenta, $p['id'], $p['version_actual']) : null;
    $propPorTipo[$p['tipo']] = $p + ['version_contenido' => $vActual['contenido'] ?? '', 'version_titulo' => $vActual['titulo'] ?? '',
        'historial' => versionesPropuesta($cuenta, $p['id'])];
}
// Auditoría final de inadmisibilidad (journey, paso 17): revisión integral determinista previa al cierre que consolida
// excluyentes pendientes, garantía, coherencia del monto y propuestas sin aprobar, con sus causales citadas. Se recalcula
// y persiste al abrir la carpeta (trazabilidad en oferta_datos, columnas audit_*). El agente la explica y la avisa.
require_once __DIR__ . '/../../config/auditoria_inadmisibilidad.php';
require_once __DIR__ . '/../../config/presupuesto_oferta.php';
$audit = null;
try {
    $audit = auditarYGuardarInadmisibilidad($cuenta, $l['codigo_externo'], ['usuario_id' => (int) $u['id'], 'api_key_id' => null, 'origen' => 'panel']);
} catch (Throwable) {
    $audit = null;
}
// Validación del presupuesto XLSX (incremento 4): reglas económicas deterministas con cita hoja!celda; alimenta el eje
// económico de la viabilidad y la auditoría. Se recalcula al abrir y guarda el historial si cambió (migración 045).
$presu = null;
try {
    $presu = presupuestoCarpeta($cuenta, $l['id'], true, ['usuario_id' => (int) $u['id'], 'api_key_id' => null, 'origen' => 'panel']);
} catch (Throwable) {
    $presu = null;
}
$usuarios = usuariosDeCuenta($cuenta);
$documentos = documentosLicitacion($cuenta, $l['id']);
$tareas = listarTareas($cuenta, ['licitacion_id' => $l['id']]);
$hechas = listarTareas($cuenta, ['licitacion_id' => $l['id'], 'vista' => 'hechas'], 10);
$bitacora = bitacoraOferta($cuenta, $l['id'], 60);
$cuentaObjetivo = cuentaDeLicitacion($cuenta, $l['id']);
$n = static fn (float $x): string => number_format($x, 0, ',', '.');
$base = '<input type="hidden" name="codigo" value="' . e($l['codigo_externo']) . '">';
$form = static fn (string $accion, string $ancla = ''): string => '<form method="post" action="oferta_accion.php" class="%s">' . campoCsrf() . $base
    . '<input type="hidden" name="accion" value="' . e($accion) . '">' . ($ancla !== '' ? '<input type="hidden" name="ancla" value="' . e($ancla) . '">' : '');
$fuente = static fn (array $i): string => $i['fuente_cita'] || $i['fuente_archivo']
    ? '<small class="item-fuente">' . icono('nota', 13) . e(implode(' · ', array_filter([$i['fuente_archivo'], $i['fuente_pagina'] ? 'p. ' . $i['fuente_pagina'] : null])))
        . ($i['fuente_cita'] ? ' «' . e(mb_strimwidth($i['fuente_cita'], 0, 220, '…')) . '»' : '') . '</small>' : '';
$diasCierre = $l['fecha_cierre'] ? (int) floor((strtotime($l['fecha_cierre']) - time()) / 86400) : null;

shellInicio('seguimiento', 'Oferta ' . $l['codigo_externo'], $u);
?>
<a class="volver" href="seguimiento.php"><?= icono('atras', 16) ?>Seguimiento</a>
<section class="ficha-cab oferta-cab">
  <div>
    <div class="op-identidad"><span class="pill seguimiento-<?= e($l['seguimiento']) ?>"><?= e(SEGUIMIENTO[$l['seguimiento']]) ?></span><span><?= e($l['codigo_externo']) ?></span>
      <?php if ($cuentaObjetivo): ?><?= pillNivel($cuentaObjetivo['nivel']) ?><?php endif; ?></div>
    <h1><?= e(tituloLegible($l['nombre'])) ?></h1>
    <div class="op-meta">
      <span><?= icono('edificio', 15) ?><?= enlaceComprador($l['organismo_codigo'], $l['organismo_nombre']) ?></span>
      <span class="<?= $diasCierre !== null && $diasCierre < 3 ? 'atrasada' : '' ?>"><?= icono('reloj', 15) ?><?= e(textoCierre($l['fecha_cierre'])) ?></span>
      <?php if ($l['monto_estimado']): ?><span><?= icono('dinero', 15) ?>Estimado <?= e(montoONada((float) $l['monto_estimado'])) ?></span><?php endif; ?>
      <span><?= icono('cuenta', 15) ?><?= e($l['responsable'] ?? 'Sin responsable') ?></span>
    </div>
  </div>
  <div class="ficha-acciones">
    <a class="btn" href="licitacion.php?codigo=<?= e(rawurlencode($l['codigo_externo'])) ?>"><?= icono('externo', 17) ?>Ficha de la licitación</a>
    <?= sprintf($form('cambiar_estado'), 'form-en-linea') ?>
      <label class="sr" for="estado-oferta">Estado</label>
      <select id="estado-oferta" name="seguimiento" data-enviar><?php foreach (SEGUIMIENTO as $k => $r): if ($k === 'nueva') continue; ?><option value="<?= e($k) ?>"<?= $k === $l['seguimiento'] ? ' selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?></select>
      <noscript><button class="btn chico" type="submit">Cambiar</button></noscript>
    </form>
  </div>
</section>

<section class="kpis indicadores-seg" aria-label="Estado de la oferta">
  <div class="kpi kpi-destacado"><span class="kpi-ico verde"><?= icono('checklist', 21) ?></span>
    <span class="kpi-txt"><small>Requisitos listos</small><strong><?= $resumen['listos'] ?> <small>de <?= $resumen['requisitos'] ?></small></strong>
      <span><?= $resumen['excluyentes_pendientes'] ? $resumen['excluyentes_pendientes'] . ' excluyente' . ($resumen['excluyentes_pendientes'] === 1 ? '' : 's') . ' pendiente' . ($resumen['excluyentes_pendientes'] === 1 ? '' : 's') : 'ningún excluyente pendiente' ?></span></span></div>
  <div class="kpi"><span class="kpi-ico agua"><?= icono('porcentaje', 21) ?></span>
    <span class="kpi-txt"><small>Puntaje estimado</small><strong><?= $resumen['puntaje_estimado'] !== null ? number_format($resumen['puntaje_estimado'], 1, ',', '.') : '—' ?></strong>
      <span><?= $resumen['criterios'] ? 'de ' . $n($resumen['ponderacion_total']) . ' puntos ponderados en ' . $resumen['criterios'] . ' criterios' : 'agrega los criterios de las bases' ?></span></span></div>
  <div class="kpi"><span class="kpi-ico violeta"><?= icono('calendario', 21) ?></span>
    <span class="kpi-txt"><small>Próxima fecha clave</small><strong><?= $resumen['proxima_fecha'] ? e(fechaCorta($resumen['proxima_fecha']['fecha'])) : '—' ?></strong>
      <span><?= $resumen['proxima_fecha'] ? e($resumen['proxima_fecha']['titulo']) : 'sin fechas clave registradas' ?></span></span></div>
  <div class="kpi"><span class="kpi-ico ambar"><?= icono('trofeo', 21) ?></span>
    <span class="kpi-txt"><small>Recomendación</small><strong><?= e($oferta['recomendacion'] ? RECOMENDACIONES_OFERTA[$oferta['recomendacion']] : 'Sin decidir') ?></strong>
      <span><?= $resumen['riesgos_altos'] ? $resumen['riesgos_altos'] . ' riesgo' . ($resumen['riesgos_altos'] === 1 ? '' : 's') . ' alto' . ($resumen['riesgos_altos'] === 1 ? '' : 's') : 'sin riesgos altos' ?></span></span></div>
</section>

<?php if ($viab !== null): $goClase = ['go' => 'verde', 'revisar' => 'amarillo', 'no_go' => 'rojo'][$viab['go']] ?? 'amarillo'; ?>
<section class="panel viabilidad" id="viabilidad" aria-label="Viabilidad en 4 ejes">
  <div class="panel-cab"><div><h2>Viabilidad en 4 ejes</h2>
    <p>Diagnóstico determinista del encaje de la oportunidad. Es distinto del interés y del Go humano.</p></div>
    <span class="viab-go sem-<?= e($goClase) ?>"><?= e(VIABILIDAD_GO[$viab['go']]) ?></span></div>
  <div class="viab-ejes">
    <?php foreach (VIABILIDAD_EJES as $k => $rotulo): $ej = $viab['ejes'][$k]; ?>
    <div class="viab-eje sem-<?= e($ej['estado']) ?>">
      <div class="viab-eje-cab"><span class="viab-punto"></span><strong><?= e($rotulo) ?></strong>
        <span class="viab-estado"><?= e(VIABILIDAD_SEMAFORO[$ej['estado']] ?? $ej['estado']) ?></span></div>
      <p class="viab-motivo"><?= e($ej['motivo']) ?></p>
    </div>
    <?php endforeach; ?>
  </div>
  <p class="ayuda viab-aviso"><?= icono('info', 14) ?><span><?= e($viab['aviso']) ?> Regla <?= e($viab['regla_version']) ?>.</span></p>
</section>
<?php endif; ?>

<?php if ($audit !== null): $auClase = ['admisible' => 'verde', 'revisar' => 'amarillo', 'no_admisible' => 'rojo'][$audit['estado']] ?? 'amarillo'; ?>
<section class="panel auditoria" id="auditoria" aria-label="Auditoría de inadmisibilidad">
  <div class="panel-cab"><div><h2>Auditoría de inadmisibilidad</h2>
    <p>Revisión integral determinista previa al cierre. Alerta sobre lo que haría inadmisible la oferta; cada causal cita su fuente.</p></div>
    <span class="audit-estado sem-<?= e($auClase) ?>"><?= e($audit['estado_nombre']) ?><?= $audit['bloqueos'] > 0 ? ' · ' . (int) $audit['bloqueos'] . ' bloquea' . ($audit['bloqueos'] === 1 ? '' : 'n') : '' ?></span></div>
  <p class="audit-resumen"><?= e($audit['resumen']) ?></p>
  <?php if ($audit['causales']): ?>
  <ul class="audit-causales">
    <?php foreach ($audit['causales'] as $c): ?>
    <li class="audit-causal sev-<?= e($c['severidad']) ?>">
      <div class="audit-causal-cab"><span class="audit-sev"><?= e(AUDITORIA_SEVERIDAD[$c['severidad']] ?? $c['severidad']) ?></span><strong><?= e($c['titulo']) ?></strong></div>
      <p class="audit-detalle"><?= e($c['detalle']) ?></p>
      <small class="audit-fuente"><?= icono('nota', 13) ?><?= e($c['fuente']) ?></small>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php else: ?>
  <p class="audit-ok"><?= icono('si', 15) ?>Sin causales de inadmisibilidad detectadas.</p>
  <?php endif; ?>
  <p class="ayuda viab-aviso"><?= icono('info', 14) ?><span><?= e($audit['aviso']) ?> Regla <?= e($audit['regla_version']) ?>.</span></p>
</section>
<?php endif; ?>

<?php if ($presu !== null && $presu['validacion'] !== null): $vp = $presu['validacion']; $pc = ['coherente' => 'verde', 'revisar' => 'amarillo', 'incoherente' => 'rojo', 'no_legible' => 'rojo'][$vp['estado']] ?? 'amarillo';
  $mon = $vp['moneda']; $sevNombre = ['bloquea' => 'Bloquea', 'revisar' => 'Revisar', 'ok' => 'Informativo']; ?>
<section class="panel auditoria presupuesto-oferta" id="presupuesto" aria-label="Validación del presupuesto">
  <div class="panel-cab"><div><h2>Validación del presupuesto</h2>
    <p>Revisión determinista de <a href="documento.php?id=<?= (int) $presu['documento']['id'] ?>"><?= e($presu['documento']['nombre']) ?></a><?= $presu['documento']['requisito'] ? ' (para «' . e(mb_strimwidth($presu['documento']['requisito'], 0, 70, '…')) . '»)' : '' ?>: aritmética, unidad de cada partida vs. la de su precio, moneda, datos faltantes y contraste con el monto a ofertar. No recalcula la planilla.</p></div>
    <span class="audit-estado sem-<?= e($pc) ?>"><?= e($vp['estado_nombre']) ?><?= $vp['resumen']['bloquean'] > 0 ? ' · ' . (int) $vp['resumen']['bloquean'] . ' bloquea' . ($vp['resumen']['bloquean'] === 1 ? '' : 'n') : '' ?></span></div>
  <?php if ($vp['estado'] !== 'no_legible'): ?>
  <p class="audit-resumen">Hoja «<?= e((string) $vp['hoja']) ?>» · <?= (int) $vp['resumen']['partidas'] ?> partidas en <?= (int) $vp['resumen']['capitulos'] ?> capítulos · moneda <?= e($mon ?? 'no declarada') ?>.
    Costo directo <strong><?= e(decLegible($vp['resumen']['costo_directo'], $mon)) ?></strong> · neto <strong><?= e(decLegible($vp['resumen']['neto'], $mon)) ?></strong> · con IVA <strong><?= e(decLegible($vp['resumen']['con_iva'], $mon)) ?></strong>.
    <br><?= e($vp['contraste']['estado_nombre']) ?><?= $vp['contraste']['monto_oferta'] !== null ? ' (monto a ofertar ' . e(decLegible($vp['contraste']['monto_oferta'], $vp['contraste']['moneda_oferta'])) . ')' : '' ?>.</p>
  <?php endif; ?>
  <?php $visibles = array_values(array_filter($vp['hallazgos'], static fn (array $h): bool => $h['severidad'] !== 'ok' || $h['regla'] === 'P5')); ?>
  <?php if ($visibles): ?>
  <ul class="audit-causales">
    <?php foreach ($visibles as $h): ?>
    <li class="audit-causal sev-<?= e($h['severidad'] === 'ok' ? 'ok' : $h['severidad']) ?>">
      <div class="audit-causal-cab"><span class="audit-sev"><?= e($sevNombre[$h['severidad']]) ?></span><strong><?= e($h['regla'] . ' · ' . str_replace('_', ' ', $h['clave'])) ?></strong></div>
      <p class="audit-detalle"><?= e($h['texto']) ?></p>
      <?php foreach (array_slice($h['citas'], 0, 4) as $ci): ?><small class="audit-fuente"><?= icono('nota', 13) ?><?= e(citaPresupuestoTexto($ci)) ?></small><?php endforeach; ?>
      <?php if ($h['total_citas'] > 4): ?><small class="audit-fuente">… y <?= (int) $h['total_citas'] - 4 ?> más.</small><?php endif; ?>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php else: ?>
  <p class="audit-ok"><?= icono('si', 15) ?>Sin hallazgos: el presupuesto es coherente consigo mismo y con el monto a ofertar.</p>
  <?php endif; ?>
  <?php foreach (array_filter($vp['hallazgos'], static fn (array $h): bool => $h['severidad'] === 'ok' && $h['regla'] !== 'P5') as $h): ?><p class="ayuda"><?= icono('info', 14) ?><span><?= e($h['texto']) ?></span></p><?php endforeach; ?>
  <p class="ayuda viab-aviso"><?= icono('info', 14) ?><span>Reglas de presupuesto <?= e($vp['regla_version']) ?> · huella <?= e(substr($vp['huella'], 0, 12)) ?>…<?= $presu['disponible'] ? '' : ' · historial desactivado (migración 045 sin aplicar)' ?>. Una persona decide la corrección; los precios no se comparan con el mercado.</span></p>
</section>
<?php endif; ?>

<div class="grilla2 carpeta-oferta">
  <div>
    <?php if (!$items && !$oferta['resumen']): ?>
    <section class="panel agente-oferta">
      <h2><?= icono('rayo', 19) ?>Deja que tu agente arme la carpeta</h2>
      <p>En Claude, escribe <code>/preparar_oferta <?= e($l['codigo_externo']) ?></code> y adjunta las bases (PDF). Tu agente lee las bases y completa el resumen, los requisitos, los criterios con su ponderación, las fechas clave y los riesgos, cada uno con la página de donde sale. También crea las tareas.</p>
      <p class="ayuda">¿Aún no conectas Claude? Ve a <a href="conexion.php">Integración con Claude</a>. También puedes completarla a mano aquí abajo.</p>
    </section>
    <?php endif; ?>

    <section class="panel" id="datos">
      <div class="panel-cab"><div><h2>Resumen y decisión</h2><p>Lo esencial de las bases en simple, si conviene postular y con qué monto.</p></div></div>
      <?= sprintf($form('guardar_datos', '#datos'), 'form') ?>
        <label class="campo"><span>Resumen de las bases</span><textarea name="resumen" rows="5" maxlength="20000" placeholder="Qué piden, para cuándo, cómo evalúan y qué hay que presentar."><?= e($oferta['resumen'] ?? '') ?></textarea></label>
        <div class="campos2">
          <label class="campo"><span>Recomendación</span><select name="recomendacion"><option value="">Sin decidir</option>
            <?php foreach (RECOMENDACIONES_OFERTA as $k => $r): ?><option value="<?= e($k) ?>"<?= $k === $oferta['recomendacion'] ? ' selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?></select></label>
          <label class="campo"><span>Monto a ofertar (CLP)</span><input type="text" inputmode="numeric" name="monto_oferta" data-miles value="<?= $oferta['monto_oferta'] !== null ? e($n((float) $oferta['monto_oferta'])) : '' ?>"></label>
        </div>
        <label class="campo"><span>Por qué</span><input type="text" name="recomendacion_motivo" maxlength="1000" value="<?= e($oferta['recomendacion_motivo'] ?? '') ?>"></label>
        <div class="campos2">
          <label class="campo"><span>Garantía de seriedad (CLP)</span><input type="text" inputmode="numeric" name="garantia_seriedad_monto" data-miles value="<?= $oferta['garantia_seriedad_monto'] !== null ? e($n((float) $oferta['garantia_seriedad_monto'])) : '' ?>"></label>
          <label class="campo"><span>Vigencia de la garantía hasta</span><input type="date" name="garantia_seriedad_vence" value="<?= e($oferta['garantia_seriedad_vence'] ?? '') ?>"></label>
        </div>
        <div><button class="btn primario" type="submit">Guardar</button></div>
      </form>
    </section>

    <?php foreach (CLASES_ITEM_OFERTA as $clase => $rotuloClase): $lista = $porClase[$clase]; ?>
    <section class="panel items-oferta" id="<?= e($clase) ?>">
      <div class="panel-cab"><div><h2><?= e($rotuloClase) ?> <span class="contador-titulo gris"><?= count($lista) ?></span></h2>
        <p><?= e(match ($clase) {
            'requisito' => 'Lo que hay que presentar o cumplir. Los excluyentes dejan la oferta fuera si faltan.',
            'criterio' => 'Cómo evalúan, con su ponderación. Tu autoevaluación (0 a 100) da el puntaje estimado.',
            'fecha' => 'Plazos que no se pueden pasar: te llegan en los recordatorios ' . DIAS_AVISO_FECHA_CLAVE . ' días antes.',
            default => 'Lo que puede salir mal: multas, plazos ajustados, requisitos difíciles.',
        }) ?></p></div>
        <?php if ($clase === 'requisito' && $lista): ?><?= sprintf($form('crear_tareas', '#requisito'), 'form-en-linea') ?><button class="btn chico texto" type="submit"><?= icono('checklist', 15) ?>Crear tareas</button></form><?php endif; ?></div>
      <?php if (!$lista): ?><p class="suave">Aún no hay <?= e(mb_strtolower($rotuloClase)) ?>.</p>
      <?php else: ?>
      <ul class="lista-items">
        <?php foreach ($lista as $i): ?>
        <li class="item-oferta estado-<?= e($i['estado']) ?>">
          <div class="item-principal">
            <?php if (in_array($clase, ['requisito', 'riesgo'], true)): ?>
              <?= sprintf($form('estado_item', '#' . $clase), 'form-en-linea item-check') ?><input type="hidden" name="item_id" value="<?= $i['id'] ?>">
                <input type="hidden" name="estado" value="<?= $i['estado'] === 'pendiente' ? 'listo' : 'pendiente' ?>">
                <button type="submit" class="check-item<?= $i['estado'] !== 'pendiente' ? ' marcado' : '' ?>" aria-label="<?= $i['estado'] === 'pendiente' ? 'Marcar como listo' : 'Volver a pendiente' ?>"><?= icono($i['estado'] !== 'pendiente' ? 'si' : 'checklist', 16) ?></button></form>
            <?php endif; ?>
            <div class="item-texto">
              <strong><?= e($i['titulo']) ?></strong>
              <span class="item-etiquetas">
                <?php if ($i['excluyente']): ?><span class="pill rojo">Excluyente</span><?php endif; ?>
                <?php if ($i['tipo']): ?><span class="pill"><?= e(TIPOS_ITEM_OFERTA[$clase][$i['tipo']] ?? $i['tipo']) ?></span><?php endif; ?>
                <?php if ($i['estado'] === 'no_aplica'): ?><span class="pill">No aplica</span><?php endif; ?>
                <?php if ($clase === 'requisito' && ($sq = $situacionPorItem[$i['id']] ?? null) && $sq['documento']): ?><span class="pill <?= e($claseSituacion[$sq['situacion']] ?? '') ?>" title="<?= e($sq['documento']['nombre']) ?>"><?= icono('nota', 12) ?><?= e($sq['situacion_nombre']) ?></span><?php elseif ($clase === 'requisito' && $estadoDocs && $estadoDocs['disponible'] && $i['estado'] === 'pendiente'): ?><span class="pill">Falta el documento</span><?php endif; ?>
                <?php if ($i['origen'] === 'claude'): ?><span class="pill violeta"><?= icono('rayo', 12) ?>Claude</span><?php endif; ?>
                <?php if ($clase === 'criterio'): ?><span class="pill azul"><?= $i['ponderacion'] !== null ? rtrim(rtrim(number_format($i['ponderacion'], 2, ',', ''), '0'), ',') . ' %' : 'sin ponderación' ?></span><?php endif; ?>
                <?php if ($clase === 'fecha' && $i['fecha']): ?><span class="pill <?= $i['fecha'] < date('Y-m-d H:i:s') ? '' : 'ambar' ?>"><?= icono('calendario', 12) ?><?= e(fechaCorta($i['fecha'])) ?></span><?php endif; ?>
                <?php if ($i['responsable']): ?><span class="pill"><?= icono('cuenta', 12) ?><?= e($i['responsable']) ?></span><?php endif; ?>
                <?php if ($i['tarea_id']): ?><span class="pill <?= $i['tarea_estado'] === 'hecha' ? 'verde' : '' ?>"><?= icono('checklist', 12) ?>Tarea <?= e(mb_strtolower(ESTADOS_TAREA[$i['tarea_estado']] ?? '')) ?></span><?php endif; ?>
              </span>
              <?php if ($i['detalle']): ?><p class="item-detalle"><?= nl2br(e($i['detalle'])) ?></p><?php endif; ?>
              <?= $fuente($i) ?>
            </div>
            <?php if ($clase === 'criterio'): ?>
              <?= sprintf($form('editar_item', '#criterio'), 'form-en-linea autoevaluacion') ?><input type="hidden" name="item_id" value="<?= $i['id'] ?>">
                <label><span class="sr">Autoevaluación</span><input type="number" name="autoevaluacion" min="0" max="100" step="1" value="<?= $i['autoevaluacion'] !== null ? (int) $i['autoevaluacion'] : '' ?>" placeholder="0–100"></label>
                <button class="btn chico" type="submit">OK</button></form>
            <?php endif; ?>
          </div>
          <details class="jugada-mas"><summary>Editar</summary>
            <?= sprintf($form('editar_item', '#' . $clase), 'form') ?><input type="hidden" name="item_id" value="<?= $i['id'] ?>">
              <label class="campo"><span>Título</span><input type="text" name="titulo" maxlength="300" required value="<?= e($i['titulo']) ?>"></label>
              <label class="campo"><span>Detalle</span><textarea name="detalle" rows="2" maxlength="5000"><?= e($i['detalle'] ?? '') ?></textarea></label>
              <div class="campos2">
                <?php if (TIPOS_ITEM_OFERTA[$clase]): ?><label class="campo"><span><?= $clase === 'riesgo' ? 'Nivel' : 'Tipo' ?></span><select name="tipo"><option value="">—</option><?php foreach (TIPOS_ITEM_OFERTA[$clase] as $k => $r): ?><option value="<?= e($k) ?>"<?= $k === $i['tipo'] ? ' selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?></select></label><?php endif; ?>
                <?php if ($clase === 'criterio'): ?><label class="campo"><span>Ponderación (%)</span><input type="number" name="ponderacion" min="0" max="100" step="0.5" value="<?= e((string) ($i['ponderacion'] ?? '')) ?>"></label><?php endif; ?>
                <?php if ($clase === 'fecha'): ?><label class="campo"><span>Fecha y hora</span><input type="datetime-local" name="fecha" value="<?= e($i['fecha'] ? date('Y-m-d\TH:i', strtotime($i['fecha'])) : '') ?>"></label><?php endif; ?>
                <label class="campo"><span>Responsable</span><?= selectorResponsable($usuarios, $i['responsable_id']) ?></label>
                <?php if ($clase === 'requisito' && $documentos): ?><label class="campo"><span>Documento que lo acredita</span><select name="documento_id"><option value="">—</option><?php foreach ($documentos as $d): if ($d['anulado']) continue; ?><option value="<?= $d['id'] ?>"<?= $d['id'] === $i['documento_id'] ? ' selected' : '' ?>><?= e($d['nombre']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
              </div>
              <?php if ($clase === 'requisito'): ?><label class="check"><input type="checkbox" name="excluyente" value="1"<?= $i['excluyente'] ? ' checked' : '' ?>>Excluyente (si falta, la oferta queda fuera)</label><?php endif; ?>
              <div class="campos2">
                <label class="campo"><span>Archivo de origen</span><input type="text" name="fuente_archivo" maxlength="200" value="<?= e($i['fuente_archivo'] ?? '') ?>" placeholder="Bases administrativas.pdf"></label>
                <label class="campo"><span>Página</span><input type="text" name="fuente_pagina" maxlength="20" value="<?= e($i['fuente_pagina'] ?? '') ?>"></label>
              </div>
              <label class="campo"><span>Cita de las bases</span><input type="text" name="fuente_cita" maxlength="500" value="<?= e($i['fuente_cita'] ?? '') ?>"></label>
              <div><button class="btn chico" type="submit">Guardar</button></div></form>
            <?php if (in_array($clase, ['requisito', 'riesgo'], true) && $i['estado'] !== 'no_aplica'): ?>
              <?= sprintf($form('estado_item', '#' . $clase), 'form-en-linea') ?><input type="hidden" name="item_id" value="<?= $i['id'] ?>"><input type="hidden" name="estado" value="no_aplica"><button class="btn chico texto" type="submit">No aplica</button></form>
            <?php endif; ?>
            <?= sprintf($form('quitar_item', '#' . $clase), 'form-en-linea') ?><input type="hidden" name="item_id" value="<?= $i['id'] ?>"><button class="btn chico texto peligro" type="submit">Quitar de la carpeta</button></form>
          </details>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
      <details class="nueva-tarea"><summary><?= icono('mas', 15) ?>Agregar <?= e(['requisito' => 'requisito', 'criterio' => 'criterio', 'fecha' => 'fecha clave', 'riesgo' => 'riesgo'][$clase]) ?></summary>
        <?= sprintf($form('agregar_item', '#' . $clase), 'form') ?><input type="hidden" name="clase" value="<?= e($clase) ?>">
          <label class="campo"><span>Título</span><input type="text" name="titulo" maxlength="300" required></label>
          <div class="campos2">
            <?php if (TIPOS_ITEM_OFERTA[$clase]): ?><label class="campo"><span><?= $clase === 'riesgo' ? 'Nivel' : 'Tipo' ?></span><select name="tipo"><option value="">—</option><?php foreach (TIPOS_ITEM_OFERTA[$clase] as $k => $r): ?><option value="<?= e($k) ?>"><?= e($r) ?></option><?php endforeach; ?></select></label><?php endif; ?>
            <?php if ($clase === 'criterio'): ?><label class="campo"><span>Ponderación (%)</span><input type="number" name="ponderacion" min="0" max="100" step="0.5"></label><?php endif; ?>
            <?php if ($clase === 'fecha'): ?><label class="campo"><span>Fecha y hora</span><input type="datetime-local" name="fecha" required></label><?php endif; ?>
            <label class="campo"><span>Responsable</span><?= selectorResponsable($usuarios, null) ?></label>
          </div>
          <?php if ($clase === 'requisito'): ?><label class="check"><input type="checkbox" name="excluyente" value="1">Excluyente</label><?php endif; ?>
          <div class="campos2">
            <label class="campo"><span>Archivo de origen <small>(opcional)</small></span><input type="text" name="fuente_archivo" maxlength="200"></label>
            <label class="campo"><span>Página</span><input type="text" name="fuente_pagina" maxlength="20"></label>
          </div>
          <div><button class="btn primario chico" type="submit"><?= icono('mas', 15) ?>Agregar</button></div></form>
      </details>
    </section>
    <?php endforeach; ?>

    <section class="panel propuestas" id="propuestas">
      <div class="panel-cab"><div><h2>Propuestas</h2>
        <p>La técnica, la económica y la administrativa. Cada vez que guardas queda una versión nueva (el historial no se pierde) y el oferente aprueba de forma explícita.</p></div></div>
      <?php foreach (TIPOS_PROPUESTA as $tipo => $rotuloTipo): $p = $propPorTipo[$tipo] ?? null;
        $estado = $p['estado'] ?? 'borrador';
        $estadoClase = ['borrador' => '', 'en_revision' => 'ambar', 'aprobada' => 'verde', 'descartada' => 'rojo'][$estado] ?? ''; ?>
      <div class="propuesta estado-<?= e($estado) ?>">
        <div class="propuesta-cab">
          <div><strong><?= e($rotuloTipo) ?></strong>
            <span class="pill <?= e($estadoClase) ?>"><?= e(ESTADOS_PROPUESTA[$estado]) ?></span>
            <?php if ($p && $p['version_actual'] > 0): ?><span class="pill">v<?= (int) $p['version_actual'] ?></span><?php endif; ?>
            <?php if ($p && $p['estado'] === 'aprobada' && $p['aprobada_at']): ?><span class="pill verde"><?= icono('si', 12) ?>Aprobada v<?= (int) $p['version_aprobada'] ?><?= $p['aprobada_por_nombre'] ? ' · ' . e($p['aprobada_por_nombre']) : '' ?> · <?= e(fechaCorta($p['aprobada_at'], false)) ?></span><?php endif; ?>
          </div>
          <?php if ($p && $p['version_actual'] > 0): ?>
          <div class="propuesta-acciones">
            <?php foreach (['en_revision' => 'Enviar a revisión', 'aprobada' => 'Aprobar', 'borrador' => 'Reabrir', 'descartada' => 'Descartar'] as $destino => $rotuloBtn):
              if (!transicionPropuestaValida($estado, $destino)) continue; ?>
              <?= sprintf($form('estado_propuesta', '#propuestas'), 'form-en-linea') ?><input type="hidden" name="tipo" value="<?= e($tipo) ?>"><input type="hidden" name="estado" value="<?= e($destino) ?>">
                <button class="btn chico <?= $destino === 'aprobada' ? 'primario' : ($destino === 'descartada' ? 'texto peligro' : 'texto') ?>" type="submit"><?= e($rotuloBtn) ?></button></form>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </div>
        <?php if ($p && $p['version_contenido']): ?><p class="propuesta-vista"><?= nl2br(e(mb_strimwidth($p['version_contenido'], 0, 600, '…'))) ?></p><?php endif; ?>
        <details class="nueva-tarea"<?= $p ? '' : ' open' ?>><summary><?= icono($p ? 'nota' : 'mas', 15) ?><?= $p && $p['version_actual'] > 0 ? 'Guardar nueva versión' : 'Redactar la ' . e(mb_strtolower($rotuloTipo)) ?></summary>
          <?= sprintf($form('guardar_propuesta', '#propuestas'), 'form') ?><input type="hidden" name="tipo" value="<?= e($tipo) ?>">
            <label class="campo"><span>Título <small>(opcional)</small></span><input type="text" name="titulo" maxlength="300" value="<?= e($p ? ($p['version_titulo'] ?? '') : '') ?>"></label>
            <label class="campo"><span>Contenido</span><textarea name="contenido" rows="6" maxlength="60000"><?= e($p ? ($p['version_contenido'] ?? '') : '') ?></textarea></label>
            <label class="campo"><span>De qué sale <small>(trazabilidad, opcional)</small></span><input type="text" name="insumos" maxlength="2000" placeholder="Requisitos y criterios de las bases, notas del equipo…"></label>
            <div><button class="btn primario chico" type="submit"><?= icono('descargar', 15) ?>Guardar versión</button></div></form>
        </details>
        <?php if ($p && count($p['historial']) > 0): ?>
        <details class="propuesta-historial"><summary><?= icono('historial', 15) ?>Historial · <?= count($p['historial']) ?> versión<?= count($p['historial']) === 1 ? '' : 'es' ?></summary>
          <ul class="actividad-lista">
            <?php foreach ($p['historial'] as $v): ?>
            <li><span class="pill">v<?= (int) $v['version'] ?></span> <span><?= e($v['titulo'] ?: 'sin título') ?></span>
              <small><?= e(textoAutor($v['autor'], $v['origen'])) ?> · <?= e(fechaCorta($v['created_at'])) ?><?= $v['insumos'] ? ' · insumos registrados' : '' ?></small></li>
            <?php endforeach; ?>
          </ul>
        </details>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </section>

    <?php // Incremento 8: borrador de propuesta comercial (se genera al decidir Go; nunca se envía solo).
    require_once __DIR__ . '/../../config/propuesta_comercial.php';
    $pcDisp = propuestaComercialDisponible();
    $pc = $pcDisp ? propuestaComercial($cuenta, $l['id']) : null;
    $pcEstado = $pc['estado'] ?? 'borrador';
    $pcVer = $pc && $pc['version_actual'] > 0 ? versionComercial($cuenta, $pc['id'], $pc['version_actual']) : null;
    require_once __DIR__ . '/../../config/propuesta_fases.php';
    $pcFase = $pc && fasesPropuestaDisponibles() ? flujoPropuesta($cuenta, $pc)['fase'] : null; ?>
    <section class="panel propuestas" id="comercial">
      <div class="panel-cab"><div><h2>Borrador de propuesta comercial</h2>
        <p>Cruza el contexto de tu empresa con los requisitos y criterios de esta licitación, y arma los costos desde el presupuesto. Es un borrador: revísalo, apruébalo y compártelo tú; nunca se envía solo.</p></div></div>
      <?php if (!$pcDisp): ?>
        <div class="aviso"><?= icono('info', 18) ?><div>Falta activar esta función (migración 049). Cuando esté aplicada, el borrador se genera al pasar la licitación a «Preparando oferta».</div></div>
      <?php elseif ($pc === null): ?>
        <p class="suave">Aún no hay borrador. Se genera solo al decidir Go (pasar a «Preparando oferta»), o puedes generarlo ahora.</p>
        <?= sprintf($form('generar_comercial', '#comercial'), 'form-en-linea') ?><button class="btn primario chico" type="submit"><?= icono('mas', 15) ?>Generar borrador</button></form>
      <?php else: ?>
        <div class="propuesta estado-<?= e($pcEstado) ?>">
          <div class="propuesta-cab">
            <div><strong>Propuesta comercial</strong>
              <span class="pill <?= e(['en_revision' => 'ambar', 'aprobada' => 'verde', 'descartada' => 'rojo'][$pcEstado] ?? '') ?>"><?= e(ESTADOS_PROPUESTA[$pcEstado]) ?></span>
              <?php if ($pcFase !== null): ?><span class="pill azul"><?= e(nombreFase($pcFase)) ?></span><?php endif; ?>
              <span class="pill">v<?= (int) $pc['version_actual'] ?></span>
              <?php if ($pc['version_aprobada']): ?><span class="pill verde">aprobada v<?= (int) $pc['version_aprobada'] ?></span><?php endif; ?>
              <?php if (!empty($pcVer['estructura']['demo'])): ?><span class="pill ambar" title="El contexto de la empresa es ficticio, de demostración">ficticio · demo</span><?php endif; ?>
            </div>
            <div class="propuesta-acciones">
              <a class="btn chico primario" href="propuesta_comercial.php?codigo=<?= e(rawurlencode($l['codigo_externo'])) ?>"><?= icono('nota', 15) ?>Ver borrador</a>
              <a class="btn chico" href="propuesta_pptx.php?codigo=<?= e(rawurlencode($l['codigo_externo'])) ?>"><?= icono('descargar', 15) ?>Descargar PPT</a>
              <?php foreach (['en_revision' => 'Pedir revisión', 'aprobada' => 'Aprobar', 'borrador' => 'Volver a borrador', 'descartada' => 'Descartar'] as $destino => $rotuloBtn):
                if (!transicionPropuestaValida($pcEstado, $destino) || ($pcFase !== null && $destino !== 'descartada')) continue; ?>
                <?= sprintf($form('estado_comercial', '#comercial'), 'form-en-linea') ?><input type="hidden" name="estado" value="<?= e($destino) ?>">
                  <button class="btn chico <?= $destino === 'aprobada' ? 'primario' : ($destino === 'descartada' ? 'texto peligro' : 'texto') ?>" type="submit"><?= e($rotuloBtn) ?></button></form>
              <?php endforeach; ?>
              <?php if ($pcFase !== null): ?>
                <a class="btn chico" href="propuesta_comercial.php?codigo=<?= e(rawurlencode($l['codigo_externo'])) ?>#fases"><?= $pcFase === 1 ? 'Iterar con IA / enviar a validación' : ($pcFase === 2 ? 'Validación' : 'Pieza final') ?></a>
              <?php endif; ?>
              <?php if ($pcFase === null || $pcFase === 1): ?>
              <?= sprintf($form('generar_comercial', '#comercial'), 'form-en-linea') ?><button class="btn chico texto" type="submit" title="Crea una versión nueva con los datos de hoy"><?= icono('historial', 15) ?>Regenerar</button></form>
              <?php endif; ?>
            </div>
          </div>
          <?php if ($pcVer && $pcVer['estructura']): $pcE = $pcVer['estructura']; ?>
          <p class="ayuda">Generado <?= e(fechaCorta((string) $pcE['generado_at'])) ?> · <?= count($pcE['criterios']) ?> criterios argumentados · <?= count($pcE['experiencia_calza']) ?> obras que calzan · <?= count($pcE['faltantes']) ?> datos faltantes</p>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </section>
  </div>

  <aside>
    <section class="panel" id="tareas">
      <div class="panel-cab"><div><h2>Tareas</h2><p>Lo que falta para ofertar, con responsable y fecha.</p></div></div>
      <?php if (!$tareas): ?><p class="suave">Sin tareas pendientes.</p>
      <?php else: ?><ul class="jugadas"><?php foreach ($tareas as $t) { echo itemTarea($t, $usuarios); } ?></ul><?php endif; ?>
      <?php if ($hechas): ?><p class="ayuda" style="margin-top:10px"><?= count($hechas) ?> hecha<?= count($hechas) === 1 ? '' : 's' ?>: <?= e(implode(' · ', array_column(array_slice($hechas, 0, 4), 'titulo'))) ?><?= count($hechas) > 4 ? '…' : '' ?></p><?php endif; ?>
      <details class="nueva-tarea"><summary><?= icono('mas', 15) ?>Nueva tarea</summary>
        <?= formNuevaTarea(['licitacion' => $l['codigo_externo']], $usuarios, $l['responsable_id'] !== null ? (int) $l['responsable_id'] : (int) $u['id']) ?>
      </details>
    </section>

    <section class="panel" id="documentos">
      <h2>Documentos</h2>
      <p class="ayuda" style="margin-top:4px">Bases, anexos, aclaraciones del foro y lo que vas a presentar. Solo los ve tu equipo.</p>
      <?php if ($documentos): ?>
      <ul class="lista-documentos">
        <?php foreach ($documentos as $d): ?>
          <li<?= $d['anulado'] ? ' class="anulado"' : '' ?>><?= icono('nota', 15) ?>
            <span><?php if ($d['anulado']): ?><span class="tachado"><?= e($d['nombre']) ?></span><?php else: ?><a href="documento.php?id=<?= $d['id'] ?>"><?= e($d['nombre']) ?></a><?php endif; ?>
              <small><?= e(TIPOS_DOCUMENTO[$d['tipo']]) ?> · <?= e(tamanoArchivo($d['bytes'])) ?> · <?= e(fechaCorta($d['created_at'], false)) ?><?= !empty($d['subido_por_nombre']) ? ' · ' . e($d['subido_por_nombre']) : '' ?> · <span class="doc-sha" title="SHA-256 <?= e($d['sha256']) ?>">SHA-256 <?= e(substr($d['sha256'], 0, 12)) ?>…</span></small>
              <?php if (!$d['anulado']): foreach ($validacionPorDoc[$d['id']] ?? [] as $vd): $mv = array_values(array_filter($vd['motivos'], static fn (array $m): bool => $m['severidad'] !== 'ok')); $mo = array_values(array_filter($vd['motivos'], static fn (array $m): bool => $m['severidad'] === 'ok')); ?>
                <span class="doc-validacion"><span class="pill <?= e($claseValidacion[$vd['estado']] ?? '') ?>"><?= e($vd['estado_nombre']) ?></span><?php if ($vd['requisito']): ?> <small>para «<?= e(mb_strimwidth($vd['requisito'], 0, 70, '…')) ?>»</small><?php endif; ?><?php if ($vd['vence']): ?> <small>· vence <?= e($vd['vence']) ?></small><?php endif; ?>
                  <?php foreach (array_slice($mv ?: $mo, 0, 3) as $m): ?><small class="doc-motivo"><?= e($m['texto']) ?><?php if (!empty($m['cita'])): ?> <q><?= e(mb_strimwidth($m['cita'], 0, 160, '…')) ?></q><?php endif; ?></small><?php endforeach; ?>
                  <small class="doc-regla">Regla <?= e($vd['regla_version']) ?> · cobertura <?= e($vd['cobertura']) ?><?= $vd['cobertura_puntaje'] !== null ? ' (' . e((string) $vd['cobertura_puntaje']) . ')' : '' ?> · coherencia <?= e($vd['coherencia']) ?></small></span>
              <?php endforeach; endif; ?></span>
            <?php if (!$d['anulado'] && $estadoDocs && $estadoDocs['disponible']): ?><?= sprintf($form('revalidar_documento', '#documentos'), 'form-en-linea') ?><input type="hidden" name="documento_id" value="<?= $d['id'] ?>"><?php if (($vx = $validacionPorDoc[$d['id']][0] ?? null) && $vx['item_id']): ?><input type="hidden" name="item_id" value="<?= (int) $vx['item_id'] ?>"><?php endif; ?><button class="btn-icono" type="submit" aria-label="Volver a validar <?= e($d['nombre']) ?>" title="Volver a validar"><?= icono('historial', 15) ?></button></form><?php endif; ?>
            <?php if (!$d['anulado']): ?><?= sprintf($form('retirar_documento', '#documentos'), 'form-en-linea') ?><input type="hidden" name="documento_id" value="<?= $d['id'] ?>"><button class="btn-icono" type="submit" aria-label="Retirar <?= e($d['nombre']) ?>" title="Retirar"><?= icono('no', 15) ?></button></form><?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
      <form method="post" action="oferta_accion.php" class="form" enctype="multipart/form-data"><?= campoCsrf() . $base ?><input type="hidden" name="accion" value="subir_documento"><input type="hidden" name="ancla" value="#documentos">
        <label class="campo"><span>Archivo</span><input type="file" name="archivo" required accept=".pdf,.docx,.xlsx,.png,.jpg,.jpeg"><small>PDF, Word, Excel, PNG o JPG; hasta 20 MB.</small></label>
        <label class="campo"><span>Tipo</span><select name="tipo"><?php foreach (TIPOS_DOCUMENTO as $k => $r): ?><option value="<?= e($k) ?>"<?= $k === 'bases' ? ' selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?></select></label>
        <?php if ($porClase['requisito']): ?><label class="campo"><span>Requisito que acredita</span><select name="item_id"><option value="">— Ninguno (bases, anexos de referencia…)</option><?php foreach ($porClase['requisito'] as $rq): ?><option value="<?= $rq['id'] ?>"><?= e(mb_strimwidth($rq['titulo'], 0, 90, '…')) ?><?= $rq['excluyente'] ? ' (excluyente)' : '' ?></option><?php endforeach; ?></select><small>Se valida si lo cubre, si está vigente al cierre y si es coherente con lo que declares.</small></label><?php endif; ?>
        <div class="campos2">
          <label class="campo"><span>Vence (si aplica)</span><input type="date" name="vence"></label>
          <label class="campo"><span>Emitido el (si aplica)</span><input type="date" name="emitido"></label>
        </div>
        <div><button class="btn chico" type="submit"><?= icono('descargar', 15) ?>Subir</button></div>
      </form>
    </section>

    <section class="panel" id="bitacora">
      <h2><?= icono('historial', 18) ?>Bitácora</h2>
      <p class="ayuda" style="margin-top:4px">Todo lo que se hizo en esta oferta, también por tu agente. Si algo no te sirve, deshazlo.</p>
      <?php if (!$bitacora): ?><p class="suave" style="margin-top:10px">Aún no hay cambios.</p>
      <?php else: ?>
        <ul class="actividad-lista">
          <?php foreach ($bitacora as $a): ?>
            <li class="<?= $a['deshecha_at'] ? 'deshecha' : '' ?>"><span class="actividad-quien<?= $a['origen'] === 'claude' ? ' es-claude' : '' ?>"><?= e(textoAutor($a['usuario'], $a['origen'])) ?></span>
              <span><?= e(textoActividadFila($a)) ?></span>
              <small><?= e(fechaCorta($a['created_at'])) ?><?= $a['deshecha_at'] ? ' · deshecho' : '' ?></small>
              <?php if (sePuedeDeshacer($a)): ?><?= sprintf($form('deshacer', '#bitacora'), 'form-en-linea') ?><input type="hidden" name="actividad_id" value="<?= (int) $a['id'] ?>"><button class="btn-enlace" type="submit">Deshacer</button></form><?php endif; ?></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
  </aside>
</div>
<?php shellFin();
