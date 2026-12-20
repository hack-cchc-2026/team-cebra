<?php
/**
 * Incremento 8 del journey: contexto de la empresa (con fuentes y lote demo borrable), BORRADOR de propuesta comercial
 * y costos generado al decidir Go (versionado, sin aprobar, sin datos inventados), exportación a .pptx con marca,
 * enlace en vivo (token aleatorio con hash, caducidad, revocación, solo lectura, noindex, registro de accesos) y API
 * para el agente de WhatsApp. Aislamiento entre empresas en todo.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/propuestas.php';
require_once __DIR__ . '/../config/contexto_empresa.php';
require_once __DIR__ . '/../config/propuesta_comercial.php';
require_once __DIR__ . '/../config/propuesta_enlaces.php';
require_once __DIR__ . '/../config/pptx_propuesta.php';
require_once __DIR__ . '/../config/documentos_oferta.php';
require_once __DIR__ . '/../config/auditoria_inadmisibilidad.php';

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

$cebra = crearCuentaConPerfil('Constructora Quillay Andino SpA', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@quillay.test', 'Ana Pérez', 'admin');
$otra = crearCuentaConPerfil('Otra constructora', perfilCebra());
$zoe = crearUsuario($otra['id'], 'zoe@otra.test', 'Zoe', 'admin');
$autor = ['usuario_id' => $ana['id'], 'api_key_id' => null, 'origen' => 'panel'];
$keyEscribe = emitirApiKey($cebra['id'], 'agente', ['oportunidades:leer', 'licitaciones:leer', 'analisis:leer', 'estado:leer', 'cuentas:leer', 'cuentas:escribir'], $ana['id']);
$keyOtra = emitirApiKey($otra['id'], 'otra', ['cuentas:leer', 'cuentas:escribir', 'licitaciones:leer'], $zoe['id']);

$db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, descripcion, codigo_estado, estado, organismo_codigo, organismo_nombre, region, comuna, moneda, monto_estimado,
        fecha_publicacion, fecha_cierre, huella, fuente_ultima, ingested_at)
    VALUES ('9991-12-LE26', 'CONSTRUCCION EMPALMES Y MANTENCION BOLARDOS PENCO',
        'Construcción de empalmes eléctricos en la Costanera de Penco, instalación de 40 luminarias LED en 20 postes y mantención de bolardos, con obras complementarias.',
        5, 'Publicada', '4494', 'I MUNICIPALIDAD DE PENCO', 'Región del Biobío', 'Penco', 'CLP', 23000000, NOW() - INTERVAL 3 DAY, NOW() + INTERVAL 10 DAY, 'h1', 'api', NOW())")->execute();
$lid = (int) $db->lastInsertId();
$db->prepare("INSERT INTO licitacion_items (licitacion_id, correlativo, codigo_producto_onu, rubro1, nombre_producto, descripcion, unidad, cantidad)
    VALUES (?, 1, 72131702, 'Servicios de construcción y mantenimiento', 'Construcción de obras civiles', 'Ejecución del proyecto de empalmes y luminarias', 'Global', 1)")->execute([$lid]);
$l = licitacionDeOferta($cebra['id'], '9991-12-LE26');

seccion('Migración 049 y contexto de la empresa');
check(contextoEmpresaDisponible() && propuestaComercialDisponible() && enlacesPropuestaDisponibles(), 'la 049 crea contexto, tipo comercial, estructura y enlaces');
$datos = require __DIR__ . '/../bin/datos/demo_contexto_ficticio.php';
foreach ($datos as $fila) {
    guardarEntradaContexto($cebra['id'], $fila + ['es_demo' => 1, 'lote_demo' => LOTE_DEMO_FICTICIO], $autor);
}
$ctx = contextoEmpresa($cebra['id']);
check(count($ctx) === count($datos) && count($datos) >= 30 && count(array_unique(array_column($ctx, 'seccion'))) === count(SECCIONES_CONTEXTO), 'el lote ficticio carga sus ' . count($datos) . ' entradas y cubre las 9 secciones del contexto');
check(array_filter($ctx, static fn (array $e): bool => !$e['con_fuente'] || !str_contains((string) $e['fuente_titulo'], 'ficticio')) === [],
    'TODA entrada demo declara en su fuente que es un perfil ficticio');
check(array_filter($ctx, static fn (array $e): bool => !$e['es_demo'] || $e['lote_demo'] !== LOTE_DEMO_FICTICIO) === [], 'todas quedan rotuladas es_demo con su lote');
check(contextoEmpresa($otra['id']) === [], 'otra empresa no ve el contexto ajeno');
$ex = null;
try { guardarEntradaContexto($cebra['id'], ['seccion' => 'obra', 'titulo' => 'X', 'fuente_url' => 'javascript:alert(1)'], $autor); } catch (InvalidArgumentException $e) { $ex = $e->getMessage(); }
check($ex !== null, 'una URL de fuente que no es http(s) se rechaza');

seccion('Carpeta: criterios, requisitos y monto');
foreach ([['Precio', 'Menor precio evaluable obtiene puntaje máximo.', 60], ['Experiencia del oferente', 'Puntaje por obras acreditadas.', 30], ['Plazo de ejecución', 'Menor plazo, mayor puntaje.', 10]] as [$t, $d, $p]) {
    guardarItemOferta($cebra['id'], $lid, ['clase' => 'criterio', 'titulo' => $t, 'detalle' => $d, 'ponderacion' => (string) $p], $autor);
}
guardarItemOferta($cebra['id'], $lid, ['clase' => 'requisito', 'tipo' => 'tecnico', 'titulo' => 'Experiencia en obras similares (últimos 5 años)', 'detalle' => 'Certificados de 3 obras de empalmes o iluminación.', 'excluyente' => '1'], $autor);
guardarDatosOferta($cebra['id'], $lid, ['monto_oferta' => '22500000'], $autor);

seccion('Decisión Go → borrador automático (sin aprobar, versionado)');
cambiarEstadoLicitacion($cebra['id'], $lid, 'interesa', $autor);
check(propuestaComercial($cebra['id'], $lid) === null, 'pasar a «Interesa» no genera nada');
$dec = cambiarEstadoLicitacion($cebra['id'], $lid, 'preparando', $autor);
$p = propuestaComercial($cebra['id'], $lid);
check($p !== null && $p['tipo'] === 'comercial' && $p['estado'] === 'borrador' && $p['version_actual'] === 1 && $p['version_aprobada'] === null,
    'pasar a «Preparando oferta» (Go) genera el borrador v1, en estado borrador y sin aprobar');
check(($dec['borrador_comercial']['version'] ?? null) === 1, 'el cambio de estado informa el borrador generado');
$v = versionComercial($cebra['id'], $p['id'], 1);
check($v['origen'] === 'sistema' && is_array($v['estructura']) && $v['insumos']['motivo'] === 'go', 'la versión es del sistema, con estructura e insumos (trazabilidad)');
cambiarEstadoLicitacion($cebra['id'], $lid, 'interesa', $autor);
cambiarEstadoLicitacion($cebra['id'], $lid, 'preparando', $autor);
check(propuestaComercial($cebra['id'], $lid)['version_actual'] === 1, 'volver a decidir Go no pisa ni duplica el borrador existente');
check(count(propuestasDeOferta($cebra['id'], $lid)) === 0 && propuestasParaApi($cebra['id'], $lid) === [],
    'la comercial no entra en las propuestas del expediente (técnica/económica/administrativa)');
$aud = auditarInadmisibilidad($cebra['id'], '9991-12-LE26');
check(!in_array('propuesta_sin_aprobar', array_column($aud['causales'], 'clave'), true), 'la auditoría de inadmisibilidad no cambia por el borrador comercial');

seccion('Contenido: argumenta sobre los criterios reales con evidencia que calza');
$e = $v['estructura'];
check(array_column($e['criterios'], 'criterio') === ['Precio', 'Experiencia del oferente', 'Plazo de ejecución'], 'los criterios salen de la carpeta, ordenados por ponderación');
$precio = $e['criterios'][0];
check($precio['familia'] === 'precio' && str_contains($precio['argumento'], '$22.500.000') && str_contains($precio['argumento'], '97,8 %'),
    'precio: argumenta con el monto a ofertar y su % del estimado publicado');
$exp = $e['criterios'][1];
$titulosExp = array_column($exp['evidencias'], 'titulo');
check($exp['familia'] === 'experiencia' && $titulosExp[0] === 'Empalmes eléctricos e iluminación peatonal de costanera',
    'experiencia: la primera evidencia es la obra de empalmes e iluminación de costanera (la que mejor calza)');
$costanera = $exp['evidencias'][0];
check(in_array('empalmes', $costanera['calza_por'], true) && in_array('luminarias', $costanera['calza_por'], true) && in_array('costanera', $costanera['calza_por'], true)
    && str_contains($costanera['fuente'], 'ficticio'), 'cada evidencia dice POR QUÉ calza (términos en común) y declara su fuente (aquí, ficticia)');
check(!in_array('Mejoramiento de Servicio Sanitario Rural', $titulosExp, true) && !in_array('Conservación integral de liceo municipal', $titulosExp, true),
    'no cita experiencia que no calza (agua potable rural, liceo)');
check((bool) array_filter($exp['faltantes'], static fn (string $f): bool => str_contains($f, 'certificados')), 'experiencia: avisa que las bases piden certificados de obras');
$plazo = $e['criterios'][2];
check($plazo['familia'] === 'plazo' && (bool) array_filter($plazo['faltantes'], static fn (string $f): bool => str_contains($f, 'no se propone un plazo a ojo')),
    'plazo: sin dato en la carpeta, lo marca como faltante en vez de inventarlo');
check($e['demo'] === true && str_contains($e['aviso'], 'BORRADOR'), 'el borrador avisa que es BORRADOR y que usa datos demo');
check(in_array('Mantención de bolardos y mobiliario urbano en bulevar', array_column($e['experiencia_calza'], 'titulo'), true), 'la sección de experiencia que calza incluye la mantención de bolardos');
check(!str_contains($v['contenido'], 'DEMO —'), 'el texto no arrastra prefijos internos de la carpeta');

seccion('Costos: cada cifra con su fuente; sin presupuesto, null y dato faltante (no inventa precios)');
$c = $e['costos'];
check($c['origen'] === 'items_chilecompra' && count($c['lineas']) === 1, 'sin presupuesto XLSX usa las líneas publicadas en ChileCompra');
check($c['lineas'][0]['precio_unitario']['valor'] === null && $c['lineas'][0]['precio_unitario']['estado'] === 'faltante'
    && $c['lineas'][0]['total']['valor'] === null, 'precio unitario y total quedan null con estado faltante');
$tot = array_column($c['totales'], null, 'clave');
check($tot['costo_directo']['valor'] === null && $tot['costo_directo']['estado'] === 'faltante', 'el costo directo no se calcula a ojo');
$ref = array_column($c['referencias'], null, 'clave');
check($ref['monto_estimado']['valor'] === '23000000.00' && str_contains($ref['monto_estimado']['fuente'], 'ChileCompra'), 'el estimado publicado lleva su fuente');
check($ref['monto_oferta']['valor'] === '22500000.00' && str_contains($ref['monto_oferta']['fuente'], 'Carpeta'), 'el monto a ofertar sale de la carpeta');
check($ref['oferta_vs_estimado']['estado'] === 'calculado' && $ref['oferta_vs_estimado']['valor'] === '97.8', 'el % es un cálculo marcado como tal');
check((bool) array_filter($c['faltantes'], static fn (string $f): bool => str_contains($f, 'presupuesto XLSX')), 'falta el presupuesto: queda en faltantes');

seccion('Costos desde el presupuesto XLSX (partidas, APU y pie con su celda)');
$dir = sys_get_temp_dir() . '/licitapp_pc_' . getmypid();
@mkdir($dir);
$xlsx = "$dir/presupuesto.xlsx";
$zip = new ZipArchive();
$zip->open($xlsx, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$celdas = ['A3' => 'Item', 'B3' => 'Descripción', 'C3' => 'Unidad', 'D3' => 'Cantidad', 'E3' => 'P.U. ($)', 'F3' => 'Total ($)',
    'A4' => '1.1', 'B4' => 'Empalme eléctrico', 'C4' => 'un', 'D4' => '4', 'E4' => '1500000', 'F4' => ['D4*E4', '6000000'],
    'A5' => '1.2', 'B5' => 'Luminaria LED', 'C5' => 'un', 'D5' => '40', 'E5' => ['APU!D5', '250000'], 'F5' => ['D5*E5', '10000000'],
    'B7' => 'Costo directo', 'F7' => ['SUM(F4:F5)', '16000000'], 'B8' => 'Total neto', 'F8' => ['F7', '16000000']];
$fila = [];
foreach ($celdas as $ref => $val) {
    preg_match('/^([A-Z])(\d+)$/', $ref, $m);
    $fila[(int) $m[2]][] = is_array($val) ? '<c r="' . $ref . '"><f>' . htmlspecialchars($val[0], ENT_XML1) . '</f><v>' . $val[1] . '</v></c>'
        : (preg_match('/^\d+(\.\d+)?$/', $val) && $m[1] !== 'A' ? '<c r="' . $ref . '"><v>' . $val . '</v></c>' : '<c r="' . $ref . '" t="inlineStr"><is><t>' . htmlspecialchars($val, ENT_XML1) . '</t></is></c>');
}
ksort($fila);
$sheet = '';
foreach ($fila as $n => $cs) {
    $sheet .= '<row r="' . $n . '">' . implode('', $cs) . '</row>';
}
$zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $sheet . '</sheetData></worksheet>');
$zip->addFromString('xl/worksheets/sheet2.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="5"><c r="A5" t="inlineStr"><is><t>Costo por un</t></is></c><c r="D5"><v>250000</v></c></row></sheetData></worksheet>');
$zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
$zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
$zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Presupuesto" sheetId="1" r:id="rId1"/><sheet name="APU" sheetId="2" r:id="rId2"/></sheets></workbook>');
$zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/></Relationships>');
$zip->close();
$eco = guardarItemOferta($cebra['id'], $lid, ['clase' => 'requisito', 'tipo' => 'economico', 'titulo' => 'Anexo económico: presupuesto con precios unitarios'], $autor);
subirDocumentoOferta($cebra['id'], $l, $xlsx, 'Presupuesto Penco.xlsx', ['item_id' => (string) $eco['id'], 'tipo' => 'anexo'], $autor, false);
$g = generarBorradorComercial($cebra['id'], $lid, $autor);
$c2 = $g['version']['estructura']['costos'];
check($g['propuesta']['version_actual'] === 2 && $g['version']['version'] === 2, 'regenerar a mano agrega la v2 (la v1 queda en el historial)');
check($c2['origen'] === 'presupuesto_xlsx' && count($c2['lineas']) === 2, 'con presupuesto, las partidas salen del XLSX');
check($c2['lineas'][1]['precio_unitario']['valor'] === '250000' && $c2['lineas'][1]['apu'] === true && str_contains($c2['lineas'][1]['precio_unitario']['fuente'], 'APU')
    && str_contains($c2['lineas'][1]['precio_unitario']['fuente'], 'fila 5'), 'cada precio cita hoja y fila, y marca si viene del APU');
$tot2 = array_column($c2['totales'], null, 'clave');
check($tot2['costo_directo']['valor'] === '16000000' && str_contains($tot2['costo_directo']['fuente'], 'celda F7'), 'el costo directo cita la celda del pie');
check($tot2['iva']['valor'] === null && $tot2['iva']['estado'] === 'faltante', 'el IVA que el libro no trae queda null (no se calcula)');
check(versionComercial($cebra['id'], $p['id'], 1)['estructura']['costos']['origen'] === 'items_chilecompra', 'la v1 sigue intacta (append-only)');

seccion('Ciclo de revisión humana');
$ex = null;
try { cambiarEstadoPropuesta($cebra['id'], $p['id'], 'aprobada', $autor, true); } catch (InvalidArgumentException $x) { $ex = $x->getMessage(); }
check($ex !== null, 'no se aprueba directo desde borrador');
cambiarEstadoPropuesta($cebra['id'], $p['id'], 'en_revision', $autor);
$ex = null;
try { cambiarEstadoPropuesta($cebra['id'], $p['id'], 'aprobada', $autor, false); } catch (InvalidArgumentException $x) { $ex = $x->getMessage(); }
check($ex !== null && str_contains($ex, 'propuesta comercial'), 'aprobar sin confirmación se rechaza (nombra la propuesta comercial)');
$pa = cambiarEstadoPropuesta($cebra['id'], $p['id'], 'aprobada', $autor, true);
check($pa['estado'] === 'aprobada' && $pa['version_aprobada'] === 2, 'con confirmación humana queda aprobada la v2');

seccion('Enlace en vivo: token, hash, caducidad, revocación y accesos');
$en = crearEnlacePropuesta($cebra['id'], $p['id'], null, 7, $autor);
check(tokenEnlaceValido($en['token']) && strlen($en['token']) === 43, 'token aleatorio de 43 caracteres (256 bits)');
$en2 = crearEnlacePropuesta($cebra['id'], $p['id'], 1, 1, $autor);
check($en2['token'] !== $en['token'] && $en2['enlace']['version'] === 1, 'cada enlace tiene su token y queda ligado a UNA versión');
check((int) valor('SELECT COUNT(*) FROM propuesta_enlaces WHERE token_sha256 = ?', [$en['token']]) === 0
    && valor('SELECT token_sha256 FROM propuesta_enlaces WHERE id = ?', [$en['enlace']['id']]) === hash('sha256', $en['token']), 'en la base solo queda el SHA-256 del token');
check(str_ends_with($en['url'], '/propuesta.php?t=' . $en['token']), 'la URL apunta a la vista pública con el token');
$r = resolverEnlacePropuesta($en['token']);
check($r['estado'] === 'vigente' && $r['version']['version'] === 2 && $r['enlace']['account_id'] === $cebra['id'], 'un token vigente resuelve su versión y su cuenta');
check(resolverEnlacePropuesta(substr($en['token'], 0, 42) . 'x')['estado'] === 'no_existe' && resolverEnlacePropuesta('../../etc')['estado'] === 'no_existe',
    'un token alterado o mal formado no resuelve');
registrarAccesoEnlace($r['enlace'], '10.0.0.1', 'iPhone Safari');
registrarAccesoEnlace($r['enlace'], '10.0.0.1', 'iPhone Safari');
$x = enlacePorId($cebra['id'], $en['enlace']['id']);
check($x['accesos'] === 2 && $x['primer_acceso_at'] !== null && $x['ultimo_acceso_at'] !== null, 'cuenta cuántas veces y cuándo se abrió');
$acc = accesosEnlace($cebra['id'], $x['id']);
check(count($acc) === 2 && $acc[0]['ip_sha256'] !== '10.0.0.1' && strlen((string) $acc[0]['ip_sha256']) === 64, 'cada acceso queda registrado (la IP solo como HMAC)');
check(accesosEnlace($otra['id'], $x['id']) === [] && enlacePorId($otra['id'], $x['id']) === null, 'otra empresa no ve los enlaces ni sus accesos');
$ex = null;
try { crearEnlacePropuesta($cebra['id'], $p['id'], null, 365, $autor); } catch (InvalidArgumentException $z) { $ex = $z; }
check($ex !== null, 'la caducidad tiene tope (1 a 90 días)');
$ex = null;
try { crearEnlacePropuesta($otra['id'], $p['id'], null, 7, ['usuario_id' => $zoe['id'], 'origen' => 'panel']); } catch (InvalidArgumentException $z) { $ex = $z; }
check($ex !== null, 'otra empresa no puede crear un enlace de una propuesta ajena');
$pt = guardarVersionPropuesta($cebra['id'], $lid, 'tecnica', ['contenido' => 'Metodología de ejecución: empalmes, luminarias y bolardos por etapas.'], $autor);
$ex = null;
try { crearEnlacePropuesta($cebra['id'], $pt['id'], null, 7, $autor); } catch (InvalidArgumentException $z) { $ex = $z; }
check($ex !== null, 'solo la propuesta comercial se comparte por enlace');
revocarEnlacePropuesta($cebra['id'], $en2['enlace']['id'], $autor);
check(resolverEnlacePropuesta($en2['token'])['estado'] === 'revocado', 'un enlace revocado deja de mostrarse');
$db->prepare('UPDATE propuesta_enlaces SET expira_at = NOW() - INTERVAL 1 MINUTE WHERE id = ?')->execute([$en2['enlace']['id']]);
$en3 = crearEnlacePropuesta($cebra['id'], $p['id'], null, 1, $autor);
$db->prepare('UPDATE propuesta_enlaces SET expira_at = NOW() - INTERVAL 1 MINUTE WHERE id = ?')->execute([$en3['enlace']['id']]);
check(resolverEnlacePropuesta($en3['token'])['estado'] === 'expirado', 'un enlace caducado deja de mostrarse');
check(in_array('enlace', array_column(bitacoraOferta($cebra['id'], $lid), 'entidad'), true), 'crear y revocar enlaces queda en la bitácora');

seccion('Vista pública: solo lectura, noindex y sin datos de otras cuentas');
$pub = pagina('propuesta.php', 0, ['publico' => true, 'get' => ['t' => $en['token']]]);
check($pub['status'] === 200 && str_contains($pub['cuerpo'], 'Empalmes eléctricos e iluminación peatonal') && str_contains($pub['cuerpo'], 'noindex'), 'el enlace muestra la propuesta y lleva noindex');
check(!str_contains($pub['cuerpo'], '<form') && !str_contains($pub['cuerpo'], 'panel/') && !str_contains($pub['cuerpo'], 'oferta_accion'), 'sin formularios ni enlaces al panel (solo lectura)');
check(str_contains($pub['cuerpo'], 'Versión aprobada') && str_contains($pub['cuerpo'], 'Empresa ficticia'), 'muestra que es la versión aprobada y que usa datos demo');
check(!str_contains($pub['cuerpo'], 'Otra constructora') && !str_contains($pub['cuerpo'], 'zoe@otra.test') && !str_contains($pub['cuerpo'], 'ana@quillay.test'), 'no filtra datos de otras cuentas ni correos');
check(str_contains($pub['cuerpo'], 'name="viewport"') && str_contains($pub['cuerpo'], 'propuesta-vivo.css'), 'lista para móvil (viewport y estilos responsivos)');
$rev = pagina('propuesta.php', 0, ['publico' => true, 'get' => ['t' => $en2['token']]]);
check($rev['status'] === 410 && !str_contains($rev['cuerpo'], 'Costanera'), 'enlace revocado/caducado: 410 sin contenido');
$no = pagina('propuesta.php', 0, ['publico' => true, 'get' => ['t' => 'x']]);
check($no['status'] === 404, 'token inexistente: 404');
check(enlacePorId($cebra['id'], $en['enlace']['id'])['accesos'] === 3, 'la apertura real por la página pública también se registra');

seccion('PPT con marca: archivo .pptx válido, datos reales');
$bin = pptxPropuestaComercial($g['version']['estructura'], ['version' => 2, 'estado' => 'aprobada', 'aprobada_version' => 2]);
file_put_contents("$dir/p.pptx", $bin);
$z = new ZipArchive();
check($z->open("$dir/p.pptx") === true, 'el .pptx es un ZIP válido');
$laminas = 0;
$xmlOk = true;
$todo = '';
for ($i = 0; $i < $z->numFiles; $i++) {
    $nombre = $z->getNameIndex($i);
    if (str_ends_with($nombre, '.xml') || str_ends_with($nombre, '.rels')) {
        $dom = new DOMDocument();
        $xmlOk = $xmlOk && @$dom->loadXML((string) $z->getFromIndex($i)) !== false;
    }
    if (preg_match('~^ppt/slides/slide\d+\.xml$~', $nombre)) {
        $laminas++;
        $todo .= $z->getFromIndex($i);
    }
}
check($laminas === 10 && $xmlOk, '10 láminas (con el resumen ejecutivo del incremento 10) y todo el XML del paquete es válido');
check($z->locateName('ppt/media/logo_blanco.png') !== false && $z->locateName('ppt/media/logo_color.png') !== false, 'incluye el logo de Licitadorapp');
check(str_contains((string) $z->getFromName('ppt/theme/theme1.xml'), '0067D8') && str_contains((string) $z->getFromName('ppt/theme/theme1.xml'), 'E64101'), 'tema con la paleta de marca');
check(str_contains($todo, '9991-12-LE26') && str_contains($todo, 'Empalmes eléctricos e iluminación') && str_contains($todo, '$16.000.000') && str_contains($todo, 'Experiencia del oferente'),
    'las láminas llevan los datos reales (código, obra que calza, costo del presupuesto, criterios)');
check(str_contains($todo, 'Dato faltante'), 'el IVA faltante aparece como «Dato faltante», no como cifra');
$z->close();

seccion('API para el agente de WhatsApp');
$ga = api('propuesta_comercial.php', $keyEscribe, ['get' => ['codigo' => '9991-12-LE26']]);
check(($ga['ok'] ?? false) && $ga['data']['borrador']['estado'] === 'aprobada' && $ga['data']['borrador']['usa_datos_demo'] === true
    && count($ga['data']['borrador']['criterios']) === 3, 'GET devuelve el borrador con criterios, costos y aviso de demo');
check(count($ga['data']['enlaces']) === 3 && !str_contains(json_encode($ga), $en['token']) && !str_contains(json_encode($ga), hash('sha256', $en['token'])),
    'lista los enlaces con sus accesos, sin token ni hash');
$po = api('propuesta_comercial_accion.php', $keyEscribe, ['metodo' => 'POST', 'cuerpo' => ['codigo' => '9991-12-LE26', 'accion' => 'enlace', 'dias' => 3]]);
check(($po['ok'] ?? false) && tokenEnlaceValido(explode('t=', $po['data']['url'])[1] ?? '') && $po['data']['enlace']['version'] === 2,
    'POST accion=enlace entrega la URL del enlace en vivo (para mandarla por WhatsApp)');
// Incremento 10: la propuesta aprobada está en Fase 2; regenerar (cambiar el texto) exige volver antes a la Fase 1.
$bloq = api('propuesta_comercial_accion.php', $keyEscribe, ['metodo' => 'POST', 'cuerpo' => ['codigo' => '9991-12-LE26', 'accion' => 'generar']]);
check(!($bloq['ok'] ?? true) && str_contains((string) ($bloq['error']['mensaje'] ?? ''), 'Fase 1'), 'con la propuesta aprobada (Fase 2), regenerar se bloquea hasta volver a la Fase 1');
$vf = api('propuesta_comercial_accion.php', $keyEscribe, ['metodo' => 'POST', 'cuerpo' => ['codigo' => '9991-12-LE26', 'accion' => 'volver_fase', 'hacia' => 1, 'motivo' => 'Regenerar con datos nuevos']]);
check(($vf['ok'] ?? false) && $vf['data']['fase']['fase'] === 1, 'volver a la Fase 1 por API (con motivo) lo permite');
$gen = api('propuesta_comercial_accion.php', $keyEscribe, ['metodo' => 'POST', 'cuerpo' => ['codigo' => '9991-12-LE26', 'accion' => 'generar']]);
check(($gen['ok'] ?? false) && $gen['data']['borrador']['version'] === 3 && $gen['data']['borrador']['estado'] === 'borrador', 'POST accion=generar crea la v3 en borrador');
$ajena = api('propuesta_comercial.php', $keyOtra, ['get' => ['codigo' => '9991-12-LE26']]);
check(($ajena['ok'] ?? false) && array_key_exists('borrador', $ajena['data']) && $ajena['data']['borrador'] === null, 'otra empresa no ve el borrador ajeno por la API');
$rv = api('propuesta_comercial_accion.php', $keyOtra, ['metodo' => 'POST', 'cuerpo' => ['codigo' => '9991-12-LE26', 'accion' => 'revocar', 'enlace_id' => $en['enlace']['id']]]);
check(!($rv['ok'] ?? false) && enlacePorId($cebra['id'], $en['enlace']['id'])['vigente'], 'otra empresa no puede revocar un enlace ajeno');
$keyLee = emitirApiKey($cebra['id'], 'lee', ['cuentas:leer']);
$sinPermiso = api('propuesta_comercial_accion.php', $keyLee, ['metodo' => 'POST', 'cuerpo' => ['codigo' => '9991-12-LE26', 'accion' => 'generar']]);
check(!($sinPermiso['ok'] ?? false), 'una key de solo lectura no genera ni comparte');

seccion('Panel: carpeta, vista, PPT y gestión de enlaces');
$carpeta = pagina('oferta.php', $ana['id'], ['get' => ['codigo' => '9991-12-LE26']]);
check($carpeta['status'] === 200 && str_contains($carpeta['cuerpo'], 'Borrador de propuesta comercial') && str_contains($carpeta['cuerpo'], 'propuesta_comercial.php?codigo='),
    'la carpeta muestra el borrador comercial con acceso a la vista completa');
$vista = pagina('propuesta_comercial.php', $ana['id'], ['get' => ['codigo' => '9991-12-LE26']]);
check($vista['status'] === 200 && str_contains($vista['cuerpo'], 'Empalmes eléctricos e iluminación') && str_contains($vista['cuerpo'], 'Enlaces en vivo') && str_contains($vista['cuerpo'], 'Revocar'),
    'la vista del panel muestra el borrador y gestiona enlaces (accesos y revocar)');
$ppt = pagina('propuesta_pptx.php', $ana['id'], ['get' => ['codigo' => '9991-12-LE26', 'version' => '2']]);
check($ppt['status'] === 200 && str_starts_with($ppt['cuerpo'], 'PK'), 'el panel descarga el .pptx');
$ajenaPanel = pagina('propuesta_comercial.php', $zoe['id'], ['get' => ['codigo' => '9991-12-LE26']]);
check(!str_contains($ajenaPanel['cuerpo'], 'Empalmes eléctricos e iluminación'), 'otra empresa no ve el borrador ajeno en el panel');
$pptAjeno = pagina('propuesta_pptx.php', $zoe['id'], ['get' => ['codigo' => '9991-12-LE26', 'version' => '2']]);
check(!str_starts_with($pptAjeno['cuerpo'], 'PK'), 'ni descarga su PPT');
$ctxPanel = pagina('contexto_empresa.php', $ana['id']);
check($ctxPanel['status'] === 200 && str_contains($ctxPanel['cuerpo'], 'Perfil ficticio de demostración') && str_contains($ctxPanel['cuerpo'], 'demo'),
    'Configuración → Contexto de la empresa lista cada dato con su fuente y su rótulo demo');

$pc = propuestaComercial($cebra['id'], $lid);
$antes = count(enlacesDePropuesta($cebra['id'], $pc['id']));
$cr = pagina('oferta_accion.php', $ana['id'], ['metodo' => 'POST', 'post' => ['codigo' => '9991-12-LE26', 'accion' => 'crear_enlace', 'dias' => '14', 'volver_a' => 'comercial']]);
$nuevos = enlacesDePropuesta($cebra['id'], $pc['id']);
check(count($nuevos) === $antes + 1 && str_contains(json_encode($cr['flashes'], JSON_UNESCAPED_UNICODE), 'Enlace en vivo creado'), 'el panel crea un enlace con la caducidad elegida');
$rp = pagina('oferta_accion.php', $zoe['id'], ['metodo' => 'POST', 'post' => ['codigo' => '9991-12-LE26', 'accion' => 'revocar_enlace', 'enlace_id' => (string) $nuevos[0]['id']]]);
check(enlacePorId($cebra['id'], $nuevos[0]['id'])['vigente'], 'otra empresa no revoca desde su panel un enlace ajeno');
pagina('oferta_accion.php', $ana['id'], ['metodo' => 'POST', 'post' => ['codigo' => '9991-12-LE26', 'accion' => 'revocar_enlace', 'enlace_id' => (string) $nuevos[0]['id']]]);
check(enlacePorId($cebra['id'], $nuevos[0]['id'])['revocado'], 'el panel revoca el enlace');
pagina('oferta_accion.php', $ana['id'], ['metodo' => 'POST', 'post' => ['codigo' => '9991-12-LE26', 'accion' => 'estado_comercial', 'estado' => 'en_revision']]);
check(propuestaComercial($cebra['id'], $lid)['estado'] === 'en_revision', 'el panel lleva el borrador a revisión');
pagina('contexto_empresa.php', $ana['id'], ['metodo' => 'POST', 'post' => ['accion' => 'agregar', 'seccion' => 'obra', 'titulo' => 'Obra cargada desde el panel', 'fuente_titulo' => 'Acta de recepción']]);
check(in_array('Obra cargada desde el panel', array_column(contextoEmpresa($cebra['id'], 'obra'), 'titulo'), true), 'Configuración → Contexto agrega un dato con su fuente');
foreach (contextoEmpresa($cebra['id'], 'obra') as $x) { if (!$x['es_demo']) { borrarEntradaContexto($cebra['id'], $x['id']); } }

seccion('Borrar los datos demo');
check(borrarLoteDemoContexto(LOTE_DEMO_FICTICIO, $cebra['id']) === count($datos) && contextoEmpresa($cebra['id']) === [], 'el lote ficticio se borra completo y solo él');
guardarEntradaContexto($cebra['id'], ['seccion' => 'obra', 'titulo' => 'Obra propia', 'fuente_titulo' => 'Certificado del mandante'], $autor);
check(borrarLoteDemoContexto(LOTE_DEMO_FICTICIO, $cebra['id']) === 0 && count(contextoEmpresa($cebra['id'])) === 1, 'borrar el lote no toca los datos reales de la empresa');

terminar();
