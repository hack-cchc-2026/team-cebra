<?php
/**
 * Recepción de documentos por WhatsApp (journey del oferente, incremento 5).
 *
 * Prueba el servicio agente_wa_documentos.php por HTTP REAL (multipart, $_FILES, is_uploaded_file) con el servidor
 * embebido de PHP en un puerto efímero sobre la base de tests, y un E2E con el módulo real del agente (Node) y un
 * puente qr-worker falso que exige la firma. Cubre: token de servicio, aislamiento número↔cuenta, consentimiento,
 * permiso por rol, tipo de cuenta, mismo rechazo de contenido peligroso que el panel, inspeccionar SIN guardar,
 * guardar por el pipeline documental (validación + checklist + presupuesto) e idempotencia ante reintentos.
 */

const DOCS_WA_TOKEN = 'token-documentos-wa-prueba';
putenv('AGENTE_WA_TOKEN=' . DOCS_WA_TOKEN);
putenv('EXPEDIENTES_DIR=' . sys_get_temp_dir() . '/licitapp_tests_docswa_' . getmypid());

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/documentos_wa.php';

limpiarBase();
$db = getDB();
$dir = sys_get_temp_dir() . '/licitapp_docswa_' . getmypid();
@mkdir($dir, 0700, true);

/* ------------------------------------------------------------------ servidor embebido (solo para este test) */

$puerto = 18100 + getmypid() % 700;
$env = array_merge(getenv(), ['DB_NAME' => env('DB_NAME'), 'AGENTE_WA_TOKEN' => DOCS_WA_TOKEN, 'EXPEDIENTES_DIR' => getenv('EXPEDIENTES_DIR'), 'LOG_SILENCIOSO' => '1',
    'LOG_DIR' => getenv('LOG_DIR')]);
$servidor = proc_open([PHP_BINARY, '-S', "127.0.0.1:$puerto", '-t', realpath(__DIR__ . '/../public')], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
register_shutdown_function(static function () use ($servidor): void {
    if (is_resource($servidor)) {
        proc_terminate($servidor);
    }
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $puerto); $i++) {
    usleep(100000);
}
$base = "http://127.0.0.1:$puerto/api/v1/agente_wa_documentos.php";

/** Petición al servicio: $campos (multipart si trae 'archivo' => ruta). */
function servicio(string $metodo, array $campos = [], ?string $token = DOCS_WA_TOKEN): array
{
    global $base;
    $ch = curl_init();
    $url = $base;
    if ($metodo === 'GET') {
        $url .= '?' . http_build_query($campos);
    } else {
        if (isset($campos['archivo'])) {
            $campos['archivo'] = new CURLFile($campos['archivo'], 'application/octet-stream', $campos['nombre'] ?? basename($campos['archivo']));
        }
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $campos);
    }
    curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => array_filter([$token !== null ? "Authorization: Bearer $token" : null, 'Accept: application/json'])]);
    $cuerpo = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return (json_decode($cuerpo, true) ?: ['ok' => false, 'error' => ['codigo' => 'respuesta_invalida', 'mensaje' => mb_substr($cuerpo, 0, 300)]]) + ['_status' => $status];
}

/** PDF de una página con texto (Helvetica). */
function pdfTexto(string $ruta, array $lineas, string $extraCatalogo = ''): string
{
    $ops = "BT /F1 11 Tf 50 780 Td 14 TL\n";
    foreach ($lineas as $l) {
        $ops .= '(' . strtr(mb_convert_encoding($l, 'Windows-1252', 'UTF-8'), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']) . ") Tj T*\n";
    }
    $ops .= "ET\n";
    $z = gzcompress($ops);
    $objs = ["<< /Type /Catalog /Pages 2 0 R $extraCatalogo>>", '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>', '<< /Length ' . strlen($z) . " /Filter /FlateDecode >>\nstream\n$z\nendstream"];
    $pdf = "%PDF-1.4\n";
    $offs = [];
    foreach ($objs as $k => $o) {
        $offs[] = strlen($pdf);
        $pdf .= ($k + 1) . " 0 obj\n$o\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n" . implode('', array_map(static fn (int $o): string => sprintf("%010d 00000 n \n", $o), $offs));
    $pdf .= "trailer << /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    file_put_contents($ruta, $pdf);
    return $ruta;
}

/* ------------------------------------------------------------------ datos */

$cebra = crearCuentaConPerfil('Constructora Uno', perfilCebra());
$otra = crearCuentaConPerfil('Otra', perfilCebra());
$dem = crearCuentaConPerfil('Mandante', perfilCebra());
$db->prepare("UPDATE accounts SET tipo = 'demandante' WHERE id = ?")->execute([$dem['id']]);
$ana = crearUsuario($cebra['id'], 'ana@uno.test', 'Ana', 'admin');
$beto = crearUsuario($cebra['id'], 'beto@uno.test', 'Beto');
$caro = crearUsuario($cebra['id'], 'caro@uno.test', 'Caro', 'admin');
$zoe = crearUsuario($otra['id'], 'zoe@otra.test', 'Zoe', 'admin');
$dani = crearUsuario($dem['id'], 'dani@mandante.test', 'Dani', 'admin');
$nums = ['ana' => '56911111111', 'beto' => '56922222222', 'caro' => '56944444444', 'zoe' => '56933333333', 'dani' => '56955555555'];
foreach (['ana' => $ana, 'beto' => $beto, 'caro' => $caro, 'zoe' => $zoe, 'dani' => $dani] as $k => $u) {
    $db->prepare('UPDATE usuarios SET whatsapp_phone = ?, whatsapp_activo = 1 WHERE id = ?')->execute([$nums[$k], $u['id']]);
}
foreach (['ana' => [$cebra, $ana], 'beto' => [$cebra, $beto], 'zoe' => [$otra, $zoe], 'dani' => [$dem, $dani]] as $k => [$c, $u]) {
    registrarConsentimientoWa($c['id'], $u['id'], $nums[$k], 'opt_in', 'test');
}
// Caro: admin con agente encendido pero SIN consentimiento vigente (opt-in y luego opt-out).
registrarConsentimientoWa($cebra['id'], $caro['id'], $nums['caro'], 'opt_in', 'test');
registrarConsentimientoWa($cebra['id'], $caro['id'], $nums['caro'], 'opt_out', 'test');
$autor = ['usuario_id' => $ana['id'], 'api_key_id' => null, 'origen' => 'panel'];
$cierre = date('Y-m-d 15:00:00', strtotime('+10 days'));
$db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, organismo_codigo, organismo_nombre, region, moneda, monto_estimado,
        fecha_publicacion, fecha_cierre, huella, fuente_ultima, ingested_at)
    VALUES ('9991-12-LE26', 'Construcción de empalmes', 5, 'Publicada', '5001', 'I MUNICIPALIDAD DE PENCO', 'Región del Biobío', 'CLP', 23000000, NOW() - INTERVAL 3 DAY, ?, 'h1', 'api', NOW()),
           ('1111-1-LE26', 'Cerrada', 5, 'Cerrada', '5001', 'I MUNICIPALIDAD DE PENCO', 'Región del Biobío', 'CLP', 1000000, NOW() - INTERVAL 30 DAY, NOW() - INTERVAL 1 DAY, 'h2', 'api', NOW())")
    ->execute([$cierre]);
$l = licitacionDeOferta($cebra['id'], '9991-12-LE26');
$gar = guardarItemOferta($cebra['id'], $l['id'], ['clase' => 'requisito', 'titulo' => 'Boleta de garantía de seriedad de la oferta', 'tipo' => 'garantia', 'excluyente' => true], $autor);
$eco = guardarItemOferta($cebra['id'], $l['id'], ['clase' => 'requisito', 'titulo' => 'Anexo económico: presupuesto con precios unitarios', 'tipo' => 'economico', 'excluyente' => false], $autor);
$lCerrada = licitacionDeOferta($cebra['id'], '1111-1-LE26');
guardarItemOferta($cebra['id'], $lCerrada['id'], ['clase' => 'requisito', 'titulo' => 'Requisito de una licitación ya cerrada', 'tipo' => 'administrativo'], $autor);

$boleta = pdfTexto("$dir/boleta.pdf", ['BOLETA DE GARANTÍA BANCARIA N° 77', 'Garantiza la seriedad de la oferta', 'Vigente hasta el ' . date('d/m/Y', strtotime('+120 days'))]);
$vencida = pdfTexto("$dir/vencida.pdf", ['BOLETA DE GARANTÍA BANCARIA N° 78', 'Garantiza la seriedad de la oferta', 'Vigente hasta el ' . date('d/m/Y', strtotime('+2 days'))]);
$conJs = pdfTexto("$dir/js.pdf", ['Bases'], '/OpenAction << /S /JavaScript /JS (app.alert(1)) >> ');
file_put_contents("$dir/falso.pdf", "MZ\x90\x00 esto es un ejecutable");

/* ------------------------------------------------------------------ tests */

seccion('Servidor embebido');
check(@fsockopen('127.0.0.1', $puerto) !== false, "el servidor de pruebas responde en 127.0.0.1:$puerto (base de tests)");

seccion('Token de servicio y aislamiento número ↔ cuenta');
check((servicio('GET', ['account_id' => $cebra['id'], 'numero' => $nums['ana']], null)['error']['codigo'] ?? '') === 'sin_credenciales', 'sin token → sin_credenciales');
check((servicio('GET', ['account_id' => $cebra['id'], 'numero' => $nums['ana']], 'otro')['error']['codigo'] ?? '') === 'credenciales_invalidas', 'token distinto → credenciales_invalidas');
$r = servicio('GET', ['account_id' => $otra['id'], 'numero' => $nums['ana']]);
check(($r['error']['codigo'] ?? '') === 'usuario_no_coincide' && $r['_status'] === 404, 'el número de una cuenta con el account_id de otra → 404 (no revela usuarios)');

seccion('Consentimiento, permiso por rol y tipo de cuenta');
check((servicio('GET', ['account_id' => $cebra['id'], 'numero' => $nums['caro']])['error']['codigo'] ?? '') === 'sin_consentimiento', 'admin con consentimiento revocado → sin_consentimiento');
check((servicio('GET', ['account_id' => $cebra['id'], 'numero' => $nums['beto']])['error']['codigo'] ?? '') === 'permiso_insuficiente', 'miembro → permiso_insuficiente (subir escribe)');
check((servicio('GET', ['account_id' => $dem['id'], 'numero' => $nums['dani']])['error']['codigo'] ?? '') === 'tipo_incorrecto', 'cuenta demandante → tipo_incorrecto (usa el intake)');
$r = servicio('POST', ['accion' => 'inspeccionar', 'account_id' => $cebra['id'], 'numero' => $nums['beto'], 'nombre' => 'boleta.pdf', 'archivo' => $boleta]);
check(($r['error']['codigo'] ?? '') === 'permiso_insuficiente', 'el miembro tampoco puede inspeccionar/subir por POST');

seccion('Carpetas para elegir');
$r = servicio('GET', ['account_id' => $cebra['id'], 'numero' => $nums['ana']]);
$cods = array_column($r['data']['carpetas'] ?? [], 'codigo');
check(($r['ok'] ?? false) && $cods === ['9991-12-LE26'], 'lista solo carpetas abiertas con requisitos (la licitación cerrada no aparece)');
check(array_column($r['data']['carpetas'][0]['requisitos'], 'id') === [$gar['id'], $eco['id']] && $r['data']['carpetas'][0]['requisitos'][0]['situacion'] === 'sin_documento',
    'cada carpeta trae sus requisitos con su situación documental');
check((servicio('GET', ['account_id' => $otra['id'], 'numero' => $nums['zoe']])['data']['carpetas'] ?? null) === [], 'otra empresa no ve las carpetas ajenas');

seccion('Inspeccionar: mismos controles que el panel, SIN guardar');
$antes = (int) valor('SELECT COUNT(*) FROM cuenta_documentos');
$r = servicio('POST', ['accion' => 'inspeccionar', 'account_id' => $cebra['id'], 'numero' => $nums['ana'], 'nombre' => '../../Boleta.pdf', 'caption' => 'para la 9991-12-LE26', 'archivo' => $boleta]);
check(($r['ok'] ?? false) && $r['data']['archivo']['nombre'] === 'Boleta.pdf' && $r['data']['archivo']['mime'] === 'application/pdf' && $r['data']['sugerida'] === '9991-12-LE26',
    'acepta el PDF, sanea el nombre y sugiere la carpeta mencionada en el caption');
check((int) valor('SELECT COUNT(*) FROM cuenta_documentos') === $antes, 'inspeccionar no guarda nada');
$r = servicio('POST', ['accion' => 'inspeccionar', 'account_id' => $cebra['id'], 'numero' => $nums['ana'], 'nombre' => 'bases.pdf', 'archivo' => $conJs]);
check(($r['error']['codigo'] ?? '') === 'archivo_rechazado' && str_contains($r['error']['mensaje'], 'JavaScript'), 'rechaza un PDF con JavaScript, con el motivo');
$r = servicio('POST', ['accion' => 'inspeccionar', 'account_id' => $cebra['id'], 'numero' => $nums['ana'], 'nombre' => 'factura.pdf', 'archivo' => "$dir/falso.pdf"]);
check(($r['error']['codigo'] ?? '') === 'archivo_rechazado', 'rechaza un ejecutable disfrazado de PDF');
$r = servicio('POST', ['accion' => 'inspeccionar', 'account_id' => $cebra['id'], 'numero' => $nums['ana'], 'nombre' => 'script.sh', 'archivo' => $boleta]);
check(($r['error']['codigo'] ?? '') === 'archivo_rechazado' && str_contains($r['error']['mensaje'], 'Formato no permitido'), 'rechaza una extensión no permitida');
$r = servicio('POST', ['accion' => 'inspeccionar', 'account_id' => $cebra['id'], 'numero' => $nums['ana'], 'nombre' => 'x.pdf']);
check(($r['error']['codigo'] ?? '') === 'archivo_invalido', 'sin archivo → archivo_invalido');

seccion('Guardar: pipeline documental (validación + checklist), idempotente');
$r = servicio('POST', ['accion' => 'guardar', 'account_id' => $cebra['id'], 'numero' => $nums['ana'], 'nombre' => 'Boleta.pdf', 'codigo' => '9991-12-LE26',
    'item_id' => (string) $gar['id'], 'media_id' => 'MEDIA0001', 'archivo' => $boleta]);
$d = $r['data'] ?? [];
check(($r['ok'] ?? false) && $d['validacion']['estado'] === 'valido' && $d['requisito_marcado'] === true && $d['requisito']['estado'] === 'listo' && $d['repetido'] === false,
    'la boleta vigente se guarda, valida y deja el requisito listo');
$doc = documentoPorId($cebra['id'], (int) $d['documento']['id']);
check($doc && $doc['sha256'] === hash_file('sha256', $boleta) && (int) $doc['subido_por'] === $ana['id'] && is_file(rutaDocumento($doc)) && !str_contains(rutaDocumento($doc), '/public/'),
    'queda registrado con SHA-256, quién lo subió y fuera del webroot');
check(valor('SELECT origen FROM documento_validaciones WHERE documento_id = ? ORDER BY id DESC LIMIT 1', [$doc['id']]) === 'claude', 'la validación queda con origen del agente (trazabilidad)');
$r2 = servicio('POST', ['accion' => 'guardar', 'account_id' => $cebra['id'], 'numero' => $nums['ana'], 'nombre' => 'Boleta.pdf', 'codigo' => '9991-12-LE26',
    'item_id' => (string) $gar['id'], 'archivo' => $boleta]);
check(($r2['data']['repetido'] ?? false) === true && (int) $r2['data']['documento']['id'] === $doc['id'] && (int) valor('SELECT COUNT(*) FROM cuenta_documentos WHERE account_id = ?', [$cebra['id']]) === 1,
    'un reintento del mismo archivo para el mismo requisito no duplica el documento');
$r3 = servicio('POST', ['accion' => 'guardar', 'account_id' => $cebra['id'], 'numero' => $nums['ana'], 'nombre' => 'Vencida.pdf', 'codigo' => '9991-12-LE26',
    'item_id' => (string) $gar['id'], 'archivo' => $vencida]);
check(($r3['data']['validacion']['estado'] ?? null) === 'vencido' && str_contains($r3['data']['validacion']['motivos'][0]['texto'] ?? '', 'antes de'),
    'una boleta que vence antes del cierre responde "vencido" con el motivo');
$r4 = servicio('POST', ['accion' => 'guardar', 'account_id' => $cebra['id'], 'numero' => $nums['ana'], 'nombre' => 'bases.pdf', 'codigo' => '9991-12-LE26', 'archivo' => $conJs]);
check(($r4['error']['codigo'] ?? '') === 'archivo_rechazado' && (int) valor('SELECT COUNT(*) FROM cuenta_documentos WHERE account_id = ?', [$cebra['id']]) === 2,
    'guardar también rechaza el contenido peligroso y no deja registro');
$r5 = servicio('POST', ['accion' => 'guardar', 'account_id' => $cebra['id'], 'numero' => $nums['ana'], 'nombre' => 'Boleta.pdf', 'codigo' => '9991-12-LE26',
    'item_id' => '999999', 'archivo' => $boleta]);
check(($r5['error']['codigo'] ?? '') === 'archivo_rechazado' && str_contains($r5['error']['mensaje'], 'requisito'), 'un requisito que no es de la carpeta se rechaza');
$r6 = servicio('POST', ['accion' => 'guardar', 'account_id' => $otra['id'], 'numero' => $nums['zoe'], 'nombre' => 'Boleta.pdf', 'codigo' => '9991-12-LE26',
    'item_id' => (string) $gar['id'], 'archivo' => $boleta]);
check(($r6['ok'] ?? true) === false, 'otra empresa no puede asociar un archivo a un requisito de la carpeta ajena');

$dataset = rtrim((string) (getenv('PRESUPUESTO_DATASET_DIR') ?: (getenv('HOME') . '/Downloads/Hack2026_CChC_Documentacion_Tipo')), '/');
$presuOrig = glob("$dataset/B_*/01_Presupuesto_*.xlsx")[0] ?? null;
if ($presuOrig) {
    copy($presuOrig, "$dir/presupuesto.xlsx");
    $r7 = servicio('POST', ['accion' => 'guardar', 'account_id' => $cebra['id'], 'numero' => $nums['ana'], 'nombre' => 'Presupuesto.xlsx', 'codigo' => '9991-12-LE26',
        'item_id' => (string) $eco['id'], 'archivo' => "$dir/presupuesto.xlsx"]);
    $pr = $r7['data']['presupuesto'] ?? null;
    check($pr && $pr['estado'] === 'incoherente' && str_contains($pr['bloquean'][0] ?? '', '2.4') && $r7['data']['requisito_marcado'] === false,
        'un presupuesto XLSX por WhatsApp pasa por la validación económica (2.4) y el anexo no se marca listo');
}

seccion('E2E: agente real (Node) → puente falso con firma → PHP real');
$node = trim((string) shell_exec('command -v node 2>/dev/null')) ?: (is_file('/usr/local/bin/node') ? '/usr/local/bin/node' : '');
if ($node === '') {
    check(false, 'node disponible para el E2E');
} else {
    $limpiar = static fn () => getDB()->exec('DELETE FROM cuenta_documentos WHERE nombre = "Boleta E2E.pdf"');
    $e2e = static function (array $respuestas, string $archivo, string $nombre = 'Boleta E2E.pdf') use ($node, $dir, $puerto, $cebra, $nums): array {
        $cmd = 'cd ' . escapeshellarg($dir) . ' && LICITAPP_API_BASE=' . escapeshellarg("http://127.0.0.1:$puerto") . ' AGENTE_WA_TOKEN=' . escapeshellarg(DOCS_WA_TOKEN)
            . ' LLM_PROVIDER= ANTHROPIC_API_KEY= DEEPSEEK_API_KEY= ALERTA_POLLER_MINUTOS=0 ' . escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/_e2e_documentos_wa.mjs') . ' '
            . implode(' ', array_map('escapeshellarg', [$archivo, $nombre, 'application/pdf', (string) $cebra['id'], $nums['ana'], json_encode($respuestas)])) . ' 2>&1';
        $salida = (string) shell_exec($cmd);
        return json_decode(trim((string) strrchr("\n" . trim($salida), "\n")), true) ?: ['respuestas' => [], 'error' => $salida];
    };
    $bE2e = pdfTexto("$dir/boleta_e2e.pdf", ['BOLETA DE GARANTÍA BANCARIA N° 90', 'Garantiza la seriedad de la oferta', 'Vigente hasta el ' . date('d/m/Y', strtotime('+150 days'))]);
    $antes = (int) valor('SELECT COUNT(*) FROM cuenta_documentos WHERE account_id = ?', [$cebra['id']]);
    $x = $e2e(['1', 'sí'], $bE2e);
    [$p1, $p2, $p3] = $x['respuestas'] + [null, null, null];
    check(($x['descargas'] ?? 0) === 1 && ($x['rechazos_puente'] ?? 1) === 0, 'el agente descarga el adjunto del puente con Bearer + HMAC (el puente falso exige la firma)' . (isset($x['error']) ? ' [' . mb_substr($x['error'], 0, 300) . ']' : ''));
    check(str_contains((string) $p1, 'Aún no está guardado') && str_contains((string) $p1, 'requisito de 9991-12-LE26') && str_contains((string) $p1, 'Boleta de garantía'),
        'pregunta a qué requisito corresponde (la carpeta única se elige sola)');
    check(str_contains((string) $p2, '¿Confirmas?'), 'pide confirmación antes de guardar');
    check(str_contains((string) $p3, 'Guardé «Boleta E2E.pdf»') && str_contains((string) $p3, 'Validación: Válido'), 'con el "sí" guarda y responde la validación real: ' . mb_substr((string) $p3, 0, 160));
    check((int) valor('SELECT COUNT(*) FROM cuenta_documentos WHERE account_id = ?', [$cebra['id']]) === $antes + 1, 'quedó exactamente un documento nuevo');
    $y = $e2e(['1', 'no'], $bE2e, 'Otra boleta.pdf');
    check(str_contains((string) ($y['respuestas'][2] ?? ''), 'descarté') && (int) valor('SELECT COUNT(*) FROM cuenta_documentos WHERE account_id = ?', [$cebra['id']]) === $antes + 1,
        'si responde "no", no se guarda nada');
    $z = $e2e([], $conJs, 'bases.pdf');
    check(str_contains((string) ($z['respuestas'][0] ?? ''), 'JavaScript') && str_contains((string) ($z['respuestas'][0] ?? ''), 'No quedó guardado'),
        'un PDF peligroso se rechaza con el motivo y no se da por guardado');
}

proc_terminate($servidor);
array_map('unlink', glob("$dir/*"));
@rmdir($dir);
terminar();
