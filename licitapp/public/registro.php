<?php
/**
 * Registro público de empresas (si la plataforma lo habilitó en Registro y ajustes). Crea la empresa y su primer
 * usuario (administrador). Con aprobación, la empresa queda pendiente y se muestra el aviso; sin aprobación, entra
 * de inmediato al panel y parte por su perfil. Protegido con CSRF, límite de intentos por IP y un campo trampa.
 */

require __DIR__ . '/../config/web.php';
require __DIR__ . '/../config/vistas.php';

iniciarSesion();
if (usuarioActual()) {
    redirigir('panel/oportunidades.php');
}
header('X-Frame-Options: DENY');
$abierto = ajustePlataforma('registro_abierto') === '1';
$error = null;
$pendiente = false;
$v = ['empresa' => '', 'nombre' => '', 'email' => '', 'whatsapp' => ''];
$tipo = in_array($_POST['tipo'] ?? '', ['ofertante', 'demandante'], true) ? $_POST['tipo'] : 'ofertante';

if ($abierto && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verificarCsrf();
    $v = array_map(static fn ($x): string => mb_substr(trim((string) $x), 0, 190), array_intersect_key($_POST, $v)) + $v;
    try {
        // Campo trampa: invisible para personas; si viene lleno, es un bot (se responde como si nada).
        if (trim((string) ($_POST['sitio_web'] ?? '')) !== '') {
            throw new InvalidArgumentException('No pudimos crear la cuenta. Inténtalo de nuevo.');
        }
        if (!rateLimit('registro-ip:' . ipCliente(), 5, 3600)) {
            throw new InvalidArgumentException('Demasiados intentos desde tu conexión. Espera una hora antes de volver a intentar.');
        }
        $r = registrarEmpresa($v['empresa'], $v['nombre'], $v['email'], (string) ($_POST['clave'] ?? ''), ($_POST['acepta'] ?? '') === '1', $tipo, $v['whatsapp']);
        if ($r['pendiente']) {
            $pendiente = true;
        } else {
            session_regenerate_id(true);
            $_SESSION['usuario_id'] = $r['usuario']['id'];
            getDB()->prepare('UPDATE usuarios SET ultimo_login_at = NOW() WHERE id = ?')->execute([$r['usuario']['id']]);
            flash('ok', 'Bienvenido a Licitadorapp. Parte por tu perfil: con él buscamos las licitaciones que te sirven.');
            redirigir('panel/perfil.php');
        }
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}
?><!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#0067d8">
<title>Crear cuenta · Licitadorapp</title>
<?= enlacesFuentes() ?>
<link rel="stylesheet" href="<?= e(versionAsset('panel.css')) ?>">
<link rel="stylesheet" href="<?= e(versionAsset('login.css')) ?>">
</head>
<body class="acceso-pagina">
<main class="acceso-main">
  <section class="acceso-forma" aria-labelledby="registro-titulo">
    <div class="acceso-marca"><?= logoLicitador(true) ?></div>
    <div class="acceso-contenido">
      <?php if (!$abierto): ?>
        <header class="acceso-encabezado">
          <span class="acceso-etiqueta">REGISTRO</span>
          <h1 id="registro-titulo">El registro está<br>cerrado<span>.</span></h1>
          <p>Por ahora las cuentas se crean por invitación. Si tu empresa ya tiene una, pide acceso a su administrador.</p>
        </header>
<a class="btn primario acceso-submit" href="login.php">Ir a la entrada</a>
      <?php elseif ($pendiente): ?>
        <header class="acceso-encabezado">
          <span class="acceso-etiqueta">CUENTA CREADA</span>
          <h1 id="registro-titulo">Recibimos tu<br>registro<span>.</span></h1>
          <p>Revisaremos los datos de <strong><?= e($v['empresa']) ?></strong> y te avisaremos cuando quede habilitada. Después entras con <strong><?= e(mb_strtolower($v['email'])) ?></strong> y la contraseña que elegiste.</p>
        </header>
        <a class="btn primario acceso-submit" href="login.php">Ir a la entrada<?= icono('flecha', 19) ?></a>
      <?php else: ?>
        <header class="acceso-encabezado">
          <span class="acceso-etiqueta">CREA TU ESPACIO</span>
          <h1 id="registro-titulo">Empieza a encontrar<br>tus licitaciones<span>.</span></h1>
          <p>Crea la cuenta de tu empresa. Después defines tu perfil y te mostramos lo que te sirve.</p>
        </header>
        <form class="acceso-formulario" method="post" autocomplete="on" data-cargando>
          <?php if ($error): ?><div class="aviso error" role="alert" id="error-registro"><?= icono('error', 20) ?><div><?= e($error) ?></div></div><?php endif; ?>
          <?= campoCsrf() ?>
          <fieldset class="acceso-campo acceso-tipo">
            <legend>¿Cómo vas a usar Licitadorapp?</legend>
            <label class="acceso-opcion<?= $tipo === 'ofertante' ? ' activa' : '' ?>">
              <input type="radio" name="tipo" value="ofertante"<?= $tipo === 'ofertante' ? ' checked' : '' ?>>
              <span class="acceso-opcion-texto"><strong>Busco y oferto</strong><small>Encuentro licitaciones y preparo mis ofertas (ofertante).</small></span></label>
            <label class="acceso-opcion<?= $tipo === 'demandante' ? ' activa' : '' ?>">
              <input type="radio" name="tipo" value="demandante"<?= $tipo === 'demandante' ? ' checked' : '' ?>>
              <span class="acceso-opcion-texto"><strong>Publico licitaciones</strong><small>Publico licitaciones privadas e invito a empresas a ofertar (demandante).</small></span></label>
          </fieldset>
          <div class="acceso-campo"><label for="empresa">Empresa</label>
            <div class="acceso-input"><?= icono('empresa', 20) ?><input id="empresa" name="empresa" required maxlength="190" autocomplete="organization" value="<?= e($v['empresa']) ?>" placeholder="Nombre de tu empresa"></div></div>
          <div class="acceso-campo"><label for="nombre">Tu nombre</label>
            <div class="acceso-input"><?= icono('cuenta', 20) ?><input id="nombre" name="nombre" required maxlength="120" autocomplete="name" value="<?= e($v['nombre']) ?>" placeholder="Nombre y apellido"></div></div>
          <div class="acceso-campo"><label for="email">Correo electrónico</label>
            <div class="acceso-input"><?= icono('cuenta', 20) ?><input id="email" type="email" name="email" required maxlength="190" autocomplete="username" inputmode="email" autocapitalize="none" spellcheck="false" value="<?= e($v['email']) ?>" placeholder="tu@empresa.test"></div></div>
          <div class="acceso-campo"><label for="whatsapp">WhatsApp <span class="acceso-opcional">(opcional)</span></label>
            <div class="acceso-input"><?= icono('rayo', 20) ?><input id="whatsapp" type="tel" name="whatsapp" maxlength="40" autocomplete="tel" inputmode="tel" value="<?= e($v['whatsapp']) ?>" placeholder="+56 9 1234 5678"></div>
            <p class="acceso-ayuda">Si lo dejas, activamos el agente de WhatsApp para que consultes y gestiones por chat.</p></div>
          <div class="acceso-campo"><label for="clave">Contraseña</label>
            <div class="acceso-input acceso-input-clave"><?= icono('candado', 20) ?><input id="clave" type="password" name="clave" required minlength="10" autocomplete="new-password" placeholder="Al menos 10 caracteres">
              <button class="acceso-ver-clave" type="button" data-ver-clave="clave" aria-label="Mostrar contraseña" aria-pressed="false">Mostrar</button></div></div>
          <?php $terminos = url('terminos.php'); $privacidad = url('privacidad.php'); ?>
          <label class="acceso-acepta"><input type="checkbox" name="acepta" value="1" required<?= ($_POST['acepta'] ?? '') === '1' ? ' checked' : '' ?>>
            <span>Acepto los <?= $terminos ? '<a href="' . e($terminos) . '" target="_blank" rel="noopener">términos de servicio</a>' : 'términos de servicio' ?>
              y la <?= $privacidad ? '<a href="' . e($privacidad) . '" target="_blank" rel="noopener">política de privacidad</a>' : 'política de privacidad' ?>.</span></label>
          <div class="campo-trampa" aria-hidden="true"><label for="sitio_web">Sitio web</label><input id="sitio_web" name="sitio_web" tabindex="-1" autocomplete="off"></div>
          <button class="btn primario acceso-submit" type="submit" data-texto-cargando="Creando tu cuenta…">Crear mi cuenta<?= icono('flecha', 19) ?></button>
        </form>
        <p class="acceso-alterno">¿Ya tienes cuenta? <a href="login.php">Ingresa aquí</a></p>
      <?php endif; ?>
    </div>
    <footer class="acceso-pie">Datos de la Dirección ChileCompra · Mercado Público</footer>
  </section>
</main>
<script src="<?= e(versionAsset('panel.js')) ?>" defer></script>
</body>
</html>
