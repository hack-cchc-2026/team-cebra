<?php
/**
 * Catálogo oficial de ubicaciones de Chile (geo_chile.php): 16 regiones, 56 provincias y 346 comunas con código CUT,
 * sin duplicados ni comunas en la región equivocada, y la resolución de las redacciones con que vienen en los datos.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/geo_chile.php';

$cat = geoCatalogo();
$regiones = geoRegiones();
$provincias = $cat['provincias'];
$comunas = $cat['comunas'];

seccion('Conteos oficiales');
check(count($regiones) === 16, '16 regiones');
check(count($provincias) === 56, '56 provincias: ' . count($provincias));
check(count($comunas) === 346, '346 comunas: ' . count($comunas));
$esperadas = ['15' => [4, 2], '01' => [7, 2], '02' => [9, 3], '03' => [9, 3], '04' => [15, 3], '05' => [38, 8], '13' => [52, 6], '06' => [33, 3],
    '07' => [30, 4], '16' => [21, 3], '08' => [33, 3], '09' => [32, 2], '14' => [12, 2], '10' => [30, 4], '11' => [10, 4], '12' => [11, 4]];
$mal = [];
foreach ($esperadas as $cut => [$nComunas, $nProvincias]) {
    $cut = str_pad((string) $cut, 2, '0', STR_PAD_LEFT); // las claves numéricas de PHP pierden el formato
    $nc = count(geoComunasDeRegion($cut));
    $np = count(array_filter($provincias, static fn (array $p): bool => $p['region'] === $cut));
    if ($nc !== $nComunas || $np !== $nProvincias) {
        $mal[] = "$cut: $nc comunas / $np provincias";
    }
}
check($mal === [], 'comunas y provincias por región según la división vigente (RM 52/6, Valparaíso 38/8, Ñuble 21/3…) ' . implode('; ', $mal));
check(array_column($regiones, 'corto') === ['Arica y Parinacota', 'Tarapacá', 'Antofagasta', 'Atacama', 'Coquimbo', 'Valparaíso', 'Metropolitana de Santiago',
    "O'Higgins", 'Maule', 'Ñuble', 'Biobío', 'La Araucanía', 'Los Ríos', 'Los Lagos', 'Aysén', 'Magallanes'], 'regiones de norte a sur, con Ñuble entre Maule y Biobío');

seccion('Sin duplicados y cada comuna en su región');
$cuts = array_map(static fn (array $c): string => $c['cut'], $comunas);
check(count(array_unique($cuts)) === 346 && !array_filter($cuts, static fn (string $c): bool => !preg_match('/^\d{5}$/', $c)), 'códigos CUT de comuna únicos, de 5 dígitos');
$nombres = array_map(static fn (array $c): string => normalizarNombreLugar($c['nombre']), $comunas);
check(count(array_unique($nombres)) === 346, 'nombres de comuna únicos en todo Chile (sin distinguir tildes ni mayúsculas)');
$incoherentes = array_filter($comunas, static fn (array $c): bool => substr($c['cut'], 0, 3) !== $c['provincia'] || substr($c['cut'], 0, 2) !== $c['region']
    || ($provincias[$c['provincia']]['region'] ?? null) !== $c['region']);
check($incoherentes === [], 'el código de cada comuna empieza con el de su provincia y su región, y la provincia es de esa región');
check(!array_filter($provincias, static fn (array $p): bool => !array_filter($comunas, static fn (array $c): bool => $c['provincia'] === $p['cut'])), 'ninguna provincia vacía');
$nuble = array_filter($comunas, static fn (array $c): bool => $c['region'] === '16');
check(count($nuble) === 21 && !array_filter($nuble, static fn (array $c): bool => !str_starts_with($c['cut'], '16'))
    && geoComuna('16101')['nombre'] === 'Chillán' && geoComuna('16303')['nombre'] === 'Ñiquén' && geoProvincia('163')['nombre'] === 'Punilla',
    'Ñuble con sus 21 comunas y códigos CUT 16xxx (Chillán 16101, Ñiquén 16303, provincia de Punilla 163)');
check(geoComuna('13101')['nombre'] === 'Santiago' && geoComuna('05101')['nombre'] === 'Valparaíso' && geoComuna('08101')['nombre'] === 'Concepción'
    && geoComuna('11101')['nombre'] === 'Coyhaique' && geoComuna('09112')['nombre'] === 'Padre Las Casas', 'nombres oficiales (Coyhaique, Padre Las Casas)');
$choques = [];
$vistas = [];
foreach ($comunas as $c) {
    foreach (array_merge([$c['nombre']], $c['variantes']) as $v) {
        $n = normalizarNombreLugar($v);
        if (isset($vistas[$n]) && $vistas[$n] !== $c['cut']) {
            $choques[] = $v;
        }
        $vistas[$n] = $c['cut'];
    }
}
check($choques === [], 'ninguna variante apunta a dos comunas ' . implode(', ', $choques));
$fuera = [];
foreach ($regiones as $r) {
    $cut = $r['cut'];
    foreach (array_filter([$r['capital'], $r['homonima']]) as $c) {
        if (geoComuna($c)['region'] !== $cut) {
            $fuera[] = $c;
        }
    }
}
check($fuera === [], 'capitales y comunas homónimas dentro de su región');

seccion('Regiones en cualquier redacción');
$casos = ['Región Metropolitana de Santiago' => '13', 'RM' => '13', 'R.M.' => '13', 'Metropolitana' => '13', 'santiago' => '13', 'XIII' => '13',
    'Región del Libertador General Bernardo O´Higgins' => '06', "O'Higgins" => '06', 'Región del Ñuble' => '16', 'Región de Ñuble' => '16', 'nuble' => '16',
    'Región de los Lagos' => '10', 'Los Ríos' => '14', 'Región Aysén del General Carlos Ibáñez del Campo' => '11', 'Aisén' => '11',
    'Región de Magallanes y de la Antártica' => '12', 'Bío Bío' => '08', 'VIII' => '08', 'Región V' => '05', '13' => '13', 'Región de la Araucanía' => '09',
    'Arica y Parinacota' => '15', 'Extranjero' => null, 'Los' => null, '' => null];
$mal = [];
foreach ($casos as $texto => $esperado) {
    if (geoResolverRegion((string) $texto) !== $esperado) {
        $mal[] = "$texto → " . var_export(geoResolverRegion((string) $texto), true);
    }
}
check($mal === [], 'nombres oficiales, de ChileCompra, cortos, alias (RM, Santiago), romanos y códigos ' . implode('; ', $mal));
$mal = [];
foreach ($regiones as $r) {
    $cut = $r['cut'];
    foreach (array_merge([$r['nombre'], $r['corto']], $r['alias']) as $a) {
        if (geoResolverRegion($a) !== $cut) {
            $mal[] = $a;
        }
    }
}
check($mal === [], 'cada alias del catálogo resuelve a su propia región ' . implode(', ', $mal));

seccion('Comunas en cualquier redacción');
$casos = ['Santiago' => '13101', 'SANTIAGO CENTRO' => '13101', 'Til Til' => '13303', 'Tiltil' => '13303', 'Puerto Natales' => '12401', 'Trehuaco' => '16207',
    'Marchigue' => '06204', 'Alto Bio Bio' => '08314', 'Chol Chol' => '09121', 'Las Guaitecas' => '11203', 'Puerto Saavedra' => '09116',
    'San Vicente de Tagua Tagua' => '06117', 'Torres del Payne' => '12402', 'Municipalidad de Concepción' => '08101', 'concepcion' => '08101',
    'Los Lagos' => '14104', 'Calera' => '05502', 'Calera de Tango' => '13403', '8101' => '08101', 'Gotham' => null];
$mal = [];
foreach ($casos as $texto => $esperado) {
    if (geoResolverComuna((string) $texto) !== $esperado) {
        $mal[] = "$texto → " . var_export(geoResolverComuna((string) $texto), true);
    }
}
check($mal === [], 'variantes de ChileCompra ("Santiago Centro", "Til Til", "Puerto Natales"…), prefijos y códigos ' . implode('; ', $mal));
check(geoResolverComuna('Los Lagos', '10') === null && geoResolverComuna('Los Lagos', '14') === '14104', 'la comuna Los Lagos es de Los Ríos, no de la Región de Los Lagos');
check(geoComunaHomonima('13') === '13101' && geoComunaHomonima('05') === '05101' && geoComunaHomonima('08') === null && geoCapitalRegional('08') === '08101',
    'homónima: Metropolitana → Santiago, Valparaíso → Valparaíso; Biobío no tiene, su capital es Concepción');
check(geoComunaHomonima('07') === null && geoComunaHomonima('11') === null, 'Maule y Aysén no preseleccionan su comuna homónima (no son la ciudad que da nombre a la región)');

seccion('Filtro SQL');
limpiarBase();
$db = getDB();
$ins = $db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, region, comuna, moneda, fecha_publicacion, fecha_cierre, texto_busqueda, huella, origen, fuente_ultima, ingested_at)
    VALUES (?, 'x', 5, 'Publicada', ?, ?, 'CLP', NOW(), NOW() + INTERVAL 5 DAY, 'x', 'h', 'chilecompra', 'zip', NOW())");
$filas = [['Región Metropolitana de Santiago', 'Santiago'], ['Región Metropolitana de Santiago', 'Santiago Centro'], ['Región Metropolitana de Santiago', 'Til Til'],
    ['Región del Ñuble', 'Chillán'], ['Región del Ñuble', 'Trehuaco'], ['Región del Libertador General Bernardo O´Higgins', 'Marchigue']];
foreach ($filas as $i => [$r, $c]) {
    $ins->execute(['G-' . $i, $r, $c]);
}
geoValoresGuardados('region', true);
geoValoresGuardados('comuna', true);
$cuenta = static function (string $columna, string $texto, bool $esRegion) use ($db): int {
    [$sql, $params] = $esRegion ? geoCondicionRegion($columna, $texto) : geoCondicionComuna($columna, $texto);
    $st = $db->prepare("SELECT COUNT(*) FROM licitaciones l WHERE $sql");
    $st->execute($params);
    return (int) $st->fetchColumn();
};
check($cuenta('l.region', 'RM', true) === 3 && $cuenta('l.region', 'Santiago', true) === 3 && $cuenta('l.region', 'Región Metropolitana de Santiago', true) === 3,
    'región RM / Santiago / nombre oficial: las 3 de la Metropolitana');
check($cuenta('l.region', 'Región de Ñuble', true) === 2 && $cuenta('l.region', "O'Higgins", true) === 1, 'el nombre oficial calza con como lo guarda ChileCompra ("Región del Ñuble", "O´Higgins")');
check($cuenta('l.comuna', 'Santiago', false) === 2 && $cuenta('l.comuna', 'santiago centro', false) === 2, 'comuna de Santiago = "Santiago" + "Santiago Centro"');
check($cuenta('l.comuna', 'Tiltil', false) === 1 && $cuenta('l.comuna', 'Treguaco', false) === 1 && $cuenta('l.comuna', 'Marchihue', false) === 1, 'el nombre oficial trae las variantes guardadas');
[$sql, $params] = geoCondicionComuna('l.comuna', ['Santiago', 'Chillán']);
$st = $db->prepare("SELECT COUNT(*) FROM licitaciones l WHERE $sql");
$st->execute($params);
check((int) $st->fetchColumn() === 3, 'varias comunas a la vez');
$ins->execute(['G-90', 'Región de Arica y Parinacota', 'Santiago']);
$ins->execute(['G-91', 'Extranjero', 'Arica']);
$ins->execute(['G-92', null, 'Santiago Centro']);
geoValoresGuardados('region', true);
geoValoresGuardados('comuna', true);
check($cuenta('l.comuna', 'Santiago', false) === 3, 'la comuna de Santiago no trae la de Arica con comuna de oficina central, sí la que no informa región');
check($cuenta('l.region', 'Arica y Parinacota', true) === 1, 'la licitación de Arica con comuna Santiago sigue contando en Arica');
check(geoComunaCoherente('Santiago', 'Región de Arica y Parinacota') === null && geoComunaCoherente('Santiago Centro', 'RM') === 'Santiago'
    && geoComunaCoherente('Concepción', null) === 'Concepción' && geoComunaCoherente('Gotham', 'RM') === 'Gotham', 'comuna coherente con la región');
check(geoUbicacionTexto('Santiago', 'Región de Arica y Parinacota') === 'Arica y Parinacota' && geoUbicacionTexto('santiago centro', 'Región Metropolitana de Santiago') === 'Santiago, Metropolitana de Santiago'
    && geoUbicacionTexto('Chillán', 'Región del Ñuble', true) === 'Chillán, Región de Ñuble' && geoUbicacionTexto('Arica', 'Extranjero') === 'Arica, Extranjero',
    'texto de ubicación: comuna oficial solo si es de la región');
check(geoRegionesOficiales(['Región del Biobío', 'Extranjero', 'Región Metropolitana de Santiago', 'RM']) === ['Región del Biobío', 'Región Metropolitana de Santiago'],
    'listas de región: solo oficiales y una por región');
check($cuenta('l.region', 'zzz', true) === 0 && geoCondicionRegion('l.region', 'zzz')[0] === 'l.region LIKE ?', 'un texto que no es región se busca como parte del nombre, como antes');

terminar();
