<?php
/**
 * Alertas: configuración (validación y cifrado), línea base, generación deduplicada de eventos,
 * omisión de lo descartado, envío a Google Chat (simulado) y resumen por correo (transporte log).
 */

putenv('APP_ENCRYPTION_KEY=' . base64_encode(str_repeat('k', 32)));
putenv('APP_URL=https://app.licitapp.test');
putenv('MAIL_TRANSPORT=log');
putenv('MAIL_LOG_DIR=' . sys_get_temp_dir() . '/licitapp_tests_correos_' . getmypid());
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/alertas.php';

limpiarBase();
$webhook = 'https://chat.googleapis.com/v1/spaces/AAAA/messages?key=k&token=t';
$enviados = [];
$chatFalla = false;
transporteChat(static function (string $url, array $cuerpo) use (&$enviados, &$chatFalla): array {
    if ($chatFalla) {
        return ['ok' => false, 'error' => 'Google respondió 500'];
    }
    $enviados[] = ['url' => $url, 'cuerpo' => $cuerpo];
    return ['ok' => true, 'error' => ''];
});

function publicar(string $codigo, string $nombre, string $cierreIso): int
{
    getDB()->beginTransaction();
    guardarRegistro(registroDesdeApi(detalleApi($codigo, $nombre, $cierreIso)['Listado'][0]), 'api', date('Y-m-d H:i:s'));
    getDB()->commit();
    return licitacionIdPorCodigo($codigo);
}

$lejos = date('Y-m-d', strtotime('+10 days')) . 'T15:00:00';
$idA = publicar('601-1-LE26', 'Servicio de publicidad digital', $lejos);
$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
recalcularAfinidadTodas();

seccion('Configuración');
$lanzo = false;
try {
    guardarConfigAlertas($cebra['id'], ['chat_activo' => 1, 'chat_webhook' => 'https://intranet.local/hook']);
} catch (InvalidArgumentException) {
    $lanzo = true;
}
check($lanzo, 'rechaza webhooks que no son de Google Chat');
$lanzo = false;
try {
    guardarConfigAlertas($cebra['id'], ['email_activo' => 1, 'emails' => 'ana@cebra.test, no-es-correo']);
} catch (InvalidArgumentException) {
    $lanzo = true;
}
check($lanzo, 'rechaza correos inválidos');
check(configAlertas($cebra['id'])['linea_base_at'] === null, 'sin activar no hay línea base');
guardarConfigAlertas($cebra['id'], ['email_activo' => 1, 'emails' => 'ana@cebra.test', 'chat_activo' => 1, 'chat_webhook' => $webhook,
    'avisar_nuevas' => 1, 'avisar_cambios' => 1, 'avisar_cierre_dias' => 3, 'resumen_hora' => 8]);
$guardado = (string) valor('SELECT chat_webhook FROM alertas_config WHERE account_id = ?', [$cebra['id']]);
check(str_starts_with($guardado, 'enc:v1:') && !str_contains($guardado, 'token'), 'el webhook se guarda cifrado');
check(descifrarSecreto($guardado) === $webhook, 'y se descifra igual');
$c = configAlertas($cebra['id']);
check($c['email_activo'] && $c['chat_activo'] && $c['linea_base_at'] !== null, 'activadas con línea base');
check(valor("SELECT chat_estado FROM alertas_eventos WHERE clave = ?", ["nueva:$idA"]) === 'omitido', 'lo existente al activar no se anuncia');
guardarConfigAlertas($cebra['id'], ['email_activo' => 1, 'emails' => 'ana@cebra.test', 'chat_activo' => 1, 'chat_webhook' => '',
    'avisar_nuevas' => 1, 'avisar_cambios' => 1, 'avisar_cierre_dias' => 3, 'resumen_hora' => 8]);
check(configAlertas($cebra['id'])['chat_configurado'], 'guardar sin pegar el webhook conserva el anterior');

seccion('Generación de eventos');
$idB = publicar('602-2-LE26', 'Campaña comunicacional de verano', $lejos);
$idC = publicar('603-3-LE26', 'Diseño gráfico para ferias', $lejos);
$idD = publicar('604-4-LE26', 'Compra de neumáticos', $lejos);
recalcularAfinidadTodas();
guardarDecision($cebra['id'], $idC, null, ['relevancia' => 'no_relevante', 'motivo' => 'rubro']);
$r = generarEventosAlertas($cebra['id']);
check($r['nuevas'] === 1 && valor('SELECT COUNT(*) FROM alertas_eventos WHERE clave = ?', ["nueva:$idB"]) == 1, 'nueva oportunidad sobre el umbral → 1 evento');
check(valor('SELECT COUNT(*) FROM alertas_eventos WHERE licitacion_id IN (?, ?)', [$idC, $idD]) == 0, 'no avisa lo no relevante ni lo que no coincide');
$r = generarEventosAlertas($cebra['id']);
check($r['nuevas'] === 0 && $r['cierre_proximo'] === 0, 'repetir no duplica');

$proxima = date('Y-m-d H:i:s', strtotime('+2 days'));
getDB()->prepare('UPDATE licitaciones SET fecha_cierre = ? WHERE id = ?')->execute([$proxima, $idA]);
getDB()->beginTransaction();
guardarRegistro(['licitacion' => ['codigo_externo' => '602-2-LE26', 'nombre' => 'Campaña comunicacional de verano',
    'fecha_cierre' => date('Y-m-d', strtotime('+12 days')) . ' 16:00:00'], 'items' => []], 'api', date('Y-m-d H:i:s'));
getDB()->commit();
$r = generarEventosAlertas($cebra['id']);
check($r['cierre_proximo'] === 1 && valor('SELECT COUNT(*) FROM alertas_eventos WHERE clave = ?', ["cierre:$idA"]) == 1, 'cierre en 2 días → aviso de cierre próximo');
check($r['cambio'] === 1 && valor("SELECT COUNT(*) FROM alertas_eventos WHERE clave LIKE ?", ["cambio:$idB:%"]) == 1, 'cambio de fecha de cierre → aviso de cambio');

seccion('Google Chat');
$r = enviarChatPendientes($cebra['id']);
check($r['enviados'] === 3 && count($enviados) === 1, 'un solo mensaje agrupa los 3 eventos');
$texto = $enviados[0]['cuerpo']['text'];
check(str_contains($texto, '3 alertas para Cebra') && str_contains($texto, '⏰') && str_contains($texto, '🔄') && str_contains($texto, '🆕'), 'mensaje con los tres tipos');
check(str_contains($texto, '<https://app.licitapp.test/panel/licitacion.php?codigo=602-2-LE26|'), 'enlaza a la ficha del panel');
check(strpos($texto, '⏰') < strpos($texto, '🆕'), 'lo urgente va primero');
check($enviados[0]['url'] === $webhook, 'usa el webhook descifrado');
check(enviarChatPendientes($cebra['id'])['enviados'] === 0, 'no reenvía lo ya enviado');
$idE = publicar('605-5-LE26', 'Producción audiovisual institucional', $lejos);
recalcularAfinidadTodas();
generarEventosAlertas($cebra['id']);
$chatFalla = true;
$r = enviarChatPendientes($cebra['id']);
check($r['enviados'] === 0 && valor("SELECT chat_estado FROM alertas_eventos WHERE clave = ?", ["nueva:$idE"]) === 'pendiente', 'si Google falla, queda pendiente');
check(str_contains((string) configAlertas($cebra['id'])['chat_ultimo_error'], '500'), 'y el error queda visible en el panel');
$chatFalla = false;

seccion('Resumen por correo');
$r = enviarResumenEmail($cebra['id'], true);
check($r['enviados'] === 4, 'el resumen incluye los 4 eventos pendientes de correo');
$archivos = glob(getenv('MAIL_LOG_DIR') . '/*.eml');
$eml = $archivos ? (string) file_get_contents($archivos[0]) : '';
check(count($archivos) === 1 && str_contains($eml, 'To: ana@cebra.test'), 'un correo por destinatario (transporte log)');
$html = base64_decode((string) preg_replace('/\s+/', '', explode("\r\n\r\n", explode('Content-Type: text/html; charset=UTF-8', $eml)[1] ?? '', 2)[1] ?? ''));
check(str_contains($html, 'Cierran pronto') && str_contains($html, 'Nuevas oportunidades') && str_contains($html, 'Dirección ChileCompra'), 'agrupa por tipo y cita la fuente');
$r = enviarResumenEmail($cebra['id'], true);
check(($r['sin_novedades'] ?? false) && count(glob(getenv('MAIL_LOG_DIR') . '/*.eml')) === 1, 'sin novedades no se envía correo');

seccion('Hora del resumen');
check(resumenEmailVencido(['resumen_hora' => 0, 'ultimo_resumen_at' => null]), 'nunca enviado y ya pasó la hora → toca');
check(!resumenEmailVencido(['resumen_hora' => 0, 'ultimo_resumen_at' => date('Y-m-d H:i:s')]), 'ya enviado hoy → no toca');
check(!resumenEmailVencido(['resumen_hora' => 23, 'ultimo_resumen_at' => date('Y-m-d H:i:s', strtotime('-2 days'))]) || (int) date('H') >= 23,
    'antes de la hora configurada → no toca');

seccion('Revisión y próximos avisos');
check(estadoRevisionAlertas(['ultima_revision_at' => null])['clase'] === 'alerta', 'sin revisiones → se avisa en el panel');
check(configAlertas($cebra['id'])['ultima_revision_at'] !== null, 'cada revisión queda registrada');
$hace = static fn (int $min): array => ['ultima_revision_at' => date('Y-m-d H:i:s', time() - $min * 60)];
$estado = estadoRevisionAlertas($hace(5));
check($estado['clase'] === '' && str_contains($estado['texto'], 'hace 5 min') && str_contains($estado['texto'], 'en unos 10 min'), 'revisión reciente → al día y cuándo es la siguiente');
check(estadoRevisionAlertas($hace(120))['clase'] === 'mal', 'más de 45 min sin revisar → detenida');
$cierreF = date('Y-m-d', strtotime('+6 days')) . ' 12:00:00';
$idF = publicar('606-6-LE26', 'Campaña de difusión digital', str_replace(' ', 'T', $cierreF));
recalcularAfinidadTodas();
guardarDecision($cebra['id'], $idF, null, ['seguimiento' => 'interesa']);
getDB()->prepare('UPDATE licitaciones SET fecha_cierre = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', strtotime('+1 day')), $idE]);
$proximos = array_column(proximosAvisos($cebra['id']), null, 'codigo_externo');
check(isset($proximos['606-6-LE26']) && !$proximos['606-6-LE26']['en_proxima_revision']
    && abs($proximos['606-6-LE26']['cuando'] - (strtotime($cierreF) - 3 * 86400)) < 5, 'seguida que cierra en 6 días → aviso 3 días antes');
check(($proximos['605-5-LE26']['en_proxima_revision'] ?? false) === true, 'ya dentro del plazo y sin avisar → en la próxima revisión');
check(!isset($proximos['601-1-LE26']), 'lo ya avisado no vuelve a aparecer');
guardarConfigAlertas($cebra['id'], ['chat_activo' => 1, 'avisar_cierre_dias' => 0]);
check(proximosAvisos($cebra['id']) === [], 'sin aviso de cierre no hay próximos avisos');
check(pendientesEnvio($cebra['id'])['chat'] === (int) valor("SELECT COUNT(*) FROM alertas_eventos WHERE chat_estado = 'pendiente'"), 'cuenta lo que espera envío');

foreach (glob(getenv('MAIL_LOG_DIR') . '/*.eml') as $a) {
    @unlink($a);
}
@rmdir((string) getenv('MAIL_LOG_DIR'));
terminar();
