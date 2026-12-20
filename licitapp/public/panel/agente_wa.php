<?php
/**
 * Agente de WhatsApp (solo administradores). Dos cosas en una pantalla:
 *  1) Configuración del agente de la cuenta: contexto de la empresa y comportamiento (tono/instrucciones),
 *     que el agente inyecta en su prompt de sistema.
 *  2) Números del equipo: a cada usuario se le asigna su número de WhatsApp (E.164) y se enciende o apaga
 *     el agente para esa persona. El número se normaliza a solo dígitos y es único en toda la plataforma.
 *
 * El canal de WhatsApp lo opera el puente (SocialShop): aquí solo se configura el lado Licitapp.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require __DIR__ . '/../../config/agente_wa.php';

$u = requerirAdmin();
$cuenta = (int) $u['account_id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verificarCsrf();
    $accion = (string) ($_POST['accion'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    try {
        if ($accion === 'guardar_config') {
            guardarAgenteConfig($cuenta, (string) ($_POST['contexto_empresa'] ?? ''), (string) ($_POST['comportamiento'] ?? ''));
            flash('ok', 'Configuración del agente guardada.');
        } elseif ($accion === 'guardar_numero') {
            $crudo = trim((string) ($_POST['whatsapp_phone'] ?? ''));
            // Número anterior de esa persona: si cambia o se quita, su consentimiento deja de estar vigente (opt-out).
            $anterior = getDB()->prepare('SELECT whatsapp_phone FROM usuarios WHERE id = ? AND account_id = ?');
            $anterior->execute([$id, $cuenta]);
            $numeroAnterior = $anterior->fetchColumn() ?: null;
            if ($crudo === '') {
                // Vaciar el número también apaga el agente para esa persona.
                getDB()->prepare('UPDATE usuarios SET whatsapp_phone = NULL, whatsapp_activo = 0 WHERE id = ? AND account_id = ?')
                    ->execute([$id, $cuenta]);
                if ($numeroAnterior) {
                    registrarConsentimientoWa($cuenta, $id, $numeroAnterior, 'opt_out', 'panel', CONSENTIMIENTO_WA_VERSION, (int) $u['id']);
                }
                flash('ok', 'Número quitado.');
            } else {
                $numero = normalizarWhatsapp($crudo);
                if ($numero === null) {
                    throw new InvalidArgumentException('Número inválido: usa formato internacional, p. ej. 56912345678.');
                }
                $stmt = getDB()->prepare('UPDATE usuarios SET whatsapp_phone = ? WHERE id = ? AND account_id = ?');
                $stmt->execute([$numero, $id, $cuenta]);
                if ($numeroAnterior && $numeroAnterior !== $numero) {
                    registrarConsentimientoWa($cuenta, $id, $numeroAnterior, 'opt_out', 'panel', CONSENTIMIENTO_WA_VERSION, (int) $u['id']);
                }
                flash('ok', 'Número guardado. Enciende el agente para que empiece a responderle.');
            }
        } elseif (in_array($accion, ['activar', 'desactivar'], true)) {
            // Solo se puede encender si la persona tiene un número asignado.
            $stmt = getDB()->prepare('UPDATE usuarios SET whatsapp_activo = ? WHERE id = ? AND account_id = ? AND whatsapp_phone IS NOT NULL');
            $stmt->execute([$accion === 'activar' ? 1 : 0, $id, $cuenta]);
            if ($accion === 'activar' && $stmt->rowCount() === 0) {
                flash('error', 'Primero asígnale un número de WhatsApp a esa persona.');
            } else {
                // Encender el agente es el opt-in explícito de esa persona; apagarlo, el opt-out. Queda con fecha.
                $num = getDB()->prepare('SELECT whatsapp_phone FROM usuarios WHERE id = ? AND account_id = ?');
                $num->execute([$id, $cuenta]);
                $numero = $num->fetchColumn() ?: null;
                if ($numero) {
                    registrarConsentimientoWa($cuenta, $id, $numero, $accion === 'activar' ? 'opt_in' : 'opt_out', 'panel', CONSENTIMIENTO_WA_VERSION, (int) $u['id']);
                }
                flash('ok', $accion === 'activar' ? 'Agente encendido para esa persona.' : 'Agente apagado para esa persona.');
            }
        }
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    } catch (PDOException $e) {
        // El índice único uq_whatsapp_phone evita que dos personas compartan número.
        flash('error', str_contains($e->getMessage(), 'uq_whatsapp_phone') || (int) $e->getCode() === 23000
            ? 'Ese número ya está asignado a otra persona.'
            : 'No se pudo guardar el número.');
    }
    redirigir('panel/agente_wa.php');
}

$config = agenteConfig($cuenta);
$lista = getDB()->prepare('SELECT id, email, nombre, rol, activo, whatsapp_phone, whatsapp_activo
    FROM usuarios WHERE account_id = ? ORDER BY activo DESC, whatsapp_activo DESC, rol = \'admin\' DESC, nombre');
$lista->execute([$cuenta]);
$usuarios = $lista->fetchAll();
$encendidos = array_filter($usuarios, static fn (array $x): bool => (bool) $x['whatsapp_activo']);
// Consentimiento vigente por número (journey, paso 2): el último evento opt-in/opt-out de cada persona con número.
$consentimientos = [];
foreach ($usuarios as $x) {
    if (!empty($x['whatsapp_phone'])) {
        $consentimientos[(int) $x['id']] = consentimientoWaVigente($cuenta, (string) $x['whatsapp_phone']);
    }
}

shellInicio('agente_wa', 'Agente de WhatsApp', $u);
?>
<div class="vista-agente-wa">
<?= cabeceraConfiguracion('agente_wa', $u, 'Agente de <b>WhatsApp</b>',
    'Tu equipo consulta por WhatsApp las oportunidades de ' . $u['cuenta'] . '. '
    . count($encendidos) . ' ' . (count($encendidos) === 1 ? 'persona con el agente encendido' : 'personas con el agente encendido') . '.') ?>

<section class="tarjeta agente-config" aria-label="Configuración del agente">
  <h2>Cómo responde el agente</h2>
  <p class="agente-ayuda">Estos textos se suman a las instrucciones del agente. El <strong>contexto</strong> le dice quién es la empresa; el <strong>comportamiento</strong>, el tono y las reglas al responder.</p>
  <form method="post" class="form"><?= campoCsrf() ?><input type="hidden" name="accion" value="guardar_config">
    <label class="campo"><span>Contexto de la empresa</span>
      <textarea name="contexto_empresa" rows="5" maxlength="5000" placeholder="Ej.: Somos una constructora chilena especializada en obras viales y edificación pública. Nos interesan licitaciones de MOP, municipalidades y servicios de salud en las regiones V, RM y VI."><?= e((string) ($config['contexto_empresa'] ?? '')) ?></textarea></label>
    <label class="campo"><span>Comportamiento (tono e instrucciones)</span>
      <textarea name="comportamiento" rows="5" maxlength="5000" placeholder="Ej.: Responde breve y directo, en un tono profesional pero cercano. Prioriza las licitaciones que cierran pronto. Si no hay datos, dilo con claridad y no inventes."><?= e((string) ($config['comportamiento'] ?? '')) ?></textarea></label>
    <div class="form-acciones"><button type="submit" class="btn primario">Guardar configuración</button></div>
  </form>
</section>

<section class="tarjeta agente-numeros" aria-label="Números del equipo">
  <h2>Números del equipo</h2>
  <p class="agente-ayuda">Asigna a cada persona su número de WhatsApp y enciende el agente para quien quieras. Solo los números registrados y encendidos reciben respuesta; el resto se ignora. Encender el agente deja registrado el <strong>consentimiento</strong> de esa persona (con fecha); apagarlo o quitar el número lo revoca. Solo los números con consentimiento vigente reciben avisos proactivos.</p>
  <table class="tabla-usuarios">
    <thead><tr><th>Persona</th><th>Número de WhatsApp</th><th>Agente</th><th>Consentimiento</th></tr></thead>
    <tbody>
    <?php foreach ($usuarios as $x): $inactivo = !$x['activo']; ?>
      <tr<?= $inactivo ? ' class="inactivo"' : '' ?>>
        <th scope="row"><span class="usuario-identidad"><span class="avatar"><?= e(inicialesNombre($x['nombre'])) ?></span>
          <span><strong><?= e($x['nombre']) ?></strong><small><?= e($x['email']) ?> · <?= $x['rol'] === 'admin' ? 'Administrador' : 'Miembro' ?></small></span></span></th>
        <td>
          <?php if ($inactivo): ?>
            <span class="estado-usuario">Sin acceso al panel</span>
          <?php else: ?>
          <form method="post" class="form-numero-wa"><?= campoCsrf() ?><input type="hidden" name="accion" value="guardar_numero"><input type="hidden" name="id" value="<?= (int) $x['id'] ?>">
            <input type="text" name="whatsapp_phone" inputmode="tel" maxlength="20" autocomplete="off" placeholder="56912345678" value="<?= e((string) ($x['whatsapp_phone'] ?? '')) ?>" aria-label="Número de WhatsApp de <?= e($x['nombre']) ?>">
            <button type="submit" class="btn chico">Guardar</button>
          </form>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($inactivo): ?>
            <span class="estado-usuario">—</span>
          <?php elseif (!$x['whatsapp_phone']): ?>
            <span class="estado-usuario">Falta número</span>
          <?php else: ?>
          <form method="post"><?= campoCsrf() ?><input type="hidden" name="id" value="<?= (int) $x['id'] ?>">
            <?php if ($x['whatsapp_activo']): ?>
              <input type="hidden" name="accion" value="desactivar">
              <button type="submit" class="btn chico"><span class="estado-usuario activo">Encendido</span> · Apagar</button>
            <?php else: ?>
              <input type="hidden" name="accion" value="activar">
              <button type="submit" class="btn chico primario">Encender</button>
            <?php endif; ?>
          </form>
          <?php endif; ?>
        </td>
        <td>
          <?php $c = $consentimientos[(int) $x['id']] ?? null; ?>
          <?php if ($inactivo || !$x['whatsapp_phone']): ?>
            <span class="estado-usuario">—</span>
          <?php elseif ($c !== null && $c['estado'] === 'opt_in'): ?>
            <span class="estado-usuario activo">Otorgado</span>
            <small class="consent-detalle"><?= e(fechaCorta($c['created_at'])) ?> · <?= e($c['origen']) ?></small>
          <?php elseif ($c !== null): ?>
            <span class="estado-usuario">Revocado</span>
            <small class="consent-detalle"><?= e(fechaCorta($c['created_at'])) ?> · <?= e($c['origen']) ?></small>
          <?php else: ?>
            <span class="estado-usuario">Sin registro</span>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="usuarios-nota"><?= icono('info', 15) ?><span>El número se guarda en formato internacional sin signos (ej. <code>56912345678</code>) y no puede repetirse entre personas. El canal de WhatsApp lo opera el puente externo; aquí defines quién puede usar el agente.</span></p>
</section>
</div>
<?php shellFin();
