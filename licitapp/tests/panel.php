<?php
/**
 * Panel (Etapa 3): usuarios y login, decisiones con historial, calibración, omisiones,
 * redirecciones seguras y efecto de las decisiones en la API/MCP.
 */

// La sesión de PHP no puede iniciarse en CLI después de imprimir: la salida se acumula hasta el final.
ob_start();
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/vistas.php';
require_once __DIR__ . '/../config/perfil_form.php';

ini_set('session.use_cookies', '0');
ini_set('session.save_path', sys_get_temp_dir());
limpiarBase();

$cierre = date('Y-m-d', strtotime('+6 days')) . 'T15:00:00';
getDB()->beginTransaction();
foreach ([
    ['501-1-LE26', 'Servicio de publicidad digital y redes sociales'],
    ['502-2-LE26', 'Campaña comunicacional de seguridad vial'],
    ['503-3-LE26', 'Desarrollo web del portal institucional'],
] as [$codigo, $nombre]) {
    guardarRegistro(registroDesdeApi(detalleApi($codigo, $nombre, $cierre)['Listado'][0]), 'api', date('Y-m-d H:i:s'));
}
getDB()->commit();
$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$otra = crearCuentaConPerfil('Otra agencia', perfilCebra());
recalcularAfinidadTodas();
$id501 = licitacionIdPorCodigo('501-1-LE26');

seccion('Usuarios y login');
$ana = crearUsuario($cebra['id'], 'Ana@Cebra.test', 'Ana Pérez', 'admin');
check($ana['email'] === 'ana@cebra.test' && strlen($ana['clave']) >= 10, 'correo normalizado y contraseña inicial generada');
$lanzo = false;
try {
    crearUsuario($otra['id'], 'ana@cebra.test', 'Duplicada');
} catch (InvalidArgumentException) {
    $lanzo = true;
}
check($lanzo, 'no permite dos usuarios con el mismo correo');
$lanzo = false;
try {
    crearUsuario($cebra['id'], 'corta@cebra.test', 'Corta', 'miembro', 'abc');
} catch (InvalidArgumentException) {
    $lanzo = true;
}
check($lanzo, 'exige contraseña de al menos 10 caracteres');
check(intentarLogin('ana@cebra.test', 'incorrecta') === 'Correo o contraseña incorrectos.', 'contraseña incorrecta: mensaje genérico');
check(intentarLogin('nadie@cebra.test', 'x') === 'Correo o contraseña incorrectos.', 'correo inexistente: el mismo mensaje');
check(intentarLogin('ANA@cebra.test', $ana['clave']) === null && ($_SESSION['usuario_id'] ?? 0) === $ana['id'], 'login correcto (sin distinguir mayúsculas)');
check(usuarioActual()['cuenta'] === 'Cebra' && usuarioActual()['rol'] === 'admin', 'la sesión resuelve cuenta y rol');
$beto = crearUsuario($cebra['id'], 'beto@cebra.test', 'Beto');
getDB()->prepare('UPDATE usuarios SET activo = 0 WHERE id = ?')->execute([$beto['id']]);
check(intentarLogin('beto@cebra.test', $beto['clave']) !== null, 'usuario desactivado no entra');
$carla = crearUsuario($cebra['id'], 'carla@cebra.test', 'Carla');
for ($i = 0; $i < 5; $i++) {
    intentarLogin('carla@cebra.test', 'mal');
}
check(str_contains((string) intentarLogin('carla@cebra.test', $carla['clave']), 'Demasiados intentos'), 'tras 5 fallos se bloquea aunque la clave sea correcta');

seccion('Redirecciones seguras');
check(destinoSeguro('https://evil.example/panel/x') === url('panel/oportunidades.php'), 'URL externa → panel');
check(destinoSeguro('//evil.example') === url('panel/oportunidades.php'), 'URL relativa al protocolo → panel');
check(destinoSeguro(url('panel/perfil.php')) === url('panel/perfil.php'), 'ruta interna del panel se respeta');

check(montoPartes(['monto_estimado' => '20000000', 'moneda' => 'CLP', 'tipo' => 'LE'])['corto'] === '$20 M', 'montos redondos conservan ceros en millones');
check(montoPartes(['monto_estimado' => '100000000', 'moneda' => 'CLP', 'tipo' => 'LE'])['corto'] === '$100 M', 'cien millones no se muestra como un millón');

seccion('Decisiones');
$d = guardarDecision($cebra['id'], $id501, $ana['id'], ['relevancia' => 'no_relevante', 'motivo' => 'monto']);
check($d['relevancia'] === 'no_relevante' && $d['motivo'] === 'monto' && $d['seguimiento'] === 'descartada', 'no relevante descarta y guarda motivo');
check((int) $d['score_al_decidir'] === (int) valor('SELECT score FROM oportunidades WHERE account_id = ? AND licitacion_id = ?', [$cebra['id'], $id501]),
    'guarda el puntaje vigente al decidir');
$d = guardarDecision($cebra['id'], $id501, $ana['id'], ['relevancia' => 'relevante']);
check($d['seguimiento'] === 'nueva' && $d['motivo'] === null, 'volver a relevante reabre y limpia el motivo');
$d = guardarDecision($cebra['id'], $id501, $ana['id'], ['seguimiento' => 'preparando', 'nota' => 'Pedir certificado']);
check($d['seguimiento'] === 'preparando' && $d['nota'] === 'Pedir certificado', 'seguimiento y nota');
check(count(historialDecision($cebra['id'], $id501)) >= 5, 'cada cambio queda en el historial con su autor');
$lanzo = false;
try {
    guardarDecision($cebra['id'], $id501, $ana['id'], ['seguimiento' => 'inventado']);
} catch (InvalidArgumentException) {
    $lanzo = true;
}
check($lanzo, 'estado de seguimiento inválido rechazado');
check(decisionDe($otra['id'], $id501) === null, 'la decisión de Cebra no aparece en otra cuenta');

seccion('Calibración y omisiones');
guardarDecision($cebra['id'], licitacionIdPorCodigo('502-2-LE26'), $ana['id'], ['relevancia' => 'no_relevante', 'motivo' => 'rubro']);
$m = metricasCalibracion($cebra['id']);
check($m['revisadas'] === 2 && array_sum(array_column($m['por_tramo'], 'relevantes')) === 1, 'cuenta revisadas y relevantes');
check($m['motivos'][0]['motivo'] === 'rubro', 'motivos de descarte');
$r = reportarOmision($cebra['id'], '503-3-le26', $ana['id']);
check($r['estado'] === 'registrada' && valor("SELECT origen FROM decisiones WHERE licitacion_id = ? AND account_id = ?", [licitacionIdPorCodigo('503-3-LE26'), $cebra['id']]) === 'omision',
    'omisión registrada con su puntaje');
check(count(metricasCalibracion($cebra['id'])['omisiones']) === 1 && metricasCalibracion($cebra['id'])['revisadas'] === 2, 'las omisiones no cuentan en la precisión');
$r = reportarOmision($cebra['id'], '999-9-LE26', $ana['id']);
check($r['estado'] === 'solicitada' && valor("SELECT origen FROM trabajos WHERE clave = '999-9-LE26'") === 'usuario', 'omisión no indexada: se pide a la cola');

seccion('Efecto en la API y el MCP');
$salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_endpoint.php') . ' oportunidades.php '
    . escapeshellarg(json_encode(['get' => [], 'key' => $cebra['key']])));
$codigos = array_column(json_decode((string) $salida, true)['data']['resultados'] ?? [], 'codigo');
check(!in_array('502-2-LE26', $codigos, true) && in_array('501-1-LE26', $codigos, true), 'la API omite lo marcado como no relevante');
$item = array_values(array_filter(json_decode((string) $salida, true)['data']['resultados'], static fn ($x) => $x['codigo'] === '501-1-LE26'))[0];
check($item['decision']['seguimiento'] === 'preparando', 'y entrega la decisión del equipo');
$salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_endpoint.php') . ' oportunidades.php '
    . escapeshellarg(json_encode(['get' => ['incluir_descartadas' => '1'], 'key' => $cebra['key']])));
check(in_array('502-2-LE26', array_column(json_decode((string) $salida, true)['data']['resultados'] ?? [], 'codigo'), true), 'incluir_descartadas=1 las muestra');

seccion('Textos legibles');
check(tituloLegible('SERVICIO DE MARKETING DIGITAL Y CRM PARA LA SEREMI') === 'Servicio de marketing digital y CRM para la SEREMI', 'mayúsculas → oración, conserva siglas');
check(tituloLegible('Curso de Marketing Digital') === 'Curso de Marketing Digital', 'un título ya normal no se toca');
check(tituloLegible('ADQUISICIÓN 2026 PLAN S2-26') === 'Adquisición 2026 plan S2-26', 'conserva códigos con números');
check(nombrePropio('I MUNICIPALIDAD DE TEMUCO') === 'I Municipalidad de Temuco', 'organismo en tipo título');
check(regionCorta('Región de la Araucanía ') === 'Araucanía' && regionCorta('Región Metropolitana de Santiago') === 'Metropolitana de Santiago', 'región abreviada');
check(montoPartes(['monto_estimado' => '15000000', 'moneda' => 'CLP', 'tipo' => 'LE'])['corto'] === '$15 M', 'monto compacto en millones');
check(montoPartes(['monto_estimado' => '2660000', 'moneda' => 'CLP', 'tipo' => 'L1'])['corto'] === '$2,7 M', 'un decimal bajo 10 millones');
check(montoPartes(['monto_estimado' => null, 'moneda' => 'CLP', 'tipo' => 'L1'])['corto'] === 'Sin monto', 'sin monto publicado');
check(str_contains(pillCierre(date('Y-m-d H:i:s', strtotime('+1 day'))), 'rojo') && !str_contains(pillCierre(date('Y-m-d', strtotime('+10 days'))), 'rojo'), 'urgencia por color');

seccion('Mi cuenta');
$lanzo = false;
try { cambiarClave($ana['id'], 'mala', 'nueva-clave-segura', 'nueva-clave-segura'); } catch (InvalidArgumentException) { $lanzo = true; }
check($lanzo, 'cambiar contraseña exige la actual');
$lanzo = false;
try { cambiarClave($ana['id'], $ana['clave'], 'nueva-clave-segura', 'otra-distinta-1'); } catch (InvalidArgumentException) { $lanzo = true; }
check($lanzo, 'las nuevas deben coincidir');
cambiarClave($ana['id'], $ana['clave'], 'nueva-clave-segura', 'nueva-clave-segura');
check(claveCorrecta($ana['id'], 'nueva-clave-segura') && !claveCorrecta($ana['id'], $ana['clave']), 'la contraseña cambia');
$lanzo = false;
try { actualizarDatosUsuario($ana['id'], 'Ana', 'ana.nueva@cebra.test', 'incorrecta'); } catch (InvalidArgumentException) { $lanzo = true; }
check($lanzo, 'cambiar el correo exige la contraseña');
actualizarDatosUsuario($ana['id'], 'Ana María', 'Ana.Nueva@cebra.test', 'nueva-clave-segura');
check(valor('SELECT email FROM usuarios WHERE id = ?', [$ana['id']]) === 'ana.nueva@cebra.test', 'correo y nombre actualizados');
$lanzo = false;
try { actualizarDatosUsuario($ana['id'], 'Ana', 'beto@cebra.test', 'nueva-clave-segura'); } catch (InvalidArgumentException) { $lanzo = true; }
check($lanzo, 'no permite tomar el correo de otro usuario');
$nueva = restablecerClave($cebra['id'], $beto['id']);
check(claveCorrecta($beto['id'], $nueva), 'un admin restablece la contraseña de otro usuario');
$lanzo = false;
try { restablecerClave($otra['id'], $beto['id']); } catch (InvalidArgumentException) { $lanzo = true; }
check($lanzo, 'no puede restablecer usuarios de otra cuenta');

seccion('Vista previa del perfil y guía');
$borrador = perfilDesdeFormulario(['servicios' => "publicidad digital\nredes sociales", 'umbral' => '50', 'regiones' => ['Valparaíso', 'Inventada']]);
check($borrador['regiones'] === ['Valparaíso'], 'solo acepta regiones conocidas');
$vp = vistaPreviaPerfil($cebra['id'], $borrador);
check($vp['coinciden'] === 1 && $vp['top'][0]['codigo'] === '501-1-LE26', 'la vista previa calcula sin guardar');
check((int) valor('SELECT version FROM perfiles WHERE account_id = ?', [$cebra['id']]) === 1, 'el perfil guardado no cambia');
$pasos = pasosIniciales(['id' => $ana['id'], 'account_id' => $cebra['id'], 'rol' => 'admin']);
check(count($pasos) === 5 && $pasos[4]['hecho'] && !$pasos[2]['hecho'], 'la guía refleja equipo (hecho) y alertas (pendiente)');

seccion('Días en la etapa (pipelines)');
$ahora = strtotime('2026-10-08 10:00:00');
check(diasEnEtapa('2026-10-08 09:59:00', $ahora) === 0 && diasEnEtapa('2026-10-07 23:59:00', $ahora) === 1 && diasEnEtapa(null, $ahora) === null,
    'cuenta días calendario (ayer a última hora ya es 1 día); sin fecha, null');
check(diasEnEtapa('2026-10-09 08:00:00', $ahora) === 0, 'una fecha futura no da días negativos');
check(diasEnEtapa('2026-07-30 20:00:00', $ahora) === 70, 'cruzando el cambio de horario de septiembre siguen siendo días calendario (no 69)');
$h = diasEtapaHtml(46, 45);
check(str_contains($h, 'data-estancada') && str_contains($h, '46 días') && str_contains($h, 'más de 45'), 'pasado el plazo queda marcada como sin avanzar');
check(!str_contains(diasEtapaHtml(45, 45), 'data-estancada') && !str_contains(diasEtapaHtml(400), 'data-estancada'), 'en el plazo o sin plazo, no se marca');
check(str_contains(diasEtapaHtml(0), '>hoy<') && str_contains(diasEtapaHtml(1), '1 día') && diasEtapaHtml(null) === '', 'textos: hoy, 1 día; sin dato, nada');

terminar();