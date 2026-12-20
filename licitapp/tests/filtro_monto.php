<?php
/**
 * Filtro «Monto» de Buscar (tamano): rangos por tipo de licitación (tramo legal en UTM) sin huecos ni solapes, los tipos
 * sin tramo (O1, LS, sin tipo) por su monto estimado en CLP con bordes [desde, hasta), las que no tienen ni tramo ni
 * monto informadas aparte, monedas distintas, combinación con región y pestañas, panel y API.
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

$cuenta = crearCuentaConPerfil('Cebra', perfilCebra());
$ana = crearUsuario($cuenta['id'], 'ana@cebra.test', 'Ana', 'admin');
$key = emitirApiKey($cuenta['id'], 'Claude', array_keys(PERMISOS_API), $ana['id']);

$utm = (float) tasaClp('UTM');
const RM = 'Región Metropolitana de Santiago';
const BIO = 'Región del Biobío';
$ins = $db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, tipo, region, comuna, moneda, monto_estimado, visibilidad_monto,
        fecha_publicacion, fecha_cierre, texto_busqueda, huella, origen, fuente_ultima, ingested_at)
    VALUES (?, ?, ?, ?, ?, ?, 'Santiago', ?, ?, ?, NOW() - INTERVAL 1 DAY, ?, 'x', 'h', 'chilecompra', 'zip', NOW())");
$filas = [
    // código, tipo, moneda, monto, visible, abierta, región
    ['M-L1', 'L1', 'CLP', 3000000, 1, true, RM],
    ['M-L1-OCULTO', 'L1', 'CLP', null, 0, true, RM],      // monto no público: entra igual por su tipo
    ['M-LE', 'LE', 'CLP', 30000000, 1, true, RM],
    ['M-LE-ADJ', 'LE', 'CLP', 40000000, 1, false, BIO],
    ['M-LP', 'LP', 'CLP', 100000000, 1, true, RM],
    ['M-LQ', 'LQ', 'CLF', 5000, 1, true, BIO],             // UF
    ['M-LR', 'LR', 'USD', 900000, 1, true, RM],
    ['M-LR-OCULTO', 'LR', 'CLP', null, 0, true, BIO],
    ['M-O1-99', 'O1', 'CLP', 99 * $utm, 0, true, RM],      // obras: por monto, justo bajo 100 UTM
    ['M-O1-100', 'O1', 'CLP', 100 * $utm, 0, true, RM],    // exactamente 100 UTM: solo "mediana"
    ['M-O1-1000', 'O1', 'UTM', 1000, 0, true, RM],         // 1.000 UTM en UTM: solo "grande"
    ['M-O1-5000', 'O1', 'CLP', 5000 * $utm, 0, true, RM],  // exactamente 5.000 UTM: solo "mayor"
    ['M-LS', 'LS', 'CLP', 20000000, 1, true, RM],
    ['M-SINTIPO', null, 'CLP', 100000000, 1, true, RM],
    ['M-O1-SINMONTO', 'O1', 'CLP', null, 0, true, RM],     // sin tramo ni monto: en ningún rango, se informa
    ['M-LS-SINMONTO', 'LS', 'CLP', null, 0, false, RM],
];
foreach ($filas as [$codigo, $tipo, $moneda, $monto, $visible, $abierta, $region]) {
    $ins->execute([$codigo, "Servicio $codigo", $abierta ? 5 : 8, $abierta ? 'Publicada' : 'Adjudicada', $tipo, $region, $moneda, $monto, $visible,
        date('Y-m-d H:i:s', strtotime($abierta ? '+10 days' : '-10 days'))]);
}
$cods = static function (array $f): array {
    $c = array_column(buscarLicitaciones($f + ['estado' => 'todas'], 100, 0)['items'], 'codigo');
    sort($c);
    return $c;
};
$n = static fn (array $f): int => contarLicitaciones($f + ['estado' => 'todas']);

seccion('Tramos legales');
check(TRAMOS_UTM_POR_TIPO['LP'] === [1000, 2000] && TRAMOS_UTM_POR_TIPO['LQ'] === [2000, 5000], 'LP es de 1.000 a menos de 2.000 UTM (2.000–5.000 es LQ)');
check(array_column(TAMANOS_LICITACION, 'utm') === [[0, 100], [100, 1000], [1000, 5000], [5000, null]], 'los rangos son contiguos: cada uno empieza donde termina el anterior');

seccion('Cada licitación en un solo rango');
check($cods(['tamano' => 'chica']) === ['M-L1', 'M-L1-OCULTO', 'M-O1-99'], 'chica: L1 (también con monto oculto) y la obra de 99 UTM');
check($cods(['tamano' => 'mediana']) === ['M-LE', 'M-LE-ADJ', 'M-LS', 'M-O1-100'], 'mediana: LE, LS de $20 M y la obra de exactamente 100 UTM');
check($cods(['tamano' => 'grande']) === ['M-LP', 'M-LQ', 'M-O1-1000', 'M-SINTIPO'], 'grande: LP, LQ en UF, la obra de 1.000 UTM y la sin tipo de $100 M');
check($cods(['tamano' => 'mayor']) === ['M-LR', 'M-LR-OCULTO', 'M-O1-5000'], 'mayor: LR (en USD o con monto oculto) y la obra de exactamente 5.000 UTM');
$todas = $n([]);
$suma = $n(['tamano' => 'chica']) + $n(['tamano' => 'mediana']) + $n(['tamano' => 'grande']) + $n(['tamano' => 'mayor']);
$fuera = $cods(['tamano_sin_clasificar' => true]);
check($fuera === ['M-LS-SINMONTO', 'M-O1-SINMONTO'] && $suma + count($fuera) === $todas,
    "sin huecos ni solapes: los 4 rangos ($suma) + sin tramo ni monto (" . count($fuera) . ") = todas ($todas)");

seccion('Combinado con región y pestañas');
check($n(['tamano' => 'mediana', 'region' => 'biobio']) === 1 && $n(['tamano' => 'mayor', 'region' => 'RM']) === 2, 'con región');
check(contarLicitaciones(['tamano' => 'mediana', 'estado' => 'activas']) === 3 && contarLicitaciones(['tamano' => 'mediana', 'estado' => 'adjudicadas']) === 1,
    'con las pestañas Abiertas y Adjudicadas');

seccion('Panel');
$c = consultaBusqueda(['tamano' => 'grande']);
check(filtrosRepositorio($c)['tamano'] === 'grande' && !isset(filtrosRepositorio($c)['tipos']), 'el panel filtra por el rango (tipo o monto), no solo por tipo');
check(array_column(filtrosActivos($c), 0) === ['Monto: de 1.000 a menos de 5.000 UTM'], 'etiqueta del filtro activo');
$r = pagina('buscar.php', $ana['id'], ['get' => ['tamano' => 'mediana', 'estado' => 'todas']]);
check($r['status'] === 200 && str_contains($r['cuerpo'], '<strong>4</strong>') && str_contains($r['cuerpo'], 'aviso-monto')
    && str_contains($r['cuerpo'], '2 licitaciones no tienen tipo con tramo ni monto'), 'la página muestra 4 y avisa cuántas no caben en ningún rango (2)');
check(str_contains($r['cuerpo'], 'Menos de 100 UTM (≈ menos de') && str_contains($r['cuerpo'], '5.000 UTM o más'), 'opciones del selector sin solapes');

seccion('API');
$r = api('licitaciones.php', $key, ['get' => ['tamano' => 'grande', 'estado' => 'todas', 'limit' => '25']]);
$codigos = array_column($r['data']['resultados'] ?? [], 'codigo');
sort($codigos);
check(($r['ok'] ?? false) && $codigos === ['M-LP', 'M-LQ', 'M-O1-1000', 'M-SINTIPO'], 'GET licitaciones.php?tamano=grande trae lo mismo que el panel');
$r = api('licitaciones.php', $key, ['get' => ['tamano' => 'enorme']]);
check(($r['ok'] ?? true) === false && ($r['error']['codigo'] ?? '') === 'tamano_invalido', 'tamano desconocido: 400 tamano_invalido');
$r = api('licitaciones.php', $key, ['get' => ['monto_min' => (string) (50 * $utm), 'estado' => 'todas', 'limit' => '25']]);
check(($r['ok'] ?? false) && !in_array('M-L1-OCULTO', array_column($r['data']['resultados'], 'codigo'), true)
    && str_contains(implode(' ', $r['data']['avisos'] ?? []), 'no incluyen licitaciones sin monto'), 'monto_min avisa que deja fuera las sin monto y sugiere tamano');

terminar();
