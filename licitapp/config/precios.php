<?php
/**
 * Precios para ganar: a qué precio se gana en el rubro de la cuenta, a partir de las ofertas de las licitaciones
 * (ZIP mensual) y de las cotizaciones de Compra Ágil (ZIP de cotizaciones). El precio se mide como % del monto que
 * el comprador publicó (estimado de la licitación o disponible de la Compra Ágil) para comparar negocios de distinto
 * tamaño. Requiere inteligencia.php.
 *
 * Muestra comparable:
 * - Licitación adjudicada en pesos, con un solo proveedor ganador, estimado de al menos MONTO_MINIMO_REFERENCIA.
 *   "El más barato ganó" solo se mide cuando todos ofertaron la misma cantidad de líneas (si no, los totales no se
 *   comparan).
 * - Compra Ágil del rubro (oportunidades_ca no descartada) con una cotización seleccionada y monto disponible.
 * En ambas se descartan las proporciones fuera de RANGO_PRECIO (precios unitarios, errores de digitación).
 */

const RANGO_PRECIO = [0.3, 1.5];
/** Mínimo de casos para mostrar una mediana por grupo. */
const MIN_CASOS_PRECIO = 10;
/** Grupos por número de oferentes (licitaciones) o de cotizaciones (Compra Ágil): [desde, hasta, rótulo]. */
const TRAMOS_COMPETENCIA = [[1, 1, '1'], [2, 3, '2 a 3'], [4, 6, '4 a 6'], [7, 999, '7 o más']];

/** Casos de licitación: proporción ganador/estimado, oferentes y si ganó la oferta más baja (null si no se puede medir). */
function casosPrecioLicitaciones(int $accountId, array $f): array
{
    [$base, $params] = baseMercado(['account_id' => $accountId] + $f);
    $desde = str_replace('FROM mercado_cuenta m JOIN licitaciones l ON l.id = m.licitacion_id',
        'FROM mercado_cuenta m JOIN licitaciones l ON l.id = m.licitacion_id JOIN ofertas o ON o.licitacion_id = l.id', $base);
    $stmt = getDB()->prepare("SELECT l.id, MAX(l.organismo_codigo) AS organismo_codigo, MAX(l.organismo_nombre) AS organismo, MAX(NULLIF(l.sector, 'NA')) AS sector, MAX(l.monto_estimado) AS estimado,
            COUNT(*) AS ofertas, SUM(o.lineas_ganadas > 0) AS ganadores, MAX(o.lineas_ofertadas) = MIN(o.lineas_ofertadas) AS mismas_lineas,
            MAX(CASE WHEN o.lineas_ganadas > 0 THEN o.total_ofertado_clp END) AS ganador,
            MIN(CASE WHEN o.lineas_ganadas = 0 AND o.rechazada = 0 THEN o.total_ofertado_clp END) AS mejor_perdedora
        $desde AND " . SQL_ADJUDICADA . " AND l.moneda = 'CLP' AND l.monto_estimado >= " . MONTO_MINIMO_REFERENCIA . '
        GROUP BY l.id HAVING ganadores = 1 AND ganador > 0');
    $stmt->execute($params);
    $casos = [];
    foreach ($stmt->fetchAll() as $r) {
        $proporcion = (float) $r['ganador'] / (float) $r['estimado'];
        if ($proporcion < RANGO_PRECIO[0] || $proporcion > RANGO_PRECIO[1]) {
            continue;
        }
        $comparable = (int) $r['ofertas'] >= 2 && (int) $r['mismas_lineas'] === 1 && $r['mejor_perdedora'] !== null && (float) $r['mejor_perdedora'] > 0;
        $casos[] = [
            'proporcion' => $proporcion,
            'competidores' => (int) $r['ofertas'],
            'organismo' => (string) $r['organismo_codigo'],
            'tipo' => tipoComprador($r['organismo'], $r['sector']),
            'mas_barato' => $comparable ? (float) $r['ganador'] <= (float) $r['mejor_perdedora'] : null,
            // Cuánto más cara fue la mejor oferta perdedora que la ganadora (negativo si ganó una más cara).
            'margen' => $comparable ? (float) $r['mejor_perdedora'] / (float) $r['ganador'] - 1 : null,
        ];
    }
    return $casos;
}

/** Casos de Compra Ágil del rubro: proporción ganadora/disponible, cotizaciones y si ganó la más baja. */
function casosPrecioComprasAgiles(int $accountId, array $f): array
{
    $sql = 'SELECT c.id, c.organismo_codigo, c.organismo_nombre, c.monto_clp AS disponible, COUNT(*) AS cotizaciones, SUM(q.seleccionada) AS seleccionadas,
            MAX(CASE WHEN q.seleccionada = 1 THEN q.monto_clp END) AS ganadora, MIN(CASE WHEN q.seleccionada = 0 THEN q.monto_clp END) AS mejor_perdedora
        FROM oportunidades_ca o JOIN compras_agiles c ON c.id = o.compra_agil_id JOIN compra_agil_cotizaciones q ON q.compra_agil_id = c.id AND q.monto_clp > 0
        WHERE o.account_id = ? AND o.descartada = 0 AND c.monto_clp > 0';
    $params = [$accountId];
    if (!empty($f['region'])) {
        require_once __DIR__ . '/geo_chile.php';
        [$condicion, $paramsRegion] = geoCondicionRegion('c.region', $f['region']);
        $sql .= " AND $condicion";
        array_push($params, ...$paramsRegion);
    }
    $stmt = getDB()->prepare($sql . ' GROUP BY c.id HAVING seleccionadas = 1');
    $stmt->execute($params);
    $casos = [];
    foreach ($stmt->fetchAll() as $r) {
        $proporcion = (float) $r['ganadora'] / (float) $r['disponible'];
        $tipo = tipoComprador($r['organismo_nombre']);
        if ($proporcion < RANGO_PRECIO[0] || $proporcion > RANGO_PRECIO[1] || (!empty($f['tipo']) && $tipo !== $f['tipo'])) {
            continue;
        }
        $comparable = $r['mejor_perdedora'] !== null;
        $casos[] = [
            'proporcion' => $proporcion,
            'competidores' => (int) $r['cotizaciones'],
            'organismo' => (string) ($r['organismo_codigo'] ?? ''),
            'tipo' => $tipo,
            'mas_barato' => $comparable ? (float) $r['ganadora'] <= (float) $r['mejor_perdedora'] : null,
            'margen' => $comparable ? (float) $r['mejor_perdedora'] / (float) $r['ganadora'] - 1 : null,
        ];
    }
    return $casos;
}

/** Percentil (0–1) de una lista ya ordenada, por interpolación lineal. */
function percentilOrdenado(array $orden, float $p): ?float
{
    $n = count($orden);
    if (!$n) {
        return null;
    }
    $pos = $p * ($n - 1);
    $piso = (int) floor($pos);
    return $orden[$piso] + ($orden[min($n - 1, $piso + 1)] - $orden[$piso]) * ($pos - $piso);
}

/**
 * Resumen de una muestra de casos: mediana y rango típico (p25–p75) de la proporción, % en que ganó el más barato,
 * margen mediano sobre la mejor perdedora, por tramo de competencia y por tipo de comprador, histograma y la lista
 * ordenada de proporciones (para el simulador).
 */
function resumenPrecios(array $casos): array
{
    $proporciones = array_column($casos, 'proporcion');
    sort($proporciones);
    $medibles = array_values(array_filter($casos, static fn (array $c): bool => $c['mas_barato'] !== null));
    $margenes = array_column($medibles, 'margen');
    sort($margenes);
    $grupo = static function (array $subset) {
        $p = array_column($subset, 'proporcion');
        sort($p);
        $m = array_filter($subset, static fn (array $c): bool => $c['mas_barato'] !== null);
        return [
            'n' => count($subset),
            'mediana' => count($subset) >= MIN_CASOS_PRECIO ? percentilOrdenado($p, 0.5) : null,
            'pct_mas_barato' => count($m) >= MIN_CASOS_PRECIO ? (int) round(100 * count(array_filter($m, static fn (array $c): bool => $c['mas_barato'])) / count($m)) : null,
        ];
    };
    $tramos = [];
    foreach (TRAMOS_COMPETENCIA as [$desde, $hasta, $rotulo]) {
        $tramos[$rotulo] = $grupo(array_filter($casos, static fn (array $c): bool => $c['competidores'] >= $desde && $c['competidores'] <= $hasta));
    }
    $porTipo = [];
    foreach ($casos as $c) {
        $porTipo[$c['tipo']][] = $c;
    }
    $porTipo = array_filter(array_map($grupo, $porTipo), static fn (array $g): bool => $g['mediana'] !== null);
    uasort($porTipo, static fn (array $a, array $b): int => $a['mediana'] <=> $b['mediana']);
    $histograma = [];
    for ($desde = 30; $desde < 150; $desde += 10) {
        $histograma[$desde . '%'] = 0;
    }
    foreach ($proporciones as $p) {
        $desde = min(140, max(30, (int) floor($p * 10) * 10));
        $histograma[$desde . '%']++;
    }
    return [
        'n' => count($casos),
        'p25' => percentilOrdenado($proporciones, 0.25),
        'mediana' => percentilOrdenado($proporciones, 0.5),
        'p75' => percentilOrdenado($proporciones, 0.75),
        'medibles' => count($medibles),
        'pct_mas_barato' => $medibles ? (int) round(100 * count(array_filter($medibles, static fn (array $c): bool => $c['mas_barato'])) / count($medibles)) : null,
        'margen_mediano' => percentilOrdenado($margenes, 0.5),
        'competidores' => $casos ? round(array_sum(array_column($casos, 'competidores')) / count($casos), 1) : null,
        'tramos' => $tramos,
        'por_tipo' => $porTipo,
        'histograma' => $histograma,
        'proporciones' => array_map(static fn (float $p): float => round($p, 4), $proporciones),
    ];
}

function preciosRubro(int $accountId, array $f): array
{
    return [
        'licitaciones' => resumenPrecios(casosPrecioLicitaciones($accountId, $f)),
        'compra_agil' => resumenPrecios(casosPrecioComprasAgiles($accountId, $f)),
    ];
}

/**
 * Precio para ganar de un negocio puntual (fichas de licitación y Compra Ágil, y la API de análisis): rango típico
 * (p25–p75) y mediana del precio ganador, de la base más cercana con al menos MIN_CASOS_PRECIO casos: el mismo
 * comprador, su tipo de comprador o todo el rubro. Con el monto publicado lo traduce a pesos. Null sin casos.
 * $modalidad: licitaciones | compra_agil.
 */
function rangoPrecioPara(int $accountId, string $modalidad, ?string $organismoCodigo, ?string $organismoNombre, ?float $monto, ?string $sector = null): ?array
{
    $casos = $modalidad === 'compra_agil' ? casosPrecioComprasAgiles($accountId, []) : casosPrecioLicitaciones($accountId, []);
    $tipo = $organismoNombre !== null ? tipoComprador($organismoNombre, $sector) : null;
    $delComprador = $organismoCodigo !== null && $organismoCodigo !== ''
        ? array_values(array_filter($casos, static fn (array $c): bool => $c['organismo'] === $organismoCodigo)) : [];
    $bases = [
        ['comprador', 'este comprador', $delComprador],
        ['tipo', $tipo !== null ? TIPOS_COMPRADOR[$tipo] : '', $tipo !== null ? array_values(array_filter($casos, static fn (array $c): bool => $c['tipo'] === $tipo)) : []],
        ['rubro', 'tu rubro', $casos],
    ];
    foreach ($bases as [$base, $rotulo, $muestra]) {
        if (count($muestra) < MIN_CASOS_PRECIO) {
            continue;
        }
        $r = resumenPrecios($muestra);
        $competidores = array_column($delComprador, 'competidores');
        sort($competidores);
        $monto = $monto !== null && $monto > 0 ? $monto : null;
        return [
            'modalidad' => $modalidad,
            'base' => $base,
            'base_rotulo' => $rotulo,
            'casos' => $r['n'],
            'p25' => round($r['p25'], 4),
            'mediana' => round($r['mediana'], 4),
            'p75' => round($r['p75'], 4),
            'pct_mas_barato' => $r['pct_mas_barato'],
            // Competencia típica en este comprador (si hay historia suficiente): orienta cuánto descuento esperar.
            'competidores_tipicos' => count($competidores) >= 3 ? (int) round(percentilOrdenado($competidores, 0.5)) : null,
            'monto_publicado' => $monto,
            'montos' => $monto !== null ? ['p25' => round($monto * $r['p25']), 'mediana' => round($monto * $r['mediana']), 'p75' => round($monto * $r['p75'])] : null,
        ];
    }
    return null;
}

/** "87 %" a partir de una proporción (0,87); guion si no hay dato. */
function pctPrecio(?float $proporcion): string
{
    return $proporcion === null ? '—' : number_format(100 * $proporcion, 0, ',', '.') . ' %';
}

/** Recuadro "Precio para ganar" de las fichas (requiere vistas.php). Vacío si no hay casos suficientes. */
function recuadroPrecioGanar(?array $r): string
{
    if ($r === null) {
        return '';
    }
    $esCa = $r['modalidad'] === 'compra_agil';
    $publicado = $esCa ? 'monto disponible' : 'monto estimado';
    $casos = number_format($r['casos'], 0, ',', '.') . ' ' . ($esCa ? 'Compras Ágiles' : 'licitaciones adjudicadas');
    $de = $r['base'] === 'comprador' ? 'de este comprador' : ($r['base'] === 'tipo' ? 'de ' . mb_strtolower($r['base_rotulo']) : 'de tu rubro');
    $html = '<section class="panel precio-ganar" aria-labelledby="precio-ganar-titulo"><h2 class="seccion-titulo" id="precio-ganar-titulo">' . icono('dinero', 23) . 'Precio para ganar</h2>';
    if ($r['montos'] !== null) {
        $html .= '<p class="precio-ganar-rango"><strong>' . e(montoCorto($r['montos']['p25'])) . ' – ' . e(montoCorto($r['montos']['p75'])) . '</strong></p>'
            . '<p class="ayuda">Rango en que se suele ganar: del ' . pctPrecio($r['p25']) . ' al ' . pctPrecio($r['p75']) . ' del ' . $publicado
            . '. Mediana ' . e(montoCorto($r['montos']['mediana'])) . '.</p>';
    } else {
        $html .= '<p class="precio-ganar-rango"><strong>' . pctPrecio($r['p25']) . ' – ' . pctPrecio($r['p75']) . '</strong></p>'
            . '<p class="ayuda">del ' . $publicado . ', donde se suele ganar (mediana ' . pctPrecio($r['mediana']) . '). Sin monto publicado no se puede pasar a pesos.</p>';
    }
    $datos = ['Según ' . $casos . ' ' . $de . '.'];
    if ($r['competidores_tipicos'] !== null) {
        $datos[] = 'Aquí suelen competir ' . $r['competidores_tipicos'] . ' ' . ($esCa ? ($r['competidores_tipicos'] === 1 ? 'cotización' : 'cotizaciones') : ($r['competidores_tipicos'] === 1 ? 'oferente' : 'oferentes')) . '.';
    }
    if ($r['pct_mas_barato'] !== null) {
        $datos[] = ($esCa ? 'La cotización' : 'La oferta') . ' más barata ganó el ' . $r['pct_mas_barato'] . ' % de las veces' . ($esCa ? '.' : ': la propuesta técnica también pesa.');
    }
    $html .= '<ul class="precio-ganar-datos">' . implode('', array_map(static fn (string $d): string => '<li>' . e($d) . '</li>', $datos)) . '</ul>';
    $html .= '<p class="ayuda precio-ganar-aviso">' . icono('info', 14) . 'Referencia histórica basada en adjudicaciones pasadas; no garantiza la adjudicación. En licitación también pesan la evaluación técnica, la experiencia y los plazos.</p>';
    return $html . '<a class="btn chico texto" href="precios.php">Simular mi oferta' . icono('flecha', 15) . '</a></section>';
}
