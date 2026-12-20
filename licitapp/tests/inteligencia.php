<?php
/**
 * Inteligencia de mercado (Fase A): ofertas desde el ZIP (agregadas por proveedor, monedas, RUT), duración del
 * contrato, mercado del rubro por cuenta (incremental), compradores, competidores, contratos por vencer,
 * precios de referencia e historial de la empresa por su RUT.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/ingesta_zip.php';
require_once __DIR__ . '/../config/inteligencia.php';
require_once __DIR__ . '/../config/decisiones.php';

limpiarBase();

const CAB = ['CodigoExterno', 'Nombre', 'Descripcion', 'CodigoEstado', 'Estado', 'CodigoOrganismo', 'NombreOrganismo', 'sector',
    'NombreUnidad', 'RegionUnidad', 'Tipo', 'CodigoMoneda', 'MontoEstimado', 'FechaPublicacion', 'FechaCierre', 'FechaAdjudicacion',
    'NumeroOferentes', 'CantidadReclamos', 'TiempoDuracionContrato', 'UnidadTiempoDuracionContrato', 'Correlativo', 'CodigoProductoONU',
    'Nombre producto genérico', 'Descripcion linea Adquisicion', 'Cantidad', 'RutProveedor', 'NombreProveedor', 'RazonSocialProveedor',
    'Monto Estimado Adjudicado', 'Estado Oferta', 'Moneda de la Oferta', 'Valor Total Ofertado', 'MontoLineaAdjudica',
    'FechaEnvioOferta', 'Oferta seleccionada'];

function zipDe(array $filas): string
{
    $csv = fopen('php://temp', 'w+');
    fputcsv($csv, CAB, ';', '"', '');
    foreach ($filas as $f) {
        fputcsv($csv, array_values(array_merge(array_fill_keys(CAB, 'NA'), $f)), ';', '"', '');
    }
    rewind($csv);
    $ruta = tempnam(sys_get_temp_dir(), 'licitapp_intel_') . '.zip';
    $zip = new ZipArchive();
    $zip->open($ruta, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('lic.csv', mb_convert_encoding(stream_get_contents($csv), 'Windows-1252', 'UTF-8'));
    $zip->close();
    return $ruta;
}

$hace = static fn (string $intervalo): string => date('Y-m-d', strtotime($intervalo));
$muni = ['CodigoOrganismo' => '7000', 'NombreOrganismo' => 'MUNICIPALIDAD DE PRUEBA', 'sector' => 'Municipalidades',
    'RegionUnidad' => 'Región de Valparaíso', 'NombreUnidad' => 'Adquisiciones', 'CantidadReclamos' => '321'];
$hosp = ['CodigoOrganismo' => '8000', 'NombreOrganismo' => 'HOSPITAL REGIONAL', 'sector' => 'Salud',
    'RegionUnidad' => 'Región del Biobío', 'NombreUnidad' => 'Abastecimiento', 'CantidadReclamos' => '55'];
$adj = static fn (string $codigo, string $nombre, array $org, string $adjudicada, string $duracion, string $unidad, string $monto): array => [
    'CodigoExterno' => $codigo, 'Nombre' => $nombre, 'CodigoEstado' => '8', 'Estado' => 'Adjudicada', 'Tipo' => 'LE', 'CodigoMoneda' => 'CLP',
    'FechaPublicacion' => date('Y-m-d', strtotime($adjudicada . ' -40 days')), 'FechaCierre' => date('Y-m-d', strtotime($adjudicada . ' -20 days')),
    'FechaAdjudicacion' => $adjudicada, 'TiempoDuracionContrato' => $duracion, 'UnidadTiempoDuracionContrato' => $unidad,
    'Monto Estimado Adjudicado' => $monto, 'NumeroOferentes' => '2',
] + $org;
$oferta = static fn (string $rut, string $nombre, string $valor, bool $gana, string $moneda = 'Peso Chileno'): array => [
    'RutProveedor' => $rut, 'NombreProveedor' => $nombre, 'RazonSocialProveedor' => "$nombre LIMITADA", 'Estado Oferta' => 'Aceptada',
    'Moneda de la Oferta' => $moneda, 'Valor Total Ofertado' => $valor, 'MontoLineaAdjudica' => $gana ? $valor : '0',
    'FechaEnvioOferta' => date('Y-m-d', strtotime('-400 days')), 'Oferta seleccionada' => $gana ? 'Seleccionada' : 'No Seleccionada',
];
$linea = static fn (int $n, string $producto): array => ['Correlativo' => (string) $n, 'Nombre producto genérico' => $producto, 'Cantidad' => '1'];

$l1 = $adj('900-1-LE24', 'Campaña comunicacional de verano', $muni, $hace('-22 months'), '24', '4', '8000000');
$l2 = $adj('900-2-LE25', 'Servicio de publicidad digital', $muni, $hace('-10 months'), '90', '2', '100');
$l2['CodigoMoneda'] = 'CLF';
$l3 = $adj('900-3-LE25', 'Compra de neumáticos', $muni, $hace('-5 months'), '12', '4', '2000000');
$l4 = ['CodigoExterno' => '900-4-LE25', 'Nombre' => 'Diseño gráfico y campaña de difusión', 'CodigoEstado' => '7', 'Estado' => 'Desierta',
    'Tipo' => 'LE', 'FechaPublicacion' => $hace('-3 months'), 'FechaCierre' => $hace('-2 months'), 'NumeroOferentes' => '2'] + $hosp;
$l5 = $adj('900-5-LE25', 'Servicio de asesoría', $hosp, $hace('-4 months'), '6', '1', '1000000');
$l5['Descripcion'] = 'Incluye apoyo en marketing digital';
$l6 = $adj('900-6-LE25', 'Video institucional y plan de medios', $hosp, $hace('-8 months'), '12', '4', '15000000');

$filas = [
    $l1 + $linea(1, 'CAMPAÑA RADIAL') + $oferta('77.666.666-1', 'AGENCIA UNO', '5000000', true),
    $l1 + $linea(1, 'CAMPAÑA RADIAL') + $oferta('76.000.001-3', 'MEDIOS DOS', '6000000', false),
    $l1 + $linea(2, 'AFICHES') + $oferta('77.666.666-1', 'AGENCIA UNO', '3000000', true),
    $l1 + $linea(2, 'AFICHES') + $oferta('76.000.001-3', 'MEDIOS DOS', '3000000', false),
    $l2 + $linea(1, 'PUBLICIDAD EN REDES') + $oferta('76.000.001-3', 'MEDIOS DOS', '100', true, 'Unidad de Fomento'),
    $l3 + $linea(1, 'NEUMÁTICOS') + $oferta('99.999.999-9', 'GOMAS SPA', '2000000', true),
    $l4 + $linea(1, 'DISEÑO') + $oferta('77.666.666-1', 'AGENCIA UNO', '4000000', false),
    $l4 + $linea(1, 'DISEÑO') + $oferta('76.000.001-3', 'MEDIOS DOS', '4500000', false),
    $l5 + $linea(1, 'ASESORÍA') + $oferta('76.000.001-3', 'MEDIOS DOS', '1000000', true),
    $l6 + $linea(1, 'VIDEO') + $oferta('77.666.666-1', 'AGENCIA UNO', '15000000', true),
];
$zip = zipDe($filas);
ingestarMes('2025-01', ['archivo' => $zip]);

seccion('Ofertas desde el ZIP');
$id1 = licitacionIdPorCodigo('900-1-LE24');
$ofertas1 = array_column(ofertasLicitacion($id1), null, 'rut');
check(count($ofertas1) === 2 && (int) $ofertas1['77666666-1']['lineas_ofertadas'] === 2 && (int) $ofertas1['77666666-1']['lineas_ganadas'] === 2,
    'una fila por proveedor: las líneas se suman');
check((float) $ofertas1['77666666-1']['total_adjudicado_clp'] === 8000000.0 && (float) $ofertas1['76000001-3']['total_ofertado_clp'] === 9000000.0
    && $ofertas1['76000001-3']['total_adjudicado_clp'] === null, 'montos ofertados y adjudicados por proveedor');
check((int) valor('SELECT COUNT(*) FROM proveedores WHERE rut = ?', ['77666666-1']) === 1 && valor('SELECT nombre FROM proveedores WHERE rut = ?', ['77666666-1']) === 'AGENCIA UNO',
    'el proveedor se identifica por RUT normalizado');
$o2 = ofertasLicitacion(licitacionIdPorCodigo('900-2-LE25'))[0];
check($o2['moneda'] === 'CLF' && (float) $o2['total_adjudicado_clp'] === round(100 * tasaClp('CLF')), 'oferta en UF convertida a pesos');
check((float) valor('SELECT monto_adjudicado_clp FROM licitaciones WHERE id = ?', [$id1]) === 8000000.0, 'monto adjudicado de la licitación en pesos');
check((float) valor('SELECT duracion_meses FROM licitaciones WHERE id = ?', [$id1]) === 24.0
    && abs((float) valor("SELECT duracion_meses FROM licitaciones WHERE codigo_externo = '900-2-LE25'") - 2.96) < 0.01
    && valor("SELECT duracion_meses FROM licitaciones WHERE codigo_externo = '900-5-LE25'") === null, 'duración del contrato: meses, días y sin dato');
check((int) valor('SELECT reclamos_organismo FROM licitaciones WHERE id = ?', [$id1]) === 321, 'reclamos del organismo');
$huella = valor('SELECT ofertas_huella FROM licitaciones WHERE id = ?', [$id1]);
ingestarMes('2025-01', ['archivo' => $zip]);
check(valor('SELECT ofertas_huella FROM licitaciones WHERE id = ?', [$id1]) === $huella && (int) valor('SELECT COUNT(*) FROM ofertas') === 8,
    'reingestar lo mismo no duplica ni reescribe');
check(montoPlausible(5e20) === null && montoPlausible(-1.0) === null && montoPlausible(15000000.0) === 15000000.0, 'descarta montos imposibles tipeados por proveedores');
check(montoPlausibleSegun(300000000.0, 12500000.0) === null && montoPlausibleSegun(200000000.0, 12500000.0) === 200000000.0
    && montoPlausibleSegun(5000000.0, 1.0) === 5000000.0 && montoPlausibleSegun(5000000.0, null) === 5000000.0,
    'monto absurdo frente al estimado (más de 20 veces) se descarta; con estimado simbólico o sin estimado, no se compara');
check(normalizarRut('1234567890123-4') === null, 'descarta RUT imposibles (más de 9 dígitos)');
check(visibilidadMonto('1') === 1 && visibilidadMonto('0') === 0 && visibilidadMonto('2000') === null && visibilidadMonto('NA') === null,
    'visibilidad del monto: solo 0 o 1 (en marzo de 2026 llegó un valor imposible)');
check(normalizarRut('7.654.321-k') === '7654321-K' && rutValido('77666666-1') && !rutValido('77666666-2') && rutValido('76555555-8'), 'RUT normalizado y dígito verificador');
@unlink($zip);

seccion('Filas dañadas');
$ferreteria = ['CodigoOrganismo' => '7100', 'NombreOrganismo' => 'SERVICIO DE PRUEBA', 'sector' => 'Otros'] + $muni;
$buena = $adj('900-9-LE26', 'Compra de clavos', $ferreteria, $hace('-2 months'), '6', '4', '900000') + $linea(1, 'CLAVOS') + $oferta('99.999.999-9', 'GOMAS SPA', '900000', true);
$zip = zipDe([$buena, $adj('900-10-LE26', 'Compra de "tornillos', $ferreteria, $hace('-2 months'), '6', '4', '1') + ['columna de más' => 'x'],
    $adj('2446;68-LE26', 'Texto cortado', $ferreteria, $hace('-2 months'), '6', '4', '1')]);
$r = ingestarMes('2025-04', ['archivo' => $zip]);
@unlink($zip);
check(licitacionIdPorCodigo('900-9-LE26') !== null && licitacionIdPorCodigo('900-10-LE26') === null && licitacionIdPorCodigo('2446;68-LE26') === null
    && ($r['mal_formadas'] ?? null) === 2, 'filas con columnas de más o código imposible se omiten y se cuentan; el resto del mes entra');

seccion('Estados del ZIP');
$l7 = $adj('900-7-LE25', 'Neumáticos para camiones', $muni, $hace('-3 months'), '0', '0', '500000');
$l7['CodigoEstado'] = '9';
$l8 = $adj('900-8-LE26', 'Neumáticos para ambulancias', $muni, $hace('-1 month'), '0', '0', '700000');
$l8['CodigoEstado'] = '6';
$l8['Estado'] = 'Cerrada';
$zip = zipDe([
    $l7 + $linea(1, 'NEUMÁTICOS') + $oferta('99.999.999-9', 'GOMAS SPA', '500000', true),
    $l8 + $linea(1, 'NEUMÁTICOS') + $oferta('99.999.999-9', 'GOMAS SPA', '700000', true),
]);
ingestarMes('2025-02', ['archivo' => $zip]);
@unlink($zip);
$o7 = ofertasLicitacion(licitacionIdPorCodigo('900-7-LE25'))[0];
$o8 = ofertasLicitacion(licitacionIdPorCodigo('900-8-LE26'))[0];
check((int) $o7['lineas_ganadas'] === 1 && (float) $o7['total_adjudicado_clp'] === 500000.0, 'código 9 también es adjudicada');
check((int) $o8['lineas_ganadas'] === 0 && $o8['total_adjudicado_clp'] === null
    && valor("SELECT monto_adjudicado_clp FROM licitaciones WHERE codigo_externo = '900-8-LE26'") === null,
    'una oferta "seleccionada" en una licitación cerrada no cuenta como ganada');
check(in_array('900-7-LE25', array_column(buscarLicitaciones(['estado' => 'adjudicadas', 'q' => 'neumáticos'], 10, 0)['items'], 'codigo'), true)
    && contarLicitaciones(['estado' => 'cerradas', 'q' => 'neumáticos']) === 1, 'Buscar reconoce los códigos del ZIP');

seccion('Mercado del rubro');
$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$otra = crearCuentaConPerfil('Constructora', ['servicios' => ['neumáticos'], 'umbral' => 50]);
$r = calcularMercadoCuenta($cebra['id']);
$enRubro = array_map('strval', getDB()->query("SELECT l.codigo_externo FROM mercado_cuenta m JOIN licitaciones l ON l.id = m.licitacion_id
    WHERE m.account_id = {$cebra['id']} ORDER BY l.codigo_externo")->fetchAll(PDO::FETCH_COLUMN));
check($enRubro === ['900-1-LE24', '900-2-LE25', '900-4-LE25', '900-6-LE25'], 'del rubro: el tema está en el nombre (no solo en la descripción, ni otro rubro)');
check(!$r['incremental'] && estadoMercado($cebra['id'])['licitaciones'] === 4, 'primer cálculo completo');
check(calcularMercadoCuenta($cebra['id'])['incremental'] && calcularMercadoCuenta($cebra['id'])['candidatas'] === 0, 'después, solo lo nuevo');
calcularMercadoCuenta($otra['id']);
check((int) valor('SELECT COUNT(*) FROM mercado_cuenta WHERE account_id = ?', [$otra['id']]) === 3, 'cada cuenta tiene su propio mercado (las 3 de neumáticos)');
guardarPerfil($cebra['id'], array_merge(perfilCebra(), ['exclusiones' => array_merge(perfilCebra()['exclusiones'], ['video institucional'])]));
check(estadoMercado($cebra['id'])['desactualizado'], 'un cambio de perfil deja el mercado desactualizado');
$r = calcularMercadoCuenta($cebra['id']);
check(!$r['incremental'] && estadoMercado($cebra['id'])['licitaciones'] === 3 && !estadoMercado($cebra['id'])['desactualizado'], 'y se recalcula completo respetando exclusiones');
guardarPerfil($cebra['id'], perfilCebra());
calcularMercadoCuenta($cebra['id']);

seccion('Compradores');
$resumen = resumenMercado($cebra['id']);
check($resumen['licitaciones'] === 4 && $resumen['compradores'] === 2 && $resumen['proveedores'] === 2, 'resumen del mercado');
$comp = array_column(compradoresRubro($cebra['id'], [], 10, 0)['filas'], null, 'codigo');
check($comp['8000']['monto'] === 15000000.0 && $comp['7000']['monto'] === 8000000.0 + round(100 * tasaClp('CLF')), 'gasto adjudicado del rubro por organismo');
check((string) array_key_first($comp) === '8000', 'ordenados por gasto');
check($comp['8000']['desiertas'] === 1 && $comp['7000']['por_vencer'] === 1 && $comp['7000']['reclamos'] === 321, 'desiertas, contratos por vencer y reclamos');
check(compradoresRubro($cebra['id'], ['region' => 'Región del Biobío'], 10, 0)['total'] === 1, 'filtro por región');
$ficha = fichaComprador($cebra['id'], '7000');
check($ficha['nombre'] === 'MUNICIPALIDAD DE PRUEBA' && $ficha['licitaciones_total'] === 5 && $ficha['rubro']['licitaciones'] === 2, 'ficha: total del organismo y su parte del rubro');
check($ficha['proveedores'][0]['nombre'] === 'AGENCIA UNO', 'ficha: quién le vende (por nombre comercial, el que más ganó primero)');
check(array_sum($ficha['por_mes']) === 2 && count($ficha['por_vencer']) === 1, 'ficha: estacionalidad y contratos por vencer');
check(fichaComprador($cebra['id'], 'NO-EXISTE') === null, 'organismo inexistente → null');

seccion('Competidores');
$rivales = array_column(competidoresRubro($cebra['id'], [], 10, 0)['filas'], null, 'rut');
check(count($rivales) === 2 && !isset($rivales['99999999-9']), 'solo proveedores del rubro');
check($rivales['77666666-1']['ofertas'] === 3 && $rivales['77666666-1']['ganadas'] === 2 && $rivales['77666666-1']['tasa'] === 67, 'ofertas, adjudicaciones y tasa de éxito');
check($rivales['77666666-1']['monto'] === 23000000.0 && $rivales['77666666-1']['compradores'] === 2, 'monto ganado y compradores donde gana');
$fc = fichaCompetidor($cebra['id'], (int) $rivales['76000001-3']['id']);
check($fc['rubro']['ganadas'] === 1 && $fc['total']['ganadas'] === 2 && count($fc['participaciones']) === 3, 'ficha: en el rubro y en todo Mercado Público');
check($fc['contra_ti'] === null, 'sin RUT de la empresa no hay enfrentamientos');

seccion('Contratos por vencer');
$v = contratosPorVencer($cebra['id'], ['meses' => 12], 10, 0);
check($v['total'] === 2 && array_column($v['filas'], 'codigo_externo') === ['900-1-LE24', '900-6-LE25'] && $v['filas'][0]['ganador'] === 'AGENCIA UNO',
    '24 meses adjudicado hace 22 y 12 meses hace 8 → vencen en ~2 y ~4 meses, con su incumbente');
check(contratosPorVencer($cebra['id'], ['meses' => 3], 10, 0)['total'] === 1, 'el horizonte acota');
check(abs(strtotime($v['filas'][0]['fin']) - strtotime($hace('-22 months') . ' +' . round(24 * 30.44) . ' days')) < 86400, 'fin estimado = adjudicación + duración');
check(contratosPorVencer($cebra['id'], ['meses' => 1], 10, 0)['total'] === 0, 'fuera del horizonte no aparece');
check(contratosPorVencer($otra['id'], ['meses' => 12], 10, 0)['total'] === 1 && contratosPorVencer($otra['id'], ['meses' => 6], 10, 0)['total'] === 0,
    'cada cuenta ve los contratos de su rubro (neumáticos vence en ~7 meses)');

seccion('Precios de referencia e historial propio');
$ref = referenciasPrecio($cebra['id'], ['id' => 0, 'nombre' => 'Campaña de difusión y publicidad digital', 'organismo_codigo' => '7000']);
check($ref['en_rubro'] && $ref['filas'] && $ref['filas'][0]['organismo_codigo'] === '7000', 'parecidas adjudicadas, primero del mismo comprador');
check(referenciasPrecio($cebra['id'], ['id' => 0, 'nombre' => 'Compra de neumáticos', 'organismo_codigo' => '7000'])['filas'] === [],
    'sin palabras en común con el mercado de la cuenta, no hay referencias');
check(historialEmpresa($cebra['id']) === null, 'sin RUT no hay historial propio');
$lanzo = false;
try {
    guardarRutEmpresa($cebra['id'], '77.666.666-2');
} catch (InvalidArgumentException) {
    $lanzo = true;
}
check($lanzo, 'rechaza un RUT con dígito verificador incorrecto');
getDB()->prepare('UPDATE perfiles SET rut_empresa = ? WHERE account_id = ?')->execute(['77666666-1', $cebra['id']]);
$h = historialEmpresa($cebra['id']);
check($h['ofertas'] === 3 && $h['ganadas'] === 2 && $h['monto'] === 23000000.0, 'con RUT: historial real de ofertas y adjudicaciones');
check(historialEmpresa($cebra['id'], ['organismo' => '8000'])['ganadas'] === 1, 'historial con un comprador');
$t = enfrentamientos($cebra['id'], (int) $rivales['76000001-3']['id']);
check($t === ['veces' => 2, 'ganaste' => 1, 'gano' => 0], 'enfrentamientos contra un competidor');
check(guardarRutEmpresa($cebra['id'], '') === null && proveedorDeCuenta($cebra['id']) === null, 'se puede borrar el RUT');

seccion('Tipo de comprador');
$casos = [
    ['ILUSTRE MUNICIPALIDAD DE VIÑA DEL MAR', null, 'municipio'],
    ['I. MUNICIPALIDAD DE LA FLORIDA', 'Municipalidades', 'municipio'],
    ['ASOCIACIÓN DE MUNICIPIOS PARA LA SEGURIDAD COMUNITARIA', null, 'municipio'],
    ['CORPORACION MUNICIPAL DE DEPORTES DE PUENTE ALTO', 'Otros', 'corp_municipal'],
    ['CORP CULTURAL DE LA ILUSTRE MUNICIPALIDAD DE SANTIAGO', null, 'corp_municipal'],
    ['Corporación de Educación y Salud de Las Condes', 'Municipalidades', 'corp_municipal'],
    ['SERVICIO DE SALUD DEL MAULE HOSPITAL DE CURICO', 'Salud', 'salud'],
    ['HOSPITAL COMPLEJO ASISTENCIAL PADRE LAS CASAS', 'Otros', 'salud'],
    ['DR. VICTOR HUGO MOLL DE CABILDO', 'Salud', 'salud'],
    ['UNIVERSIDAD DE CHILE', 'Gob. Central, Universidades', 'universidad'],
    ['CENTRO DE FORMACIÓN TÉCNICA ESTATAL REGIÓN ARICA Y PARINACOTA', 'Otros', 'universidad'],
    ['SERVICIO LOCAL DE EDUCACIÓN PÚBLICA DE VALDIVIA', null, 'educacion'],
    ['FUNDACION EDUCACIONAL PARA EL DESAROLLO INTEGRAL DE LA NIÑEZ', 'Otros', 'educacion'],
    ['SUBSECRETARIA PARA LAS FUERZAS ARMADAS', 'Gob. Central, Universidades', 'ministerio'],
    ['SERVICIO DE REGISTRO CIVIL E IDENTIFICACION', 'Gob. Central, Universidades', 'servicio'],
    ['CORP NACIONAL FORESTAL', 'Gob. Central, Universidades', 'servicio'],
    ['DELEGACIÓN PRESIDENCIAL REGIONAL DE ÑUBLE', 'Gob. Central, Universidades', 'regional'],
    ['DIRECCION GENERAL DE GENDARMERIA DE CHIL', 'Gob. Central, Universidades', 'defensa'],
    ['MINISTERIO DE OBRAS PUBLICAS DIREC CION GRAL DE OO PP DCYF', 'Obras Públicas', 'obras'],
    ['MINISTERIO PUBLICO', 'Legislativo y judicial', 'justicia'],
    ['CORP DE ASISTENCIA JUDICIAL DE LA REGION DE VALPARAISO', 'Gob. Central, Universidades', 'justicia'],
    ['EMPRESA DE TRANSPORTE DE PASAJEROS METRO S A', 'Otros', 'empresa'],
    ['FUNDACION IMAGEN DE CHILE', null, 'fundacion'],
    ['Centro Ideactiva', null, 'otro'],
];
$errores = array_filter($casos, static fn (array $c): bool => tipoComprador($c[0], $c[1]) !== $c[2]);
check(!$errores, 'clasifica nombres reales de organismos' . ($errores ? ': ' . implode(', ', array_column($errores, 0)) : ''));
check(count(TIPOS_COMPRADOR) === count(REGLAS_TIPO_COMPRADOR) + 1 && !array_diff_key(REGLAS_TIPO_COMPRADOR, TIPOS_COMPRADOR), 'cada regla tiene su etiqueta (más "Otros")');
check(opcionesMercado($cebra['id'])['tipos'] === ['municipio' => 1, 'salud' => 1], 'el filtro ofrece solo los tipos del mercado, con cuántos organismos');
$soloSalud = compradoresRubro($cebra['id'], ['tipo' => 'salud'], 10, 0);
check($soloSalud['total'] === 1 && $soloSalud['filas'][0]['codigo'] === '8000' && $soloSalud['filas'][0]['tipo'] === 'salud', 'compradores: filtra por tipo');
check(compradoresRubro($cebra['id'], ['tipo' => 'universidad'], 10, 0)['total'] === 0, 'un tipo sin organismos no devuelve nada');
check(fichaComprador($cebra['id'], '7000')['tipo'] === 'municipio', 'la ficha muestra el tipo');
$deMuni = count(array_filter($v['filas'], static fn (array $x): bool => $x['organismo_codigo'] === '7000'));
check(contratosPorVencer($cebra['id'], ['meses' => 12, 'tipo' => 'municipio'], 10, 0)['total'] === $deMuni, 'contratos por vencer: filtra por tipo');
$rivalesSalud = array_column(competidoresRubro($cebra['id'], ['tipo' => 'salud'], 10, 0)['filas'], null, 'rut');
check(isset($rivalesSalud['77666666-1']) && $rivalesSalud['77666666-1']['compradores'] === 1 && $rivalesSalud['77666666-1']['ofertas'] < $rivales['77666666-1']['ofertas'],
    'competidores: cuenta solo lo ofertado a ese tipo de comprador');

seccion('Montos absurdos del ZIP');
$absurda = $adj('900-8-LE25', 'Campaña de radio', $muni, $hace('-6 months'), '6', '4', '774096450848');
$absurda['MontoEstimado'] = '12500000';
$zipAbsurda = zipDe([$absurda + $linea(1, 'RADIO') + $oferta('77.666.666-1', 'AGENCIA UNO', '774096450848', true)]);
ingestarMes('2025-02', ['archivo' => $zipAbsurda]);
@unlink($zipAbsurda);
$idAbsurda = licitacionIdPorCodigo('900-8-LE25');
check(valor('SELECT monto_adjudicado_clp FROM licitaciones WHERE id = ?', [$idAbsurda]) === null
    && valor('SELECT total_adjudicado_clp FROM ofertas WHERE licitacion_id = ?', [$idAbsurda]) === null
    && (float) valor('SELECT total_adjudicado FROM ofertas WHERE licitacion_id = ?', [$idAbsurda]) === 774096450848.0,
    'la ingesta deja nulo el monto en pesos absurdo (y conserva el original)');

terminar();
