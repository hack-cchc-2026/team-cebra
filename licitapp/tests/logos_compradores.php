<?php
/** Pruebas sin red: selección, caché, aislamiento del endpoint y recuperación ante errores. */
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/logos_compradores.php';
require_once __DIR__ . '/../config/vistas.php';
limpiarBase();
putenv('LOGOS_WIKIMEDIA=1');
$db = getDB();
$afirmacion = static fn ($valor, $rank = 'normal') => ['rank' => $rank, 'mainsnak' => ['datavalue' => ['value' => $valor]]];
$entidad = ['id' => 'Q232141', 'labels' => ['es' => ['value' => 'Universidad de Chile']],
    'aliases' => ['es' => [['value' => 'UChile']]], 'descriptions' => ['es' => ['value' => 'universidad pública de Chile']],
    'claims' => ['P17' => [$afirmacion(['id' => 'Q298'])], 'P31' => [$afirmacion(['id' => 'Q875538'])], 'P154' => [$afirmacion('Logo.svg')]]];
$estacion = array_replace($entidad, ['id' => 'Q3569732', 'descriptions' => ['es' => ['value' => 'estación del Metro de Santiago, Chile']]]);
$imagen = ['query' => ['pages' => [['imagerepository' => 'local', 'title' => 'File:Logo.svg', 'imageinfo' => [[
    'thumburl' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/a/ab/Logo.svg/160px-Logo.svg.png',
    'descriptionurl' => 'https://commons.wikimedia.org/wiki/File:Logo.svg', 'mime' => 'image/svg+xml',
    'extmetadata' => ['Artist' => ['value' => '<a href="https://example.org">Autora &amp; equipo</a>'],
        'Credit' => ['value' => 'Fuente original'], 'LicenseShortName' => ['value' => 'CC BY-SA 4.0'],
        'LicenseUrl' => ['value' => 'https://creativecommons.org/licenses/by-sa/4.0/'], 'AttributionRequired' => ['value' => 'true']]
]]]]]];
$llamadas = [];
$pedir = static function ($sitio, $params) use (&$llamadas, &$entidad, &$imagen, $estacion): array {
    $llamadas[] = [$sitio, $params];
    return match ($params['action']) {
        'wbsearchentities' => ['search' => [['id' => 'Q232141'], ['id' => 'Q3569732']]],
        'wbgetentities' => ['entities' => [$entidad, $estacion]],
        'query' => $imagen,
    };
};

seccion('Correspondencia conservadora de instituciones');
check(normalizarNombreLogo('I. MUNICIPALIDAD DE ÑUÑOA') === 'municipalidad de nunoa', 'normaliza tildes y tratamiento sin convertir municipalidad en comuna');
check(elegirEntidadLogo('UNIVERSIDAD DE CHILE', [$estacion, $entidad])['id'] === 'Q232141', 'distingue universidad de estación aunque comparten nombre y país');
$futbol = array_replace($entidad, ['id' => 'Q737753', 'descriptions' => ['es' => ['value' => 'club de fútbol chileno']]]);
check(elegirEntidadLogo('Universidad de Chile', [$futbol]) === null, 'no muestra el escudo del club de fútbol');
$otra = $entidad; $otra['id'] = 'Q123';
check(elegirEntidadLogo('Universidad de Chile', [$entidad, $otra]) === null, 'dos instituciones coincidentes dejan el ícono genérico');
$otra['claims']['P17'] = [$afirmacion(['id' => 'Q29'])];
check(elegirEntidadLogo('Universidad de Chile', [$otra]) === null, 'rechaza el mismo nombre en otro país');
check(elegirEntidadLogo('Universidad de Chile Facultad de Medicina', [$entidad]) === null, 'no asigna por substring el logo de una institución matriz');
check(elegirEntidadLogo('Universidad Desconocida', [$entidad]) === null, 'no elige por popularidad o aproximación');
$otra = $entidad; $otra['claims']['P31'] = [$afirmacion(['id' => 'Q5'])];
check(elegirEntidadLogo('Universidad de Chile', [$otra]) === null, 'descarta personas');
$actual = $afirmacion('Actual.svg', 'preferred'); $vieja = $afirmacion('Vieja.svg'); $vieja['qualifiers']['P582'] = [[]];
check(valoresWikidata(['claims' => ['P154' => [$afirmacion('Obsoleta.svg', 'deprecated'), $vieja, $actual]]], 'P154') === ['Actual.svg'], 'descarta afirmaciones obsoletas y con término, prioriza la preferida');

seccion('Solo URLs externas seguras y créditos legibles');
$logo = buscarLogoWikimedia('Universidad de Chile', $pedir);
check($logo['entidad'] === 'Q232141' && count($llamadas) === 3, 'resuelve búsqueda, entidad e información del archivo con tres consultas');
check($logo['autor'] === 'Autora & equipo' && $logo['licencia'] === 'CC BY-SA 4.0', 'conserva autor y licencia sin inyectar HTML externo');
check($logo['url'] === $imagen['query']['pages'][0]['imageinfo'][0]['thumburl'], 'usa la URL de miniatura devuelta por Commons, sin descargarla');
foreach (['http://upload.wikimedia.org/wikipedia/commons/a.png', 'https://upload.wikimedia.org.evil.test/wikipedia/commons/a.png',
    'https://usuario@upload.wikimedia.org/wikipedia/commons/a.png', 'https://127.0.0.1/a.png', 'data:image/svg+xml,evil',
    'https://upload.wikimedia.org:444/wikipedia/commons/a.png', 'https://upload.wikimedia.org/otra/a.png'] as $url) {
    check(!urlImagenWikimedia($url), 'rechaza URL de imagen no permitida');
}
check(urlImagenWikimedia('https://thumb.wikimedia.org/wikipedia/commons/a.png'), 'acepta el host de miniaturas actual de Wikimedia');
$original = $imagen;
$imagen['query']['pages'][0]['imageinfo'][0]['extmetadata']['Artist']['value'] = '';
check(buscarLogoWikimedia('Universidad de Chile', $pedir) === null, 'si falta autor requerido no publica un logo sin sus créditos');
$imagen = $original; $imagen['query']['pages'][0]['title'] = 'File:Logo (previous official version).svg';
check(buscarLogoWikimedia('Universidad de Chile', $pedir)['nota'] !== '', 'identifica en créditos cuando Commons señala versión anterior');
$imagen = $original;

seccion('Caché de metadatos, sin archivos ni búsquedas repetidas');
$llamadas = [];
$primero = logoComprador('7251', 'Universidad de Chile', $pedir);
check($primero !== null && count($llamadas) === 3, 'primer acceso obtiene y guarda solo referencias');
check(logoComprador('7251', 'UNIVERSIDAD DE CHILE', $pedir) === $primero && count($llamadas) === 3, 'la siguiente visita usa caché de 30 días incluso si cambia capitalización');
check((int) valor('SELECT TIMESTAMPDIFF(DAY, consultado_at, reintentar_at) FROM logos_compradores WHERE organismo_codigo=?', ['7251']) === 30, 'programa refresco de enlaces a 30 días');
$vacias = 0; $sinResultado = static function () use (&$vacias): array { $vacias++; return ['search' => []]; };
check(logoComprador('9001', 'Instituto desconocido', $sinResultado) === null && $vacias === 1, 'sin coincidencia conserva respaldo');
logoComprador('9001', 'Instituto desconocido', $sinResultado);
check($vacias === 1, 'cachea también los resultados sin logo durante siete días');
logoComprador('9001', 'Instituto renombrado', $sinResultado);
check($vacias === 2, 'el cambio de nombre invalida la asociación antigua');
$db->exec("UPDATE logos_compradores SET reintentar_at=DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE organismo_codigo='7251'");
$fecha = valor("SELECT consultado_at FROM logos_compradores WHERE organismo_codigo='7251'");
$fallar = static function (): array { throw new WikimediaNoDisponible(3600); };
check(logoComprador('7251', 'Universidad de Chile', $fallar) === $primero, 'ante caída conserva enlace anterior sin retrasar el resto de la página');
check(valor("SELECT consultado_at FROM logos_compradores WHERE organismo_codigo='7251'") === $fecha, 'un fallo no rejuvenece indefinidamente una imagen vieja');
$antes = count($llamadas); logoComprador('9002', 'Universidad de Chile', $pedir);
check(count($llamadas) === $antes && valor('SELECT pausa_hasta > NOW() FROM wikimedia_control WHERE id=1'), 'respeta pausa global de Retry-After, también para otros compradores');
$db->exec('UPDATE wikimedia_control SET pausa_hasta=NULL');
putenv('LOGOS_WIKIMEDIA=0');
check(logoComprador('7251', 'Universidad de Chile', $pedir) === null, 'el interruptor desactiva incluso los logos cacheados');
putenv('LOGOS_WIKIMEDIA=1');

seccion('Endpoint autenticado y nombre proveniente de los datos públicos');
$cuenta = crearCuentaConPerfil('Logos', perfilCebra())['id'];
$usuario = crearUsuario($cuenta, 'logos@example.test', 'Logos')['id'];
$db->beginTransaction();
guardarRegistro(registroDesdeApi(detalleApi('950-1-LE26', 'Campaña', date('Y-m-d') . 'T20:00:00',
    ['Comprador' => ['CodigoOrganismo' => '7251', 'NombreOrganismo' => 'UNIVERSIDAD DE CHILE']])['Listado'][0]), 'api', date('Y-m-d H:i:s'));
$db->commit();
check(nombreCompradorLogo('7251') === 'UNIVERSIDAD DE CHILE', 'resuelve el nombre desde la licitación oficial');
check(nombreCompradorLogo('https://localhost') === null && nombreCompradorLogo('99999999999999999999') === null, 'URL y código inexistente no inician búsquedas');
$peticion = static fn ($r) => shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_logo_comprador.php') . ' ' . escapeshellarg(json_encode($r)));
check(str_contains($peticion(['get' => ['codigo' => '7251']]), 'ESTADO_HTTP:401'), 'sin sesión no expone el endpoint');
check(str_contains($peticion(['usuario' => $usuario, 'metodo' => 'POST']), 'ESTADO_HTTP:405'), 'solo acepta GET');
check(str_contains($peticion(['usuario' => $usuario, 'get' => ['codigo' => ['7251']]]), 'ESTADO_HTTP:404'), 'parámetros array no provocan búsquedas ni errores PHP');
$respuesta = $peticion(['usuario' => $usuario, 'get' => ['codigo' => '7251', 'nombre' => 'Otra institución', 'url' => 'http://127.0.0.1']]);
check(str_contains($respuesta, 'Q232141') && str_contains($respuesta, 'ESTADO_HTTP:200'), 'sirve metadatos de caché e ignora nombre y URL enviados');
$db->prepare('UPDATE usuarios SET activo=0 WHERE id=?')->execute([$usuario]);
check(str_contains($peticion(['usuario' => $usuario, 'get' => ['codigo' => '7251']]), 'ESTADO_HTTP:401'), 'usuario desactivado pierde acceso');
$html = emblemaComprador('7251', '<img src=x onerror=alert(1)>');
check(!str_contains($html, '<img') && str_contains($html, 'data-logo-respaldo'), 'vista escapa nombres y mantiene respaldo sin JavaScript');
terminar();
