<?php
/**
 * Borrador de propuesta comercial de una licitación (?codigo=, opcional &version=): la vista completa (el mismo render
 * que el enlace en vivo), su ciclo de revisión, el PPT y los enlaces en vivo (crear con caducidad, ver accesos,
 * revocar). Solo la empresa dueña: la propuesta se busca con la cuenta de la sesión.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require_once __DIR__ . '/../../config/ofertas.php';
require_once __DIR__ . '/../../config/expediente.php';
require_once __DIR__ . '/../../config/propuesta_enlaces.php';
require_once __DIR__ . '/../../config/vistas_propuesta_comercial.php';
require_once __DIR__ . '/../../config/propuesta_fases.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$codigo = is_string($_GET['codigo'] ?? null) ? mb_substr(trim($_GET['codigo']), 0, 40) : '';
try {
    $l = licitacionDeOferta($cuenta, $codigo);
} catch (InvalidArgumentException) {
    $l = null;
}
$p = $l && propuestaComercialDisponible() ? propuestaComercial($cuenta, $l['id']) : null;
if ($l === null || $p === null || $p['version_actual'] < 1) {
    http_response_code(404);
    shellInicio('seguimiento', 'Propuesta comercial', $u); ?>
    <a class="volver" href="<?= $l ? 'oferta.php?codigo=' . e(rawurlencode($l['codigo_externo'])) : 'seguimiento.php' ?>"><?= icono('atras', 16) ?><?= $l ? 'Carpeta de oferta' : 'Seguimiento' ?></a>
    <div class="vacio"><span class="vacio-icono"><?= icono('nota', 28) ?></span><h2>No hay borrador de propuesta comercial</h2>
      <p><?= !propuestaComercialDisponible() ? 'La función aún no está activada (falta la migración 049).' : 'Se genera al decidir Go (pasar a «Preparando oferta») o desde la carpeta de oferta.' ?></p></div>
    <?php shellFin();
    exit;
}

$historial = versionesPropuesta($cuenta, $p['id']);
$verPedida = (int) ($_GET['version'] ?? 0);
$v = versionComercial($cuenta, $p['id'], $verPedida > 0 ? $verPedida : $p['version_actual']) ?? versionComercial($cuenta, $p['id'], $p['version_actual']);
$enlaces = enlacesDePropuesta($cuenta, $p['id']);
$nuevo = $_SESSION['enlace_nuevo'] ?? null;
unset($_SESSION['enlace_nuevo']);
$cod = e(rawurlencode($l['codigo_externo']));
$base = campoCsrf() . '<input type="hidden" name="codigo" value="' . e($l['codigo_externo']) . '"><input type="hidden" name="volver_a" value="comercial">';
// Tipo de dispositivo legible (el agente completo queda en la base para auditoría).
$dispositivo = static fn (?string $ua): string => match (true) {
    $ua === null || $ua === '' => 'dispositivo desconocido',
    (bool) preg_match('/WhatsApp|facebookexternalhit|bot|crawler|preview/i', $ua) => 'vista previa de un enlace (bot)',
    (bool) preg_match('/iPhone|iPad/i', $ua) => 'iPhone/iPad',
    (bool) preg_match('/Android/i', $ua) => 'Android',
    (bool) preg_match('/Macintosh|Mac OS X/i', $ua) => 'Mac',
    (bool) preg_match('/Windows/i', $ua) => 'Windows',
    default => 'otro navegador',
};
$estadoClase = ['en_revision' => 'ambar', 'aprobada' => 'verde', 'descartada' => 'rojo'][$p['estado']] ?? '';
// Incremento 10: fases (si la 052 está aplicada).
$conFases = fasesPropuestaDisponibles();
$flujo = $conFases ? flujoPropuesta($cuenta, $p) : null;
$fase = $flujo['fase'] ?? null;
$esAdmin = ($u['rol'] ?? '') === 'admin';
$rondas = $conFases ? rondasPropuesta($cuenta, $p['id']) : [];
$validaciones = $conFases ? validacionesDePropuesta($cuenta, $p['id']) : [];
$eventos = $conFases ? eventosFase($cuenta, $p['id'], 15) : [];
$tiposRonda = ['generado' => 'Generada desde los datos', 'ia' => 'Iteración con IA', 'restaurada' => 'Vuelta a una ronda anterior', 'sin_nota' => 'Versión anterior'];

shellInicio('seguimiento', 'Propuesta comercial · ' . $l['codigo_externo'], $u); ?>
<link rel="stylesheet" href="<?= e(versionAsset('propuesta-vivo.css')) ?>">
<a class="volver" href="oferta.php?codigo=<?= $cod ?>#comercial"><?= icono('atras', 16) ?>Carpeta de oferta</a>
<div class="cabecera"><div><span class="eyebrow"><?= $conFases ? 'PROPUESTA COMERCIAL' : 'BORRADOR DE PROPUESTA COMERCIAL' ?></span>
  <h1><?= e(mb_strimwidth(tituloPc((string) $l['nombre']), 0, 110, '…')) ?></h1>
  <p><?php if ($fase !== null): ?><span class="pill azul" data-fase="<?= (int) $fase ?>"><?= e(nombreFase($fase)) ?></span> · <?php endif; ?>Versión <?= (int) $v['version'] ?> de <?= (int) $p['version_actual'] ?> · <span class="pill <?= e($estadoClase) ?>"><?= e(ESTADOS_PROPUESTA[$p['estado']]) ?></span>
    <?= $p['version_aprobada'] ? ' · aprobada la v' . (int) $p['version_aprobada'] : '' ?> · <?= e(textoAutor($v['autor'] ?? null, $v['origen'] ?? 'panel')) ?>, <?= e(fechaCorta($v['created_at'])) ?></p></div>
  <div class="acciones">
    <?php if ($fase === 3): ?>
      <a class="btn primario" href="propuesta_pptx.php?codigo=<?= $cod ?>&amp;final=1"><?= icono('descargar', 16) ?>PPT final (KV oficial)</a>
    <?php endif; ?>
    <?php if ($fase !== null && $fase >= 2): ?>
      <a class="btn" href="propuesta_maqueta.php?codigo=<?= $cod ?>"><?= icono('nota', 16) ?>Ver maqueta (HTML/PDF)</a>
    <?php endif; ?>
    <a class="btn<?= $fase === 3 ? ' texto' : '' ?>" href="propuesta_pptx.php?codigo=<?= $cod ?>&amp;version=<?= (int) $v['version'] ?>"><?= icono('descargar', 16) ?><?= $conFases ? 'PPT de trabajo' : 'Descargar PPT' ?></a>
    <?php foreach (['en_revision' => 'Pedir revisión', 'aprobada' => 'Aprobar', 'borrador' => 'Volver a borrador', 'descartada' => 'Descartar'] as $destino => $rot):
      if (!transicionPropuestaValida($p['estado'], $destino) || ($conFases && $destino !== 'descartada')) continue; ?>
      <form method="post" action="oferta_accion.php" class="form-en-linea"><?= $base ?><input type="hidden" name="accion" value="estado_comercial"><input type="hidden" name="estado" value="<?= e($destino) ?>">
        <button class="btn <?= $destino === 'aprobada' ? 'primario' : ($destino === 'descartada' ? 'texto peligro' : '') ?>" type="submit"><?= e($rot) ?></button></form>
    <?php endforeach; ?>
    <?php if ($fase === null || $fase === 1): ?>
    <form method="post" action="oferta_accion.php" class="form-en-linea"><?= $base ?><input type="hidden" name="accion" value="generar_comercial">
      <button class="btn texto" type="submit" title="Crea una versión nueva con los datos de hoy (reemplaza la redacción)"><?= icono('historial', 16) ?>Regenerar</button></form>
    <?php endif; ?>
  </div>
</div>
<?php if ($conFases): $dias = static fn (): string => '<select name="dias" aria-label="Caduca en">' . implode('', array_map(static fn (int $d): string => '<option value="' . $d . '"' . ($d === ENLACE_DIAS_DEFECTO ? ' selected' : '') . '>' . $d . ' día' . ($d === 1 ? '' : 's') . '</option>', ENLACE_OPCIONES_DIAS)) . '</select>'; ?>
<section class="panel fases-propuesta" id="fases" aria-label="Fases de la propuesta">
  <ol class="fases-pasos">
    <?php foreach (FASES_PROPUESTA as $n => $nom): ?>
      <li class="<?= $n === $fase ? 'actual' : ($n < $fase ? 'hecha' : '') ?>"<?= $n === $fase ? ' aria-current="step"' : '' ?>><span><?= $n ?></span><?= e($nom) ?></li>
    <?php endforeach; ?>
  </ol>
  <p class="ayuda"><strong>Qué sigue:</strong> <?= e(siguientePasoFase($flujo)) ?><?= $flujo['fase_at'] ? ' · en esta fase desde ' . e(fechaCorta((string) $flujo['fase_at'])) : '' ?></p>
  <?php if ($fase === 1): ?>
    <form method="post" action="oferta_accion.php" class="form"><?= $base ?><input type="hidden" name="accion" value="iterar_ia"><input type="hidden" name="ancla" value="#fases">
      <label class="campo"><span>Pide un cambio a la IA (sobre la versión <?= (int) $p['version_actual'] ?>)</span>
        <textarea name="instruccion" rows="2" maxlength="<?= INSTRUCCION_IA_MAX ?>" required placeholder="Ej.: «hazla más corta», «refuerza la experiencia en obras viales», «tono más formal»"></textarea></label>
      <p class="ayuda">La IA reescribe la redacción (resumen, propuesta de valor, enfoque, alcance, cierre y argumentos). No toca costos, evidencia ni fuentes, y no puede agregar cifras que no estén en los datos. Cada ronda queda con su nota.</p>
      <div><button class="btn primario chico" type="submit"><?= icono('historial', 15) ?>Pedir cambio a la IA</button></div></form>
    <form method="post" action="oferta_accion.php" class="form form-en-linea"><?= $base ?><input type="hidden" name="accion" value="a_validacion"><input type="hidden" name="ancla" value="#fases">
      <label class="check"><input type="checkbox" name="enlace_cliente" value="1"> Crear también un enlace de validación para el cliente, que caduca en</label> <?= $dias() ?>
      <button class="btn chico" type="submit">Enviar a validación (Fase 2) →</button></form>
  <?php elseif ($fase === 2): ?>
    <p>Maqueta de la <strong>versión <?= (int) $flujo['version_en_validacion'] ?></strong> · texto <code title="SHA-256 del texto en validación"><?= e(substr((string) $flujo['hash_en_validacion'], 0, 12)) ?>…</code>
      · <a href="propuesta_maqueta.php?codigo=<?= $cod ?>">ver maqueta</a></p>
    <?php if ($flujo['validacion'] !== null): ?>
      <div class="aviso ok"><?= icono('ok', 18) ?><div>Validada por <strong><?= e($flujo['validacion']['validador_nombre']) ?></strong> (<?= e($flujo['validacion']['validador_tipo']) ?>) el <?= e(fechaCorta((string) $flujo['validacion']['created_at'])) ?>.</div></div>
      <?php if ($esAdmin): ?>
      <form method="post" action="oferta_accion.php" class="form-en-linea"><?= $base ?><input type="hidden" name="accion" value="producir_final"><input type="hidden" name="ancla" value="#fases">
        <button class="btn primario chico" type="submit">Producir pieza final con el KV oficial (Fase 3) →</button></form>
      <?php else: ?><p class="suave">La pieza final la produce un administrador de la cuenta.</p><?php endif; ?>
    <?php else: ?>
      <?php if ($esAdmin): ?>
      <form method="post" action="oferta_accion.php" class="form-en-linea"><?= $base ?><input type="hidden" name="accion" value="validar"><input type="hidden" name="decision" value="aprobada"><input type="hidden" name="ancla" value="#fases">
        <button class="btn primario chico" type="submit">Validar (contenido, datos, precios y condiciones OK)</button></form>
      <form method="post" action="oferta_accion.php" class="form"><?= $base ?><input type="hidden" name="accion" value="validar"><input type="hidden" name="decision" value="observaciones"><input type="hidden" name="ancla" value="#fases">
        <label class="campo"><span>Observaciones (vuelve a la Fase 1)</span><textarea name="observaciones" rows="2" maxlength="<?= OBSERVACIONES_MAX ?>" required></textarea></label>
        <div><button class="btn chico" type="submit">Dejar observaciones</button></div></form>
      <?php else: ?><p class="suave">Valida un administrador de la cuenta o el cliente con el enlace de validación.</p><?php endif; ?>
      <form method="post" action="oferta_accion.php" class="form-en-linea"><?= $base ?><input type="hidden" name="accion" value="enlace_validacion"><input type="hidden" name="ancla" value="#fases">
        <?= $dias() ?> <button class="btn chico texto" type="submit"><?= icono('mas', 15) ?>Enlace de validación para el cliente</button></form>
    <?php endif; ?>
  <?php elseif ($fase === 3 && $flujo['final'] !== null): $fin = $flujo['final']; ?>
    <div class="aviso ok"><?= icono('ok', 18) ?><div>Pieza final de la <strong>versión <?= (int) $fin['version'] ?></strong> con el <?= e(KV_OFICIAL['nombre']) ?>, producida el <?= e(fechaCorta((string) $fin['created_at'])) ?>.
      Texto congelado: hash aprobado <code><?= e(substr($fin['hash_aprobado'], 0, 12)) ?>…</code> = hash final <code><?= e(substr($fin['hash_final'], 0, 12)) ?>…</code>
      · <?= (int) ($fin['verificacion']['parrafos'] ?? 0) ?> párrafos verificados íntegros en el PPT y la página.</div></div>
    <p class="ayuda">Para compartirla, crea un enlace en vivo de la v<?= (int) $fin['version'] ?> (se verá con el KV oficial). Cualquier cambio de texto exige volver a una fase anterior y validar de nuevo.</p>
  <?php endif; ?>
  <?php if ($fase !== null && $fase > 1 && ($fase === 2 || $esAdmin)): ?>
    <details><summary>Volver a una fase anterior</summary>
      <form method="post" action="oferta_accion.php" class="form"><?= $base ?><input type="hidden" name="accion" value="volver_fase"><input type="hidden" name="ancla" value="#fases">
        <label class="campo"><span>Volver a</span><select name="hacia"><option value="1">Fase 1 · Borrador e iteración</option><?php if ($fase === 3): ?><option value="2">Fase 2 · Maqueta y validación</option><?php endif; ?></select></label>
        <label class="campo"><span>Motivo (queda registrado)</span><input type="text" name="motivo" maxlength="500" required></label>
        <div><button class="btn chico texto peligro" type="submit">Volver (anula la validación vigente)</button></div></form></details>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php if ($fase === 3 && ($flujo['final']['version'] ?? null) === (int) $v['version']): ?>
  <div class="aviso ok"><?= icono('ok', 18) ?><div>Esta es la versión final (texto congelado). Presentarla en el portal sigue siendo un paso tuyo.</div></div>
<?php elseif ($p['estado'] === 'aprobada' && $p['version_aprobada'] === (int) $v['version']): ?>
  <div class="aviso ok"><?= icono('ok', 18) ?><div>Esta es la versión aprobada. Puedes compartirla con un enlace en vivo o descargarla en PPT; presentarla en el portal sigue siendo un paso tuyo.</div></div>
<?php else: ?>
  <div class="aviso"><?= icono('info', 18) ?><div>Borrador sin aprobar: revisa las cifras y los argumentos (cada uno dice de dónde sale) antes de aprobarlo. Nada se envía ni se presenta solo.</div></div>
<?php endif; ?>

<div class="grilla2 grilla-ajustes">
  <div>
    <?php if ($v['estructura']): ?>
      <?= htmlPropuestaComercial($v['estructura'], ['version' => (int) $v['version'], 'estado' => $p['estado'], 'aprobada_version' => $p['version_aprobada'], 'publica' => false,
          'logo_url' => url('assets/licitadorapp-logo-blanco-aprobado-v2.png'), 'fase' => $fase !== null ? nombreFase($fase) : null]) ?>
    <?php else: ?>
      <section class="panel"><h2>Versión de texto</h2><p class="ayuda">Esta versión se guardó a mano como texto, sin estructura (no se puede compartir por enlace ni exportar a PPT).</p>
        <p class="propuesta-vista"><?= nl2br(e((string) $v['contenido'])) ?></p></section>
    <?php endif; ?>
  </div>
  <aside>
    <section class="panel" id="enlaces">
      <h2>Enlaces en vivo</h2>
      <p class="ayuda" style="margin-top:4px">Una página de solo lectura para el mandante o tu equipo, ligada a UNA versión. Caduca sola y la puedes revocar cuando quieras. Queda registro de cada apertura.</p>
      <?php if ($nuevo): ?>
        <div class="aviso ok" role="status"><?= icono('ok', 18) ?><div><strong>Copia el enlace<?= !empty($nuevo['validacion']) ? ' de validación' : '' ?> ahora</strong> (no se vuelve a mostrar):
          <input type="text" readonly value="<?= e($nuevo['url']) ?>" aria-label="Enlace en vivo" style="width:100%;margin-top:6px"></div></div>
      <?php endif; ?>
      <?php if (!enlacesPropuestaDisponibles()): ?>
        <p class="suave">Falta activar los enlaces (migración 049).</p>
      <?php elseif ($v['estructura'] === null): ?>
        <p class="suave">Esta versión no se puede compartir: genera un borrador nuevo.</p>
      <?php else: ?>
      <form method="post" action="oferta_accion.php" class="form"><?= $base ?><input type="hidden" name="accion" value="crear_enlace"><input type="hidden" name="ancla" value="#enlaces">
        <input type="hidden" name="version" value="<?= (int) $v['version'] ?>">
        <label class="campo"><span>Caduca en</span><select name="dias"><?php foreach (ENLACE_OPCIONES_DIAS as $d): ?><option value="<?= $d ?>"<?= $d === ENLACE_DIAS_DEFECTO ? ' selected' : '' ?>><?= $d ?> día<?= $d === 1 ? '' : 's' ?></option><?php endforeach; ?></select></label>
        <div><button class="btn primario chico" type="submit"><?= icono('mas', 15) ?>Crear enlace de la v<?= (int) $v['version'] ?></button></div></form>
      <?php endif; ?>
      <?php if ($enlaces): ?>
      <ul class="lista-documentos">
        <?php foreach ($enlaces as $x): $acc = $x['accesos'] > 0 ? accesosEnlace($cuenta, $x['id'], 5) : []; ?>
        <li><?= icono('nota', 15) ?>
          <span><span>…<?= e($x['token_pista']) ?> · v<?= (int) $x['version'] ?><?= $x['proposito'] === 'validacion' ? ' · validación' : '' ?>
            <span class="pill <?= $x['estado'] === 'vigente' ? 'verde' : ($x['estado'] === 'revocado' ? 'rojo' : '') ?>"><?= e(ucfirst($x['estado'])) ?></span></span>
            <small><?= $x['estado'] === 'vigente' ? 'caduca ' . e(fechaCorta((string) $x['expira_at'])) : ($x['revocado_at'] ? 'revocado ' . e(fechaCorta((string) $x['revocado_at'])) : 'caducó ' . e(fechaCorta((string) $x['expira_at']))) ?>
              · <?= (int) $x['accesos'] ?> apertura<?= $x['accesos'] === 1 ? '' : 's' ?><?= $x['ultimo_acceso_at'] ? ', última ' . e(fechaCorta((string) $x['ultimo_acceso_at'])) : '' ?></small>
            <?php if ($acc): ?><small>Últimas aperturas:</small><?php foreach ($acc as $a): ?><small>· <?= e(fechaCorta((string) $a['created_at'])) ?>, <?= e($dispositivo($a['agente'] ?? null)) ?></small><?php endforeach; endif; ?></span>
          <?php if ($x['estado'] === 'vigente'): ?>
          <form method="post" action="oferta_accion.php" class="form-en-linea"><?= $base ?><input type="hidden" name="accion" value="revocar_enlace"><input type="hidden" name="ancla" value="#enlaces">
            <input type="hidden" name="enlace_id" value="<?= (int) $x['id'] ?>"><button class="btn chico texto peligro" type="submit">Revocar</button></form>
          <?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </section>
    <?php if ($conFases): ?>
    <section class="panel" id="rondas">
      <h2>Rondas (control de cambios)</h2>
      <p class="ayuda" style="margin-top:4px">Cada ronda es una versión con la nota de qué cambió y por qué. Volver a una ronda crea otra versión: nada se borra.</p>
      <ol class="actividad-lista rondas">
        <?php foreach ($rondas as $rd): ?>
        <li><span class="pill<?= $rd['version'] === (int) $v['version'] ? ' azul' : '' ?>">v<?= $rd['version'] ?></span>
          <a href="propuesta_comercial.php?codigo=<?= $cod ?>&amp;version=<?= $rd['version'] ?>"><?= e($tiposRonda[$rd['tipo']] ?? $rd['tipo']) ?></a>
          <small><?= e($rd['nota']) ?></small>
          <?php if ($rd['instruccion']): ?><small>Pedido: «<?= e($rd['instruccion']) ?>»</small><?php endif; ?>
          <small><?= e(textoAutor($rd['autor'] ?? null, $rd['origen'] ?? 'panel')) ?> · <?= e(fechaCorta($rd['fecha'])) ?><?= $rd['version'] === $p['version_aprobada'] ? ' · aprobada' : '' ?></small>
          <?php if ($fase === 1 && $rd['version'] !== $p['version_actual']): ?>
          <form method="post" action="oferta_accion.php" class="form-en-linea"><?= $base ?><input type="hidden" name="accion" value="restaurar_ronda"><input type="hidden" name="ancla" value="#rondas">
            <input type="hidden" name="version" value="<?= $rd['version'] ?>"><button class="btn chico texto" type="submit">Volver a esta ronda</button></form>
          <?php endif; ?></li>
        <?php endforeach; ?>
      </ol>
    </section>
    <section class="panel" id="validaciones">
      <h2>Validaciones y fases</h2>
      <?php if (!$validaciones && !$eventos): ?><p class="suave">Aún no hay validaciones ni cambios de fase.</p><?php endif; ?>
      <ul class="actividad-lista">
        <?php foreach ($validaciones as $va): ?>
        <li><span class="pill <?= $va['decision'] === 'aprobada' ? 'verde' : 'ambar' ?>"><?= $va['decision'] === 'aprobada' ? 'Aprobada' : 'Observaciones' ?></span> v<?= $va['version'] ?>
          · <?= e($va['validador_nombre']) ?> (<?= e($va['validador_tipo']) ?>)<?= $va['vigente'] ? '' : ' · sin efecto' ?>
          <?php if ($va['observaciones']): ?><small>«<?= e(mb_strimwidth((string) $va['observaciones'], 0, 300, '…')) ?>»</small><?php endif; ?>
          <small><?= e(fechaCorta((string) $va['created_at'])) ?> · texto <?= e(substr($va['texto_sha256'], 0, 12)) ?>…</small></li>
        <?php endforeach; ?>
        <?php foreach ($eventos as $ev): ?>
        <li><span class="pill">F<?= $ev['desde'] ?> → F<?= $ev['hacia'] ?></span> <?= e(str_replace('_', ' ', $ev['tipo'])) ?><?= $ev['autor_nombre'] ? ' · ' . e($ev['autor_nombre']) : '' ?>
          <?php if ($ev['motivo']): ?><small><?= e(mb_strimwidth((string) $ev['motivo'], 0, 240, '…')) ?></small><?php endif; ?>
          <small><?= e(fechaCorta((string) $ev['created_at'])) ?></small></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php else: ?>
    <section class="panel">
      <h2>Versiones</h2>
      <ul class="actividad-lista">
        <?php foreach ($historial as $h): ?>
        <li><span class="pill<?= (int) $h['version'] === (int) $v['version'] ? ' azul' : '' ?>">v<?= (int) $h['version'] ?></span>
          <a href="propuesta_comercial.php?codigo=<?= $cod ?>&amp;version=<?= (int) $h['version'] ?>"><?= e(mb_strimwidth((string) ($h['titulo'] ?: 'sin título'), 0, 60, '…')) ?></a>
          <small><?= e(textoAutor($h['autor'] ?? null, $h['origen'] ?? 'panel')) ?> · <?= e(fechaCorta($h['created_at'])) ?><?= (int) $h['version'] === $p['version_aprobada'] ? ' · aprobada' : '' ?></small></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>
  </aside>
</div>
<?php shellFin(['panel.js', 'propuesta-vivo.js']);
