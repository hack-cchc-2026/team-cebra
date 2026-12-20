<?php
/**
 * Usuarios de la cuenta (solo administradores): lista del equipo con rol, estado y último acceso; "Nuevo usuario"
 * abre una ventana con el formulario. Cada acción (crear, nueva contraseña, rol, desactivar) responde con
 * redirección: la contraseña generada se guarda en la sesión y se muestra UNA vez, en una ventana con "Copiar",
 * así recargar la página no repite la acción. Si crear falla, la ventana vuelve a abrirse con el error y los datos.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';

$u = requerirAdmin();
$cuenta = (int) $u['account_id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verificarCsrf();
    $accion = (string) ($_POST['accion'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    try {
        if ($accion !== 'crear' && $id === (int) $u['id']) {
            throw new InvalidArgumentException('Tu propio acceso se administra en Mi cuenta.');
        }
        if ($accion === 'crear') {
            $nuevo = crearUsuario($cuenta, (string) ($_POST['email'] ?? ''), (string) ($_POST['nombre'] ?? ''), (string) ($_POST['rol'] ?? 'miembro'));
            $_SESSION['clave_unica'] = ['titulo' => 'Usuario creado', 'email' => $nuevo['email'], 'clave' => $nuevo['clave'],
                'texto' => 'Entrégale esta contraseña inicial por un canal seguro. No se vuelve a mostrar; podrá cambiarla en Mi cuenta.'];
        } elseif ($accion === 'restablecer') {
            $correo = getDB()->prepare('SELECT email FROM usuarios WHERE id = ? AND account_id = ?');
            $correo->execute([$id, $cuenta]);
            $_SESSION['clave_unica'] = ['titulo' => 'Nueva contraseña', 'email' => (string) $correo->fetchColumn(), 'clave' => restablecerClave($cuenta, $id),
                'texto' => 'Entrégala por un canal seguro. La anterior dejó de funcionar y esta no se vuelve a mostrar.'];
        } elseif ($accion === 'rol') {
            $rol = ($_POST['rol'] ?? '') === 'admin' ? 'admin' : 'miembro';
            $stmt = getDB()->prepare('UPDATE usuarios SET rol = ? WHERE id = ? AND account_id = ?');
            $stmt->execute([$rol, $id, $cuenta]);
            flash('ok', $rol === 'admin' ? 'Ahora es administrador: puede cambiar el perfil, las alertas, las API keys y los usuarios.' : 'Ahora es miembro del equipo.');
        } elseif (in_array($accion, ['desactivar', 'activar'], true)) {
            getDB()->prepare('UPDATE usuarios SET activo = ? WHERE id = ? AND account_id = ?')->execute([$accion === 'activar' ? 1 : 0, $id, $cuenta]);
            flash('ok', $accion === 'activar' ? 'Usuario reactivado.' : 'Usuario desactivado: pierde el acceso de inmediato.');
        }
    } catch (InvalidArgumentException $e) {
        if ($accion === 'crear') {
            // Vuelve a abrir la ventana con el error y lo que se escribió (sin la contraseña, que no se pide).
            $_SESSION['nuevo_usuario'] = ['error' => $e->getMessage(), 'nombre' => mb_substr((string) ($_POST['nombre'] ?? ''), 0, 120),
                'email' => mb_substr((string) ($_POST['email'] ?? ''), 0, 255), 'rol' => ($_POST['rol'] ?? '') === 'admin' ? 'admin' : 'miembro'];
        } else {
            flash('error', $e->getMessage());
        }
    }
    redirigir('panel/usuarios.php');
}

$claveUnica = $_SESSION['clave_unica'] ?? null;
$reintento = $_SESSION['nuevo_usuario'] ?? null;
unset($_SESSION['clave_unica'], $_SESSION['nuevo_usuario']);

$lista = getDB()->prepare('SELECT id, email, nombre, rol, activo, ultimo_login_at FROM usuarios WHERE account_id = ? ORDER BY activo DESC, rol = \'admin\' DESC, nombre');
$lista->execute([$cuenta]);
$usuarios = $lista->fetchAll();
$activos = array_filter($usuarios, static fn (array $x): bool => (bool) $x['activo']);
$admins = array_filter($activos, static fn (array $x): bool => $x['rol'] === 'admin');

/** Último acceso legible: "Hoy 10:42", "Ayer", "Hace 5 días" o la fecha. */
function ultimoAcceso(?string $fecha): string
{
    if ($fecha === null) {
        return 'Nunca ha entrado';
    }
    $dias = diasEnEtapa($fecha);
    return match (true) {
        $dias === 0 => 'Hoy ' . date('H:i', strtotime($fecha)),
        $dias === 1 => 'Ayer',
        $dias < 30 => "Hace $dias días",
        default => fechaCorta($fecha, false),
    };
}

/** Formulario de una acción sobre otro usuario (botón del menú ⋮), con confirmación opcional. */
function accionUsuario(int $id, string $accion, string $rotulo, array $extra = [], ?string $confirmar = null, string $clase = ''): string
{
    $campos = '';
    foreach (['id' => $id, 'accion' => $accion] + $extra as $k => $v) {
        $campos .= '<input type="hidden" name="' . e($k) . '" value="' . e((string) $v) . '">';
    }
    return '<form method="post"' . ($confirmar ? ' data-confirmar="' . e($confirmar) . '"' : '') . '>' . campoCsrf() . $campos
        . '<button type="submit" class="' . e($clase) . '">' . e($rotulo) . '</button></form>';
}

shellInicio('usuarios', 'Usuarios', $u);
?>
<div class="vista-usuarios">
<?= cabeceraConfiguracion('usuarios', $u, 'Usuarios y <b>accesos</b>', 'Quién entra al panel de ' . $u['cuenta'] . ': ' . count($activos) . ' ' . (count($activos) === 1 ? 'persona activa' : 'personas activas') . ', '
    . count($admins) . ' ' . (count($admins) === 1 ? 'administrador' : 'administradores') . (count($usuarios) > count($activos) ? ' y ' . (count($usuarios) - count($activos)) . ' sin acceso' : '') . '.',
    '<button type="button" class="btn primario" data-abrir-modal="#modal-nuevo-usuario">' . icono('mas', 18) . 'Nuevo usuario</button>') ?>

<section class="usuarios-lista" aria-label="Miembros del equipo">
  <table class="tabla-usuarios">
    <thead><tr><th>Persona</th><th>Rol</th><th>Estado</th><th>Último acceso</th><th><span class="sr">Acciones</span></th></tr></thead>
    <tbody>
    <?php foreach ($usuarios as $x): $yo = (int) $x['id'] === (int) $u['id']; ?>
      <tr<?= $x['activo'] ? '' : ' class="inactivo"' ?>>
        <th scope="row"><span class="usuario-identidad"><span class="avatar"><?= e(inicialesNombre($x['nombre'])) ?></span>
          <span><strong><?= e($x['nombre']) ?><?= $yo ? ' <span class="pill tu">Tú</span>' : '' ?></strong><small><?= e($x['email']) ?></small></span></span></th>
        <td><span class="pill rol-<?= e($x['rol']) ?>"><?= $x['rol'] === 'admin' ? 'Administrador' : 'Miembro' ?></span></td>
        <td><span class="estado-usuario<?= $x['activo'] ? ' activo' : '' ?>"><?= $x['activo'] ? 'Activo' : 'Sin acceso' ?></span></td>
        <td class="ultimo-acceso"><?= e(ultimoAcceso($x['ultimo_login_at'])) ?></td>
        <td class="col-acciones">
          <?php if (!$yo): ?>
          <details class="menu-acciones-usuario">
            <summary aria-label="Acciones para <?= e($x['nombre']) ?>" title="Acciones"><?= icono('opciones', 18) ?></summary>
            <div class="menu-acciones-lista">
              <?php if ($x['activo']): ?>
                <?= accionUsuario((int) $x['id'], 'restablecer', 'Generar nueva contraseña', [], '¿Generar una contraseña nueva para ' . $x['nombre'] . '? La actual dejará de funcionar.') ?>
                <?= $x['rol'] === 'admin'
                    ? accionUsuario((int) $x['id'], 'rol', 'Cambiar a miembro', ['rol' => 'miembro'])
                    : accionUsuario((int) $x['id'], 'rol', 'Hacer administrador', ['rol' => 'admin'], '¿Dar a ' . $x['nombre'] . ' acceso de administrador? Podrá cambiar el perfil, las alertas, las API keys y los usuarios.') ?>
                <?= accionUsuario((int) $x['id'], 'desactivar', 'Quitar acceso', [], '¿Quitar el acceso a ' . $x['nombre'] . '? Sale del panel de inmediato; su historial se conserva.', 'peligro') ?>
              <?php else: ?>
                <?= accionUsuario((int) $x['id'], 'activar', 'Devolver acceso') ?>
              <?php endif; ?>
            </div>
          </details>
          <?php else: ?><a class="btn-enlace" href="cuenta.php">Mi cuenta</a><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<p class="usuarios-nota"><?= icono('info', 15) ?><span>Los <strong>miembros</strong> revisan oportunidades, siguen licitaciones y trabajan las cuentas. Los <strong>administradores</strong> además cambian el perfil de empresa, las alertas, las API keys y los usuarios.</span></p>

<dialog class="modal" id="modal-nuevo-usuario" aria-labelledby="nuevo-usuario-titulo"<?= $reintento ? ' data-abrir-al-cargar' : '' ?>>
  <form method="post" class="form modal-form"><?= campoCsrf() ?><input type="hidden" name="accion" value="crear">
    <header class="modal-cab">
      <h2 id="nuevo-usuario-titulo">Nuevo usuario</h2>
      <button type="button" class="btn-icono" data-cerrar-modal aria-label="Cerrar"><?= icono('no', 18) ?></button>
    </header>
    <p class="modal-ayuda">Se genera una contraseña inicial que verás una sola vez para entregarla.</p>
    <?php if ($reintento): ?><div class="aviso error" role="alert"><div><?= e($reintento['error']) ?></div></div><?php endif; ?>
    <label class="campo"><span>Nombre</span><input type="text" name="nombre" required maxlength="120" autocomplete="off" value="<?= e($reintento['nombre'] ?? '') ?>"></label>
    <label class="campo"><span>Correo</span><input type="email" name="email" required maxlength="255" autocomplete="off" value="<?= e($reintento['email'] ?? '') ?>"></label>
    <fieldset class="campo opciones-rol"><legend>Rol</legend>
      <label><input type="radio" name="rol" value="miembro"<?= ($reintento['rol'] ?? 'miembro') === 'miembro' ? ' checked' : '' ?>><span><strong>Miembro</strong><small>Revisa oportunidades, sigue licitaciones y trabaja cuentas.</small></span></label>
      <label><input type="radio" name="rol" value="admin"<?= ($reintento['rol'] ?? '') === 'admin' ? ' checked' : '' ?>><span><strong>Administrador</strong><small>Además: perfil, alertas, API keys y usuarios.</small></span></label>
    </fieldset>
    <footer class="modal-pie">
      <button type="button" class="btn texto" data-cerrar-modal>Cancelar</button>
      <button type="submit" class="btn primario">Crear usuario</button>
    </footer>
  </form>
</dialog>

<?= modalClaveUnica($claveUnica) ?>
</div>
<?php shellFin();
