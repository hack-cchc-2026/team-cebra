<?php
/**
 * Filtro por ubicación de la búsqueda: región y comuna del catálogo oficial (geo_chile.php), comuna dependiente de la región,
 * comuna con sus variantes (Santiago = Santiago Centro), región en cualquier redacción (RM, Ñuble), comuna homónima y
 * ampliar a la región, combinada con texto, estado, conteos y paginación; aislamiento de privadas; página del panel y API.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/vistas.php';
require_once __DIR__ . '/../config/api_auth.php';
require_once __DIR__ . '/../config/busqueda_panel.php';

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
    return json_decode((string) $salida, true) ?: ['status' => 0, 'cuerpo' => (string) $salida];
}

$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana', 'admin');
$otra = crearCuentaConPerfil('Otra', perfilCebra());
$zoe = crearUsuario($otra['id'], 'zoe@otra.test', 'Zoe', 'admin');
$keyCebra = emitirApiKey($cebra['id'], 'Claude Cebra', array_keys(PERMISOS_API), $ana['id']);
$keyOtra = emitirApiKey($otra['id'], 'Claude Otra', array_keys(PERMISOS_API), $zoe['id']);

const BIO = 'Región del Biobío';
const RM = 'Región Metropolitana de Santiago';
$n = 0;
$ins = $db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, organismo_codigo, organismo_nombre, region, comuna, moneda, monto_estimado,
        fecha_publicacion, fecha_cierre, texto_busqueda, huella, origen, account_id, estado_publicacion, fuente_ultima, ingested_at)
    VALUES (?, ?, ?, ?, '7000', 'MUNICIPALIDAD', ?, ?, 'CLP', 1000000, NOW() - INTERVAL ? HOUR, ?, ?, 'h', ?, ?, ?, 'zip', NOW())");
/** $cant licitaciones con la región/comuna dadas; $abierta = estado 5 con cierre futuro, si no adjudicada. */
$crear = static function (int $cant, string $nombre, ?string $region, ?string $comuna, bool $abierta = true, string $origen = 'chilecompra', ?int $cuenta = null) use ($ins, &$n): void {
    for ($i = 0; $i < $cant; $i++) {
        $n++;
        $ins->execute([sprintf('U-%03d', $n), $nombre, $abierta ? 5 : 8, $abierta ? 'Publicada' : 'Adjudicada', $region, $comuna, $n,
            date('Y-m-d H:i:s', strtotime(($abierta ? '+' : '-') . (5 + $n) . ' days')), mb_strtolower($nombre), $origen, $cuenta, $origen === 'privada' ? 'publicada' : 'borrador']);
    }
};
$crear(15, 'Servicio de aseo municipal', BIO, 'Concepción');
$crear(10, 'Mantención de áreas verdes', BIO, 'Concepción');
$crear(4, 'Servicio de aseo portuario', BIO, 'Talcahuano');
$crear(3, 'Servicio de aseo sin comuna', BIO, null);
$crear(1, 'Servicio de aseo de oficina central', BIO, 'Santiago'); // así viene en ChileCompra: unidad central que compra para la región
$crear(5, 'Servicio de aseo histórico', BIO, 'Concepción', false);
$crear(5, 'Servicio de aseo capital', RM, 'Santiago');
$crear(3, 'Servicio de aseo centro', RM, 'Santiago Centro');
$crear(2, 'Mantención de áreas verdes', RM, 'Providencia');
$crear(1, 'Servicio de aseo privado', BIO, 'Hualpén', true, 'privada', $cebra['id']);
$crear(2, 'Servicio de aseo hospital', 'Región del Ñuble', 'Chillán'); // así guarda ChileCompra el nombre de la región

$total = static fn (array $f): int => contarLicitaciones($f);
$cods = static fn (array $f, int $lim = 100, int $off = 0): array => array_column(buscarLicitaciones($f, $lim, $off)['items'], 'codigo');
$plano = static fn (array $grupos): array => array_merge(...array_values(array_map('array_values', $grupos)));

seccion('Datos de prueba');
check((int) valor('SELECT COUNT(*) FROM licitaciones') === 51, '51 licitaciones (50 públicas + 1 privada de Cebra)');

seccion('Comuna en el repositorio: oficial más sus variantes');
check($total(['estado' => 'todas', 'comuna' => 'Santiago']) === 8 && $total(['estado' => 'todas', 'comuna' => 'Santiago Centro']) === 8,
    'la comuna de Santiago incluye "Santiago Centro" (misma comuna, CUT 13101), solo en la Región Metropolitana');
check($total(['estado' => 'activas', 'comuna' => 'concepcion']) === 25, 'sin distinguir mayúsculas ni tildes ("concepcion" = "Concepción")');
check($total(['estado' => 'todas', 'region' => BIO, 'comuna' => 'Santiago']) === 0 && $total(['estado' => 'todas', 'region' => RM, 'comuna' => 'Santiago']) === 8,
    'una comuna guardada en otra región ("Santiago" en el Biobío, oficina central) no cuenta como esa comuna; RM: 5 "Santiago" + 3 "Santiago Centro"');
check($total(['estado' => 'todas', 'region' => BIO]) === 38, 'esa licitación sigue contando en su región (Biobío)');
check($total(['estado' => 'todas', 'region' => BIO]) === 38 && $total(['estado' => 'todas', 'region' => BIO, 'comuna' => 'Concepción']) === 30,
    'filtrar por comuna excluye las de la región sin comuna informada (38 en la región, 30 en Concepción)');
check($total(['estado' => 'todas', 'comuna' => '   ']) === 50, 'comuna en blanco no filtra');

seccion('Región en cualquier redacción');
foreach (['RM', 'Metropolitana', 'santiago', 'Región Metropolitana', 'XIII'] as $alias) {
    $n = $total(['estado' => 'todas', 'region' => $alias]);
    check($n === 10, "región \"$alias\" = Región Metropolitana (10): $n");
}
check($total(['estado' => 'todas', 'region' => 'biobio']) === 38 && $total(['estado' => 'todas', 'region' => 'VIII']) === 38 && $total(['estado' => 'todas', 'region' => 'Bío Bío']) === 38,
    'Biobío como "biobio", "VIII" o "Bío Bío"');
check($total(['estado' => 'todas', 'region' => 'Región de Ñuble']) === 2 && $total(['estado' => 'todas', 'region' => 'Ñuble']) === 2,
    'el nombre oficial "Región de Ñuble" calza con "Región del Ñuble" de ChileCompra');

seccion('Combinado con texto, estado y conteos por pestaña');
$f = ['q' => 'aseo', 'region' => BIO, 'comuna' => 'Concepción'];
check($total($f + ['estado' => 'activas']) === 15, 'texto + región + comuna: 15 abiertas (las de áreas verdes no calzan con "aseo")');
$conteos = contarPorEstado($f, $f);
check($conteos === ['activas' => 15, 'todas' => 20, 'adjudicadas' => 5, 'cerradas' => 0], 'conteos de las pestañas coherentes con el filtro: ' . json_encode($conteos));
$todos = $cods($f + ['estado' => 'todas']);
check(count($todos) === $conteos['todas'] && count(array_unique($todos)) === count($todos), 'el listado trae exactamente lo que dice el conteo');
check((int) valor("SELECT COUNT(*) FROM licitaciones WHERE codigo_externo IN ('" . implode("','", $todos) . "') AND (comuna <> 'Concepción' OR region <> ?)", [BIO]) === 0,
    'todas las filas del listado son de esa región y comuna');
$fs = ['region' => 'RM', 'comuna' => 'Santiago'];
check(contarPorEstado($fs, $fs) === ['activas' => 8, 'todas' => 8, 'adjudicadas' => 0, 'cerradas' => 0] && count($cods($fs + ['estado' => 'todas'])) === 8,
    'comuna de Santiago en la RM: conteo y listado coinciden (8)');

seccion('Paginación con el filtro');
$fp = ['estado' => 'activas', 'region' => BIO, 'comuna' => 'Concepción'];
$p1 = buscarLicitaciones($fp, 20, 0);
$p2 = buscarLicitaciones($fp, 20, 20);
check(count($p1['items']) === 20 && $p1['hay_mas'] && count($p2['items']) === 5 && !$p2['hay_mas'], 'página 1 con 20 (hay más) y página 2 con 5 (fin)');
$union = array_merge(array_column($p1['items'], 'codigo'), array_column($p2['items'], 'codigo'));
check(count(array_unique($union)) === 25 && count($union) === $total($fp), 'las páginas no se repiten ni pierden filas y suman el conteo');

seccion('Panel: región y comuna del catálogo oficial');
check(count(regionesDisponibles()) === 16 && array_key_first(regionesDisponibles()) === 'Región de Arica y Parinacota'
    && regionesDisponibles()['Región de Ñuble'] === 'Ñuble', 'las 16 regiones oficiales de norte a sur, con Ñuble');
$c = consultaBusqueda(['comuna' => 'Concepción']);
ubicacionValida($c, $cebra['id']);
check($c['region'] === 'Región del Biobío' && $c['comuna'] === 'Concepción', 'una comuna sola fija su región (Concepción → Biobío)');
$c = consultaBusqueda(['region' => 'RM']);
ubicacionValida($c, $cebra['id']);
check($c['region'] === RM, 'la región en cualquier redacción pasa a su nombre oficial ("RM" → Región Metropolitana de Santiago)');
$c = consultaBusqueda(['region' => BIO, 'comuna' => 'concepcion']);
$comunas = ubicacionValida($c, $cebra['id']);
check($c['comuna'] === 'Concepción', 'la comuna queda con su nombre oficial (tildes y mayúsculas)');
check(array_keys($comunas) === ['Concepción', 'Arauco', 'Biobío'] && count($plano($comunas)) === 33 && in_array('Hualpén', $plano($comunas), true),
    'las 33 comunas oficiales del Biobío, agrupadas por provincia: ' . implode(', ', array_keys($comunas)));
check(!in_array('Santiago', $plano($comunas), true), 'no se ofrecen comunas de otra región aunque estén mal cargadas en los datos (Santiago en el Biobío)');
$c = consultaBusqueda(['region' => RM, 'comuna' => 'Talcahuano']);
ubicacionValida($c, $cebra['id']);
check($c['comuna'] === '', 'al cambiar de región, una comuna que no es de la nueva región se descarta (no deja la búsqueda en cero)');
$c = consultaBusqueda(['region' => RM, 'comuna' => 'Santiago Centro']);
ubicacionValida($c, $cebra['id']);
check($c['comuna'] === 'Santiago', '"Santiago Centro" se muestra como la comuna de Santiago');
$c = consultaBusqueda(['region' => BIO, 'comuna' => 'Concepción', 'q' => 'aseo']);
ubicacionValida($c, $cebra['id']);
check(filtrosRepositorio($c, null, $cebra['id'])['comuna'] === 'Concepción', 'la comuna llega a los filtros del repositorio');
check(str_contains(urlBusqueda($c), 'comuna=Concepci') && !str_contains(urlBusqueda($c, ['region' => '']), 'comuna='), 'la URL conserva la comuna y la quita si se quita la región');
$activos = array_column(filtrosActivos($c), 1, 0);
check(isset($activos['Comuna de Concepción']) && !str_contains($activos['Región: Biobío'] ?? 'comuna=', 'comuna='), 'etiqueta "Comuna de …" y quitar la región también quita la comuna');

seccion('Panel: comuna homónima y ampliar a la región');
check(homonimasRegiones() === ['Región de Antofagasta' => 'Antofagasta', 'Región de Coquimbo' => 'Coquimbo', 'Región de Valparaíso' => 'Valparaíso', RM => 'Santiago'],
    'regiones con comuna homónima para preseleccionar (Metropolitana → Santiago, Valparaíso → Valparaíso; Maule no)');
$c = consultaBusqueda(['region' => RM, 'comuna' => 'Santiago', 'ubic' => 'auto']);
ubicacionValida($c, $cebra['id']);
$aviso = avisoUbicacion($c);
check($c['comuna_auto'] && str_contains($aviso['texto'], 'comuna homónima') && str_contains($aviso['texto'], 'no toda la región Metropolitana de Santiago')
    && str_contains($aviso['enlaces'][0][0], '52 comunas') && !str_contains($aviso['enlaces'][0][1], 'comuna='),
    'Santiago preseleccionada: se explica que es la comuna (el centro), no toda la RM, y un clic amplía a las 52 comunas');
$c = consultaBusqueda(['region' => BIO]);
ubicacionValida($c, $cebra['id']);
$aviso = avisoUbicacion($c);
check(str_contains($aviso['enlaces'][0][0], 'Concepción (capital regional)') && str_contains($aviso['enlaces'][0][1], 'comuna=Concepci'), 'región sin homónima: se sugiere su capital con un clic');
$c = consultaBusqueda(['region' => RM]);
ubicacionValida($c, $cebra['id']);
check(avisoUbicacion($c)['enlaces'][0][0] === 'Solo la comuna de Santiago', 'Metropolitana sin comuna: ofrece "Solo la comuna de Santiago"');

seccion('Aislamiento de privadas');
check($total(['estado' => 'activas', 'comuna' => 'Hualpén', 'account_id' => $cebra['id']]) === 1, 'la dueña encuentra su privada por comuna');
check($total(['estado' => 'activas', 'comuna' => 'Hualpén', 'account_id' => $otra['id']]) === 0 && $total(['estado' => 'activas', 'comuna' => 'Hualpén']) === 0,
    'otra empresa (y la búsqueda sin cuenta) no la ve');

seccion('Página Buscar del panel');
$r = pagina('buscar.php', $ana['id'], ['get' => ['region' => BIO, 'comuna' => 'concepcion']]);
$html = $r['cuerpo'];
check($r['status'] === 200 && str_contains($html, 'name="comuna"') && str_contains($html, '<optgroup label="Arauco">') && str_contains($html, '<option value="Concepción" selected>'),
    'con región, el selector de comuna lista sus comunas por provincia con la elegida');
check(str_contains($html, '<strong>25</strong> licitaciones abiertas') && str_contains($html, 'Página 1 de 2'), 'el total y la paginación reflejan el filtro (25 abiertas, 2 páginas)');
check(str_contains($html, 'Comuna de Concepción') && str_contains($html, 'Concepción, Biobío'), 'etiqueta del filtro activo y comuna en cada resultado');
$rb = pagina('buscar.php', $ana['id'], ['get' => ['region' => BIO, 'q' => 'oficina central', 'estado' => 'todas']]);
check(str_contains($rb['cuerpo'], 'licitacion.php?codigo=U-033') && !str_contains($rb['cuerpo'], 'Santiago, Biobío'),
    'una comuna que no es de la región no se muestra ("Biobío", no "Santiago, Biobío")');
check(str_contains($html, 'Ver toda la región Biobío (33 comunas)'), 'enlace para ampliar a toda la región');
$r2 = pagina('buscar.php', $ana['id'], ['get' => ['region' => BIO, 'comuna' => 'Concepción', 'p' => '2']]);
check(substr_count($r2['cuerpo'], '<article class="res">') === 5 && str_contains($r2['cuerpo'], 'Página 2 de 2'), 'la página 2 muestra las 5 restantes');
$r3 = pagina('buscar.php', $ana['id'], ['get' => ['comuna' => 'Concepción']]);
check(str_contains($r3['cuerpo'], 'Comuna de Concepción') && str_contains($r3['cuerpo'], '<strong>25</strong> licitaciones abiertas')
    && str_contains($r3['cuerpo'], '<option value="Región del Biobío" selected>'), 'una comuna sola fija su región y filtra');
$r0 = pagina('buscar.php', $ana['id'], ['get' => []]);
check(substr_count($r0['cuerpo'], '<optgroup label=') === 16 && str_contains($r0['cuerpo'], '<optgroup label="Ñuble">') && str_contains($r0['cuerpo'], 'data-homonimas='),
    'sin región, la comuna lista las 346 de Chile por región; la región lleva las homónimas para el navegador');
$r4 = pagina('buscar.php', $ana['id'], ['get' => ['region' => RM, 'comuna' => 'Concepción']]);
check(str_contains($r4['cuerpo'], '<option value="Providencia">') && !str_contains($r4['cuerpo'], 'Comuna de Concepción') && str_contains($r4['cuerpo'], '<strong>10</strong> licitaciones abiertas'),
    'al pasar a otra región la comuna anterior se descarta y se listan sus comunas');
$r7 = pagina('buscar.php', $ana['id'], ['get' => ['region' => RM, 'comuna' => 'Santiago', 'ubic' => 'auto']]);
check(str_contains($r7['cuerpo'], '<strong>8</strong> licitaciones abiertas') && str_contains($r7['cuerpo'], 'comuna homónima')
    && str_contains($r7['cuerpo'], 'Ver toda la región Metropolitana de Santiago (52 comunas)'), 'Santiago preseleccionada: 8 abiertas, aviso y enlace a toda la RM');
$r5 = pagina('buscar.php', $ana['id'], ['get' => ['region' => BIO, 'comuna' => 'Concepción', 'q' => 'aseo', 'conteos' => '1']]);
check(json_decode($r5['cuerpo'], true) === ['activas' => 15, 'todas' => 20, 'adjudicadas' => 5, 'cerradas' => 0], 'los conteos diferidos (JavaScript) usan el mismo filtro');
$r6 = pagina('buscar.php', $zoe['id'], ['get' => ['region' => BIO, 'comuna' => 'Hualpén']]);
check($r6['status'] === 200 && substr_count($r6['cuerpo'], '<article class="res">') === 0 && !str_contains($r6['cuerpo'], 'Servicio de aseo privado'), 'otra empresa no ve la privada ajena al filtrar por su comuna');

seccion('Catálogo para repoblar la comuna en el navegador');
preg_match('#<script type="application/json" id="geo-catalogo">(.*?)</script>#s', $r0['cuerpo'], $m);
$geo = json_decode($m[1] ?? '', true) ?: [];
$porNombre = array_column($geo, null, 'n');
$cuentaComunas = static fn (array $reg): int => array_sum(array_map(static fn (array $p): int => count($p[1]), $reg['p']));
check(count($geo) === 16 && array_sum(array_map($cuentaComunas, $geo)) === 346, 'la página incrusta las 16 regiones y 346 comunas para el navegador');
check(($porNombre[RM]['h'] ?? null) === 'Santiago' && $cuentaComunas($porNombre[RM]) === 52 && ($porNombre['Región de Valparaíso']['h'] ?? null) === 'Valparaíso'
    && array_key_exists('h', $porNombre['Región del Biobío'] ?? []) && $porNombre['Región del Biobío']['h'] === null && ($porNombre['Región del Biobío']['k'] ?? '') === 'Concepción'
    && array_column($porNombre['Región de Ñuble']['p'] ?? [], 0) === ['Diguillín', 'Itata', 'Punilla'],
    'con homónima (RM → Santiago, Valparaíso), capital (Biobío → Concepción) y provincias (Ñuble: Diguillín, Itata, Punilla)');
check(array_keys($porNombre) === array_keys(regionesDisponibles()), 'las regiones del catálogo son exactamente los valores del selector de región');
$js = file_get_contents(__DIR__ . '/../public/assets/panel.js');
check(str_contains($js, "getElementById('geo-catalogo')") && str_contains($js, 'repoblarComunas('), 'panel.js repuebla la comuna desde el catálogo al cambiar la región');

seccion('Filtro «Zona de Santiago» apagado (por defecto)');
check(!zonasSantiagoActivas() && !zonasDisponibles(), 'sin ZONAS_SANTIAGO=1 el filtro de zona está apagado');
$rz = pagina('buscar.php', $ana['id'], ['get' => ['region' => RM]]);
check($rz['status'] === 200 && !str_contains($rz['cuerpo'], 'Zona de Santiago') && !str_contains($rz['cuerpo'], 'name="zona"'), 'Buscar no muestra el filtro de zona');
$rz = pagina('buscar.php', $ana['id'], ['get' => ['zona' => 'oriente', 'region' => RM]]);
check($rz['status'] === 200 && str_contains($rz['cuerpo'], '<strong>10</strong> licitaciones abiertas') && !str_contains($rz['cuerpo'], 'Zona:')
    && !str_contains($rz['cuerpo'], 'zona=oriente'), 'una URL antigua con ?zona= se ignora sin error (toda la región, sin etiqueta ni zona en los enlaces)');
$c = consultaBusqueda(['zona' => 'barrio alto']);
ubicacionValida($c, $cebra['id']);
check($c['zona'] === '' && $c['region'] === '' && !isset(filtrosRepositorio($c)['zona']), 'el parámetro zona no llega a los filtros');
check($total(['estado' => 'todas', 'region' => RM, 'zona' => 'oriente']) === 10, 'el repositorio ignora una zona aunque se la pasen');

seccion('API');
$r = api('licitaciones.php', $keyCebra, ['get' => ['zona' => 'sector oriente', 'region' => 'RM', 'estado' => 'todas', 'limit' => '25']]);
check(($r['ok'] ?? false) && count($r['data']['resultados']) === 10 && !isset($r['data']['zona']) && !isset($r['data']['filtros']['zona'])
    && str_contains($r['data']['avisos'][0] ?? '', 'zona de Santiago está desactivado'), 'API: zona se ignora sin error, con aviso, y se busca en toda la región');
$r = api('licitaciones.php', $keyCebra, ['get' => ['zona' => 'marte']]);
check(($r['ok'] ?? false) === true, 'API: una zona desconocida tampoco da error con el filtro apagado');
$r = api('licitaciones.php', $keyCebra, ['get' => ['region' => 'biobio', 'comuna' => 'concepcion', 'q' => 'aseo', 'estado' => 'todas', 'limit' => '25']]);
check(($r['ok'] ?? false) && count($r['data']['resultados']) === 20 && $r['data']['filtros']['comuna'] === 'Concepción' && $r['data']['filtros']['region'] === 'Región del Biobío'
    && !array_diff(array_unique(array_column($r['data']['resultados'], 'comuna')), ['Concepción']), 'GET licitaciones.php acepta comuna y región en cualquier redacción y responde los nombres oficiales');
$r = api('licitaciones.php', $keyCebra, ['get' => ['region' => 'RM', 'comuna' => 'santiago centro', 'estado' => 'todas', 'limit' => '25']]);
check(($r['ok'] ?? false) && count($r['data']['resultados']) === 8, 'región "RM" + comuna "santiago centro": las 8 de la comuna de Santiago');
$r = api('licitaciones.php', $keyCebra, ['get' => ['region' => BIO, 'q' => 'oficina central', 'estado' => 'todas']]);
check(($r['ok'] ?? false) && ($r['data']['resultados'][0]['ubicacion'] ?? '') === 'Biobío' && ($r['data']['resultados'][0]['comuna'] ?? '') === 'Santiago',
    'la API entrega la ubicación coherente ("Biobío") además del dato crudo de comuna');
$r = api('licitaciones.php', $keyCebra, ['get' => ['comuna' => 'Santiago', 'estado' => 'todas', 'limit' => '25']]);
check(($r['ok'] ?? false) && count($r['data']['resultados']) === 8, 'comuna "Santiago" sin región por la API: solo las de la comuna de Santiago (8), no la oficina central del Biobío');
$r = api('licitaciones.php', $keyCebra, ['get' => ['comuna' => 'Gotham']]);
check(($r['ok'] ?? false) && $r['data']['resultados'] === [] && str_contains($r['data']['avisos'][0] ?? '', 'No reconozco la comuna'), 'comuna desconocida: sin resultados y con aviso');
$r = api('licitaciones.php', $keyOtra, ['get' => ['comuna' => 'Hualpén']]);
check(($r['ok'] ?? false) && $r['data']['resultados'] === [], 'por API tampoco se ve la privada ajena');

terminar();
