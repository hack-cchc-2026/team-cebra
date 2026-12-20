<?php
/**
 * Expediente de una cuenta objetivo, en pestañas (?vista=):
 *   · Resumen (por defecto): tareas pendientes (las de contacto en pausa durante la
 *     ventana de silencio), sugeridas, la cuenta (etapa, responsable, objetivo y meta), cómo evalúa este
 *     comprador, por qué es cuenta objetivo, señales, Compras Ágiles y contratos por vencer.
 *   · Bitácora: registrar notas, reuniones, llamadas y correos; la línea de tiempo con todo lo ocurrido y el registro
 *     de cambios (quién hizo qué, también Claude).
 *   · Contactos · Documentos · Licitaciones (las del organismo que sigues en Seguimiento).
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require __DIR__ . '/../../config/senales.php';
require __DIR__ . '/../../config/vistas_mercado.php';
require __DIR__ . '/../../config/vistas_cuentas.php';
require_once __DIR__ . '/../../config/tareas.php';
require_once __DIR__ . '/../../config/vistas_tareas.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$codigo = is_string($_GET['codigo'] ?? null) ? mb_substr(trim($_GET['codigo']), 0, 20) : '';
$vista = is_string($_GET['vista'] ?? null) && isset(PESTANAS_EXPEDIENTE[$_GET['vista']]) ? $_GET['vista'] : 'resumen';
$puntajes = puntajeCuentas($cuenta);
$plan = $codigo !== '' ? planCuenta($cuenta, $codigo, $puntajes) : null;

/** Señales abiertas de un comprador, con «Es esta: pasar a Interesa» si ya publicó la licitación y «Descartar». */
function listaSenalesPlan(array $senales): string
{
    ob_start(); ?>
        <ul class="proximos-avisos">
          <?php foreach ($senales as $sn): ?><li><span class="proximo-cuando"><?= $sn['origen'] === 'contrato' ? 'Contrato por vencer' : 'Señal del equipo' ?><?= $sn['fecha_estimada'] ? ' · ' . e(fechaCorta($sn['fecha_estimada'], false)) : '' ?></span>
            <strong><?= e(mb_strimwidth(tituloLegible($sn['titulo']), 0, 80, '…')) ?></strong>
            <?php if ($sn['candidata']): ?><small>Ya publicó <a href="licitacion.php?codigo=<?= e(rawurlencode($sn['candidata']['codigo_externo'])) ?>"><?= e($sn['candidata']['codigo_externo']) ?></a>: ¿es la que esperabas?</small>
              <?= formAccionCuenta('convertir_senal', ['senal_id' => $sn['id'], 'licitacion' => $sn['candidata']['codigo_externo']], icono('flecha', 14) . 'Es esta: pasar a Interesa', 'btn chico primario') ?><?php endif; ?>
            <?= formAccionCuenta('estado_senal', ['senal_id' => $sn['id'], 'estado' => 'descartada'], 'Descartar', 'btn-enlace tenue') ?></li><?php endforeach; ?>
        </ul>
    <?php
    return (string) ob_get_clean();
}

if ($plan === null) {
    $nombre = $codigo !== '' ? nombreOrganismo($codigo) : null;
    http_response_code($nombre === null ? 404 : 200);
    shellInicio('cuentas', $nombre !== null ? nombrePropio($nombre) : 'Cuenta no encontrada', $u); ?>
    <a class="volver" href="cuentas_objetivo.php"><?= icono('atras', 16) ?>Cuentas objetivo</a>
    <div class="vacio"><span class="vacio-icono"><?= icono('objetivo', 28) ?></span>
      <?php if ($nombre === null): ?><h2>No encontramos ese comprador</h2><a class="btn" href="cuentas_objetivo.php">Ver cuentas objetivo<?= icono('flecha', 16) ?></a>
      <?php else: $sugerido = $puntajes[$codigo]['nivel_sugerido'] ?? 2; ?>
        <h2><?= e(nombrePropio($nombre)) ?> no es cuenta objetivo</h2>
        <p>Agrégala para darle un responsable, tareas, un expediente y la ventana de silencio automática.</p>
        <form method="post" action="cuentas_accion.php" class="form-en-linea agregar-cuenta"><?= campoCsrf() ?>
          <input type="hidden" name="accion" value="guardar_cuenta"><input type="hidden" name="volver" value="<?= e(volverAqui()) ?>"><input type="hidden" name="codigo" value="<?= e($codigo) ?>">
          <input type="hidden" name="nivel" value="<?= (int) $sugerido ?>">
          <button class="btn primario" type="submit"><?= icono('mas', 16) ?>Agregar como cuenta objetivo</button></form>
      <?php endif; ?></div>
    <?php $senalesSueltas = $nombre !== null ? senalesAbiertas($cuenta, $codigo) : [];
    if ($senalesSueltas): ?>
    <section class="panel">
      <h2>Señales</h2>
      <p class="ayuda" style="margin-top:4px">Negocio probable antes de que se publique la licitación. Cuando el organismo publica una que puede ser la esperada, confírmala aquí y pasa a Interesa en <a href="seguimiento.php">Seguimiento</a>.</p>
      <?= listaSenalesPlan($senalesSueltas) ?>
    </section>
    <?php endif; ?>
    <?php shellFin();
    exit;
}

$c = $plan['cuenta'];
$p = $plan['puntaje'];
$usuarios = usuariosDeCuenta($cuenta);
$enSilencio = (bool) $plan['silencio'];
$hoy = date('Y-m-d');
$campoVolver = '<input type="hidden" name="volver" value="' . e(volverAqui()) . '">';
$campoCodigo = '<input type="hidden" name="codigo" value="' . e($c['organismo_codigo']) . '">';
$nombre = nombrePropio($c['organismo_nombre']);
$contactos = contactosCuenta($cuenta, $c['id']);
$documentos = documentosCuenta($cuenta, $c['id']);
$licitaciones = licitacionesDeCuenta($cuenta, $c['organismo_codigo']);
$conteos = ['contactos' => count($contactos), 'licitaciones' => count($licitaciones),
    'documentos' => count(array_filter($documentos, static fn (array $d): bool => !$d['anulado']))];
$urlVista = static fn (string $v, array $extra = []): string => 'plan_cuenta.php?' . http_build_query(['codigo' => $c['organismo_codigo']] + ($v === 'resumen' ? [] : ['vista' => $v]) + $extra);

shellInicio('cuentas', $nombre, $u);
?>
<a class="volver" href="cuentas_objetivo.php"><?= icono('atras', 16) ?>Cuentas objetivo</a>
<section class="ficha-cab comprador-cab">
  <div>
    <div class="op-identidad"><?= pillEtapaCuenta($c['etapa']) ?><span><?= e(TIPOS_COMPRADOR[$plan['tipo']]) ?></span><span>Código <?= e($c['organismo_codigo']) ?></span></div>
    <h1><?= e($nombre) ?></h1>
    <div class="op-meta">
      <span><?= icono('cuenta', 15) ?><?= e($c['responsable'] ?? 'Sin responsable') ?></span>
      <?php if ($p): ?><span><?= icono('objetivo', 15) ?><?= (int) $p['puntaje'] ?> pts · puesto <?= (int) $p['posicion'] ?> de <?= count($puntajes) ?> compradores</span><?php endif; ?>
      <span><?= icono('checklist', 15) ?><?= count($plan['pendientes']) ?> pendientes · <?= (int) $plan['hechas'] ?> hechas</span>
    </div>
    <?php if ($c['objetivo']): ?><p class="objetivo-cuenta"><strong>Objetivo:</strong> <?= e($c['objetivo']) ?></p><?php endif; ?>
  </div>
  <div class="ficha-acciones">
    <a class="btn primario" href="<?= e($urlVista('bitacora')) ?>#registrar"><?= icono('nota', 17) ?>Registrar</a>
    <a class="btn" href="comprador.php?codigo=<?= e(rawurlencode($c['organismo_codigo'])) ?>"><?= icono('edificio', 17) ?>Ficha del comprador</a>
  </div>
</section>

<?= pestanasExpediente($c['organismo_codigo'], $vista, $conteos) ?>
<?= avisoSilencio($plan['silencio']) ?>

<?php if ($vista === 'resumen'): $perfilEval = perfilEvaluacionComprador($cuenta, $c['organismo_codigo']); ?>
<div class="grilla2">
  <div>

    <section class="panel">
      <div class="panel-cab"><div><h2>Tareas</h2><p>Lo pendiente con esta cuenta y sus licitaciones, en orden de fecha. Las crea tu equipo o tu agente.</p></div>
        <a class="btn chico texto" href="tareas.php">Todas mis tareas<?= icono('flecha', 15) ?></a></div>
      <?php if (!$plan['pendientes']): ?><p class="suave">No hay tareas pendientes.</p>
      <?php else: ?>
        <ul class="jugadas">
        <?php foreach ($plan['pendientes'] as $t) {
            echo itemTarea($t + ['organismo_codigo' => null, 'organismo_nombre' => null], $usuarios, false, $t['contacto'] && $enSilencio);
        } ?>
        </ul>
      <?php endif; ?>
      <details class="nueva-tarea"<?= $plan['pendientes'] ? '' : ' open' ?>><summary><?= icono('mas', 15) ?>Nueva tarea</summary>
        <?= formNuevaTarea(['codigo' => $c['organismo_codigo']], $usuarios, $c['responsable_id'] ?? (int) $u['id']) ?>
      </details>
    </section>

    <?php if ($plan['sugeridas']): ?>
    <section class="panel">
      <div class="panel-cab"><div><h2>Tareas sugeridas</h2><p>Según sus señales: licitaciones abiertas, contratos por vencer y licitaciones perdidas.</p></div></div>
      <form method="post" action="cuentas_accion.php"><?= campoCsrf() . $campoVolver . $campoCodigo ?>
        <input type="hidden" name="accion" value="crear_sugeridas">
        <ul class="sugeridas">
          <?php foreach ($plan['sugeridas'] as $s): ?>
            <li><label class="check"><input type="checkbox" name="sugerencia[]" value="<?= e(claveSugerida($s)) ?>" checked>
              <span><strong><?= e($s['titulo']) ?></strong><small><?= e(textoPlazoTarea($s['fecha'])) ?> · <?= e($s['motivo']) ?></small></span></label></li>
          <?php endforeach; ?>
        </ul>
        <button class="btn primario chico" type="submit"><?= icono('mas', 15) ?>Agregar las marcadas</button>
      </form>
    </section>
    <?php endif; ?>
  </div>
  <aside>
    <section class="panel">
      <h2>La cuenta</h2>
      <form method="post" action="cuentas_accion.php" class="form form-cuenta"><?= campoCsrf() . $campoVolver . $campoCodigo ?>
        <input type="hidden" name="accion" value="guardar_cuenta">
        <label class="campo"><span>Etapa de la relación</span><select name="etapa">
          <?php foreach (ETAPAS_CUENTA as $k => $et): ?><option value="<?= e($k) ?>"<?= $k === $c['etapa'] ? ' selected' : '' ?>><?= e($et['nombre']) ?></option><?php endforeach; ?></select>
          <small><?= e(ETAPAS_CUENTA[$c['etapa']]['ayuda']) ?>.</small></label>
        <label class="campo"><span>Responsable</span><?= selectorResponsable($usuarios, $c['responsable_id']) ?></label>
        <label class="campo"><span>Objetivo</span><textarea name="objetivo" maxlength="500" rows="3" placeholder="Ej.: ganar la próxima licitación de difusión y entrar a su Convenio Marco"><?= e($c['objetivo'] ?? '') ?></textarea></label>
        <div class="campo"><label class="campo"><span>Meta de ventas en 12 meses (CLP)</span><input type="text" inputmode="numeric" name="meta_monto" value="<?= $c['meta_monto'] !== null ? e(number_format($c['meta_monto'], 0, ',', '.')) : '' ?>" placeholder="Opcional"></label>
          <?php if ($plan['avance_meta'] !== null): ?><small>Llevas <?= e(montoCorto($p['relacion']['monto_12m'])) ?> adjudicado en 12 meses (<?= $plan['avance_meta'] ?> % de la meta).</small>
            <div class="barra-avance"><div style="width:<?= $plan['avance_meta'] ?>%"></div></div>
          <?php elseif ($c['meta_monto'] !== null && ($p['relacion'] ?? null) === null): ?><small>Agrega el RUT de tu empresa en el perfil para medir el avance.</small><?php endif; ?></div>
        <div><button class="btn primario" type="submit">Guardar</button></div>
      </form>
      <div class="quitar-cuenta"><?= formAccionCuenta('archivar_cuenta', ['codigo' => $c['organismo_codigo']], 'Quitar de cuentas objetivo', 'btn chico texto peligro',
          'Se conservan las tareas, el expediente y la historia si la vuelves a agregar') ?></div>
    </section>

    <?= panelPerfilEvaluacion($perfilEval) ?>

    <?php if ($p): ?>
    <section class="panel">
      <h2>Por qué es cuenta objetivo</h2>
      <p class="ayuda" style="margin-top:4px"><?= (int) $p['puntaje'] ?> de 100 puntos: puesto <?= (int) $p['posicion'] ?> entre los compradores de tu rubro.</p>
      <?= desglosePuntajeCuenta($p) ?>
      <?php if ($p['relacion'] !== null && $p['monto'] > 0): ?><p class="ayuda" style="margin-top:12px">Tu participación en su gasto del rubro: <?= (int) round(100 * $p['relacion']['monto_rubro'] / $p['monto']) ?> %.</p><?php endif; ?>
    </section>
    <?php endif; ?>

    <?php $senales = senalesAbiertas($cuenta, $c['organismo_codigo']); $enSeguimiento = senalesPorContrato($cuenta); $compras = comprasAgilesDeOrganismo($cuenta, $c['organismo_codigo'], 5); ?>
    <section class="panel">
      <h2>Señales</h2>
      <p class="ayuda" style="margin-top:4px">Negocio probable antes de que se publique la licitación. Cuando el organismo publica una que puede ser la esperada, confírmala aquí y pasa a Interesa en <a href="seguimiento.php">Seguimiento</a>.</p>
      <?php if (!$senales): ?><p class="suave" style="margin-top:10px">Sin señales abiertas.</p>
      <?php else: ?>
        <?= listaSenalesPlan($senales) ?>
      <?php endif; ?>
      <details class="nueva-senal"><summary><?= icono('mas', 14) ?>Agregar señal</summary>
        <form method="post" action="cuentas_accion.php" class="form"><?= campoCsrf() . $campoVolver ?>
          <input type="hidden" name="accion" value="crear_senal"><input type="hidden" name="organismo" value="<?= e($c['organismo_codigo']) ?>">
          <label class="campo"><span>Qué esperas que compre</span><input type="text" name="titulo" maxlength="255" required placeholder="Ej.: campaña de verano, como cada año"></label>
          <div class="campos2">
            <label class="campo"><span>Cuándo, más o menos</span><input type="date" name="fecha_estimada"></label>
            <label class="campo"><span>Monto de referencia</span><input type="text" inputmode="numeric" name="monto" placeholder="Opcional"></label>
          </div>
          <label class="campo"><span>Responsable</span><?= selectorResponsable($usuarios, $c['responsable_id']) ?></label>
          <label class="campo"><span>Nota</span><input type="text" name="nota" maxlength="500" placeholder="De dónde sale la señal (opcional)"></label>
          <button class="btn chico primario" type="submit">Agregar</button>
        </form>
      </details>
    </section>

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

    <?php if ($plan['por_vencer']): ?>
    <section class="panel">
      <h2>Contratos por vencer</h2>
      <ul class="proximos-avisos">
        <?php foreach ($plan['por_vencer'] as $v): ?><li><span class="proximo-cuando<?= strtotime($v['fin']) < time() ? ' ya' : '' ?>"><?= e(ucfirst(textoFinContrato($v['fin']))) ?> · <?= e(fechaCorta($v['fin'], false)) ?></span>
          <a href="licitacion.php?codigo=<?= e(rawurlencode($v['codigo_externo'])) ?>"><?= e(mb_strimwidth(tituloLegible($v['nombre']), 0, 80, '…')) ?></a>
          <small><?= e(montoONada($v['monto_adjudicado_clp'] !== null ? (float) $v['monto_adjudicado_clp'] : null)) ?><?= $v['ganador'] ? ' · hoy: ' . e(nombrePropio($v['ganador'])) : '' ?></small>
          <?php if (!in_array($enSeguimiento[$v['id']] ?? null, ['abierta', 'convertida'], true)): ?><?= formAccionCuenta('crear_senal', ['contrato' => $v['codigo_externo']], 'Seguir como señal', 'btn-enlace') ?><?php endif; ?></li><?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>

    <section class="panel consejo-probidad">
      <h2><?= icono('info', 17) ?>Qué se puede hacer y cuándo</h2>
      <p><strong>Sin proceso abierto:</strong> contenido útil, seminarios, casos de éxito y audiencias por Ley del Lobby (quedan registradas).</p>
      <p><strong>Consulta al mercado:</strong> respóndela con información real; es la vía legítima para que las bases reflejen el mercado.</p>
      <p><strong>Licitación publicada o en evaluación:</strong> solo el foro de preguntas, hasta la adjudicación.</p>
      <p><strong>Después de adjudicar:</strong> pide el acta y la retroalimentación por los canales formales.</p>
    </section>
  </aside>
</div>

<?php elseif ($vista === 'bitacora'):
    $filtros = ['' => 'Todo', 'registro' => 'Registros', 'tarea' => 'Tareas', 'etapa' => 'Etapas', 'documento' => 'Documentos', 'publicacion' => 'Publicaciones', 'adjudicacion' => 'Adjudicaciones'];
    $filtro = is_string($_GET['tipo'] ?? null) && isset($filtros[$_GET['tipo']]) ? $_GET['tipo'] : '';
    $eventos = bitacoraCuenta($cuenta, $c, $plan['tareas'], $filtro === '' ? [] : ($filtro === 'tarea' ? ['tarea', 'cancelada'] : [$filtro]));
    $actividad = actividadCuenta($cuenta, $c['id'], 60); ?>
<div class="grilla2 expediente-bitacora">
  <div>
    <section class="panel" id="registrar">
      <div class="panel-cab"><div><h2><?= icono('nota', 19) ?>Registrar en el expediente</h2>
        <p>Una nota interna, o una reunión, llamada o correo con el organismo: queda con fecha, asistentes y autor.</p></div></div>
      <?php if ($enSilencio): ?><div class="aviso alerta"><?= icono('candado', 18) ?><div>Mientras la licitación en curso no se adjudique, no se registran contactos con el organismo. Las notas internas sí.</div></div><?php endif; ?>
      <form method="post" action="cuentas_accion.php" class="form"><?= campoCsrf() . $campoVolver . $campoCodigo ?>
        <input type="hidden" name="accion" value="crear_registro">
        <div class="campos2">
          <label class="campo"><span>Qué registras</span><select name="tipo"><?php foreach (TIPOS_REGISTRO as $k => $t): ?><option value="<?= e($k) ?>"<?= $enSilencio && $t['contacto'] ? ' disabled' : '' ?>><?= e($t['nombre']) ?></option><?php endforeach; ?></select></label>
          <label class="campo"><span>Cuándo</span><input type="datetime-local" name="ocurrido_at" value="<?= e(date('Y-m-d\TH:i')) ?>" max="<?= e(date('Y-m-d\T23:59')) ?>"></label>
        </div>
        <label class="campo"><span>Título</span><input type="text" name="titulo" maxlength="200" placeholder="Ej.: Reunión con la unidad de comunicaciones"></label>
        <label class="campo"><span>Qué pasó</span><textarea name="cuerpo" rows="5" maxlength="20000" placeholder="Acuerdos, necesidades que mencionaron, próximos pasos…"></textarea></label>
        <?php if ($contactos): ?>
        <fieldset class="campo"><legend>Asistentes del organismo</legend>
          <div class="opciones"><?php foreach ($contactos as $k): ?><label><input type="checkbox" name="asistentes[]" value="<?= $k['id'] ?>"><span><?= e($k['nombre']) ?><?= $k['cargo'] ? ' · ' . e($k['cargo']) : '' ?></span></label><?php endforeach; ?></div>
        </fieldset>
        <?php endif; ?>
        <label class="campo"><span>Otros asistentes <small>(separados por coma)</small></span><input type="text" name="otros_asistentes" maxlength="1000" placeholder="Ej.: Ana Pérez (Cebra)"></label>
        <div class="campos2">
          <label class="check"><input type="checkbox" name="es_lobby" value="1">Fue una audiencia por Ley del Lobby</label>
          <label class="campo"><span>N° de audiencia en InfoLobby <small>(opcional)</small></span><input type="text" name="referencia_lobby" maxlength="100"></label>
        </div>
        <label class="campo"><span>Licitación relacionada <small>(código, opcional)</small></span><input type="text" name="licitacion" maxlength="40" placeholder="Ej.: 1234-56-LE26"></label>
        <div><button class="btn primario" type="submit"><?= icono('mas', 16) ?>Registrar</button></div>
      </form>
    </section>

    <section class="panel">
      <div class="panel-cab"><div><h2>Bitácora</h2><p>Todo lo ocurrido con la cuenta: registros, tareas, etapas, documentos y lo que el organismo publicó y adjudicó de tu rubro.</p></div></div>
      <nav class="pestanas-estado" aria-label="Filtrar la bitácora">
        <?php foreach ($filtros as $k => $rotulo): ?><a href="<?= e($urlVista('bitacora', $k === '' ? [] : ['tipo' => $k])) ?>"<?= $k === $filtro ? ' class="activa" aria-current="true"' : '' ?>><?= e($rotulo) ?></a><?php endforeach; ?>
      </nav>
      <?php if (!$eventos): ?><p class="suave">Nada por aquí todavía.</p><?php endif; ?>
      <ol class="linea-tiempo">
        <?php foreach ($eventos as $ev): ?>
          <li class="evento <?= e($ev['tipo']) ?><?= !empty($ev['registro']['anulado']) || !empty($ev['documento']['anulado']) ? ' anulado' : '' ?>">
            <span class="evento-fecha"><?= e(fechaCorta($ev['fecha'], $ev['tipo'] === 'registro')) ?></span>
            <?php switch ($ev['tipo']):
                case 'registro': $r = $ev['registro']; ?>
                  <strong><?= pillTipoRegistro($r['tipo']) ?> <span class="<?= $r['anulado'] ? 'tachado' : '' ?>"><?= e($r['titulo']) ?></span><?= $r['es_lobby'] ? ' <span class="pill violeta">Ley del Lobby' . ($r['referencia_lobby'] ? ' · ' . e($r['referencia_lobby']) : '') . '</span>' : '' ?></strong>
                  <small><?= e(textoAutor($r['autor'], $r['origen'])) ?><?= $r['asistentes'] ? ' · con ' . e(implode(', ', array_column($r['asistentes'], 'nombre'))) : '' ?><?= $r['licitacion_codigo'] ? ' · ' . e($r['licitacion_codigo']) : '' ?><?= (int) $r['versiones'] ? ' · editado ' . (int) $r['versiones'] . ' ' . ((int) $r['versiones'] === 1 ? 'vez' : 'veces') : '' ?></small>
                  <?php if ($r['anulado']): ?><small class="error-texto">Anulado: <?= e($r['anulado_motivo']) ?></small><?php endif; ?>
                  <?php if ($r['cuerpo']): ?><div class="registro-cuerpo"><?= nl2br(e($r['cuerpo'])) ?></div><?php endif; ?>
                  <?php if (!$r['anulado']): ?>
                  <details class="jugada-mas"><summary>Editar o anular</summary>
                    <form method="post" action="cuentas_accion.php" class="form"><?= campoCsrf() . $campoVolver ?>
                      <input type="hidden" name="accion" value="editar_registro"><input type="hidden" name="registro_id" value="<?= $r['id'] ?>">
                      <label class="campo"><span>Título</span><input type="text" name="titulo" maxlength="200" value="<?= e($r['titulo']) ?>"></label>
                      <label class="campo"><span>Qué pasó</span><textarea name="cuerpo" rows="4" maxlength="20000"><?= e($r['cuerpo'] ?? '') ?></textarea></label>
                      <div><button class="btn chico" type="submit">Guardar (se conserva la versión anterior)</button></div></form>
                    <form method="post" action="cuentas_accion.php" class="form-en-linea"><?= campoCsrf() . $campoVolver ?>
                      <input type="hidden" name="accion" value="anular_registro"><input type="hidden" name="registro_id" value="<?= $r['id'] ?>">
                      <input type="text" name="motivo" maxlength="300" required placeholder="Motivo de la anulación" aria-label="Motivo de la anulación">
                      <button class="btn chico texto peligro" type="submit">Anular</button></form>
                  </details>
                  <?php endif; ?>
                  <?php break;
                case 'documento': $d = $ev['documento']; ?>
                  <?php if ($d['anulado']): ?><strong class="tachado"><?= e($d['nombre']) ?></strong><?php else: ?><a href="documento.php?id=<?= $d['id'] ?>"><?= e($d['nombre']) ?></a><?php endif; ?>
                  <small>Documento · <?= e(TIPOS_DOCUMENTO[$d['tipo']]) ?> · <?= e($d['subido_por_nombre'] ?? 'Alguien del equipo') ?><?= $d['anulado'] ? ' · retirado' : '' ?></small><?php break;
                case 'tarea': ?><strong><?= e($ev['titulo']) ?></strong><small>Tarea hecha<?= $ev['detalle'] ? ': ' . e($ev['detalle']) : '' ?></small><?php break;
                case 'etapa': ?><strong>Pasó a <?= pillEtapaCuenta($ev['etapa']) ?></strong><small><?= e($ev['detalle']) ?></small><?php break;
                case 'cancelada': ?><strong class="tachado"><?= e($ev['titulo']) ?></strong><small>Tarea cancelada</small><?php break;
                case 'publicacion': ?><a href="licitacion.php?codigo=<?= e(rawurlencode($ev['codigo'])) ?>"><?= e(mb_strimwidth(tituloLegible($ev['titulo']), 0, 90, '…')) ?></a><small>Publicó una licitación de tu rubro · <?= e($ev['codigo']) ?></small><?php break;
                case 'adjudicacion': ?><a href="licitacion.php?codigo=<?= e(rawurlencode($ev['codigo'])) ?>"><?= e(mb_strimwidth(tituloLegible($ev['titulo']), 0, 90, '…')) ?></a><small>Adjudicó<?= $ev['ganador'] ? ' a ' . e(nombrePropio($ev['ganador'])) : '' ?><?= $ev['monto'] ? ' por ' . e(montoCorto($ev['monto'])) : '' ?></small><?php break;
                default: ?><strong><?= e($ev['titulo']) ?></strong><?php endswitch; ?>
          </li>
        <?php endforeach; ?>
      </ol>
    </section>
  </div>
  <aside>
    <section class="panel">
      <h2><?= icono('historial', 18) ?>Registro de cambios</h2>
      <p class="ayuda" style="margin-top:4px">Quién hizo qué en esta cuenta, también lo que hizo Claude. No se edita ni se borra.</p>
      <?php if (!$actividad): ?><p class="suave" style="margin-top:10px">Aún no hay cambios registrados.</p>
      <?php else: ?>
        <ul class="actividad-lista">
          <?php foreach ($actividad as $a): ?>
            <li><span class="actividad-quien<?= $a['origen'] === 'claude' ? ' es-claude' : '' ?>"><?= e(textoAutor($a['usuario'], $a['origen'])) ?></span>
              <span><?= e(textoActividadFila($a)) ?></span><small><?= e(fechaCorta($a['created_at'])) ?></small></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
  </aside>
</div>

<?php elseif ($vista === 'contactos'): $inactivos = array_filter(contactosCuenta($cuenta, $c['id'], true), static fn (array $k): bool => !$k['activo']); ?>
<div class="grilla2">
  <section class="panel">
    <div class="panel-cab"><div><h2>Contactos del organismo</h2><p>Quiénes participan en sus compras: la unidad que pide, abastecimiento y quien decide. Solo datos laborales.</p></div></div>
    <?php if (!$contactos): ?><p class="suave">Aún no hay contactos. Agrega a las personas con las que tu equipo conversa.</p>
    <?php else: ?>
      <ul class="contactos-lista">
        <?php foreach ($contactos as $k): ?>
        <li class="contacto">
          <span class="avatar"><?= e(inicialesNombre($k['nombre'])) ?></span>
          <div class="contacto-datos">
            <strong><?= e($k['nombre']) ?></strong> <span class="pill rol-contacto"><?= e(ROLES_CONTACTO[$k['rol']]) ?></span><?= $k['origen'] === 'claude' ? ' <span class="pill">Sugerido por Claude</span>' : '' ?>
            <small><?= e(implode(' · ', array_filter([$k['cargo'], $k['unidad']]))) ?></small>
            <small><?= $k['email'] ? '<a href="mailto:' . e($k['email']) . '">' . e($k['email']) . '</a>' : '' ?><?= $k['email'] && $k['telefono'] ? ' · ' : '' ?><?= e($k['telefono'] ?? '') ?></small>
            <?php if ($k['nota']): ?><p class="jugada-detalle"><?= e($k['nota']) ?></p><?php endif; ?>
            <details class="jugada-mas"><summary>Editar</summary>
              <form method="post" action="cuentas_accion.php" class="form"><?= campoCsrf() . $campoVolver . $campoCodigo ?>
                <input type="hidden" name="accion" value="guardar_contacto"><input type="hidden" name="contacto_id" value="<?= $k['id'] ?>">
                <div class="campos2">
                  <label class="campo"><span>Nombre</span><input type="text" name="nombre" maxlength="120" required value="<?= e($k['nombre']) ?>"></label>
                  <label class="campo"><span>Rol en las compras</span><select name="rol"><?php foreach (ROLES_CONTACTO as $rk => $rr): ?><option value="<?= e($rk) ?>"<?= $rk === $k['rol'] ? ' selected' : '' ?>><?= e($rr) ?></option><?php endforeach; ?></select></label>
                  <label class="campo"><span>Cargo</span><input type="text" name="cargo" maxlength="150" value="<?= e($k['cargo'] ?? '') ?>"></label>
                  <label class="campo"><span>Unidad</span><input type="text" name="unidad" maxlength="190" value="<?= e($k['unidad'] ?? '') ?>"></label>
                  <label class="campo"><span>Correo</span><input type="email" name="email" maxlength="190" value="<?= e($k['email'] ?? '') ?>"></label>
                  <label class="campo"><span>Teléfono</span><input type="text" name="telefono" maxlength="40" value="<?= e($k['telefono'] ?? '') ?>"></label>
                </div>
                <label class="campo"><span>Nota</span><input type="text" name="nota" maxlength="500" value="<?= e($k['nota'] ?? '') ?>"></label>
                <div><button class="btn chico" type="submit">Guardar</button></div></form>
              <?= formAccionCuenta('desactivar_contacto', ['contacto_id' => $k['id']], 'Desactivar contacto', 'btn chico texto peligro', 'Sigue en los registros donde aparece') ?>
            </details>
          </div>
        </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php if ($inactivos): ?><p class="ayuda" style="margin-top:12px"><?= count($inactivos) ?> <?= count($inactivos) === 1 ? 'contacto desactivado' : 'contactos desactivados' ?>: <?= e(implode(', ', array_column($inactivos, 'nombre'))) ?>.</p><?php endif; ?>
  </section>
  <aside>
    <section class="panel">
      <h2>Agregar contacto</h2>
      <form method="post" action="cuentas_accion.php" class="form"><?= campoCsrf() . $campoVolver . $campoCodigo ?>
        <input type="hidden" name="accion" value="guardar_contacto">
        <label class="campo"><span>Nombre</span><input type="text" name="nombre" maxlength="120" required></label>
        <label class="campo"><span>Rol en las compras</span><select name="rol"><?php foreach (ROLES_CONTACTO as $rk => $rr): ?><option value="<?= e($rk) ?>"><?= e($rr) ?></option><?php endforeach; ?></select></label>
        <label class="campo"><span>Cargo</span><input type="text" name="cargo" maxlength="150"></label>
        <label class="campo"><span>Unidad</span><input type="text" name="unidad" maxlength="190" placeholder="Ej.: Departamento de Comunicaciones"></label>
        <label class="campo"><span>Correo institucional</span><input type="email" name="email" maxlength="190"></label>
        <label class="campo"><span>Teléfono</span><input type="text" name="telefono" maxlength="40"></label>
        <label class="campo"><span>Nota</span><input type="text" name="nota" maxlength="500"></label>
        <div><button class="btn primario" type="submit"><?= icono('mas', 16) ?>Agregar</button></div>
      </form>
    </section>
    <section class="panel consejo-probidad">
      <h2><?= icono('info', 17) ?>Con quién y cuándo</h2>
      <p>Durante una licitación en curso no contactes a la comisión evaluadora ni a la unidad requirente: solo el foro.</p>
      <p>Las reuniones con autoridades se piden por Ley del Lobby y quedan públicas: regístralas aquí con su número de audiencia.</p>
    </section>
  </aside>
</div>

<?php elseif ($vista === 'documentos'): ?>
<div class="grilla2">
  <section class="panel">
    <div class="panel-cab"><div><h2>Documentos de la cuenta</h2><p>Presentaciones, propuestas, actas y bases. Solo los ve tu equipo.</p></div></div>
    <?php if (!$documentos): ?><p class="suave">Aún no hay documentos.</p>
    <?php else: ?>
      <div class="tabla-env"><table class="tabla-mercado tabla-documentos">
        <thead><tr><th>Documento</th><th>Tipo</th><th class="ocultar-movil">Subido</th><th><span class="sr">Acciones</span></th></tr></thead>
        <tbody>
        <?php foreach ($documentos as $d): ?>
          <tr<?= $d['anulado'] ? ' class="inactivo"' : '' ?>>
            <td><?php if ($d['anulado']): ?><span class="tachado"><?= e($d['nombre']) ?></span><?php else: ?><a href="documento.php?id=<?= $d['id'] ?>"><?= e($d['nombre']) ?></a><?php endif; ?>
              <small><?= e(tamanoArchivo($d['bytes'])) ?><?= $d['licitacion_codigo'] ? ' · ' . e($d['licitacion_codigo']) : '' ?><?= $d['anulado'] ? ' · retirado' : '' ?></small></td>
            <td><?= e(TIPOS_DOCUMENTO[$d['tipo']]) ?></td>
            <td class="ocultar-movil"><?= e(fechaCorta($d['created_at'], false)) ?><small><?= e($d['subido_por_nombre'] ?? '') ?></small></td>
            <td><?php if (!$d['anulado']): ?><?= formAccionCuenta('retirar_documento', ['documento_id' => $d['id']], 'Retirar', 'btn chico texto peligro', 'Deja de descargarse; queda en la bitácora') ?><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>
  <aside>
    <section class="panel">
      <h2>Subir documento</h2>
      <form method="post" action="cuentas_accion.php" class="form" enctype="multipart/form-data"><?= campoCsrf() . $campoVolver . $campoCodigo ?>
        <input type="hidden" name="accion" value="subir_documento">
        <label class="campo"><span>Archivo</span><input type="file" name="archivo" required accept=".pdf,.docx,.xlsx,.png,.jpg,.jpeg"><small>PDF, Word, Excel, PNG o JPG; hasta 20 MB.</small></label>
        <label class="campo"><span>Tipo</span><select name="tipo"><?php foreach (TIPOS_DOCUMENTO as $tk => $tr): ?><option value="<?= e($tk) ?>"><?= e($tr) ?></option><?php endforeach; ?></select></label>
        <label class="campo"><span>Nombre <small>(opcional; por defecto, el del archivo)</small></span><input type="text" name="nombre" maxlength="200"></label>
        <label class="campo"><span>Licitación relacionada <small>(código, opcional)</small></span><input type="text" name="licitacion" maxlength="40"></label>
        <div><button class="btn primario" type="submit"><?= icono('descargar', 16) ?>Subir</button></div>
      </form>
    </section>
  </aside>
</div>

<?php else: ?>
<section class="panel">
  <div class="panel-cab"><div><h2>Licitaciones de este comprador en Seguimiento</h2><p>Las que tu equipo marcó como interesantes, preparó, postuló, ganó o perdió.</p></div>
    <a class="btn chico texto" href="seguimiento.php">Ir a Seguimiento<?= icono('flecha', 15) ?></a></div>
  <?php if (!$licitaciones): ?><p class="suave">Aún no sigues licitaciones de este comprador. Cuando publique algo de tu rubro aparecerá en Oportunidades.</p>
  <?php else: ?>
    <div class="tabla-env"><table class="tabla-mercado">
      <thead><tr><th>Licitación</th><th>Etapa</th><th class="ocultar-movil">Cierre</th><th class="ocultar-movil">Responsable</th></tr></thead>
      <tbody>
      <?php foreach ($licitaciones as $l): ?>
        <tr><td><a href="licitacion.php?codigo=<?= e(rawurlencode($l['codigo_externo'])) ?>"><?= e(mb_strimwidth(tituloLegible($l['nombre']), 0, 90, '…')) ?></a><small><?= e($l['codigo_externo']) ?></small></td>
          <td><span class="pill seguimiento-<?= e($l['seguimiento']) ?>"><?= e(SEGUIMIENTO[$l['seguimiento']] ?? $l['seguimiento']) ?></span></td>
          <td class="ocultar-movil"><?= e($l['fecha_cierre'] ? fechaCorta($l['fecha_cierre'], false) : '—') ?></td>
          <td class="ocultar-movil"><?= e($l['responsable'] ?? '—') ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php shellFin();
