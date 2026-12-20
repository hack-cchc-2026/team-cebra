<?php
/**
 * Genera y envía alertas de todas las cuentas con alertas activas (cron cada 15 minutos).
 * Google Chat: lo pendiente en cada corrida y la agenda de cuentas objetivo una vez al día. Correo: resumen diario
 * (con la agenda) a la hora de cada cuenta.
 *
 * Uso: php bin/enviar_alertas.php [--cuenta=ID] [--forzar-resumen]
 */

require __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/alertas.php';
soloCli();

$args = argumentos($argv);
if (!tomarLock('licitapp_alertas')) {
    logMsg('info', 'Otro envío de alertas está en curso; se omite');
    exit(0);
}
if (isset($args['cuenta'])) {
    $id = (int) $args['cuenta'];
    $resultado = [[
        'account_id' => $id,
        'eventos' => generarEventosAlertas($id),
        'chat' => enviarChatPendientes($id),
        'agenda' => enviarAgendaChat($id, isset($args['forzar-resumen'])),
        'email' => enviarResumenEmail($id, isset($args['forzar-resumen'])),
    ]];
} else {
    $resultado = procesarAlertasTodas();
}
logMsg('info', 'Alertas procesadas', ['cuentas' => $resultado]);
