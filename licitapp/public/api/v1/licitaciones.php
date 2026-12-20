<?php
/**
 * GET /api/v1/licitaciones.php — búsqueda en el índice local.
 * Parámetros: q, estado (activas|cerradas|adjudicadas|todas; por defecto activas), region (cualquier redacción: "RM",
 * "Metropolitana", "Santiago", "Ñuble", "VIII"; si no es una región, parte del nombre), comuna (oficial o variante:
 * "Santiago Centro" = Santiago, "Til Til" = Tiltil; sin distinguir mayúsculas ni tildes; ver geo_chile.php), zona (solo con
 * ZONAS_SANTIAGO=1 en el .env; si no, se ignora con un aviso; zona del Gran Santiago en lenguaje libre:
 * "oriente", "sector sur", "barrio alto", "oeste", "rm-resto"; ver tabla zonas_geo), tipo, organismo,
 * tamano (chica <100 UTM | mediana 100–1.000 | grande 1.000–5.000 | mayor ≥5.000; por el tipo de licitación, incluye las de
 * monto no público), monto_min, monto_max (CLP aprox. del monto estimado; sin monto no entran), cierre_desde, cierre_hasta (AAAA-MM-DD), limit (≤25), cursor.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/zonas_geo.php';
require_once __DIR__ . '/../../../config/geo_chile.php';

[$limite, $offset] = paginacion();

$estado = parametro('estado') ?? 'activas';
$tamano = parametro('tamano');
if ($tamano !== null && !isset(TAMANOS_LICITACION[$tamano])) {
    jsonError(400, 'tamano_invalido', 'tamano debe ser ' . implode(', ', array_keys(TAMANOS_LICITACION))
        . ' (menos de 100 UTM, 100 a menos de 1.000, 1.000 a menos de 5.000, 5.000 o más)');
}
if (!in_array($estado, ['activas', 'cerradas', 'adjudicadas', 'todas'], true)) {
    jsonError(400, 'estado_invalido', 'estado debe ser activas, cerradas, adjudicadas o todas');
}
$filtros = array_filter([
    'q' => parametro('q'),
    'estado' => $estado,
    'region' => parametro('region'),
    'comuna' => parametro('comuna'),
    'zona' => parametro('zona'),
    'tipo' => parametro('tipo'),
    'tamano' => parametro('tamano'),
    'organismo' => parametro('organismo'),
    'monto_min' => parametro('monto_min'),
    'monto_max' => parametro('monto_max'),
    'cierre_desde' => parametro('cierre_desde'),
    'cierre_hasta' => parametro('cierre_hasta'),
], static fn ($v): bool => $v !== null);
// Filtro de zona apagado (ZONAS_SANTIAGO): un parámetro zona se ignora sin error, con un aviso para quien llama.
// Activado: una zona pedida en el campo equivocado ("region=zona sur", "comuna=sector oriente") que no es región ni
// comuna se toma como zona. Luego se concilian zona, región y comuna para que no se contradigan.
$avisosZona = [];
if (!zonasSantiagoActivas()) {
    if (isset($filtros['zona'])) {
        $avisosZona[] = 'El filtro por zona de Santiago está desactivado: se buscó sin zona (usa region o comuna).';
        unset($filtros['zona']);
    }
} elseif (!isset($filtros['zona'])) {
    if (isset($filtros['comuna']) && geoResolverComuna($filtros['comuna']) === null && comunaCanonica($filtros['comuna']) === null
        && resolverZona($filtros['comuna']) !== null) {
        $filtros['zona'] = $filtros['comuna'];
        unset($filtros['comuna']);
    } elseif (isset($filtros['region']) && geoResolverRegion($filtros['region']) === null && resolverZona($filtros['region']) !== null) {
        $filtros['zona'] = $filtros['region'];
        unset($filtros['region']);
    }
}
[$filtros, $avisos, $errorZona] = conciliarZona($filtros);
$avisos = array_merge($avisosZona, $avisos);
// monto_min/monto_max comparan el monto estimado en CLP: las licitaciones sin monto no entran (tamano sí las clasifica).
if (isset($filtros['monto_min']) || isset($filtros['monto_max'])) {
    $avisos[] = 'monto_min/monto_max comparan el monto estimado (en CLP aprox.): no incluyen licitaciones sin monto informado. '
        . 'Para incluir las de monto no público, usa tamano (chica, mediana, grande, mayor), que clasifica por el tipo de licitación.';
}
// Región y comuna con su nombre oficial en la respuesta (el filtro igual calza con todas sus variantes guardadas).
if (isset($filtros['region']) && ($cutRegion = geoResolverRegion($filtros['region'])) !== null) {
    $filtros['region'] = geoRegion($cutRegion)['nombre'];
}
if (isset($filtros['comuna'])) {
    if (($cutComuna = geoResolverComuna($filtros['comuna'])) !== null) {
        $filtros['comuna'] = geoComuna($cutComuna)['nombre'];
    } else {
        $avisos[] = "No reconozco la comuna «{$filtros['comuna']}» entre las 346 comunas de Chile: se buscó el texto tal cual.";
    }
}
if ($errorZona !== null) {
    jsonError(400, 'zona_invalida', $errorZona, ['zonas' => opcionesZonas()]);
}
$zona = isset($filtros['zona']) ? catalogoZonas()['zonas'][$filtros['zona']] : null;
// Acota la visibilidad a lo que la cuenta puede ver: públicas de ChileCompra + privadas propias.
$filtros['account_id'] = (int) $cuenta['account_id'];
if (parametro('solo_privadas') === '1') {
    $filtros['solo_privadas'] = true;
}

$resultado = buscarLicitaciones($filtros, $limite, $offset);

// Con zona se informa qué comunas abarca, y los avisos dicen qué se ajustó si la consulta se contradecía.
jsonOk(['filtros' => $filtros, 'resultados' => $resultado['items']]
    + ($zona ? ['zona' => ['slug' => $zona['slug'], 'nombre' => $zona['nombre'], 'comunas' => $zona['comunas']]] : [])
    + ($avisos ? ['avisos' => $avisos] : []), [
    'cantidad' => count($resultado['items']),
    'next_cursor' => cursorSiguiente($offset, $limite, $resultado['hay_mas']),
    'frescura' => frescuraIndice(),
]);
