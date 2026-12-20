<?php
/**
 * Mi cuenta: nombre, correo y contraseña del usuario en sesión. También oculta la guía de primeros pasos.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';

$u = requerirLogin();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verificarCsrf();
    $accion = $_POST['accion'] ?? '';
    try {
        if ($accion === 'ocultar_guia') {
            getDB()->prepare('UPDATE usuarios SET guia_oculta = 1 WHERE id = ?')->execute([$u['id']]);
            flash('ok', 'Guía oculta. Puedes volver a mostrarla desde Mi cuenta.');
            redirigir('panel/oportunidades.php');
        } elseif ($accion === 'mostrar_guia') {
            getDB()->prepare('UPDATE usuarios SET guia_oculta = 0 WHERE id = ?')->execute([$u['id']]);
            redirigir('panel/oportunidades.php');
        } elseif ($accion === 'datos') {
            actualizarDatosUsuario((int) $u['id'], (string) ($_POST['nombre'] ?? ''), (string) ($_POST['email'] ?? ''), (string) ($_POST['clave_actual'] ?? ''));
            flash('ok', 'Datos actualizados.');
        } elseif ($accion === 'clave') {
            cambiarClave((int) $u['id'], (string) ($_POST['clave_actual'] ?? ''), (string) ($_POST['clave_nueva'] ?? ''), (string) ($_POST['clave_repetida'] ?? ''));
            flash('ok', 'Contraseña cambiada.');
        }
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    }
    redirigir('panel/cuenta.php');
}

$detalle = getDB()->prepare('SELECT ultimo_login_at, created_at, guia_oculta FROM usuarios WHERE id = ?');
$detalle->execute([$u['id']]);
$detalle = $detalle->fetch();

shellInicio('cuenta', 'Mi cuenta', $u);
?>
<?= cabeceraConfiguracion('cuenta', $u, 'Mi <b>cuenta</b>', 'Tus datos personales y tu contraseña: solo los ves tú. ' . $u['cuenta'] . ' · ' . ($u['rol'] === 'admin' ? 'Administrador' : 'Miembro')
    . ' · último acceso ' . fechaCorta($detalle['ultimo_login_at']) . '.') ?>
<div class="grilla2 grilla-ajustes">
  <div>
    <form class="panel form" method="post" autocomplete="on"><?= campoCsrf() ?><input type="hidden" name="accion" value="datos">
      <div class="panel-cab"><div><h2 class="titulo-seccion"><span class="seccion-icono"><?= icono('cuenta', 19) ?></span>Tus datos</h2><p>Tu nombre aparece en el historial de decisiones del equipo.</p></div></div>
      <div class="campos2">
        <label class="campo"><span>Nombre</span><input type="text" name="nombre" value="<?= e($u['nombre']) ?>" required maxlength="120" autocomplete="name"></label>
        <label class="campo"><span>Correo</span><input type="email" name="email" value="<?= e($u['email']) ?>" required autocomplete="email"></label>
      </div>
      <label class="campo"><span>Contraseña actual</span><input type="password" name="clave_actual" autocomplete="current-password"><small>Solo si cambias el correo.</small></label>
      <div class="acciones"><button class="btn primario">Guardar datos</button></div>
    </form>
    <form class="panel form" method="post"><?= campoCsrf() ?><input type="hidden" name="accion" value="clave">
      <div class="panel-cab"><div><h2 class="titulo-seccion"><span class="seccion-icono"><?= icono('candado', 19) ?></span>Contraseña</h2><p>Mínimo 10 caracteres. Una frase larga es más segura y fácil de recordar.</p></div></div>
      <input type="text" name="username" value="<?= e($u['email']) ?>" autocomplete="username" hidden>
      <label class="campo"><span>Contraseña actual</span><input type="password" name="clave_actual" required autocomplete="current-password"></label>
      <div class="campos2">
        <label class="campo"><span>Nueva contraseña</span><input type="password" name="clave_nueva" required minlength="10" autocomplete="new-password"></label>
        <label class="campo"><span>Repite la nueva</span><input type="password" name="clave_repetida" required minlength="10" autocomplete="new-password"></label>
      </div>
      <div class="acciones"><button class="btn primario">Cambiar contraseña</button></div>
    </form>
  </div>
  <aside>
    <section class="panel ayuda-cuenta">
      <h2 class="titulo-seccion"><span class="seccion-icono"><?= icono('info', 19) ?></span>Guía de primeros pasos</h2>
      <p class="suave" style="font-size:14px;margin:6px 0 12px"><?= (int) $detalle['guia_oculta'] ? 'La ocultaste.' : 'Se muestra en Oportunidades hasta completar los pasos.' ?></p>
      <?php if ((int) $detalle['guia_oculta']): ?>
        <form method="post"><?= campoCsrf() ?><input type="hidden" name="accion" value="mostrar_guia"><button class="btn chico">Volver a mostrarla</button></form>
      <?php endif; ?>
    </section>
  </aside>
</div>
<?php shellFin();
