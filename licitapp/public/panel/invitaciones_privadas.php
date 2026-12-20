<?php
/**
 * Invitaciones privadas (lado ofertante, Fase 2, SOLO LECTURA): las licitaciones privadas publicadas a las que la
 * cuenta ofertante fue invitada, con su ficha y documentos. Abrir una ficha marca la invitación como "vista".
 * Ofertar es Fase 3: el enganche queda señalado abajo (no implementado aquí).
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require_once __DIR__ . '/../../config/licitaciones_privadas.php';
require_once __DIR__ . '/../../config/expediente.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$esAdmin = $u['rol'] === 'admin';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verificarCsrf();
    $idPriv = (int) ($_POST['licitacion_id'] ?? 0);
    try {
        if (!$esAdmin) {
            throw new InvalidArgumentException('Solo un administrador de la cuenta puede enviar la oferta.');
        }
        if (($_POST['accion'] ?? '') === 'ofertar') {
            ofertarPrivada($cuenta, $idPriv, ['monto_oferta' => $_POST['monto_oferta'] ?? null, 'resumen' => $_POST['resumen'] ?? ''], autorPanel($u));
            flash('ok', 'Enviaste tu oferta.');
        }
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    }
    redirigir('panel/invitaciones_privadas.php' . ($idPriv > 0 ? '?id=' . $idPriv : ''));
}

$seleccionada = isset($_GET['id']) && ctype_digit((string) $_GET['id']) ? (int) $_GET['id'] : 0;
$ficha = null;
if ($seleccionada > 0) {
    $ficha = licitacionPrivadaParaViewer($cuenta, $seleccionada);
    // Solo cuentas invitadas (no la dueña: eso va en su propio panel) y con la privada ya publicada.
    if ($ficha !== null && ($ficha['es_duena'] || $ficha['estado_publicacion'] === 'borrador')) {
        $ficha = null;
    }
    if ($ficha !== null) {
        marcarInvitacionVista($cuenta, $seleccionada);
        $ficha = licitacionPrivadaParaViewer($cuenta, $seleccionada);
    }
}
$lista = invitacionesParaOfertante($cuenta);

shellInicio('invitaciones', 'Invitaciones privadas', $u, false);
?>
<div class="cabecera">
  <div>
    <span class="eyebrow"><?= icono('candado', 15) ?>Por invitación directa</span>
    <h1>Invitaciones privadas</h1>
    <p>Licitaciones privadas a las que te invitaron. Revisa la ficha y sus documentos; ofertar llega en la próxima fase.</p>
  </div>
</div>

<section class="resultados" aria-labelledby="inv-titulo">
  <h2 id="inv-titulo"><?= icono('candado', 18) ?>Te invitaron <span class="tenue">(<?= count($lista) ?>)</span></h2>
  <?php if (!$lista): ?>
    <div class="vacio">
      <span class="vacio-icono"><?= icono('candado', 28) ?></span>
      <h2>Aún no tienes invitaciones</h2>
      <p>Cuando una empresa te invite a una licitación privada, aparecerá aquí.</p>
    </div>
  <?php else: ?>
    <div class="lista">
      <?php foreach ($lista as $l): ?>
        <article class="res">
          <div class="res-cuerpo">
            <div class="op-identidad">
              <span><?= e($l['codigo']) ?></span>
              <span class="op-abierta" style="background:#4b1d87;color:#fff">Privada</span>
              <?php [$rEstado, $cEstado] = ESTADOS_PUBLICACION_PRIVADA[$l['estado_publicacion']] ?? ['—', '#64748b']; ?>
              <span class="op-abierta" style="background:<?= e($cEstado) ?>;color:#fff"><?= e($rEstado) ?></span>
            </div>
            <h3><a href="?id=<?= (int) $l['id'] ?>"><?= e(tituloLegible($l['nombre'])) ?></a></h3>
            <div class="op-meta">
              <span><?= icono('empresa', 15) ?><?= e(nombrePropio($l['demandante_nombre'])) ?></span>
              <?php if ($l['fecha_cierre']): ?><span><?= icono('reloj', 15) ?><?= e(textoCierre($l['fecha_cierre'])) ?></span><?php endif; ?>
              <?php if ($l['monto_estimado']): ?><span><?= icono('dinero', 15) ?><?= e(montoTexto(['monto_estimado' => $l['monto_estimado'], 'moneda' => $l['moneda'], 'tipo' => $l['tipo']])) ?></span><?php endif; ?>
            </div>
          </div>
          <div class="res-lado">
            <span class="pill"><?= e(ESTADOS_INVITACION[$l['invitacion_estado']] ?? $l['invitacion_estado']) ?></span>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<?php if ($ficha !== null):
    $docs = documentosLicitacionParaViewer($cuenta, (int) $ficha['id']); ?>
  <section class="resultados" aria-labelledby="inv-detalle" style="margin-top:32px">
    <h2 id="inv-detalle"><?= icono('candado', 18) ?><?= e($ficha['codigo']) ?> · <?= e(tituloLegible($ficha['nombre'])) ?></h2>
    <div class="op-meta">
      <?php if ($ficha['organismo_nombre']): ?><span><?= icono('edificio', 15) ?><?= e(nombrePropio($ficha['organismo_nombre'])) ?></span><?php endif; ?>
      <?php if ($ficha['fecha_cierre']): ?><span><?= icono('reloj', 15) ?><?= e(textoCierre($ficha['fecha_cierre'])) ?></span><?php endif; ?>
      <?php if ($ficha['monto_estimado']): ?><span><?= icono('dinero', 15) ?><?= e(montoTexto(['monto_estimado' => $ficha['monto_estimado'], 'moneda' => $ficha['moneda'], 'tipo' => $ficha['tipo']])) ?></span><?php endif; ?>
    </div>
    <?php if ($ficha['descripcion']): ?><p style="margin-top:12px;white-space:pre-line"><?= e($ficha['descripcion']) ?></p><?php endif; ?>

    <h3 style="margin-top:22px"><?= icono('nota', 16) ?>Documentos</h3>
    <div class="lista">
      <?php if (!$docs): ?>
        <p class="tenue">Esta licitación aún no tiene documentos.</p>
      <?php else: foreach ($docs as $d): ?>
        <article class="res">
          <div class="res-cuerpo">
            <h3 style="font-size:15px"><?= e($d['nombre']) ?></h3>
            <div class="op-meta">
              <span><?= e(TIPOS_DOCUMENTO_LICITACION[$d['tipo']] ?? $d['tipo']) ?></span>
              <span><?= e(number_format($d['bytes'] / 1024, 0, ',', '.')) ?> KB</span>
            </div>
          </div>
          <div class="res-lado">
            <a class="btn chico" href="<?= e(url('api/v1/licitacion_documento_contenido.php?id=' . (int) $d['id'])) ?>" rel="noopener"><?= icono('descargar', 15) ?>Descargar</a>
          </div>
        </article>
      <?php endforeach; endif; ?>
    </div>
    <?php
      $miOferta = ofertaDeLaCuenta($cuenta, (int) $ficha['id']) ?? ['monto_oferta' => null, 'resumen' => null];
      $yaOferto = $ficha['invitacion_estado'] === 'ofertada'; ?>
    <h3 style="margin-top:22px"><?= icono('dinero', 16) ?>Tu oferta</h3>
    <?php if ($ficha['estado_publicacion'] !== 'publicada'): ?>
      <p class="tenue"><?php if ($ficha['estado_publicacion'] === 'adjudicada' && $ficha['adjudicada_account_id'] === $cuenta): ?>
        ¡Esta licitación te fue adjudicada!<?php elseif ($ficha['estado_publicacion'] === 'adjudicada'): ?>
        Esta licitación ya fue adjudicada.<?php else: ?>
        Esta licitación está <?= e(ESTADOS_PUBLICACION_PRIVADA[$ficha['estado_publicacion']][0] ?? $ficha['estado_publicacion']) ?>: ya no recibe ofertas.<?php endif; ?>
        <?php if ($miOferta && $miOferta['monto_oferta'] !== null): ?> Tu oferta fue <?= e(montoTexto(['monto_estimado' => $miOferta['monto_oferta'], 'moneda' => $ficha['moneda'], 'tipo' => $ficha['tipo']])) ?>.<?php endif; ?>
      </p>
    <?php elseif (!$esAdmin): ?>
      <p class="tenue">Solo un administrador de tu cuenta puede enviar la oferta.<?php if ($yaOferto): ?> Ya enviaron una oferta.<?php endif; ?></p>
    <?php else: ?>
      <?php if ($yaOferto): ?><p class="resultados-ayuda"><?= icono('ok', 14) ?>Ya enviaste tu oferta. Puedes actualizarla mientras la licitación siga publicada.</p><?php endif; ?>
      <form method="post" class="panel-filtros-campos" style="gap:10px;align-items:flex-end">
        <?= campoCsrf() ?><input type="hidden" name="accion" value="ofertar"><input type="hidden" name="licitacion_id" value="<?= (int) $ficha['id'] ?>">
        <label class="filtro-campo"><span>Monto de tu oferta (<?= e($ficha['moneda'] ?: 'CLP') ?>) *</span>
          <input type="number" name="monto_oferta" step="0.01" min="0" required value="<?= e($miOferta['monto_oferta'] !== null ? (string) $miOferta['monto_oferta'] : '') ?>"></label>
        <label class="filtro-campo" style="flex:1 1 100%"><span>Mensaje o propuesta (opcional)</span>
          <textarea name="resumen" rows="3" maxlength="20000"><?= e((string) ($miOferta['resumen'] ?? '')) ?></textarea></label>
        <button class="btn primario" type="submit"><?= icono('ok', 15) ?><?= $yaOferto ? 'Actualizar oferta' : 'Enviar oferta' ?></button>
      </form>
    <?php endif; ?>
  </section>
<?php endif; ?>
<?php shellFin(); ?>
