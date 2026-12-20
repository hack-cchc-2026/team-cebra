<?php
/**
 * Incremento 10 del journey: la propuesta comercial en 3 fases (config/propuesta_fases.php, migración 052).
 * Fase 1: rondas con IA (redactor SIMULADO, nunca un LLM real), nota por ronda, historial, volver a una ronda, cifras
 * inventadas rechazadas. Fase 2: maqueta, validación interna (solo admin) y del cliente por enlace (una decisión,
 * ligada a versión y hash), observaciones → Fase 1. Fase 3: bloqueada sin validación, texto congelado (hash + párrafos
 * íntegros en el PPT y la página), reabrir registrado. Panel, API, aislamiento entre cuentas y avisos por WhatsApp
 * (solo se arman: el envío real lo hace el agente y aquí no se envía nada).
 */

const FASES_WA_TOKEN = 'token-fases-prueba';
putenv('AGENTE_WA_TOKEN=' . FASES_WA_TOKEN);
putenv('PROPUESTA_IA_SERVICIO=simulado');

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/propuesta_fases.php';
require_once __DIR__ . '/../config/pptx_propuesta.php';
require_once __DIR__ . '/../config/comercial_wa.php';

limpiarBase();
$db = getDB();

function api(string $ruta, ?string $key, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_endpoint.php') . ' ' . escapeshellarg($ruta) . ' '
        . escapeshellarg(json_encode(['key' => $key] + $opciones)));
    return json_decode((string) $salida, true) ?: ['ok' => false, 'error' => ['mensaje' => (string) $salida]];
}
function pagina(string $script, int $usuario, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_panel.php') . ' ' . escapeshellarg($script) . ' '
        . escapeshellarg(json_encode(['usuario' => $usuario] + $opciones)));
    return json_decode((string) $salida, true) ?: ['status' => 0, 'cuerpo' => (string) $salida, 'flashes' => []];
}
function errorDe(callable $f): ?string
{
    try {
        $f();
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
    return null;
}
function flashes(array $r): string
{
    return json_encode($r['flashes'] ?? [], JSON_UNESCAPED_UNICODE);
}

$cebra = crearCuentaConPerfil('Constructora Quillay Andino SpA', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@quillay.test', 'Ana Pérez', 'admin');
$beto = crearUsuario($cebra['id'], 'beto@quillay.test', 'Beto Lagos', 'miembro');
$otra = crearCuentaConPerfil('Otra constructora', perfilCebra());
$zoe = crearUsuario($otra['id'], 'zoe@otra.test', 'Zoe', 'admin');
$A = $cebra['id'];
$autor = ['usuario_id' => $ana['id'], 'api_key_id' => null, 'origen' => 'panel'];
$autorBeto = ['usuario_id' => $beto['id'], 'api_key_id' => null, 'origen' => 'panel'];
$keyAna = emitirApiKey($A, 'agente', ['licitaciones:leer', 'cuentas:leer', 'cuentas:escribir'], $ana['id']);
$keyZoe = emitirApiKey($otra['id'], 'otra', ['licitaciones:leer', 'cuentas:leer', 'cuentas:escribir'], $zoe['id']);
$db->prepare('UPDATE usuarios SET whatsapp_phone = ?, whatsapp_activo = 1 WHERE id = ?')->execute(['56911111111', $ana['id']]);
registrarConsentimientoWa($A, $ana['id'], '56911111111', 'opt_in', 'test');

$db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, descripcion, codigo_estado, estado, organismo_codigo, organismo_nombre, region, comuna, moneda, monto_estimado,
        fecha_publicacion, fecha_cierre, huella, fuente_ultima, ingested_at)
    VALUES ('7001-1-LE26', 'CONSERVACION DE OBRAS VIALES Y ACERAS CONCEPCION', 'Conservación de calzadas y aceras en el centro de Concepción. Incluye bacheo y demarcación.',
        5, 'Publicada', '7001', 'I MUNICIPALIDAD DE CONCEPCION', 'Región del Biobío', 'Concepción', 'CLP', 48000000, NOW() - INTERVAL 2 DAY, NOW() + INTERVAL 12 DAY, 'h1', 'api', NOW())")->execute();
$lid = (int) $db->lastInsertId();
$db->prepare("INSERT INTO licitacion_items (licitacion_id, correlativo, codigo_producto_onu, rubro1, nombre_producto, descripcion, unidad, cantidad)
    VALUES (?, 1, 72141003, 'Obras viales', 'Conservación de calzadas', 'Bacheo y demarcación', 'Global', 1)")->execute([$lid]);
foreach ([['Experiencia en obras viales', 'Obras de calzadas acreditadas.', 40], ['Precio', 'Menor precio.', 60]] as [$t, $d, $pd]) {
    guardarItemOferta($A, $lid, ['clase' => 'criterio', 'titulo' => $t, 'detalle' => $d, 'ponderacion' => (string) $pd], $autor);
}
guardarEntradaContexto($A, ['seccion' => 'obra', 'titulo' => 'Conservación de calzadas y aceras en Talcahuano', 'detalle' => 'Bacheo y repavimentación de 3 km de calzadas.',
    'anio' => 2023, 'etiquetas' => 'calzadas, aceras, bacheo, vial', 'fuente_titulo' => 'Certificado del mandante', 'fuente_url' => 'https://ejemplo.test/cert.pdf'], $autor);

seccion('Migración 052 y estado inicial');
check(fasesPropuestaDisponibles(), 'la 052 crea las tablas de fases, rondas, validaciones y finales');
check((int) valor("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'propuesta_enlaces' AND COLUMN_NAME = 'proposito'") === 1,
    'propuesta_enlaces gana la columna proposito (lectura | validacion)');
cambiarEstadoLicitacion($A, $lid, 'preparando', $autor);
$p = propuestaComercial($A, $lid);
$f = flujoPropuesta($A, $p);
check($p !== null && $f['fase'] === 1 && $p['estado'] === 'borrador', 'el Go genera la v1 en la Fase 1 (borrador)');
$v1 = versionComercial($A, $p['id'], 1);
check(isset($v1['estructura']['redaccion']['resumen'], $v1['estructura']['redaccion']['propuesta_valor']) && str_contains($v1['contenido'], 'RESUMEN EJECUTIVO'),
    'la versión trae la capa de redacción (resumen, propuesta de valor, enfoque, alcance, cierre) también en el texto');
$rondas = rondasPropuesta($A, $p['id']);
check(count($rondas) === 1 && $rondas[0]['tipo'] === 'generado' && str_contains($rondas[0]['nota'], 'Go'), 'la v1 queda como ronda 1 con su nota (generada al decidir Go)');

seccion('Fase 1: iteración con IA, notas por ronda e historial');
$r2 = iterarPropuestaConIA($A, $lid, 'hazla más corta', $autor);
$v2 = $r2['version']['estructura'];
check($r2['propuesta']['version_actual'] === 2 && str_contains($r2['ronda']['nota'], 'más corta') && count($v2['redaccion']['propuesta_valor']) <= 2,
    '«hazla más corta» crea la ronda 2 con la nota de qué cambió y por qué');
check($v2['costos'] === $v1['estructura']['costos'] && $v2['experiencia_calza'] === $v1['estructura']['experiencia_calza'] && $v2['fuentes'] === $v1['estructura']['fuentes'],
    'la IA no toca costos, evidencia ni fuentes');
$r3 = iterarPropuestaConIA($A, $lid, 'refuerza la experiencia en obras viales', $autor);
check($r3['ronda']['version'] === 3 && str_contains($r3['version']['estructura']['redaccion']['resumen'], 'obras viales')
    && $r3['version']['estructura']['criterios'][0]['argumento'] === 'Argumento reforzado según lo pedido.', '«refuerza la experiencia en obras viales» ajusta resumen y argumento (ronda 3)');
$rondas = rondasPropuesta($A, $p['id']);
check(array_column($rondas, 'version') === [3, 2, 1] && $rondas[0]['instruccion'] === 'refuerza la experiencia en obras viales' && $rondas[1]['desde_version'] === 1,
    'el historial muestra cada ronda con el pedido, la nota y desde qué versión partió');
$antes = (int) valor('SELECT COUNT(*) FROM oferta_propuesta_versiones WHERE propuesta_id = ?', [$p['id']]);
$ex = errorDe(static fn () => iterarPropuestaConIA($A, $lid, 'inventa cifras de experiencia', $autor));
check($ex !== null && str_contains($ex, 'cifras que no están') && str_contains($ex, '987')
    && (int) valor('SELECT COUNT(*) FROM oferta_propuesta_versiones WHERE propuesta_id = ?', [$p['id']]) === $antes, 'una ronda con cifras inventadas se rechaza y no guarda versión');
check(errorDe(static fn () => iterarPropuestaConIA($A, $lid, 'x', $autor)) !== null, 'un pedido vacío o de 1 letra se rechaza');
$r4 = restaurarRondaPropuesta($A, $lid, 1, $autor);
$v4 = $r4['version']['estructura'];
check($r4['ronda']['version'] === 4 && $v4['redaccion'] === $v1['estructura']['redaccion'] && $v4['criterios'] === $v1['estructura']['criterios'] && versionComercial($A, $p['id'], 3) !== null,
    'volver a la ronda 1 crea la ronda 4 con ese texto; las rondas 2 y 3 siguen en el historial');
check(rondasPropuesta($A, $p['id'])[0]['tipo'] === 'restaurada' && rondasPropuesta($A, $p['id'])[0]['desde_version'] === 1, 'la ronda restaurada dice de cuál viene');
check(cifrasNoRespaldadas('Más de 15 obras y 3,5 km', 'tenemos 15 obras en 3.5 km') === [] && cifrasNoRespaldadas('ganamos 40 contratos', 'nada') === ['40'],
    'el control de cifras acepta las que están en los datos (aunque cambie el separador) y marca las nuevas');

seccion('Fase 3 bloqueada sin validación; transiciones solo explícitas');
check(str_contains((string) errorDe(static fn () => producirPiezaFinal($A, $lid, $autor)), 'falta una validación APROBADA'), 'desde la Fase 1 no se puede producir la pieza final');
check(str_contains((string) errorDe(static fn () => cambiarEstadoComercial($A, $lid, 'aprobada', $autor)), 'envía la propuesta a validación'), '«Aprobar» directo desde la Fase 1 no salta la maqueta');
$va = enviarAValidacion($A, $lid, $autor);
$p = $va['propuesta'];
check($va['flujo']['fase'] === 2 && $p['estado'] === 'en_revision' && $va['flujo']['version_en_validacion'] === 4 && strlen((string) $va['flujo']['hash_en_validacion']) === 64,
    'enviar a validación pasa a la Fase 2 con la versión y el hash del texto fijados');
check(str_contains((string) errorDe(static fn () => iterarPropuestaConIA($A, $lid, 'hazla más corta', $autor)), 'vuelve primero a la Fase 1'), 'en la Fase 2 no se itera el texto');
check(str_contains((string) errorDe(static fn () => generarBorradorComercial($A, $lid, $autor)), 'Fase 1'), 'en la Fase 2 tampoco se regenera');
check(str_contains((string) errorDe(static fn () => producirPiezaFinal($A, $lid, $autor)), 'falta una validación APROBADA'), 'en la Fase 2 sin validación, la Fase 3 sigue bloqueada');
check(str_contains((string) errorDe(static fn () => registrarValidacion($A, $p['id'], 'aprobada', ['tipo' => 'interno'], $autorBeto)), 'administrador'), 'un miembro no valida');
check(str_contains((string) errorDe(static fn () => registrarValidacion($A, $p['id'], 'observaciones', ['tipo' => 'interno', 'observaciones' => ''], $autor)), 'observaciones'),
    'observar sin texto se rechaza');

seccion('Observaciones internas → vuelve a la Fase 1 (registrado)');
$ob = registrarValidacion($A, $p['id'], 'observaciones', ['tipo' => 'interno', 'observaciones' => 'Falta mencionar el plazo de ejecución.'], $autor);
check($ob['flujo']['fase'] === 1 && $ob['propuesta']['estado'] === 'borrador' && $ob['validacion']['validador_nombre'] === 'Ana Pérez', 'las observaciones devuelven a la Fase 1 y quedan con quién las hizo');
$ev = eventosFase($A, $p['id']);
check($ev[0]['tipo'] === 'observaciones' && $ev[0]['desde'] === 2 && $ev[0]['hacia'] === 1 && str_contains((string) $ev[0]['motivo'], 'plazo'), 'el retroceso por observaciones queda en el registro de fases');
check((int) valor("SELECT COUNT(*) FROM actividad WHERE account_id = ? AND entidad = 'propuesta' AND accion = 'fase'", [$A]) >= 2, 'y en la bitácora de la cuenta');
iterarPropuestaConIA($A, $lid, 'hazla más corta', $autor); // v5

seccion('Validación del cliente por enlace (maqueta + formulario)');
$va = enviarAValidacion($A, $lid, $autor, 7);
$tok = explode('t=', $va['enlace']['url'])[1];
check($va['enlace']['enlace']['proposito'] === 'validacion' && $va['enlace']['enlace']['version'] === 5, 'se crea un enlace de VALIDACIÓN ligado a la versión 5');
$pg = pagina('propuesta.php', 0, ['publico' => true, 'get' => ['t' => $tok]]);
check($pg['status'] === 200 && str_contains($pg['cuerpo'], 'propuesta-maqueta.css') && str_contains($pg['cuerpo'], 'MAQUETA') && str_contains($pg['cuerpo'], 'Fase 2')
    && str_contains($pg['cuerpo'], 'name="decision"') && !str_contains($pg['cuerpo'], 'licitadorapp-logo-blanco'), 'la maqueta es sobria (sin KV), dice la fase y trae el formulario de validación');
preg_match('/name="clave" value="([a-f0-9]{64})"/', $pg['cuerpo'], $m);
$clave = $m[1] ?? '';
$malo = pagina('propuesta.php', 0, ['publico' => true, 'metodo' => 'POST', 'csrf' => false, 'get' => ['t' => $tok],
    'post' => ['clave' => str_repeat('0', 64), 'nombre' => 'Marta Cliente', 'decision' => 'aprobada', 'revise' => '1']]);
check($malo['status'] === 422 && validacionDeEnlace($A, $va['enlace']['enlace']['id']) === null, 'una clave de formulario ajena (otra versión o hash) no registra nada');
$sinRev = pagina('propuesta.php', 0, ['publico' => true, 'metodo' => 'POST', 'csrf' => false, 'get' => ['t' => $tok], 'post' => ['clave' => $clave, 'nombre' => 'Marta Cliente', 'decision' => 'aprobada']]);
check($sinRev['status'] === 422 && str_contains($sinRev['cuerpo'], 'Confirma que revisaste'), 'sin confirmar que revisó contenido, datos, precios y condiciones no se registra');
$ok = pagina('propuesta.php', 0, ['publico' => true, 'metodo' => 'POST', 'csrf' => false, 'ip' => '203.0.113.7', 'get' => ['t' => $tok],
    'post' => ['clave' => $clave, 'nombre' => 'Marta Cliente', 'correo' => 'marta@mandante.test', 'decision' => 'aprobada', 'revise' => '1']]);
$val = validacionDeEnlace($A, $va['enlace']['enlace']['id']);
check($ok['status'] === 303 && $val !== null && $val['decision'] === 'aprobada' && $val['validador_tipo'] === 'cliente' && $val['validador_nombre'] === 'Marta Cliente'
    && $val['version'] === 5 && $val['ip_sha256'] !== null && $val['ip_sha256'] !== '203.0.113.7', 'el cliente aprueba: queda quién (nombre), cuándo, versión, hash del texto e IP como HMAC');
$p = propuestaComercial($A, $lid);
$f = flujoPropuesta($A, $p);
check($f['fase'] === 2 && $f['validacion']['id'] === $val['id'] && $p['estado'] === 'aprobada' && $p['version_aprobada'] === 5, 'validada: sigue en la Fase 2 (no avanza sola) y la v5 queda aprobada');
$otra2 = pagina('propuesta.php', 0, ['publico' => true, 'metodo' => 'POST', 'csrf' => false, 'get' => ['t' => $tok], 'post' => ['clave' => $clave, 'nombre' => 'Otro', 'decision' => 'observaciones', 'observaciones' => 'x y z', 'revise' => '1']]);
check($otra2['status'] === 422 && count(validacionesDePropuesta($A, $p['id'])) === 2, 'el enlace admite una sola decisión');
$pg2 = pagina('propuesta.php', 0, ['publico' => true, 'get' => ['t' => $tok]]);
check(str_contains($pg2['cuerpo'], 'Validación registrada') && !str_contains($pg2['cuerpo'], 'name="decision"'), 'después muestra la validación registrada, sin formulario');
$lect = crearEnlacePropuesta($A, $p['id'], null, 7, $autor);
$post = pagina('propuesta.php', 0, ['publico' => true, 'metodo' => 'POST', 'csrf' => false, 'get' => ['t' => $lect['token']], 'post' => ['decision' => 'aprobada']]);
check($post['status'] === 405, 'un enlace de solo lectura sigue sin aceptar POST');
$aviso = revisarAvisosFase();
check(count($aviso) === 1 && $aviso[0]['numero'] === '56911111111' && str_contains($aviso[0]['mensaje'], 'Marta Cliente validó'), 'se arma el aviso por WhatsApp a quien creó el enlace de validación (no se envía aquí)');
confirmarAvisoFase($aviso[0]['evento_id'], true);
check(revisarAvisosFase() === [], 'confirmado el envío, no se repite');

seccion('Fase 3: pieza final con KV y texto congelado');
check(str_contains((string) errorDe(static fn () => producirPiezaFinal($A, $lid, $autorBeto)), 'administrador'), 'un miembro no produce la pieza final');
// Alteración del texto por fuera del flujo (simula una edición directa en la base): la Fase 3 la detecta y se niega.
$orig = (string) valor('SELECT estructura FROM oferta_propuesta_versiones WHERE propuesta_id = ? AND version = 5', [$p['id']]);
$mod = json_decode($orig, true);
$mod['redaccion']['resumen'] .= ' Texto agregado sin revisión.';
$db->prepare('UPDATE oferta_propuesta_versiones SET estructura = ? WHERE propuesta_id = ? AND version = 5')->execute([json_encode($mod, JSON_UNESCAPED_UNICODE), $p['id']]);
check(str_contains((string) errorDe(static fn () => producirPiezaFinal($A, $lid, $autor)), 'no es idéntico al aprobado'), 'si el texto difiere del validado (hash), no se produce la pieza final');
$db->prepare('UPDATE oferta_propuesta_versiones SET estructura = ? WHERE propuesta_id = ? AND version = 5')->execute([$orig, $p['id']]);
$fin = producirPiezaFinal($A, $lid, $autor);
check($fin['flujo']['fase'] === 3 && $fin['final']['hash_final'] === $fin['final']['hash_aprobado'] && $fin['final']['hash_aprobado'] === $val['texto_sha256']
    && $fin['final']['kv'] === KV_OFICIAL['clave'], 'con validación registrada pasa a la Fase 3; hash final = hash aprobado = hash validado');
check($fin['final']['verificacion']['faltan_pptx'] === [] && $fin['final']['verificacion']['faltan_html'] === [] && $fin['final']['verificacion']['parrafos'] >= 8,
    'cada párrafo aprobado aparece íntegro en el PPT final y en la página final');
$vf = versionComercial($A, $p['id'], 5);
$opc = opcionesRenderFinal($p, $val);
$txtFinal = textoDePptx(pptxPropuestaComercial($vf['estructura'], $opc));
check(str_contains($txtFinal, 'Versión final v5') && str_contains($txtFinal, 'Validada por Marta Cliente') && !str_contains($txtFinal, 'BORRADOR sin aprobar'),
    'el PPT final lleva el sello de versión final y quién validó y cuándo');
$largo = $vf['estructura'];
$largo['criterios'][0]['argumento'] = str_repeat('Argumento largo que no se debe recortar. ', 20);
check(str_contains(str_replace("\n", ' ', textoDePptx(pptxPropuestaComercial($largo, $opc))), normalizarTextoComparable(trim($largo['criterios'][0]['argumento'])))
    && !str_contains(str_replace("\n", ' ', textoDePptx(pptxPropuestaComercial($largo, ['version' => 5]))), normalizarTextoComparable(trim($largo['criterios'][0]['argumento']))),
    'en la pieza final el texto no se recorta (en el PPT de trabajo sí se resume)');
check(str_contains((string) errorDe(static fn () => iterarPropuestaConIA($A, $lid, 'hazla más corta', $autor)), 'congelado'), 'en la Fase 3 el texto está congelado: no se itera');
$enF = crearEnlacePropuesta($A, $p['id'], 5, 7, $autor);
$pf = pagina('propuesta.php', 0, ['publico' => true, 'get' => ['t' => $enF['token']]]);
check($pf['status'] === 200 && str_contains($pf['cuerpo'], 'propuesta-vivo.css') && str_contains($pf['cuerpo'], 'Versión final') && str_contains($pf['cuerpo'], 'Validada por Marta Cliente')
    && str_contains($pf['cuerpo'], 'Fase 3'), 'el enlace en vivo de la versión final se ve con el KV oficial, la fase y quién validó');
$ppt = pagina('propuesta_pptx.php', $ana['id'], ['get' => ['codigo' => '7001-1-LE26', 'final' => '1']]);
check($ppt['status'] === 200 && str_starts_with($ppt['cuerpo'], 'PK'), 'el panel entrega el PPT final');

seccion('Reabrir: volver a una fase anterior queda registrado y exige validar de nuevo');
check(str_contains((string) errorDe(static fn () => volverAFase($A, $lid, 1, '', $autor)), 'por qué'), 'volver exige un motivo');
check(str_contains((string) errorDe(static fn () => volverAFase($A, $lid, 1, 'Cambio de alcance', $autorBeto)), 'administrador'), 'reabrir la pieza final es de administradores');
$vu = volverAFase($A, $lid, 2, 'El cliente pidió revisar condiciones', $autor);
check($vu['flujo']['fase'] === 2 && $vu['flujo']['validacion'] === null && $vu['flujo']['final'] === null && $vu['propuesta']['estado'] === 'en_revision'
    && (int) valor('SELECT vigente FROM propuesta_validaciones WHERE id = ?', [$val['id']]) === 0, 'volver de la 3 a la 2 anula la validación y la pieza final');
check(eventosFase($A, $p['id'])[0]['tipo'] === 'retroceso' && eventosFase($A, $p['id'])[0]['desde'] === 3, 'el retroceso queda registrado con su motivo');
$ppt2 = pagina('propuesta_pptx.php', $ana['id'], ['get' => ['codigo' => '7001-1-LE26', 'final' => '1']]);
check($ppt2['status'] === 404, 'sin pieza final vigente, el PPT final no se entrega');
check(str_contains((string) errorDe(static fn () => producirPiezaFinal($A, $lid, $autor)), 'falta una validación'), 'para volver a la Fase 3 hay que validar de nuevo');

seccion('Panel: fase visible, iterar, validar, producir y aislamiento');
volverAFase($A, $lid, 1, 'Ajustar redacción', $autor);
$vista = pagina('propuesta_comercial.php', $ana['id'], ['get' => ['codigo' => '7001-1-LE26']]);
check($vista['status'] === 200 && str_contains($vista['cuerpo'], 'Fase 1 · Borrador e iteración con IA') && str_contains($vista['cuerpo'], 'Pedir cambio a la IA')
    && str_contains($vista['cuerpo'], 'Rondas (control de cambios)') && str_contains($vista['cuerpo'], 'Volver a esta ronda'), 'la página muestra la fase, el pedido a la IA y el historial de rondas');
$it = pagina('oferta_accion.php', $beto['id'], ['metodo' => 'POST', 'post' => ['codigo' => '7001-1-LE26', 'accion' => 'iterar_ia', 'instruccion' => 'tono más formal', 'volver_a' => 'comercial']]);
$pa = propuestaComercial($A, $lid);
check(str_contains(flashes($it), 'Ronda ') && rondasPropuesta($A, $pa['id'])[0]['instruccion'] === 'tono más formal', 'en el panel un miembro también puede iterar (Fase 1)');
pagina('oferta_accion.php', $ana['id'], ['metodo' => 'POST', 'post' => ['codigo' => '7001-1-LE26', 'accion' => 'a_validacion', 'enlace_cliente' => '1', 'dias' => '3', 'volver_a' => 'comercial']]);
check(flujoPropuesta($A, propuestaComercial($A, $lid))['fase'] === 2, 'el panel envía a validación');
$mq = pagina('propuesta_maqueta.php', $ana['id'], ['get' => ['codigo' => '7001-1-LE26']]);
check($mq['status'] === 200 && str_contains($mq['cuerpo'], 'propuesta-maqueta.css') && str_contains($mq['cuerpo'], 'Guardar como PDF'), 'la maqueta del panel es HTML sobrio imprimible a PDF');
$vb = pagina('oferta_accion.php', $beto['id'], ['metodo' => 'POST', 'post' => ['codigo' => '7001-1-LE26', 'accion' => 'validar', 'decision' => 'aprobada', 'volver_a' => 'comercial']]);
check(str_contains(flashes($vb), 'administrador') && flujoPropuesta($A, propuestaComercial($A, $lid))['validacion'] === null, 'en el panel un miembro no valida');
pagina('oferta_accion.php', $ana['id'], ['metodo' => 'POST', 'post' => ['codigo' => '7001-1-LE26', 'accion' => 'validar', 'decision' => 'aprobada', 'volver_a' => 'comercial']]);
$pr = pagina('oferta_accion.php', $ana['id'], ['metodo' => 'POST', 'post' => ['codigo' => '7001-1-LE26', 'accion' => 'producir_final', 'volver_a' => 'comercial']]);
check(str_contains(flashes($pr), 'Pieza final lista') && flujoPropuesta($A, propuestaComercial($A, $lid))['fase'] === 3, 'el admin valida y produce la pieza final desde el panel');
$avisos = revisarAvisosFase();
check($avisos === [], 'quien produce la final desde el panel y es quien envió la maqueta no recibe aviso de sí mismo');
$carpeta = pagina('oferta.php', $ana['id'], ['get' => ['codigo' => '7001-1-LE26']]);
check(str_contains($carpeta['cuerpo'], 'Fase 3 · Pieza final con KV oficial'), 'la carpeta de oferta muestra la fase');
$ajena = pagina('oferta_accion.php', $zoe['id'], ['metodo' => 'POST', 'post' => ['codigo' => '7001-1-LE26', 'accion' => 'volver_fase', 'hacia' => '1', 'motivo' => 'intrusión']]);
check(flujoPropuesta($A, propuestaComercial($A, $lid))['fase'] === 3, 'otra empresa no cambia la fase de una propuesta ajena');

seccion('API para el agente de WhatsApp');
$g = api('propuesta_comercial.php', $keyAna, ['get' => ['codigo' => '7001-1-LE26']]);
check(($g['ok'] ?? false) && $g['data']['fases']['fase'] === 3 && $g['data']['fases']['pieza_final']['texto_identico_al_aprobado'] === true && count($g['data']['fases']['rondas']) >= 5,
    'GET trae la fase, la pieza final y las rondas con sus notas');
$gz = api('propuesta_comercial.php', $keyZoe, ['get' => ['codigo' => '7001-1-LE26']]);
check(!($gz['ok'] ?? false) || (array_key_exists('propuesta', $gz['data']['fases']) && $gz['data']['fases']['propuesta'] === null && !str_contains(json_encode($gz), 'Marta')), 'otra empresa no ve las fases de la propuesta ajena');
$vfa = api('propuesta_comercial_accion.php', $keyAna, ['metodo' => 'POST', 'cuerpo' => ['codigo' => '7001-1-LE26', 'accion' => 'volver_fase', 'hacia' => 1, 'motivo' => 'Nueva ronda por WhatsApp']]);
$ita = api('propuesta_comercial_accion.php', $keyAna, ['metodo' => 'POST', 'cuerpo' => ['codigo' => '7001-1-LE26', 'accion' => 'iterar', 'instruccion' => 'refuerza la experiencia en obras viales']]);
check(($vfa['ok'] ?? false) && ($ita['ok'] ?? false) && str_contains($ita['data']['ronda']['nota'], 'Reforcé'), 'POST volver_fase e iterar (ronda con nota)');
$av = api('propuesta_comercial_accion.php', $keyAna, ['metodo' => 'POST', 'cuerpo' => ['codigo' => '7001-1-LE26', 'accion' => 'a_validacion', 'dias' => 7]]);
check(($av['ok'] ?? false) && str_starts_with($av['data']['url'], 'https://') && !str_contains($av['data']['url'], 'localhost') && $av['data']['enlace']['proposito'] === 'validacion'
    && $av['data']['fase']['fase'] === 2, 'POST a_validacion pasa a la Fase 2 y entrega la URL pública HTTPS del enlace de validación');
$fa = api('propuesta_comercial_accion.php', $keyAna, ['metodo' => 'POST', 'cuerpo' => ['codigo' => '7001-1-LE26', 'accion' => 'final']]);
check(!($fa['ok'] ?? true) && str_contains((string) $fa['error']['mensaje'], 'validación APROBADA'), 'POST final sin validación se bloquea');
$vl = api('propuesta_comercial_accion.php', $keyAna, ['metodo' => 'POST', 'cuerpo' => ['codigo' => '7001-1-LE26', 'accion' => 'validar', 'decision' => 'aprobada']]);
$fa = api('propuesta_comercial_accion.php', $keyAna, ['metodo' => 'POST', 'cuerpo' => ['codigo' => '7001-1-LE26', 'accion' => 'final']]);
check(($vl['ok'] ?? false) && ($fa['ok'] ?? false) && str_starts_with((string) $fa['data']['url'], 'https://') && $fa['data']['fase']['fase'] === 3,
    'POST validar + final: Fase 3 y URL pública de la pieza final');
$fz = api('propuesta_comercial_accion.php', $keyZoe, ['metodo' => 'POST', 'cuerpo' => ['codigo' => '7001-1-LE26', 'accion' => 'volver_fase', 'hacia' => 1, 'motivo' => 'ajena']]);
check(!($fz['ok'] ?? true) && flujoPropuesta($A, propuestaComercial($A, $lid))['fase'] === 3, 'la key de otra empresa no toca la propuesta');
$s1 = api('agente_wa_comercial.php', null, ['metodo' => 'POST', 'cuerpo' => ['accion' => 'revisar_avisos_fase'], 'cabeceras' => ['Authorization' => 'Bearer ' . FASES_WA_TOKEN]]);
check(($s1['ok'] ?? false) && is_array($s1['data']['avisos']), 'el servicio del agente expone los avisos de fase pendientes (con token)');
$s2 = api('agente_wa_comercial.php', null, ['metodo' => 'POST', 'cuerpo' => ['accion' => 'revisar_avisos_fase']]);
check(!($s2['ok'] ?? true), 'sin el token del agente, no');

seccion('Aviso de pieza final lista (URL pública, nunca localhost)');
// Beto crea el enlace de validación de otra licitación y Ana produce la final: se le avisa a Beto con su enlace.
$db->prepare('UPDATE usuarios SET whatsapp_phone = ?, whatsapp_activo = 1 WHERE id = ?')->execute(['56922222222', $beto['id']]);
registrarConsentimientoWa($A, $beto['id'], '56922222222', 'opt_in', 'test');
$pf2 = propuestaComercial($A, $lid);
volverAFase($A, $lid, 2, 'Reenviar a Beto', $autor);
crearEnlaceValidacion($A, propuestaComercial($A, $lid), 7, $autorBeto);
registrarValidacion($A, $pf2['id'], 'aprobada', ['tipo' => 'interno'], $autor);
producirPiezaFinal($A, $lid, $autor);
$avs = revisarAvisosFase();
check(count($avs) === 1 && $avs[0]['numero'] === '56922222222' && str_contains($avs[0]['mensaje'], 'pieza final') && preg_match('~https://licitapp-pruebas\.example\.test/propuesta\.php\?t=[A-Za-z0-9_-]{43}~', $avs[0]['mensaje'])
    && !str_contains($avs[0]['mensaje'], 'localhost'), 'se arma el aviso de pieza final lista con la URL pública vigente');
$avs2 = revisarAvisosFase();
check($avs2[0]['mensaje'] === $avs[0]['mensaje'], 'un reintento reusa el mismo enlace (no crea otro)');
confirmarAvisoFase($avs[0]['evento_id'], true);
check(revisarAvisosFase() === [], 'confirmado, no se repite');

terminar();
