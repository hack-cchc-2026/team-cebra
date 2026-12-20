<?php
/**
 * Licitaciones privadas (Fase A): creación vía API, aislamiento entre empresas, subida de documentos con sha256
 * y dedup, validación de mime/tamaño, permisos por rol y acotación de visibilidad en buscar y ficha.
 */

putenv('LICITACIONES_PRIVADAS_DIR=' . sys_get_temp_dir() . '/licitapp_tests_lic_priv_' . getmypid());
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/api_auth.php';
require_once __DIR__ . '/../config/licitaciones_privadas.php';
require_once __DIR__ . '/../config/licitaciones_repo.php';
require_once __DIR__ . '/../config/afinidad.php';

limpiarBase();
$db = getDB();

function api(string $ruta, ?string $key, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_endpoint.php') . ' ' . escapeshellarg($ruta) . ' '
        . escapeshellarg(json_encode(['key' => $key] + $opciones)));
    return json_decode((string) $salida, true) ?: ['ok' => false, 'error' => ['codigo' => 'respuesta_invalida', 'mensaje' => (string) $salida]];
}
$post = static fn (string $ruta, string $key, array $cuerpo): array => api($ruta, $key, ['metodo' => 'POST', 'cuerpo' => $cuerpo]);

// Dos empresas con sus keys personales y permisos para privadas.
$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$todos = array_keys(PERMISOS_API);
$keyCebra = emitirApiKey($cebra['id'], 'Claude Cebra', $todos, $ana['id']);
$otra = crearCuentaConPerfil('Otra', perfilCebra());
$zoe = crearUsuario($otra['id'], 'zoe@otra.test', 'Zoe', 'admin');
$keyOtra = emitirApiKey($otra['id'], 'Claude Otra', $todos, $zoe['id']);

// Una licitación pública de ChileCompra: debe seguir visible para ambas cuentas.
$db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, organismo_codigo, organismo_nombre, region, sector, moneda, monto_estimado,
        fecha_publicacion, fecha_cierre, texto_busqueda, huella, origen, fuente_ultima, ingested_at)
    VALUES ('999-9-LE26', 'Servicio público de prueba', 5, 'Publicada', '7000', 'MUNICIPALIDAD PRUEBA', 'Región de Valparaíso', 'Municipalidades', 'CLP', 1000000,
        NOW() - INTERVAL 2 DAY, NOW() + INTERVAL 10 DAY, 'servicio publico prueba', 'h', 'chilecompra', 'zip', NOW())")->execute();

seccion('Creación y edición de privadas');
$r = $post('licitacion_privada.php', $keyCebra, ['nombre' => 'Campaña privada', 'descripcion' => 'Invitación directa', 'organismo_nombre' => 'Cliente X',
    'monto_estimado' => 5000000, 'fecha_cierre' => date('Y-m-d H:i:s', strtotime('+10 days'))]);
check($r['ok'] && isset($r['data']['id']) && preg_match('/^PRIV-' . $cebra['id'] . '-\d+$/', (string) $r['data']['codigo']),
    'crear privada devuelve id + código sintético PRIV-<account>-<n>');
$privadaId = (int) $r['data']['id'];
$r = $post('licitacion_privada.php', $keyCebra, ['nombre' => 'Otra privada']);
check($r['ok'] && (int) $r['data']['id'] !== $privadaId, 'cada privada nueva incrementa el correlativo');
$r = $post('licitacion_privada.php', $keyCebra, ['id' => $privadaId, 'nombre' => 'Campaña privada editada']);
check($r['ok'] && $r['data']['nombre'] === 'Campaña privada editada' && $r['data']['version'] === 2, 'editar incrementa la versión');
$r = $post('licitacion_privada.php', $keyCebra, ['nombre' => '']);
check(!$r['ok'] && $r['error']['codigo'] === 'datos_invalidos', 'nombre vacío → 400');

seccion('Aislamiento entre cuentas');
check(licitacionPrivadaPorId($otra['id'], $privadaId) === null, 'cuenta B no ve la privada por id');
check(licitacionPrivadaPorCodigo($otra['id'], 'PRIV-' . $cebra['id'] . '-1') === null, 'cuenta B no la encuentra por código');
$r = api('licitacion.php', $keyOtra, ['get' => ['codigo' => 'PRIV-' . $cebra['id'] . '-1']]);
check(!$r['ok'] && $r['error']['codigo'] === 'no_indexada', 'ficha API para cuenta B dice "no indexada"');
$r = api('licitacion.php', $keyCebra, ['get' => ['codigo' => 'PRIV-' . $cebra['id'] . '-1']]);
check($r['ok'] && $r['data']['codigo'] === 'PRIV-' . $cebra['id'] . '-1', 'la cuenta dueña sí ve su privada');

$r = api('licitaciones.php', $keyCebra, ['get' => ['q' => 'privada', 'estado' => 'todas']]);
$codigosCebra = array_column($r['data']['resultados'] ?? [], 'codigo');
check(in_array('PRIV-' . $cebra['id'] . '-1', $codigosCebra, true), 'cuenta dueña encuentra su privada en la búsqueda');
$r = api('licitaciones.php', $keyOtra, ['get' => ['q' => 'privada', 'estado' => 'todas']]);
$codigosOtra = array_column($r['data']['resultados'] ?? [], 'codigo');
check(!in_array('PRIV-' . $cebra['id'] . '-1', $codigosOtra, true), 'cuenta B nunca encuentra la privada de A en búsqueda');

$r = api('licitaciones.php', $keyCebra, ['get' => ['q' => 'servicio', 'estado' => 'activas']]);
check($r['ok'] && in_array('999-9-LE26', array_column($r['data']['resultados'], 'codigo'), true), 'las públicas de ChileCompra siguen visibles');

seccion('Subida y validación de documentos');
$dir = sys_get_temp_dir() . '/licitapp_lic_priv_fixtures_' . getmypid();
if (!is_dir($dir)) {
    mkdir($dir, 0700, true);
}
$pdf = $dir . '/bases.pdf';
file_put_contents($pdf, "%PDF-1.4\n1 0 obj<< /Type /Catalog >>endobj\n%%EOF");
$imagen = $dir . '/foto.png';
file_put_contents($imagen, "\x89PNG\r\n\x1a\n" . str_repeat("\x00", 20));
$autor = ['usuario_id' => $ana['id'], 'api_key_id' => null, 'origen' => 'panel'];

$doc = guardarDocumentoLicitacion($cebra['id'], $privadaId, $pdf, 'bases.pdf', ['tipo' => 'bases'], $autor, false);
check($doc['bytes'] > 0 && strlen($doc['sha256']) === 64 && $doc['tipo'] === 'bases', 'guarda bases.pdf con sha256 y tipo');
$copia = $dir . '/bases_copia.pdf';
copy($pdf, $copia);
$doc2 = guardarDocumentoLicitacion($cebra['id'], $privadaId, $copia, 'bases_copia.pdf', ['tipo' => 'bases'], $autor, false);
check($doc2['id'] === $doc['id'] && !empty($doc2['repetido']), 'segundo upload con mismo sha256 reutiliza la fila existente (dedup)');
check(is_file(rutaDocumentoLicitacion($doc)), 'el archivo queda guardado en storage/licitaciones_privadas/');

// Validación de mime/extensión
$falso = $dir . '/falso.pdf';
file_put_contents($falso, 'no soy un pdf');
try {
    guardarDocumentoLicitacion($cebra['id'], $privadaId, $falso, 'falso.pdf', [], $autor, false);
    check(false, 'un .pdf cuyo contenido no es pdf debe rechazarse');
} catch (InvalidArgumentException $e) {
    check(str_contains($e->getMessage(), 'Formato no permitido'), 'un .pdf sin contenido PDF → "Formato no permitido"');
}
// Validación de tamaño
$grande = $dir . '/grande.pdf';
file_put_contents($grande, str_repeat("\x00", MAX_BYTES_LICITACION_DOC + 1));
try {
    guardarDocumentoLicitacion($cebra['id'], $privadaId, $grande, 'grande.pdf', [], $autor, false);
    check(false, 'un archivo mayor a 25 MB debe rechazarse');
} catch (InvalidArgumentException $e) {
    check(str_contains($e->getMessage(), '25 MB'), 'archivo >25 MB → mensaje "25 MB"');
}

seccion('Aislamiento al subir y descargar');
try {
    guardarDocumentoLicitacion($otra['id'], $privadaId, $pdf, 'bases.pdf', ['tipo' => 'bases'], $autor, false);
    check(false, 'cuenta B no puede subir a la privada de A');
} catch (InvalidArgumentException $e) {
    check(str_contains($e->getMessage(), 'no es de esta cuenta') || str_contains($e->getMessage(), 'no existe'),
        'subir a privada ajena → "no es de esta cuenta"');
}
check(documentoLicitacionPorId($otra['id'], (int) $doc['id']) === null, 'cuenta B no ve el documento por id');

$r = api('licitacion_documentos.php', $keyOtra, ['get' => ['licitacion_id' => (string) $privadaId]]);
check(!$r['ok'] && $r['error']['codigo'] === 'no_disponible', 'listar documentos de privada ajena → 404 no_disponible');
$r = api('licitacion_documentos.php', $keyCebra, ['get' => ['licitacion_id' => (string) $privadaId]]);
check($r['ok'] && count($r['data']['documentos']) >= 1, 'la cuenta dueña sí lista los documentos');

seccion('Permisos: key sin licitaciones_privadas:escribir');
$sinEscritura = emitirApiKey($cebra['id'], 'solo lectura', ['licitaciones:leer'], $ana['id']);
$r = $post('licitacion_privada.php', $sinEscritura, ['nombre' => 'Intento']);
check(!$r['ok'] && $r['error']['codigo'] === 'permiso_insuficiente', 'crear privada sin permiso → permiso_insuficiente');

terminar();
