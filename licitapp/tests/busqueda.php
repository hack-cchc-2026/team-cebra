<?php
/**
 * Página Buscar: lectura de filtros desde la URL, resultados sin texto, filtros por tamaño, región,
 * plazos y organismo, orden, conteos por pestaña, URLs limpias, resaltado y fragmentos.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/vistas.php';
require_once __DIR__ . '/../config/busqueda_panel.php';

limpiarBase();

$dia = static fn (int $dias, string $hora = '15:00:00'): string => date('Y-m-d', strtotime("$dias days")) . 'T' . $hora;
getDB()->beginTransaction();
foreach ([
    ['B-1', 'Campaña comunicacional de verano', $dia(1), ['Tipo' => 'LE', 'MontoEstimado' => 20000000,
        'Comprador' => ['RegionUnidad' => 'Región del Biobío'], 'Fechas' => ['FechaPublicacion' => $dia(0, '09:00:00')]]],
    ['B-2', 'Diseño de sitio web municipal', $dia(10), ['Tipo' => 'L1', 'MontoEstimado' => 3000000,
        'Comprador' => ['RegionUnidad' => 'Región del Libertador General Bernardo O´Higgins'], 'Fechas' => ['FechaPublicacion' => $dia(-20, '09:00:00')]]],
    ['B-3', 'Servicio de aseo hospitalario', $dia(5), ['Tipo' => 'LP', 'MontoEstimado' => null, 'VisibilidadMonto' => 0,
        'Comprador' => ['NombreOrganismo' => 'SERVICIO DE SALUD SUR', 'RegionUnidad' => 'Región Metropolitana de Santiago'],
        'Fechas' => ['FechaPublicacion' => $dia(-3, '09:00:00')]]],
    ['B-4', 'Campaña de difusión 2025', $dia(-30), ['Tipo' => 'LR', 'MontoEstimado' => 500000000, 'CodigoEstado' => 8, 'Estado' => 'Adjudicada',
        'Comprador' => ['RegionUnidad' => 'Región del Biobío'], 'Fechas' => ['FechaPublicacion' => $dia(-60, '09:00:00')]]],
    ['B-5', 'Servicio de impresión de afiches', $dia(-180), ['Tipo' => 'L1', 'MontoEstimado' => 2000000, 'CodigoEstado' => 8, 'Estado' => 'Adjudicada',
        'Comprador' => ['RegionUnidad' => 'Región del Biobío'], 'Fechas' => ['FechaPublicacion' => $dia(-200, '09:00:00')]]],
] as [$codigo, $nombre, $cierre, $extra]) {
    guardarRegistro(registroDesdeApi(detalleApi($codigo, $nombre, $cierre, $extra)['Listado'][0]), 'api', date('Y-m-d H:i:s'));
}
getDB()->commit();

/** Códigos de la búsqueda armada desde una URL ($get) en la pestaña indicada. */
function codigos(array $get, ?string $estado = null): array
{
    return array_column(buscarLicitaciones(filtrosRepositorio(consultaBusqueda($get), $estado), 20, 0)['items'], 'codigo');
}

function total(array $get, ?string $estado = null): int
{
    return contarLicitaciones(filtrosRepositorio(consultaBusqueda($get), $estado));
}

seccion('Lectura de la URL');
$c = consultaBusqueda([]);
check($c['estado'] === 'activas' && $c['orden'] === 'cierre' && $c['pagina'] === 1, 'sin parámetros: abiertas por cierre más próximo');
$c = consultaBusqueda(['estado' => 'xx', 'tamano' => 'gigante', 'cierre' => '99', 'publicada' => ['7'], 'orden' => 'monto; DROP', 'p' => '-3']);
check($c['estado'] === 'activas' && $c['tamano'] === '' && $c['cierre'] === '' && $c['publicada'] === '' && $c['orden'] === 'cierre' && $c['pagina'] === 1,
    'valores desconocidos, listas o páginas negativas se ignoran');
check(consultaBusqueda(['q' => 'campaña'])['orden'] === 'relevancia', 'con texto ordena por relevancia');
check(consultaBusqueda(['orden' => 'relevancia'])['orden'] === 'cierre', 'sin texto no se puede ordenar por relevancia');
$c = consultaBusqueda(['estado' => 'adjudicadas']);
check($c['orden'] === 'recientes' && ordenesBusqueda($c)['cierre'] === 'Cierre más reciente', 'histórico: publicación más reciente primero');

seccion('Resultados sin escribir nada');
check(codigos([]) === ['B-1', 'B-3', 'B-2'], 'lista todas las abiertas, la que cierra antes primero');
check(total([]) === 3 && total([], 'todas') === 5 && total([], 'adjudicadas') === 2 && total([], 'cerradas') === 0, 'conteos por pestaña');
check(codigos(['estado' => 'todas']) === ['B-1', 'B-3', 'B-2', 'B-4', 'B-5'], 'todas: la publicada más recientemente primero');

seccion('Filtros');
check(codigos(['tamano' => 'mediana']) === ['B-1'] && codigos(['tamano' => 'chica']) === ['B-2'], 'tamaño según el tipo (LE mediana, L1 chica)');
check(codigos(['region' => 'Región del Libertador General Bernardo O´Higgins']) === ['B-2'], 'región con el nombre guardado');
check(codigos(['cierre' => '1']) === ['B-1'], 'cierra hoy o mañana');
check(codigos(['cierre' => 'holgura']) === ['B-2'], 'cierra en más de 7 días');
check(total(['estado' => 'todas', 'cierre' => '1']) === 5, 'el plazo de cierre no se aplica al histórico');
check(codigos(['publicada' => '7']) === ['B-1', 'B-3'], 'publicadas en los últimos 7 días');
check(codigos(['organismo' => 'salud']) === ['B-3'], 'organismo por parte del nombre');
$campana = codigos(['q' => 'campana'], 'todas');
sort($campana);
check($campana === ['B-1', 'B-4'], 'texto sin tilde encuentra “campaña”');
check(codigos(['q' => 'campana']) === ['B-1'] && codigos(['q' => 'campaña verano']) === ['B-1'] && codigos(['q' => 'campaña aseo']) === [],
    'abiertas con texto (sin el índice de texto): sin tildes y con todas las palabras');
check((codigos(['q' => 'servicio'])[0] ?? null) === 'B-3' && codigos(['q' => '100%']) === [], 'abiertas: primero la que lo dice en el nombre; un % no rompe la búsqueda');
$conGet = consultaBusqueda(['q' => 'campaña']);
check(contarPorEstado(filtrosRepositorio($conGet, 'activas'), filtrosRepositorio($conGet, 'todas'))
    === ['activas' => total(['q' => 'campaña']), 'todas' => total(['q' => 'campaña'], 'todas'), 'adjudicadas' => total(['q' => 'campaña'], 'adjudicadas'),
        'cerradas' => total(['q' => 'campaña'], 'cerradas')], 'los conteos de las pestañas en un solo recorrido calzan con contarlos por separado');
check(codigos(['orden' => 'monto']) === ['B-1', 'B-2', 'B-3'], 'mayor monto primero y sin monto al final');
check(array_column(buscarLicitaciones(['estado' => 'activas', 'tipo' => 'le'], 25, 0)['items'], 'codigo') === ['B-1'], 'la API sigue filtrando por un tipo');

seccion('URL y etiquetas');
check(urlBusqueda(consultaBusqueda([])) === '?', 'sin filtros la URL queda limpia');
check(urlBusqueda(consultaBusqueda(['q' => 'web', 'estado' => 'todas', 'p' => '3']), ['p' => '']) === '?q=web&estado=todas', 'quitar la página conserva el resto');
check(urlBusqueda(consultaBusqueda(['estado' => 'todas']), ['estado' => 'activas']) === '?', 'abiertas es la pestaña por defecto');
$activos = filtrosActivos(consultaBusqueda(['q' => 'web', 'region' => 'Región del Biobío', 'cierre' => '7']));
check(array_column($activos, 0) === ['“web”', 'Región: Biobío', 'Cierra: en 7 días o menos'], 'etiquetas de filtros activos');
check($activos[1][1] === '?q=web&cierre=7', 'cada etiqueta sabe cómo quitarse');
check(etiquetaRegion('Región del Libertador General Bernardo O´Higgins')[0] === "O'Higgins" && etiquetaRegion('Región del Ñuble')[0] === 'Ñuble'
    && etiquetaRegion('Región de los Lagos')[0] === 'Los Lagos', 'nombres cortos de región');
check(count(regionesDisponibles()) === 16 && array_slice(array_values(regionesDisponibles()), 6, 5) === ['Metropolitana de Santiago', "O'Higgins", 'Maule', 'Ñuble', 'Biobío'],
    'las 16 regiones oficiales de norte a sur');
check(str_starts_with(etiquetaTamano('mediana'), 'De 100 a menos de 1.000 UTM (≈ $') && str_starts_with(etiquetaTamano('chica'), 'Menos de 100 UTM') && str_starts_with(etiquetaTamano('mayor'), '5.000 UTM o más'), 'rangos de monto en UTM sin solapes, con su equivalente en pesos');

seccion('Resaltado y fragmentos');
check(palabrasBusqueda('de la campaña y web') === ['campaña', 'web'], 'ignora palabras cortas');
check(resaltar('Campaña <b>web</b>', palabrasBusqueda('campana')) === '<mark>Campaña</mark> &lt;b&gt;web&lt;/b&gt;', 'resalta sin distinguir tildes y escapa el HTML');
check(resaltar('capacitaciones', palabrasBusqueda('capacitación')) === '<mark>capacitaciones</mark>', 'resalta la palabra completa a partir del prefijo');
check(resaltar('recapacitar', palabrasBusqueda('capacita')) === 'recapacitar', 'no resalta a mitad de palabra');
$f = fragmento(str_repeat('relleno ', 40) . 'campaña final', ['campaña'], 100);
check(str_starts_with($f, '…') && str_contains($f, 'campaña'), 'el fragmento se centra en la palabra buscada');
check(fragmento('corto', [], 100) === 'corto', 'un texto corto queda igual');
check(montoCorto(6900000) === '$6,9 M' && montoCorto(69000000) === '$69 M' && montoCorto(850000) === '$850 mil', 'montos compactos');


seccion('Período de publicación');
check(total([], 'todas') === 5 && periodoEfectivo(consultaBusqueda([])) === 'todo' && filtrosActivos(consultaBusqueda(['estado' => 'todas'])) === [],
    'sin elegir período se busca en todo el índice (no hay período por defecto)');
check(total(['publicada' => '90'], 'todas') === 4 && urlBusqueda(consultaBusqueda(['estado' => 'todas', 'publicada' => '90'])) === '?estado=todas&publicada=90',
    'últimos 3 meses es una opción, y se mantiene en la URL');
$rango = ['publicada' => 'rango', 'desde' => date('Y-m-d', strtotime('-210 days')), 'hasta' => date('Y-m-d', strtotime('-190 days'))];
check(codigos($rango, 'todas') === ['B-5'] && total($rango, 'adjudicadas') === 1, 'rango de fechas elegido');
$fuera = consultaBusqueda(['publicada' => 'rango', 'desde' => '2001-01-01', 'hasta' => '2001-02-30']);
check($fuera['desde'] === fechaMinimaIndice() && $fuera['hasta'] === date('Y-m-d'), 'fechas inválidas o anteriores al índice se ajustan a lo que hay');
$invertido = consultaBusqueda(['publicada' => 'rango', 'desde' => date('Y-m-d'), 'hasta' => date('Y-m-d', strtotime('-10 days'))]);
check($invertido['desde'] < $invertido['hasta'], 'un rango al revés se ordena');
check(str_contains(urlBusqueda(consultaBusqueda($rango)), 'desde=') && !str_contains(urlBusqueda(consultaBusqueda($rango), ['publicada' => '30']), 'desde='),
    'desde y hasta solo viajan en la URL con el rango');
check(textoPeriodo(consultaBusqueda(['publicada' => '90'])) === 'en los últimos 3 meses' && str_starts_with(filtrosActivos(consultaBusqueda($rango))[0][0], 'Publicada del '),
    'el período se explica en palabras');
check(textoSinIndice(filtrosRepositorio(consultaBusqueda(['publicada' => '90']), 'todas')) && !textoSinIndice(filtrosRepositorio(consultaBusqueda([]), 'todas'))
    && !textoSinIndice(filtrosRepositorio(consultaBusqueda(['publicada' => '365']), 'todas')), 'períodos cortos se buscan sin el índice de texto; los largos, con él');
check(codigos(['q' => 'impresion afiches'], 'todas') === ['B-5'] && codigos(['q' => 'impresion afiches', 'publicada' => 'rango'] + $rango, 'todas') === ['B-5'],
    'con o sin índice de texto se encuentra lo mismo');

terminar();
