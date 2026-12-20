<?php
/**
 * Entrada al panel. Las empresas las crea la plataforma (Plataforma > Empresas o bin/crear_cuenta.php) o se
 * registran solas en registro.php si el registro público está abierto (Registro y ajustes).
 */

require __DIR__ . '/../config/web.php';
require __DIR__ . '/../config/vistas.php';

iniciarSesion();
if (usuarioActual()) {
    redirigir('panel/oportunidades.php');
}

$error = null;
$email = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verificarCsrf();
    $email = (string) ($_POST['email'] ?? '');
    $error = intentarLogin($email, (string) ($_POST['clave'] ?? ''));
    if ($error === null) {
        header('Location: ' . destinoSeguro($_GET['volver'] ?? null));
        exit;
    }
}
header('X-Frame-Options: DENY');
?><!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#0067d8">
<title>Entrar · Licitadorapp</title>
<?= enlacesFuentes() ?>
<link rel="stylesheet" href="<?= e(versionAsset('panel.css')) ?>">
<link rel="stylesheet" href="<?= e(versionAsset('login.css')) ?>">
</head>
<body class="acceso-pagina">
<a class="saltar" href="#formulario-acceso">Ir al inicio de sesión</a>
<main class="acceso-main">
  <section class="acceso-forma" aria-labelledby="acceso-titulo">
    <div class="acceso-marca"><?= logoLicitador(true) ?></div>
    <div class="acceso-contenido">
      <header class="acceso-encabezado">
        <span class="acceso-etiqueta">TU ESPACIO DE LICITACIONES</span>
        <h1 id="acceso-titulo">Iniciar sesión</h1>
        <p>Accede a las oportunidades y al seguimiento de tu equipo.</p>
      </header>
      <form id="formulario-acceso" class="acceso-formulario" method="post" autocomplete="on" data-cargando>
      <?php if ($error): ?><div class="aviso error" role="alert" id="error-login"><?= icono('error', 20) ?><div><?= e($error) ?></div></div><?php endif; ?>
      <?= campoCsrf() ?>
      <?php $invalido = $error ? ' aria-invalid="true" aria-describedby="error-login"' : ''; ?>
      <div class="acceso-campo">
        <label for="email">Correo electrónico</label>
        <div class="acceso-input">
          <?= icono('cuenta', 20) ?>
          <input id="email" type="email" name="email" value="<?= e($email) ?>" placeholder="tu@empresa.test" required autofocus autocomplete="username" inputmode="email" autocapitalize="none" spellcheck="false"<?= $invalido ?>>
        </div>
      </div>
      <div class="acceso-campo">
        <label for="clave">Contraseña</label>
        <div class="acceso-input acceso-input-clave">
          <?= icono('candado', 20) ?>
          <input id="clave" type="password" name="clave" placeholder="Tu contraseña" required autocomplete="current-password" data-mayus="aviso-mayus"<?= $invalido ?>>
          <button class="acceso-ver-clave" type="button" data-ver-clave="clave" aria-label="Mostrar contraseña" aria-pressed="false">Mostrar</button>
        </div>
      </div>
      <span class="aviso-mayus" id="aviso-mayus" role="status" hidden><?= icono('alerta', 18) ?>Bloq Mayús está activado</span>
      <button class="btn primario acceso-submit" type="submit" data-texto-cargando="Ingresando…">Ingresar a mi cuenta<?= icono('flecha', 19) ?></button>
      </form>
      <?php if (ajustePlataforma('registro_abierto') === '1'): ?><p class="acceso-alterno">¿Tu empresa aún no tiene cuenta? <a href="registro.php">Crear una cuenta</a></p><?php endif; ?>
      <details class="acceso-ayuda">
        <summary>¿Necesitas ayuda para ingresar?<?= icono('abajo', 17) ?></summary>
        <p>Si olvidaste tu contraseña, pídele a un administrador de tu cuenta que te genere una nueva. Si aún no tienes acceso, solicita que te agregue al equipo.</p>
      </details>
    </div>
    <footer class="acceso-pie">Datos de la Dirección ChileCompra · Mercado Público</footer>
  </section>
</main>
<script src="<?= e(versionAsset('panel.js')) ?>" defer></script>
</body>
</html>
