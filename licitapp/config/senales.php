<?php
/**
 * Señales (Fase B, ABM): negocio probable antes de que exista la licitación; es la primera etapa del seguimiento.
 * Salen solas de los contratos por vencer de las cuentas objetivo o las crea el equipo. Cuando el organismo publica
 * una licitación de tu rubro que puede ser la esperada, la señal la muestra ("¿es esta?") y al confirmarla pasa a
 * "Interesa" con origen "señal" (así se mide cuánto negocio se vio antes de publicarse).
 *
 *   sincronizarSenales($id)    una señal por contrato por vencer de cada cuenta objetivo (nunca repite ni revive descartadas)
 *   crearSenal                 a mano (organismo y qué se espera) o desde un contrato por vencer
 *   senalesAbiertas($id)       abiertas, de la más próxima a la más lejana, con su posible licitación publicada
 *   convertirSenal             la licitación pasa a "Interesa" y la señal queda convertida
 *   cambiarEstadoSenal         descartar o reabrir
 */

require_once __DIR__ . '/cuentas.php';

/**
 * ¿Las señales se muestran como primera columna («Señal · Antes de publicarse») del tablero de Seguimiento?
 * Desde el 20-12-2026, no (decisión del dueño): el pipeline empieza en Interesa. Las señales siguen existiendo y se
 * trabajan en el Plan de cuenta (confirmar «es esta» o descartar), en Contratos por vencer y en la agenda diaria.
 * Para volver a mostrar la columna, cambiar a true (no hay datos que migrar: las señales viven en su propia tabla).
 */
const SENALES_EN_SEGUIMIENTO = false;

/** Contratos de cuentas objetivo que terminan dentro de 9 meses (o vencieron hace hasta 2) generan señal. */
const MESES_SENAL_CONTRATO = 9;
/** La licitación que materializa una señal se publica, a lo más, unos 8 meses antes del fin del contrato. */
const MESES_ANTICIPO_RELICITACION = 8;

function tiparSenal(array $s): array
{
    foreach (['id', 'account_id'] as $k) {
        $s[$k] = (int) $s[$k];
    }
    foreach (['licitacion_origen_id', 'licitacion_id', 'responsable_id'] as $k) {
        $s[$k] = $s[$k] !== null ? (int) $s[$k] : null;
    }
    $s['monto_referencia'] = $s['monto_referencia'] !== null ? (float) $s['monto_referencia'] : null;
    return $s;
}

function senalPorId(int $accountId, int $id): ?array
{
    $stmt = getDB()->prepare('SELECT * FROM senales WHERE id = ? AND account_id = ?');
    $stmt->execute([$id, $accountId]);
    $s = $stmt->fetch();
    return $s ? tiparSenal($s) : null;
}

/** Inserta la señal de un contrato por vencer (fila de contratosPorVencer); false si ya existía. */
function insertarSenalContrato(int $accountId, array $v, ?int $responsableId, ?int $usuarioId = null): bool
{
    $stmt = getDB()->prepare("INSERT IGNORE INTO senales (account_id, organismo_codigo, organismo_nombre, origen, licitacion_origen_id, titulo,
            fecha_estimada, monto_referencia, responsable_id, creado_por) VALUES (?,?,?,'contrato',?,?,?,?,?,?)");
    $stmt->execute([$accountId, $v['organismo_codigo'], mb_substr((string) $v['organismo_nombre'], 0, 255), (int) $v['id'],
        mb_substr((string) $v['nombre'], 0, 255), date('Y-m-d', strtotime($v['fin'])),
        $v['monto_adjudicado_clp'] !== null ? (float) $v['monto_adjudicado_clp'] : null, $responsableId, $usuarioId]);
    return $stmt->rowCount() > 0;
}

/** Crea las señales de los contratos por vencer de las cuentas objetivo activas. Devuelve cuántas nuevas. */
function sincronizarSenales(int $accountId, ?string $soloOrganismo = null): int
{
    $sql = 'SELECT organismo_codigo, responsable_id FROM cuentas_objetivo WHERE account_id = ? AND archivada_at IS NULL';
    $params = [$accountId];
    if ($soloOrganismo !== null) {
        $sql .= ' AND organismo_codigo = ?';
        $params[] = $soloOrganismo;
    }
    $stmt = getDB()->prepare($sql);
    $stmt->execute($params);
    $nuevas = 0;
    foreach ($stmt->fetchAll() as $c) {
        foreach (contratosPorVencer($accountId, ['organismo' => $c['organismo_codigo'], 'meses' => MESES_SENAL_CONTRATO], 50, 0)['filas'] as $v) {
            $nuevas += insertarSenalContrato($accountId, $v, $c['responsable_id'] !== null ? (int) $c['responsable_id'] : null) ? 1 : 0;
        }
    }
    return $nuevas;
}

function sincronizarSenalesTodas(): array
{
    $cuentas = getDB()->query("SELECT DISTINCT c.account_id FROM cuentas_objetivo c JOIN accounts a ON a.id = c.account_id
        WHERE a.estado = 'activa' AND c.archivada_at IS NULL")->fetchAll(PDO::FETCH_COLUMN);
    $r = [];
    foreach ($cuentas as $id) {
        $r[(int) $id] = sincronizarSenales((int) $id);
    }
    return $r;
}

/**
 * Crea una señal. Desde un contrato: $d['contrato'] = código de la licitación adjudicada (si ya había una señal de
 * ese contrato, la devuelve; si estaba descartada, la reabre). A mano: organismo, titulo, fecha_estimada, monto,
 * responsable_id y nota.
 */
/** Deja en la bitácora de la cuenta (si el organismo es cuenta objetivo) lo que pasó con una señal. */
function actividadSenal(int $accountId, ?array $s, string $accion, ?int $usuarioId): void
{
    if ($s === null) {
        return;
    }
    $cuenta = cuentaPorOrganismo($accountId, (string) $s['organismo_codigo']);
    registrarActividad($accountId, $cuenta['id'] ?? null, 'senal', $s['id'], $accion, autorUsuario($usuarioId), 'titulo', null, $s['titulo']);
}

function crearSenal(int $accountId, array $d, ?int $usuarioId = null): array
{
    $db = getDB();
    if (trim((string) ($d['contrato'] ?? '')) !== '') {
        $stmt = $db->prepare('SELECT l.id, l.nombre, l.organismo_codigo, l.organismo_nombre, l.monto_adjudicado_clp, ' . SQL_FIN_CONTRATO . ' AS fin
            FROM licitaciones l WHERE l.codigo_externo = ? AND l.origen = \'chilecompra\' AND ' . SQL_ADJUDICADA . ' AND l.duracion_meses IS NOT NULL AND l.fecha_adjudicacion IS NOT NULL');
        $stmt->execute([trim((string) $d['contrato'])]);
        $v = $stmt->fetch();
        if (!$v || $v['organismo_codigo'] === null) {
            throw new InvalidArgumentException('Ese contrato no está adjudicado o no informa su duración.');
        }
        $cuenta = cuentaPorOrganismo($accountId, $v['organismo_codigo']);
        insertarSenalContrato($accountId, $v, $cuenta && $cuenta['activa'] ? $cuenta['responsable_id'] : null, $usuarioId);
        $db->prepare("UPDATE senales SET estado = 'abierta', cerrada_at = NULL WHERE account_id = ? AND licitacion_origen_id = ? AND estado = 'descartada'")
            ->execute([$accountId, (int) $v['id']]);
        $id = $db->prepare('SELECT id FROM senales WHERE account_id = ? AND licitacion_origen_id = ?');
        $id->execute([$accountId, (int) $v['id']]);
        $s = senalPorId($accountId, (int) $id->fetchColumn());
        actividadSenal($accountId, $s, 'creada', $usuarioId);
        return $s;
    }
    $codigo = mb_substr(trim((string) ($d['organismo'] ?? '')), 0, 20);
    $nombre = $codigo !== '' ? nombreOrganismo($codigo) : null;
    if ($nombre === null) {
        throw new InvalidArgumentException('Elige un comprador del índice.');
    }
    $titulo = trim((string) ($d['titulo'] ?? ''));
    $nota = trim((string) ($d['nota'] ?? ''));
    if ($titulo === '' || mb_strlen($titulo) > 255 || mb_strlen($nota) > 500) {
        throw new InvalidArgumentException('Describe qué esperas que compre (hasta 255 caracteres; la nota, hasta 500).');
    }
    $db->prepare("INSERT INTO senales (account_id, organismo_codigo, organismo_nombre, origen, titulo, fecha_estimada, monto_referencia, responsable_id, nota, creado_por)
        VALUES (?,?,?,'manual',?,?,?,?,?,?)")->execute([$accountId, $codigo, mb_substr($nombre, 0, 255), $titulo, fechaDia($d['fecha_estimada'] ?? ''),
            montoDesdeTexto($d['monto'] ?? ''), responsableValido($accountId, $d['responsable_id'] ?? null), $nota !== '' ? $nota : null, $usuarioId]);
    $s = senalPorId($accountId, (int) $db->lastInsertId());
    actividadSenal($accountId, $s, 'creada', $usuarioId);
    return $s;
}

/**
 * Señales abiertas, la fecha más próxima primero, con el contrato de origen (y quién lo tiene) y la posible licitación
 * publicada: del rubro, del mismo organismo, posterior al contrato (o a la señal, si es manual) y no descartada.
 */
function senalesAbiertas(int $accountId, ?string $organismo = null): array
{
    $sql = "SELECT s.*, u.nombre AS responsable, lo.codigo_externo AS contrato_codigo,
            (SELECT COALESCE(p.nombre, p.razon_social) FROM ofertas o JOIN proveedores p ON p.id = o.proveedor_id
                WHERE o.licitacion_id = s.licitacion_origen_id AND o.lineas_ganadas > 0 ORDER BY o.total_adjudicado_clp DESC LIMIT 1) AS incumbente,
            (SELECT l2.id FROM mercado_cuenta m2 JOIN licitaciones l2 ON l2.id = m2.licitacion_id
                LEFT JOIN decisiones d2 ON d2.account_id = m2.account_id AND d2.licitacion_id = l2.id
                WHERE m2.account_id = s.account_id AND l2.organismo_codigo = s.organismo_codigo AND l2.id <> COALESCE(s.licitacion_origen_id, 0)
                  AND l2.fecha_publicacion > COALESCE(lo.fecha_adjudicacion, DATE(s.created_at) - INTERVAL 30 DAY)
                  AND (s.fecha_estimada IS NULL OR l2.fecha_publicacion >= s.fecha_estimada - INTERVAL " . MESES_ANTICIPO_RELICITACION . " MONTH)
                  AND (d2.seguimiento IS NULL OR d2.seguimiento NOT IN ('descartada', 'perdida'))
                  AND (d2.relevancia IS NULL OR d2.relevancia <> 'no_relevante')
                ORDER BY l2.fecha_publicacion DESC LIMIT 1) AS candidata_id
        FROM senales s
        LEFT JOIN licitaciones lo ON lo.id = s.licitacion_origen_id
        LEFT JOIN usuarios u ON u.id = s.responsable_id AND u.account_id = s.account_id
        WHERE s.account_id = ? AND s.estado = 'abierta'";
    $params = [$accountId];
    if ($organismo !== null) {
        $sql .= ' AND s.organismo_codigo = ?';
        $params[] = $organismo;
    }
    $stmt = getDB()->prepare($sql . ' ORDER BY s.fecha_estimada IS NULL, s.fecha_estimada, s.id');
    $stmt->execute($params);
    $senales = array_map('tiparSenal', $stmt->fetchAll());
    $ids = array_values(array_unique(array_filter(array_map(static fn (array $s): ?int => $s['candidata_id'] !== null ? (int) $s['candidata_id'] : null, $senales))));
    $candidatas = [];
    if ($ids) {
        $c = getDB()->prepare('SELECT l.id, l.codigo_externo, l.nombre, l.fecha_publicacion, l.fecha_cierre, ' . SQL_ACTIVA . ' AS abierta, d.seguimiento
            FROM licitaciones l LEFT JOIN decisiones d ON d.account_id = ? AND d.licitacion_id = l.id
            WHERE l.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $c->execute([$accountId, ...$ids]);
        foreach ($c->fetchAll() as $l) {
            $l['abierta'] = (bool) $l['abierta'];
            $candidatas[(int) $l['id']] = $l;
        }
    }
    foreach ($senales as &$s) {
        $s['candidata'] = $s['candidata_id'] !== null ? ($candidatas[(int) $s['candidata_id']] ?? null) : null;
        unset($s['candidata_id']);
    }
    return $senales;
}

/** Totales para el tablero: abiertas, cuántas ya tienen licitación publicada y cuántas oportunidades nacieron de una señal. */
function resumenSenales(int $accountId, array $abiertas): array
{
    $stmt = getDB()->prepare("SELECT COUNT(*) FROM decisiones WHERE account_id = ? AND origen = 'senal'");
    $stmt->execute([$accountId]);
    return ['abiertas' => count($abiertas), 'publicadas' => count(array_filter($abiertas, static fn (array $s): bool => $s['candidata'] !== null)),
        'convertidas' => (int) $stmt->fetchColumn()];
}

/**
 * La licitación publicada pasa a "Interesa" (si no estaba ya más adelante en el seguimiento), con el responsable de la
 * señal y origen "señal"; la señal queda convertida y enlazada a ella.
 */
function convertirSenal(int $accountId, int $senalId, string $codigo, ?int $usuarioId = null): array
{
    $s = senalPorId($accountId, $senalId);
    if ($s === null || $s['estado'] !== 'abierta') {
        throw new InvalidArgumentException('La señal no existe o ya está cerrada.');
    }
    $licitacionId = licitacionIdPorCodigo(trim($codigo));
    if ($licitacionId === null) {
        throw new InvalidArgumentException('No encontramos esa licitación.');
    }
    $actual = decisionDe($accountId, $licitacionId);
    $cambios = [];
    if ($actual === null || in_array($actual['seguimiento'], ['nueva', 'descartada'], true)) {
        $cambios['seguimiento'] = 'interesa';
        if ($actual === null || $actual['relevancia'] === 'no_relevante') {
            $cambios['relevancia'] = 'relevante';
        }
    }
    if ($s['responsable_id'] !== null && isset(usuariosDeCuenta($accountId)[$s['responsable_id']]) && ($actual['responsable_id'] ?? null) === null) {
        $cambios['responsable_id'] = $s['responsable_id'];
    }
    if ($cambios) {
        guardarDecision($accountId, $licitacionId, $usuarioId, $cambios, 'senal');
    }
    $db = getDB();
    $db->prepare("UPDATE decisiones SET origen = 'senal' WHERE account_id = ? AND licitacion_id = ? AND origen <> 'omision'")->execute([$accountId, $licitacionId]);
    $db->prepare("UPDATE senales SET estado = 'convertida', licitacion_id = ?, cerrada_at = NOW() WHERE id = ? AND account_id = ?")
        ->execute([$licitacionId, $senalId, $accountId]);
    $s = senalPorId($accountId, $senalId);
    actividadSenal($accountId, $s, 'convertida', $usuarioId);
    return $s;
}

/** Descartar ('descartada') o reabrir ('abierta') una señal. */
function cambiarEstadoSenal(int $accountId, int $senalId, string $estado, ?int $usuarioId = null): array
{
    $s = senalPorId($accountId, $senalId);
    if ($s === null || !in_array($estado, ['abierta', 'descartada'], true)) {
        throw new InvalidArgumentException('Señal o estado inválido.');
    }
    getDB()->prepare('UPDATE senales SET estado = ?, cerrada_at = ' . ($estado === 'abierta' ? 'NULL' : 'NOW()') . ', licitacion_id = NULL WHERE id = ? AND account_id = ?')
        ->execute([$estado, $senalId, $accountId]);
    $s = senalPorId($accountId, $senalId);
    actividadSenal($accountId, $s, $estado === 'abierta' ? 'reabierta' : 'descartada', $usuarioId);
    return $s;
}

/** Señales por contrato de origen: [licitacion_origen_id => estado] (para marcar los contratos que ya se siguen). */
function senalesPorContrato(int $accountId): array
{
    $stmt = getDB()->prepare('SELECT licitacion_origen_id, estado FROM senales WHERE account_id = ? AND licitacion_origen_id IS NOT NULL');
    $stmt->execute([$accountId]);
    return array_column($stmt->fetchAll(), 'estado', 'licitacion_origen_id');
}
