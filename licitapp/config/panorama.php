<?php
/**
 * Análisis del mercado de la cuenta sobre su rubro (licitaciones de mercado_cuenta en la ventana de MESES_MERCADO):
 * - Panorama: cuánto vale el rubro, hacia dónde va, quién se lo lleva, dónde está el dinero y cuándo se compra.
 * - Dónde competir: compradores con poca competencia, licitaciones desiertas que pueden volver y contratos de la
 *   competencia que vencen en tus cuentas objetivo.
 * Requiere inteligencia.php (y cuentas.php para las cuentas objetivo).
 */

// Poca competencia (MIN_LICITACIONES_POCA_COMPETENCIA y compañía) se define en inteligencia.php: la usa también Compradores.
/** Un proveedor es dominante en un comprador si se lleva al menos este % de lo adjudicado del rubro. */
const PCT_PROVEEDOR_DOMINANTE = 50;
/** Una desierta "volvió a publicarse" si el mismo comprador publicó después algo con nombre parecido (Jaccard). */
const SIMILITUD_REPUBLICADA = 0.4;
const MESES_REPUBLICADA = 8;

/** Adjudicación con fecha válida (hay unas pocas con fechas futuras por errores de origen). */
const SQL_ADJUDICADA_VALIDA = SQL_ADJUDICADA . ' AND l.fecha_adjudicacion IS NOT NULL AND l.fecha_adjudicacion <= NOW()';

function panoramaRubro(int $accountId, array $f): array
{
    $db = getDB();
    [$base, $params] = baseMercado(['account_id' => $accountId] + $f);

    // Últimos 12 meses frente a los 12 anteriores: monto por fecha de adjudicación, licitaciones por publicación.
    $tendencia = $db->prepare('SELECT
            COALESCE(SUM(CASE WHEN ' . SQL_ADJUDICADA_VALIDA . ' AND l.fecha_adjudicacion >= NOW() - INTERVAL 12 MONTH THEN l.monto_adjudicado_clp END), 0) AS monto_12,
            COALESCE(SUM(CASE WHEN ' . SQL_ADJUDICADA_VALIDA . ' AND l.fecha_adjudicacion < NOW() - INTERVAL 12 MONTH
                AND l.fecha_adjudicacion >= NOW() - INTERVAL 24 MONTH THEN l.monto_adjudicado_clp END), 0) AS monto_previo,
            SUM(l.fecha_publicacion >= NOW() - INTERVAL 12 MONTH) AS lic_12,
            SUM(l.fecha_publicacion < NOW() - INTERVAL 12 MONTH AND l.fecha_publicacion >= NOW() - INTERVAL 24 MONTH) AS lic_previo,
            AVG(NULLIF(l.numero_oferentes, 0)) AS oferentes, COUNT(DISTINCT l.organismo_codigo) AS compradores ' . $base);
    $tendencia->execute($params);
    $t = $tendencia->fetch();

    $porAnio = $db->prepare('SELECT YEAR(l.fecha_adjudicacion) AS anio, COUNT(*) AS n, COALESCE(SUM(l.monto_adjudicado_clp), 0) AS monto '
        . $base . ' AND ' . SQL_ADJUDICADA_VALIDA . ' GROUP BY anio ORDER BY anio');
    $porAnio->execute($params);

    $porMes = $db->prepare('SELECT MONTH(l.fecha_publicacion) AS mes, COUNT(*) AS n ' . $base . ' GROUP BY mes');
    $porMes->execute($params);
    $meses = array_fill(1, 12, 0);
    foreach ($porMes->fetchAll() as $m) {
        $meses[(int) $m['mes']] = (int) $m['n'];
    }

    $porRegion = $db->prepare('SELECT l.region, COUNT(*) AS n, COALESCE(SUM(CASE WHEN ' . SQL_ADJUDICADA . ' THEN l.monto_adjudicado_clp END), 0) AS monto '
        . $base . ' AND l.region IS NOT NULL GROUP BY l.region ORDER BY monto DESC');
    $porRegion->execute($params);

    // El tipo de comprador se deduce del nombre (en PHP): se agrupa por organismo y se suma por tipo.
    $porOrganismo = $db->prepare("SELECT l.organismo_codigo, MAX(l.organismo_nombre) AS nombre, MAX(NULLIF(l.sector, 'NA')) AS sector, COUNT(*) AS n,
            COALESCE(SUM(CASE WHEN " . SQL_ADJUDICADA . ' THEN l.monto_adjudicado_clp END), 0) AS monto '
        . $base . ' AND l.organismo_codigo IS NOT NULL GROUP BY l.organismo_codigo');
    $porOrganismo->execute($params);
    $porTipo = [];
    foreach ($porOrganismo->fetchAll() as $o) {
        $tipo = tipoComprador($o['nombre'], $o['sector']);
        $porTipo[$tipo] ??= ['tipo' => $tipo, 'n' => 0, 'monto' => 0.0, 'compradores' => 0];
        $porTipo[$tipo]['n'] += (int) $o['n'];
        $porTipo[$tipo]['monto'] += (float) $o['monto'];
        $porTipo[$tipo]['compradores']++;
    }
    usort($porTipo, static fn (array $a, array $b): int => $b['monto'] <=> $a['monto']);

    return [
        'monto_12' => (float) $t['monto_12'],
        'monto_previo' => (float) $t['monto_previo'],
        'variacion' => (float) $t['monto_previo'] > 0 ? (int) round(100 * ((float) $t['monto_12'] / (float) $t['monto_previo'] - 1)) : null,
        'lic_12' => (int) $t['lic_12'],
        'lic_previo' => (int) $t['lic_previo'],
        'oferentes' => $t['oferentes'] !== null ? round((float) $t['oferentes'], 1) : null,
        'compradores' => (int) $t['compradores'],
        'por_anio' => $porAnio->fetchAll(),
        'por_mes' => $meses,
        'por_region' => $porRegion->fetchAll(),
        'por_tipo' => $porTipo,
        'cuota' => cuotaMercado($accountId, $f),
    ];
}

/**
 * Quién se lleva el rubro: los 10 proveedores con más monto adjudicado, su porcentaje del total, cuánto concentran
 * entre todos y la posición de la empresa (si el perfil tiene su RUT).
 */
function cuotaMercado(int $accountId, array $f): array
{
    $db = getDB();
    [$base, $params] = baseMercado(['account_id' => $accountId] + $f);
    // Las ofertas ganadoras (y los proveedores, para el ranking) se unen antes del WHERE de baseMercado.
    $unir = static fn (string $joins): string => str_replace('FROM mercado_cuenta m JOIN licitaciones l ON l.id = m.licitacion_id',
        'FROM mercado_cuenta m JOIN licitaciones l ON l.id = m.licitacion_id ' . $joins, $base);
    $desde = $unir('JOIN ofertas o ON o.licitacion_id = l.id AND o.lineas_ganadas > 0');
    $total = $db->prepare("SELECT COALESCE(SUM(o.total_adjudicado_clp), 0), COUNT(DISTINCT o.proveedor_id) $desde");
    $total->execute($params);
    [$monto, $ganadores] = $total->fetch(PDO::FETCH_NUM);
    $monto = (float) $monto;

    $stmt = $db->prepare('SELECT o.proveedor_id AS id, MAX(COALESCE(p.nombre, p.razon_social)) AS nombre, COUNT(*) AS ganadas,
            COALESCE(SUM(o.total_adjudicado_clp), 0) AS monto, COUNT(DISTINCT l.organismo_codigo) AS compradores '
        . $unir('JOIN ofertas o ON o.licitacion_id = l.id AND o.lineas_ganadas > 0 JOIN proveedores p ON p.id = o.proveedor_id')
        . ' GROUP BY o.proveedor_id ORDER BY monto DESC, ganadas DESC LIMIT 10');
    $stmt->execute($params);
    $filas = array_map(static fn (array $r): array => [
        'id' => (int) $r['id'], 'nombre' => $r['nombre'], 'ganadas' => (int) $r['ganadas'], 'monto' => (float) $r['monto'],
        'compradores' => (int) $r['compradores'], 'pct' => $monto > 0 ? 100 * (float) $r['monto'] / $monto : 0.0,
    ], $stmt->fetchAll());

    $tu = null;
    $empresa = proveedorDeCuenta($accountId);
    if ($empresa !== null) {
        $tu = ['nombre' => $empresa['nombre'], 'monto' => 0.0, 'ganadas' => 0, 'posicion' => null, 'pct' => 0.0];
        if ($empresa['id'] !== null) {
            $propio = $db->prepare("SELECT COALESCE(SUM(o.total_adjudicado_clp), 0), COUNT(*) $desde AND o.proveedor_id = ?");
            $propio->execute([...$params, $empresa['id']]);
            [$m, $g] = $propio->fetch(PDO::FETCH_NUM);
            $tu['monto'] = (float) $m;
            $tu['ganadas'] = (int) $g;
            $tu['pct'] = $monto > 0 ? 100 * $tu['monto'] / $monto : 0.0;
            if ($tu['monto'] > 0) {
                $sobre = $db->prepare("SELECT COUNT(*) FROM (SELECT o.proveedor_id $desde GROUP BY o.proveedor_id HAVING SUM(o.total_adjudicado_clp) > ?) t");
                $sobre->execute([...$params, $tu['monto']]);
                $tu['posicion'] = (int) $sobre->fetchColumn() + 1;
            }
        }
        $tu['id'] = $empresa['id'];
    }
    return [
        'monto' => $monto,
        'ganadores' => (int) $ganadores,
        'top' => $filas,
        'concentracion' => (int) round(array_sum(array_column($filas, 'pct'))),
        'tu' => $tu,
    ];
}

/* ------------------------------------------------------------------ dónde competir */

/** Resumen de "Dónde competir": licitaciones con un solo oferente y desiertas o revocadas en el último año. */
function resumenCompetencia(int $accountId, array $f): array
{
    [$base, $params] = baseMercado(['account_id' => $accountId] + $f);
    $stmt = getDB()->prepare('SELECT SUM(l.numero_oferentes > 0) AS con_oferentes, SUM(l.numero_oferentes = 1) AS un_oferente,
            SUM(' . SQL_DESIERTA_REVOCADA . ' AND l.fecha_publicacion >= NOW() - INTERVAL 12 MONTH) AS desiertas_12 ' . $base);
    $stmt->execute($params);
    $r = array_map('intval', $stmt->fetch());
    $r['pct_un_oferente'] = $r['con_oferentes'] ? (int) round(100 * $r['un_oferente'] / $r['con_oferentes']) : null;
    return $r;
}

/**
 * Compradores del rubro donde se compite poco (promedio de oferentes bajo o muchas licitaciones con un solo oferente),
 * por gasto. Cada uno con su proveedor dominante, si hay uno que se lleve la mitad o más de lo adjudicado.
 */
function compradoresPocaCompetencia(int $accountId, array $f, int $limite = 15): array
{
    $db = getDB();
    [$base, $params] = baseMercado(['account_id' => $accountId] + $f);
    $stmt = $db->prepare("SELECT l.organismo_codigo AS codigo, MAX(l.organismo_nombre) AS nombre, MAX(NULLIF(l.sector, 'NA')) AS sector,
            SUM(l.numero_oferentes > 0) AS con_oferentes, SUM(l.numero_oferentes = 1) AS un_oferente, AVG(NULLIF(l.numero_oferentes, 0)) AS oferentes,
            COALESCE(SUM(CASE WHEN " . SQL_ADJUDICADA . " THEN l.monto_adjudicado_clp END), 0) AS monto, SUM(" . SQL_ACTIVA . ") AS abiertas
        $base AND l.organismo_codigo IS NOT NULL GROUP BY l.organismo_codigo
        HAVING con_oferentes >= ? AND (oferentes <= ? OR 100 * un_oferente / con_oferentes >= ?)
        ORDER BY monto DESC LIMIT " . max(1, $limite));
    $stmt->execute([...$params, MIN_LICITACIONES_POCA_COMPETENCIA, MAX_OFERENTES_POCA_COMPETENCIA, PCT_UN_OFERENTE_POCA_COMPETENCIA]);
    $filas = $stmt->fetchAll();
    $total = $db->prepare("SELECT COUNT(*) FROM (SELECT SUM(l.numero_oferentes > 0) AS con_oferentes, SUM(l.numero_oferentes = 1) AS un_oferente,
            AVG(NULLIF(l.numero_oferentes, 0)) AS oferentes $base AND l.organismo_codigo IS NOT NULL GROUP BY l.organismo_codigo
        HAVING con_oferentes >= ? AND (oferentes <= ? OR 100 * un_oferente / con_oferentes >= ?)) t");
    $total->execute([...$params, MIN_LICITACIONES_POCA_COMPETENCIA, MAX_OFERENTES_POCA_COMPETENCIA, PCT_UN_OFERENTE_POCA_COMPETENCIA]);

    $dominantes = [];
    if ($filas) {
        $codigos = array_column($filas, 'codigo');
        $prov = $db->prepare('SELECT l.organismo_codigo AS codigo, o.proveedor_id AS id, MAX(COALESCE(p.nombre, p.razon_social)) AS nombre,
                SUM(o.total_adjudicado_clp) AS monto
            FROM mercado_cuenta m JOIN licitaciones l ON l.id = m.licitacion_id JOIN ofertas o ON o.licitacion_id = l.id AND o.lineas_ganadas > 0
            JOIN proveedores p ON p.id = o.proveedor_id
            WHERE m.account_id = ? AND l.fecha_publicacion >= ? AND l.organismo_codigo IN (' . implode(',', array_fill(0, count($codigos), '?')) . ')
            GROUP BY l.organismo_codigo, o.proveedor_id');
        $prov->execute([$accountId, desdeMercado(), ...$codigos]);
        $porComprador = [];
        foreach ($prov->fetchAll() as $p) {
            $porComprador[$p['codigo']][] = $p;
        }
        foreach ($porComprador as $codigo => $lista) {
            $suma = array_sum(array_map(static fn (array $p): float => (float) $p['monto'], $lista));
            usort($lista, static fn (array $a, array $b): int => (float) $b['monto'] <=> (float) $a['monto']);
            $pct = $suma > 0 ? (int) round(100 * (float) $lista[0]['monto'] / $suma) : 0;
            if ($pct >= PCT_PROVEEDOR_DOMINANTE) {
                $dominantes[$codigo] = ['id' => (int) $lista[0]['id'], 'nombre' => $lista[0]['nombre'], 'pct' => $pct];
            }
        }
    }
    return [
        'total' => (int) $total->fetchColumn(),
        'filas' => array_map(static function (array $c) use ($dominantes): array {
            $con = (int) $c['con_oferentes'];
            return [
                'codigo' => $c['codigo'], 'nombre' => $c['nombre'], 'tipo' => tipoComprador($c['nombre'], $c['sector']),
                'licitaciones' => $con, 'un_oferente' => (int) $c['un_oferente'],
                'pct_un_oferente' => $con ? (int) round(100 * (int) $c['un_oferente'] / $con) : 0,
                'oferentes' => $c['oferentes'] !== null ? round((float) $c['oferentes'], 1) : null,
                'monto' => (float) $c['monto'], 'abiertas' => (int) $c['abiertas'],
                'dominante' => $dominantes[$c['codigo']] ?? null,
            ];
        }, $filas),
    ];
}

/**
 * Licitaciones del rubro que quedaron desiertas o revocadas en los últimos 12 meses: la necesidad sigue y suele volver
 * a publicarse. Para cada una se busca una publicación posterior del mismo comprador con nombre parecido.
 */
function desiertasRecientes(int $accountId, array $f, int $limite = 12): array
{
    $db = getDB();
    [$base, $params] = baseMercado(['account_id' => $accountId] + $f);
    $stmt = $db->prepare('SELECT l.id, l.codigo_externo, l.nombre, l.estado, l.organismo_codigo, l.organismo_nombre, l.region, l.fecha_publicacion,
            l.numero_oferentes, CASE WHEN l.moneda = \'CLP\' AND l.monto_estimado >= ' . MONTO_MINIMO_REFERENCIA . ' THEN l.monto_estimado END AS monto_estimado '
        . $base . ' AND ' . SQL_DESIERTA_REVOCADA . ' AND l.fecha_publicacion >= NOW() - INTERVAL 12 MONTH ORDER BY l.fecha_publicacion DESC');
    $stmt->execute($params);
    $desiertas = $stmt->fetchAll();
    if (!$desiertas) {
        return ['filas' => [], 'total' => 0, 'pendientes' => 0];
    }
    // Candidatas a republicación: lo publicado por los mismos compradores después de la más antigua de la lista.
    $codigos = array_values(array_unique(array_filter(array_column($desiertas, 'organismo_codigo'))));
    $posteriores = [];
    if ($codigos) {
        $cand = $db->prepare('SELECT l.organismo_codigo, l.codigo_externo, l.nombre, l.fecha_publicacion, ' . SQL_ACTIVA . ' AS activa
            FROM licitaciones l WHERE l.origen = \'chilecompra\' AND l.organismo_codigo IN (' . implode(',', array_fill(0, count($codigos), '?')) . ') AND l.fecha_publicacion > ?');
        $cand->execute([...$codigos, min(array_column($desiertas, 'fecha_publicacion'))]);
        foreach ($cand->fetchAll() as $c) {
            $c['palabras'] = palabrasNombre($c['nombre']);
            $posteriores[$c['organismo_codigo']][] = $c;
        }
    }
    $filas = [];
    foreach ($desiertas as $d) {
        $palabras = palabrasNombre($d['nombre']);
        $mejor = null;
        $mejorSimilitud = 0.0;
        $limiteFecha = date('Y-m-d H:i:s', strtotime($d['fecha_publicacion'] . ' +' . MESES_REPUBLICADA . ' months'));
        foreach ($posteriores[$d['organismo_codigo']] ?? [] as $c) {
            if ($c['fecha_publicacion'] <= $d['fecha_publicacion'] || $c['fecha_publicacion'] > $limiteFecha || $c['codigo_externo'] === $d['codigo_externo'] || !$palabras) {
                continue;
            }
            $comunes = count(array_intersect($palabras, $c['palabras']));
            $similitud = $comunes / max(1, count(array_unique([...$palabras, ...$c['palabras']])));
            if ($similitud >= SIMILITUD_REPUBLICADA && $similitud > $mejorSimilitud) {
                $mejor = $c;
                $mejorSimilitud = $similitud;
            }
        }
        $d['republicada'] = $mejor !== null ? ['codigo' => $mejor['codigo_externo'], 'fecha' => $mejor['fecha_publicacion'], 'activa' => (bool) $mejor['activa']] : null;
        $filas[] = $d;
    }
    // Primero las que aún no vuelven (la oportunidad de anticiparse), después las republicadas abiertas.
    usort($filas, static fn (array $a, array $b): int => [$a['republicada'] !== null, !($a['republicada']['activa'] ?? false), $b['fecha_publicacion']]
        <=> [$b['republicada'] !== null, !($b['republicada']['activa'] ?? false), $a['fecha_publicacion']]);
    return [
        'filas' => array_slice($filas, 0, $limite),
        'total' => count($filas),
        'pendientes' => count(array_filter($filas, static fn (array $d): bool => $d['republicada'] === null)),
    ];
}

/**
 * Contratos para arrebatar: contratos del rubro que vencen en los próximos 18 meses en tus cuentas objetivo y que ganó
 * otro proveedor. Se marca si lo ganó sin competencia (un solo oferente).
 */
function contratosParaArrebatar(int $accountId, int $limite = 12): array
{
    $organismos = array_keys(nivelesPorOrganismo($accountId));
    if (!$organismos) {
        return ['filas' => [], 'total' => 0, 'cuentas' => 0];
    }
    $tu = proveedorDeCuenta($accountId);
    $filas = [];
    foreach ($organismos as $codigo) {
        foreach (contratosPorVencer($accountId, ['organismo' => (string) $codigo, 'meses' => 18], 50, 0)['filas'] as $c) {
            if ($c['ganador_id'] !== null && $tu !== null && (int) $c['ganador_id'] === $tu['id']) {
                continue;
            }
            $filas[] = $c;
        }
    }
    usort($filas, static fn (array $a, array $b): int => strcmp((string) $a['fin'], (string) $b['fin']));
    return ['filas' => array_slice($filas, 0, $limite), 'total' => count($filas), 'cuentas' => count($organismos)];
}

/* ------------------------------------------------------------------ filtros y piezas de las páginas */

/** Filtros de las páginas de análisis (región y tipo de comprador), validados contra el mercado de la cuenta. */
function filtrosAnalisis(array $opciones): array
{
    $texto = static fn (string $k): string => is_string($_GET[$k] ?? null) ? mb_substr(trim($_GET[$k]), 0, 80) : '';
    return [
        'region' => in_array($texto('region'), $opciones['regiones'], true) ? $texto('region') : '',
        'tipo' => isset($opciones['tipos'][$texto('tipo')]) ? $texto('tipo') : '',
    ];
}

/**
 * Tarjeta "Filtros" con región y tipo de comprador; se envía sola al cambiar. $ocultos: parámetros que se conservan
 * al filtrar y al limpiar (p. ej. la pestaña de Tu mercado).
 */
function panelFiltrosAnalisis(array $opciones, array $f, array $ocultos = []): string
{
    $conFiltros = $f['region'] !== '' || $f['tipo'] !== '';
    $campos = '';
    foreach ($ocultos as $k => $v) {
        $campos .= '<input type="hidden" name="' . e($k) . '" value="' . e((string) $v) . '">';
    }
    return '<form method="get" data-autoenvio>' . $campos . panelFiltros([
        campoFiltro('region', 'Región', opcionesRegion($opciones['regiones']), $f['region']),
        campoFiltro('tipo', 'Tipo de comprador', opcionesTipoComprador($opciones['tipos']), $f['tipo']),
    ], $conFiltros ? '?' . http_build_query($ocultos) : null, 'Filtrar el análisis') . '<noscript><button class="btn chico" type="submit">Aplicar</button></noscript></form>';
}

/** Lectura de cuánto concentran los 10 proveedores que más ganan en el rubro. */
function lecturaConcentracion(int $pct): string
{
    return match (true) {
        $pct >= 70 => 'Mercado concentrado: pocos proveedores se llevan casi todo.',
        $pct >= 40 => 'Mercado medianamente concentrado.',
        default => 'Mercado fragmentado: hay espacio para proveedores nuevos.',
    };
}

/** Variación porcentual con signo y color: "▲ 12 %" (sube) o "▼ 27 %" (baja). */
function variacionHtml(?int $pct): string
{
    if ($pct === null) {
        return '<span class="tenue">sin datos del año anterior</span>';
    }
    $clase = $pct > 0 ? 'sube' : ($pct < 0 ? 'baja' : '');
    return '<span class="variacion ' . $clase . '">' . ($pct > 0 ? '▲ ' : ($pct < 0 ? '▼ ' : '')) . abs($pct) . ' %</span>';
}
