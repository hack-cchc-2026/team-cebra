<?php
/**
 * Tablero de seguimiento (pipeline comercial): tarjetas por etapa, avisos según el estado oficial
 * de cada licitación, métricas del pipeline y radar de cierres de los próximos días.
 *
 *   $t = tableroSeguimiento($accountId);
 *   $t['columnas']['preparando']  → tarjetas;  $t['metricas'];  $t['radar'];  $t['usuarios']
 *
 * Los resultados (ganada/perdida) crecen sin límite: el tablero muestra solo los LIMITE_RESULTADOS más
 * recientes de cada uno y las métricas usan los totales ($t['totales']). El resto está en resultados.php.
 */

require_once __DIR__ . '/decisiones.php';

const ETAPAS_TABLERO = ['interesa', 'preparando', 'postulada', 'ganada', 'perdida'];
const ETAPAS_ABIERTAS = ['interesa', 'preparando'];
const DIAS_RADAR = 14;
const LIMITE_RESULTADOS = 8;
const ETAPAS_RESULTADO = ['ganada', 'perdida'];
/** Días en una etapa tras los que la tarjeta se marca "sin avanzar". Interesa y Preparando ya se miden por el cierre. */
const DIAS_ESTANCADA_SEGUIMIENTO = ['postulada' => 60];

/** Último cambio de etapa de cada decisión (h): fecha del resultado y quién movió la tarjeta. */
const SQL_ULTIMO_MOVIMIENTO = "LEFT JOIN decisiones_historial h ON h.id = (SELECT MAX(h2.id) FROM decisiones_historial h2
    WHERE h2.account_id = d.account_id AND h2.licitacion_id = d.licitacion_id AND h2.campo = 'seguimiento')";

/** Usuarios activos del equipo: [id => nombre]. */
function usuariosDeCuenta(int $accountId): array
{
    $stmt = getDB()->prepare('SELECT id, nombre FROM usuarios WHERE account_id = ? AND activo = 1 ORDER BY nombre');
    $stmt->execute([$accountId]);
    return array_map('strval', array_column($stmt->fetchAll(), 'nombre', 'id'));
}

/**
 * Aviso cuando el estado oficial pide una acción: cerró sin postular, ya se adjudicó (registrar
 * el resultado) o quedó desierta/revocada. 'acciones' = [etapa destino => rótulo del botón].
 */
function avisoSeguimiento(string $etapa, bool $activa, int $codigoEstado): ?array
{
    if (in_array($etapa, ETAPAS_ABIERTAS, true) && !$activa) {
        return ['tipo' => 'cerro', 'texto' => 'Cerró y no está marcada como postulada.', 'acciones' => ['postulada' => 'Sí postulamos', 'descartada' => 'Archivar']];
    }
    if ($etapa === 'postulada' && in_array($codigoEstado, ESTADOS_ADJUDICADA, true)) {
        return ['tipo' => 'resultado', 'texto' => 'Ya se adjudicó en Mercado Público. ¿Cómo les fue?', 'acciones' => ['ganada' => 'Ganamos', 'perdida' => 'No ganamos']];
    }
    if ($etapa === 'postulada' && in_array($codigoEstado, ESTADOS_DESIERTA_REVOCADA, true)) {
        return ['tipo' => 'desierta', 'texto' => $codigoEstado === 7 ? 'La licitación quedó desierta.' : 'La licitación fue revocada.', 'acciones' => ['descartada' => 'Archivar']];
    }
    return null;
}

/** Marca de tiempo del cierre: una fecha sin hora (ZIP) cierra al final de ese día. */
function cierreTs(?string $fecha): ?int
{
    if (!$fecha) {
        return null;
    }
    $ts = strtotime($fecha);
    return date('H:i:s', $ts) === '00:00:00' ? strtotime(date('Y-m-d 23:59:59', $ts)) : $ts;
}

function tableroSeguimiento(int $accountId, ?int $ahora = null): array
{
    $ahora ??= time();
    // Lo que está en curso, completo; de cada resultado, solo los más recientes.
    $stmt = getDB()->prepare("SELECT * FROM (SELECT d.seguimiento, d.nota, d.preparacion, d.responsable_id, u.nombre AS responsable,
            h.created_at AS etapa_desde, um.nombre AS movida_por,
            l.codigo_externo, l.nombre, l.organismo_nombre, l.region, l.estado, l.codigo_estado, l.tipo, l.link,
            l.monto_estimado, l.moneda, l.fecha_publicacion, l.fecha_cierre, " . SQL_ACTIVA . " AS activa, o.score,
            ROW_NUMBER() OVER (PARTITION BY d.seguimiento ORDER BY COALESCE(h.created_at, d.updated_at) DESC, d.licitacion_id DESC) AS reciente
        FROM decisiones d JOIN licitaciones l ON l.id = d.licitacion_id
        LEFT JOIN oportunidades o ON o.account_id = d.account_id AND o.licitacion_id = d.licitacion_id
        LEFT JOIN usuarios u ON u.id = d.responsable_id
        " . SQL_ULTIMO_MOVIMIENTO . "
        LEFT JOIN usuarios um ON um.id = h.usuario_id
        WHERE d.account_id = ? AND d.seguimiento IN ('" . implode("','", ETAPAS_TABLERO) . "')) x
        WHERE x.seguimiento NOT IN ('ganada', 'perdida') OR x.reciente <= ?");
    $stmt->execute([$accountId, LIMITE_RESULTADOS]);

    $columnas = array_fill_keys(ETAPAS_TABLERO, []);
    $hoy = strtotime(date('Y-m-d', $ahora));
    foreach ($stmt->fetchAll() as $f) {
        $cierre = cierreTs($f['fecha_cierre']);
        $publicacion = $f['fecha_publicacion'] ? strtotime($f['fecha_publicacion']) : null;
        $activa = (bool) $f['activa'];
        $columnas[$f['seguimiento']][] = [
            'codigo' => $f['codigo_externo'],
            'nombre' => (string) $f['nombre'],
            'organismo' => $f['organismo_nombre'],
            'region' => $f['region'],
            'estado_oficial' => $f['estado'],
            'activa' => $activa,
            'tipo' => $f['tipo'],
            'link' => $f['link'],
            'monto' => montoEnClp($f['monto_estimado'] !== null ? (float) $f['monto_estimado'] : null, $f['moneda']),
            'score' => $f['score'] !== null ? (int) $f['score'] : null,
            'cierre' => $f['fecha_cierre'],
            'cierre_ts' => $cierre,
            // Días calendario (round: un cambio de horario deja días de 23 o 25 h entre medianoches).
            'dias' => $cierre !== null ? (int) round((strtotime(date('Y-m-d', $cierre)) - $hoy) / 86400) : null,
            // Cuánto del plazo para ofertar ya pasó (de la publicación al cierre), en %.
            'ventana' => $cierre !== null && $publicacion !== null && $cierre > $publicacion
                ? max(0, min(100, (int) round(100 * ($ahora - $publicacion) / ($cierre - $publicacion)))) : null,
            'etapa' => $f['seguimiento'],
            'preparacion' => pasosPreparacion($f['preparacion']),
            'responsable_id' => $f['responsable_id'] !== null ? (int) $f['responsable_id'] : null,
            'responsable' => $f['responsable'],
            'nota' => $f['nota'],
            'etapa_desde' => $f['etapa_desde'],
            'movida_por' => $f['movida_por'],
            'aviso' => avisoSeguimiento($f['seguimiento'], $activa, (int) $f['codigo_estado']),
        ];
    }
    // Lo que sigue abierto, por cierre más próximo; lo resuelto, lo último primero.
    foreach ($columnas as $etapa => &$tarjetas) {
        usort($tarjetas, in_array($etapa, ['interesa', 'preparando', 'postulada'], true)
            ? static fn (array $a, array $b): int => [$a['cierre_ts'] === null, $a['cierre_ts']] <=> [$b['cierre_ts'] === null, $b['cierre_ts']]
            : static fn (array $a, array $b): int => strcmp((string) $b['etapa_desde'], (string) $a['etapa_desde']));
    }
    unset($tarjetas);

    $totales = totalesResultados($accountId);
    return ['columnas' => $columnas, 'totales' => $totales, 'metricas' => metricasPipeline($columnas, $totales),
        'radar' => radarCierres($columnas), 'usuarios' => usuariosDeCuenta($accountId)];
}

/** Lo que cuenta como "en juego": abiertas en interesa/preparando y todo lo postulado sin resultado. */
function enJuego(array $t): bool
{
    return (in_array($t['etapa'], ETAPAS_ABIERTAS, true) && $t['activa']) || $t['etapa'] === 'postulada';
}

/** $totales: conteo y monto de ganadas/perdidas en toda la historia (el tablero solo trae las recientes). */
function metricasPipeline(array $columnas, ?array $totales = null): array
{
    $todas = array_merge(...array_values($columnas));
    $suma = static fn (array $lista): float => (float) array_sum(array_filter(array_column($lista, 'monto'), 'is_numeric'));
    $totales ??= array_map(static fn (array $l): array => ['n' => count($l), 'valor' => $suma($l)],
        array_intersect_key($columnas, array_flip(ETAPAS_RESULTADO)));
    $porEtapa = array_map(static fn (array $l): array => ['n' => count($l), 'valor' => $suma($l)], $columnas);
    $porEtapa = array_replace($porEtapa, $totales);
    $enCurso = count($columnas['interesa']) + count($columnas['preparando']) + count($columnas['postulada']);
    $juego = array_filter($todas, 'enJuego');
    $semana = array_filter($todas, static fn (array $t): bool => in_array($t['etapa'], ETAPAS_ABIERTAS, true) && $t['activa']
        && $t['dias'] !== null && $t['dias'] >= 0 && $t['dias'] <= 7);
    usort($semana, static fn (array $a, array $b): int => $a['cierre_ts'] <=> $b['cierre_ts']);
    $ganadas = $totales['ganada']['n'];
    $resueltas = $ganadas + $totales['perdida']['n'];
    $postuladas = count($columnas['postulada']) + $resueltas;
    return [
        'total' => $enCurso + $resueltas,
        'por_etapa' => $porEtapa,
        'en_juego' => ['n' => count($juego), 'valor' => $suma($juego)],
        'cierran_semana' => ['n' => count($semana), 'proxima' => $semana[0] ?? null],
        'tasa' => $resueltas ? (int) round(100 * $ganadas / $resueltas) : null,
        'ganado' => ['n' => $ganadas, 'valor' => (float) $totales['ganada']['valor']],
        'resueltas' => $resueltas,
        // Embudo: cuántas llegaron al menos a cada etapa.
        'embudo' => ['seguidas' => $enCurso + $resueltas, 'preparadas' => count($columnas['preparando']) + $postuladas, 'postuladas' => $postuladas, 'ganadas' => $ganadas],
    ];
}

/** Cierres de los próximos DIAS_RADAR días de lo que aún se prepara: [días desde hoy => tarjetas]. */
function radarCierres(array $columnas): array
{
    $radar = array_fill(0, DIAS_RADAR, []);
    foreach (ETAPAS_ABIERTAS as $etapa) {
        foreach ($columnas[$etapa] as $t) {
            if ($t['activa'] && $t['dias'] !== null && $t['dias'] >= 0 && $t['dias'] < DIAS_RADAR) {
                $radar[$t['dias']][] = $t;
            }
        }
    }
    foreach ($radar as &$dia) {
        usort($dia, static fn (array $a, array $b): int => $a['cierre_ts'] <=> $b['cierre_ts']);
    }
    unset($dia);
    return $radar;
}

/** Frase del embudo: "De 10 licitaciones seguidas, 4 llegaron a postularse y ganaste 1." */
function fraseEmbudo(array $m): string
{
    $e = $m['embudo'];
    if ($e['seguidas'] === 0) {
        return 'Aún no sigues licitaciones. Marca “Interesa” en una oportunidad para empezar.';
    }
    $plural = static fn (int $n, string $uno, string $varios): string => $n === 1 ? $uno : $varios;
    $frase = "De {$e['seguidas']} " . $plural($e['seguidas'], 'licitación seguida', 'licitaciones seguidas') . ', '
        . ($e['postuladas'] ? "{$e['postuladas']} " . $plural($e['postuladas'], 'llegó', 'llegaron') . ' a postularse' : 'ninguna se ha postulado todavía');
    if ($m['resueltas']) {
        $frase .= $e['ganadas'] ? " y ganaste {$e['ganadas']}" : ' y aún no hay adjudicaciones a favor';
    }
    return $frase . '.';
}

/** Ganadas y perdidas en toda la historia (o en un año): ['ganada' => ['n', 'valor'], 'perdida' => …]. */
function totalesResultados(int $accountId, ?int $anio = null): array
{
    $sql = 'SELECT d.seguimiento, COUNT(*) AS n, COALESCE(SUM(' . sqlMontoClp() . '), 0) AS valor
        FROM decisiones d JOIN licitaciones l ON l.id = d.licitacion_id ' . SQL_ULTIMO_MOVIMIENTO . "
        WHERE d.account_id = ? AND d.seguimiento IN ('ganada', 'perdida')";
    $params = [$accountId];
    if ($anio !== null) {
        $sql .= ' AND YEAR(COALESCE(h.created_at, d.updated_at)) = ?';
        $params[] = $anio;
    }
    $stmt = getDB()->prepare($sql . ' GROUP BY d.seguimiento');
    $stmt->execute($params);
    $totales = array_fill_keys(ETAPAS_RESULTADO, ['n' => 0, 'valor' => 0.0]);
    foreach ($stmt->fetchAll() as $f) {
        $totales[$f['seguimiento']] = ['n' => (int) $f['n'], 'valor' => (float) $f['valor']];
    }
    return $totales;
}

/**
 * Historial de resultados, paginado. Filtros: resultado (ganada|perdida), anio, q (nombre, organismo o código).
 * Devuelve ['filas' => …, 'total' => n]. La fecha del resultado es la del último cambio de etapa.
 */
function historialResultados(int $accountId, array $f, int $limite, int $offset): array
{
    $where = ["d.account_id = ?", "d.seguimiento IN ('ganada', 'perdida')"];
    $params = [$accountId];
    if (in_array($f['resultado'] ?? '', ETAPAS_RESULTADO, true)) {
        $where[] = 'd.seguimiento = ?';
        $params[] = $f['resultado'];
    }
    if (!empty($f['anio'])) {
        $where[] = 'YEAR(COALESCE(h.created_at, d.updated_at)) = ?';
        $params[] = (int) $f['anio'];
    }
    if (trim((string) ($f['q'] ?? '')) !== '') {
        $where[] = '(l.nombre LIKE ? OR l.organismo_nombre LIKE ? OR l.codigo_externo LIKE ?)';
        array_push($params, ...array_fill(0, 3, '%' . trim((string) $f['q']) . '%'));
    }
    $desde = 'FROM decisiones d JOIN licitaciones l ON l.id = d.licitacion_id ' . SQL_ULTIMO_MOVIMIENTO . '
        LEFT JOIN usuarios u ON u.id = d.responsable_id WHERE ' . implode(' AND ', $where);
    $total = getDB()->prepare("SELECT COUNT(*) $desde");
    $total->execute($params);
    $stmt = getDB()->prepare('SELECT d.seguimiento, l.codigo_externo, l.nombre, l.organismo_nombre, l.region, l.link, l.monto_estimado, l.moneda,
            COALESCE(h.created_at, d.updated_at) AS fecha_resultado, u.nombre AS responsable ' . $desde . '
        ORDER BY fecha_resultado DESC, d.licitacion_id DESC LIMIT ' . max(1, $limite) . ' OFFSET ' . max(0, $offset));
    $stmt->execute($params);
    $filas = array_map(static function (array $r): array {
        $r['monto'] = montoEnClp($r['monto_estimado'] !== null ? (float) $r['monto_estimado'] : null, $r['moneda']);
        return $r;
    }, $stmt->fetchAll());
    return ['filas' => $filas, 'total' => (int) $total->fetchColumn()];
}

/** Años con resultados registrados, del más reciente al más antiguo. */
function aniosResultados(int $accountId): array
{
    $stmt = getDB()->prepare('SELECT DISTINCT YEAR(COALESCE(h.created_at, d.updated_at)) AS anio FROM decisiones d ' . SQL_ULTIMO_MOVIMIENTO . "
        WHERE d.account_id = ? AND d.seguimiento IN ('ganada', 'perdida') ORDER BY anio DESC");
    $stmt->execute([$accountId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** Celda de CSV sin fórmulas: un texto que empieza con = + - @ se abriría como fórmula en Excel. */
function celdaCsv(mixed $valor): string
{
    $texto = (string) $valor;
    return preg_match('/^[=+\-@\t\r]/', $texto) ? "'" . $texto : $texto;
}
