<?php
/**
 * Piezas visuales de las tareas (cuenta, carpeta de oferta y página Tareas): una tarea con sus acciones y el formulario
 * de tarea nueva. Se cargan después de vistas.php, vistas_cuentas.php y tareas.php. Los formularios van a
 * cuentas_accion.php y vuelven a la página de origen.
 */

/**
 * Una tarea pendiente o cerrada, con "Hecha", editar y cancelar. $contexto muestra a qué cuenta o licitación
 * pertenece (en la lista general); $enPausa marca las de contacto durante la ventana de silencio.
 */
function itemTarea(array $t, array $usuarios, bool $contexto = false, bool $enPausa = false): string
{
    $hoy = date('Y-m-d');
    $atrasada = $t['estado'] === 'pendiente' && $t['fecha'] !== null && $t['fecha'] < $hoy;
    $volver = '<input type="hidden" name="volver" value="' . e(volverAqui()) . '">';
    $id = '<input type="hidden" name="tarea_id" value="' . (int) $t['id'] . '">';
    ob_start(); ?>
    <li class="jugada tarea<?= $enPausa ? ' en-pausa' : '' ?><?= $t['estado'] !== 'pendiente' ? ' cerrada' : '' ?>">
      <div class="jugada-cab">
        <?php if ($t['origen'] === 'claude'): ?><span class="pill violeta" title="La creó Claude"><?= icono('rayo', 13) ?>Claude</span><?php endif; ?>
        <?php if ($enPausa): ?><span class="pill violeta"><?= icono('candado', 13) ?>En pausa hasta la adjudicación</span><?php endif; ?>
        <?php if ($t['estado'] === 'hecha'): ?><span class="pill verde"><?= icono('si', 13) ?>Hecha</span><?php elseif ($t['estado'] === 'cancelada'): ?><span class="pill">Cancelada</span><?php endif; ?>
      </div>
      <strong class="jugada-titulo<?= $t['estado'] === 'cancelada' ? ' tachado' : '' ?>"><?= e($t['titulo']) ?></strong>
      <div class="jugada-meta">
        <span class="<?= $atrasada ? 'atrasada' : '' ?>"><?= icono('calendario', 14) ?><?= e(textoPlazoTarea($t['fecha'])) ?></span>
        <span><?= icono('cuenta', 14) ?><?= e($t['responsable'] ?? 'Sin responsable') ?></span>
        <?php if ($contexto && !empty($t['licitacion_codigo'])): ?><span><?= icono('nota', 14) ?><a href="oferta.php?codigo=<?= e(rawurlencode($t['licitacion_codigo'])) ?>"><?= e($t['licitacion_codigo']) ?></a></span>
        <?php elseif ($contexto && !empty($t['organismo_codigo'])): ?><span><?= icono('edificio', 14) ?><a href="plan_cuenta.php?codigo=<?= e(rawurlencode($t['organismo_codigo'])) ?>"><?= e(nombrePropio($t['organismo_nombre'])) ?></a></span><?php endif; ?>
      </div>
      <?php if ($t['detalle']): ?><p class="jugada-detalle"><?= e($t['detalle']) ?></p><?php endif; ?>
      <?php if ($t['resultado']): ?><p class="jugada-detalle"><strong>Resultado:</strong> <?= e($t['resultado']) ?></p><?php endif; ?>
      <div class="jugada-acciones">
        <?php if ($t['estado'] === 'pendiente'): ?>
          <?php if (!$enPausa): ?>
          <form method="post" action="cuentas_accion.php" class="form-en-linea"><?= campoCsrf() . $volver . $id ?>
            <input type="hidden" name="accion" value="actualizar_tarea"><input type="hidden" name="estado" value="hecha">
            <input type="text" name="resultado" maxlength="500" placeholder="Resultado (opcional)" aria-label="Resultado">
            <button class="btn chico suave" type="submit"><?= icono('si', 15) ?>Hecha</button></form>
          <?php endif; ?>
          <details class="jugada-mas"><summary>Editar o reprogramar</summary>
            <form method="post" action="cuentas_accion.php" class="form"><?= campoCsrf() . $volver . $id ?>
              <input type="hidden" name="accion" value="actualizar_tarea">
              <label class="campo"><span>Qué hay que hacer</span><input type="text" name="titulo" maxlength="200" required value="<?= e($t['titulo']) ?>"></label>
              <label class="campo"><span>Detalle</span><input type="text" name="detalle" maxlength="1000" value="<?= e($t['detalle'] ?? '') ?>"></label>
              <div class="campos2">
                <label class="campo"><span>Fecha</span><input type="date" name="fecha" value="<?= e($t['fecha'] ?? '') ?>"></label>
                <label class="campo"><span>Responsable</span><?= selectorResponsable($usuarios, $t['responsable_id']) ?></label>
              </div>
              <div><button class="btn chico" type="submit">Guardar cambios</button></div></form>
            <?= formAccionCuenta('actualizar_tarea', ['tarea_id' => $t['id'], 'estado' => 'cancelada'], 'Cancelar tarea', 'btn chico texto peligro') ?>
          </details>
        <?php else: ?>
          <?= formAccionCuenta('actualizar_tarea', ['tarea_id' => $t['id'], 'estado' => 'pendiente'], 'Reabrir', 'btn chico texto') ?>
        <?php endif; ?>
      </div>
    </li>
    <?php
    return (string) ob_get_clean();
}

/** Formulario de tarea nueva. $ocultos: codigo (cuenta) o licitacion (código) a la que pertenece. */
function formNuevaTarea(array $ocultos, array $usuarios, ?int $responsable): string
{
    $campos = '<input type="hidden" name="accion" value="crear_tarea"><input type="hidden" name="volver" value="' . e(volverAqui()) . '">';
    foreach ($ocultos as $k => $v) {
        $campos .= '<input type="hidden" name="' . e($k) . '" value="' . e((string) $v) . '">';
    }
    ob_start(); ?>
    <form method="post" action="cuentas_accion.php" class="form form-tarea"><?= campoCsrf() . $campos ?>
      <label class="campo"><span>Qué hay que hacer</span><input type="text" name="titulo" maxlength="200" required placeholder="Ej.: Pedir el certificado de vigencia"></label>
      <div class="campos2">
        <label class="campo"><span>Para cuándo</span><input type="date" name="fecha" value="<?= e(date('Y-m-d', strtotime('+3 days'))) ?>"></label>
        <label class="campo"><span>Responsable</span><?= selectorResponsable($usuarios, $responsable) ?></label>
      </div>
      <label class="campo"><span>Detalle <small>(opcional)</small></span><input type="text" name="detalle" maxlength="1000"></label>
      <div><button class="btn primario" type="submit"><?= icono('mas', 16) ?>Agregar tarea</button></div>
    </form>
    <?php
    return (string) ob_get_clean();
}
