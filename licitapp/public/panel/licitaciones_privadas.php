<?php
/**
 * Licitaciones privadas de la empresa: por invitación directa, sin ChileCompra. Admin crea y edita; miembro
 * solo lee. Formulario de nueva + subida multi-archivo con el patrón de expediente (sha256 content-addressed).
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require_once __DIR__ . '/../../config/licitaciones_privadas.php';
require_once __DIR__ . '/../../config/expediente.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$esAdmin = $u['rol'] === 'admin';

$privadaActiva = null;
$errorFormulario = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verificarCsrf();
    if (!$esAdmin) {
        http_response_code(403);
        flash('error', 'Solo los administradores pueden crear licitaciones privadas.');
        redirigir('panel/licitaciones_privadas.php');
    }
    $accion = (string) ($_POST['accion'] ?? '');
    try {
        if ($accion === 'crear') {
            $nueva = crearLicitacionPrivada($cuenta, [
                'nombre' => $_POST['nombre'] ?? '',
                'descripcion' => $_POST['descripcion'] ?? '',
                'organismo_nombre' => $_POST['organismo_nombre'] ?? '',
                'tipo' => $_POST['tipo'] ?? '',
                'moneda' => $_POST['moneda'] ?? 'CLP',
                'monto_estimado' => $_POST['monto_estimado'] ?? null,
                'fecha_cierre' => $_POST['fecha_cierre'] ?? '',
            ], autorPanel($u));
            // Archivos (multi-upload opcional)
            if (!empty($_FILES['archivos']['name'][0] ?? null)) {
                foreach ((array) $_FILES['archivos']['name'] as $i => $nombre) {
                    $error = (int) ($_FILES['archivos']['error'][$i] ?? UPLOAD_ERR_NO_FILE);
                    if ($error === UPLOAD_ERR_NO_FILE) {
                        continue;
                    }
                    if ($error !== UPLOAD_ERR_OK) {
                        throw new InvalidArgumentException('No pudimos recibir "' . $nombre . '".');
                    }
                    guardarDocumentoLicitacion(
                        $cuenta,
                        (int) $nueva['id'],
                        (string) $_FILES['archivos']['tmp_name'][$i],
                        (string) $nombre,
                        ['tipo' => $_POST['tipos'][$i] ?? 'otro'],
                        autorPanel($u),
                        true
                    );
                }
            }
            flash('ok', 'Licitación privada "' . $nueva['nombre'] . '" (' . $nueva['codigo'] . ') creada.');
            redirigir('panel/licitaciones_privadas.php?id=' . $nueva['id']);
        }
        if ($accion === 'subir' && !empty($_POST['licitacion_id'])) {
            $idPriv = (int) $_POST['licitacion_id'];
            if (licitacionPrivadaPorId($cuenta, $idPriv) === null) {
                throw new InvalidArgumentException('La licitación privada no existe.');
            }
            $subidas = 0;
            foreach ((array) ($_FILES['archivos']['name'] ?? []) as $i => $nombre) {
                $error = (int) ($_FILES['archivos']['error'][$i] ?? UPLOAD_ERR_NO_FILE);
                if ($error === UPLOAD_ERR_NO_FILE || $nombre === '') {
                    continue;
                }
                if ($error !== UPLOAD_ERR_OK) {
                    throw new InvalidArgumentException('No pudimos recibir "' . $nombre . '".');
                }
                guardarDocumentoLicitacion($cuenta, $idPriv, (string) $_FILES['archivos']['tmp_name'][$i], (string) $nombre,
                    ['tipo' => $_POST['tipos'][$i] ?? 'otro'], autorPanel($u), true);
                $subidas++;
            }
            flash('ok', $subidas === 1 ? '1 documento subido.' : $subidas . ' documentos subidos.');
            redirigir('panel/licitaciones_privadas.php?id=' . $idPriv);
        }
        if (in_array($accion, ['publicar', 'cerrar', 'invitar', 'adjudicar', 'descartar'], true) && !empty($_POST['licitacion_id'])) {
            $idPriv = (int) $_POST['licitacion_id'];
            if ($accion === 'publicar') {
                $p = publicarLicitacionPrivada($cuenta, $idPriv);
                flash('ok', 'Publicaste "' . $p['nombre'] . '": ahora la ven las cuentas que invites.');
            } elseif ($accion === 'cerrar') {
                $p = cerrarLicitacionPrivada($cuenta, $idPriv);
                flash('ok', 'Cerraste "' . $p['nombre'] . '": ya no recibe ofertas.');
            } elseif ($accion === 'adjudicar') {
                $ganadora = (int) ($_POST['ofertante_account_id'] ?? 0);
                $p = adjudicarLicitacionPrivada($cuenta, $idPriv, $ganadora);
                flash('ok', 'Adjudicaste "' . $p['nombre'] . '".');
            } elseif ($accion === 'descartar') {
                descartarInvitacionOfertante($cuenta, $idPriv, (int) ($_POST['ofertante_account_id'] ?? 0));
                flash('ok', 'Invitación descartada.');
            } else { // invitar
                $ofertante = (int) ($_POST['ofertante_account_id'] ?? 0);
                if ($ofertante <= 0) {
                    throw new InvalidArgumentException('Elige una cuenta ofertante para invitar.');
                }
                invitarOfertante($cuenta, $idPriv, $ofertante, autorPanel($u));
                flash('ok', 'Invitación enviada.');
            }
            redirigir('panel/licitaciones_privadas.php?id=' . $idPriv);
        }
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    } catch (RuntimeException $e) {
        flash('error', 'No pudimos guardar el archivo: ' . $e->getMessage());
    }
    redirigir('panel/licitaciones_privadas.php');
}

$seleccionada = isset($_GET['id']) && ctype_digit((string) $_GET['id']) ? (int) $_GET['id'] : 0;
if ($seleccionada > 0) {
    $privadaActiva = licitacionPrivadaPorId($cuenta, $seleccionada);
}
$lista = licitacionesPrivadas($cuenta);

shellInicio('licitaciones_privadas', 'Licitaciones privadas', $u, false);
?>
<div class="cabecera">
  <div>
    <span class="eyebrow"><?= icono('candado', 15) ?>Invitación directa, sin ChileCompra</span>
    <h1>Licitaciones privadas</h1>
    <p>Las ves solo tú y tu equipo. Sube las bases y el resto de los documentos desde aquí; también puedes hacerlo por WhatsApp (próxima fase).</p>
  </div>
</div>

<?php if ($esAdmin): ?>
<section class="panel-filtros" aria-label="Nueva licitación privada">
  <div class="panel-filtros-cab"><h2>Nueva licitación privada</h2></div>
  <form method="post" enctype="multipart/form-data" class="form-privada" data-form-nueva-privada>
    <?= campoCsrf() ?>
    <input type="hidden" name="accion" value="crear">
    <div class="panel-filtros-campos">
      <label class="filtro-campo"><span>Nombre *</span>
        <input type="text" name="nombre" maxlength="500" required value="<?= e((string) ($_POST['nombre'] ?? '')) ?>"></label>
      <label class="filtro-campo"><span>Organismo o cliente</span>
        <input type="text" name="organismo_nombre" maxlength="255" value="<?= e((string) ($_POST['organismo_nombre'] ?? '')) ?>"></label>
      <label class="filtro-campo"><span>Fecha de cierre</span>
        <input type="datetime-local" name="fecha_cierre" value="<?= e((string) ($_POST['fecha_cierre'] ?? '')) ?>"></label>
      <label class="filtro-campo"><span>Moneda</span>
        <select name="moneda">
          <?php foreach (['CLP', 'UF', 'USD', 'EUR', 'UTM'] as $m): ?>
            <option value="<?= e($m) ?>"<?= ($_POST['moneda'] ?? 'CLP') === $m ? ' selected' : '' ?>><?= e($m) ?></option>
          <?php endforeach; ?>
        </select></label>
      <label class="filtro-campo"><span>Monto estimado</span>
        <input type="number" name="monto_estimado" step="0.01" min="0" value="<?= e((string) ($_POST['monto_estimado'] ?? '')) ?>"></label>
    </div>
    <div class="panel-filtros-campos">
      <label class="filtro-campo" style="flex:1 1 100%"><span>Descripción</span>
        <textarea name="descripcion" rows="4" maxlength="20000"><?= e((string) ($_POST['descripcion'] ?? '')) ?></textarea></label>
    </div>
    <div class="panel-filtros-campos">
      <label class="filtro-campo" style="flex:1 1 100%"><span>Documentos (opcional, hasta 25 MB cada uno)</span>
        <input type="file" name="archivos[]" multiple></label>
    </div>
    <div class="panel-filtros-campos">
      <button class="btn primario" type="submit"><?= icono('mas', 16) ?>Crear licitación privada</button>
    </div>
  </form>
</section>
<?php endif; ?>

<section class="resultados" aria-labelledby="privadas-titulo">
  <h2 id="privadas-titulo"><?= icono('candado', 18) ?>Mis licitaciones privadas <span class="tenue">(<?= count($lista) ?>)</span></h2>
  <?php if (!$lista): ?>
    <div class="vacio">
      <span class="vacio-icono"><?= icono('candado', 28) ?></span>
      <h2>Aún no tienes licitaciones privadas</h2>
      <p>Crea una para subir sus bases y anexos; solo las verá tu empresa.</p>
    </div>
  <?php else: ?>
    <div class="lista">
      <?php foreach ($lista as $l): ?>
        <article class="res">
          <div class="res-cuerpo">
            <div class="op-identidad">
              <span><?= e($l['codigo']) ?></span>
              <span class="op-abierta" style="background:#4b1d87;color:#fff">Privada</span>
              <?php [$rotuloEstado, $colorEstado] = ESTADOS_PUBLICACION_PRIVADA[$l['estado_publicacion']] ?? ['—', '#64748b']; ?>
              <span class="op-abierta" style="background:<?= e($colorEstado) ?>;color:#fff"><?= e($rotuloEstado) ?></span>
              <?php if ($l['tipo']): ?><span><?= e($l['tipo']) ?></span><?php endif; ?>
            </div>
            <h3><a href="?id=<?= (int) $l['id'] ?>"><?= e(tituloLegible($l['nombre'])) ?></a></h3>
            <div class="op-meta">
              <?php if ($l['organismo_nombre']): ?><span><?= icono('edificio', 15) ?><?= e(nombrePropio($l['organismo_nombre'])) ?></span><?php endif; ?>
              <?php if ($l['fecha_cierre']): ?><span><?= icono('reloj', 15) ?><?= e(textoCierre($l['fecha_cierre'])) ?></span><?php endif; ?>
              <?php if ($l['monto_estimado']): ?><span><?= icono('dinero', 15) ?><?= e(montoTexto(['monto_estimado' => $l['monto_estimado'], 'moneda' => $l['moneda'], 'tipo' => $l['tipo']])) ?></span><?php endif; ?>
            </div>
          </div>
          <div class="res-lado">
            <span class="pill">Creada el <?= e(fechaCorta($l['created_at'], false)) ?></span>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<?php if ($privadaActiva !== null):
    $docs = documentosLicitacionPrivada($cuenta, (int) $privadaActiva['id']); ?>
  <?php
    [$rotuloEstado, $colorEstado] = ESTADOS_PUBLICACION_PRIVADA[$privadaActiva['estado_publicacion']] ?? ['—', '#64748b'];
    $invitaciones = invitacionesDeLicitacion($cuenta, (int) $privadaActiva['id']); ?>
  <section class="resultados" aria-labelledby="priv-detalle" style="margin-top:32px">
    <h2 id="priv-detalle"><?= icono('candado', 18) ?><?= e($privadaActiva['codigo']) ?> · <?= e(tituloLegible($privadaActiva['nombre'])) ?>
      <span class="op-abierta" style="background:<?= e($colorEstado) ?>;color:#fff"><?= e($rotuloEstado) ?></span></h2>
    <p class="resultados-ayuda"><?= icono('info', 14) ?>Documentos guardados en storage privado (fuera de public/); la descarga siempre es autenticada.</p>

    <?php if ($esAdmin): ?>
    <div class="panel-filtros-campos" style="gap:10px;align-items:center">
      <?php if ($privadaActiva['estado_publicacion'] === 'borrador'): ?>
        <form method="post" onsubmit="return confirm('¿Publicar esta licitación? La verán las cuentas que invites.')">
          <?= campoCsrf() ?><input type="hidden" name="accion" value="publicar"><input type="hidden" name="licitacion_id" value="<?= (int) $privadaActiva['id'] ?>">
          <button class="btn primario" type="submit"><?= icono('ok', 15) ?>Publicar</button></form>
        <span class="tenue">En borrador: solo tu empresa la ve. Invita antes o después de publicar.</span>
      <?php elseif ($privadaActiva['estado_publicacion'] === 'publicada'): ?>
        <form method="post" onsubmit="return confirm('¿Cerrar esta licitación? Dejará de recibir ofertas.')">
          <?= campoCsrf() ?><input type="hidden" name="accion" value="cerrar"><input type="hidden" name="licitacion_id" value="<?= (int) $privadaActiva['id'] ?>">
          <button class="btn" type="submit"><?= icono('candado', 15) ?>Cerrar</button></form>
        <span class="tenue">Publicada el <?= e(fechaCorta($privadaActiva['publicada_at'], false)) ?>.</span>
      <?php elseif ($privadaActiva['estado_publicacion'] === 'cerrada'): ?>
        <span class="tenue">Cerrada el <?= e(fechaCorta($privadaActiva['cerrada_at'], false)) ?>. Adjudica a una de las ofertas recibidas abajo.</span>
      <?php elseif ($privadaActiva['estado_publicacion'] === 'adjudicada'): ?>
        <span class="tenue">Adjudicada el <?= e(fechaCorta($privadaActiva['adjudicada_at'], false)) ?>.</span>
      <?php endif; ?>
    </div>

    <h3 style="margin-top:22px"><?= icono('usuarios', 16) ?>Ofertantes invitados <span class="tenue">(<?= count($invitaciones) ?>)</span></h3>
    <?php if ($invitaciones): ?>
      <div class="lista">
        <?php foreach ($invitaciones as $inv): ?>
          <article class="res"><div class="res-cuerpo"><h3 style="font-size:15px"><?= e($inv['ofertante_nombre']) ?></h3>
            <div class="op-meta"><span class="pill"><?= e(ESTADOS_INVITACION[$inv['estado']] ?? $inv['estado']) ?></span>
              <span>Invitada <?= e(haceCuanto($inv['created_at'])) ?><?= $inv['invitada_por_nombre'] ? ' por ' . e($inv['invitada_por_nombre']) : '' ?></span></div>
          </div></article>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <p class="tenue">Aún no has invitado a nadie.</p>
    <?php endif; ?>
    <?php $puedeInvitar = in_array($privadaActiva['estado_publicacion'], ['borrador', 'publicada'], true); ?>
    <?php if ($puedeInvitar && ($invitables = cuentasOfertantesInvitables($cuenta, (int) $privadaActiva['id']))): ?>
      <form method="post" class="panel-filtros-campos" style="gap:10px;align-items:flex-end;margin-top:10px">
        <?= campoCsrf() ?><input type="hidden" name="accion" value="invitar"><input type="hidden" name="licitacion_id" value="<?= (int) $privadaActiva['id'] ?>">
        <label class="filtro-campo"><span>Invitar a una cuenta ofertante</span>
          <select name="ofertante_account_id" required>
            <option value="">Elige una empresa…</option>
            <?php foreach ($invitables as $o): ?><option value="<?= (int) $o['id'] ?>"><?= e($o['nombre']) ?></option><?php endforeach; ?>
          </select></label>
        <button class="btn primario" type="submit"><?= icono('seguir', 15) ?>Invitar</button>
      </form>
    <?php elseif ($puedeInvitar): ?>
      <p class="tenue">No hay más cuentas ofertantes disponibles para invitar.</p>
    <?php endif; ?>

    <?php if (in_array($privadaActiva['estado_publicacion'], ['publicada', 'cerrada', 'adjudicada'], true)):
        $ofertas = ofertasRecibidas($cuenta, (int) $privadaActiva['id']);
        $adjudicada = $privadaActiva['estado_publicacion'] === 'adjudicada'; ?>
      <h3 style="margin-top:22px"><?= icono('dinero', 16) ?>Ofertas recibidas <span class="tenue">(<?= count($ofertas) ?>)</span></h3>
      <?php if (!$ofertas): ?>
        <p class="tenue">Todavía no recibes ofertas.</p>
      <?php else: ?>
        <div class="lista">
          <?php foreach ($ofertas as $of): $esGanadora = $adjudicada && $privadaActiva['adjudicada_account_id'] === $of['ofertante_account_id']; ?>
            <article class="res">
              <div class="res-cuerpo">
                <h3 style="font-size:15px"><?= e($of['ofertante_nombre']) ?><?php if ($esGanadora): ?> <span class="op-abierta" style="background:#1d7a46;color:#fff">Adjudicada</span><?php endif; ?></h3>
                <div class="op-meta">
                  <span><?= icono('dinero', 15) ?><?= $of['monto_oferta'] !== null ? e(montoTexto(['monto_estimado' => $of['monto_oferta'], 'moneda' => $privadaActiva['moneda'], 'tipo' => $privadaActiva['tipo']])) : 'Sin monto' ?></span>
                  <span>Ofertó <?= e(haceCuanto($of['ofertada_at'])) ?></span>
                </div>
                <?php if ($of['resumen']): ?><p style="margin-top:8px;white-space:pre-line"><?= e($of['resumen']) ?></p><?php endif; ?>
              </div>
              <?php if ($esAdmin && !$adjudicada): ?>
                <div class="res-lado">
                  <form method="post" onsubmit="return confirm('¿Adjudicar a <?= e(addslashes($of['ofertante_nombre'])) ?>? Esta decisión cierra la licitación.')">
                    <?= campoCsrf() ?><input type="hidden" name="accion" value="adjudicar"><input type="hidden" name="licitacion_id" value="<?= (int) $privadaActiva['id'] ?>">
                    <input type="hidden" name="ofertante_account_id" value="<?= (int) $of['ofertante_account_id'] ?>">
                    <button class="btn primario chico" type="submit"><?= icono('trofeo', 15) ?>Adjudicar</button>
                  </form>
                </div>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($esAdmin): ?>
      <form method="post" enctype="multipart/form-data" class="form-subir-docs">
        <?= campoCsrf() ?>
        <input type="hidden" name="accion" value="subir">
        <input type="hidden" name="licitacion_id" value="<?= (int) $privadaActiva['id'] ?>">
        <div class="panel-filtros-campos">
          <label class="filtro-campo" style="flex:1 1 100%"><span>Agregar documentos</span>
            <input type="file" name="archivos[]" multiple></label>
          <button class="btn primario" type="submit"><?= icono('mas', 15) ?>Subir</button>
        </div>
      </form>
    <?php endif; ?>
    <div class="lista">
      <?php if (!$docs): ?>
        <p class="tenue">Aún no hay documentos.</p>
      <?php else: foreach ($docs as $d): ?>
        <article class="res">
          <div class="res-cuerpo">
            <h3><?= e($d['nombre']) ?></h3>
            <div class="op-meta">
              <span><?= e(TIPOS_DOCUMENTO_LICITACION[$d['tipo']] ?? $d['tipo']) ?></span>
              <span><?= e(number_format($d['bytes'] / 1024, 0, ',', '.')) ?> KB</span>
              <span><?= e($d['mime']) ?></span>
              <span>Subido <?= e(haceCuanto($d['created_at'])) ?><?= $d['subido_por_nombre'] ? ' por ' . e($d['subido_por_nombre']) : '' ?></span>
              <?php if ($d['anulado']): ?><span class="pill">Retirado</span><?php endif; ?>
            </div>
          </div>
          <div class="res-lado">
            <a class="btn chico" href="<?= e(url('api/v1/licitacion_documento_contenido.php?id=' . (int) $d['id'])) ?>" rel="noopener"><?= icono('descargar', 15) ?>Descargar</a>
          </div>
        </article>
      <?php endforeach; endif; ?>
    </div>
  </section>
<?php endif; ?>
<?php shellFin(); ?>
