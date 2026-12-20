<?php
/**
 * Perfil comercial con etiquetas (editable por administradores), vista previa en vivo del efecto
 * de los cambios y métricas de calibración a partir del feedback del equipo.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require_once __DIR__ . '/../../config/perfil_form.php';
require_once __DIR__ . '/../../config/inteligencia.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$esAdmin = $u['rol'] === 'admin';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verificarCsrf();
    if (!$esAdmin) {
        flash('error', 'Solo un administrador de la cuenta puede cambiar el perfil.');
        redirigir('panel/perfil.php');
    }
    try {
        guardarPerfil($cuenta, perfilDesdeFormulario($_POST));
        guardarRutEmpresa($cuenta, is_string($_POST['rut_empresa'] ?? null) ? $_POST['rut_empresa'] : null);
        $r = recalcularAfinidadCuenta($cuenta, true);
        // El mercado (competidores, compradores, vencimientos) se recalcula en segundo plano; si no se puede, lo toma el cron.
        lanzarEnSegundoPlano('calcular_mercado.php', ['--cuenta=' . $cuenta], 'mercado.log');
        flash('ok', "Perfil guardado. Ahora hay {$r['sobre_umbral']} licitaciones abiertas que calzan sobre tu umbral en total ({$r['oportunidades']} coinciden con tus servicios). En Oportunidades verás como «Por revisar» solo las que aún no decidiste.");
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    }
    redirigir('panel/perfil.php');
}

$perfil = cargarPerfil($cuenta) ?? ['servicios' => [], 'terminos_genericos' => [], 'rubros_unspsc' => [], 'exclusiones' => [],
    'capacidades' => [], 'regiones' => [], 'sectores' => [], 'monto_min_clp' => null, 'monto_max_clp' => null, 'umbral' => 50, 'version' => 0];
$sectoresDisponibles = getDB()->query("SELECT DISTINCT sector FROM licitaciones WHERE origen = 'chilecompra' AND sector IS NOT NULL AND sector <> '' ORDER BY sector")->fetchAll(PDO::FETCH_COLUMN);
$cal = metricasCalibracion($cuenta);
$vp = $perfil['servicios'] ? vistaPreviaPerfil($cuenta, $perfil) : null;
$des = $esAdmin ? '' : ' disabled';

/** Editor de etiquetas: sin JavaScript queda el textarea (una por línea). */
function editorEtiquetas(string $campo, string $titulo, array $valores, string $ayuda, string $placeholder, string $variante, bool $editable): string
{
    $id = 'ed-' . $campo;
    ob_start(); ?>
    <div class="campo">
      <span id="<?= $id ?>-l"><?= e($titulo) ?></span>
      <div class="editor-chips <?= e($variante) ?>" data-editor="<?= e($campo) ?>" data-editable="<?= $editable ? '1' : '0' ?>" hidden>
        <input type="text" placeholder="<?= e($placeholder) ?>" aria-labelledby="<?= $id ?>-l"<?= $editable ? '' : ' disabled' ?>>
      </div>
      <textarea name="<?= e($campo) ?>" id="<?= $id ?>" rows="4" data-fuente="<?= e($campo) ?>" aria-labelledby="<?= $id ?>-l"<?= $editable ? '' : ' disabled' ?>><?= e(implode("\n", $valores)) ?></textarea>
      <small><?= e($ayuda) ?></small>
    </div>
    <?php
    return (string) ob_get_clean();
}

shellInicio('perfil', 'Perfil de empresa', $u);
?>
<?= cabeceraConfiguracion('perfil', $u, 'Perfil de <b>tu empresa</b>', 'Lo que ' . $u['cuenta'] . ' vende, dónde y por cuánto. Con esto se calcula la afinidad de cada licitación; a la derecha ves si está acertando.') ?>
<?php if (!$esAdmin): ?><div class="aviso"><?= icono('info', 18) ?><div>Puedes ver el perfil; para cambiarlo pide ayuda a un administrador de la cuenta.</div></div><?php endif; ?>

<div class="grilla2 grilla-ajustes">
  <form class="panel form" method="post" id="form-perfil" data-cargando data-vista-previa="<?= e(url('panel/perfil_vista_previa.php')) ?>">
    <?= campoCsrf() ?>
    <section class="seccion-form">
      <h2 class="titulo-seccion"><span class="seccion-icono"><?= icono('perfil', 19) ?></span>Qué vendes</h2>
      <p>Escribe un término y presiona Enter. Frases concretas funcionan mejor que palabras sueltas.</p>
      <?= editorEtiquetas('servicios', 'Servicios y temas', $perfil['servicios'],
          'Se buscan en el título, en lo que piden comprar y en la descripción. “Campaña publicitaria” es mejor que “campaña” (sin tildes, “campaña” y “campana” se confunden).',
          'Ej.: marketing digital', '', $esAdmin) ?>
      <?= editorEtiquetas('terminos_genericos', 'Palabras de apoyo', $perfil['terminos_genericos'] ?? [],
          'Palabras como “curso” o “taller”: suman solo si la licitación también menciona uno de tus servicios.', 'Ej.: capacitación', 'genericos', $esAdmin) ?>
      <?= editorEtiquetas('rubros_unspsc', 'Rubros (códigos UNSPSC)', $perfil['rubros_unspsc'],
          'Prefijos numéricos de la clasificación de ChileCompra, p. ej. 8210 (publicidad). Los ves en “Qué piden” de cada ficha.', 'Ej.: 8210', 'rubros', $esAdmin) ?>
    </section>
    <section class="seccion-form">
      <h2 class="titulo-seccion"><span class="seccion-icono"><?= icono('no', 19) ?></span>Qué no te interesa</h2>
      <?= editorEtiquetas('exclusiones', 'Exclusiones', $perfil['exclusiones'],
          'Si una licitación menciona alguno de estos términos, se descarta y se explica por qué.', 'Ej.: construcción', 'exclusiones', $esAdmin) ?>
    </section>
    <section class="seccion-form">
      <h2 class="titulo-seccion"><span class="seccion-icono"><?= icono('mapa', 19) ?></span>Dónde y por cuánto</h2>
      <fieldset class="campo"><legend>Regiones que atiendes <small class="ayuda">— ninguna marcada = todo Chile</small></legend>
        <div class="opciones">
          <?php foreach (REGIONES_CHILE as $r): ?>
            <label><input type="checkbox" name="regiones[]" value="<?= e($r) ?>"<?= in_array($r, $perfil['regiones'], true) ? ' checked' : '' ?><?= $des ?>><span><?= e($r) ?></span></label>
          <?php endforeach; ?>
        </div></fieldset>
      <?php if ($sectoresDisponibles): ?>
      <fieldset class="campo"><legend>Sectores que prefieres <small class="ayuda">— ninguno = todos</small></legend>
        <div class="opciones">
          <?php foreach ($sectoresDisponibles as $s): ?>
            <label><input type="checkbox" name="sectores[]" value="<?= e($s) ?>"<?= in_array($s, $perfil['sectores'], true) ? ' checked' : '' ?><?= $des ?>><span><?= e($s) ?></span></label>
          <?php endforeach; ?>
        </div></fieldset>
      <?php endif; ?>
      <div class="campos2">
        <label class="campo"><span>Monto mínimo (CLP)</span><input type="text" inputmode="numeric" name="monto_min_clp" data-miles value="<?= $perfil['monto_min_clp'] !== null ? e(number_format($perfil['monto_min_clp'], 0, ',', '.')) : '' ?>" placeholder="Sin mínimo"<?= $des ?>></label>
        <label class="campo"><span>Monto máximo (CLP)</span><input type="text" inputmode="numeric" name="monto_max_clp" data-miles value="<?= $perfil['monto_max_clp'] !== null ? e(number_format($perfil['monto_max_clp'], 0, ',', '.')) : '' ?>" placeholder="Sin máximo"<?= $des ?>></label>
      </div>
    </section>
    <section class="seccion-form">
      <h2 class="titulo-seccion"><span class="seccion-icono"><?= icono('objetivo', 19) ?></span>Lo que te diferencia</h2>
      <?= editorEtiquetas('capacidades', 'Capacidades y herramientas', $perfil['capacidades'],
          'Suman hasta 10 puntos si aparecen en la licitación o en sus criterios de evaluación.', 'Ej.: HubSpot', 'capacidades', $esAdmin) ?>
    </section>
    <section class="seccion-form">
      <h2 class="titulo-seccion"><span class="seccion-icono"><?= icono('edificio', 19) ?></span>Tu empresa en Mercado Público</h2>
      <label class="campo"><span>RUT de la empresa</span>
        <input type="text" name="rut_empresa" value="<?= e($perfil['rut_empresa'] ?? '') ?>" placeholder="76.123.456-7" autocomplete="off" inputmode="text" maxlength="14"<?= $des ?>>
        <small>Opcional. Con él mostramos tu historial real de ofertas y adjudicaciones, tu relación con cada comprador y cuántas veces te enfrentaste a cada competidor. Sale de los datos públicos de ChileCompra.</small></label>
    </section>
    <section class="seccion-form">
      <h2 class="titulo-seccion"><span class="seccion-icono"><?= icono('radar', 19) ?></span>Desde cuándo es una oportunidad</h2>
      <div class="campo">
        <span id="umbral-l">Puntaje mínimo</span>
        <div class="deslizador"><input type="range" name="umbral" min="20" max="90" step="5" value="<?= (int) $perfil['umbral'] ?>" aria-labelledby="umbral-l"<?= $des ?>><output><?= (int) $perfil['umbral'] ?></output></div>
        <small>Las licitaciones desde este puntaje aparecen en “Por revisar” y generan alertas. Más bajo = más resultados y más ruido.</small>
      </div>
    </section>
    <?php if ($esAdmin): ?>
      <div class="barra-guardar">
        <span class="suave" data-estado-cambios style="font-size:14px">Versión <?= (int) $perfil['version'] ?> guardada</span>
        <button class="btn primario" type="submit" data-texto-cargando="Guardando…">Guardar y recalcular</button>
      </div>
    <?php endif; ?>
  </form>

  <aside class="pegajoso">
    <section class="panel vista-previa" id="vista-previa" aria-live="polite">
      <div class="panel-cab"><div><h2>Vista previa</h2><p>Total de licitaciones abiertas que calzan sobre tu umbral con este perfil. No es lo mismo que «Por revisar» en Oportunidades, que descuenta las que ya decidiste.</p></div></div>
      <?php if ($vp): ?>
        <div><span class="cifra" data-vp="sobre"><?= $vp['sobre_umbral'] ?></span> <span class="delta" data-vp="delta"></span></div>
        <p class="suave" style="font-size:13.5px;margin-top:4px" data-vp="detalle">sobre tu umbral · <?= $vp['coinciden'] ?> coinciden con tus servicios, de <?= number_format($vp['abiertas'], 0, ',', '.') ?> abiertas</p>
        <ol data-vp="top"><?php foreach ($vp['top'] as $t): ?><li><a href="licitacion.php?codigo=<?= e(rawurlencode($t['codigo'])) ?>"><?= e(mb_strimwidth(tituloLegible($t['nombre']), 0, 80, '…')) ?></a> <span class="tenue">· <?= (int) $t['score'] ?> pts</span></li><?php endforeach; ?></ol>
      <?php else: ?>
        <p class="suave" data-vp="detalle">Agrega tus servicios para ver cuántas licitaciones calzan.</p>
      <?php endif; ?>
    </section>

    <section class="panel">
      <h2>¿Está acertando?</h2>
      <p class="suave" style="font-size:13.5px;margin:4px 0 12px">Según lo que tu equipo marcó como “Me sirve” o “No aplica” (<?= (int) $cal['revisadas'] ?> revisadas).</p>
      <?php if (!$cal['por_tramo']): ?>
        <p class="suave" style="font-size:14px">Aún no hay suficientes marcas. Revisa algunas en <a href="oportunidades.php">Oportunidades</a> y aquí verás si el puntaje acierta.</p>
      <?php else: ?>
        <?php foreach (['70-100' => 'Afinidad alta', '50-69' => 'Afinidad media', '0-49' => 'Afinidad baja'] as $tramo => $rotulo): $t = $cal['por_tramo'][$tramo] ?? null;
            if (!$t) { continue; } ?>
          <div style="margin-bottom:12px">
            <div style="display:flex;justify-content:space-between;font-size:14px"><span><?= $rotulo ?></span><strong><?= $t['precision'] ?> % le sirven</strong></div>
            <div class="barra-avance"><div style="width:<?= (int) $t['precision'] ?>%"></div></div>
            <small class="tenue"><?= $t['relevantes'] ?> sí · <?= $t['no_relevantes'] ?> no</small>
          </div>
        <?php endforeach; ?>
        <p class="ayuda">Si en afinidad alta hay muchos “No aplica”, agrega exclusiones o afina los servicios. Si reportan omisiones, faltan servicios o rubros.</p>
      <?php endif; ?>
      <?php if ($cal['motivos']): ?>
        <h3 style="margin-top:14px">Por qué no aplican</h3>
        <div class="chips" style="margin-top:8px"><?php foreach ($cal['motivos'] as $m): ?><span class="pill"><?= e(MOTIVOS_NO_RELEVANTE[$m['motivo']] ?? 'Sin motivo') ?> · <?= (int) $m['n'] ?></span><?php endforeach; ?></div>
      <?php endif; ?>
    </section>

    <section class="panel">
      <h2>Omisiones reportadas</h2>
      <?php if (!$cal['omisiones']): ?>
        <p class="suave" style="font-size:14px;margin-top:6px">Ninguna. Si una licitación que te interesa no aparece, búscala en <a href="buscar.php">Buscar</a> y repórtala.</p>
      <?php else: ?>
        <ul class="lista-plana">
          <?php foreach ($cal['omisiones'] as $o): ?>
            <li><a href="licitacion.php?codigo=<?= e(rawurlencode($o['codigo_externo'])) ?>"><?= e(mb_strimwidth(tituloLegible($o['nombre']), 0, 70, '…')) ?></a> — <?= (int) $o['score_al_decidir'] ?> pts<?= (int) $o['score_al_decidir'] < (int) $perfil['umbral'] ? ' <span class="pill ambar">bajo tu umbral</span>' : '' ?></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
  </aside>
</div>
<?php shellFin(['panel.js', 'perfil.js']);
