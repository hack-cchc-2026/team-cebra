<?php
/**
 * Análisis del mercado: Panorama del rubro (tendencia, años, meses, regiones, tipos de comprador y cuota con la
 * posición de la empresa) y Dónde competir (poca competencia con proveedor dominante, desiertas que vuelven y
 * contratos para arrebatar en las cuentas objetivo), más las dos páginas y el menú.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/vistas.php';
require_once __DIR__ . '/../config/inteligencia.php';
require_once __DIR__ . '/../config/cuentas.php';
require_once __DIR__ . '/../config/panorama.php';

limpiarBase();
$db = getDB();

function pagina(string $script, int $usuario, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_panel.php') . ' ' . escapeshellarg($script) . ' '
        . escapeshellarg(json_encode(['usuario' => $usuario] + $opciones)));
    return json_decode((string) $salida, true) ?: ['status' => 0, 'cuerpo' => (string) $salida, 'flashes' => []];
}

$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$vacia = crearCuentaConPerfil('Vacía', perfilCebra());
$beto = crearUsuario($vacia['id'], 'beto@vacia.test', 'Beto Soto', 'admin');
guardarRutEmpresa($cebra['id'], '76.444.444-2');

$fecha = static fn (string $intervalo): string => date('Y-m-d H:i:s', strtotime($intervalo));
$proveedor = static function (string $rut, string $nombre) use ($db): int {
    $db->prepare('INSERT INTO proveedores (rut, nombre) VALUES (?, ?)')->execute([$rut, $nombre]);
    return (int) $db->lastInsertId();
};
$rival = $proveedor('77000001-1', 'AGENCIA DOMINANTE');
$otro = $proveedor('77000002-K', 'MEDIOS GRANDES');
$propio = $proveedor('76444444-2', 'CEBRA SPA');

/**
 * Licitación del rubro de Cebra: [código, nombre, organismo, publicada, estado, oferentes, adjudicada, monto, duración, ganador].
 */
$licitacion = static function (array $l) use ($db, $cebra): int {
    [$codigo, $nombre, $org, $publicada, $estado, $oferentes, $adjudicada, $monto, $duracion, $ganador] = $l + array_fill(0, 10, null);
    $db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, organismo_codigo, organismo_nombre, region, sector, moneda,
            monto_estimado, fecha_publicacion, fecha_cierre, fecha_adjudicacion, numero_oferentes, monto_adjudicado_clp, duracion_meses, huella, fuente_ultima, ingested_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'CLP', ?, ?, ?, ?, ?, ?, ?, ?, 'zip', NOW())")
        ->execute([$codigo, $nombre, $estado, [5 => 'Publicada', 7 => 'Desierta', 8 => 'Adjudicada'][$estado], $org[0], $org[1], $org[2], $org[3],
            $monto ?? 30000000, $publicada, $estado === 5 ? date('Y-m-d H:i:s', strtotime('+10 days')) : $publicada, $adjudicada, $oferentes, $monto, $duracion, sha1($codigo)]);
    $id = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO mercado_cuenta (account_id, licitacion_id, coincidencia) VALUES (?, ?, 60)')->execute([$cebra['id'], $id]);
    if ($ganador !== null) {
        $db->prepare('INSERT INTO ofertas (licitacion_id, proveedor_id, lineas_ofertadas, lineas_ganadas, moneda, total_adjudicado_clp) VALUES (?, ?, 1, 1, ?, ?)')
            ->execute([$id, $ganador, 'CLP', $monto]);
    }
    return $id;
};
$alfa = ['5001', 'I MUNICIPALIDAD DE ALFA', 'Región de Valparaíso', 'Municipalidades'];
$beta = ['5002', 'HOSPITAL BETA', 'Región del Biobío', 'Salud'];
$gama = ['5003', 'MINISTERIO GAMA', 'Región Metropolitana de Santiago', 'Gob. Central, Universidades'];

// Alfa: sin competencia (un oferente) y la agencia dominante gana todo; una desierta que volvió a publicarse.
foreach ([2, 5, 8] as $i => $meses) {
    $licitacion(["A-$i", "Campaña de difusión $i", $alfa, $fecha("-$meses months"), 8, 1, $fecha('-' . ($meses - 1) . ' months'), 10000000, null, $rival]);
}
$licitacion(['A-D', 'Campaña radial de verano', $alfa, $fecha('-4 months'), 7, 2]);
$licitacion(['A-R', 'Campaña radial de verano segundo llamado', $alfa, $fecha('-3 months'), 5, null]);
// Beta: mucha competencia, el año anterior; Cebra gana una. Una desierta que aún no vuelve.
foreach ([14, 15] as $i => $meses) {
    $licitacion(["B-$i", "Video institucional $i", $beta, $fecha("-$meses months"), 8, 5, $fecha('-' . ($meses - 1) . ' months'), 20000000, null, $otro]);
}
$licitacion(['B-C', 'Fotografía de eventos', $beta, $fecha('-16 months'), 8, 5, $fecha('-15 months'), 5000000, null, $propio]);
$licitacion(['B-D', 'Producción audiovisual de cápsulas', $beta, $fecha('-2 months'), 7, 3]);
// Gama (cuenta objetivo): un contrato del rival y uno de Cebra que vencen pronto; uno con fecha de adjudicación imposible.
$licitacion(['G-1', 'Asesoría comunicacional', $gama, $fecha('-11 months -10 days'), 8, 1, $fecha('-11 months'), 8000000, 12, $rival]);
$licitacion(['G-2', 'Diseño de piezas gráficas', $gama, $fecha('-11 months -10 days'), 8, 3, $fecha('-11 months'), 4000000, 12, $propio]);
$licitacion(['G-F', 'Plan de medios', $gama, $fecha('-1 months'), 8, 2, $fecha('+400 days'), 1000000, null, $otro]);
$db->prepare('INSERT INTO cuentas_objetivo (account_id, organismo_codigo, organismo_nombre, nivel) VALUES (?, ?, ?, 1)')->execute([$cebra['id'], $gama[0], $gama[1]]);

seccion('Panorama del rubro');
$p = panoramaRubro($cebra['id'], []);
check($p['monto_12'] === 30000000.0 + 8000000 + 4000000 && $p['monto_previo'] === 45000000.0 && $p['variacion'] === -7,
    'adjudicado en 12 meses frente a los 12 anteriores (por fecha de adjudicación)');
check($p['lic_12'] === 9 && $p['lic_previo'] === 3, 'licitaciones publicadas en 12 meses frente a los 12 anteriores');
check(max(array_map('intval', array_column($p['por_anio'], 'anio'))) <= (int) date('Y'), 'una fecha de adjudicación futura (error de origen) no crea un año en el gráfico');
check(array_sum(array_map(static fn (array $a): float => (float) $a['monto'], $p['por_anio'])) === 30000000.0 + 45000000 + 12000000,
    'el gráfico por año suma solo adjudicaciones con fecha válida');
check(array_sum($p['por_mes']) === 12 && count($p['por_mes']) === 12, 'cuándo se compra: las 12 licitaciones repartidas en 12 meses');
check(array_column($p['por_region'], 'region') === ['Región del Biobío', 'Región de Valparaíso', 'Región Metropolitana de Santiago'], 'regiones por monto: primero la de mayor gasto');
$tipos = array_column($p['por_tipo'], null, 'tipo');
check(isset($tipos['municipio']) && $tipos['municipio']['monto'] === 30000000.0 && $tipos['municipio']['compradores'] === 1, 'gasto por tipo de comprador');

seccion('Cuota de mercado');
$c = $p['cuota'];
check($c['monto'] === 30000000.0 + 45000000 + 12000000 + 1000000 && $c['ganadores'] === 3, 'monto adjudicado total y proveedores que ganaron');
check($c['top'][0]['id'] === $otro && $c['top'][1]['id'] === $rival && $c['concentracion'] === 100, 'ranking por monto y concentración de los 10 primeros');
check($c['tu'] !== null && $c['tu']['posicion'] === 3 && $c['tu']['ganadas'] === 2 && abs($c['tu']['pct'] - 100 * 9000000 / 88000000) < 0.01,
    'la empresa ve su posición y su cuota (por el RUT del perfil)');
$c = cuotaMercado($cebra['id'], ['region' => 'Región de Valparaíso']);
check(count($c['top']) === 1 && $c['top'][0]['id'] === $rival && $c['tu']['posicion'] === null, 'el filtro de región cambia la cuota (sin adjudicaciones propias, sin posición)');
check(cuotaMercado($vacia['id'], [])['tu'] === null, 'sin RUT en el perfil no hay posición propia');

seccion('Dónde competir');
$r = resumenCompetencia($cebra['id'], []);
check($r['un_oferente'] === 4 && $r['pct_un_oferente'] === (int) round(100 * 4 / 11) && $r['desiertas_12'] === 2, 'licitaciones con un solo oferente y desiertas del año');
$poca = compradoresPocaCompetencia($cebra['id'], []);
check($poca['total'] === 2 && array_column($poca['filas'], 'codigo') === ['5001', '5003'] && $poca['filas'][0]['pct_un_oferente'] === 75,
    'compradores con poca competencia (al menos 3 licitaciones con oferentes conocidos; Beta compite mucho), por gasto');
check($poca['filas'][0]['dominante']['id'] === $rival && $poca['filas'][0]['dominante']['pct'] === 100 && $poca['filas'][1]['dominante']['pct'] === 62,
    'con su proveedor dominante (la mitad o más de lo adjudicado)');
$d = desiertasRecientes($cebra['id'], []);
check($d['total'] === 2 && $d['pendientes'] === 1 && $d['filas'][0]['codigo_externo'] === 'B-D', 'desiertas del año: primero las que aún no vuelven');
check($d['filas'][1]['republicada']['codigo'] === 'A-R' && $d['filas'][1]['republicada']['activa'], 'la que volvió a publicarse muestra la nueva (por nombre parecido)');
$a = contratosParaArrebatar($cebra['id']);
check($a['cuentas'] === 1 && $a['total'] === 1 && $a['filas'][0]['codigo_externo'] === 'G-1', 'contratos para arrebatar: solo los de la competencia en tus cuentas objetivo');
check(contratosParaArrebatar($vacia['id']) === ['filas' => [], 'total' => 0, 'cuentas' => 0], 'sin cuentas objetivo no hay contratos para arrebatar');

seccion('Páginas');
$sinAvisos = static fn (array $p): bool => $p['status'] === 200 && !preg_match('/(Warning|Notice|Deprecated|Fatal error)\b/', $p['cuerpo']);
// Tu mercado: Resumen (antes Panorama), Dónde competir y Precios son pestañas de mercado.php con un mismo filtro.
$p = pagina('mercado.php', $ana['id']);
// El contenido pesado se difiere: el shell trae el esqueleto y apunta al fragmento (?parcial=1); el contenido real se
// pide aparte (parcial=full = render síncrono completo, el mismo respaldo que usan los navegadores sin JavaScript).
$pc = pagina('mercado.php', $ana['id'], ['get' => ['parcial' => 'full']]);
check($sinAvisos($pc) && str_contains($pc['cuerpo'], 'Quién se lleva el rubro') && str_contains($pc['cuerpo'], 'puesto 3 de 3'), 'Tu mercado abre en Resumen, con la posición de la empresa');
check($sinAvisos($p) && str_contains($p['cuerpo'], 'id="mercado-contenido"') && str_contains($p['cuerpo'], 'parcial=1') && str_contains($p['cuerpo'], 'Calculando el análisis'),
    'el Resumen difiere el contenido pesado con un esqueleto y lo carga por fetch');
$pf = pagina('mercado.php', $ana['id'], ['get' => ['parcial' => '1']]);
check(str_contains($pf['cuerpo'], 'Quién se lleva el rubro') && !str_contains($pf['cuerpo'], 'aria-label="Análisis de tu mercado"'),
    'el fragmento parcial trae el contenido sin el shell');
check(!str_contains($p['cuerpo'], 'panel/mercado.php') && !str_contains($p['cuerpo'], 'nav-analizar'), 'Mercado permanece accesible con sesión pero oculto del menú');
check(str_contains($p['cuerpo'], 'aria-label="Análisis de tu mercado"') && str_contains($p['cuerpo'], 'mercado.php?vista=competir') && str_contains($p['cuerpo'], 'mercado.php?vista=precios'),
    'con las pestañas Resumen, Dónde competir y Precios');
$p = pagina('mercado.php', $ana['id'], ['get' => ['vista' => 'competir', 'region' => 'Región de Valparaíso', 'tipo' => 'no-existe']]);
check($sinAvisos($p) && str_contains($p['cuerpo'], 'Limpiar filtros') && str_contains($p['cuerpo'], 'name="vista" value="competir"')
    && str_contains($p['cuerpo'], 'mercado.php?vista=precios&amp;region=Regi'), 'el filtro válido se aplica, se ignora el desconocido y se conserva al cambiar de pestaña');
$p = pagina('mercado.php', $ana['id'], ['get' => ['vista' => 'competir', 'parcial' => 'full']]);
check($sinAvisos($p) && str_contains($p['cuerpo'], 'I Municipalidad de Alfa') && str_contains($p['cuerpo'], 'A-R') && str_contains($p['cuerpo'], 'lo ganó sin competencia'),
    'Dónde competir carga con las tres listas');
check(str_contains($p['cuerpo'], 'compradores.php?vista=poca') && str_contains($p['cuerpo'], 'vencimientos.php?cuentas=objetivo'),
    'y lleva a la vista Poca competencia de Compradores y a Contratos por vencer de las cuentas objetivo');
$p = pagina('mercado.php', $beto['id'], ['get' => ['vista' => 'competir', 'parcial' => 'full']]);
check($sinAvisos($p) && str_contains($p['cuerpo'], 'Elegir cuentas objetivo'), 'una cuenta sin mercado ni cuentas objetivo ve estados vacíos');
check($sinAvisos(pagina('mercado.php', $beto['id'])), 'el Resumen sin datos carga sin errores');
// Por CLI no se leen las cabeceras: se verifica la redirección; el destino (pestaña y filtro) lo arma cada archivo.
foreach (['panorama.php', 'donde_competir.php', 'precios.php'] as $antigua) {
    $r = pagina($antigua, $ana['id'], ['get' => ['region' => 'Región de Valparaíso']]);
    check($r['status'] === 302 && $r['cuerpo'] === '', "$antigua redirige a su pestaña de Tu mercado");
}

seccion('Compradores y sus vistas');
check(conteosVistasCompradores($cebra['id'], []) === ['todos' => 3, 'poca' => 2, 'por_vencer' => 1, 'abiertas' => 1], 'conteo de cada vista rápida');
check(array_column(compradoresRubro($cebra['id'], ['vista' => 'poca'], 25, 0)['filas'], 'codigo') === ['5001', '5003']
    && compradoresRubro($cebra['id'], ['vista' => 'poca'], 25, 0)['total'] === 2, 'Poca competencia usa la misma regla de Dónde competir');
check(array_column(compradoresRubro($cebra['id'], ['vista' => 'por_vencer'], 25, 0)['filas'], 'codigo') === ['5003']
    && array_column(compradoresRubro($cebra['id'], ['vista' => 'abiertas'], 25, 0)['filas'], 'codigo') === ['5001'], 'con contratos por vencer y con licitaciones abiertas');
check(conteosVistasCompradores($cebra['id'], ['region' => 'Región del Biobío'])['todos'] === 1 && conteosVistasCompradores($cebra['id'], ['q' => 'gama'])['poca'] === 1,
    'los conteos respetan la región y la búsqueda');
$p = pagina('compradores.php', $ana['id'], ['get' => ['vista' => 'poca']]);
check($sinAvisos($p) && str_contains($p['cuerpo'], 'Vistas de compradores') && str_contains($p['cuerpo'], 'I Municipalidad de Alfa') && !str_contains($p['cuerpo'], 'Hospital Beta')
    && str_contains($p['cuerpo'], 'Filtrar compradores'), 'la página muestra la vista elegida con el filtro común');

seccion('Contratos por vencer de las cuentas objetivo');
check(array_column(contratosPorVencer($cebra['id'], ['organismos' => ['5003'], 'meses' => 18], 25, 0)['filas'], 'codigo_externo') === ['G-1', 'G-2']
    && contratosPorVencer($cebra['id'], ['organismos' => [], 'meses' => 18], 25, 0)['total'] === 0, 'el filtro de organismos (y sin cuentas objetivo, ninguno)');
$p = pagina('vencimientos.php', $ana['id'], ['get' => ['cuentas' => 'objetivo', 'meses' => '18']]);
check($sinAvisos($p) && str_contains($p['cuerpo'], 'Asesoría comunicacional') && str_contains($p['cuerpo'], 'Solo mis cuentas objetivo'), 'la página filtra por las cuentas objetivo');

seccion('Competidores');
$p = pagina('competidores.php', $ana['id']);
check($sinAvisos($p) && str_contains($p['cuerpo'], 'Quién se lleva el rubro') && str_contains($p['cuerpo'], 'Los 10 primeros se llevan el 100 %')
    && str_contains($p['cuerpo'], 'puesto 3 de 3') && str_contains($p['cuerpo'], 'Filtrar competidores'), 'En tu rubro muestra la concentración y el puesto de la empresa');
check(!str_contains(pagina('competidores.php', $ana['id'], ['get' => ['seguidos' => '1']])['cuerpo'], 'Quién se lleva el rubro'), 'Seguidos no la muestra');

seccion('API de mercado');
function llamarApi(string $endpoint, array $get, string $key): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_endpoint.php') . ' ' . escapeshellarg($endpoint) . ' '
        . escapeshellarg(json_encode(['get' => $get, 'key' => $key])));
    return json_decode((string) $salida, true) ?: ['ok' => false, 'error' => ['codigo' => 'no_json', 'mensaje' => (string) $salida]];
}
$r = llamarApi('panorama.php', [], $cebra['key']);
check($r['ok'] && $r['data']['cuenta'] === 'Cebra' && $r['data']['ultimos_12_meses']['variacion_monto_pct'] === -7
    && $r['data']['cuota_mercado']['tu_empresa']['posicion'] === 3 && $r['data']['cuota_mercado']['top10'][0]['proveedor'] === 'MEDIOS GRANDES',
    'panorama.php: tendencia y cuota con la posición de la empresa');
check(array_keys($r['data']['publicaciones_por_mes'])[0] === 'enero' && isset($r['meta']['ventana_meses'], $r['meta']['frescura']), 'meses con nombre, ventana y frescura en meta');
$r = llamarApi('panorama.php', ['region' => 'valparaiso', 'tipo_comprador' => 'municipal'], $cebra['key']);
check($r['ok'] && $r['data']['filtros'] === ['region' => 'Región de Valparaíso', 'tipo_comprador' => 'Municipalidades'] && count($r['data']['cuota_mercado']['top10']) === 1,
    'filtros por texto, sin tildes y por el inicio del rótulo');
$r = llamarApi('panorama.php', ['region' => 'Atacama'], $cebra['key']);
check(!$r['ok'] && $r['error']['codigo'] === 'region_invalida' && str_contains($r['error']['mensaje'], 'Región del Biobío'), 'región sin datos: 400 con las opciones');
$r = llamarApi('competencia.php', [], $cebra['key']);
check($r['ok'] && $r['data']['resumen']['licitaciones_con_un_oferente'] === 4 && $r['data']['compradores_poca_competencia'][0]['proveedor_dominante']['pct_monto'] === 100
    && $r['data']['desiertas'][0]['codigo'] === 'B-D' && $r['data']['contratos_para_arrebatar'][0]['codigo'] === 'G-1', 'competencia.php: las tres listas');
$r = llamarApi('precios.php', ['monto' => 'abc'], $cebra['key']);
check(!$r['ok'] && $r['error']['codigo'] === 'monto_invalido', 'precios.php valida el monto');
$r = llamarApi('precios.php', ['modalidad' => 'licitacion', 'monto' => '1000000'], $cebra['key']);
check($r['ok'] && isset($r['data']['licitacion']) && !isset($r['data']['compra_agil']) && str_contains($r['meta']['nota'], 'no la probabilidad'), 'precios.php: una modalidad y la nota');
$r = llamarApi('panorama.php', [], $vacia['key']);
check($r['ok'] && $r['data']['cuenta'] === 'Vacía' && $r['data']['cuota_mercado']['top10'] === [] && str_contains($r['meta']['aviso'], 'aún no se calcula'),
    'cada empresa ve solo su mercado (la otra, vacío y con aviso)');
$limitada = emitirApiKey($cebra['id'], 'solo licitaciones', ['licitaciones:leer']);
check(llamarApi('panorama.php', [], $limitada)['error']['codigo'] === 'permiso_insuficiente', 'sin el permiso mercado:leer no hay acceso');

terminar();
