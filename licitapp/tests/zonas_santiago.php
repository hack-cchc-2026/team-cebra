<?php
/**
 * Zonas del Gran Santiago (journey del oferente, incremento 7): el mapa de la migración 048 (completo y sin comunas
 * repetidas), reconocimiento de la zona en lenguaje hablado, comunas con o sin tildes y variantes, filtro por zona
 * exigiendo la Región Metropolitana (las comunas homónimas de otras regiones quedan fuera), zona combinada con texto,
 * estado, comuna y región sin contradicciones, conteos, paginación, página del panel, conteos diferidos y API.
 */

// El filtro de zona está apagado por defecto (ZONAS_SANTIAGO): esta prueba cubre la lógica con el filtro activado.
// putenv lo heredan también los subprocesos de página y API.
putenv('ZONAS_SANTIAGO=1');
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/vistas.php';
require_once __DIR__ . '/../config/api_auth.php';
require_once __DIR__ . '/../config/busqueda_panel.php';
require_once __DIR__ . '/../config/zonas_geo.php';

limpiarBase();
$db = getDB();

/** limpiarBase() vacía también las tablas de zonas: se vuelven a cargar con los INSERT de la propia migración 048. */
$sql = preg_replace('/^\s*--.*$/m', '', file_get_contents(__DIR__ . '/../sql/048_zonas_santiago.sql'));
foreach (preg_split('/;\s*$/m', $sql) as $sentencia) {
    if (str_starts_with(trim($sentencia), 'INSERT')) {
        $db->exec($sentencia);
    }
}
catalogoZonas(true);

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
    return json_decode((string) $salida, true) ?: ['status' => 0, 'cuerpo' => (string) $salida];
}

$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana', 'admin');
$keyCebra = emitirApiKey($cebra['id'], 'Claude Cebra', array_keys(PERMISOS_API), $ana['id']);

const RM = 'Región Metropolitana de Santiago';
const BIO = 'Región del Biobío';
const VAL = 'Región de Valparaíso';
const MAULE = 'Región del Maule';

seccion('Mapa de la migración 048');
$cat = catalogoZonas();
$gs = array_filter($cat['zonas'], static fn (array $z): bool => $z['ambito'] === 'gran_santiago');
check(array_keys($gs) === ['centro', 'norte', 'oriente', 'nororiente', 'suroriente', 'sur', 'poniente'], 'siete zonas del Gran Santiago: ' . implode(', ', array_keys($gs)));
$principales = array_filter($gs, static fn (array $z): bool => $z['contenida_en'] === null);
$asignadas = array_merge(...array_values(array_map(static fn (array $z): array => $z['comunas'], $principales)));
check(count($asignadas) === 34 && count(array_unique($asignadas)) === 34, 'las 34 comunas del Gran Santiago, cada una en una sola zona principal (' . count($asignadas) . ')');
check(array_map(static fn (array $z): int => count($z['comunas']), $principales) === ['centro' => 1, 'norte' => 5, 'oriente' => 6, 'suroriente' => 4, 'sur' => 10, 'poniente' => 8],
    'tamaños: centro 1, norte 5, oriente 6, suroriente 4, sur 10, poniente 8');
check($cat['zonas']['nororiente']['comunas'] === ['Las Condes', 'Lo Barnechea', 'Vitacura'] && !array_diff($cat['zonas']['nororiente']['comunas'], $cat['zonas']['oriente']['comunas']),
    'Nororiente (Las Condes, Lo Barnechea, Vitacura) es subzona de Oriente');
check(count($cat['zonas']['rm-resto']['comunas']) === 18 && !array_intersect($cat['zonas']['rm-resto']['comunas'], $asignadas), 'las 18 comunas de la RM fuera del Gran Santiago van aparte (rm-resto), sin cruzarse');
check(array_diff(['La Cisterna', 'La Granja', 'Lo Espejo', 'Pedro Aguirre Cerda', 'San Joaquín', 'San Miguel', 'San Ramón'], $cat['zonas']['sur']['comunas']) === [],
    'la zona Sur se completó con las 7 comunas que faltaban');

seccion('Zona en lenguaje hablado');
$slug = static fn (string $t): ?string => resolverZona($t)['slug'] ?? null;
$casos = ['oriente' => 'oriente', 'Sector Oriente' => 'oriente', 'ZONA ORIENTE DE SANTIAGO' => 'oriente', 'barrio alto' => 'oriente', 'el barrio alto' => 'oriente',
    'nororiente' => 'nororiente', 'Nor-oriente' => 'nororiente', 'sector sur' => 'sur', '  zona   SUR ' => 'sur', 'sur-oriente' => 'suroriente', 'Suroriente' => 'suroriente',
    'oeste' => 'poniente', 'zona oeste' => 'poniente', 'norponiente' => 'poniente', 'poniente y norponiente' => 'poniente', 'zona norte' => 'norte',
    'centro de Santiago' => 'centro', 'Santiago Centro' => 'centro', 'rm-resto' => 'rm-resto', 'resto de la RM' => 'rm-resto', 'zona rural' => 'rm-resto'];
$mal = [];
foreach ($casos as $texto => $esperado) {
    if ($slug($texto) !== $esperado) {
        $mal[] = "$texto → " . var_export($slug($texto), true);
    }
}
check($mal === [], count($casos) . ' formas de pedir una zona (con y sin tildes, mayúsculas, espacios, sinónimos)' . ($mal ? ': ' . implode('; ', $mal) : ''));
check($slug('Santiago') === null && $slug('Melipilla') === null && $slug('marte') === null && $slug('') === null, 'una comuna o un texto cualquiera no es una zona');

seccion('Comunas con o sin tildes y variantes');
check(comunaCanonica('ESTACION  CENTRAL') === 'Estación Central' && comunaCanonica('estación central') === 'Estación Central', 'Estación Central con o sin tildes, mayúsculas y espacios de más');
check(comunaCanonica('nunoa') === 'Ñuñoa' && comunaCanonica('PEÑALOLÉN') === 'Peñalolén' && comunaCanonica('Til Til') === 'Tiltil' && comunaCanonica('tiltil') === 'Tiltil', 'Ñuñoa, Peñalolén, Til Til / Tiltil');
check(comunaCanonica('Santiago Centro') === 'Santiago' && (zonaDeComuna('santiago centro')['slug'] ?? null) === 'centro', '"Santiago Centro" (como viene en ChileCompra) es la comuna de Santiago, zona Centro');
check((zonaDeComuna('LAS CONDES')['slug'] ?? null) === 'oriente' && (zonaDeComuna('Melipilla')['slug'] ?? null) === 'rm-resto', 'zona principal de una comuna (Las Condes → Oriente; Melipilla → resto de la RM)');
check(zonaDeComuna('Talca') === null && zonaDeComuna('Iquique') === null && zonaDeComuna('Viña del Mar') === null && zonaDeComuna('San Pedro de la Paz') === null,
    'las comunas del resto de Chile no caen en ninguna zona (ni por parecido de nombre)');

seccion('Datos de prueba');
$n = 0;
$ins = $db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, organismo_codigo, organismo_nombre, region, comuna, moneda, monto_estimado,
        fecha_publicacion, fecha_cierre, texto_busqueda, huella, origen, estado_publicacion, fuente_ultima, ingested_at)
    VALUES (?, ?, ?, ?, '7000', 'MUNICIPALIDAD', ?, ?, 'CLP', 1000000, NOW() - INTERVAL ? HOUR, ?, ?, 'h', 'chilecompra', 'borrador', 'zip', NOW())");
$crear = static function (int $cant, string $nombre, ?string $region, ?string $comuna, bool $abierta = true) use ($ins, &$n): void {
    for ($i = 0; $i < $cant; $i++) {
        $n++;
        $ins->execute([sprintf('Z-%03d', $n), $nombre, $abierta ? 5 : 8, $abierta ? 'Publicada' : 'Adjudicada', $region, $comuna, $n,
            date('Y-m-d H:i:s', strtotime(($abierta ? '+' : '-') . (5 + $n) . ' days')), mb_strtolower($nombre)]);
    }
};
// Oriente: 7 (6 abiertas); de ellas nororiente 3 (Las Condes 2 + Vitacura 1)
$crear(3, 'Servicio de aseo comunal', RM, 'Providencia');
$crear(1, 'Servicio de aseo edificio', RM, 'LAS CONDES');
$crear(1, 'Mantención de áreas verdes', RM, 'Las Condes');
$crear(1, 'Servicio de aseo escuelas', RM, 'Ñuñoa');
$crear(1, 'Servicio de aseo histórico', RM, 'Vitacura', false);
// Poniente: 7, con la comuna escrita de tres formas
$crear(4, 'Servicio de aseo hospital', RM, 'Maipú');
$crear(2, 'Mantención de áreas verdes', RM, 'ESTACIÓN CENTRAL');
$crear(1, 'Servicio de aseo terminal', RM, 'Estacion Central');
// Centro: 4 (Santiago y Santiago Centro)
$crear(2, 'Servicio de aseo ministerio', RM, 'Santiago');
$crear(2, 'Servicio de aseo servicio público', RM, 'Santiago Centro');
// Sur: 3
$crear(2, 'Servicio de aseo consultorio', RM, 'San Miguel');
$crear(1, 'Servicio de aseo liceo', RM, 'La Cisterna');
// Suroriente: 25 abiertas (paginación)
$crear(25, 'Mantención de áreas verdes', RM, 'Puente Alto');
// Resto de la RM: 3
$crear(2, 'Servicio de aseo rural', RM, 'Melipilla');
$crear(1, 'Servicio de aseo rural', RM, 'Til Til');
// RM sin zona: comuna de otra región (unidad central) y sin comuna
$crear(1, 'Servicio de aseo oficina regional', RM, 'Talca');
$crear(1, 'Servicio de aseo sin comuna', RM, null);
// Otras regiones con nombres de comunas de Santiago (unidades centrales): nunca entran en una zona
$crear(2, 'Servicio de aseo capital', BIO, 'Santiago');
$crear(1, 'Servicio de aseo oficina', VAL, 'Las Condes');
$crear(1, 'Servicio de aseo regional', MAULE, 'Talca');
check((int) valor('SELECT COUNT(*) FROM licitaciones') === 55 && (int) valor('SELECT COUNT(*) FROM licitaciones WHERE region = ?', [RM]) === 51, '55 licitaciones sembradas (51 en la RM)');

$total = static fn (array $f): int => contarLicitaciones($f);
$cods = static fn (array $f, int $lim = 100, int $off = 0): array => array_column(buscarLicitaciones($f, $lim, $off)['items'], 'codigo');

seccion('Filtro por zona en el repositorio');
check($total(['estado' => 'todas', 'zona' => 'oriente']) === 7 && $total(['estado' => 'activas', 'zona' => 'oriente']) === 6, 'Oriente: 7 en total, 6 abiertas');
check($total(['estado' => 'todas', 'zona' => 'nororiente']) === 3, 'Nororiente: 3 (Las Condes con y sin mayúsculas + Vitacura)');
check($total(['estado' => 'todas', 'zona' => 'poniente']) === 7, 'Poniente: 7, con "ESTACIÓN CENTRAL" y "Estacion Central" (sin depender de tildes ni mayúsculas)');
check($total(['estado' => 'todas', 'zona' => 'centro']) === 4, 'Centro: 4, incluye "Santiago Centro" y deja fuera "Santiago" del Biobío');
check($total(['estado' => 'todas', 'zona' => 'rm-resto']) === 3, 'Resto de la RM: 3 (Melipilla y "Til Til")');
check($total(['estado' => 'todas', 'zona' => 'oriente', 'region' => VAL]) === 0, 'Las Condes de la región de Valparaíso no entra en Oriente');
$porZona = array_sum(array_map(static fn (string $z): int => $total(['estado' => 'todas', 'zona' => $z]), ['centro', 'norte', 'oriente', 'suroriente', 'sur', 'poniente', 'rm-resto']));
check($porZona === 49 && $total(['estado' => 'todas', 'region' => RM]) === 51, 'las zonas principales suman 49 de 51 de la RM: quedan fuera solo "Talca" y la sin comuna');
check($total(['estado' => 'todas', 'zona' => 'no-existe']) === 0, 'una zona inexistente no trae nada (no se ignora en silencio)');
$todos = $cods(['estado' => 'todas', 'zona' => 'oriente']);
check(count($todos) === 7 && (int) valor("SELECT COUNT(*) FROM licitaciones WHERE codigo_externo IN ('" . implode("','", $todos) . "') AND (region <> ? OR comuna NOT IN ('Providencia','Las Condes','Ñuñoa','Vitacura'))", [RM]) === 0,
    'el listado trae solo filas de la RM y de comunas de la zona');

seccion('Zona combinada con texto, estado y conteos');
$f = ['q' => 'aseo', 'zona' => 'oriente'];
check($total($f + ['estado' => 'activas']) === 5, 'texto + zona: 5 abiertas de aseo en Oriente (la de áreas verdes no calza)');
$conteos = contarPorEstado($f, $f);
check($conteos === ['activas' => 5, 'todas' => 6, 'adjudicadas' => 1, 'cerradas' => 0], 'conteos de las pestañas coherentes: ' . json_encode($conteos));
check(count($cods($f + ['estado' => 'todas'])) === 6, 'el listado coincide con el conteo');

seccion('Paginación con zona');
$fp = ['estado' => 'activas', 'zona' => 'suroriente'];
$p1 = buscarLicitaciones($fp, 20, 0);
$p2 = buscarLicitaciones($fp, 20, 20);
$union = array_merge(array_column($p1['items'], 'codigo'), array_column($p2['items'], 'codigo'));
check(count($p1['items']) === 20 && $p1['hay_mas'] && count($p2['items']) === 5 && !$p2['hay_mas'] && count(array_unique($union)) === 25 && $total($fp) === 25,
    'Suroriente: 20 + 5 sin repetir ni perder filas, y suman el conteo');

seccion('Zona con comuna o región: sin contradicciones');
[$fz, $avisos, $error] = conciliarZona(['zona' => 'sector oriente', 'comuna' => 'las condes', 'estado' => 'todas']);
check($error === null && $avisos === [] && $fz['zona'] === 'oriente' && $fz['region'] === RM && $total($fz) === 2 && $total($fz) === $total(['estado' => 'todas', 'region' => RM, 'comuna' => 'Las Condes']),
    'zona + comuna de esa zona = la comuna (2), sin avisos');
[$fz, $avisos] = conciliarZona(['zona' => 'oriente', 'comuna' => 'Maipú', 'estado' => 'todas']);
check(!isset($fz['comuna']) && $total($fz) === 7 && str_contains($avisos[0] ?? '', 'zona Poniente'), 'zona + comuna de otra zona: se busca en la zona y se avisa dónde está la comuna');
[$fz, $avisos] = conciliarZona(['zona' => 'sur', 'region' => 'biobio', 'estado' => 'todas']);
check(!isset($fz['zona']) && $fz['region'] === 'biobio' && $avisos !== [], 'zona + otra región: manda la región explícita, con aviso');
[$fz, $avisos, $error] = conciliarZona(['zona' => 'oriente', 'region' => 'metropolitana']);
check($error === null && $fz['zona'] === 'oriente' && $avisos === [], 'zona + región Metropolitana: compatibles');
[, , $error] = conciliarZona(['zona' => 'marte']);
check(str_contains((string) $error, 'No reconozco la zona') && str_contains((string) $error, 'Nororiente'), 'zona desconocida: error que lista las zonas');

seccion('Panel');
$c = consultaBusqueda(['zona' => 'barrio alto']);
$comunas = ubicacionValida($c, $cebra['id']);
$lista = array_merge(...array_values(array_map('array_values', $comunas)));
check($c['zona'] === 'oriente' && $c['region'] === RM && $lista === ['La Reina', 'Las Condes', 'Lo Barnechea', 'Ñuñoa', 'Providencia', 'Vitacura'],
    'zona por sinónimo: fija la región y acota las comunas (oficiales) a las de la zona: ' . implode(', ', $lista));
$c = consultaBusqueda(['zona' => 'oriente', 'region' => RM, 'comuna' => 'Maipú']);
ubicacionValida($c, $cebra['id']);
check($c['comuna'] === '' && $c['zona'] === 'oriente' && ($c['avisos_ubicacion'] ?? []) !== [], 'comuna fuera de la zona: se descarta con aviso');
$c = consultaBusqueda(['zona' => 'oriente', 'region' => BIO]);
ubicacionValida($c, $cebra['id']);
check($c['zona'] === '' && $c['region'] === BIO, 'al cambiar a otra región, la zona se descarta');
$c = consultaBusqueda(['zona' => 'oriente']);
ubicacionValida($c, $cebra['id']);
check(filtrosRepositorio($c, null, $cebra['id'])['zona'] === 'oriente' && str_contains(urlBusqueda($c), 'zona=oriente') && !str_contains(urlBusqueda($c, ['region' => '']), 'zona='),
    'la zona llega al repositorio y a la URL; quitar la región la quita');
$activos = array_column(filtrosActivos($c), 1, 0);
check(isset($activos['Zona: Oriente']) && !str_contains($activos['Zona: Oriente'], 'zona='), 'etiqueta "Zona: Oriente" con su enlace para quitarla');

$r = pagina('buscar.php', $ana['id'], ['get' => ['zona' => 'sector oriente']]);
$html = $r['cuerpo'];
check($r['status'] === 200 && str_contains($html, 'name="zona"') && str_contains($html, '<option value="oriente" selected>'), 'selector de zona con la elegida (pedida por sinónimo)');
check(str_contains($html, '<strong>6</strong> licitaciones abiertas') && str_contains($html, 'Zona: Oriente'), 'total de la zona (6 abiertas) y etiqueta');
check(str_contains($html, '<option value="Providencia">') && !str_contains($html, '<option value="Maipú">'), 'la lista de comunas solo trae las de la zona');
$r = pagina('buscar.php', $ana['id'], ['get' => ['zona' => 'suroriente', 'p' => '2']]);
check(substr_count($r['cuerpo'], '<article class="res">') === 5 && str_contains($r['cuerpo'], 'Página 2 de 2'), 'paginación del panel con zona: la página 2 trae las 5 restantes');
$r = pagina('buscar.php', $ana['id'], ['get' => ['zona' => 'oriente', 'region' => RM, 'q' => 'aseo', 'conteos' => '1']]);
check(json_decode($r['cuerpo'], true) === ['activas' => 5, 'todas' => 6, 'adjudicadas' => 1, 'cerradas' => 0], 'los conteos diferidos usan la misma zona');
$r = pagina('buscar.php', $ana['id'], ['get' => ['region' => BIO]]);
check(!str_contains($r['cuerpo'], 'name="zona"'), 'con otra región no se ofrece la zona de Santiago');
$r = pagina('buscar.php', $ana['id'], ['get' => ['zona' => 'oriente', 'region' => RM, 'comuna' => 'Maipú']]);
check(str_contains($r['cuerpo'], 'no es de la zona Oriente') && str_contains($r['cuerpo'], '<strong>6</strong> licitaciones abiertas'), 'el aviso de comuna fuera de zona se muestra y el total es el de la zona');

seccion('API');
$r = api('licitaciones.php', $keyCebra, ['get' => ['zona' => 'barrio alto', 'q' => 'aseo', 'estado' => 'todas', 'limit' => '25']]);
check(($r['ok'] ?? false) && count($r['data']['resultados']) === 6 && $r['data']['zona']['slug'] === 'oriente' && in_array('Las Condes', $r['data']['zona']['comunas'], true),
    'zona por sinónimo + texto: 6 resultados y las comunas de la zona en la respuesta');
$r = api('licitaciones.php', $keyCebra, ['get' => ['region' => 'zona sur', 'estado' => 'todas']]);
check(($r['ok'] ?? false) && count($r['data']['resultados']) === 3 && ($r['data']['zona']['slug'] ?? '') === 'sur', 'una zona pedida en "region" se toma como zona');
$r = api('licitaciones.php', $keyCebra, ['get' => ['comuna' => 'sector poniente', 'estado' => 'todas']]);
check(($r['ok'] ?? false) && count($r['data']['resultados']) === 7, 'una zona pedida en "comuna" se toma como zona');
$r = api('licitaciones.php', $keyCebra, ['get' => ['zona' => 'oriente', 'comuna' => 'Maipú', 'estado' => 'todas']]);
check(($r['ok'] ?? false) && count($r['data']['resultados']) === 7 && str_contains($r['data']['avisos'][0] ?? '', 'Maipú'), 'zona + comuna de otra zona: resultados de la zona y aviso');
$r = api('licitaciones.php', $keyCebra, ['get' => ['zona' => 'marte']]);
check(($r['ok'] ?? true) === false && ($r['error']['codigo'] ?? '') === 'zona_invalida', 'zona desconocida: error 400 zona_invalida');
$r = api('licitaciones.php', $keyCebra, ['get' => ['comuna' => 'santiago', 'estado' => 'todas']]);
check(($r['ok'] ?? false) && count($r['data']['resultados']) === 4 && !isset($r['data']['zona']), 'la comuna de Santiago no es una zona: trae "Santiago" y "Santiago Centro" de la RM (4), no las del Biobío con comuna de oficina central');

terminar();
