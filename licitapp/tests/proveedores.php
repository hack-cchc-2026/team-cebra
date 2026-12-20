<?php
/**
 * Proveedores en todo Mercado Público: resumen precalculado (total y por región, intercambio sin tabla vacía),
 * Competidores → Todo Mercado Público, búsqueda por nombre comercial, razón social o RUT, ficha con "Ver en todo el
 * mercado", filtro de proveedor en Buscar, nombre comercial con la razón social debajo, tipos de sociedad y montos
 * absurdos por tipo de licitación.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/vistas.php';
require_once __DIR__ . '/../config/inteligencia.php';
require_once __DIR__ . '/../config/proveedores.php';
require_once __DIR__ . '/../config/busqueda_panel.php';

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
$proveedor = static function (string $rut, ?string $nombre, string $razon) use ($db): int {
    $db->prepare('INSERT INTO proveedores (rut, nombre, razon_social) VALUES (?, ?, ?)')->execute([$rut, $nombre, $razon]);
    return (int) $db->lastInsertId();
};
$entel = $proveedor('92555555-K', 'ENTEL CHILE S.A.', 'EMPRESA NACIONAL DE TELECOMUNICACIONES S A');
$agencia = $proveedor('77000001-1', 'AGENCIA UNO', 'AGENCIA UNO LIMITADA');
$centella = $proveedor('76222222-1', 'Comercial Centella', 'COMERCIAL Y DISTRIBUIDORA CENTELLA LIMITADA');

/** Licitación adjudicada con sus ofertas [proveedor, ofertado, gana]; $rubro = también en el mercado de Cebra. */
$licitacion = static function (string $codigo, string $nombre, string $region, array $ofertas, bool $rubro = false, string $hace = '-3 months')
    use ($db, $cebra): int {
    $db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, texto_busqueda, codigo_estado, estado, tipo, organismo_codigo, organismo_nombre, region, moneda, monto_estimado,
            fecha_publicacion, fecha_adjudicacion, numero_oferentes, huella, fuente_ultima, ingested_at)
        VALUES (?, ?, ?, 8, 'Adjudicada', 'LE', '5001', 'MUNICIPALIDAD DE ALFA', ?, 'CLP', 20000000, ?, ?, ?, ?, 'zip', NOW())")
        ->execute([$codigo, $nombre, $nombre, $region, date('Y-m-d H:i:s', strtotime($hace)), date('Y-m-d H:i:s', strtotime("$hace +20 days")), count($ofertas), sha1($codigo)]);
    $id = (int) $db->lastInsertId();
    foreach ($ofertas as [$p, $monto, $gana]) {
        $db->prepare("INSERT INTO ofertas (licitacion_id, proveedor_id, lineas_ofertadas, lineas_ganadas, moneda, total_ofertado_clp, total_adjudicado_clp)
            VALUES (?, ?, 1, ?, 'CLP', ?, ?)")->execute([$id, $p, (int) $gana, $monto, $gana ? $monto : null]);
    }
    if ($rubro) {
        $db->prepare('INSERT INTO mercado_cuenta (account_id, licitacion_id, coincidencia) VALUES (?, ?, 60)')->execute([$cebra['id'], $id]);
    }
    return $id;
};
$licitacion('T-1', 'Servicio de telefonía móvil', 'Región de Valparaíso', [[$entel, 15000000, true], [$centella, 16000000, false]]);
$licitacion('T-2', 'Enlaces de internet', 'Región del Biobío', [[$entel, 9000000, true]]);
$licitacion('T-3', 'Servicio de internet dedicado', 'Región del Biobío', [[$entel, 8000000, false], [$centella, 7000000, true]]);
$licitacion('M-1', 'Campaña de difusión', 'Región de Valparaíso', [[$agencia, 5000000, true], [$entel, 6000000, false]], true);
$licitacion('V-1', 'Telefonía antigua', 'Región de Valparaíso', [[$entel, 4000000, true]], false, '-40 months'); // fuera de los 36 meses

seccion('Resumen de todo el mercado');
check(competidoresMercado([], 10, 0)['total'] === 0 && fechaResumenProveedores() === null, 'sin resumen calculado, el ranking viene vacío');
check(resumenProveedoresMercado() === 3 + 5 && fechaResumenProveedores() !== null, 'calcula el total y por región (3 proveedores en 5 combinaciones con región)');
check(resumenProveedoresMercado() === null && resumenProveedoresMercado(true) === 8, 'no recalcula si está fresco, salvo que se fuerce');
check(!in_array('proveedores_mercado_nueva', $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true), 'la tabla temporal se intercambia y no queda');
$r = competidoresMercado(['orden' => 'monto'], 10, 0);
check($r['total'] === 3 && $r['filas'][0]['id'] === $entel && $r['filas'][0]['ofertas'] === 4 && $r['filas'][0]['ganadas'] === 2
    && $r['filas'][0]['monto'] === 24000000.0 && $r['filas'][0]['compradores'] === 1, 'ranking: Entel con sus 4 ofertas de 36 meses en todos los rubros');
check($r['filas'][0]['nombre'] === 'ENTEL CHILE S.A.' && $r['filas'][0]['razon_social'] === 'EMPRESA NACIONAL DE TELECOMUNICACIONES S A', 'nombre comercial y razón social');
$r = competidoresMercado(['region' => 'Región del Biobío', 'orden' => 'ganadas'], 10, 0);
check(array_column($r['filas'], 'id') === [$entel, $centella] && $r['filas'][0]['ganadas'] === 1, 'filtro por región sobre el resumen');
check(competidoresMercado(['q' => 'empresa nacional'], 10, 0)['filas'][0]['id'] === $entel && competidoresMercado(['q' => '92.555.555-K'], 10, 0)['filas'][0]['id'] === $entel,
    'búsqueda por razón social y por RUT con puntos');
check(competidoresMercado(['orden' => 'tasa'], 10, 0)['total'] === 1, 'tasa de éxito solo con 3 o más ofertas');

seccion('Sugerencias en Buscar');
$s = sugerirProveedores('entel');
check(array_column($s, 'id') === [$entel, $centella], 'primero el nombre que empieza con lo buscado ("Entel" antes que "Centella")');
check(sugerirProveedores('en') === [], 'no sugiere con menos de 3 caracteres');
$p = pagina('buscar.php', $ana['id'], ['get' => ['q' => 'entel']]);
check($p['status'] === 200 && str_contains($p['cuerpo'], 'Proveedores que coinciden con «entel»') && str_contains($p['cuerpo'], 'proveedor=' . $entel),
    'Buscar sugiere el proveedor y enlaza a sus licitaciones');
$p = pagina('buscar.php', $ana['id'], ['get' => ['proveedor' => (string) $entel]]);
check($p['status'] === 200 && preg_match('/<strong>5<\/strong> licitaciones en el índice/', $p['cuerpo']) && str_contains($p['cuerpo'], 'Ofertó: Entel Chile S.A.')
    && str_contains($p['cuerpo'], 'Ganó $15 M') && str_contains($p['cuerpo'], 'Ofertó $8 M'), 'filtro de proveedor: todo el histórico, con lo que ofertó o ganó');
$p = pagina('buscar.php', $ana['id'], ['get' => ['proveedor' => (string) $entel, 'gano' => '1', 'q' => 'internet']]);
check(preg_match('/<strong>1<\/strong> licitación en el índice/', $p['cuerpo']) && str_contains(strip_tags($p['cuerpo']), 'Enlaces de internet'), 'solo las que ganó y con texto');
$p = pagina('buscar.php', $ana['id'], ['get' => ['proveedor' => (string) $entel, 'estado' => 'activas']]);
check($p['status'] === 200 && !preg_match('/\d+<\/strong> licitaci/', $p['cuerpo']), 'en abiertas no hay ofertas (se conocen al cerrar)');
check(str_contains(urlBusqueda(consultaBusqueda(['proveedor' => (string) $entel]), ['estado' => 'activas']), 'estado=activas')
    && !str_contains(urlBusqueda(consultaBusqueda(['proveedor' => (string) $entel])), 'estado='), 'con proveedor, "Todas" es el estado por defecto de la URL');

seccion('Competidores y ficha');
$p = pagina('competidores.php', $ana['id'], ['get' => ['alcance' => 'mercado', 'q' => 'entel']]);
check($p['status'] === 200 && str_contains($p['cuerpo'], 'Proveedores de <b>todo Mercado Público</b>') && str_contains($p['cuerpo'], 'Entel Chile S.A.')
    && str_contains($p['cuerpo'], 'Empresa Nacional de Telecomunicaciones S.A.') && str_contains($p['cuerpo'], 'alcance=mercado'), 'pestaña Todo Mercado Público');
$p = pagina('competidores.php', $ana['id'], ['get' => ['q' => 'entel']]);
check(str_contains($p['cuerpo'], 'Entel Chile S.A.') && str_contains($p['cuerpo'], '0 de 1') && !str_contains($p['cuerpo'], 'Proveedores de <b>todo'), 'En tu rubro sigue mostrando solo su actividad en el rubro');
$p = pagina('competidor.php', $ana['id'], ['get' => ['id' => (string) $entel]]);
check($p['status'] === 200 && str_contains($p['cuerpo'], 'Razón social: Empresa Nacional de Telecomunicaciones S.A.') && str_contains($p['cuerpo'], 'Ver en todo el mercado')
    && !str_contains($p['cuerpo'], 'Ganado en todo el mercado'), 'la ficha parte en tu rubro y no carga todo el mercado');
$p = pagina('competidor.php', $ana['id'], ['get' => ['id' => (string) $entel, 'alcance' => 'mercado']]);
check(str_contains($p['cuerpo'], 'Ganado en todo el mercado') && str_contains($p['cuerpo'], 'Servicio de internet dedicado') && str_contains($p['cuerpo'], 'Regiones')
    && !str_contains($p['cuerpo'], 'Telefonía antigua'), 'con el botón, carga su actividad en todo el mercado (36 meses)');
$m = proveedorEnMercado($entel);
check($m['ofertas'] === 4 && $m['ganadas'] === 2 && $m['tasa'] === 50 && count($m['participaciones']) === 4 && $m['compradores'][0]['ganadas'] === 2, 'proveedorEnMercado');

seccion('Nombres y montos');
check(nombrePropio('EMPRESA NACIONAL DE TELECOMUNICACIONES S A') === 'Empresa Nacional de Telecomunicaciones S.A.' && nombrePropio('GUSTIEB SPA') === 'Gustieb SpA'
    && nombrePropio('SANTA SOFIA LTDA') === 'Santa Sofia Ltda.' && nombrePropio('AMC SERVICIOS EIRL') === 'Amc Servicios E.I.R.L.'
    && nombrePropio('ESPACIO SPA Y BELLEZA') === 'Espacio Spa y Belleza', 'tipos de sociedad (S.A., SpA, Ltda., E.I.R.L.) sin tocar un "spa" a mitad del nombre');
check(nombresProveedor('SKARNET CHILE', 'SKARNET CHILE SPA') === ['SKARNET CHILE', 'SKARNET CHILE SPA'] && nombresProveedor('ACME S.A.', 'ACME SA') === ['ACME S.A.', null]
    && nombresProveedor(null, 'SOLO RAZON') === ['SOLO RAZON', null], 'nombre comercial primero; la razón social solo si es distinta');
check(montoPlausibleSegun(3.7e12, null, 'LQ') === null && montoPlausibleSegun(5e9, null, 'LQ') === 5e9 && montoPlausibleSegun(3.7e12, null, 'LR') === 3.7e12,
    'monto absurdo para el tipo (LQ hasta 5.000 UTM) se descarta; LR no tiene tope');

terminar();
