<?php
/**
 * Tareas: lo que hay que hacer, con fecha, responsable y recordatorio. Pueden ser de una cuenta objetivo, de una
 * licitación (su carpeta de oferta) o generales; las crea y cierra el equipo desde el panel o el agente (Claude) por la
 * API. Cada cambio queda en la bitácora (actividad) con su autor y se puede deshacer. Reemplazan a las "jugadas".
 *
 *   crearTarea · actualizarTarea · tareaPorId · listarTareas · resumenTareas · agendaTareas
 *   tareasParaRecordar · marcarRecordadas · enlaceTarea · textoPlazoTarea (el contador del menú está en vistas.php)
 */

require_once __DIR__ . '/expediente.php';

const ESTADOS_TAREA = ['pendiente' => 'Pendiente', 'hecha' => 'Hecha', 'cancelada' => 'Cancelada'];
/** Vistas de la lista de tareas (pendientes por plazo, más las hechas recientes). */
const VISTAS_TAREAS = ['atrasadas' => 'Atrasadas', 'hoy' => 'Hoy', 'semana' => 'Próximos 7 días', 'despues' => 'Más adelante',
    'sin_fecha' => 'Sin fecha', 'hechas' => 'Hechas'];

const SQL_TAREAS = 'SELECT t.*, u.nombre AS responsable, c.organismo_codigo, c.organismo_nombre, l.codigo_externo AS licitacion_codigo,
        l.nombre AS licitacion_nombre, l.fecha_cierre AS licitacion_cierre, cr.nombre AS creado_por_nombre
    FROM tareas t
    LEFT JOIN usuarios u ON u.id = t.responsable_id AND u.account_id = t.account_id
    LEFT JOIN usuarios cr ON cr.id = t.creado_por AND cr.account_id = t.account_id
    LEFT JOIN cuentas_objetivo c ON c.id = t.cuenta_id AND c.account_id = t.account_id
    LEFT JOIN licitaciones l ON l.id = t.licitacion_id';

function tareaPorId(int $accountId, int $id): ?array
{
    $stmt = getDB()->prepare(SQL_TAREAS . ' WHERE t.id = ? AND t.account_id = ?');
    $stmt->execute([$id, $accountId]);
    $t = $stmt->fetch();
    return $t ? tiparTarea($t) : null;
}

/** Licitación de la tarea por código o id; null si no viene. Acotada a lo visible para la cuenta. */
function licitacionDeTarea(int $accountId, array $d): ?int
{
    require_once __DIR__ . '/licitaciones_privadas.php';
    if (!empty($d['licitacion_id'])) {
        [$vis, $paramsVis] = sqlVisibleLicitaciones($accountId);
        $stmt = getDB()->prepare('SELECT id FROM licitaciones l WHERE l.id = ? AND ' . $vis);
        $stmt->execute(array_merge([(int) $d['licitacion_id']], $paramsVis));
        return ($id = $stmt->fetchColumn()) !== false ? (int) $id : throw new InvalidArgumentException('La licitación no existe.');
    }
    return idLicitacionPorCodigo(isset($d['licitacion']) ? (string) $d['licitacion'] : null, $accountId);
}

/**
 * Nueva tarea. $d: titulo, detalle, fecha (AAAA-MM-DD), responsable_id, cuenta_id o codigo (organismo de una cuenta
 * objetivo), licitacion (código) o licitacion_id, contacto (implica contactar al organismo), hecha (registrar algo que ya
 * se hizo), tipo (interno), idempotencia. Si la licitación es de un comprador que es cuenta objetivo, la tarea queda
 * también en su cuenta. Sin responsable, queda a nombre de quien la crea (o de la persona dueña de la key de Claude).
 */
function crearTarea(int $accountId, array $d, array $autor): array
{
    $db = getDB();
    $idem = mb_substr(trim((string) ($d['idempotencia'] ?? '')), 0, 80);
    if ($idem !== '') {
        $previa = $db->prepare('SELECT id FROM tareas WHERE account_id = ? AND idempotencia = ?');
        $previa->execute([$accountId, $idem]);
        if (($id = $previa->fetchColumn()) !== false) {
            return tareaPorId($accountId, (int) $id) + ['repetida' => true];
        }
    }
    $titulo = trim((string) ($d['titulo'] ?? ''));
    $detalle = trim((string) ($d['detalle'] ?? ''));
    if ($titulo === '' || mb_strlen($titulo) > 200 || mb_strlen($detalle) > 1000) {
        throw new InvalidArgumentException('Escribe qué hay que hacer (hasta 200 caracteres; el detalle, hasta 1.000).');
    }
    $cuenta = null;
    if (!empty($d['cuenta_id'])) {
        $cuenta = cuentaActivaOError($accountId, (int) $d['cuenta_id']);
    } elseif (trim((string) ($d['codigo'] ?? '')) !== '') {
        $cuenta = cuentaPorOrganismo($accountId, trim((string) $d['codigo']));
        if ($cuenta === null || !$cuenta['activa']) {
            throw new InvalidArgumentException('Ese comprador no es una cuenta objetivo.');
        }
    }
    $licitacionId = licitacionDeTarea($accountId, $d);
    if ($cuenta === null && $licitacionId !== null) {
        $cuenta = cuentaDeLicitacion($accountId, $licitacionId);
    }
    $contacto = !empty($d['contacto']);
    $hecha = !empty($d['hecha']);
    if ($hecha && $contacto && $cuenta !== null) {
        exigirSinSilencio($accountId, $cuenta);
    }
    $responsable = array_key_exists('responsable_id', $d) && $d['responsable_id'] !== '' && $d['responsable_id'] !== null
        ? responsableValido($accountId, $d['responsable_id']) : ($cuenta['responsable_id'] ?? ($autor['usuario_id'] ?? null));
    $fecha = fechaDia($d['fecha'] ?? '') ?? ($hecha ? date('Y-m-d') : null);
    $tipo = preg_match('/^[a-z_]{1,20}$/', (string) ($d['tipo'] ?? '')) ? (string) $d['tipo'] : 'tarea';
    $db->prepare('INSERT INTO tareas (account_id, cuenta_id, licitacion_id, tipo, titulo, detalle, contacto, fecha, estado, resultado, responsable_id,
            creado_por, origen, api_key_id, cerrada_at, cerrada_por, idempotencia) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$accountId, $cuenta['id'] ?? null, $licitacionId, $tipo, $titulo, $detalle !== '' ? $detalle : null, (int) $contacto, $fecha,
            $hecha ? 'hecha' : 'pendiente', $hecha ? (trim((string) ($d['resultado'] ?? '')) ?: null) : null, $responsable, $autor['usuario_id'] ?? null,
            $autor['origen'] ?? 'panel', $autor['api_key_id'] ?? null, $hecha ? date('Y-m-d H:i:s') : null, $hecha ? ($autor['usuario_id'] ?? null) : null,
            $idem !== '' ? $idem : null]);
    $id = (int) $db->lastInsertId();
    registrarActividad($accountId, $cuenta['id'] ?? null, 'tarea', $id, $hecha ? 'registrada_hecha' : 'creada', $autor, 'titulo', null, $titulo, $licitacionId);
    $t = tareaPorId($accountId, $id);
    return $t + ['repetida' => false, 'paso_a_contacto' => $hecha && $contacto && marcarPrimerContacto($accountId, $cuenta, $autor['usuario_id'] ?? null)];
}

/**
 * Cambia estado (pendiente, hecha, cancelada), resultado, fecha, responsable, título o detalle. Cada campo cambiado
 * queda en la bitácora con su valor anterior (para deshacer).
 */
function actualizarTarea(int $accountId, int $id, array $cambios, array $autor): array
{
    $t = tareaPorId($accountId, $id) ?? throw new InvalidArgumentException('La tarea no existe.');
    $campos = [];
    if (array_key_exists('estado', $cambios) && (string) $cambios['estado'] !== $t['estado']) {
        $estado = (string) $cambios['estado'];
        if (!isset(ESTADOS_TAREA[$estado])) {
            throw new InvalidArgumentException('Estado de tarea desconocido (pendiente, hecha o cancelada).');
        }
        if ($estado === 'hecha' && $t['contacto'] && $t['cuenta_id'] !== null) {
            exigirSinSilencio($accountId, cuentaPorId($accountId, $t['cuenta_id']));
        }
        $campos['estado'] = $estado;
        $campos['cerrada_at'] = $estado === 'pendiente' ? null : date('Y-m-d H:i:s');
        $campos['cerrada_por'] = $estado === 'pendiente' ? null : ($autor['usuario_id'] ?? null);
    }
    foreach (['titulo' => 200, 'detalle' => 1000, 'resultado' => 500] as $k => $max) {
        if (array_key_exists($k, $cambios)) {
            $v = trim((string) $cambios[$k]);
            if (mb_strlen($v) > $max || ($k === 'titulo' && $v === '')) {
                throw new InvalidArgumentException($k === 'titulo' ? 'El título no puede quedar vacío (hasta 200 caracteres).' : "El campo $k puede tener hasta $max caracteres.");
            }
            $campos[$k] = $v !== '' ? $v : null;
        }
    }
    if (array_key_exists('fecha', $cambios)) {
        $campos['fecha'] = fechaDia($cambios['fecha']);
        $campos['recordatorio_at'] = null;
    }
    if (array_key_exists('responsable_id', $cambios)) {
        $campos['responsable_id'] = responsableValido($accountId, $cambios['responsable_id']);
    }
    $cambiados = array_filter($campos, static fn ($v, string $k): bool => in_array($k, ['cerrada_at', 'cerrada_por', 'recordatorio_at'], true)
        || (string) $v !== (string) $t[$k], ARRAY_FILTER_USE_BOTH);
    if ($cambiados) {
        $set = implode(', ', array_map(static fn (string $k): string => "$k = ?", array_keys($cambiados)));
        getDB()->prepare("UPDATE tareas SET $set WHERE id = ? AND account_id = ?")->execute([...array_values($cambiados), $id, $accountId]);
        foreach (array_diff_key($cambiados, ['cerrada_at' => 1, 'cerrada_por' => 1, 'recordatorio_at' => 1]) as $k => $v) {
            registrarActividad($accountId, $t['cuenta_id'], 'tarea', $id, $k === 'estado' ? (string) $v : 'cambio', $autor, $k, $t[$k], $v, $t['licitacion_id']);
        }
    }
    return tareaPorId($accountId, $id) + ['paso_a_contacto' => ($cambiados['estado'] ?? null) === 'hecha' && $t['contacto']
        && marcarPrimerContacto($accountId, $t['cuenta_id'] !== null ? cuentaPorId($accountId, $t['cuenta_id']) : null, $autor['usuario_id'] ?? null)];
}

/**
 * Tareas de la empresa. $f: vista (VISTAS_TAREAS), responsable_id, cuenta_id, licitacion_id, q, estado ('pendiente' por
 * defecto, salvo en la vista Hechas). Las pendientes salen por fecha (atrasadas primero); las hechas, las más recientes.
 */
function listarTareas(int $accountId, array $f = [], int $limite = 200): array
{
    $where = ['t.account_id = ?'];
    $params = [$accountId];
    $vista = (string) ($f['vista'] ?? '');
    if ($vista === 'hechas') {
        $where[] = "t.estado = 'hecha' AND t.cerrada_at >= NOW() - INTERVAL 30 DAY";
    } else {
        $where[] = 't.estado = ?';
        $params[] = (string) ($f['estado'] ?? 'pendiente');
        $where[] = match ($vista) {
            'atrasadas' => 't.fecha < CURDATE()',
            'hoy' => 't.fecha = CURDATE()',
            'semana' => 't.fecha > CURDATE() AND t.fecha <= CURDATE() + INTERVAL 7 DAY',
            'despues' => 't.fecha > CURDATE() + INTERVAL 7 DAY',
            'sin_fecha' => 't.fecha IS NULL',
            default => '1 = 1',
        };
    }
    // Las de cuentas archivadas no se listan (siguen en la bitácora).
    $where[] = '(t.cuenta_id IS NULL OR c.archivada_at IS NULL)';
    foreach (['responsable_id' => 't.responsable_id', 'cuenta_id' => 't.cuenta_id', 'licitacion_id' => 't.licitacion_id'] as $k => $col) {
        if (!empty($f[$k])) {
            $where[] = "$col = ?";
            $params[] = (int) $f[$k];
        }
    }
    if (trim((string) ($f['q'] ?? '')) !== '') {
        $where[] = '(t.titulo LIKE ? OR t.detalle LIKE ? OR c.organismo_nombre LIKE ? OR l.codigo_externo LIKE ?)';
        array_push($params, ...array_fill(0, 4, '%' . trim((string) $f['q']) . '%'));
    }
    $orden = $vista === 'hechas' ? 't.cerrada_at DESC, t.id DESC' : 't.fecha IS NULL, t.fecha, t.id';
    $stmt = getDB()->prepare(SQL_TAREAS . ' WHERE ' . implode(' AND ', $where) . " ORDER BY $orden LIMIT " . max(1, $limite));
    $stmt->execute($params);
    return array_map('tiparTarea', $stmt->fetchAll());
}

/** Cuántas tareas hay en cada vista (con el mismo responsable si se indica). */
function resumenTareas(int $accountId, ?int $responsableId = null): array
{
    $sql = "SELECT SUM(t.estado = 'pendiente' AND t.fecha < CURDATE()) AS atrasadas, SUM(t.estado = 'pendiente' AND t.fecha = CURDATE()) AS hoy,
            SUM(t.estado = 'pendiente' AND t.fecha > CURDATE() AND t.fecha <= CURDATE() + INTERVAL 7 DAY) AS semana,
            SUM(t.estado = 'pendiente' AND t.fecha > CURDATE() + INTERVAL 7 DAY) AS despues, SUM(t.estado = 'pendiente' AND t.fecha IS NULL) AS sin_fecha,
            SUM(t.estado = 'hecha' AND t.cerrada_at >= NOW() - INTERVAL 30 DAY) AS hechas
        FROM tareas t LEFT JOIN cuentas_objetivo c ON c.id = t.cuenta_id WHERE t.account_id = ? AND (t.cuenta_id IS NULL OR c.archivada_at IS NULL)";
    $params = [$accountId];
    if ($responsableId) {
        $sql .= ' AND t.responsable_id = ?';
        $params[] = $responsableId;
    }
    $stmt = getDB()->prepare($sql);
    $stmt->execute($params);
    return array_map('intval', $stmt->fetch() ?: []) + array_fill_keys(array_keys(VISTAS_TAREAS), 0);
}

/**
 * Agenda de tareas pendientes con fecha (hasta 30 días): atrasadas, esta semana y próximas. Las que implican contactar
 * a un organismo en ventana de silencio vienen marcadas en_pausa.
 */
function agendaTareas(int $accountId, ?int $responsableId = null): array
{
    $filas = array_values(array_filter(listarTareas($accountId, ['responsable_id' => $responsableId], 500),
        static fn (array $t): bool => $t['fecha'] !== null && $t['fecha'] <= date('Y-m-d', strtotime('+30 days'))));
    $silencio = ventanasSilencio($accountId, array_filter(array_column($filas, 'organismo_codigo')));
    $hoy = date('Y-m-d');
    $semana = date('Y-m-d', strtotime('+7 days'));
    $agenda = ['atrasadas' => [], 'semana' => [], 'proximas' => []];
    foreach ($filas as $t) {
        $t['en_pausa'] = $t['contacto'] && !empty($silencio[$t['organismo_codigo'] ?? '']);
        $agenda[$t['fecha'] < $hoy ? 'atrasadas' : ($t['fecha'] <= $semana ? 'semana' : 'proximas')][] = $t;
    }
    return $agenda;
}

/** Pendientes que vencen hoy o antes y no se recordaron hoy (Google Chat avisa una vez al día por tarea). */
function tareasParaRecordar(int $accountId): array
{
    $stmt = getDB()->prepare(SQL_TAREAS . " WHERE t.account_id = ? AND t.estado = 'pendiente' AND t.fecha <= CURDATE()
        AND (t.recordatorio_at IS NULL OR t.recordatorio_at < CURDATE()) AND (t.cuenta_id IS NULL OR c.archivada_at IS NULL) ORDER BY t.fecha, t.id LIMIT 50");
    $stmt->execute([$accountId]);
    return array_map('tiparTarea', $stmt->fetchAll());
}

function marcarRecordadas(int $accountId, array $ids): void
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if ($ids) {
        getDB()->prepare('UPDATE tareas SET recordatorio_at = NOW() WHERE account_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')
            ->execute([$accountId, ...$ids]);
    }
}

/** Página donde se trabaja una tarea: la carpeta de su licitación, su cuenta o la lista de tareas. */
function enlaceTarea(array $t): string
{
    return match (true) {
        !empty($t['licitacion_codigo']) => 'oferta.php?codigo=' . rawurlencode($t['licitacion_codigo']),
        !empty($t['organismo_codigo']) => 'plan_cuenta.php?codigo=' . rawurlencode($t['organismo_codigo']),
        default => 'tareas.php',
    };
}

/** Plazo legible de una tarea: "Atrasada 3 días", "Hoy", "Mañana", "En 5 días", "Sin fecha". */
function textoPlazoTarea(?string $fecha): string
{
    if ($fecha === null) {
        return 'Sin fecha';
    }
    $dias = (int) round((strtotime($fecha) - strtotime(date('Y-m-d'))) / 86400);
    return match (true) {
        $dias < 0 => 'Atrasada ' . abs($dias) . (abs($dias) === 1 ? ' día' : ' días'),
        $dias === 0 => 'Hoy',
        $dias === 1 => 'Mañana',
        $dias <= 14 => "En $dias días",
        default => date('d-m-Y', strtotime($fecha)),
    };
}
