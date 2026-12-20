<?php
/**
 * Expediente de cuenta: contactos, registros con versiones y anulación con motivo, ventana de silencio para los
 * contactos con el organismo, documentos (formato, tamaño, sha256, aislamiento y descarga), bitácora de toda acción
 * con su autor, perfil de evaluación del comprador, la corrección de las tareas sugeridas y las pestañas del panel.
 */

putenv('EXPEDIENTES_DIR=' . sys_get_temp_dir() . '/licitapp_tests_expedientes_' . getmypid());
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/tareas.php';
require_once __DIR__ . '/../config/senales.php';

limpiarBase();
$db = getDB();

function pagina(string $script, int $usuario, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_panel.php') . ' ' . escapeshellarg($script) . ' '
        . escapeshellarg(json_encode(['usuario' => $usuario] + $opciones)));
    return json_decode((string) $salida, true) ?: ['status' => 0, 'cuerpo' => (string) $salida, 'flashes' => []];
}
$sinAvisos = static fn (array $p): bool => $p['status'] === 200 && !preg_match('/(Warning|Notice|Deprecated|Fatal error)\b/', $p['cuerpo']);
$filas = static fn (string $sql, array $p = []): array => (static function () use ($db, $sql, $p): array {
    $st = $db->prepare($sql);
    $st->execute($p);
    return $st->fetchAll();
})();

$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$beto = crearUsuario($cebra['id'], 'beto@cebra.test', 'Beto Rojas');
$otra = crearCuentaConPerfil('Otra agencia', perfilCebra());
$zoe = crearUsuario($otra['id'], 'zoe@otra.test', 'Zoe', 'admin');
$autorAna = ['usuario_id' => $ana['id'], 'api_key_id' => null, 'origen' => 'panel'];

// Alfa: seis licitaciones del rubro con criterios publicados. Beta: una publicada hace 5 días y abierta (silencio).
$licitacion = static function (string $codigo, string $org, string $nombreOrg, string $publicada, int $estado, ?string $criterios = null) use ($db, $cebra): int {
    $db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, organismo_codigo, organismo_nombre, region, sector, moneda,
            fecha_publicacion, fecha_cierre, criterios_evaluacion, huella, fuente_ultima, ingested_at)
        VALUES (?, ?, ?, ?, ?, ?, 'Región de Valparaíso', 'Municipalidades', 'CLP', ?, ?, ?, ?, 'zip', NOW())")
        ->execute([$codigo, "Campaña $codigo", $estado, $estado === 5 ? 'Publicada' : 'Adjudicada', $org, $nombreOrg, $publicada,
            $estado === 5 ? date('Y-m-d H:i:s', strtotime('+10 days')) : $publicada, $criterios, sha1($codigo)]);
    $id = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO mercado_cuenta (account_id, licitacion_id, coincidencia) VALUES (?, ?, 60)')->execute([$cebra['id'], $id]);
    return $id;
};
foreach (range(1, 6) as $i) {
    $licitacion("A-$i", '5001', 'I MUNICIPALIDAD DE ALFA', date('Y-m-d', strtotime("-$i months")), 8,
        $i <= 4 ? 'PRECIO ; EXPERIENCIA DEL OFERENTE ; PROGRAMA DE INTEGRIDAD' : 'Oferta técnica ; Oferta económica');
}
$licitacion('B-1', '5002', 'HOSPITAL BETA', date('Y-m-d', strtotime('-5 days')), 5);

seccion('Bitácora de la cuenta');
$alfa = guardarCuenta($cebra['id'], '5001', ['nivel' => 1], $ana['id']);
$beta = guardarCuenta($cebra['id'], '5002', ['nivel' => 2], $ana['id']);
$act = static fn (int $cuentaId): array => actividadCuenta($cebra['id'], $cuentaId);
check($act($alfa['id'])[0]['accion'] === 'alta' && (int) $act($alfa['id'])[0]['usuario_id'] === $ana['id'], 'el alta de la cuenta queda con su autor');
guardarCuenta($cebra['id'], '5001', ['objetivo' => 'Ganar la campaña anual', 'meta_monto' => '12.000.000', 'responsable_id' => $beto['id']], $ana['id']);
$cambios = array_column(array_filter($act($alfa['id']), static fn (array $a): bool => $a['accion'] === 'cambio'), 'campo');
check(in_array('objetivo', $cambios, true) && in_array('meta_monto', $cambios, true) && in_array('responsable_id', $cambios, true), 'cada campo cambiado queda en la bitácora');
$j = crearTarea($cebra['id'], ['cuenta_id' => $alfa['id'], 'titulo' => 'Investigar la cuenta', 'fecha' => date('Y-m-d', strtotime('+3 days'))], $autorAna);
actualizarTarea($cebra['id'], $j['id'], ['titulo' => 'Revisar su ficha y su gasto', 'detalle' => 'Antes de la reunión'], autorUsuario($beto['id']));
$j = tareaPorId($cebra['id'], $j['id']);
check($j['titulo'] === 'Revisar su ficha y su gasto' && $j['detalle'] === 'Antes de la reunión', 'una tarea se puede editar (título y detalle)');
actualizarTarea($cebra['id'], $j['id'], ['estado' => 'hecha'], autorUsuario($beto['id']));
$deTarea = array_filter($act($alfa['id']), static fn (array $a): bool => $a['entidad'] === 'tarea');
check(count($deTarea) === 4 && in_array('hecha', array_column($deTarea, 'accion'), true) && (int) array_values($deTarea)[0]['usuario_id'] === $beto['id'],
    'crear, editar y cerrar una tarea queda en la bitácora con quien lo hizo');
archivarCuenta($cebra['id'], '5002', $ana['id']);
$db->exec("UPDATE cuentas_objetivo SET etapa_desde = NOW() - INTERVAL 200 DAY WHERE organismo_codigo = '5002'");
$beta = guardarCuenta($cebra['id'], '5002', [], $ana['id']);
check(in_array('archivada', array_column($act($beta['id']), 'accion'), true) && in_array('reactivada', array_column($act($beta['id']), 'accion'), true)
    && strtotime($beta['etapa_desde']) > time() - 60, 'archivar y reactivar quedan registrados, y la reactivación reinicia el tiempo en la etapa');
$s = crearSenal($cebra['id'], ['organismo' => '5001', 'titulo' => 'Campaña de verano'], $ana['id']);
cambiarEstadoSenal($cebra['id'], $s['id'], 'descartada', $beto['id']);
check(count(array_filter($act($alfa['id']), static fn (array $a): bool => $a['entidad'] === 'senal')) === 2, 'crear y descartar una señal queda en la bitácora de la cuenta');

seccion('Contactos');
$k = guardarContacto($cebra['id'], $alfa['id'], ['nombre' => 'Carla Muñoz', 'cargo' => 'Jefa de Comunicaciones', 'rol' => 'requirente', 'email' => 'Carla@Alfa.test'], $autorAna);
check($k['email'] === 'carla@alfa.test' && $k['rol'] === 'requirente' && $k['origen'] === 'panel', 'crea el contacto con su rol y el correo normalizado');
foreach ([['nombre' => ''], ['nombre' => 'X', 'email' => 'no-es-correo'], ['nombre' => 'X', 'rol' => 'jefe']] as $malo) {
    try {
        guardarContacto($cebra['id'], $alfa['id'], $malo, $autorAna);
        check(false, 'valida el contacto: ' . json_encode($malo));
    } catch (InvalidArgumentException) {
        check(true, 'valida el contacto: ' . json_encode($malo, JSON_UNESCAPED_UNICODE));
    }
}
guardarContacto($cebra['id'], $alfa['id'], ['nombre' => 'Carla Muñoz', 'cargo' => 'Directora de Comunicaciones', 'rol' => 'decisor', 'email' => 'carla@alfa.test'], $autorAna, $k['id']);
check(count(array_filter($act($alfa['id']), static fn (array $a): bool => $a['entidad'] === 'contacto' && $a['accion'] === 'cambio')) === 2, 'editar registra cada campo cambiado');
check(contactoPorId($otra['id'], $k['id']) === null, 'otra empresa no ve el contacto');
try {
    guardarContacto($otra['id'], $alfa['id'], ['nombre' => 'Intruso'], ['usuario_id' => $zoe['id']]);
    check(false, 'otra empresa no agrega contactos a esta cuenta');
} catch (InvalidArgumentException) {
    check(true, 'otra empresa no agrega contactos a esta cuenta');
}
$k2 = guardarContacto($cebra['id'], $beta['id'], ['nombre' => 'Pedro Soto'], $autorAna);
desactivarContacto($cebra['id'], $k2['id'], $autorAna);
check(count(contactosCuenta($cebra['id'], $beta['id'])) === 0 && count(contactosCuenta($cebra['id'], $beta['id'], true)) === 1, 'desactivar no borra el contacto');

seccion('Registros');
$r = crearRegistro($cebra['id'], $alfa['id'], ['tipo' => 'reunion', 'titulo' => 'Reunión con Comunicaciones', 'cuerpo' => 'Quieren una campaña en marzo.',
    'ocurrido_at' => date('Y-m-d 10:30', strtotime('-1 day')), 'asistentes' => [(string) $k['id'], 'Ana Pérez (Cebra)'], 'es_lobby' => '1', 'referencia_lobby' => 'AT001'], $autorAna);
check($r['tipo'] === 'reunion' && count($r['asistentes']) === 2 && $r['asistentes'][0]['nombre'] === 'Carla Muñoz' && $r['es_lobby'] && $r['referencia_lobby'] === 'AT001',
    'la reunión guarda asistentes (contacto y nombre suelto) y la audiencia de lobby');
check($r['paso_a_contacto'] && cuentaPorId($cebra['id'], $alfa['id'])['etapa'] === 'contacto', 'el primer contacto registrado pasa la cuenta a «Primer contacto»');
$repetido = crearRegistro($cebra['id'], $alfa['id'], ['tipo' => 'nota', 'titulo' => 'Uno', 'idempotencia' => 'k-1'], $autorAna);
$otraVez = crearRegistro($cebra['id'], $alfa['id'], ['tipo' => 'nota', 'titulo' => 'Uno', 'idempotencia' => 'k-1'], $autorAna);
check(!$repetido['repetido'] && $otraVez['repetido'] && $otraVez['id'] === $repetido['id'], 'la misma clave de idempotencia no duplica el registro');
try {
    crearRegistro($cebra['id'], $alfa['id'], ['tipo' => 'nota', 'asistentes' => [(string) $k2['id']]], $autorAna);
    check(false, 'un asistente de otra cuenta se rechaza');
} catch (InvalidArgumentException) {
    check(true, 'un asistente de otra cuenta se rechaza');
}
try {
    crearRegistro($cebra['id'], $beta['id'], ['tipo' => 'llamada', 'titulo' => 'Llamada al hospital'], $autorAna);
    check(false, 'durante la ventana de silencio no se registra un contacto');
} catch (InvalidArgumentException $e) {
    check(str_contains($e->getMessage(), 'Ventana de silencio') && str_contains($e->getMessage(), 'B-1'), 'durante la ventana de silencio no se registra un contacto (y se dice por qué)');
}
$antes = crearRegistro($cebra['id'], $beta['id'], ['tipo' => 'reunion', 'titulo' => 'Reunión de marzo', 'ocurrido_at' => date('Y-m-d', strtotime('-30 days'))], $autorAna);
check($antes['id'] > 0, 'una reunión de antes de la publicación sí se documenta');
check(crearRegistro($cebra['id'], $beta['id'], ['tipo' => 'nota', 'titulo' => 'Pregunta en el foro'], $autorAna)['id'] > 0, 'una nota interna se registra aunque haya silencio');
try {
    crearRegistro($cebra['id'], $alfa['id'], ['tipo' => 'nota', 'ocurrido_at' => date('Y-m-d', strtotime('+3 days'))], $autorAna);
    check(false, 'no se registran hechos con fecha futura');
} catch (InvalidArgumentException) {
    check(true, 'no se registran hechos con fecha futura');
}
$editado = editarRegistro($cebra['id'], $r['id'], ['titulo' => 'Reunión con Comunicaciones (acta)', 'cuerpo' => 'Campaña en marzo; piden propuesta de valor.'], ['usuario_id' => $beto['id']]);
$version = $filas('SELECT * FROM cuenta_registros_versiones WHERE registro_id = ?', [$r['id']]);
check((int) $editado['versiones'] === 1 && $version[0]['titulo'] === 'Reunión con Comunicaciones' && (int) $version[0]['usuario_id'] === $beto['id'], 'editar guarda la versión anterior');
try {
    anularRegistro($cebra['id'], $r['id'], '  ', $autorAna);
    check(false, 'anular exige un motivo');
} catch (InvalidArgumentException) {
    check(true, 'anular exige un motivo');
}
$anulado = anularRegistro($cebra['id'], $repetido['id'], 'Duplicado', $autorAna);
check($anulado['anulado'] && $anulado['anulado_motivo'] === 'Duplicado' && registroPorId($cebra['id'], $repetido['id']) !== null, 'anular conserva el registro con su motivo');
check(registroPorId($otra['id'], $r['id']) === null, 'otra empresa no ve los registros');

seccion('Documentos');
$tmp = sys_get_temp_dir() . '/licitapp_doc_' . getmypid();
file_put_contents("$tmp.pdf", "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
file_put_contents("$tmp-falso.pdf", "esto es texto, no un PDF\n");
$doc = guardarDocumento($cebra['id'], $alfa['id'], "$tmp.pdf", 'Propuesta Alfa.pdf', ['tipo' => 'propuesta', 'licitacion' => 'A-1'], $autorAna, false);
check($doc['mime'] === 'application/pdf' && $doc['sha256'] === hash_file('sha256', "$tmp.pdf") && is_file(rutaDocumento($doc)) && $doc['licitacion_codigo'] === 'A-1',
    'guarda el PDF fuera de public, por su sha256 y enlazado a la licitación');
$copia = guardarDocumento($cebra['id'], $alfa['id'], "$tmp.pdf", 'Copia.pdf', [], $autorAna, false);
check($copia['id'] !== $doc['id'] && $copia['sha256'] === $doc['sha256'], 'el mismo contenido se guarda una vez y cada subida queda registrada');
foreach (["$tmp-falso.pdf" => 'un texto con extensión .pdf', "$tmp.pdf" => 'un formato no permitido'] as $ruta => $caso) {
    try {
        guardarDocumento($cebra['id'], $alfa['id'], $ruta, $caso === 'un formato no permitido' ? 'macro.exe' : 'falso.pdf', [], $autorAna, false);
        check(false, "rechaza $caso");
    } catch (InvalidArgumentException) {
        check(true, "rechaza $caso");
    }
}
$grande = fopen("$tmp-grande.pdf", 'w');
ftruncate($grande, MAX_BYTES_DOCUMENTO + 1);
fclose($grande);
try {
    guardarDocumento($cebra['id'], $alfa['id'], "$tmp-grande.pdf", 'grande.pdf', [], $autorAna, false);
    check(false, 'rechaza un archivo de más de 20 MB');
} catch (InvalidArgumentException $e) {
    check(str_contains($e->getMessage(), '20 MB'), 'rechaza un archivo de más de 20 MB');
}
try {
    guardarDocumento($cebra['id'], $alfa['id'], "$tmp.pdf", 'x.pdf', [], $autorAna, true);
    check(false, 'desde el panel solo acepta archivos subidos');
} catch (InvalidArgumentException) {
    check(true, 'desde el panel solo acepta archivos subidos');
}
$descarga = pagina('documento.php', $ana['id'], ['get' => ['id' => $doc['id']]]);
check($descarga['status'] === 200 && str_starts_with($descarga['cuerpo'], '%PDF'), 'el equipo descarga el documento');
check(pagina('documento.php', $zoe['id'], ['get' => ['id' => $doc['id']]])['status'] === 404, 'otra empresa no lo descarga');
anularDocumento($cebra['id'], $copia['id'], $autorAna);
check(pagina('documento.php', $ana['id'], ['get' => ['id' => $copia['id']]])['status'] === 404 && documentoPorId($cebra['id'], $copia['id'])['anulado'], 'un documento retirado ya no se descarga, pero queda');
array_map('unlink', glob("$tmp*"));

seccion('Perfil de evaluación del comprador');
$pe = perfilEvaluacionComprador($cebra['id'], '5001');
check($pe['licitaciones'] === 6 && $pe['alcance'] === 'rubro' && $pe['familias']['precio']['pct'] === 100 && $pe['familias']['integridad']['pct'] === 67
    && $pe['familias']['experiencia']['pct'] === 67 && $pe['familias']['tecnica']['pct'] === 33, 'cuenta en qué % de sus licitaciones aparece cada criterio');
check(array_key_first($pe['familias']) === 'precio', 'de más a menos frecuente');
check(perfilEvaluacionComprador($cebra['id'], '5002')['familias'] === [], 'sin criterios publicados no inventa nada');

seccion('Bitácora unificada');
$tareas = array_map('tiparTarea', $filas('SELECT * FROM tareas WHERE account_id = ? AND cuenta_id = ?', [$cebra['id'], $alfa['id']]));
$tipos = array_column(bitacoraCuenta($cebra['id'], cuentaPorId($cebra['id'], $alfa['id']), $tareas), 'tipo');
check(in_array('registro', $tipos, true) && in_array('documento', $tipos, true) && in_array('tarea', $tipos, true) && in_array('etapa', $tipos, true),
    'reúne registros, documentos, tareas y etapas');
check(array_unique(array_column(bitacoraCuenta($cebra['id'], cuentaPorId($cebra['id'], $alfa['id']), $tareas, ['registro']), 'tipo')) === ['registro'], 'y se filtra por tipo');

seccion('Tareas sugeridas');
$post = static fn (int $usuario, array $datos): array => pagina('cuentas_accion.php', $usuario, ['metodo' => 'POST', 'post' => $datos + ['volver' => 'plan_cuenta.php?codigo=5001']]);
// Beta tiene una licitación abierta: sugiere preguntar en su foro.
$plan = planCuenta($cebra['id'], '5002');
$n = (int) $db->query('SELECT COUNT(*) FROM tareas')->fetchColumn();
$r = $post($ana['id'], ['accion' => 'crear_sugeridas', 'codigo' => '5002']);
check((int) $db->query('SELECT COUNT(*) FROM tareas')->fetchColumn() === $n && str_contains($r['flashes'][0]['mensaje'] ?? '', 'Marca al menos'),
    'si no se marca ninguna sugerida no se agrega ninguna (antes se agregaban todas)');
$una = $plan['sugeridas'][count($plan['sugeridas']) - 1];
$post($ana['id'], ['accion' => 'crear_sugeridas', 'codigo' => '5002', 'sugerencia' => [claveSugerida($una)]]);
check((int) $db->query('SELECT COUNT(*) FROM tareas')->fetchColumn() === $n + 1
    && (bool) $filas('SELECT 1 FROM tareas WHERE titulo = ? AND licitacion_id IS NOT NULL', [$una['titulo']]), 'se agrega solo la marcada, por su clave y ligada a su licitación');

seccion('Panel');
foreach (['' => 'Tareas', 'bitacora' => 'Registrar en el expediente', 'contactos' => 'Carla Muñoz', 'documentos' => 'Propuesta Alfa', 'licitaciones' => 'Seguimiento'] as $v => $texto) {
    $p = pagina('plan_cuenta.php', $beto['id'], ['get' => ['codigo' => '5001'] + ($v !== '' ? ['vista' => $v] : [])]);
    check($sinAvisos($p) && str_contains($p['cuerpo'], $texto) && str_contains($p['cuerpo'], 'aria-label="Expediente de la cuenta"'), 'la pestaña ' . ($v ?: 'plan') . ' carga');
}
$p = pagina('plan_cuenta.php', $ana['id'], ['get' => ['codigo' => '5001', 'vista' => 'bitacora']]);
check(str_contains($p['cuerpo'], 'Registro de cambios') && str_contains($p['cuerpo'], 'Ley del Lobby · AT001') && str_contains($p['cuerpo'], 'editado 1 vez'),
    'la bitácora muestra el registro de cambios, la audiencia de lobby y las ediciones');
$p = pagina('plan_cuenta.php', $ana['id'], ['get' => ['codigo' => '5002', 'vista' => 'bitacora']]);
check(str_contains($p['cuerpo'], 'no se registran contactos con el organismo') && preg_match('/<option value="reunion" disabled>/', $p['cuerpo']) === 1,
    'con silencio, el formulario solo deja registrar notas internas');
check(str_contains(pagina('plan_cuenta.php', $ana['id'], ['get' => ['codigo' => '5001']])['cuerpo'], 'Cómo evalúa este comprador')
    && str_contains(pagina('comprador.php', $ana['id'], ['get' => ['codigo' => '5001']])['cuerpo'], 'Programa de integridad'), 'el perfil de evaluación está en el plan y en la ficha del comprador');
$r = $post($beto['id'], ['accion' => 'crear_registro', 'codigo' => '5001', 'tipo' => 'nota', 'titulo' => 'Desde el panel', 'otros_asistentes' => 'Uno, Dos']);
$ultimo = registrosCuenta($cebra['id'], $alfa['id'])[0];
check(str_contains($r['flashes'][0]['mensaje'] ?? '', 'registrada') && $ultimo['titulo'] === 'Desde el panel' && (int) $ultimo['autor_usuario_id'] === $beto['id']
    && count($ultimo['asistentes']) === 2, 'un registro desde el panel queda con su autor');
$r = $post($ana['id'], ['accion' => 'subir_documento', 'codigo' => '5001', 'tipo' => 'otro']);
check(($r['flashes'][0]['mensaje'] ?? '') === 'Elige un archivo.', 'subir sin archivo avisa');
check(pagina('plan_cuenta.php', $zoe['id'], ['get' => ['codigo' => '5001', 'vista' => 'contactos']])['cuerpo'] !== '' && !str_contains(pagina('plan_cuenta.php', $zoe['id'], ['get' => ['codigo' => '5001', 'vista' => 'contactos']])['cuerpo'], 'Carla'),
    'otra empresa no ve el expediente');

// Los archivos de prueba no quedan en el disco.
foreach (glob(env("EXPEDIENTES_DIR") . "/*/*") ?: [] as $archivo) {
    unlink($archivo);
}
array_map("rmdir", glob(env("EXPEDIENTES_DIR") . "/*") ?: []);
@rmdir((string) env("EXPEDIENTES_DIR"));

terminar();
