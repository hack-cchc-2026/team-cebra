<?php
/**
 * Configuración de alertas de la cuenta (correo y Google Chat), pruebas de envío y últimos eventos.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require_once __DIR__ . '/../../config/alertas.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$esAdmin = $u['rol'] === 'admin';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verificarCsrf();
    if (!$esAdmin) {
        flash('error', 'Solo un administrador puede cambiar las alertas.');
        redirigir('panel/alertas.php');
    }
    try {
        $accion = $_POST['accion'] ?? 'guardar';
        if ($accion === 'guardar') {
            guardarConfigAlertas($cuenta, $_POST);
            flash('ok', 'Alertas guardadas.');
        } elseif ($accion === 'revisar') {
            // Lo mismo que hace el cron para esta cuenta, sin el resumen diario por correo (ese sale a su hora).
            $nuevos = array_sum(generarEventosAlertas($cuenta));
            $chat = enviarChatPendientes($cuenta);
            if (isset($chat['error'])) {
                flash('error', "Revisión hecha, pero Google Chat no recibió el aviso: {$chat['error']}");
            } else {
                flash('ok', $nuevos || $chat['enviados']
                    ? "Revisión hecha: $nuevos " . ($nuevos === 1 ? 'aviso nuevo' : 'avisos nuevos') . ", {$chat['enviados']} " . ($chat['enviados'] === 1 ? 'enviado' : 'enviados') . ' a Google Chat.'
                    : 'Revisión hecha: no hay novedades por avisar ahora.');
            }
        } elseif (in_array($accion, ['probar_chat', 'probar_email'], true)) {
            $r = enviarPruebaAlertas($cuenta, $accion === 'probar_chat' ? 'chat' : 'email');
            $destino = $accion === 'probar_chat' ? 'Google Chat' : 'correo';
            $extra = isset($r['archivo']) ? ' (transporte “log”: se escribió en ' . basename($r['archivo']) . ', no se envió)' : '';
            flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? "Prueba enviada por $destino$extra." : "La prueba por $destino falló: {$r['error']}");
        }
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    }
    redirigir('panel/alertas.php');
}

$c = configAlertas($cuenta);
$perfil = cargarPerfil($cuenta);
$eventos = getDB()->prepare('SELECT e.tipo, e.chat_estado, e.email_estado, e.created_at, e.compra_agil_id,
        COALESCE(l.codigo_externo, c.codigo) AS codigo_externo, COALESCE(l.nombre, c.nombre) AS nombre
    FROM alertas_eventos e LEFT JOIN licitaciones l ON l.id = e.licitacion_id LEFT JOIN compras_agiles c ON c.id = e.compra_agil_id
    WHERE e.account_id = ? AND (l.id IS NOT NULL OR c.id IS NOT NULL) AND NOT (e.chat_estado = \'omitido\' AND e.email_estado = \'omitido\')
    ORDER BY e.id DESC LIMIT 15');
$eventos->execute([$cuenta]);
$eventos = $eventos->fetchAll();
$tipos = ['nueva' => 'Nueva', 'cierre_proximo' => 'Cierre próximo', 'cambio' => 'Cambio', 'ca_nueva' => 'Compra Ágil', 'ca_cierre' => 'Compra Ágil por cerrar'];
$estados = ['enviado' => ['verde', 'enviado'], 'pendiente' => ['ambar', 'por enviar'], 'error' => ['rojo', 'falló'], 'omitido' => ['', 'no aplica']];
$activas = $c['chat_activo'] || $c['email_activo'];
$revision = estadoRevisionAlertas($c);
$proximos = $activas ? proximosAvisos($cuenta) : [];
$pendientes = pendientesEnvio($cuenta);
$umbral = umbralAlertas($c, $perfil);
$canales = implode(' y ', array_filter([$c['chat_activo'] ? 'Google Chat' : null, $c['email_activo'] ? 'el resumen por correo' : null]));
$transporte = env('MAIL_TRANSPORT', 'log');
$des = $esAdmin ? '' : ' disabled';

shellInicio('alertas', 'Alertas', $u);
?>
<?= cabeceraConfiguracion('alertas', $u, 'Configura tus <b>alertas</b>', 'Avisos de nuevas oportunidades, cierres próximos y cambios. Nunca se avisa dos veces lo mismo, y se omite lo que marcaste como no relevante.') ?>
<?php if ($activas && $revision['clase'] !== ''): ?>
  <div class="aviso <?= $revision['clase'] === 'mal' ? 'error' : 'alerta' ?>"><?= icono('reloj', 18) ?><div>
    <strong>Las alertas no se están revisando.</strong> <?= e($revision['texto']) ?> Los avisos salen solo cuando corre la revisión automática
    (cada <?= MINUTOS_REVISION_ALERTAS ?> minutos en el servidor). <?php if ($esAdmin): ?>Mientras tanto, usa <strong>Revisar ahora</strong>.
    <details class="detalle-tecnico"><summary>Cómo activarla</summary><p>En el servidor (cron de cPanel) o en este computador (<code>crontab -e</code>), agrega:</p>
      <pre class="codigo">*/<?= MINUTOS_REVISION_ALERTAS ?> * * * * <?= e(PHP_BINARY) ?> "<?= e(realpath(__DIR__ . '/../../bin/enviar_alertas.php')) ?>" &gt;/dev/null 2&gt;&amp;1</pre></details><?php endif; ?>
  </div></div>
<?php endif; ?>
<?php if ($transporte === 'log'): ?>
  <div class="aviso alerta"><div>El correo está en modo de prueba (<code>MAIL_TRANSPORT=log</code>): los mensajes se guardan en <code>storage/correos</code> en vez de enviarse. Configura SMTP en <code>.env</code> para producción.</div></div>
<?php endif; ?>
<div class="grilla2 grilla-ajustes">
  <form class="panel form" method="post" data-cargando><?= campoCsrf() ?><input type="hidden" name="accion" value="guardar">
    <h2 class="titulo-seccion"><span class="seccion-icono"><?= icono('info', 19) ?></span>Correo: resumen diario</h2>
    <label class="check"><input type="checkbox" role="switch" name="email_activo" value="1"<?= $c['email_activo'] ? ' checked' : '' ?><?= $des ?>>Enviar resumen diario</label>
    <div class="campos2">
      <label class="campo"><span>Destinatarios</span><input type="text" name="emails" value="<?= e(implode(', ', $c['emails'])) ?>" placeholder="ana@cebra.test, equipo@cebra.test"<?= $des ?>>
        <small>Separados por coma (máximo 10).</small></label>
      <label class="campo"><span>Hora del resumen</span><select name="resumen_hora"<?= $des ?>>
        <?php for ($h = 6; $h <= 20; $h++): ?><option value="<?= $h ?>"<?= $c['resumen_hora'] === $h ? ' selected' : '' ?>><?= sprintf('%02d:00', $h) ?></option><?php endfor; ?>
      </select></label>
    </div>
    <h2 class="titulo-seccion"><span class="seccion-icono"><?= icono('campana', 19) ?></span>Google Chat: aviso inmediato</h2>
    <label class="check"><input type="checkbox" role="switch" name="chat_activo" value="1"<?= $c['chat_activo'] ? ' checked' : '' ?><?= $des ?>>Avisar en un espacio de Google Chat</label>
    <label class="campo"><span>Webhook del espacio</span>
      <input type="url" name="chat_webhook" placeholder="<?= $c['chat_configurado'] ? 'Guardado (cifrado). Pega uno nuevo para reemplazarlo.' : 'https://chat.googleapis.com/v1/spaces/…' ?>" autocomplete="off"<?= $des ?>>
      <small>En Google Chat: espacio → Apps e integraciones → Webhooks → Agregar. Se guarda cifrado y nunca se vuelve a mostrar.</small></label>
    <?php if ($c['chat_configurado'] && $esAdmin): ?><label class="check"><input type="checkbox" name="borrar_webhook" value="1">Borrar el webhook guardado</label><?php endif; ?>
    <h2 class="titulo-seccion"><span class="seccion-icono"><?= icono('checklist', 19) ?></span>Qué avisar</h2>
    <label class="check"><input type="checkbox" name="avisar_nuevas" value="1"<?= $c['avisar_nuevas'] ? ' checked' : '' ?><?= $des ?>>Nuevas oportunidades sobre el umbral</label>
    <label class="check"><input type="checkbox" name="avisar_cambios" value="1"<?= $c['avisar_cambios'] ? ' checked' : '' ?><?= $des ?>>Cambios de fecha de cierre, estado o monto en las que sigues</label>
    <label class="check"><input type="checkbox" name="avisar_agenda" value="1"<?= $c['avisar_agenda'] ? ' checked' : '' ?><?= $des ?>>Agenda diaria: tareas atrasadas o para hoy, fechas clave de tus ofertas y señales</label>
    <label class="check"><input type="checkbox" name="avisar_compra_agil" value="1"<?= $c['avisar_compra_agil'] ? ' checked' : '' ?><?= $des ?>>Compras Ágiles nuevas sobre el umbral y las que marcaste para cotizar cuando les quedan <?= CA_HORAS_AVISO_CIERRE ?> horas</label>
    <div class="campos2">
      <label class="campo"><span>Avisar cierre con anticipación</span><select name="avisar_cierre_dias"<?= $des ?>>
        <?php foreach ([0 => 'No avisar', 1 => '1 día', 2 => '2 días', 3 => '3 días', 5 => '5 días', 7 => '7 días'] as $d => $r): ?>
          <option value="<?= $d ?>"<?= $c['avisar_cierre_dias'] === $d ? ' selected' : '' ?>><?= $r ?></option><?php endforeach; ?>
      </select></label>
      <label class="campo"><span>Puntaje mínimo para alertar</span><input type="number" name="umbral" min="0" max="100" value="<?= $c['umbral'] !== null ? (int) $c['umbral'] : '' ?>" placeholder="Umbral del perfil (<?= (int) ($perfil['umbral'] ?? 50) ?>)"<?= $des ?>></label>
    </div>
    <?php if ($esAdmin): ?><div class="acciones"><button class="btn primario" data-texto-cargando="Guardando…">Guardar alertas</button></div><?php endif; ?>
  </form>
  <aside>
    <section class="panel">
      <h2>Estado</h2>
      <dl class="lista-def" style="margin-top:12px">
        <dt>Correo</dt><dd><?= $c['email_activo'] ? '<span class="pill verde">Activo</span>' : '<span class="pill">Inactivo</span>' ?>
          <?php if ($c['email_ultimo_ok_at']): ?><small class="suave"> · último resumen <?= e(fechaCorta($c['email_ultimo_ok_at'])) ?></small><?php endif; ?></dd>
        <dt>Google Chat</dt><dd><?= $c['chat_activo'] ? '<span class="pill verde">Activo</span>' : '<span class="pill">Inactivo</span>' ?>
          <?php if ($c['chat_ultimo_ok_at']): ?><small class="suave"> · último aviso <?= e(fechaCorta($c['chat_ultimo_ok_at'])) ?></small><?php endif; ?></dd>
        <?php if ($c['linea_base_at']): ?><dt>Activas desde</dt><dd><?= e(fechaCorta($c['linea_base_at'])) ?></dd><?php endif; ?>
        <?php if ($activas): ?>
          <dt>Revisión</dt><dd><span class="pill punto <?= $revision['clase'] === 'mal' ? 'rojo' : ($revision['clase'] === 'alerta' ? 'ambar' : 'verde') ?>"><?= $revision['clase'] === '' ? 'Automática' : 'Detenida' ?></span>
            <small class="suave" style="display:block;margin-top:4px"><?= e($revision['texto']) ?></small></dd>
          <dt>Por enviar</dt><dd><?= $pendientes['chat'] ? $pendientes['chat'] . ' a Google Chat' : 'Nada pendiente' ?></dd>
        <?php endif; ?>
      </dl>
      <?php foreach (['email_ultimo_error' => 'Correo', 'chat_ultimo_error' => 'Google Chat'] as $k => $canal): if ($c[$k]): ?>
        <div class="aviso error" style="margin-top:12px"><?= $canal ?>: <?= e($c[$k]) ?></div>
      <?php endif; endforeach; ?>
      <?php if ($esAdmin): ?>
      <div class="acciones" style="justify-content:flex-start;margin-top:14px">
        <?php if ($activas): ?><form method="post"><?= campoCsrf() ?><input type="hidden" name="accion" value="revisar"><button class="btn chico primario" title="Busca novedades ahora y envía a Google Chat lo pendiente"><?= icono('campana', 16) ?>Revisar ahora</button></form><?php endif; ?>
        <form method="post"><?= campoCsrf() ?><input type="hidden" name="accion" value="probar_email"><button class="btn chico"<?= $c['emails'] ? '' : ' disabled' ?>>Probar correo</button></form>
        <form method="post"><?= campoCsrf() ?><input type="hidden" name="accion" value="probar_chat"><button class="btn chico"<?= $c['chat_configurado'] ? '' : ' disabled' ?>>Probar Google Chat</button></form>
      </div>
      <?php endif; ?>
    </section>
    <?php if ($activas): ?>
    <section class="panel">
      <h2>Próximos avisos de cierre</h2>
      <?php if (!$proximos): ?><p class="suave" style="font-size:13.5px;margin-top:8px"><?= $c['avisar_cierre_dias'] ? 'No hay cierres por avisar en las próximas dos semanas.' : 'El aviso de cierre está desactivado.' ?></p>
      <?php else: ?>
        <ul class="proximos-avisos">
        <?php foreach ($proximos as $p): ?>
          <li><span class="proximo-cuando<?= $p['en_proxima_revision'] ? ' ya' : '' ?>"><?= $p['en_proxima_revision'] ? 'En la próxima revisión' : e(fechaCorta(date('Y-m-d H:i:s', $p['cuando']))) ?></span>
            <a href="licitacion.php?codigo=<?= e(rawurlencode($p['codigo_externo'])) ?>"><?= e(mb_strimwidth(tituloLegible($p['nombre']), 0, 70, '…')) ?></a>
            <small><?= e(textoCierre($p['fecha_cierre'])) ?><?= in_array($p['seguimiento'], ['interesa', 'preparando'], true) ? ' · en seguimiento' : '' ?></small></li>
        <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <section class="panel">
      <h2>¿Cuándo te llega un aviso?</h2>
      <ul class="cuando-avisa">
        <li><?= icono('nuevo', 17) ?><div><strong>Nueva oportunidad</strong><span>Cuando la carga de ChileCompra (de noche) trae una licitación con <?= $umbral ?> puntos o más. Las que ya existían al activar las alertas no se anuncian.</span></div></li>
        <li><?= icono('reloj', 17) ?><div><strong>Cierre próximo</strong><span><?= $c['avisar_cierre_dias'] ? $c['avisar_cierre_dias'] . ' ' . ($c['avisar_cierre_dias'] === 1 ? 'día' : 'días') . ' antes del cierre' : 'Desactivado' ?> de lo que sigues (Interesa o Preparando) y de las oportunidades sin decisión.</span></div></li>
        <li><?= icono('info', 17) ?><div><strong>Cambio</strong><span>Si cambia la fecha de cierre, el estado o el monto de algo que sigues.</span></div></li>
        <li><?= icono('rayo', 17) ?><div><strong>Compra Ágil</strong><span><?= $c['avisar_compra_agil'] ? 'Cuando se publica una con ' . $umbral . ' puntos o más y le queda al menos una hora, y ' . CA_HORAS_AVISO_CIERRE . ' horas antes del cierre de las que marcaste "Cotizar". Cierran en uno o dos días: el aviso útil es el de Google Chat, y el correo solo incluye las que siguen abiertas.' : 'Desactivado' ?></span></div></li>
        <li><?= icono('objetivo', 17) ?><div><strong>Agenda del día</strong><span><?= $c['avisar_agenda'] ? 'Una vez al día, a las ' . sprintf('%02d:00', $c['resumen_hora']) . ': tareas atrasadas o para hoy, fechas clave de tus ofertas (foro, visita, garantía, cierre) en los próximos ' . DIAS_AVISO_FECHA_CLAVE . ' días, señales cuya licitación ya se publicó y las que se esperan en ' . DIAS_SENAL_PRONTO . ' días. Si no hay nada, no llega.' : 'Desactivada' ?></span></div></li>
      </ul>
      <p class="suave" style="font-size:12.5px;margin-top:12px">Cada <?= MINUTOS_REVISION_ALERTAS ?> minutos se revisa si hay algo de esto<?= $canales ? '; Google Chat recibe un solo mensaje con todo lo pendiente' : '' ?>. Nunca se avisa dos veces lo mismo.</p>
    </section>
    <section class="panel">
      <h2>Últimas alertas</h2>
      <?php if (!$eventos): ?><p class="suave" style="font-size:14px;margin-top:8px">Aún no se ha enviado ninguna alerta. Al activarlas, lo que ya existía no se anuncia como nuevo.</p>
      <?php else: ?>
        <ul class="lista-plana" style="margin-top:10px">
        <?php foreach ($eventos as $ev): ?>
          <li><span class="pill"><?= e($tipos[$ev['tipo']]) ?></span> <a href="<?= $ev['compra_agil_id'] ? 'compra_agil_ficha.php' : 'licitacion.php' ?>?codigo=<?= e(rawurlencode($ev['codigo_externo'])) ?>"><?= e(mb_strimwidth($ev['nombre'], 0, 60, '…')) ?></a>
            <small class="suave">· <?= e(fechaCorta($ev['created_at'])) ?> · Chat: <?= e($estados[$ev['chat_estado']][1] ?? $ev['chat_estado']) ?> · Correo: <?= e($estados[$ev['email_estado']][1] ?? $ev['email_estado']) ?></small></li>
        <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
  </aside>
</div>
<?php shellFin();
