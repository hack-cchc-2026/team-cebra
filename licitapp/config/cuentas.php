<?php
/**
 * Cuentas objetivo: los compradores que el equipo trabaja, con etapa de la relación, responsable, objetivo, meta y sus
 * tareas (config/tareas.php). Mientras el organismo tiene una licitación de tu rubro (o que sigues) publicada o en evaluación, la cuenta
 * está en ventana de silencio: hasta la adjudicación solo se consulta por el foro de Mercado Público (art. 35 ter de
 * la Ley de Compras). Los contactos con el organismo no se registran y las tareas de contacto quedan en pausa.
 *
 *   puntajeCuentas($id)                puntaje explicado de cada comprador del mercado (el nivel es interno)
 *   guardarCuenta · archivarCuenta     alta (o reactivación), etapa, responsable, objetivo y meta
 *   cuentasObjetivo($id, $f)           lista con próxima tarea, atrasadas y silencio
 *   planCuenta($id, $codigo)           página de la cuenta: tareas, sugerencias, silencio y línea de tiempo
 *   ventanasSilencio($id, $codigos)    licitaciones en curso que imponen silencio, por organismo
 */

require_once __DIR__ . '/inteligencia.php';
require_once __DIR__ . '/seguimiento.php';
require_once __DIR__ . '/compra_agil.php';

const NIVELES_CUENTA = [
    1 => ['nombre' => 'Nivel 1', 'modo' => '1 a 1', 'ayuda' => 'Pocas cuentas con atención a medida.'],
    2 => ['nombre' => 'Nivel 2', 'modo' => '1 a pocos', 'ayuda' => 'Cuentas parecidas que se trabajan en grupo.'],
    3 => ['nombre' => 'Nivel 3', 'modo' => '1 a muchos', 'ayuda' => 'Alertas y contenido general, sin plan a medida.'],
];
/** Etapas de relación con la cuenta (pipeline ABM), en orden. Se mueven a mano desde el tablero, la lista o el plan. */
const ETAPAS_CUENTA = [
    'identificada' => ['nombre' => 'Identificada', 'ayuda' => 'Elegida como cuenta; aún sin contacto'],
    'contacto' => ['nombre' => 'Primer contacto', 'ayuda' => 'Ya hubo una primera interacción'],
    'relacion' => ['nombre' => 'En relación', 'ayuda' => 'Conversaciones y tareas en curso'],
    'cliente' => ['nombre' => 'Cliente activo', 'ayuda' => 'Le vendes hoy: hay un contrato o una orden vigente'],
];
/** Días en una etapa tras los que la cuenta se marca "sin avanzar" (Cliente activo no se estanca). */
const DIAS_ESTANCADA_CUENTA = ['identificada' => 30, 'contacto' => 45, 'relacion' => 90];
/** Nivel sugerido según la posición en el puntaje: los 15 primeros, nivel 1; hasta el 100, nivel 2; el resto, nivel 3. */
const CUPOS_NIVEL = [1 => 15, 2 => 100];
/** Si pasan 90 días desde el cierre sin resultado publicado, se asume que el estado está desactualizado. */
const DIAS_MAX_EVALUACION = 90;
/** Licitación en curso: publicada, cerrada (en evaluación) o suspendida, con los códigos del ZIP y de la API. */
const SQL_EN_CURSO = '(l.codigo_estado IN (5, 6, 11, 12, 13, 14, 16, 19) AND (l.fecha_cierre IS NULL OR l.fecha_cierre >= NOW() - INTERVAL '
    . DIAS_MAX_EVALUACION . ' DAY))';

/* ------------------------------------------------------------------ bitácora (expediente.php la muestra) */

/** Texto de la bitácora: escalares y listas como texto corto. */
function textoActividad(mixed $v): ?string
{
    if ($v === null) {
        return null;
    }
    $t = is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE);
    // Textos largos completos (hasta 20.000): deshacer un cambio necesita el valor anterior entero.
    return mb_substr($t, 0, 20000);
}

/** Anexa una fila a la bitácora. La bitácora nunca se edita ni se borra. */
function registrarActividad(int $accountId, ?int $cuentaId, string $entidad, ?int $entidadId, string $accion, array $autor = [],
    ?string $campo = null, mixed $antes = null, mixed $despues = null, ?int $licitacionId = null): void
{
    $origen = $autor['origen'] ?? (($autor['usuario_id'] ?? null) ? 'panel' : 'sistema');
    getDB()->prepare('INSERT INTO actividad (account_id, cuenta_id, licitacion_id, entidad, entidad_id, accion, campo, antes, despues, usuario_id, api_key_id, origen)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$accountId, $cuentaId, $licitacionId, $entidad, $entidadId, $accion, $campo, textoActividad($antes),
            textoActividad($despues), $autor['usuario_id'] ?? null, $autor['api_key_id'] ?? null, $origen]);
}

/** Atajo para las funciones que solo reciben el id del usuario (las del panel anteriores al expediente). */
function autorUsuario(?int $usuarioId): array
{
    return ['usuario_id' => $usuarioId, 'api_key_id' => null, 'origen' => $usuarioId ? 'panel' : 'sistema'];
}

/* ------------------------------------------------------------------ puntaje de cuenta */

/** Posición relativa de $v entre $valores (0 = el menor, 1 = el mayor; los empates cuentan la mitad). */
function rangoPercentil(array $valores, float $v): float
{
    if (!$valores) {
        return 0.0;
    }
    $menores = $iguales = 0;
    foreach ($valores as $x) {
        if ($x < $v) {
            $menores++;
        } elseif ($x == $v) {
            $iguales++;
        }
    }
    return ($menores + $iguales / 2) / count($valores);
}

/**
 * Relación de la empresa (por su RUT) con cada organismo en la ventana de análisis: ofertas, adjudicaciones y monto
 * (total, en tu rubro y adjudicado en los últimos 12 meses). Null si la cuenta no registró su RUT.
 */
function relacionPorOrganismo(int $accountId): ?array
{
    $tu = proveedorDeCuenta($accountId);
    if ($tu === null) {
        return null;
    }
    if ($tu['id'] === null) {
        return [];
    }
    $stmt = getDB()->prepare('SELECT l.organismo_codigo, COUNT(*) AS ofertas, SUM(o.lineas_ganadas > 0) AS ganadas,
            COALESCE(SUM(o.total_adjudicado_clp), 0) AS monto, COALESCE(SUM(CASE WHEN m.licitacion_id IS NOT NULL THEN o.total_adjudicado_clp END), 0) AS monto_rubro,
            COALESCE(SUM(CASE WHEN l.fecha_adjudicacion >= NOW() - INTERVAL 12 MONTH THEN o.total_adjudicado_clp END), 0) AS monto_12m
        FROM ofertas o JOIN licitaciones l ON l.id = o.licitacion_id
        LEFT JOIN mercado_cuenta m ON m.account_id = ? AND m.licitacion_id = o.licitacion_id
        WHERE o.proveedor_id = ? AND l.fecha_publicacion >= ? AND l.organismo_codigo IS NOT NULL GROUP BY l.organismo_codigo');
    $stmt->execute([$accountId, $tu['id'], desdeMercado()]);
    $r = [];
    foreach ($stmt->fetchAll() as $f) {
        $r[$f['organismo_codigo']] = ['ofertas' => (int) $f['ofertas'], 'ganadas' => (int) $f['ganadas'], 'monto' => (float) $f['monto'],
            'monto_rubro' => (float) $f['monto_rubro'], 'monto_12m' => (float) $f['monto_12m']];
    }
    return $r;
}

/**
 * Puntaje (0–100) de cada comprador del mercado de la cuenta, explicado por factor, y nivel sugerido:
 *   billetera 30 (gasto en el rubro, relativo al resto) · frecuencia 15 (licitaciones del rubro) ·
 *   intención 25 (contratos por vencer, licitaciones abiertas, compra reciente) · competencia 15 (oferentes promedio) ·
 *   calidad 10 (desiertas o revocadas) · relación 5 (tus ofertas y adjudicaciones con el organismo).
 * Devuelve [código => fila de compradoresRubro + puntaje, desglose, posicion, nivel_sugerido, relacion], de mayor a menor.
 */
function puntajeCuentas(int $accountId): array
{
    $filas = compradoresRubro($accountId, [], 5000, 0)['filas'];
    $relacion = relacionPorOrganismo($accountId);
    $montos = array_column($filas, 'monto');
    $frecuencias = array_map('floatval', array_column($filas, 'licitaciones'));
    $reciente = date('Y-m-d', strtotime('-6 months'));
    $res = [];
    foreach ($filas as $c) {
        $rel = $relacion === null ? null : ($relacion[$c['codigo']] ?? ['ofertas' => 0, 'ganadas' => 0, 'monto' => 0.0, 'monto_rubro' => 0.0, 'monto_12m' => 0.0]);
        $pm = rangoPercentil($montos, $c['monto']);
        $pf = rangoPercentil($frecuencias, (float) $c['licitaciones']);
        $compraReciente = $c['ultima'] !== null && $c['ultima'] >= $reciente;
        $intencion = min(25, ($c['por_vencer'] ? 15 : 0) + ($c['abiertas'] ? 10 : 0));
        if ($intencion === 0 && $compraReciente) {
            $intencion = 5;
        }
        $oferentes = $c['oferentes'];
        $competencia = match (true) {
            $oferentes === null => 7,
            $oferentes <= 2 => 15,
            $oferentes <= 3.5 => 11,
            $oferentes <= 6 => 7,
            default => 3,
        };
        $pctDesiertas = $c['licitaciones'] ? (int) round(100 * $c['desiertas'] / $c['licitaciones']) : 0;
        $desglose = [
            'billetera' => ['puntos' => $c['monto'] > 0 ? (int) round(30 * $pm) : 0, 'max' => 30, 'monto' => $c['monto'], 'percentil' => min(99, (int) floor(100 * $pm))],
            'frecuencia' => ['puntos' => (int) round(15 * $pf), 'max' => 15, 'licitaciones' => $c['licitaciones']],
            'intencion' => ['puntos' => $intencion, 'max' => 25, 'por_vencer' => $c['por_vencer'], 'abiertas' => $c['abiertas'], 'reciente' => $compraReciente],
            'competencia' => ['puntos' => $competencia, 'max' => 15, 'oferentes' => $oferentes],
            'calidad' => ['puntos' => max(0, (int) round(10 * (1 - 2 * $pctDesiertas / 100))), 'max' => 10, 'desiertas_pct' => $pctDesiertas],
            'relacion' => ['puntos' => $rel === null ? 0 : ($rel['ganadas'] ? 5 : ($rel['ofertas'] ? 3 : 0)), 'max' => 5, 'relacion' => $rel],
        ];
        $res[$c['codigo']] = $c + ['puntaje' => array_sum(array_column($desglose, 'puntos')), 'desglose' => $desglose, 'relacion' => $rel];
    }
    uasort($res, static fn (array $a, array $b): int => [$b['puntaje'], $b['monto']] <=> [$a['puntaje'], $a['monto']]);
    $posicion = 0;
    foreach ($res as &$c) {
        $c['posicion'] = ++$posicion;
        $c['nivel_sugerido'] = $posicion <= CUPOS_NIVEL[1] ? 1 : ($posicion <= CUPOS_NIVEL[2] ? 2 : 3);
    }
    return $res;
}

/* ------------------------------------------------------------------ cuentas objetivo */

function nombreOrganismo(string $codigo): ?string
{
    $stmt = getDB()->prepare("SELECT organismo_nombre FROM licitaciones WHERE origen = 'chilecompra' AND organismo_codigo = ? AND organismo_nombre IS NOT NULL
        ORDER BY fecha_publicacion DESC LIMIT 1");
    $stmt->execute([$codigo]);
    $nombre = $stmt->fetchColumn();
    return $nombre === false ? null : (string) $nombre;
}

/** Cuenta objetivo de ese organismo (también si está archivada), o null. */
function cuentaPorOrganismo(int $accountId, string $codigo): ?array
{
    $stmt = getDB()->prepare('SELECT c.*, u.nombre AS responsable FROM cuentas_objetivo c
        LEFT JOIN usuarios u ON u.id = c.responsable_id AND u.account_id = c.account_id
        WHERE c.account_id = ? AND c.organismo_codigo = ?');
    $stmt->execute([$accountId, $codigo]);
    return tiparCuenta($stmt->fetch() ?: null);
}

function tiparCuenta(?array $c): ?array
{
    if ($c === null) {
        return null;
    }
    foreach (['id', 'account_id', 'nivel'] as $k) {
        $c[$k] = (int) $c[$k];
    }
    $c['responsable_id'] = $c['responsable_id'] !== null ? (int) $c['responsable_id'] : null;
    $c['meta_monto'] = $c['meta_monto'] !== null ? (float) $c['meta_monto'] : null;
    $c['activa'] = $c['archivada_at'] === null;
    return $c;
}

/** Niveles activos de la cuenta por organismo: [código => nivel] (para marcar compradores en otras páginas). */
function nivelesPorOrganismo(int $accountId): array
{
    $stmt = getDB()->prepare('SELECT organismo_codigo, nivel FROM cuentas_objetivo WHERE account_id = ? AND archivada_at IS NULL');
    $stmt->execute([$accountId]);
    return array_map('intval', array_column($stmt->fetchAll(), 'nivel', 'organismo_codigo'));
}

/** Usuario activo del mismo equipo, o null si viene vacío. */
function responsableValido(int $accountId, mixed $valor): ?int
{
    if ($valor === null || $valor === '' || (int) $valor === 0) {
        return null;
    }
    if (!isset(usuariosDeCuenta($accountId)[(int) $valor])) {
        throw new InvalidArgumentException('El responsable debe ser un usuario activo de tu equipo.');
    }
    return (int) $valor;
}

/** "$ 12.000.000", "12000000" → 12000000; vacío → null. */
function montoDesdeTexto(mixed $valor): ?float
{
    $digitos = preg_replace('/\D+/', '', (string) $valor);
    if ($digitos === '') {
        return null;
    }
    $monto = (float) $digitos;
    if ($monto > 1e13) {
        throw new InvalidArgumentException('La meta es demasiado alta.');
    }
    return $monto;
}

/**
 * Crea o actualiza la cuenta objetivo de un organismo (si estaba archivada, la reactiva).
 * $cambios: nivel, etapa, responsable_id, objetivo, meta_monto (solo se tocan los que vienen).
 */
function guardarCuenta(int $accountId, string $codigo, array $cambios, ?int $usuarioId = null): array
{
    $nombre = nombreOrganismo($codigo);
    if ($nombre === null) {
        throw new InvalidArgumentException('Ese comprador no está en el índice de licitaciones.');
    }
    $actual = cuentaPorOrganismo($accountId, $codigo);
    $campos = [];
    if (array_key_exists('nivel', $cambios) || $actual === null) {
        $nivel = (int) ($cambios['nivel'] ?? 2);
        if (!isset(NIVELES_CUENTA[$nivel])) {
            throw new InvalidArgumentException('El nivel debe ser 1, 2 o 3.');
        }
        $campos['nivel'] = $nivel;
    }
    if (array_key_exists('etapa', $cambios)) {
        $etapa = (string) $cambios['etapa'];
        if (!isset(ETAPAS_CUENTA[$etapa])) {
            throw new InvalidArgumentException('Etapa de cuenta desconocida.');
        }
        if ($etapa !== ($actual['etapa'] ?? 'identificada')) {
            $campos['etapa'] = $etapa;
            $campos['etapa_desde'] = date('Y-m-d H:i:s');
        }
    }
    if (array_key_exists('responsable_id', $cambios)) {
        $campos['responsable_id'] = responsableValido($accountId, $cambios['responsable_id']);
    }
    if (array_key_exists('objetivo', $cambios)) {
        $objetivo = trim((string) $cambios['objetivo']);
        if (mb_strlen($objetivo) > 500) {
            throw new InvalidArgumentException('El objetivo puede tener hasta 500 caracteres.');
        }
        $campos['objetivo'] = $objetivo !== '' ? $objetivo : null;
    }
    if (array_key_exists('meta_monto', $cambios)) {
        $campos['meta_monto'] = montoDesdeTexto($cambios['meta_monto']);
    }
    $db = getDB();
    $autor = autorUsuario($usuarioId);
    if ($actual === null) {
        $campos += ['account_id' => $accountId, 'organismo_codigo' => $codigo, 'organismo_nombre' => mb_substr($nombre, 0, 255), 'creado_por' => $usuarioId];
        $db->prepare('INSERT INTO cuentas_objetivo (' . implode(', ', array_keys($campos)) . ') VALUES (' . implode(', ', array_fill(0, count($campos), '?')) . ')')
            ->execute(array_values($campos));
        $nuevoId = (int) $db->lastInsertId();
        registrarActividad($accountId, $nuevoId, 'cuenta', $nuevoId, 'alta', $autor, 'nivel', null, $campos['nivel']);
    } else {
        // Al reactivar una cuenta archivada, el tiempo en su etapa vuelve a contar desde hoy.
        if (!$actual['activa'] && !isset($campos['etapa_desde'])) {
            $campos['etapa_desde'] = date('Y-m-d H:i:s');
        }
        $campos['organismo_nombre'] = mb_substr($nombre, 0, 255);
        $set = implode(', ', array_map(static fn (string $k): string => "$k = ?", array_keys($campos)));
        $db->prepare("UPDATE cuentas_objetivo SET $set, archivada_at = NULL WHERE id = ? AND account_id = ?")
            ->execute([...array_values($campos), $actual['id'], $accountId]);
        if (isset($campos['etapa'])) {
            $db->prepare("INSERT INTO cuentas_historial (account_id, cuenta_id, usuario_id, campo, antes, despues) VALUES (?, ?, ?, 'etapa', ?, ?)")
                ->execute([$accountId, $actual['id'], $usuarioId, $actual['etapa'], $campos['etapa']]);
        }
        if (!$actual['activa']) {
            registrarActividad($accountId, $actual['id'], 'cuenta', $actual['id'], 'reactivada', $autor);
        }
        foreach (['nivel', 'etapa', 'responsable_id', 'objetivo', 'meta_monto'] as $k) {
            if (array_key_exists($k, $campos) && (string) $campos[$k] !== (string) $actual[$k]) {
                registrarActividad($accountId, $actual['id'], 'cuenta', $actual['id'], 'cambio', $autor, $k, $actual[$k], $campos[$k]);
            }
        }
    }
    return cuentaPorOrganismo($accountId, $codigo);
}

/** Saca el organismo de las cuentas objetivo sin borrar su historia (al volver a agregarlo, reaparece). */
function archivarCuenta(int $accountId, string $codigo, ?int $usuarioId = null): bool
{
    $stmt = getDB()->prepare('UPDATE cuentas_objetivo SET archivada_at = NOW() WHERE account_id = ? AND organismo_codigo = ? AND archivada_at IS NULL');
    $stmt->execute([$accountId, $codigo]);
    if ($stmt->rowCount() > 0) {
        $c = cuentaPorOrganismo($accountId, $codigo);
        registrarActividad($accountId, $c['id'], 'cuenta', $c['id'], 'archivada', autorUsuario($usuarioId));
        return true;
    }
    return false;
}

/**
 * Cuentas objetivo activas con su puntaje, tareas pendientes (la próxima primero), atrasadas, última interacción
 * y ventana de silencio. Filtros: nivel, responsable_id, q (nombre del organismo).
 */
function cuentasObjetivo(int $accountId, array $f = [], ?array $puntajes = null): array
{
    $sql = 'SELECT c.*, u.nombre AS responsable FROM cuentas_objetivo c
        LEFT JOIN usuarios u ON u.id = c.responsable_id AND u.account_id = c.account_id
        WHERE c.account_id = ? AND c.archivada_at IS NULL';
    $params = [$accountId];
    if (!empty($f['nivel'])) {
        $sql .= ' AND c.nivel = ?';
        $params[] = (int) $f['nivel'];
    }
    if (!empty($f['responsable_id'])) {
        $sql .= ' AND c.responsable_id = ?';
        $params[] = (int) $f['responsable_id'];
    }
    if (!empty($f['q'])) {
        $sql .= ' AND c.organismo_nombre LIKE ?';
        $params[] = '%' . $f['q'] . '%';
    }
    $stmt = getDB()->prepare($sql . ' ORDER BY c.nivel, c.organismo_nombre');
    $stmt->execute($params);
    $cuentas = array_map('tiparCuenta', $stmt->fetchAll());
    if (!$cuentas) {
        return [];
    }
    $puntajes ??= puntajeCuentas($accountId);
    $ids = array_column($cuentas, 'id');
    $marcas = implode(',', array_fill(0, count($ids), '?'));
    $pendientes = getDB()->prepare("SELECT j.*, u.nombre AS responsable FROM tareas j LEFT JOIN usuarios u ON u.id = j.responsable_id AND u.account_id = j.account_id
        WHERE j.account_id = ? AND j.estado = 'pendiente' AND j.cuenta_id IN ($marcas) ORDER BY j.fecha IS NULL, j.fecha, j.id");
    $pendientes->execute([$accountId, ...$ids]);
    $porCuenta = [];
    foreach ($pendientes->fetchAll() as $j) {
        $porCuenta[(int) $j['cuenta_id']][] = tiparTarea($j);
    }
    // Última interacción: el último contacto registrado en el expediente o la última tarea hecha.
    $ultimas = getDB()->prepare("SELECT cuenta_id, MAX(f) FROM (SELECT cuenta_id, cerrada_at AS f FROM tareas WHERE account_id = ? AND estado = 'hecha' AND cuenta_id IN ($marcas)
        UNION ALL SELECT cuenta_id, ocurrido_at FROM cuenta_registros WHERE account_id = ? AND anulado_at IS NULL AND tipo IN ('reunion', 'llamada', 'correo') AND cuenta_id IN ($marcas)) x GROUP BY cuenta_id");
    $ultimas->execute([$accountId, ...$ids, $accountId, ...$ids]);
    $ultimas = $ultimas->fetchAll(PDO::FETCH_KEY_PAIR);
    $silencio = ventanasSilencio($accountId, array_column($cuentas, 'organismo_codigo'));
    $hoy = date('Y-m-d');
    foreach ($cuentas as &$c) {
        $c['puntaje'] = $puntajes[$c['organismo_codigo']] ?? null;
        $c['tipo'] = $c['puntaje']['tipo'] ?? tipoComprador($c['organismo_nombre']);
        $c['pendientes'] = $porCuenta[$c['id']] ?? [];
        $c['proxima'] = $c['pendientes'][0] ?? null;
        $c['atrasadas'] = count(array_filter($c['pendientes'], static fn (array $j): bool => $j['fecha'] !== null && $j['fecha'] < $hoy));
        $c['ultima_interaccion'] = $ultimas[$c['id']] ?? null;
        $c['silencio'] = $silencio[$c['organismo_codigo']] ?? [];
    }
    return $cuentas;
}

/** Totales para los indicadores de la lista: cuentas, cuentas con tareas pendientes, en silencio y tareas atrasadas. */
function resumenCuentas(array $cuentas): array
{
    $r = ['total' => count($cuentas), 'con_tareas' => 0, 'en_silencio' => 0, 'atrasadas' => 0];
    foreach ($cuentas as $c) {
        $r['con_tareas'] += $c['pendientes'] ? 1 : 0;
        $r['en_silencio'] += $c['silencio'] ? 1 : 0;
        $r['atrasadas'] += $c['atrasadas'];
    }
    return $r;
}

/** Compradores del mercado que aún no son cuentas objetivo, de mayor a menor puntaje (filtros: tipo, q). */
function cuentasSugeridas(int $accountId, array $puntajes, array $f = []): array
{
    $ya = nivelesPorOrganismo($accountId);
    return array_values(array_filter($puntajes, static fn (array $c): bool => !isset($ya[$c['codigo']])
        && (empty($f['tipo']) || $c['tipo'] === $f['tipo'])
        && (empty($f['q']) || mb_stripos(normalizarTexto($c['nombre']), normalizarTexto($f['q'])) !== false)));
}

/* ------------------------------------------------------------------ ventana de silencio */

/**
 * Licitaciones en curso que imponen silencio, por organismo: [código => [licitaciones]]. Cuentan las de tu rubro y las
 * que sigues (interesa, preparando, postulada); no las que descartaste. 'abierta' distingue recepción de ofertas de evaluación.
 */
function ventanasSilencio(int $accountId, array $codigos): array
{
    $codigos = array_values(array_unique(array_filter(array_map('strval', $codigos))));
    if (!$codigos) {
        return [];
    }
    $stmt = getDB()->prepare('SELECT l.id, l.codigo_externo, l.nombre, l.organismo_codigo, l.codigo_estado, l.estado, l.fecha_publicacion, l.fecha_cierre,
            d.seguimiento, ' . SQL_ACTIVA . ' AS abierta
        FROM licitaciones l
        LEFT JOIN decisiones d ON d.account_id = ? AND d.licitacion_id = l.id
        WHERE l.origen = \'chilecompra\' AND l.organismo_codigo IN (' . implode(',', array_fill(0, count($codigos), '?')) . ') AND ' . SQL_EN_CURSO . "
          AND (d.seguimiento IS NULL OR d.seguimiento NOT IN ('descartada', 'perdida', 'ganada')) AND (d.relevancia IS NULL OR d.relevancia <> 'no_relevante')
          AND (d.seguimiento IN ('interesa', 'preparando', 'postulada')
               OR EXISTS (SELECT 1 FROM mercado_cuenta m WHERE m.account_id = ? AND m.licitacion_id = l.id))
        ORDER BY l.fecha_cierre IS NULL, l.fecha_cierre");
    $stmt->execute([$accountId, ...$codigos, $accountId]);
    $r = [];
    foreach ($stmt->fetchAll() as $l) {
        $l['abierta'] = (bool) $l['abierta'];
        $l['tipo'] = 'licitacion';
        $r[$l['organismo_codigo']][] = $l;
    }
    // Las Compras Ágiles que la empresa cotiza también imponen silencio mientras se evalúan.
    foreach (silenciosCompraAgil($accountId, $codigos) as $organismo => $compras) {
        $r[$organismo] = array_merge($r[$organismo] ?? [], $compras);
    }
    return $r;
}

/** Silencio que impone una licitación concreta (para su ficha): null si no está en curso o no te concierne. */
function silencioLicitacion(int $accountId, array $l): ?array
{
    if (empty($l['organismo_codigo'])) {
        return null;
    }
    foreach (ventanasSilencio($accountId, [$l['organismo_codigo']])[$l['organismo_codigo']] ?? [] as $s) {
        if ($s['codigo_externo'] === ($l['codigo_externo'] ?? $l['codigo'] ?? null)) {
            return $s;
        }
    }
    return null;
}

function mensajeSilencio(array $silencio): string
{
    return 'Ventana de silencio: el organismo tiene en curso ' . (($silencio[0]['tipo'] ?? '') === 'compra_agil' ? 'la Compra Ágil ' : 'la licitación ')
        . $silencio[0]['codigo_externo']
        . '. Hasta la adjudicación solo se puede consultar por el foro de Mercado Público (art. 35 ter de la Ley de Compras). '
        . 'Los contactos con el organismo quedan en pausa: regístralos cuando termine el proceso.';
}

/* ------------------------------------------------------------------ tareas (config/tareas.php) */

function tiparTarea(array $t): array
{
    foreach (['id', 'account_id'] as $k) {
        $t[$k] = (int) $t[$k];
    }
    foreach (['cuenta_id', 'licitacion_id', 'responsable_id'] as $k) {
        $t[$k] = isset($t[$k]) && $t[$k] !== null ? (int) $t[$k] : null;
    }
    $t['contacto'] = (bool) $t['contacto'];
    return $t;
}

function cuentaPorId(int $accountId, int $cuentaId): ?array
{
    $stmt = getDB()->prepare('SELECT c.*, NULL AS responsable FROM cuentas_objetivo c WHERE c.id = ? AND c.account_id = ?');
    $stmt->execute([$cuentaId, $accountId]);
    return tiparCuenta($stmt->fetch() ?: null);
}

/** Fecha de calendario AAAA-MM-DD; vacío → null. */
function fechaDia(mixed $valor): ?string
{
    $valor = trim((string) $valor);
    if ($valor === '') {
        return null;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $valor);
    if (!$d || $d->format('Y-m-d') !== $valor || $valor < '2000-01-01' || $valor > '2100-12-31') {
        throw new InvalidArgumentException('La fecha no es válida.');
    }
    return $valor;
}

/** Impide registrar un contacto con el organismo mientras la cuenta está en ventana de silencio. */
function exigirSinSilencio(int $accountId, array $cuenta): void
{
    $silencio = ventanasSilencio($accountId, [$cuenta['organismo_codigo']])[$cuenta['organismo_codigo']] ?? [];
    if ($silencio) {
        throw new InvalidArgumentException(mensajeSilencio($silencio));
    }
}

/**
 * La primera interacción hecha con una cuenta "Identificada" la pasa a "Primer contacto": es la definición de la
 * etapa, así que no se pregunta (se avisa). Las demás etapas no se tocan. true si la cuenta avanzó.
 */
function marcarPrimerContacto(int $accountId, ?array $cuenta, ?int $usuarioId = null): bool
{
    if ($cuenta === null || ($cuenta['etapa'] ?? '') !== 'identificada') {
        return false;
    }
    guardarCuenta($accountId, $cuenta['organismo_codigo'], ['etapa' => 'contacto'], $usuarioId);
    return true;
}

/**
 * Cuentas que parecen clientes y aún no están en "Cliente activo": [código => ['monto_12m', 'ganadas']]. Evidencias de los últimos
 * 12 meses: adjudicaciones a la empresa en Mercado Público (si registró su RUT) o licitaciones del organismo
 * marcadas como ganadas en Seguimiento. Solo se sugiere; la etapa la decide el equipo.
 */
function sugerenciasCliente(int $accountId, array $cuentas): array
{
    $candidatas = array_filter($cuentas, static fn (array $c): bool => $c['etapa'] !== 'cliente');
    if (!$candidatas) {
        return [];
    }
    $codigos = array_column($candidatas, 'organismo_codigo');
    $stmt = getDB()->prepare("SELECT l.organismo_codigo, COUNT(*) FROM decisiones d JOIN licitaciones l ON l.id = d.licitacion_id
        WHERE d.account_id = ? AND d.seguimiento = 'ganada' AND d.updated_at >= NOW() - INTERVAL 12 MONTH
          AND l.organismo_codigo IN (" . implode(',', array_fill(0, count($codigos), '?')) . ') GROUP BY l.organismo_codigo');
    $stmt->execute([$accountId, ...$codigos]);
    $ganadasEquipo = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    $r = [];
    foreach ($candidatas as $c) {
        $monto = (float) ($c['puntaje']['relacion']['monto_12m'] ?? 0);
        $n = $ganadasEquipo[$c['organismo_codigo']] ?? 0;
        if ($monto > 0 || $n > 0) {
            $r[$c['organismo_codigo']] = ['monto_12m' => $monto, 'ganadas' => $n];
        }
    }
    return $r;
}

/**
 * Tareas sugeridas para la cuenta según sus señales, sin repetir lo que ya está pendiente: preguntas en el foro de la
 * licitación abierta, preparar la renovación de un contrato por vencer y pedir el acta de una licitación perdida.
 * [['tipo', 'titulo', 'fecha', 'motivo', 'detalle', 'licitacion']].
 */
function tareasSugeridas(array $cuenta, array $tareas, array $silencio, array $porVencer, array $perdidas): array
{
    $titulos = array_map(static fn (array $t): string => mb_strtolower($t['titulo']), array_filter($tareas, static fn (array $t): bool => $t['estado'] === 'pendiente'));
    $en = static fn (int $dias): string => date('Y-m-d', strtotime("+$dias days"));
    $s = [];
    $agregar = static function (string $tipo, string $titulo, ?string $fecha, string $motivo, ?string $detalle, ?string $licitacion) use (&$s, $titulos): void {
        if (!in_array(mb_strtolower($titulo), $titulos, true)) {
            $s[] = ['tipo' => $tipo, 'titulo' => $titulo, 'fecha' => $fecha, 'motivo' => $motivo, 'detalle' => $detalle, 'licitacion' => $licitacion];
        }
    };
    foreach ($silencio as $l) {
        if ($l['abierta']) {
            $cierre = $l['fecha_cierre'] !== null ? date('Y-m-d', max(time(), strtotime($l['fecha_cierre'] . ' -3 days'))) : $en(1);
            $agregar('foro', 'Preguntas en el foro de ' . $l['codigo_externo'], $cierre, 'Está abierta: el foro es el único canal permitido.', $l['nombre'], $l['codigo_externo']);
        }
    }
    foreach (array_slice($porVencer, 0, 2) as $v) {
        $fecha = date('Y-m-d', max(time(), strtotime($v['fin'] . ' -90 days')));
        $agregar('renovacion', 'Preparar la renovación de ' . $v['codigo_externo'], $fecha,
            'El contrato termina cerca del ' . date('d-m-Y', strtotime($v['fin'])) . ': la nueva licitación suele publicarse unos meses antes.', $v['nombre'], $v['codigo_externo']);
    }
    foreach (array_slice($perdidas, 0, 2) as $p) {
        $agregar('retro', 'Pedir el acta de ' . $p['codigo_externo'], $en(3), 'La perdiste hace poco: entender por qué mejora la próxima oferta.', $p['nombre'], $p['codigo_externo']);
    }
    return $s;
}
/** Clave estable de una tarea sugerida: el formulario la envía en vez de su posición, que cambia si cambian las señales. */
function claveSugerida(array $s): string
{
    return substr(sha1($s['tipo'] . '|' . $s['titulo']), 0, 16);
}

/** Licitaciones de ese organismo que la cuenta marcó como perdidas en los últimos 90 días. */
function perdidasRecientes(int $accountId, string $codigo): array
{
    $stmt = getDB()->prepare("SELECT l.codigo_externo, l.nombre, d.updated_at FROM decisiones d JOIN licitaciones l ON l.id = d.licitacion_id
        WHERE d.account_id = ? AND d.seguimiento = 'perdida' AND l.organismo_codigo = ? AND d.updated_at >= NOW() - INTERVAL 90 DAY
        ORDER BY d.updated_at DESC LIMIT 5");
    $stmt->execute([$accountId, $codigo]);
    return $stmt->fetchAll();
}

/**
 * Línea de tiempo de la cuenta (lo más reciente primero): tareas hechas o canceladas, alta de la cuenta y, de los
 * últimos 12 meses, licitaciones del rubro publicadas y adjudicadas por el organismo.
 */
function lineaTiempoCuenta(int $accountId, array $cuenta, array $tareas, int $limite = 40): array
{
    $eventos = [['fecha' => $cuenta['created_at'], 'tipo' => 'alta', 'titulo' => 'Pasó a ser cuenta objetivo', 'detalle' => null, 'codigo' => null]];
    foreach ($tareas as $j) {
        if ($j['estado'] !== 'pendiente') {
            $eventos[] = ['fecha' => $j['cerrada_at'] ?? $j['updated_at'], 'tipo' => $j['estado'] === 'hecha' ? 'tarea' : 'cancelada',
                'titulo' => $j['titulo'], 'detalle' => $j['resultado'], 'codigo' => null, 'tarea' => $j];
        }
    }
    $etapas = getDB()->prepare("SELECT h.created_at, h.antes, h.despues, u.nombre AS usuario FROM cuentas_historial h
        LEFT JOIN usuarios u ON u.id = h.usuario_id WHERE h.account_id = ? AND h.cuenta_id = ? AND h.campo = 'etapa' ORDER BY h.id DESC LIMIT 20");
    $etapas->execute([$accountId, $cuenta['id']]);
    foreach ($etapas->fetchAll() as $h) {
        $eventos[] = ['fecha' => $h['created_at'], 'tipo' => 'etapa', 'titulo' => 'Pasó a ' . (ETAPAS_CUENTA[$h['despues']]['nombre'] ?? $h['despues']),
            'detalle' => 'Desde ' . (ETAPAS_CUENTA[$h['antes']]['nombre'] ?? 'sin etapa') . ($h['usuario'] ? ' · la movió ' . $h['usuario'] : ''), 'codigo' => null,
            'etapa' => $h['despues']];
    }
    $stmt = getDB()->prepare('SELECT l.codigo_externo, l.nombre, l.fecha_publicacion, l.fecha_adjudicacion, l.codigo_estado, l.monto_adjudicado_clp,
            (SELECT COALESCE(p.nombre, p.razon_social) FROM ofertas o JOIN proveedores p ON p.id = o.proveedor_id
                WHERE o.licitacion_id = l.id AND o.lineas_ganadas > 0 ORDER BY o.total_adjudicado_clp DESC LIMIT 1) AS ganador
        FROM mercado_cuenta m JOIN licitaciones l ON l.id = m.licitacion_id
        WHERE m.account_id = ? AND l.organismo_codigo = ?
          AND (l.fecha_publicacion >= NOW() - INTERVAL 12 MONTH OR l.fecha_adjudicacion >= NOW() - INTERVAL 12 MONTH)
        ORDER BY l.fecha_publicacion DESC LIMIT 25');
    $stmt->execute([$accountId, $cuenta['organismo_codigo']]);
    $desde = date('Y-m-d', strtotime('-12 months'));
    foreach ($stmt->fetchAll() as $l) {
        if ($l['fecha_publicacion'] >= $desde) {
            $eventos[] = ['fecha' => $l['fecha_publicacion'], 'tipo' => 'publicacion', 'titulo' => $l['nombre'], 'detalle' => null, 'codigo' => $l['codigo_externo']];
        }
        if (in_array((int) $l['codigo_estado'], ESTADOS_ADJUDICADA, true) && $l['fecha_adjudicacion'] !== null && $l['fecha_adjudicacion'] >= $desde) {
            $eventos[] = ['fecha' => $l['fecha_adjudicacion'], 'tipo' => 'adjudicacion', 'titulo' => $l['nombre'], 'codigo' => $l['codigo_externo'],
                'detalle' => null, 'ganador' => $l['ganador'], 'monto' => $l['monto_adjudicado_clp'] !== null ? (float) $l['monto_adjudicado_clp'] : null];
        }
    }
    usort($eventos, static fn (array $a, array $b): int => strcmp((string) $b['fecha'], (string) $a['fecha']));
    return array_slice($eventos, 0, $limite);
}

/** Todo lo de la página de una cuenta objetivo activa; null si el organismo no es cuenta objetivo. */
function planCuenta(int $accountId, string $codigo, ?array $puntajes = null): ?array
{
    $cuenta = cuentaPorOrganismo($accountId, $codigo);
    if ($cuenta === null || !$cuenta['activa']) {
        return null;
    }
    $puntajes ??= puntajeCuentas($accountId);
    $stmt = getDB()->prepare('SELECT j.*, u.nombre AS responsable, l.codigo_externo AS licitacion_codigo FROM tareas j
        LEFT JOIN usuarios u ON u.id = j.responsable_id AND u.account_id = j.account_id LEFT JOIN licitaciones l ON l.id = j.licitacion_id
        WHERE j.account_id = ? AND j.cuenta_id = ? ORDER BY j.fecha IS NULL, j.fecha, j.id');
    $stmt->execute([$accountId, $cuenta['id']]);
    $tareas = array_map('tiparTarea', $stmt->fetchAll());
    $silencio = ventanasSilencio($accountId, [$codigo])[$codigo] ?? [];
    $porVencer = contratosPorVencer($accountId, ['organismo' => $codigo, 'meses' => 18], 5, 0)['filas'];
    $p = $puntajes[$codigo] ?? null;
    return [
        'cuenta' => $cuenta,
        'tipo' => $p['tipo'] ?? tipoComprador($cuenta['organismo_nombre']),
        'puntaje' => $p,
        'pendientes' => array_values(array_filter($tareas, static fn (array $j): bool => $j['estado'] === 'pendiente')),
        'tareas' => $tareas,
        'silencio' => $silencio,
        'por_vencer' => $porVencer,
        'sugeridas' => tareasSugeridas($cuenta, $tareas, $silencio, $porVencer, perdidasRecientes($accountId, $codigo)),
        'linea_tiempo' => lineaTiempoCuenta($accountId, $cuenta, $tareas),
        'hechas' => count(array_filter($tareas, static fn (array $j): bool => $j['estado'] === 'hecha')),
        'avance_meta' => $cuenta['meta_monto'] && $p && $p['relacion'] !== null ? min(100, (int) round(100 * $p['relacion']['monto_12m'] / $cuenta['meta_monto'])) : null,
    ];
}
