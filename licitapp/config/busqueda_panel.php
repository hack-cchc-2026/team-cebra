<?php
/**
 * Página Buscar del panel: lee los filtros de la URL (lo desconocido se ignora), los traduce a filtros
 * de buscarLicitaciones() y arma las opciones de las listas y las etiquetas de filtros activos.
 *
 *   $c = consultaBusqueda($_GET);
 *   buscarLicitaciones(filtrosRepositorio($c), 20, 0);
 *
 * Usa los helpers de vistas.php (regionCorta, montoCorto): se carga después de él.
 */

require_once __DIR__ . '/licitaciones_repo.php';
require_once __DIR__ . '/perfil_form.php';
require_once __DIR__ . '/zonas_geo.php';
require_once __DIR__ . '/geo_chile.php';

const ESTADOS_BUSQUEDA = ['activas' => 'Abiertas', 'todas' => 'Todas', 'adjudicadas' => 'Adjudicadas', 'cerradas' => 'Cerradas o desiertas'];

// TAMANOS_LICITACION (el filtro «Monto») vive en licitaciones_repo.php: lo comparten el panel, la API y el agente.

/** Días desde hoy ('holgura' = cierra en más de 7 días: hay tiempo para preparar la oferta). */
const PLAZOS_CIERRE = ['1' => 'Hoy o mañana', '7' => 'En 7 días o menos', '30' => 'En 30 días o menos', 'holgura' => 'En más de 7 días'];
/**
 * Período de publicación, opcional: sin elegir nada se busca en todo el índice (abiertas e histórico completo).
 * 'rango' usa las fechas desde/hasta, acotadas a lo que hay en el índice.
 */
const PLAZOS_PUBLICACION = ['1' => 'Desde ayer', '7' => 'Últimos 7 días', '30' => 'Últimos 30 días', '90' => 'Últimos 3 meses',
    '180' => 'Últimos 6 meses', '365' => 'Último año', 'rango' => 'Rango de fechas'];
/** Al elegir "Rango de fechas" sin fechas, parte con los últimos 90 días (se cambian en Desde y Hasta). */
const DIAS_RANGO_INICIAL = 90;

/** Estado de la búsqueda a partir de la URL. */
function consultaBusqueda(array $get): array
{
    $valor = static fn (string $k, int $max = 80): string => is_string($get[$k] ?? null) ? mb_substr(trim($get[$k]), 0, $max) : '';
    $opcion = static fn (string $k, array $opciones): string => array_key_exists($valor($k), $opciones) && $valor($k) !== '' ? $valor($k) : '';
    // Con un proveedor, por defecto todo el histórico: las ofertas se conocen recién al cerrar la licitación.
    $proveedor = max(0, (int) $valor('proveedor'));
    $c = [
        'q' => $valor('q', 120),
        'proveedor' => $proveedor,
        'gano' => $proveedor && $valor('gano') === '1',
        'estado' => $opcion('estado', ESTADOS_BUSQUEDA) ?: estadoPorDefecto($proveedor),
        'region' => $valor('region'),
        // Comuna: depende de la región; si llega sola ("Concepción"), ubicacionValida() fija su región. Una comuna que no
        // es de la región elegida se descarta.
        'comuna' => $valor('comuna'),
        // 'auto': la comuna la preseleccionó la página al elegir la región (Santiago al elegir la Metropolitana).
        'comuna_auto' => $valor('ubic') === 'auto',
        // Zona del Gran Santiago (incremento 7): ubicacionValida() la resuelve y fija la región Metropolitana.
        // Con el filtro de zona apagado (zonasSantiagoActivas), una URL antigua con ?zona= se ignora sin error.
        'zona' => zonasSantiagoActivas() ? $valor('zona') : '',
        'tamano' => $opcion('tamano', TAMANOS_LICITACION),
        'cierre' => $opcion('cierre', PLAZOS_CIERRE),
        'publicada' => $opcion('publicada', PLAZOS_PUBLICACION),
        'organismo' => $valor('organismo'),
        'solo_privadas' => $valor('solo_privadas') === '1',
        'pagina' => max(1, min(500, (int) $valor('p'))),
    ];
    [$c['desde'], $c['hasta']] = $c['publicada'] === 'rango' ? rangoPublicacion($valor('desde', 10), $valor('hasta', 10)) : ['', ''];
    $ordenes = ordenesBusqueda($c);
    $c['orden_url'] = $opcion('orden', $ordenes);
    $c['orden'] = $c['orden_url'] ?: ($c['q'] !== '' ? 'relevancia' : ($c['estado'] === 'activas' ? 'cierre' : 'recientes'));
    return $c;
}

/** Estado de la búsqueda cuando la URL no lo dice: abiertas, o todo el histórico si se filtra por proveedor. */
function estadoPorDefecto(int $proveedor): string
{
    return $proveedor ? 'todas' : 'activas';
}

function ordenesBusqueda(array $c): array
{
    $ordenes = ['relevancia' => 'Más relevantes', 'cierre' => 'Cierre más próximo', 'recientes' => 'Publicación más reciente', 'monto' => 'Mayor monto'];
    if ($c['q'] === '') {
        unset($ordenes['relevancia']);
    }
    if ($c['estado'] !== 'activas') {
        $ordenes['cierre'] = 'Cierre más reciente';
    }
    return $ordenes;
}

/** Primer día con licitaciones en el índice (límite inferior del rango de fechas). */
function fechaMinimaIndice(): string
{
    static $minima = null;
    $minima ??= (string) (getDB()->query("SELECT DATE(MIN(fecha_publicacion)) FROM licitaciones WHERE origen = 'chilecompra'")->fetchColumn() ?: date('Y-m-d'));
    return $minima;
}

/** Rango desde/hasta válido: fechas reales, dentro del índice y en orden. Sin fechas, los últimos 90 días. */
function rangoPublicacion(string $desde, string $hasta): array
{
    $valida = static fn (string $f): ?string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) && strtotime($f) !== false && date('Y-m-d', strtotime($f)) === $f ? $f : null;
    $hoy = date('Y-m-d');
    $desde = $valida($desde) ?? date('Y-m-d', strtotime('-' . DIAS_RANGO_INICIAL . ' days'));
    $hasta = $valida($hasta) ?? $hoy;
    if ($desde > $hasta) {
        [$desde, $hasta] = [$hasta, $desde];
    }
    return [max($desde, fechaMinimaIndice()), min($hasta, $hoy)];
}

/** Período elegido ('todo' si no se eligió ninguno: todo el índice). */
function periodoEfectivo(array $c): string
{
    return $c['publicada'] !== '' ? $c['publicada'] : 'todo';
}

/** "en los últimos 3 meses", "del 01-02-2026 al 15-03-2026", "desde el 03-01-2023" (todo el histórico). */
function textoPeriodo(array $c): string
{
    $periodo = periodoEfectivo($c);
    return match ($periodo) {
        'todo' => 'desde el ' . date('d-m-Y', strtotime(fechaMinimaIndice())),
        'rango' => 'del ' . date('d-m-Y', strtotime($c['desde'])) . ' al ' . date('d-m-Y', strtotime($c['hasta'])),
        '1' => 'desde ayer',
        default => 'en los ' . mb_strtolower(PLAZOS_PUBLICACION[$periodo]),
    };
}

/**
 * Filtros para buscarLicitaciones()/contarLicitaciones(); $estado permite contar otras pestañas. $accountId acota
 * la visibilidad: públicas de ChileCompra + privadas propias. 'solo_privadas' limita a privadas de la cuenta.
 */
function filtrosRepositorio(array $c, ?string $estado = null, ?int $accountId = null): array
{
    $estado ??= $c['estado'];
    $f = array_filter(['q' => $c['q'], 'estado' => $estado, 'region' => $c['region'], 'comuna' => $c['comuna'] ?? '', 'zona' => $c['zona'] ?? '', 'organismo' => $c['organismo'], 'orden' => $c['orden'],
        'proveedor' => $c['proveedor'], 'proveedor_gano' => $c['gano']]);
    if ($accountId !== null) {
        $f['account_id'] = $accountId;
    }
    if (!empty($c['solo_privadas'])) {
        $f['solo_privadas'] = true;
    }
    if ($c['tamano'] !== '') {
        $f['tamano'] = $c['tamano'];
    }
    $periodo = periodoEfectivo($c);
    if ($periodo === 'rango') {
        $f['publicada_desde'] = $c['desde'];
        $f['publicada_hasta'] = $c['hasta'];
    } elseif ($periodo !== 'todo') {
        $f['publicada_desde'] = date('Y-m-d', strtotime('-' . (int) $periodo . ' days'));
    }
    // El plazo de cierre solo tiene sentido para las abiertas.
    if ($estado === 'activas' && $c['cierre'] !== '') {
        if ($c['cierre'] === 'holgura') {
            $f['cierre_desde'] = date('Y-m-d', strtotime('+8 days'));
        } else {
            $f['cierre_hasta'] = date('Y-m-d', strtotime('+' . (int) $c['cierre'] . ' days'));
        }
    }
    return $f;
}

/** "?q=…&estado=…" con el estado actual y los cambios indicados (los valores vacíos no se escriben). */
function urlBusqueda(array $c, array $cambios = []): string
{
    $p = array_merge([
        'q' => $c['q'], 'estado' => $c['estado'], 'region' => $c['region'], 'comuna' => $c['comuna'] ?? '', 'zona' => $c['zona'] ?? '', 'tamano' => $c['tamano'],
        'cierre' => $c['cierre'], 'publicada' => $c['publicada'], 'desde' => $c['desde'], 'hasta' => $c['hasta'], 'organismo' => $c['organismo'], 'orden' => $c['orden_url'],
        'proveedor' => $c['proveedor'] ?: '', 'gano' => $c['gano'] ? '1' : '',
        'p' => $c['pagina'] > 1 ? $c['pagina'] : '',
    ], $cambios);
    // El estado por defecto no se escribe (depende de si hay proveedor).
    if (($p['estado'] ?? '') === estadoPorDefecto((int) ($p['proveedor'] ?? 0))) {
        $p['estado'] = '';
    }
    if (empty($p['proveedor'])) {
        $p['gano'] = '';
    }
    if (($p['publicada'] ?? '') !== 'rango') {
        $p['desde'] = $p['hasta'] = '';
    }
    // Sin región no hay comuna ni zona (dependen de la región elegida; la zona fija la Metropolitana).
    if (($p['region'] ?? '') === '') {
        $p['comuna'] = $p['zona'] = '';
    }
    if ((int) ($p['p'] ?? 0) <= 1) {
        $p['p'] = '';
    }
    $p = array_filter($p, static fn ($v): bool => $v !== '' && $v !== null);
    return $p ? '?' . http_build_query($p) : '?';
}

/**
 * "Menos de 100 UTM (≈ menos de $6,9 M)" con el valor de la UTM de .env. Los rangos son [desde, hasta): un borde
 * exacto (1.000 UTM) cae solo en el rango que empieza ahí, igual que los tramos legales de Mercado Público.
 */
function etiquetaTamano(string $clave): string
{
    [$desde, $hasta] = TAMANOS_LICITACION[$clave]['utm'];
    $utm = (float) env('VALOR_UTM', '69000');
    $n = static fn (int $x): string => number_format($x, 0, ',', '.');
    return match (true) {
        $desde === 0 => 'Menos de ' . $n($hasta) . ' UTM (≈ menos de ' . montoCorto($hasta * $utm) . ')',
        $hasta === null => $n($desde) . ' UTM o más (≈ ' . montoCorto($desde * $utm) . ' o más)',
        default => 'De ' . $n($desde) . ' a menos de ' . $n($hasta) . ' UTM (≈ ' . montoCorto($desde * $utm) . ' a ' . montoCorto($hasta * $utm) . ')',
    };
}

/**
 * Aviso del filtro de monto: cómo se clasifica y cuántas licitaciones (con los demás filtros) quedan fuera de todo rango
 * por no tener tipo con tramo ni monto. Null sin rango elegido.
 */
function avisoTamano(array $c, ?int $accountId): ?string
{
    if ($c['tamano'] === '') {
        return null;
    }
    $f = filtrosRepositorio($c, null, $accountId);
    unset($f['tamano']);
    $fuera = contarLicitaciones($f + ['tamano_sin_clasificar' => true]);
    return 'El monto se clasifica por el tipo de licitación de Mercado Público (tramo legal en UTM), así incluye las de monto no público; '
        . 'las de obras u otros tipos sin tramo entran por su monto estimado.'
        . ($fuera > 0 ? ' ' . number_format($fuera, 0, ',', '.') . ($fuera === 1 ? ' licitación no tiene' : ' licitaciones no tienen') . ' tipo con tramo ni monto y no aparecen en ningún rango (en esta pestaña, con estos filtros).' : '');
}

/** Nombre corto y orden de norte a sur ("Región del Libertador General Bernardo O´Higgins" → "O'Higgins"). */
function etiquetaRegion(string $region): array
{
    $cut = geoResolverRegion($region);
    if ($cut !== null) {
        $r = geoRegion($cut);
        return [$r['corto'], $r['orden'] - 1];
    }
    return [regionCorta($region), 99];
}

/**
 * Las 16 regiones del catálogo oficial, de norte a sur: [nombre oficial => nombre corto]. Se listan todas aunque el
 * índice no tenga licitaciones de alguna: el filtro traduce el nombre oficial a como lo guarda ChileCompra.
 */
function regionesDisponibles(): array
{
    $opciones = [];
    foreach (geoRegiones() as $r) {
        $opciones[$r['nombre']] = $r['corto'];
    }
    return $opciones;
}

/**
 * Comunas de la región para la lista: [provincia => [comuna => comuna]], con los nombres oficiales (346 en todo Chile).
 * Con $zona, solo las comunas de esa zona del Gran Santiago. Región desconocida: lista vacía.
 */
function comunasDeRegionBusqueda(string $region, ?array $zona = null): array
{
    $cut = geoResolverRegion($region);
    if ($cut === null) {
        return [];
    }
    $grupos = [];
    foreach (geoComunasPorProvincia($cut) as $provincia => $comunas) {
        foreach ($comunas as $nombre) {
            if ($zona === null || comunaEnZona($nombre, $zona)) {
                $grupos[$provincia][$nombre] = $nombre;
            }
        }
    }
    return $grupos;
}

/**
 * Deja en $c una ubicación coherente y con nombres oficiales, y devuelve las comunas de la región agrupadas por provincia:
 *   - la región en cualquier redacción ("RM", "Región del Ñuble") pasa a su nombre oficial;
 *   - una comuna sola ("Concepción", "Santiago Centro") fija su región y queda con el nombre oficial;
 *   - una comuna que no es de la región elegida (p. ej. quedó de la región anterior) se descarta, no deja la búsqueda en cero;
 *   - la zona del Gran Santiago se concilia con región y comuna (conciliarZona).
 */
function ubicacionValida(array &$c, ?int $accountId = null): array
{
    $c['avisos_ubicacion'] ??= [];
    $zona = null;
    if (($c['zona'] ?? '') !== '') {
        [$f, $c['avisos_ubicacion'], $error] = conciliarZona(['zona' => $c['zona'], 'region' => $c['region'], 'comuna' => $c['comuna'] ?? '']);
        $zona = $error === null && isset($f['zona']) ? catalogoZonas()['zonas'][$f['zona']] : null;
        $c['zona'] = $zona['slug'] ?? '';
        if ($zona) {
            $c['region'] = $f['region'];
            $c['comuna'] = $f['comuna'] ?? '';
        }
    }
    $regionCut = geoResolverRegion($c['region']);
    $comunaCut = geoResolverComuna($c['comuna'] ?? '');
    if ($regionCut === null && $c['region'] === '' && $comunaCut !== null) {
        $regionCut = geoComuna($comunaCut)['region'];
    }
    if ($regionCut !== null) {
        $c['region'] = geoRegion($regionCut)['nombre'];
    }
    if (($c['comuna'] ?? '') !== '') {
        $valida = $comunaCut !== null && $regionCut !== null && geoComuna($comunaCut)['region'] === $regionCut
            && ($zona === null || comunaEnZona(geoComuna($comunaCut)['nombre'], $zona));
        $c['comuna'] = $valida ? geoComuna($comunaCut)['nombre'] : '';
    }
    if (($c['comuna'] ?? '') === '') {
        $c['comuna_auto'] = false;
    }
    return comunasDeRegionBusqueda($c['region'], $zona);
}

/**
 * Explica la ubicación elegida y ofrece el paso contrario con un clic: con comuna, ampliar a toda la región (y aclarar
 * que la comuna de Santiago no es toda la Región Metropolitana); con región sola, la comuna homónima o la capital.
 * Devuelve ['texto' => ..., 'enlaces' => [[rótulo, url]]] o null.
 */
function avisoUbicacion(array $c): ?array
{
    $regionCut = geoResolverRegion($c['region']);
    if ($regionCut === null || ($c['zona'] ?? '') !== '') {
        return null;
    }
    $region = geoRegion($regionCut);
    $nComunas = count(geoComunasDeRegion($regionCut));
    $todaRegion = ['Ver toda la región ' . $region['corto'] . ' (' . $nComunas . ' comunas)', urlBusqueda($c, ['comuna' => '', 'p' => ''])];
    if (($c['comuna'] ?? '') !== '') {
        $cut = geoResolverComuna($c['comuna'], $regionCut);
        if ($cut === null) {
            return null;
        }
        if ($cut === $region['homonima']) {
            $texto = (($c['comuna_auto'] ?? false) ? 'Al elegir la región se seleccionó su comuna homónima: ' : 'Estás viendo ')
                . 'solo la comuna de ' . $c['comuna'] . ($regionCut === '13' ? ' (el centro de la ciudad)' : '')
                . ', no toda la región ' . $region['corto'] . '.';
        } else {
            $texto = 'Estás viendo solo la comuna de ' . $c['comuna'] . ' (provincia de ' . geoProvincia(substr($cut, 0, 3))['nombre'] . ', región ' . $region['corto'] . ').';
        }
        return ['texto' => $texto, 'enlaces' => [$todaRegion]];
    }
    $sugerida = $region['homonima'] ?? $region['capital'];
    if ($sugerida === null) {
        return null;
    }
    $nombre = geoComuna($sugerida)['nombre'];
    $rotulo = $sugerida === $region['homonima'] ? 'Solo la comuna de ' . $nombre : 'Solo ' . $nombre . ' (capital regional)';
    return ['texto' => 'Estás viendo las ' . $nComunas . ' comunas de la región ' . $region['corto'] . '.', 'enlaces' => [[$rotulo, urlBusqueda($c, ['comuna' => $nombre, 'p' => ''])]]];
}

/**
 * Catálogo compacto para que panel.js repueble la comuna al instante al cambiar la región, sin esperar al servidor:
 * [{n: nombre oficial (valor del select), c: nombre corto, h: comuna homónima o null, k: capital, p: [[provincia, [comunas]]]}].
 */
function catalogoUbicacionNavegador(): array
{
    $out = [];
    foreach (geoRegiones() as $r) {
        $provincias = [];
        foreach (geoComunasPorProvincia($r['cut']) as $provincia => $comunas) {
            $provincias[] = [$provincia, array_values($comunas)];
        }
        $out[] = ['n' => $r['nombre'], 'c' => $r['corto'], 'h' => $r['homonima'] ? geoComuna($r['homonima'])['nombre'] : null,
            'k' => $r['capital'] ? geoComuna($r['capital'])['nombre'] : null, 'p' => $provincias];
    }
    return $out;
}

/** Comuna homónima de cada región para el navegador: [nombre oficial de la región => comuna] (Metropolitana → Santiago). */
function homonimasRegiones(): array
{
    $out = [];
    foreach (geoRegiones() as $r) {
        if ($r['homonima'] !== null) {
            $out[$r['nombre']] = geoComuna($r['homonima'])['nombre'];
        }
    }
    return $out;
}

/** Filtros aplicados como [etiqueta, url para quitarlo]. */
function filtrosActivos(array $c): array
{
    $activos = [];
    if ($c['q'] !== '') {
        $activos[] = ['“' . $c['q'] . '”', urlBusqueda($c, ['q' => '', 'orden' => $c['orden_url'] === 'relevancia' ? '' : $c['orden_url'], 'p' => ''])];
    }
    if ($c['region'] !== '') {
        $activos[] = ['Región: ' . etiquetaRegion($c['region'])[0], urlBusqueda($c, ['region' => '', 'comuna' => '', 'p' => ''])];
    }
    if (($c['zona'] ?? '') !== '') {
        $activos[] = ['Zona: ' . (opcionesZonas()[$c['zona']] ?? $c['zona']), urlBusqueda($c, ['zona' => '', 'p' => ''])];
    }
    if (($c['comuna'] ?? '') !== '') {
        $activos[] = ['Comuna de ' . $c['comuna'], urlBusqueda($c, ['comuna' => '', 'p' => ''])];
    }
    if ($c['tamano'] !== '') {
        $activos[] = ['Monto: ' . lcfirst(preg_replace('/ \(.*\)$/', '', etiquetaTamano($c['tamano']))), urlBusqueda($c, ['tamano' => '', 'p' => ''])];
    }
    if ($c['cierre'] !== '' && $c['estado'] === 'activas') {
        $activos[] = ['Cierra: ' . mb_strtolower(PLAZOS_CIERRE[$c['cierre']]), urlBusqueda($c, ['cierre' => '', 'p' => ''])];
    }
    if ($c['publicada'] !== '') {
        $activos[] = ['Publicada ' . textoPeriodo($c), urlBusqueda($c, ['publicada' => '', 'desde' => '', 'hasta' => '', 'p' => ''])];
    }
    if ($c['organismo'] !== '') {
        $activos[] = ['Organismo: ' . $c['organismo'], urlBusqueda($c, ['organismo' => '', 'p' => ''])];
    }
    if ($c['proveedor']) {
        $p = getDB()->prepare('SELECT COALESCE(nombre, razon_social, rut) FROM proveedores WHERE id = ?');
        $p->execute([$c['proveedor']]);
        $activos[] = [($c['gano'] ? 'Ganadas por: ' : 'Ofertó: ') . nombrePropio((string) $p->fetchColumn()),
            urlBusqueda($c, ['proveedor' => '', 'gano' => '', 'estado' => $c['estado'] === 'todas' ? 'activas' : $c['estado'], 'p' => ''])];
    }
    return $activos;
}
