<?php
/**
 * Ingesta del ZIP masivo: agrupación por código, codificación, vacíos, idempotencia, versionado y fusión con la API.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/ingesta_zip.php';

limpiarBase();

const CABECERA = ['Codigo', 'Link', 'CodigoExterno', 'Nombre', 'Descripcion', 'CriteriosEvaluacion', 'CodigoEstado', 'Estado',
    'CodigoOrganismo', 'NombreOrganismo', 'sector', 'NombreUnidad', 'ComunaUnidad', 'RegionUnidad', 'Tipo', 'CodigoMoneda',
    'VisibilidadMonto', 'MontoEstimado', 'FechaPublicacion', 'FechaCierre', 'FechaAdjudicacion', 'NumeroOferentes',
    'Correlativo', 'CodigoProductoONU', 'Rubro1', 'Rubro2', 'Rubro3', 'Nombre producto genérico', 'Nombre linea Adquisicion',
    'Descripcion linea Adquisicion', 'UnidadMedida', 'Cantidad', 'CodigoProveedor'];

function fila(array $v): array
{
    $base = array_fill_keys(CABECERA, 'NA');
    return array_values(array_merge($base, $v));
}

function crearZip(array $filas, string $codificacion = 'Windows-1252'): string
{
    $csv = fopen('php://temp', 'w+');
    fputcsv($csv, CABECERA, ';', '"', '');
    foreach ($filas as $f) {
        fputcsv($csv, $f, ';', '"', '');
    }
    rewind($csv);
    $contenido = stream_get_contents($csv);
    if ($codificacion !== 'UTF-8') {
        $contenido = mb_convert_encoding($contenido, $codificacion, 'UTF-8');
    }
    $ruta = tempnam(sys_get_temp_dir(), 'licitapp_zip_') . '.zip';
    $zip = new ZipArchive();
    $zip->open($ruta, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('lic_2026-9.csv', $contenido);
    $zip->close();
    touch($ruta, time() - 3600);
    return $ruta;
}

$licA = [
    'CodigoExterno' => '100-1-LE26', 'Nombre' => 'Capacitación en marketing digital para Ñuñoa',
    'Descripcion' => "Primera línea\nsegunda línea", 'CriteriosEvaluacion' => 'Precio ; Experiencia del oferente',
    'CodigoEstado' => '6', 'Estado' => 'Cerrada', 'NombreOrganismo' => 'MUNICIPALIDAD DE ÑUÑOA', 'sector' => 'Municipalidades',
    'RegionUnidad' => 'Región Metropolitana de Santiago ', 'Tipo' => 'LE', 'CodigoMoneda' => 'CLF', 'VisibilidadMonto' => '1',
    'MontoEstimado' => '1500,5', 'FechaPublicacion' => '2026-09-02', 'FechaCierre' => '2026-09-20',
    'FechaAdjudicacion' => '1900-01-01', 'NumeroOferentes' => '3',
];
$itemA1 = ['Correlativo' => '1', 'CodigoProductoONU' => '86111504', 'Rubro1' => 'SERVICIOS EDUCATIVOS',
    'Nombre producto genérico' => 'CURSOS DE CAPACITACIÓN', 'Descripcion linea Adquisicion' => 'Curso de 20 horas', 'Cantidad' => '1'];
$itemA2 = ['Correlativo' => '2', 'CodigoProductoONU' => '80141600', 'Rubro1' => 'SERVICIOS DE GESTIÓN',
    'Nombre producto genérico' => 'PROMOCIÓN', 'Descripcion linea Adquisicion' => 'Material gráfico', 'Cantidad' => '2,5'];
$licB = [
    'CodigoExterno' => '200-2-L126', 'Nombre' => 'Servicio de aseo', 'CodigoEstado' => '8', 'Estado' => 'Adjudicada',
    'Tipo' => 'L1', 'CodigoMoneda' => 'CLP', 'MontoEstimado' => '0', 'FechaPublicacion' => '2026-09-05', 'FechaCierre' => '2026-09-15',
    'Correlativo' => '1', 'Nombre producto genérico' => 'ASEO',
];

// Cada línea se repite por cada oferta recibida (como el archivo real).
$filas = [
    fila($licA + $itemA1 + ['CodigoProveedor' => 'P1']),
    fila($licA + $itemA1 + ['CodigoProveedor' => 'P2']),
    fila($licA + $itemA2 + ['CodigoProveedor' => 'P1']),
    fila($licA + $itemA2 + ['CodigoProveedor' => 'P2']),
    fila($licB + ['CodigoProveedor' => 'P3']),
];

seccion('Primera ingesta (Windows-1252)');
$r = ingestarMes('2026-09', ['archivo' => crearZip($filas)]);
check($r['estado'] === 'completado' && $r['codificacion'] === 'Windows-1252', 'detecta Windows-1252 y completa');
check($r['filas'] === 5 && $r['licitaciones'] === 2 && $r['nuevas'] === 2, '5 filas agrupadas en 2 licitaciones nuevas');
check($r['no_contiguos'] === 0, 'sin bloques no contiguos');
$a = getDB()->query("SELECT * FROM licitaciones WHERE codigo_externo = '100-1-LE26'")->fetch();
check($a['nombre'] === 'Capacitación en marketing digital para Ñuñoa', 'tildes y Ñ convertidas a UTF-8');
check($a['descripcion'] === 'Primera línea segunda línea', 'salto de línea dentro del campo se normaliza');
check((float) $a['monto_estimado'] === 1500.5 && $a['moneda'] === 'CLF', 'decimal con coma y moneda');
check($a['fecha_adjudicacion'] === null, '1900-01-01 queda como vacío');
check($a['fecha_cierre'] === '2026-09-20 00:00:00', 'fecha sin hora');
check($a['region'] === 'Región Metropolitana de Santiago', 'espacios recortados');
check((int) valor('SELECT COUNT(*) FROM licitacion_items WHERE licitacion_id = ?', [$a['id']]) === 2, 'líneas deduplicadas por correlativo (2, no 4)');
check((float) valor('SELECT cantidad FROM licitacion_items WHERE licitacion_id = ? AND correlativo = 2', [$a['id']]) === 2.5, 'cantidad decimal de la línea');
check(str_contains($a['texto_busqueda'], 'CURSOS DE CAPACITACIÓN'), 'texto de búsqueda incluye las líneas');
check(valor("SELECT monto_estimado FROM licitaciones WHERE codigo_externo = '200-2-L126'") === null, 'monto 0 queda como vacío');
check(valor("SELECT estado FROM fuentes_cortes ORDER BY id DESC LIMIT 1") === 'completado', 'corte registrado como completado');

seccion('Reingesta idéntica');
$r = ingestarMes('2026-09', ['archivo' => crearZip($filas)]);
check($r['nuevas'] === 0 && $r['cambiadas'] === 0 && $r['iguales'] === 2, 'idempotente: 2 iguales');
check((int) valor('SELECT COUNT(*) FROM licitacion_versiones') === 0, 'sin versiones nuevas');

seccion('Cambio de fecha de cierre');
$filasMod = $filas;
foreach ([0, 1, 2, 3] as $i) {
    $filasMod[$i] = fila(['FechaCierre' => '2026-09-25'] + $licA + ($i < 2 ? $itemA1 : $itemA2));
}
$r = ingestarMes('2026-09', ['archivo' => crearZip($filasMod)]);
check($r['cambiadas'] === 1, 'detecta 1 licitación cambiada');
check((int) valor("SELECT version FROM licitaciones WHERE codigo_externo = '100-1-LE26'") === 2, 'versión sube a 2');
$cambios = decodificarJson(valor('SELECT cambios FROM licitacion_versiones ORDER BY id DESC LIMIT 1'));
check(isset($cambios['fecha_cierre']) && $cambios['fecha_cierre'][1] === '2026-09-25 00:00:00', 'cambio de cierre registrado con antes/después');

seccion('Fusión con datos más recientes de la API');
$db = getDB();
$db->beginTransaction();
guardarRegistro(['licitacion' => [
    'codigo_externo' => '100-1-LE26', 'nombre' => 'Capacitación en marketing digital para Ñuñoa', 'codigo_estado' => 6,
    'fecha_cierre' => '2026-09-25 15:30:00', 'sector' => null, 'criterios_evaluacion' => null,
], 'items' => []], 'api', date('Y-m-d H:i:s'));
$db->commit();
$a = $db->query("SELECT * FROM licitaciones WHERE codigo_externo = '100-1-LE26'")->fetch();
check($a['fecha_cierre'] === '2026-09-25 15:30:00', 'la API aporta la hora de cierre');
check($a['sector'] === 'Municipalidades' && $a['criterios_evaluacion'] !== null, 'vacíos de la API no borran sector ni criterios');
$r = ingestarMes('2026-09', ['archivo' => crearZip($filasMod)]);
$a = $db->query("SELECT * FROM licitaciones WHERE codigo_externo = '100-1-LE26'")->fetch();
check($a['fecha_cierre'] === '2026-09-25 15:30:00', 'el ZIP (más antiguo, sin hora) no pisa la hora exacta');

seccion('Archivo en UTF-8');
limpiarBase();
$r = ingestarMes('2026-09', ['archivo' => crearZip($filas, 'UTF-8')]);
check($r['codificacion'] === 'UTF-8', 'detecta UTF-8');
check(valor("SELECT nombre FROM licitaciones WHERE codigo_externo = '100-1-LE26'") === 'Capacitación en marketing digital para Ñuñoa', 'sin doble conversión');

seccion('Mes sin datos');
$vacio = tempnam(sys_get_temp_dir(), 'licitapp_zip_') . '.zip';
$zip = new ZipArchive();
$zip->open($vacio, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$zip->addFromString('lic_2026-10.csv', '');
$zip->close();
$r = ingestarMes('2026-10', ['archivo' => $vacio]);
check($r['estado'] === 'completado' && $r['licitaciones'] === 0, 'un mes recién empezado (CSV vacío) no falla');

terminar();
