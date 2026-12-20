<?php
/**
 * Ubicaciones de Chile: catálogo oficial (16 regiones, 56 provincias, 346 comunas con código CUT, en geo_chile_datos.php)
 * y cómo calzarlo con lo que traen los datos.
 *
 * Por qué hace falta: ChileCompra guarda la región y la comuna de la unidad compradora como texto libre y con variantes
 * ("Región del Ñuble", "Región de los Lagos", "Santiago Centro", "Til Til", "Puerto Natales", "Trehuaco"...). Comparar el
 * texto exacto dejaba fuera licitaciones (filtrar por la comuna de Santiago no traía las de "Santiago Centro"). Aquí todo
 * se traduce a un código CUT y, para la consulta SQL, de vuelta a todas las redacciones guardadas que significan lo mismo.
 *
 * Importante sobre "Santiago": es a la vez la comuna de Santiago (CUT 13101, el centro) y el nombre con que se habla de la
 * Región Metropolitana. Como región, "Santiago" / "RM" / "Metropolitana" resuelven a la región 13; como comuna, "Santiago"
 * es solo la comuna 13101 (con su variante "Santiago Centro").
 */

require_once __DIR__ . '/normalizar.php';

/** Catálogo completo (una sola vez por proceso) con índices normalizados para resolver texto. */
function geoCatalogo(): array
{
    static $cat = null;
    if ($cat !== null) {
        return $cat;
    }
    $cat = require __DIR__ . '/geo_chile_datos.php';
    $cat['indice_regiones'] = [];
    $cat['indice_comunas'] = [];
    foreach ($cat['regiones'] as $r) {
        $nombres = array_merge([$r['nombre'], $r['corto']], $r['alias']);
        foreach ($nombres as $n) {
            $base = normalizarNombreLugar($n);
            foreach (['', 'region ', 'region de ', 'region del ', 'region de la ', 'region de los '] as $prefijo) {
                $cat['indice_regiones'][$prefijo . $base] ??= $r['cut'];
            }
        }
    }
    foreach ($cat['comunas'] as $c) {
        foreach (array_merge([$c['nombre']], $c['variantes']) as $n) {
            $cat['indice_comunas'][normalizarNombreLugar($n)] ??= $c['cut'];
        }
    }
    uasort($cat['regiones'], static fn (array $a, array $b): int => $a['orden'] <=> $b['orden']);
    return $cat;
}

/** Texto comparable: minúsculas, sin tildes ni signos (O´Higgins = O'Higgins = o higgins), espacios simples. */
function normalizarNombreLugar(?string $texto): string
{
    return normalizarTexto(str_replace(['´', '`', '’', "'", '.', '-'], [' ', ' ', ' ', ' ', ' ', ' '], (string) $texto));
}

/** Regiones de norte a sur: [cut => fila]. */
function geoRegiones(): array
{
    $out = [];
    foreach (geoCatalogo()['regiones'] as $r) {
        $out[$r['cut']] = $r;
    }
    return $out;
}

function geoRegion(?string $cut): ?array
{
    return $cut === null || $cut === '' ? null : (geoCatalogo()['regiones'][$cut] ?? null);
}

function geoComuna(?string $cut): ?array
{
    return $cut === null || $cut === '' ? null : (geoCatalogo()['comunas'][$cut] ?? null);
}

function geoProvincia(?string $cut): ?array
{
    return $cut === null || $cut === '' ? null : (geoCatalogo()['provincias'][$cut] ?? null);
}

/**
 * Código CUT de la región para cualquier redacción: nombre oficial, el de ChileCompra ("Región del Libertador General
 * Bernardo O´Higgins", "Región de los Lagos"), corto ("Biobío", "Ñuble"), alias ("RM", "Metropolitana", "Santiago",
 * "Aisén", "Bío Bío"), número romano ("VIII", "Región V") o el código ("13"). Null si no se reconoce.
 */
function geoResolverRegion(?string $texto): ?string
{
    static $memo = [];
    $t = trim((string) $texto);
    if ($t === '') {
        return null;
    }
    if (array_key_exists($t, $memo)) {
        return $memo[$t];
    }
    if (count($memo) > 2000) {
        $memo = [];
    }
    return $memo[$t] = geoResolverRegionSinMemo($t);
}

function geoResolverRegionSinMemo(string $t): ?string
{
    $cat = geoCatalogo();
    if (preg_match('/^\d{1,2}$/', $t)) {
        $cut = str_pad($t, 2, '0', STR_PAD_LEFT);
        return isset($cat['regiones'][$cut]) ? $cut : null;
    }
    $n = normalizarNombreLugar($t);
    if (isset($cat['indice_regiones'][$n])) {
        return $cat['indice_regiones'][$n];
    }
    // Números romanos escritos en mayúsculas o con "Región": "Región VIII", "VIII Región".
    if (preg_match('/^(?:region\s+)?([ivx]{1,5})(?:\s+region)?$/', $n, $m)) {
        foreach ($cat['regiones'] as $r) {
            if (strtolower($r['romano']) === $m[1]) {
                return $r['cut'];
            }
        }
    }
    // Redacciones largas o con texto extra: palabra distintiva de cada región ("... del Gral. Carlos Ibáñez del Campo").
    $claves = ['arica' => '15', 'parinacota' => '15', 'tarapaca' => '01', 'antofagasta' => '02', 'atacama' => '03', 'coquimbo' => '04',
        'valparaiso' => '05', 'metropolitana' => '13', 'higgins' => '06', 'maule' => '07', 'nuble' => '16', 'biobio' => '08', 'bio bio' => '08',
        'araucania' => '09', 'los rios' => '14', 'los lagos' => '10', 'aysen' => '11', 'aisen' => '11', 'ibanez del campo' => '11', 'magallanes' => '12'];
    $encontradas = [];
    foreach ($claves as $clave => $cut) {
        if (preg_match('/(^| )' . preg_quote($clave, '/') . '( |$)/', $n)) {
            $encontradas[$cut] = true;
        }
    }
    return count($encontradas) === 1 ? (string) array_key_first($encontradas) : null;
}

/**
 * Código CUT de la comuna para cualquier redacción (sin importar tildes ni mayúsculas): oficial, variantes de ChileCompra
 * ("Santiago Centro", "Til Til", "Puerto Natales", "Marchigue"), con "Comuna de"/"Municipalidad de" delante, o el código.
 * Si se da la región, la comuna debe ser de esa región. Null si no se reconoce.
 */
function geoResolverComuna(?string $texto, ?string $regionCut = null): ?string
{
    $t = trim((string) $texto);
    if ($t === '') {
        return null;
    }
    $cat = geoCatalogo();
    if (preg_match('/^\d{4,5}$/', $t)) {
        $cut = str_pad($t, 5, '0', STR_PAD_LEFT);
        $cut = isset($cat['comunas'][$cut]) ? $cut : null;
    } else {
        $n = normalizarNombreLugar($t);
        $n = preg_replace('/^(?:(?:i|ilustre)\s+)?(?:comuna|municipalidad|muni)\s+(?:de\s+)?/', '', $n);
        $cut = $cat['indice_comunas'][$n] ?? null;
    }
    if ($cut !== null && $regionCut !== null && $regionCut !== '' && $cat['comunas'][$cut]['region'] !== $regionCut) {
        return null;
    }
    return $cut;
}

/** Comunas de una región: [cut => nombre], en orden alfabético. */
function geoComunasDeRegion(string $regionCut): array
{
    $out = [];
    foreach (geoCatalogo()['comunas'] as $c) {
        if ($c['region'] === $regionCut) {
            $out[$c['cut']] = $c['nombre'];
        }
    }
    uasort($out, static fn (string $a, string $b): int => strcmp(normalizarNombreLugar($a), normalizarNombreLugar($b)));
    return $out;
}

/** Comunas de una región agrupadas por provincia: [nombre provincia => [cut => nombre]], provincias por código. */
function geoComunasPorProvincia(string $regionCut): array
{
    $porCodigo = [];
    foreach (geoComunasDeRegion($regionCut) as $cut => $nombre) {
        $porCodigo[substr(str_pad((string) $cut, 5, '0', STR_PAD_LEFT), 0, 3)][$cut] = $nombre;
    }
    ksort($porCodigo, SORT_STRING);
    $out = [];
    foreach ($porCodigo as $provincia => $comunas) {
        $out[geoCatalogo()['provincias'][$provincia]['nombre']] = $comunas;
    }
    return $out;
}

/**
 * Comuna homónima de la región, solo cuando la región lleva el nombre de esa ciudad (Metropolitana de Santiago → Santiago,
 * Valparaíso → Valparaíso, Antofagasta → Antofagasta, Coquimbo → Coquimbo). Es la que se preselecciona al elegir la región.
 */
function geoComunaHomonima(string $regionCut): ?string
{
    return geoRegion($regionCut)['homonima'] ?? null;
}

/** Capital regional (comuna), p. ej. Biobío → Concepción. Se ofrece como sugerencia, no se preselecciona. */
function geoCapitalRegional(string $regionCut): ?string
{
    return geoRegion($regionCut)['capital'] ?? null;
}

/** Nombre corto para listas y etiquetas ("Biobío", "Metropolitana de Santiago"). */
function geoNombreCortoRegion(string $regionCut): string
{
    return geoRegion($regionCut)['corto'] ?? $regionCut;
}

/**
 * Valores distintos de una columna de licitaciones (region o comuna) tal como están guardados. Es un recorrido del índice
 * (17 regiones y ~360 comunas), una vez por proceso; $recargar lo vuelve a leer (tests que insertan después).
 */
function geoValoresGuardados(string $columna, bool $recargar = false): array
{
    static $cache = [];
    if (!in_array($columna, ['region', 'comuna'], true)) {
        throw new InvalidArgumentException('Columna no geográfica');
    }
    if (!isset($cache[$columna]) || $recargar) {
        try {
            $cache[$columna] = getDB()->query("SELECT DISTINCT $columna FROM licitaciones WHERE $columna IS NOT NULL AND $columna <> ''")->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException) {
            $cache[$columna] = [];
        }
    }
    return $cache[$columna];
}

/**
 * Todas las redacciones con que una región puede estar guardada: la oficial y las que hay hoy en la base que resuelven
 * a la misma región ("Región del Ñuble", "Región de los Lagos"...). Se usan con IN: la colación ya ignora mayúsculas y tildes.
 */
function geoVariantesRegion(string $regionCut): array
{
    $r = geoRegion($regionCut);
    if ($r === null) {
        return [];
    }
    $variantes = [$r['nombre']];
    foreach (geoValoresGuardados('region') as $v) {
        if (geoResolverRegion($v) === $regionCut) {
            $variantes[] = $v;
        }
    }
    return geoUnicos($variantes);
}

/** Todas las redacciones con que una comuna puede estar guardada (oficial, variantes conocidas y las de la base). */
function geoVariantesComuna(string $comunaCut): array
{
    $c = geoComuna($comunaCut);
    if ($c === null) {
        return [];
    }
    $variantes = array_merge([$c['nombre']], $c['variantes']);
    foreach (geoValoresGuardados('comuna') as $v) {
        if (geoResolverComuna($v) === $comunaCut) {
            $variantes[] = $v;
        }
    }
    return geoUnicos($variantes);
}

/** Sin repetidos según la comparación de la base (mayúsculas y tildes no cuentan). */
function geoUnicos(array $valores): array
{
    $out = [];
    foreach ($valores as $v) {
        $v = trim((string) $v);
        if ($v !== '') {
            $out[mb_strtolower($v)] ??= $v;
        }
    }
    return array_values($out);
}

/**
 * [condición SQL, parámetros] para filtrar la columna $columna (p. ej. "l.region") por una región en cualquier
 * redacción. Si el texto no es una región conocida se mantiene el comportamiento anterior (parte del nombre).
 */
function geoCondicionRegion(string $columna, string $texto): array
{
    $cut = geoResolverRegion($texto);
    if ($cut === null) {
        return ["$columna LIKE ?", ['%' . $texto . '%']];
    }
    $v = geoVariantesRegion($cut);
    return ["$columna IN (" . implode(',', array_fill(0, count($v), '?')) . ')', $v];
}

/**
 * [condición SQL, parámetros] para filtrar por una o varias comunas (cualquier redacción). La comuna solo cuenta si es
 * coherente con la región de la licitación: ChileCompra a veces guarda la comuna de una oficina central con la región
 * donde se compra (p. ej. región Arica y comuna "Santiago"); esas no son de la comuna de Santiago. Una licitación sin
 * región informada se acepta por su comuna. Una comuna desconocida se busca por su texto exacto (sin tildes ni
 * mayúsculas), como antes. $columnaRegion por defecto es la de la misma tabla ("l.comuna" → "l.region").
 */
function geoCondicionComuna(string $columna, string|array $comunas, ?string $columnaRegion = null): array
{
    $columnaRegion ??= preg_replace('/comuna$/', 'region', $columna);
    $partes = [];
    $params = [];
    $vistas = [];
    foreach ((array) $comunas as $texto) {
        $texto = trim(preg_replace('/\s+/u', ' ', (string) $texto));
        $cut = $texto === '' ? null : geoResolverComuna($texto);
        $clave = $cut ?? mb_strtolower($texto);
        if ($texto === '' || isset($vistas[$clave])) {
            continue;
        }
        $vistas[$clave] = true;
        if ($cut === null) {
            $partes[] = "$columna = ?";
            $params[] = $texto;
            continue;
        }
        $variantes = geoVariantesComuna($cut);
        $regiones = geoVariantesRegion(geoComuna($cut)['region']);
        $partes[] = "($columna IN (" . implode(',', array_fill(0, count($variantes), '?')) . ") AND ($columnaRegion IN ("
            . implode(',', array_fill(0, count($regiones), '?')) . ") OR $columnaRegion IS NULL OR $columnaRegion = ''))";
        array_push($params, ...$variantes, ...$regiones);
    }
    if (!$partes) {
        return ['1 = 1', []];
    }
    return [count($partes) === 1 ? $partes[0] : '(' . implode(' OR ', $partes) . ')', $params];
}

/**
 * Comuna oficial de un registro solo si calza con su región (o la región no viene): "Santiago" en una licitación de
 * Arica es la dirección de una oficina central, no dónde se compra, y se omite. Una comuna desconocida se devuelve
 * tal cual. Null si no hay comuna o no es coherente.
 */
function geoComunaCoherente(?string $comuna, ?string $region): ?string
{
    $comuna = trim((string) $comuna);
    if ($comuna === '') {
        return null;
    }
    $cut = geoResolverComuna($comuna);
    if ($cut === null) {
        return $comuna;
    }
    $regionCut = geoResolverRegion($region);
    return $regionCut === null || geoComuna($cut)['region'] === $regionCut ? geoComuna($cut)['nombre'] : null;
}

/**
 * "Comuna, Región" para mostrar: la región con su nombre corto ("Biobío") o el oficial ($larga), y la comuna solo si es
 * coherente con la región (geoComunaCoherente). Una región que no está en el catálogo ("Extranjero") se muestra tal cual.
 */
function geoUbicacionTexto(?string $comuna, ?string $region, bool $larga = false): string
{
    $cut = geoResolverRegion($region);
    $textoRegion = $cut !== null ? geoRegion($cut)[$larga ? 'nombre' : 'corto'] : trim((string) $region);
    return implode(', ', array_filter([geoComunaCoherente($comuna, $region), $textoRegion], static fn (?string $v): bool => $v !== null && $v !== ''));
}

/**
 * Regiones de una lista de valores guardados que están en el catálogo oficial, una por región (sin "Extranjero" ni
 * dos redacciones de la misma). Conserva el valor guardado, que es el que usan los filtros exactos.
 */
function geoRegionesOficiales(array $valores): array
{
    $out = [];
    foreach ($valores as $v) {
        $cut = geoResolverRegion((string) $v);
        if ($cut !== null) {
            $out[$cut] ??= (string) $v;
        }
    }
    return array_values($out);
}
