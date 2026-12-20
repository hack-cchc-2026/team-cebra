<?php
/**
 * Decisiones de cada empresa sobre las licitaciones (Etapa 3: piloto comercial).
 *
 * - Relevancia (relevante / no relevante + motivo): es el feedback que calibra la afinidad.
 *   Se guarda el puntaje que tenía la licitación al decidir, para medir precisión por tramo.
 * - Seguimiento (nueva → interesa → preparando → postulada → ganada/perdida, o descartada), con responsable
 *   y pasos de preparación de la oferta. Marcar "postulada" da por hecho el ingreso de la oferta.
 * - Omisiones: licitaciones que el sistema no mostró y la empresa considera relevantes.
 * Cada cambio queda en decisiones_historial con su autor.
 */

require_once __DIR__ . '/afinidad.php';

const SEGUIMIENTO = [
    'nueva' => 'Nueva',
    'interesa' => 'Interesa',
    'preparando' => 'Preparando oferta',
    'postulada' => 'Postulada',
    'ganada' => 'Ganada',
    'perdida' => 'Perdida',
    'descartada' => 'Descartada',
];

/** Pasos para ofertar en Mercado Público (se guardan las claves completadas). */
const PASOS_PREPARACION = [
    'bases' => 'Leer bases y anexos',
    'preguntas' => 'Enviar preguntas al foro',
    'administrativos' => 'Reunir documentos administrativos',
    'tecnica' => 'Preparar la oferta técnica',
    'economica' => 'Preparar la oferta económica',
    'garantia' => 'Garantía de seriedad (si se exige)',
    'envio' => 'Ingresar la oferta en Mercado Público',
];

const MOTIVOS_NO_RELEVANTE = [
    'rubro' => 'No es nuestro rubro',
    'monto' => 'Monto fuera de rango',
    'region' => 'Región que no atendemos',
    'requisitos' => 'Requisitos que no cumplimos',
    'plazo' => 'Plazo insuficiente',
    'otro' => 'Otro motivo',
];

/**
 * Resuelve el código externo a un id. Si se pasa $accountId, acota a lo visible para la cuenta (públicas de
 * ChileCompra + privadas propias); sin cuenta solo las públicas de ChileCompra. Una privada de otra cuenta
 * devuelve null (igual que si no existiera).
 */
function licitacionIdPorCodigo(string $codigo, ?int $accountId = null): ?int
{
    require_once __DIR__ . '/licitaciones_privadas.php';
    [$vis, $paramsVis] = sqlVisibleLicitaciones($accountId);
    $stmt = getDB()->prepare('SELECT id FROM licitaciones l WHERE l.codigo_externo = ? AND ' . $vis);
    $stmt->execute(array_merge([strtoupper(trim($codigo))], $paramsVis));
    $id = $stmt->fetchColumn();
    return $id === false ? null : (int) $id;
}

function decisionDe(int $accountId, int $licitacionId): ?array
{
    $stmt = getDB()->prepare('SELECT * FROM decisiones WHERE account_id = ? AND licitacion_id = ?');
    $stmt->execute([$accountId, $licitacionId]);
    return $stmt->fetch() ?: null;
}

/**
 * Aplica cambios de relevancia, motivo, seguimiento y nota. Devuelve la decisión resultante.
 * Marcar "no relevante" deja el seguimiento en "descartada" si aún estaba en "nueva".
 */
function guardarDecision(int $accountId, int $licitacionId, ?int $usuarioId, array $cambios, string $origen = 'oportunidad'): array
{
    $db = getDB();
    $actual = decisionDe($accountId, $licitacionId) ?? [
        'relevancia' => null, 'motivo' => null, 'motivo_detalle' => null, 'seguimiento' => 'nueva', 'nota' => null,
        'preparacion' => null, 'responsable_id' => null, 'score_al_decidir' => null, 'origen' => $origen,
    ];
    $nuevo = $actual;

    if (array_key_exists('relevancia', $cambios)) {
        $relevancia = $cambios['relevancia'];
        if (!in_array($relevancia, ['relevante', 'no_relevante', null, ''], true)) {
            throw new InvalidArgumentException('Relevancia inválida');
        }
        $nuevo['relevancia'] = $relevancia ?: null;
        if ($nuevo['relevancia'] !== 'no_relevante') {
            $nuevo['motivo'] = null;
            $nuevo['motivo_detalle'] = null;
        }
        if ($nuevo['relevancia'] === 'no_relevante' && $actual['seguimiento'] === 'nueva') {
            $nuevo['seguimiento'] = 'descartada';
        }
        if ($nuevo['relevancia'] === 'relevante' && $actual['seguimiento'] === 'descartada') {
            $nuevo['seguimiento'] = 'nueva';
        }
        // Puntaje vigente al momento de decidir: base de las métricas de precisión.
        $score = $db->prepare('SELECT score FROM oportunidades WHERE account_id = ? AND licitacion_id = ?');
        $score->execute([$accountId, $licitacionId]);
        $valor = $score->fetchColumn();
        $nuevo['score_al_decidir'] = $valor === false ? ($cambios['score_al_decidir'] ?? 0) : (int) $valor;
    }
    if (array_key_exists('motivo', $cambios) && $nuevo['relevancia'] === 'no_relevante') {
        $nuevo['motivo'] = isset(MOTIVOS_NO_RELEVANTE[$cambios['motivo']]) ? $cambios['motivo'] : 'otro';
    }
    if (array_key_exists('motivo_detalle', $cambios) && $nuevo['relevancia'] === 'no_relevante') {
        $nuevo['motivo_detalle'] = mb_substr(trim((string) $cambios['motivo_detalle']), 0, 255) ?: null;
    }
    if (array_key_exists('seguimiento', $cambios)) {
        if (!isset(SEGUIMIENTO[$cambios['seguimiento']])) {
            throw new InvalidArgumentException('Estado de seguimiento inválido');
        }
        $nuevo['seguimiento'] = $cambios['seguimiento'];
    }
    if (array_key_exists('nota', $cambios)) {
        $nuevo['nota'] = mb_substr(trim((string) $cambios['nota']), 0, 5000) ?: null;
    }
    if (array_key_exists('preparacion', $cambios)) {
        $nuevo['preparacion'] = codificarPreparacion((array) $cambios['preparacion']);
    }
    // Postular implica haber ingresado la oferta; volver a evaluar o preparar implica que aún no está ingresada.
    if (array_key_exists('seguimiento', $cambios) && $nuevo['seguimiento'] !== $actual['seguimiento']) {
        $pasos = pasosPreparacion($nuevo['preparacion']);
        if ($nuevo['seguimiento'] === 'postulada') {
            $nuevo['preparacion'] = codificarPreparacion(array_merge($pasos, ['envio']));
        } elseif (in_array($nuevo['seguimiento'], ['interesa', 'preparando'], true) && in_array($actual['seguimiento'], ['postulada', 'ganada', 'perdida'], true)) {
            $nuevo['preparacion'] = codificarPreparacion(array_diff($pasos, ['envio']));
        }
    }
    if (array_key_exists('responsable_id', $cambios)) {
        $responsable = (int) $cambios['responsable_id'] ?: null;
        if ($responsable !== null) {
            $existe = $db->prepare('SELECT 1 FROM usuarios WHERE id = ? AND account_id = ? AND activo = 1');
            $existe->execute([$responsable, $accountId]);
            if (!$existe->fetchColumn()) {
                throw new InvalidArgumentException('El responsable debe ser un usuario activo de tu equipo');
            }
        }
        $nuevo['responsable_id'] = $responsable;
    }

    $db->prepare('INSERT INTO decisiones (account_id, licitacion_id, relevancia, motivo, motivo_detalle, seguimiento, nota, preparacion,
            responsable_id, origen, score_al_decidir, usuario_id)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE relevancia = VALUES(relevancia), motivo = VALUES(motivo), motivo_detalle = VALUES(motivo_detalle),
            seguimiento = VALUES(seguimiento), nota = VALUES(nota), preparacion = VALUES(preparacion), responsable_id = VALUES(responsable_id),
            score_al_decidir = VALUES(score_al_decidir), usuario_id = VALUES(usuario_id)')
        ->execute([$accountId, $licitacionId, $nuevo['relevancia'], $nuevo['motivo'], $nuevo['motivo_detalle'], $nuevo['seguimiento'],
            $nuevo['nota'], $nuevo['preparacion'], $nuevo['responsable_id'], $actual['origen'] ?? $origen, $nuevo['score_al_decidir'], $usuarioId]);

    foreach (['relevancia', 'motivo', 'seguimiento', 'nota', 'preparacion', 'responsable_id'] as $campo) {
        if ((string) ($actual[$campo] ?? '') !== (string) ($nuevo[$campo] ?? '')) {
            $db->prepare('INSERT INTO decisiones_historial (account_id, licitacion_id, usuario_id, campo, antes, despues) VALUES (?,?,?,?,?,?)')
                ->execute([$accountId, $licitacionId, $usuarioId, $campo,
                    mb_substr((string) ($actual[$campo] ?? ''), 0, 255) ?: null, mb_substr((string) ($nuevo[$campo] ?? ''), 0, 255) ?: null]);
        }
    }
    return decisionDe($accountId, $licitacionId);
}

/** Claves válidas, sin repetir y en el orden de PASOS_PREPARACION, como JSON (null si no hay ninguna). */
function codificarPreparacion(array $pasos): ?string
{
    $validos = array_values(array_intersect(array_keys(PASOS_PREPARACION), array_map('strval', $pasos)));
    return $validos ? json_encode($validos) : null;
}

function pasosPreparacion(?string $json): array
{
    $pasos = $json ? json_decode($json, true) : [];
    return is_array($pasos) ? array_values(array_intersect(array_keys(PASOS_PREPARACION), $pasos)) : [];
}

/** "Estado → Preparando oferta", "Responsable → Ana", "Preparación de la oferta → 3 de 7 pasos". */
function textoCambioDecision(array $h, array $usuarios = []): string
{
    $campos = ['relevancia' => 'Relevancia', 'motivo' => 'Motivo', 'seguimiento' => 'Estado', 'nota' => 'Nota',
        'preparacion' => 'Preparación de la oferta', 'responsable_id' => 'Responsable'];
    $valores = ['relevante' => 'Me sirve', 'no_relevante' => 'No aplica'] + SEGUIMIENTO + MOTIVOS_NO_RELEVANTE;
    $valor = match ($h['campo']) {
        'nota' => 'actualizada',
        'preparacion' => count(pasosPreparacion($h['despues'])) . ' de ' . count(PASOS_PREPARACION) . ' pasos',
        'responsable_id' => $h['despues'] ? ($usuarios[$h['despues']] ?? 'otra persona') : 'sin responsable',
        default => $valores[$h['despues']] ?? ($h['despues'] ?? '—'),
    };
    return ($campos[$h['campo']] ?? $h['campo']) . ' → ' . $valor;
}

function historialDecision(int $accountId, int $licitacionId): array
{
    $stmt = getDB()->prepare('SELECT h.campo, h.antes, h.despues, h.created_at, u.nombre AS usuario
        FROM decisiones_historial h LEFT JOIN usuarios u ON u.id = h.usuario_id
        WHERE h.account_id = ? AND h.licitacion_id = ? ORDER BY h.id DESC LIMIT 30');
    $stmt->execute([$accountId, $licitacionId]);
    return $stmt->fetchAll();
}

/**
 * Omisión: una licitación que el sistema no mostró y la empresa considera relevante.
 * Si no está indexada, se pide a la cola (sin llamar a ChileCompra en línea).
 */
function reportarOmision(int $accountId, string $codigo, ?int $usuarioId): array
{
    $codigo = strtoupper(trim($codigo));
    if (!preg_match('/^[A-Z0-9][A-Z0-9\-]{2,39}$/', $codigo)) {
        throw new InvalidArgumentException('Código inválido');
    }
    $id = licitacionIdPorCodigo($codigo);
    if ($id === null) {
        require_once __DIR__ . '/cola.php';
        encolarTrabajo('detalle', $codigo, 0, 'usuario', $accountId);
        return ['estado' => 'solicitada', 'mensaje' => 'La licitación no está en el índice; se pidió su actualización. Vuelve a reportarla mañana.'];
    }
    $analisis = analizarLicitacionParaCuenta($accountId, $codigo);
    $score = (int) ($analisis['afinidad']['score'] ?? 0);
    guardarDecision($accountId, $id, $usuarioId, ['relevancia' => 'relevante', 'score_al_decidir' => $score], 'omision');
    getDB()->prepare("UPDATE decisiones SET origen = 'omision' WHERE account_id = ? AND licitacion_id = ? AND origen <> 'omision'")
        ->execute([$accountId, $id]);
    return ['estado' => 'registrada', 'score' => $score, 'mensaje' => "Omisión registrada. Con el perfil actual obtiene $score puntos."];
}

/** Métricas para calibrar: precisión por tramo de puntaje, motivos y omisiones. */
function metricasCalibracion(int $accountId): array
{
    $db = getDB();
    $tramos = $db->prepare("SELECT CASE WHEN score_al_decidir >= 70 THEN '70-100' WHEN score_al_decidir >= 50 THEN '50-69' ELSE '0-49' END AS tramo,
            SUM(relevancia = 'relevante') AS relevantes, SUM(relevancia = 'no_relevante') AS no_relevantes
        FROM decisiones WHERE account_id = ? AND relevancia IS NOT NULL AND origen <> 'omision' GROUP BY tramo");
    $tramos->execute([$accountId]);
    $porTramo = [];
    foreach ($tramos->fetchAll() as $t) {
        $total = (int) $t['relevantes'] + (int) $t['no_relevantes'];
        $porTramo[$t['tramo']] = ['relevantes' => (int) $t['relevantes'], 'no_relevantes' => (int) $t['no_relevantes'],
            'precision' => $total ? (int) round(100 * $t['relevantes'] / $total) : null];
    }
    $motivos = $db->prepare("SELECT motivo, COUNT(*) n FROM decisiones WHERE account_id = ? AND relevancia = 'no_relevante' GROUP BY motivo ORDER BY n DESC");
    $motivos->execute([$accountId]);
    $omisiones = $db->prepare("SELECT l.codigo_externo, l.nombre, d.score_al_decidir, d.created_at FROM decisiones d
        JOIN licitaciones l ON l.id = d.licitacion_id WHERE d.account_id = ? AND d.origen = 'omision' ORDER BY d.created_at DESC LIMIT 20");
    $omisiones->execute([$accountId]);
    $revisadas = $db->prepare("SELECT COUNT(*) FROM decisiones WHERE account_id = ? AND relevancia IS NOT NULL AND origen <> 'omision'");
    $revisadas->execute([$accountId]);
    return [
        'revisadas' => (int) $revisadas->fetchColumn(),
        'por_tramo' => $porTramo,
        'motivos' => $motivos->fetchAll(),
        'omisiones' => $omisiones->fetchAll(),
    ];
}
