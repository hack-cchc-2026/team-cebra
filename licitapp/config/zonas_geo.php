<?php
/**
 * Zonas geográficas del Gran Santiago (journey del oferente, incremento 7).
 *
 * La agrupación es DATO (tablas zonas_geo*, migración 048): se corrige en la base sin tocar este archivo.
 * Este archivo solo sabe:
 *   - normalizar nombres de comuna y de zona (sin tildes, minúsculas, espacios simples);
 *   - reconocer una zona pedida en lenguaje hablado ("sector oriente", "barrio alto", "zona oeste de Santiago");
 *   - conciliar zona, región y comuna cuando vienen juntas, para que el resultado nunca sea contradictorio.
 *
 * El filtro SQL (condicionesBusqueda en licitaciones_repo.php) exige la región de la zona y que la comuna del registro
 * sea alguna variante de una comuna de la zona (incluidas las de sus subzonas).
 */

require_once __DIR__ . '/normalizar.php';

/** Palabras que no cambian la zona pedida: "la zona sur de Santiago" = "sur". */
const ZONAS_RELLENO = ['zona', 'zonas', 'sector', 'sectores', 'area', 'comunas', 'de', 'del', 'la', 'las', 'el', 'los', 'en', 'gran',
    'santiago', 'region', 'metropolitana', 'rm', 'ciudad', 'parte', 'lado', 'licitaciones'];

/** Nombre normalizado para comparar: minúsculas, sin tildes, sin signos, espacios simples. */
function normalizarNombreGeo(?string $texto): string
{
    return normalizarTexto($texto);
}

/**
 * Catálogo completo leído de la base (una sola vez por proceso):
 *   zonas     [slug => fila + 'comunas' => [canónicas, incluidas las de sus subzonas]]
 *   variantes [variante normalizada => comuna canónica]
 *   alias     [alias normalizado => slug]
 * Si la migración 048 no está aplicada devuelve todo vacío (la búsqueda por zona queda deshabilitada).
 */
function catalogoZonas(bool $recargar = false): array
{
    static $catalogo = null;
    if ($catalogo !== null && !$recargar) {
        return $catalogo;
    }
    $catalogo = ['zonas' => [], 'variantes' => [], 'alias' => []];
    try {
        $db = getDB();
        $zonas = $db->query('SELECT slug, nombre, ambito, region, contenida_en, orden, descripcion FROM zonas_geo ORDER BY orden, nombre')->fetchAll(PDO::FETCH_ASSOC);
        $miembros = $db->query('SELECT zona, comuna FROM zonas_geo_comunas ORDER BY comuna')->fetchAll(PDO::FETCH_ASSOC);
        $variantes = $db->query('SELECT variante, comuna FROM zonas_geo_variantes')->fetchAll(PDO::FETCH_KEY_PAIR);
        $alias = $db->query('SELECT alias, zona FROM zonas_geo_alias')->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (PDOException) {
        return $catalogo;
    }
    foreach ($zonas as $z) {
        $catalogo['zonas'][$z['slug']] = $z + ['comunas' => []];
    }
    foreach ($miembros as $m) {
        // Una comuna de una subzona también es de la zona que la contiene (Las Condes: nororiente y oriente).
        for ($slug = $m['zona'], $vueltas = 0; $slug !== null && isset($catalogo['zonas'][$slug]) && $vueltas < 5; $vueltas++) {
            $catalogo['zonas'][$slug]['comunas'][$m['comuna']] = $m['comuna'];
            $slug = $catalogo['zonas'][$slug]['contenida_en'];
        }
    }
    foreach ($catalogo['zonas'] as &$z) {
        $z['comunas'] = array_values($z['comunas']);
        usort($z['comunas'], static fn (string $a, string $b): int => strcmp(normalizarNombreGeo($a), normalizarNombreGeo($b)));
    }
    unset($z);
    foreach ($variantes as $variante => $comuna) {
        $catalogo['variantes'][normalizarNombreGeo($variante)] = $comuna;
    }
    // El nombre canónico de cada comuna miembro siempre calza, aunque falte su fila de variante.
    foreach ($miembros as $m) {
        $catalogo['variantes'][normalizarNombreGeo($m['comuna'])] ??= $m['comuna'];
    }
    foreach ($alias as $a => $slug) {
        if (isset($catalogo['zonas'][$slug])) {
            $catalogo['alias'][normalizarNombreGeo($a)] = $slug;
        }
    }
    return $catalogo;
}

/**
 * ¿Se ofrece el filtro «Zona de Santiago»? Apagado por pedido del dueño (20-12-2026): no aparece en el panel, la API
 * ignora el parámetro zona sin error y el agente de WhatsApp no lo ofrece. La lógica y las tablas zonas_geo* siguen
 * intactas: para volver a activarlo basta ZONAS_SANTIAGO=1 en el .env (y en el .env de agente-wa).
 */
function zonasSantiagoActivas(): bool
{
    return in_array(strtolower(trim((string) env('ZONAS_SANTIAGO', '0'))), ['1', 'true', 'si', 'sí', 'on'], true);
}

/** ¿Está disponible la búsqueda por zona? (activada con ZONAS_SANTIAGO y migración 048 aplicada con datos) */
function zonasDisponibles(): bool
{
    return zonasSantiagoActivas() && catalogoZonas()['zonas'] !== [];
}

/**
 * Zona pedida con cualquier redacción: slug ("rm-resto"), nombre ("Nororiente"), alias ("barrio alto", "oeste") o con
 * palabras de relleno ("la zona oriente de Santiago", "SECTOR  SUR"). Devuelve la fila de la zona o null.
 */
function resolverZona(?string $texto): ?array
{
    $cat = catalogoZonas();
    $texto = trim((string) $texto);
    if ($texto === '' || !$cat['zonas']) {
        return null;
    }
    if (isset($cat['zonas'][strtolower($texto)])) {
        return $cat['zonas'][strtolower($texto)];
    }
    $normal = normalizarNombreGeo($texto);
    $candidatos = [$normal, trim(implode(' ', array_diff(explode(' ', $normal), ZONAS_RELLENO)))];
    foreach ($candidatos as $c) {
        if ($c === '') {
            continue;
        }
        if (isset($cat['alias'][$c])) {
            return $cat['zonas'][$cat['alias'][$c]];
        }
        foreach ($cat['zonas'] as $slug => $z) {
            if ($c === normalizarNombreGeo($z['nombre']) || $c === normalizarNombreGeo(str_replace('-', ' ', $slug))) {
                return $z;
            }
        }
    }
    return null;
}

/** Comuna canónica del catálogo para un texto ("ESTACION  CENTRAL", "Santiago Centro", "Til Til"), o null. */
function comunaCanonica(?string $texto): ?string
{
    return catalogoZonas()['variantes'][normalizarNombreGeo($texto)] ?? null;
}

/** Zona principal (no subzona) de una comuna, o null si la comuna no está en el mapa (p. ej. Talca, Iquique). */
function zonaDeComuna(?string $texto): ?array
{
    $comuna = comunaCanonica($texto);
    if ($comuna === null) {
        return null;
    }
    foreach (catalogoZonas()['zonas'] as $z) {
        if ($z['contenida_en'] === null && in_array($comuna, $z['comunas'], true)) {
            return $z;
        }
    }
    return null;
}

/** ¿La comuna (con cualquier redacción) es de la zona? Considera las subzonas. */
function comunaEnZona(?string $comuna, array $zona): bool
{
    $canonica = comunaCanonica($comuna);
    return $canonica !== null && in_array($canonica, $zona['comunas'], true);
}

/** Zonas para listas: [slug => etiqueta], con las subzonas marcadas. */
function opcionesZonas(): array
{
    $opciones = [];
    foreach (catalogoZonas()['zonas'] as $slug => $z) {
        $padre = $z['contenida_en'] !== null ? (catalogoZonas()['zonas'][$z['contenida_en']]['nombre'] ?? null) : null;
        $opciones[$slug] = $z['nombre'] . ($padre ? ' (parte de ' . $padre . ')' : '');
    }
    return $opciones;
}

/**
 * Concilia zona, región y comuna de unos filtros, para que nunca se contradigan. Recibe los filtros con 'zona' en
 * cualquier redacción y devuelve [filtros, avisos, error]:
 *   - zona desconocida: error (no se filtra en silencio por otra cosa);
 *   - zona sin región: se fija la región de la zona (todas son de la Metropolitana);
 *   - zona y región distinta ("zona sur" + Biobío): manda la región explícita y la zona se descarta, con aviso;
 *   - zona y comuna de esa zona: queda la comuna (es más precisa) y la zona se conserva, el resultado es el mismo;
 *   - zona y comuna que no es de la zona ("Maipú" + "oriente"): se descarta la comuna, con aviso.
 * Sin zona, los filtros vuelven tal cual.
 */
function conciliarZona(array $f): array
{
    $avisos = [];
    $texto = trim((string) ($f['zona'] ?? ''));
    unset($f['zona']);
    if ($texto === '') {
        return [$f, $avisos, null];
    }
    if (!zonasDisponibles()) {
        return [$f, $avisos, 'La búsqueda por zona aún no está instalada (falta aplicar la migración 048).'];
    }
    $zona = resolverZona($texto);
    if ($zona === null) {
        $nombres = implode(', ', array_map(static fn (array $z): string => $z['nombre'], catalogoZonas()['zonas']));
        return [$f, $avisos, "No reconozco la zona «{$texto}». Zonas disponibles: {$nombres}."];
    }
    $region = trim((string) ($f['region'] ?? ''));
    $regionNormal = normalizarNombreGeo($region);
    $compatible = $region === '' || in_array($regionNormal, ['rm', 'santiago', 'stgo'], true)
        || str_contains(normalizarNombreGeo($zona['region']), $regionNormal);
    if (!$compatible) {
        $avisos[] = "La zona {$zona['nombre']} es de la {$zona['region']} y se pidió la región «{$region}»: se buscó solo por la región.";
        return [$f, $avisos, null];
    }
    $f['zona'] = $zona['slug'];
    $f['region'] = $zona['region'];
    $comuna = trim((string) ($f['comuna'] ?? ''));
    if ($comuna !== '' && !comunaEnZona($comuna, $zona)) {
        $donde = zonaDeComuna($comuna);
        $avisos[] = "La comuna «{$comuna}» no es de la zona {$zona['nombre']}" . ($donde ? " (es de la zona {$donde['nombre']})" : '') . ': se buscó en toda la zona.';
        unset($f['comuna']);
    }
    return [$f, $avisos, null];
}

/**
 * [condición SQL, parámetros] del filtro por zona sobre el alias l de licitaciones. La comuna del registro debe ser
 * una variante de una comuna de la zona (o de sus subzonas) y la región, la de la zona. La colación utf8mb4_unicode_ci
 * compara sin mayúsculas ni tildes, y las variantes se guardan normalizadas, así que "Estación Central" = "estacion central".
 */
function condicionZona(string $slug): array
{
    $zona = catalogoZonas()['zonas'][$slug] ?? resolverZona($slug);
    if ($zona === null) {
        return ['1 = 0', []];
    }
    $variantes = [];
    foreach (catalogoZonas()['variantes'] as $variante => $comuna) {
        if (in_array($comuna, $zona['comunas'], true)) {
            $variantes[] = $variante;
        }
    }
    if (!$variantes) {
        return ['1 = 0', []];
    }
    return ['(l.region = ? AND l.comuna IN (' . implode(',', array_fill(0, count($variantes), '?')) . '))', array_merge([$zona['region']], $variantes)];
}
