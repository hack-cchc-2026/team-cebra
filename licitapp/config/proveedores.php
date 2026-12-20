<?php
/**
 * Proveedores en todo Mercado Público (no solo en el rubro de la cuenta):
 * - resumen precalculado por proveedor (tabla proveedores_mercado, total y por región) para el ranking de Competidores
 *   → "Todo Mercado Público", que sin él recorre 2 millones de ofertas (~5 s);
 * - búsqueda por nombre comercial, razón social o RUT (Buscar y Competidores);
 * - la ficha de un proveedor en todo el mercado, que se calcula solo cuando se pide (botón en la ficha).
 * Requiere inteligencia.php (desdeMercado, MESES_MERCADO).
 */

/** El resumen se recalcula si tiene más de estas horas (los datos de ofertas llegan una vez al día por ZIP). */
const HORAS_RESUMEN_PROVEEDORES = 12;
const ORDENES_PROVEEDORES = ['monto' => 'monto DESC, ganadas DESC', 'ganadas' => 'ganadas DESC, monto DESC', 'ofertas' => 'ofertas DESC, ganadas DESC',
    'tasa' => '(ganadas / NULLIF(ofertas, 0)) DESC, ganadas DESC'];

/**
 * Recalcula proveedores_mercado: se arma en una tabla nueva y se intercambia de una vez, así Competidores nunca ve la
 * tabla vacía ni a medias. Con $forzar = false solo si el resumen tiene más de HORAS_RESUMEN_PROVEEDORES horas.
 * Devuelve las filas escritas o null si no hacía falta.
 */
function resumenProveedoresMercado(bool $forzar = false): ?int
{
    require_once __DIR__ . '/compra_agil_api.php';
    $db = getDB();
    $ultimo = leerEstadoSync('resumen_proveedores');
    if (!$forzar && $ultimo !== null && strtotime($ultimo) > time() - HORAS_RESUMEN_PROVEEDORES * 3600) {
        return null;
    }
    $db->exec('DROP TABLE IF EXISTS proveedores_mercado_nueva');
    $db->exec('CREATE TABLE proveedores_mercado_nueva LIKE proveedores_mercado');
    $desde = $db->quote(desdeMercado());
    $select = 'SELECT %s, o.proveedor_id, COUNT(*), SUM(o.lineas_ganadas > 0), COALESCE(SUM(o.total_adjudicado_clp), 0),
            COUNT(DISTINCT CASE WHEN o.lineas_ganadas > 0 THEN l.organismo_codigo END), MAX(CASE WHEN o.lineas_ganadas > 0 THEN DATE(l.fecha_adjudicacion) END)
        FROM ofertas o JOIN licitaciones l ON l.id = o.licitacion_id WHERE l.fecha_publicacion >= ' . $desde;
    $db->exec('INSERT INTO proveedores_mercado_nueva (region, proveedor_id, ofertas, ganadas, monto, compradores, ultima) '
        . sprintf($select, "''") . ' GROUP BY o.proveedor_id');
    $db->exec('INSERT INTO proveedores_mercado_nueva (region, proveedor_id, ofertas, ganadas, monto, compradores, ultima) '
        . sprintf($select, 'l.region') . " AND l.region IS NOT NULL AND l.region <> '' GROUP BY l.region, o.proveedor_id");
    $filas = (int) $db->query('SELECT COUNT(*) FROM proveedores_mercado_nueva')->fetchColumn();
    $db->exec('RENAME TABLE proveedores_mercado TO proveedores_mercado_vieja, proveedores_mercado_nueva TO proveedores_mercado');
    $db->exec('DROP TABLE proveedores_mercado_vieja');
    guardarEstadoSync('resumen_proveedores', date('Y-m-d H:i:s'));
    return $filas;
}

/** Fecha del último resumen (para mostrar la frescura), o null si nunca se calculó. */
function fechaResumenProveedores(): ?string
{
    require_once __DIR__ . '/compra_agil_api.php';
    return leerEstadoSync('resumen_proveedores');
}

/** Condición SQL de búsqueda de proveedor por nombre comercial, razón social o RUT (con o sin puntos y guion). */
function condicionBuscarProveedor(string $q, array &$params, string $alias = 'p'): string
{
    $rut = strtoupper(preg_replace('/[^0-9kK]/', '', $q));
    $like = '%' . $q . '%';
    array_push($params, $like, $like);
    $sql = "($alias.nombre LIKE ? OR $alias.razon_social LIKE ?";
    if (strlen($rut) >= 6 && ctype_digit(substr($rut, 0, -1))) {
        $sql .= " OR REPLACE($alias.rut, '-', '') LIKE ?";
        $params[] = $rut . '%';
    }
    return $sql . ')';
}

/**
 * Ranking de proveedores en todo Mercado Público desde el resumen precalculado. Filtros: q (nombre o RUT), region
 * (valor guardado), orden (ORDENES_PROVEEDORES). Devuelve filas con el mismo formato de competidoresRubro().
 */
function competidoresMercado(array $f, int $limite, int $offset): array
{
    $params = [$f['region'] ?? ''];
    $where = 'pm.region = ?';
    if (($f['q'] ?? '') !== '') {
        $where .= ' AND ' . condicionBuscarProveedor($f['q'], $params);
    }
    $orden = ORDENES_PROVEEDORES[$f['orden'] ?? ''] ?? ORDENES_PROVEEDORES['monto'];
    if (($f['orden'] ?? '') === 'tasa') {
        $where .= ' AND pm.ofertas >= 3';
    }
    $desde = "FROM proveedores_mercado pm JOIN proveedores p ON p.id = pm.proveedor_id WHERE $where";
    $stmt = getDB()->prepare("SELECT p.id, p.rut, p.nombre AS nombre_comercial, p.razon_social, pm.ofertas, pm.ganadas, pm.monto, pm.compradores, pm.ultima
        $desde ORDER BY " . preg_replace('/\b(monto|ganadas|ofertas)\b/', 'pm.$1', $orden) . ', p.id LIMIT ' . max(1, $limite) . ' OFFSET ' . max(0, $offset));
    $stmt->execute($params);
    $total = getDB()->prepare("SELECT COUNT(*) $desde");
    $total->execute($params);
    return ['filas' => array_map('filaProveedor', $stmt->fetchAll()), 'total' => (int) $total->fetchColumn()];
}

/** Fila de proveedor con tipos, tasa y nombres (comercial y razón social). */
function filaProveedor(array $r): array
{
    [$nombre, $razon] = nombresProveedor($r['nombre_comercial'] ?? $r['nombre'] ?? null, $r['razon_social'] ?? null);
    $ofertas = (int) $r['ofertas'];
    $ganadas = (int) $r['ganadas'];
    return ['id' => (int) $r['id'], 'rut' => $r['rut'], 'nombre' => $nombre, 'razon_social' => $razon, 'ofertas' => $ofertas, 'ganadas' => $ganadas,
        'monto' => (float) $r['monto'], 'compradores' => (int) $r['compradores'], 'ultima' => $r['ultima'],
        'tasa' => $ofertas ? (int) round(100 * $ganadas / $ofertas) : 0];
}

/** Regiones presentes en el resumen (para el filtro de "Todo Mercado Público"). */
function regionesProveedoresMercado(): array
{
    // Solo regiones del catálogo oficial (el resumen trae también "Extranjero").
    require_once __DIR__ . '/geo_chile.php';
    return geoRegionesOficiales(getDB()->query("SELECT DISTINCT region FROM proveedores_mercado WHERE region <> '' ORDER BY region")->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Proveedores cuyo nombre o RUT calza con una búsqueda, de más a menos activos en el mercado (para sugerirlos en
 * Buscar). Solo con 3 caracteres o más.
 */
function sugerirProveedores(string $q, int $limite = 3): array
{
    $q = trim($q);
    if (mb_strlen($q) < 3) {
        return [];
    }
    $params = [];
    $donde = condicionBuscarProveedor($q, $params);
    // Primero los nombres que empiezan con lo buscado ("entel" → Entel Chile antes que Comercial Centella).
    $stmt = getDB()->prepare("SELECT p.id, p.rut, p.nombre AS nombre_comercial, p.razon_social, COALESCE(pm.ofertas, 0) AS ofertas, COALESCE(pm.ganadas, 0) AS ganadas,
            COALESCE(pm.monto, 0) AS monto, COALESCE(pm.compradores, 0) AS compradores, pm.ultima
        FROM proveedores p LEFT JOIN proveedores_mercado pm ON pm.proveedor_id = p.id AND pm.region = ''
        WHERE $donde ORDER BY (p.nombre LIKE ? OR p.razon_social LIKE ?) DESC, ofertas DESC, p.id LIMIT " . max(1, $limite));
    $stmt->execute([...$params, $q . '%', $q . '%']);
    return array_values(array_filter(array_map('filaProveedor', $stmt->fetchAll()), static fn (array $p): bool => $p['ofertas'] > 0));
}

function proveedorPorId(int $id): ?array
{
    $stmt = getDB()->prepare('SELECT * FROM proveedores WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/**
 * Actividad de un proveedor en todo Mercado Público (36 meses), para la ficha cuando se pide "Ver en todo el
 * mercado": totales, compradores donde más gana, regiones y sus participaciones más recientes. Usa el índice por
 * proveedor de ofertas, así que se calcula en vivo.
 */
function proveedorEnMercado(int $proveedorId, string $orden = 'recientes'): array
{
    $db = getDB();
    $desde = desdeMercado();
    $total = $db->prepare('SELECT COUNT(*) AS ofertas, SUM(o.lineas_ganadas > 0) AS ganadas, COALESCE(SUM(o.total_adjudicado_clp), 0) AS monto,
            COUNT(DISTINCT CASE WHEN o.lineas_ganadas > 0 THEN l.organismo_codigo END) AS compradores
        FROM ofertas o JOIN licitaciones l ON l.id = o.licitacion_id WHERE o.proveedor_id = ? AND l.fecha_publicacion >= ?');
    $total->execute([$proveedorId, $desde]);
    $t = $total->fetch();

    $compradores = $db->prepare('SELECT l.organismo_codigo AS codigo, MAX(l.organismo_nombre) AS nombre, COUNT(*) AS ofertas,
            SUM(o.lineas_ganadas > 0) AS ganadas, COALESCE(SUM(o.total_adjudicado_clp), 0) AS monto
        FROM ofertas o JOIN licitaciones l ON l.id = o.licitacion_id WHERE o.proveedor_id = ? AND l.fecha_publicacion >= ?
        GROUP BY l.organismo_codigo ORDER BY ganadas DESC, monto DESC LIMIT 10');
    $compradores->execute([$proveedorId, $desde]);

    $regiones = $db->prepare("SELECT l.region, COUNT(*) AS ofertas, SUM(o.lineas_ganadas > 0) AS ganadas, COALESCE(SUM(o.total_adjudicado_clp), 0) AS monto
        FROM ofertas o JOIN licitaciones l ON l.id = o.licitacion_id WHERE o.proveedor_id = ? AND l.fecha_publicacion >= ? AND l.region IS NOT NULL
        GROUP BY l.region ORDER BY monto DESC, ganadas DESC LIMIT 6");
    $regiones->execute([$proveedorId, $desde]);

    // Primero los 15 ids (orden sobre las ofertas del proveedor) y después el detalle con el monto del ganador.
    $ordenSql = match ($orden) {
        'monto' => 'o.total_ofertado_clp DESC, l.fecha_publicacion DESC, l.id DESC',
        'ganadas' => '(o.lineas_ganadas > 0) DESC, l.fecha_publicacion DESC, l.id DESC',
        default => 'l.fecha_publicacion DESC, l.id DESC',
    };
    $ids = $db->prepare("SELECT l.id FROM ofertas o JOIN licitaciones l ON l.id = o.licitacion_id WHERE o.proveedor_id = ? AND l.fecha_publicacion >= ?
        ORDER BY $ordenSql LIMIT 15");
    $ids->execute([$proveedorId, $desde]);
    $ids = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN));
    $participaciones = [];
    if ($ids) {
        $stmt = $db->prepare('SELECT l.id, l.codigo_externo, l.nombre, l.organismo_codigo, l.organismo_nombre, l.fecha_publicacion,
                l.numero_oferentes, o.total_ofertado_clp, o.total_adjudicado_clp, o.lineas_ganadas > 0 AS gano,
                (SELECT MAX(o2.total_adjudicado_clp) FROM ofertas o2 WHERE o2.licitacion_id = l.id AND o2.lineas_ganadas > 0) AS monto_ganador
            FROM licitaciones l JOIN ofertas o ON o.licitacion_id = l.id AND o.proveedor_id = ? WHERE l.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$proveedorId, ...$ids]);
        $porId = array_column($stmt->fetchAll(), null, 'id');
        $participaciones = array_values(array_filter(array_map(static fn (int $id): ?array => $porId[$id] ?? null, $ids)));
    }
    $ofertas = (int) $t['ofertas'];
    return [
        'ofertas' => $ofertas, 'ganadas' => (int) $t['ganadas'], 'monto' => (float) $t['monto'], 'compradores_n' => (int) $t['compradores'],
        'tasa' => $ofertas ? (int) round(100 * (int) $t['ganadas'] / $ofertas) : 0,
        'compradores' => array_map(static fn (array $x): array => ['ofertas' => (int) $x['ofertas'], 'ganadas' => (int) $x['ganadas'], 'monto' => (float) $x['monto']] + $x,
            $compradores->fetchAll()),
        'regiones' => array_map(static fn (array $x): array => ['ofertas' => (int) $x['ofertas'], 'ganadas' => (int) $x['ganadas'], 'monto' => (float) $x['monto']] + $x,
            $regiones->fetchAll()),
        'participaciones' => $participaciones,
    ];
}
