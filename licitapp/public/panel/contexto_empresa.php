<?php
/**
 * Configuración → Contexto de la empresa (incremento 8, migración 049): quién es la empresa y qué ha hecho (historia,
 * hitos, líneas, obras, certificaciones, cobertura, tamaño, experiencia, reconocimientos), cada dato con su fuente.
 * Es lo que cita el borrador de propuesta comercial. Los datos de demostración se rotulan y se pueden borrar en bloque.
 * Ver: todos; agregar y borrar: administradores.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require_once __DIR__ . '/../../config/expediente.php';
require_once __DIR__ . '/../../config/contexto_empresa.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$esAdmin = $u['rol'] === 'admin';
$disponible = contextoEmpresaDisponible();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verificarCsrf();
    try {
        if (!$esAdmin) {
            throw new InvalidArgumentException('Solo un administrador de la cuenta puede cambiar el contexto de la empresa.');
        }
        $txt = static fn (string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
        switch ($txt('accion')) {
            case 'agregar':
                $e = guardarEntradaContexto($cuenta, array_map(static fn ($v): string => is_string($v) ? $v : '', array_intersect_key($_POST,
                    array_flip(['seccion', 'titulo', 'detalle', 'anio', 'entidad', 'etiquetas', 'fuente_titulo', 'fuente_url', 'fuente_pagina', 'fuente_cita', 'fuente_fecha']))), autorPanel($u));
                flash('ok', 'Agregado a «' . $e['seccion_nombre'] . '»: ' . $e['titulo'] . '.' . ($e['con_fuente'] ? '' : ' Ojo: sin fuente, la propuesta lo marcará para revisar.'));
                break;
            case 'borrar':
                borrarEntradaContexto($cuenta, (int) $txt('id'));
                flash('ok', 'Dato borrado.');
                break;
            case 'borrar_demo':
                $n = 0;
                foreach (array_unique(array_filter(array_column(array_filter(contextoEmpresa($cuenta), static fn (array $e): bool => $e['es_demo']), 'lote_demo'))) as $lote) {
                    $n += borrarLoteDemoContexto((string) $lote, $cuenta);
                }
                flash('ok', $n ? "Se borraron $n datos de demostración. Los datos reales de la empresa no se tocaron." : 'No había datos de demostración.');
                break;
            default:
                throw new InvalidArgumentException('Acción desconocida.');
        }
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    }
    redirigir('panel/contexto_empresa.php');
}

$porSeccion = $disponible ? contextoEmpresaPorSeccion($cuenta) : [];
$todas = array_merge(...array_values($porSeccion ?: [[]]));
$hayDemo = contextoTieneDemo($todas);
$lotes = array_values(array_unique(array_filter(array_column(array_filter($todas, static fn (array $e): bool => $e['es_demo']), 'lote_demo'))));
$des = $esAdmin ? '' : ' disabled';

shellInicio('contexto', 'Contexto de la empresa', $u);
?>
<?= cabeceraConfiguracion('contexto', $u, 'Contexto de <b>tu empresa</b>', 'Quién es ' . $u['cuenta'] . ' y qué ha hecho, cada dato con su fuente. Con esto el borrador de propuesta comercial argumenta frente a los criterios de cada licitación.') ?>
<?php if (!$disponible): ?>
  <div class="aviso"><?= icono('info', 18) ?><div>Esta sección aún no está activada: falta aplicar la migración 049 (sql/049_contexto_empresa_propuesta_comercial.sql).</div></div>
<?php else: ?>
<?php if ($hayDemo): ?>
  <div class="aviso"><?= icono('info', 18) ?><div><strong>Perfil ficticio de demostración.</strong> Los datos rotulados «ficticio · demo» describen una empresa inventada para mostrar la funcionalidad; no son de una empresa real.
    Para quitarlos: el botón de abajo, <code>php bin/demo_contexto_empresa.php --borrar --cuenta=<?= $cuenta ?></code> o
    <code>DELETE FROM empresa_contexto WHERE es_demo = 1<?= $lotes ? " AND lote_demo = '" . e($lotes[0]) . "'" : '' ?> AND account_id = <?= $cuenta ?></code>. Los datos reales que agregues no se tocan.
    <?php if ($esAdmin): ?><form method="post" class="form-en-linea" style="margin-top:8px"><?= campoCsrf() ?><input type="hidden" name="accion" value="borrar_demo">
      <button class="btn chico texto peligro" type="submit">Borrar los datos de demostración</button></form><?php endif; ?></div></div>
<?php endif; ?>
<div class="grilla2 grilla-ajustes">
  <div>
    <?php if (!$todas): ?><section class="panel"><p class="suave">Aún no hay datos. Agrega obras, certificaciones y cifras con su fuente (certificado del mandante, informe anual, registro MOP…).</p></section><?php endif; ?>
    <?php foreach (SECCIONES_CONTEXTO as $sec => $rotulo): if (empty($porSeccion[$sec])) continue; ?>
    <section class="panel" id="sec-<?= e($sec) ?>">
      <h2><?= e($rotulo) ?> <small class="suave">· <?= count($porSeccion[$sec]) ?></small></h2>
      <ul class="lista-documentos">
        <?php foreach ($porSeccion[$sec] as $x): ?>
        <li><?= icono($sec === 'certificacion' ? 'ok' : 'nota', 15) ?>
          <span><span><strong><?= e($x['titulo']) ?></strong><?= $x['anio'] ? ' · ' . (int) $x['anio'] : '' ?><?= $x['entidad'] ? ' · ' . e($x['entidad']) : '' ?><?php if ($x['es_demo']): ?> <span class="pill ambar">ficticio · demo</span><?php endif; ?></span>
            <?php if ($x['detalle']): ?><small><?= e(mb_strimwidth($x['detalle'], 0, 300, '…')) ?></small><?php endif; ?>
            <small>Fuente: <?= $x['con_fuente'] ? ($x['fuente_url'] ? '<a href="' . e($x['fuente_url']) . '" target="_blank" rel="noopener noreferrer">' . e($x['fuente_titulo'] ?: $x['fuente_url']) . '</a>' : e((string) $x['fuente_titulo']))
              . ($x['fuente_pagina'] ? ', p. ' . e($x['fuente_pagina']) : '') : '<span class="rojo">sin fuente</span>' ?></small>
            <?php if ($x['etiquetas']): ?><small>Calza con: <?= e(implode(' · ', $x['etiquetas'])) ?></small><?php endif; ?></span>
          <?php if ($esAdmin): ?><form method="post" class="form-en-linea"><?= campoCsrf() ?><input type="hidden" name="accion" value="borrar"><input type="hidden" name="id" value="<?= $x['id'] ?>">
            <button class="btn-icono" type="submit" aria-label="Borrar <?= e($x['titulo']) ?>" title="Borrar"><?= icono('no', 15) ?></button></form><?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endforeach; ?>
  </div>
  <aside>
    <form class="panel form" method="post" id="agregar">
      <?= campoCsrf() ?><input type="hidden" name="accion" value="agregar">
      <h2>Agregar un dato</h2>
      <p class="ayuda">Sin fuente no hay argumento: la propuesta cita la fuente de cada dato.</p>
      <label class="campo"><span>Sección</span><select name="seccion"<?= $des ?>><?php foreach (SECCIONES_CONTEXTO as $k => $r): ?><option value="<?= e($k) ?>"><?= e($r) ?></option><?php endforeach; ?></select></label>
      <label class="campo"><span>Título</span><input type="text" name="titulo" maxlength="300" required<?= $des ?> placeholder="Ej.: Conservación de veredas, Talca (2023)"></label>
      <label class="campo"><span>Detalle <small>(opcional)</small></span><textarea name="detalle" rows="3" maxlength="4000"<?= $des ?>></textarea></label>
      <div class="campos2">
        <label class="campo"><span>Año</span><input type="number" name="anio" min="1800" max="2100"<?= $des ?>></label>
        <label class="campo"><span>Mandante o entidad</span><input type="text" name="entidad" maxlength="200"<?= $des ?>></label>
      </div>
      <label class="campo"><span>Palabras con que calza <small>(separadas por coma)</small></span><input type="text" name="etiquetas" maxlength="600"<?= $des ?> placeholder="Ej.: veredas, pavimentos, conservación"></label>
      <label class="campo"><span>Fuente</span><input type="text" name="fuente_titulo" maxlength="300"<?= $des ?> placeholder="Ej.: Certificado de recepción del mandante"></label>
      <div class="campos2">
        <label class="campo"><span>URL <small>(opcional)</small></span><input type="url" name="fuente_url" maxlength="500"<?= $des ?>></label>
        <label class="campo"><span>Página</span><input type="text" name="fuente_pagina" maxlength="40"<?= $des ?>></label>
      </div>
      <div><button class="btn primario chico" type="submit"<?= $des ?>><?= icono('mas', 15) ?>Agregar</button></div>
    </form>
  </aside>
</div>
<?php endif; ?>
<?php shellFin();
