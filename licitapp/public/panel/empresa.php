<?php
/**
 * Ficha de una empresa (solo superadministrador): estado y plan, su equipo (agregar usuario, nueva contraseña,
 * quitar o devolver acceso, rol), sus API keys (revocar) y cuánto usa el panel. Sirve para dar soporte sin
 * entrar a su cuenta. Las acciones redirigen; las contraseñas se muestran una vez.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';

$u = requerirSuperadmin();
$id = (int) ($_GET['id'] ?? $_POST['empresa_id'] ?? 0);
$empresa = empresaPorId($id);
if ($empresa === null) {
    http_response_code(404);
    exit('Esa empresa no existe.');
}
$aqui = 'panel/empresa.php?id=' . $id;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verificarCsrf();
    $accion = (string) ($_POST['accion'] ?? '');
    $usuarioId = (int) ($_POST['usuario_id'] ?? 0);
    $db = getDB();
    // Usuario de ESTA empresa (las acciones nunca alcanzan a otra).
    $deLaEmpresa = static function (int $usuarioId) use ($db, $id): array {
        $s = $db->prepare('SELECT id, email, nombre FROM usuarios WHERE id = ? AND account_id = ?');
        $s->execute([$usuarioId, $id]);
        return $s->fetch() ?: throw new InvalidArgumentException('Ese usuario no es de esta empresa.');
    };
    try {
        if ($usuarioId === (int) $u['id'] && in_array($accion, ['restablecer', 'acceso', 'rol'], true)) {
            throw new InvalidArgumentException('Tu propio acceso se administra en Mi cuenta.');
        }
        switch ($accion) {
            case 'estado':
                $nuevo = (string) ($_POST['estado'] ?? '');
                cambiarEstadoEmpresa($id, $nuevo, $u);
                flash('ok', $nuevo === 'activa' ? 'Empresa activa: puede entrar al panel.' : 'Empresa ' . mb_strtolower(ESTADOS_EMPRESA[$nuevo]) . ': sin acceso; sus datos se conservan.');
                break;
            case 'plan':
                cambiarPlanEmpresa($id, (string) ($_POST['plan'] ?? ''), (string) ($_POST['nota'] ?? ''));
                flash('ok', 'Plan y nota guardados.');
                break;
            case 'usuario':
                $nuevo = crearUsuario($id, (string) ($_POST['email'] ?? ''), (string) ($_POST['nombre'] ?? ''), (string) ($_POST['rol'] ?? 'miembro'));
                $_SESSION['clave_unica'] = ['titulo' => 'Usuario agregado', 'email' => $nuevo['email'], 'clave' => $nuevo['clave'],
                    'texto' => 'Entrégale esta contraseña por un canal seguro; no se vuelve a mostrar.'];
                break;
            case 'restablecer':
                $x = $deLaEmpresa($usuarioId);
                $_SESSION['clave_unica'] = ['titulo' => 'Nueva contraseña', 'email' => $x['email'], 'clave' => restablecerClave($id, $usuarioId),
                    'texto' => 'La anterior dejó de funcionar. Entrégala por un canal seguro; no se vuelve a mostrar.'];
                // Que intentos fallidos previos no bloqueen el ingreso con la contraseña nueva.
                $db->prepare('DELETE FROM rate_limits WHERE clave = ?')->execute(['login-email:' . sha1($x['email'])]);
                break;
            case 'acceso':
                $deLaEmpresa($usuarioId);
                $activo = ($_POST['activo'] ?? '') === '1';
                $db->prepare('UPDATE usuarios SET activo = ? WHERE id = ? AND account_id = ?')->execute([(int) $activo, $usuarioId, $id]);
                flash('ok', $activo ? 'Acceso devuelto.' : 'Acceso quitado: sale del panel de inmediato.');
                break;
            case 'rol':
                $deLaEmpresa($usuarioId);
                $rol = ($_POST['rol'] ?? '') === 'admin' ? 'admin' : 'miembro';
                $db->prepare('UPDATE usuarios SET rol = ? WHERE id = ? AND account_id = ?')->execute([$rol, $usuarioId, $id]);
                flash('ok', $rol === 'admin' ? 'Ahora es administrador de la empresa.' : 'Ahora es miembro del equipo.');
                break;
            case 'revocar_key':
                $s = $db->prepare('UPDATE api_keys SET revoked_at = NOW() WHERE id = ? AND account_id = ? AND revoked_at IS NULL');
                $s->execute([(int) ($_POST['key_id'] ?? 0), $id]);
                flash($s->rowCount() ? 'ok' : 'error', $s->rowCount() ? 'API key revocada: deja de funcionar de inmediato.' : 'Esa API key ya no estaba activa.');
                break;
        }
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    }
    redirigir($aqui);
}

$claveUnica = $_SESSION['clave_unica'] ?? null;
unset($_SESSION['clave_unica']);
$db = getDB();
$usuarios = $db->prepare('SELECT id, email, nombre, rol, es_superadmin, activo, ultimo_login_at, created_at FROM usuarios WHERE account_id = ? ORDER BY activo DESC, rol = \'admin\' DESC, nombre');
$usuarios->execute([$id]);
$usuarios = $usuarios->fetchAll();
$keys = $db->prepare('SELECT id, nombre, prefijo, last_used_at, revoked_at, created_at FROM api_keys WHERE account_id = ? ORDER BY revoked_at IS NULL DESC, id DESC');
$keys->execute([$id]);
$keys = $keys->fetchAll();
$perfil = $db->prepare('SELECT version, umbral, updated_at FROM perfiles WHERE account_id = ?');
$perfil->execute([$id]);
$perfil = $perfil->fetch() ?: null;
$uso = $db->prepare("SELECT
    (SELECT COUNT(*) FROM decisiones WHERE account_id = ? AND relevancia IS NOT NULL) AS revisadas,
    (SELECT COUNT(*) FROM decisiones WHERE account_id = ? AND seguimiento IN ('interesa', 'preparando', 'postulada')) AS en_curso,
    (SELECT COUNT(*) FROM decisiones WHERE account_id = ? AND seguimiento = 'ganada') AS ganadas,
    (SELECT COUNT(*) FROM cuentas_objetivo WHERE account_id = ? AND archivada_at IS NULL) AS cuentas");
$uso->execute([$id, $id, $id, $id]);
$uso = $uso->fetch();
$propia = $id === (int) $u['account_id'];

/** Formulario de una acción sobre la empresa o uno de sus usuarios. */
function accionFicha(int $empresaId, array $campos, string $rotulo, ?string $confirmar = null, string $clase = ''): string
{
    $html = '<form method="post"' . ($confirmar ? ' data-confirmar="' . e($confirmar) . '"' : '') . '>' . campoCsrf() . '<input type="hidden" name="empresa_id" value="' . $empresaId . '">';
    foreach ($campos as $k => $v) {
        $html .= '<input type="hidden" name="' . e($k) . '" value="' . e((string) $v) . '">';
    }
    return $html . '<button type="submit" class="' . e($clase) . '">' . e($rotulo) . '</button></form>';
}

shellInicio('empresas', $empresa['nombre'], $u);
?>
<div class="vista-usuarios vista-empresa">
<a class="volver" href="empresas.php"><?= icono('atras', 16) ?>Empresas</a>
<header class="usuarios-cab">
  <div>
    <h1><?= e($empresa['nombre']) ?></h1>
    <p><span class="pill estado-empresa-<?= e($empresa['estado']) ?>"><?= e(ESTADOS_EMPRESA[$empresa['estado']]) ?></span>
      Plan <?= e(PLANES[$empresa['plan']] ?? $empresa['plan']) ?> · <?= $empresa['origen'] === 'registro' ? 'se registró' : 'creada' ?> el <?= e(fechaCorta($empresa['created_at'], false)) ?>
      <?= $empresa['estado_at'] ? ' · estado desde ' . e(haceCuanto($empresa['estado_at'])) : '' ?><?= $propia ? ' · <strong>es tu empresa</strong>' : '' ?></p>
  </div>
  <div class="empresa-acciones">
    <?php if ($empresa['estado'] !== 'activa'): ?><?= accionFicha($id, ['accion' => 'estado', 'estado' => 'activa'], $empresa['estado'] === 'pendiente' ? 'Aprobar' : 'Reactivar', null, 'btn primario') ?><?php endif; ?>
    <?php if ($empresa['estado'] !== 'suspendida' && !$propia): ?><?= accionFicha($id, ['accion' => 'estado', 'estado' => 'suspendida'], $empresa['estado'] === 'pendiente' ? 'Rechazar' : 'Suspender',
        '¿Dejar sin acceso a ' . $empresa['nombre'] . '? Sus usuarios y API keys dejan de funcionar; sus datos se conservan.', 'btn peligro') ?><?php endif; ?>
  </div>
</header>

<section class="sistema-metricas" aria-label="Uso de la empresa">
  <div><span>Perfil comercial</span><strong><?= $perfil ? 'Versión ' . (int) $perfil['version'] : 'Sin perfil' ?></strong><small><?= $perfil ? 'actualizado ' . e(haceCuanto($perfil['updated_at'])) . ' · umbral ' . (int) $perfil['umbral'] : 'aún no recibe oportunidades a su medida' ?></small></div>
  <div><span>Oportunidades revisadas</span><strong><?= number_format((int) $uso['revisadas'], 0, ',', '.') ?></strong><small>marcadas "Me sirve" o "No aplica"</small></div>
  <div><span>En seguimiento</span><strong><?= number_format((int) $uso['en_curso'], 0, ',', '.') ?></strong><small><?= (int) $uso['ganadas'] ?> ganadas registradas</small></div>
  <div><span>Cuentas objetivo</span><strong><?= number_format((int) $uso['cuentas'], 0, ',', '.') ?></strong><small>estrategia ABM</small></div>
</section>

<div class="sistema-grilla">
  <section class="panel">
    <div class="panel-cab"><div><h2>Equipo</h2><p class="ayuda"><?= count($usuarios) ?> usuario<?= count($usuarios) === 1 ? '' : 's' ?>. Para soporte: contraseñas nuevas y accesos, sin entrar a su cuenta.</p></div>
      <button type="button" class="btn chico" data-abrir-modal="#modal-usuario-empresa"><?= icono('mas', 15) ?>Agregar usuario</button></div>
    <table class="tabla-usuarios">
      <tbody>
      <?php foreach ($usuarios as $x): $yo = (int) $x['id'] === (int) $u['id']; ?>
        <tr<?= $x['activo'] ? '' : ' class="inactivo"' ?>>
          <th scope="row"><span class="usuario-identidad"><span class="avatar"><?= e(inicialesNombre($x['nombre'])) ?></span>
            <span><strong><?= e($x['nombre']) ?><?= $yo ? ' <span class="pill tu">Tú</span>' : '' ?><?= $x['es_superadmin'] ? ' <span class="pill rol-admin" title="Administra la plataforma">Plataforma</span>' : '' ?></strong>
              <small><?= e($x['email']) ?> · <?= $x['rol'] === 'admin' ? 'Administrador' : 'Miembro' ?> · <?= e($x['ultimo_login_at'] ? 'entró ' . haceCuanto($x['ultimo_login_at']) : 'nunca ha entrado') ?><?= $x['activo'] ? '' : ' · sin acceso' ?></small></span></span></th>
          <td class="col-acciones"><?php if (!$yo): ?>
            <details class="menu-acciones-usuario">
              <summary aria-label="Acciones para <?= e($x['nombre']) ?>" title="Acciones"><?= icono('opciones', 18) ?></summary>
              <div class="menu-acciones-lista">
                <?php if ($x['activo']): ?>
                  <?= accionFicha($id, ['accion' => 'restablecer', 'usuario_id' => $x['id']], 'Generar nueva contraseña', '¿Generar una contraseña nueva para ' . $x['nombre'] . '? La actual dejará de funcionar.') ?>
                  <?= accionFicha($id, ['accion' => 'rol', 'usuario_id' => $x['id'], 'rol' => $x['rol'] === 'admin' ? 'miembro' : 'admin'], $x['rol'] === 'admin' ? 'Cambiar a miembro' : 'Hacer administrador') ?>
                  <?= accionFicha($id, ['accion' => 'acceso', 'usuario_id' => $x['id'], 'activo' => 0], 'Quitar acceso', '¿Quitar el acceso a ' . $x['nombre'] . '?', 'peligro') ?>
                <?php else: ?>
                  <?= accionFicha($id, ['accion' => 'acceso', 'usuario_id' => $x['id'], 'activo' => 1], 'Devolver acceso') ?>
                <?php endif; ?>
              </div>
            </details>
          <?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>

  <div class="empresa-lateral">
    <section class="panel">
      <h2>Plan y nota interna</h2>
      <form method="post" class="form"><?= campoCsrf() ?><input type="hidden" name="empresa_id" value="<?= $id ?>"><input type="hidden" name="accion" value="plan">
        <label class="campo"><span>Plan</span><select name="plan"><?php foreach (PLANES as $k => $rotulo): ?><option value="<?= e($k) ?>"<?= $k === $empresa['plan'] ? ' selected' : '' ?>><?= e($rotulo) ?></option><?php endforeach; ?></select></label>
        <label class="campo"><span>Nota (solo la ve la plataforma)</span><textarea name="nota" rows="3" maxlength="500" placeholder="Ej.: contrato hasta marzo, contacto comercial…"><?= e($empresa['nota'] ?? '') ?></textarea></label>
        <div><button class="btn chico primario" type="submit">Guardar</button></div>
      </form>
    </section>
    <section class="panel">
      <h2>API keys</h2>
      <p class="ayuda">Conexión con Claude u otras herramientas. Revocar corta el acceso de inmediato.</p>
      <?php if (!$keys): ?><p class="suave">Sin API keys.</p><?php else: ?>
      <ul class="lista-keys">
        <?php foreach ($keys as $k): ?>
          <li<?= $k['revoked_at'] ? ' class="revocada"' : '' ?>><span><strong><?= e($k['nombre']) ?></strong> <code><?= e($k['prefijo']) ?>…</code>
            <small><?= $k['revoked_at'] ? 'Revocada ' . e(haceCuanto($k['revoked_at'])) : ($k['last_used_at'] ? 'Usada ' . e(haceCuanto($k['last_used_at'])) : 'Nunca usada') ?></small></span>
            <?php if (!$k['revoked_at']): ?><?= accionFicha($id, ['accion' => 'revocar_key', 'key_id' => $k['id']], 'Revocar', '¿Revocar la API key ' . $k['nombre'] . '? Lo que la use dejará de funcionar.', 'btn chico texto peligro') ?><?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </section>
  </div>
</div>

<dialog class="modal" id="modal-usuario-empresa" aria-labelledby="usuario-empresa-titulo">
  <form method="post" class="form modal-form"><?= campoCsrf() ?><input type="hidden" name="empresa_id" value="<?= $id ?>"><input type="hidden" name="accion" value="usuario">
    <header class="modal-cab"><h2 id="usuario-empresa-titulo">Agregar usuario a <?= e($empresa['nombre']) ?></h2>
      <button type="button" class="btn-icono" data-cerrar-modal aria-label="Cerrar"><?= icono('no', 18) ?></button></header>
    <label class="campo"><span>Nombre</span><input type="text" name="nombre" required maxlength="120" autocomplete="off"></label>
    <label class="campo"><span>Correo</span><input type="email" name="email" required maxlength="190" autocomplete="off"></label>
    <label class="campo"><span>Rol</span><select name="rol"><option value="miembro">Miembro</option><option value="admin">Administrador de la empresa</option></select></label>
    <footer class="modal-pie"><button type="button" class="btn texto" data-cerrar-modal>Cancelar</button><button type="submit" class="btn primario">Agregar</button></footer>
  </form>
</dialog>
<?= modalClaveUnica($claveUnica) ?>
</div>
<?php shellFin();
