<?php
/**
 * El agente (Claude) trabajando por la API con una key personal: lee el seguimiento, la carpeta de oferta y las
 * tareas; completa la carpeta citando las bases, cambia ítems, mueve el estado (postulada/ganada/perdida solo con
 * confirmación), crea y cierra tareas (idempotente) y registra notas. Todo a nombre de la persona dueña de la key,
 * en la bitácora; aislado por empresa; con registro de llamadas; y la key deja de servir si la persona pierde acceso.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/api_auth.php';
require_once __DIR__ . '/../config/ofertas.php';
require_once __DIR__ . '/../config/cuentas.php';

limpiarBase();
$db = getDB();

function api(string $ruta, ?string $key, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_endpoint.php') . ' ' . escapeshellarg($ruta) . ' '
        . escapeshellarg(json_encode(['key' => $key] + $opciones)));
    return json_decode((string) $salida, true) ?: ['ok' => false, 'error' => ['codigo' => 'respuesta_invalida', 'mensaje' => (string) $salida]];
}
$post = static fn (string $ruta, string $key, array $cuerpo, array $cabeceras = []): array => api($ruta, $key, ['metodo' => 'POST', 'cuerpo' => $cuerpo, 'cabeceras' => $cabeceras]);

function pagina(string $script, int $usuario, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_panel.php') . ' ' . escapeshellarg($script) . ' '
        . escapeshellarg(json_encode(['usuario' => $usuario] + $opciones)));
    return json_decode((string) $salida, true) ?: ['status' => 0, 'cuerpo' => (string) $salida, 'flashes' => []];
}

$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$beto = crearUsuario($cebra['id'], 'beto@cebra.test', 'Beto Rojas');
$otra = crearCuentaConPerfil('Otra agencia', perfilCebra());
$todos = array_keys(PERMISOS_API);
$claudeAna = emitirApiKey($cebra['id'], 'Claude de Ana', $todos, $ana['id']);
$soloLeer = emitirApiKey($cebra['id'], 'Solo lectura', PERMISOS_API_LECTURA, $ana['id']);
$claudeZoe = emitirApiKey($otra['id'], 'Claude de Zoe', $todos, crearUsuario($otra['id'], 'zoe@otra.test', 'Zoe', 'admin')['id']);
$cierre = date('Y-m-d 15:00:00', strtotime('+12 days'));
$db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, organismo_codigo, organismo_nombre, region, sector, moneda, monto_estimado,
        fecha_publicacion, fecha_cierre, criterios_evaluacion, huella, fuente_ultima, ingested_at)
    VALUES ('1234-56-LE26', 'Campaña de difusión 2027', 5, 'Publicada', '5001', 'I MUNICIPALIDAD DE ALFA', 'Región de Valparaíso', 'Municipalidades', 'CLP', 30000000,
        NOW() - INTERVAL 3 DAY, ?, 'PRECIO ; EXPERIENCIA', 'h', 'api', NOW())")->execute([$cierre]);

seccion('Keys y permisos');
$r = $post('completar_oferta.php', $soloLeer, ['codigo' => '1234-56-LE26', 'resumen' => 'x']);
check(($r['error']['codigo'] ?? '') === 'permiso_insuficiente', 'sin cuentas:escribir no escribe');
$r = $post('completar_oferta.php', $cebra['key'], ['codigo' => '1234-56-LE26', 'resumen' => 'x']);
check(($r['error']['codigo'] ?? '') === 'permiso_insuficiente', 'la key de la empresa (sin persona) tampoco');
check(api('seguimiento.php', $soloLeer)['ok'] && api('oferta.php', $soloLeer, ['get' => ['codigo' => '1234-56-LE26']])['ok'], 'pero lee seguimiento y carpetas');

seccion('Completar la carpeta');
$r = $post('completar_oferta.php', $claudeAna, [
    'codigo' => '1234-56-LE26', 'resumen' => 'Campaña anual en radio y redes, 12 meses.', 'recomendacion' => 'postular', 'recomendacion_motivo' => 'Nuestro rubro.',
    'monto_oferta' => 27500000, 'garantia_seriedad_monto' => 500000, 'garantia_seriedad_vence' => date('Y-m-d', strtotime('+90 days')),
    'requisitos' => [
        ['titulo' => 'Declaración jurada de deudas laborales', 'tipo' => 'administrativo', 'excluyente' => true, 'responsable' => 'Beto', 'fuente_archivo' => 'Bases.pdf', 'fuente_pagina' => '8'],
        ['titulo' => 'Garantía de seriedad', 'tipo' => 'garantia', 'excluyente' => true, 'responsable' => 'ana@cebra.test', 'fuente_archivo' => 'Bases.pdf', 'fuente_pagina' => '12'],
    ],
    'criterios' => [['titulo' => 'Oferta económica', 'ponderacion' => 60, 'autoevaluacion' => 80], ['titulo' => 'Experiencia', 'ponderacion' => 40, 'autoevaluacion' => 50]],
    'fechas' => [['titulo' => 'Plazo de preguntas', 'tipo' => 'preguntas', 'fecha' => date('Y-m-d 18:00', strtotime('+2 days'))]],
    'riesgos' => [['titulo' => 'Multas del 2 % diario', 'tipo' => 'alto']],
    'crear_tareas' => true,
]);
check($r['ok'] && $r['data']['resultado']['creados'] === 6 && $r['data']['resultado']['tareas'] === 2 && $r['data']['carpeta']['resumen_carpeta']['puntaje_estimado'] == 68.0,
    'completa datos, ítems y tareas, y devuelve la carpeta con el puntaje estimado');
$carpeta = $r['data']['carpeta'];
check($carpeta['estado'] === 'interesa' && $carpeta['requisitos'][0]['responsable'] === 'Beto Rojas' && $carpeta['requisitos'][0]['fuente']['pagina'] === '8'
    && $carpeta['tareas_pendientes'][0]['creada_por_claude'], 'resuelve responsables por nombre o correo, guarda la cita y deja la licitación en Seguimiento');
$l = licitacionDeOferta($cebra['id'], '1234-56-LE26');
$act = bitacoraOferta($cebra['id'], $l['id'], 100);
check(count(array_filter($act, static fn (array $a): bool => $a['origen'] === 'claude' && (int) $a['usuario_id'] === $ana['id'] && (int) $a['api_key_id'] > 0)) >= 10,
    'todo queda en la bitácora como Claude, a nombre de Ana y con la key');
$r = $post('completar_oferta.php', $claudeAna, ['codigo' => '1234-56-LE26', 'requisitos' => [['titulo' => 'Garantía de seriedad', 'responsable' => 'Pedro Nadie']]]);
check(($r['error']['codigo'] ?? '') === 'datos_invalidos' && str_contains($r['error']['mensaje'], 'Ana Pérez'), 'una persona desconocida responde con el equipo');
check(($post('completar_oferta.php', $claudeAna, ['codigo' => 'NO-EXISTE-9', 'resumen' => 'x'])['error']['codigo'] ?? '') === 'no_indexada', 'una licitación fuera del índice responde 404');

seccion('Ítems, estado y tareas');
$garantia = array_values(array_filter($carpeta['requisitos'], static fn (array $i): bool => $i['titulo'] === 'Garantía de seriedad'))[0];
$r = $post('item_oferta.php', $claudeAna, ['codigo' => '1234-56-LE26', 'item_id' => $garantia['id'], 'estado' => 'listo']);
check($r['ok'] && $r['data']['item']['estado'] === 'listo' && $r['data']['item']['tarea']['estado'] === 'hecha', 'marcar un requisito listo cierra su tarea');
check(($post('item_oferta.php', $claudeZoe, ['codigo' => '1234-56-LE26', 'item_id' => $garantia['id'], 'estado' => 'pendiente'])['error']['codigo'] ?? '') === 'item_no_encontrado',
    'otra empresa no toca mis ítems');
$r = $post('estado_licitacion.php', $claudeAna, ['codigo' => '1234-56-LE26', 'estado' => 'postulada']);
check(($r['error']['codigo'] ?? '') === 'confirmacion_requerida' && decisionDe($cebra['id'], $l['id'])['seguimiento'] === 'interesa', 'postulada sin confirmar responde 409');
check($post('estado_licitacion.php', $claudeAna, ['codigo' => '1234-56-LE26', 'estado' => 'preparando'])['ok'] && decisionDe($cebra['id'], $l['id'])['seguimiento'] === 'preparando',
    'preparando no necesita confirmación');
$r = $post('estado_licitacion.php', $claudeAna, ['codigo' => '1234-56-LE26', 'estado' => 'postulada', 'confirmado' => true]);
check($r['ok'] && $r['data']['antes'] === 'preparando' && decisionDe($cebra['id'], $l['id'])['seguimiento'] === 'postulada', 'con confirmado, la marca postulada');
$r = $post('tarea.php', $claudeAna, ['titulo' => 'Llamar a la notaría', 'fecha' => date('Y-m-d', strtotime('+1 day')), 'licitacion' => '1234-56-LE26', 'responsable' => 'Beto'], ['Idempotency-Key' => 't-1']);
$otraVez = $post('tarea.php', $claudeAna, ['titulo' => 'Llamar a la notaría', 'licitacion' => '1234-56-LE26'], ['Idempotency-Key' => 't-1']);
check($r['ok'] && $r['data']['creada'] && !$otraVez['data']['creada'] && $otraVez['data']['tarea']['id'] === $r['data']['tarea']['id']
    && $r['data']['tarea']['responsable'] === 'Beto Rojas', 'crea una tarea, idempotente, con responsable por nombre');
$r = $post('tarea.php', $claudeAna, ['id' => $r['data']['tarea']['id'], 'estado' => 'hecha', 'resultado' => 'Firmada']);
check($r['ok'] && $r['data']['tarea']['estado'] === 'hecha' && $r['data']['tarea']['resultado'] === 'Firmada', 'y la cierra con su resultado');
check(($post('tarea.php', $claudeZoe, ['id' => $r['data']['tarea']['id'], 'estado' => 'cancelada'])['error']['codigo'] ?? '') === 'tarea_no_encontrada', 'otra empresa no ve mis tareas');
$r = api('tareas.php', $claudeAna, ['get' => ['mias' => '1', 'vista' => 'hechas']]);
check($r['ok'] && $r['data']['tareas'] !== [] && count(array_filter($r['data']['tareas'], static fn (array $t): bool => $t['responsable'] !== 'Ana Pérez')) === 0, 'ver_tareas: las mías');
$r = api('tareas.php', $claudeAna, ['get' => ['licitacion' => '1234-56-LE26', 'vista' => 'hechas']]);
check($r['ok'] && in_array('Llamar a la notaría', array_column($r['data']['tareas'], 'titulo'), true), 'y las hechas de una licitación');
$r = api('seguimiento.php', $claudeAna);
check($r['ok'] && $r['data']['licitaciones'][0]['codigo'] === '1234-56-LE26' && $r['data']['licitaciones'][0]['requisitos_listos'] === 1 && in_array('Beto Rojas', $r['data']['equipo'], true),
    'ver_seguimiento: cómo va cada oferta y el equipo');
check(api('seguimiento.php', $claudeZoe)['data']['total'] === 0 && api('oferta.php', $claudeZoe, ['get' => ['codigo' => '1234-56-LE26']])['data']['requisitos'] === [],
    'otra empresa ve la licitación (es pública) pero no mi carpeta');

seccion('Panel y acceso');
$deshacer = array_values(array_filter(bitacoraOferta($cebra['id'], $l['id'], 200), static fn (array $a): bool => $a['entidad'] === 'licitacion' && $a['despues'] === 'postulada'))[0];
check(str_contains(deshacerActividad($cebra['id'], (int) $deshacer['id'], $ana), 'Preparando'), 'lo que hizo el agente se deshace desde el panel');
$llamadas = $db->query("SELECT endpoint, status FROM api_registro WHERE account_id = {$cebra['id']}")->fetchAll();
check(in_array(['endpoint' => 'estado_licitacion.php', 'status' => 409], array_map(static fn (array $x): array => ['endpoint' => $x['endpoint'], 'status' => (int) $x['status']], $llamadas), true),
    'cada llamada queda registrada con su resultado');
seccion('Notas desde la licitación');
$r = $post('registrar_nota.php', $claudeAna, ['licitacion' => '1234-56-LE26', 'tipo' => 'debrief', 'titulo' => 'Debrief']);
check(($r['error']['codigo'] ?? '') === 'cuenta_no_encontrada' && str_contains($r['error']['mensaje'], 'no es cuenta objetivo'), 'sin cuenta objetivo, la nota de una licitación se rechaza explicando por qué');
guardarCuenta($cebra['id'], '5001', [], $ana['id']);
$r = $post('registrar_nota.php', $claudeAna, ['licitacion' => '1234-56-LE26', 'tipo' => 'debrief', 'titulo' => 'Debrief: precio alto'], ['Idempotency-Key' => 'n-1']);
check($r['ok'] && $r['data']['registro']['licitacion'] === '1234-56-LE26' && $r['data']['registro']['tipo'] === 'debrief', 'con el comprador como cuenta objetivo, va a su expediente con la licitación');

seccion('Conexiones en el panel');
$keysDe = static fn (int $usuarioId): array => $db->query('SELECT id, usuario_id, permisos, revoked_at FROM api_keys WHERE usuario_id = ' . $usuarioId . ' ORDER BY id')->fetchAll();
$todasLasKeys = static fn (): int => (int) $db->query('SELECT COUNT(*) FROM api_keys')->fetchColumn();
$r = pagina('conexion.php', $beto['id']);
check($r['status'] === 200 && str_contains($r['cuerpo'], 'Trabajar a tu nombre') && str_contains($r['cuerpo'], 'completar_oferta') && str_contains($r['cuerpo'], 'preparar_oferta')
    && !str_contains($r['cuerpo'], 'Ninguno de estos permisos permite modificar datos') && !str_contains($r['cuerpo'], 'name="para" value="empresa"'),
    'un miembro ve qué puede hacer Claude, también escribir, y solo puede crear keys personales');
check(preg_match('#value="cuentas:escribir">#', $r['cuerpo']) === 1 && preg_match('#value="cuentas:leer" checked#', $r['cuerpo']) === 1, 'la escritura viene desmarcada por defecto');
$r = pagina('conexion.php', $beto['id'], ['metodo' => 'POST', 'post' => ['accion' => 'crear', 'nombre' => 'Claude de Beto', 'para' => 'personal', 'permisos' => ['cuentas:leer', 'cuentas:escribir']]]);
$kb = $keysDe($beto['id']);
check(str_contains($r['cuerpo'], 'Key creada') && count($kb) === 1 && json_decode($kb[0]['permisos'], true) === ['cuentas:leer', 'cuentas:escribir'], 'un miembro crea su key personal con escritura');
preg_match('#id="key-nueva"[^>]*>(lk_[0-9a-f]+)<#', $r['cuerpo'], $m);
check(!empty($m[1]) && $post('tarea.php', $m[1], ['titulo' => 'Revisar anexos'])['data']['tarea']['responsable'] === 'Beto Rojas', 'y Claude trabaja a su nombre con ella');
$antes = $todasLasKeys();
$r = pagina('conexion.php', $beto['id'], ['metodo' => 'POST', 'post' => ['accion' => 'crear', 'para' => 'empresa', 'permisos' => ['cuentas:leer']]]);
check($todasLasKeys() === $antes && str_contains(json_encode($r['flashes'], JSON_UNESCAPED_UNICODE), 'Solo un administrador'), 'un miembro no crea keys de la empresa');
$r = pagina('conexion.php', $ana['id'], ['metodo' => 'POST', 'post' => ['accion' => 'crear', 'para' => 'empresa', 'permisos' => ['cuentas:leer', 'cuentas:escribir']]]);
check($todasLasKeys() === $antes && str_contains(json_encode($r['flashes'], JSON_UNESCAPED_UNICODE), 'debe ser personal'), 'una key de la empresa no puede escribir');
pagina('conexion.php', $ana['id'], ['metodo' => 'POST', 'post' => ['accion' => 'crear', 'para' => 'empresa', 'permisos' => ['licitaciones:leer']]]);
check($todasLasKeys() === $antes + 1 && $db->query('SELECT usuario_id FROM api_keys ORDER BY id DESC LIMIT 1')->fetchColumn() === null, 'el administrador crea una de la empresa, sin persona');
$deAna = (int) $db->query("SELECT id FROM api_keys WHERE usuario_id = {$ana['id']} ORDER BY id LIMIT 1")->fetchColumn();
$r = pagina('conexion.php', $beto['id'], ['metodo' => 'POST', 'post' => ['accion' => 'revocar', 'id' => $deAna]]);
check($db->query("SELECT revoked_at FROM api_keys WHERE id = $deAna")->fetchColumn() === null && str_contains(json_encode($r['flashes'], JSON_UNESCAPED_UNICODE), 'tus propias keys'), 'un miembro no revoca keys ajenas');
pagina('conexion.php', $beto['id'], ['metodo' => 'POST', 'post' => ['accion' => 'revocar', 'id' => $kb[0]['id']]]);
check($keysDe($beto['id'])[0]['revoked_at'] !== null, 'pero sí las suyas');
$r = pagina('conexion.php', $ana['id']);
check(str_contains($r['cuerpo'], 'Actividad de Claude') && str_contains($r['cuerpo'], '<code>registrar_nota</code>') && str_contains($r['cuerpo'], '<span class="pill ambar">409</span>')
    && str_contains($r['cuerpo'], 'oferta.php?codigo=1234-56-LE26#bitacora') && str_contains($r['cuerpo'], 'Claude (Ana Pérez)'), 'el administrador ve las llamadas y los cambios de Claude, con dónde deshacerlos');
$r = pagina('conexion.php', $beto['id']);
check(str_contains($r['cuerpo'], 'Claude (Beto Rojas)') && !str_contains($r['cuerpo'], 'Claude (Ana Pérez)'), 'un miembro ve solo la actividad de sus conexiones');

$db->prepare('UPDATE usuarios SET activo = 0 WHERE id = ?')->execute([$ana['id']]);
check((api('seguimiento.php', $claudeAna)['error']['codigo'] ?? '') === 'credenciales_invalidas', 'la key personal deja de funcionar si la persona pierde el acceso');

terminar();
