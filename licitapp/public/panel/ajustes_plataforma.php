<?php
/**
 * Ajustes de la plataforma (solo superadministrador): registro público de empresas (abierto o cerrado, con o sin
 * aprobación, plan con que nacen y correo que recibe el aviso de cada registro).
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';

$u = requerirSuperadmin();

require_once __DIR__ . '/../../config/correo.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verificarCsrf();
    if (($_POST['accion'] ?? '') === 'probar_correo') {
        // Prueba con la configuración GUARDADA (no la del formulario sin guardar).
        $destino = trim((string) ($_POST['prueba_destino'] ?? '')) ?: (string) $u['email'];
        if (!filter_var($destino, FILTER_VALIDATE_EMAIL)) {
            flash('error', 'El correo de destino de la prueba no es válido.');
        } else {
            $transporte = ajusteCorreo('mail_transport', 'MAIL_TRANSPORT', 'log');
            $texto = 'Prueba de envío de Licitador.app. Si recibes este mensaje, el correo de la plataforma está configurado.';
            $r = enviarCorreo($destino, 'Licitador.app: prueba de envío', '<p>' . e($texto) . '</p>', $texto);
            if ($r['ok'] && $transporte === 'log') {
                flash('ok', 'Transporte "log": no se envió correo real, se escribió el archivo .eml' . (!empty($r['archivo']) ? ' en ' . $r['archivo'] : ' en storage/correos') . '.');
            } elseif ($r['ok']) {
                flash('ok', 'Correo de prueba enviado a ' . $destino . ' (transporte "' . $transporte . '"). El servidor lo aceptó; revisa la bandeja.');
            } else {
                flash('error', 'No se pudo enviar la prueba: ' . $r['error']);
            }
        }
        redirigir('panel/ajustes_plataforma.php');
    }
    try {
        guardarAjustesPlataforma([
            'registro_abierto' => isset($_POST['registro_abierto']) ? '1' : '0',
            'registro_aprobacion' => isset($_POST['registro_aprobacion']) ? '1' : '0',
            'registro_plan' => (string) ($_POST['registro_plan'] ?? ''),
            'registro_aviso' => (string) ($_POST['registro_aviso'] ?? ''),
            'mail_transport' => (string) ($_POST['mail_transport'] ?? ''),
            'smtp_host' => (string) ($_POST['smtp_host'] ?? ''),
            'smtp_port' => (string) ($_POST['smtp_port'] ?? ''),
            'smtp_security' => (string) ($_POST['smtp_security'] ?? ''),
            'smtp_user' => (string) ($_POST['smtp_user'] ?? ''),
            'smtp_pass' => (string) ($_POST['smtp_pass'] ?? ''),
            'borrar_smtp_pass' => isset($_POST['borrar_smtp_pass']) ? '1' : '',
            'mail_from' => (string) ($_POST['mail_from'] ?? ''),
            'mail_from_name' => (string) ($_POST['mail_from_name'] ?? ''),
        ], (int) $u['id']);
        flash('ok', 'Ajustes guardados.');
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    }
    redirigir('panel/ajustes_plataforma.php');
}

$abierto = ajustePlataforma('registro_abierto') === '1';
$aprobacion = ajustePlataforma('registro_aprobacion') === '1';
$enlace = rtrim((string) env('APP_URL', ''), '/') ?: url('');
$enlace = rtrim($enlace, '/') . '/registro.php';

$transporte = ajustePlataforma('mail_transport');
$seguridad = ajustePlataforma('smtp_security');
$tienePass = ajustePlataforma('smtp_pass') !== '';
$transportes = ['' => 'Usar lo del servidor (.env)', 'log' => 'Log (escribe un .eml, no envía)', 'smtp' => 'SMTP', 'sendmail' => 'Sendmail', 'mail' => 'mail() de PHP'];
$seguridades = ['' => 'Usar lo del servidor (.env)', 'tls' => 'STARTTLS', 'ssl' => 'SSL/TLS', 'none' => 'Sin cifrado'];

shellInicio('ajustes_plataforma', 'Registro y ajustes', $u);
?>
<div class="vista-usuarios vista-ajustes-plataforma">
<header class="usuarios-cab">
  <div>
    <h1>Registro y <b>ajustes</b></h1>
    <p>Cómo llegan las empresas nuevas a la plataforma.</p>
  </div>
</header>

<form method="post" class="ajustes-plataforma"><?= campoCsrf() ?>
  <section class="panel">
    <h2>Registro público de empresas</h2>
    <label class="interruptor"><input type="checkbox" name="registro_abierto" value="1"<?= $abierto ? ' checked' : '' ?>>
      <span><strong>Permitir que las empresas se registren solas</strong>
        <small>Aparece "Crear una cuenta" en la entrada y la página <code><?= e($enlace) ?></code>. Si está apagado, las empresas solo se crean desde Empresas.</small></span></label>
    <label class="interruptor"><input type="checkbox" name="registro_aprobacion" value="1"<?= $aprobacion ? ' checked' : '' ?>>
      <span><strong>Revisar cada registro antes de dar acceso</strong>
        <small>Recomendado: la empresa queda <em>pendiente</em> hasta que la apruebes en Empresas (así nadie entra con un correo ajeno). Si está apagado, entra de inmediato.</small></span></label>
    <div class="ajustes-campos">
      <label class="campo"><span>Plan de las empresas registradas</span><select name="registro_plan">
        <?php foreach (PLANES as $k => $rotulo): ?><option value="<?= e($k) ?>"<?= $k === ajustePlataforma('registro_plan') ? ' selected' : '' ?>><?= e($rotulo) ?></option><?php endforeach; ?></select></label>
      <label class="campo"><span>Avisar cada registro a este correo</span><input type="email" name="registro_aviso" value="<?= e(ajustePlataforma('registro_aviso')) ?>" placeholder="Opcional: tu@empresa.test">
        <small>Se envía con el correo configurado abajo en "Correo / SMTP". Vacío: sin aviso; los pendientes se ven en Empresas.</small></label>
    </div>
  </section>

  <section class="panel">
    <h2>Correo / SMTP</h2>
    <p class="suave">Con qué cuenta sale el correo de la plataforma (avisos de registro, resúmenes de alertas y pruebas). Si dejas un campo vacío se usa lo del archivo <code>.env</code> del servidor.</p>
    <div class="ajustes-campos">
      <label class="campo"><span>Transporte</span><select name="mail_transport" data-mail-transport>
        <?php foreach ($transportes as $k => $rotulo): ?><option value="<?= e($k) ?>"<?= $k === $transporte ? ' selected' : '' ?>><?= e($rotulo) ?></option><?php endforeach; ?></select>
        <small>Es el control que manda. "Log" no envía: escribe un archivo <code>.eml</code> en <code>storage/correos</code> (útil para probar).</small></label>
    </div>
    <div class="ajustes-campos">
      <label class="campo"><span>Remitente (From)</span><input type="email" name="mail_from" value="<?= e(ajustePlataforma('mail_from')) ?>" placeholder="no-reply@tu-dominio.test"></label>
      <label class="campo"><span>Nombre del remitente</span><input type="text" name="mail_from_name" value="<?= e(ajustePlataforma('mail_from_name')) ?>" placeholder="Licitador.app"></label>
    </div>
    <div class="ajustes-subgrupo" data-smtp-bloque>
      <div class="ajustes-subgrupo-cab">
        <h3 class="ajustes-subtitulo">Servidor SMTP</h3>
        <p class="suave">Solo aplica cuando el <strong>Transporte</strong> es "SMTP". Con otro transporte estos campos se ignoran.</p>
      </div>
      <div class="ajustes-campos ajustes-campos--smtp">
        <label class="campo"><span>Servidor SMTP (host)</span><input type="text" name="smtp_host" value="<?= e(ajustePlataforma('smtp_host')) ?>" placeholder="smtp.tu-proveedor.cl"></label>
        <label class="campo"><span>Puerto</span><input type="number" name="smtp_port" min="1" max="65535" value="<?= e(ajustePlataforma('smtp_port')) ?>" placeholder="587"></label>
        <label class="campo"><span>Seguridad</span><select name="smtp_security">
          <?php foreach ($seguridades as $k => $rotulo): ?><option value="<?= e($k) ?>"<?= $k === $seguridad ? ' selected' : '' ?>><?= e($rotulo) ?></option><?php endforeach; ?></select></label>
      </div>
      <div class="ajustes-campos">
        <label class="campo"><span>Usuario SMTP</span><input type="text" name="smtp_user" value="<?= e(ajustePlataforma('smtp_user')) ?>" placeholder="no-reply@tu-dominio.test" autocomplete="off"></label>
        <label class="campo"><span>Contraseña SMTP</span>
          <input type="password" name="smtp_pass" value="" placeholder="<?= $tienePass ? 'Guardada · pega una nueva para reemplazar' : 'Contraseña de la cuenta SMTP' ?>" autocomplete="new-password">
          <small>Se guarda cifrada y nunca se vuelve a mostrar. Déjala vacía para conservar la actual.</small></label>
      </div>
      <?php if ($tienePass): ?><label class="interruptor"><input type="checkbox" name="borrar_smtp_pass" value="1">
        <span><strong>Borrar la contraseña SMTP guardada</strong><small>Al guardar, se eliminará la contraseña cifrada (se usará la del <code>.env</code> si existe).</small></span></label><?php endif; ?>
    </div>
  </section>

  <div class="ajustes-pie"><button class="btn primario" type="submit">Guardar ajustes</button></div>
</form>

<section class="panel">
  <h2>Probar envío</h2>
  <p class="suave">Envía un correo de prueba usando la configuración <strong>ya guardada</strong>. En transporte "Log" no se envía nada: solo se escribe el archivo <code>.eml</code>.</p>
  <form method="post" class="ajustes-prueba">
    <?= campoCsrf() ?><input type="hidden" name="accion" value="probar_correo">
    <div class="ajustes-campos">
      <label class="campo"><span>Enviar a</span><input type="email" name="prueba_destino" value="" placeholder="<?= e($u['email']) ?> (por defecto)"></label>
    </div>
    <div class="ajustes-pie"><button class="btn" type="submit">Enviar correo de prueba</button></div>
  </form>
</section>

<section class="panel ajustes-nota">
  <h2>Para tener en cuenta</h2>
  <ul>
    <li>Los datos de Mercado Público y la cuota del ticket son comunes: cada empresa nueva suma su perfil al cálculo de mercado, pero no consume cuota por sí sola.</li>
    <li>Quien se registra queda como administrador de su empresa y puede invitar a su equipo desde Usuarios.</li>
    <li>Los planes por ahora son informativos (no limitan funciones). Una empresa suspendida conserva sus datos y vuelve tal cual al reactivarla.</li>
  </ul>
</section>
</div>
<script>
// Mejora progresiva: cuando el transporte no usa SMTP, se atenúa el bloque "Servidor SMTP"
// para dejar claro que no aplica. Los campos siguen activos y se envían; sin JS no cambia nada.
(function () {
  var sel = document.querySelector('[data-mail-transport]');
  var bloque = document.querySelector('[data-smtp-bloque]');
  if (!sel || !bloque) return;
  var sinSmtp = { log: 1, sendmail: 1, mail: 1 };
  function sync() { bloque.classList.toggle('esta-inactivo', !!sinSmtp[sel.value]); }
  sel.addEventListener('change', sync);
  sync();
})();
</script>
<?php shellFin();
