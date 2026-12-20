<?php
/**
 * Carpeta de oferta de una licitación: lo que el equipo o el agente (Claude) sacan de las bases y van completando.
 *   · Datos: resumen de las bases, recomendación (postular, revisar, no postular) con su motivo, monto a ofertar y
 *     garantía de seriedad (monto y vencimiento).
 *   · Ítems: requisitos (excluyentes o no, con estado y el documento que los acredita), criterios de evaluación
 *     (ponderación y autoevaluación), fechas clave y riesgos; cada uno con la cita de dónde sale (archivo, página, texto).
 *   · Estado en Seguimiento: postulada, ganada y perdida exigen confirmación explícita.
 * Todo cambio queda en la bitácora (actividad, con licitacion_id) y se puede deshacer (deshacerActividad).
 */

require_once __DIR__ . '/tareas.php';
require_once __DIR__ . '/decisiones.php';

const RECOMENDACIONES_OFERTA = ['postular' => 'Postular', 'revisar' => 'Revisar antes de decidir', 'no_postular' => 'No postular'];
const CLASES_ITEM_OFERTA = ['requisito' => 'Requisitos', 'criterio' => 'Criterios de evaluación', 'fecha' => 'Fechas clave', 'riesgo' => 'Riesgos'];
const TIPOS_ITEM_OFERTA = [
    'requisito' => ['administrativo' => 'Administrativo', 'tecnico' => 'Técnico', 'economico' => 'Económico', 'garantia' => 'Garantía', 'otro' => 'Otro'],
    'fecha' => ['preguntas' => 'Plazo de preguntas (foro)', 'respuestas' => 'Publicación de respuestas', 'visita' => 'Visita a terreno',
        'garantia' => 'Entrega de garantía', 'cierre' => 'Cierre de ofertas', 'apertura' => 'Apertura de ofertas', 'adjudicacion' => 'Adjudicación estimada', 'otra' => 'Otra fecha'],
    'riesgo' => ['alto' => 'Alto', 'medio' => 'Medio', 'bajo' => 'Bajo'],
    'criterio' => [],
];
const ESTADOS_ITEM_OFERTA = ['pendiente' => 'Pendiente', 'listo' => 'Listo', 'no_aplica' => 'No aplica'];
/** Estados que cierran el ciclo de una oferta: el agente los cambia solo con confirmación explícita de la persona. */
const ETAPAS_CON_CONFIRMACION = ['postulada', 'ganada', 'perdida'];
/** Días de anticipación con que una fecha clave entra en los recordatorios. */
const DIAS_AVISO_FECHA_CLAVE = 3;

/** La licitación de la carpeta (por código), con su estado en Seguimiento. Error si no está en el índice. */
function licitacionDeOferta(int $accountId, string $codigo): array
{
    $stmt = getDB()->prepare('SELECT l.id, l.codigo_externo, l.nombre, l.organismo_codigo, l.organismo_nombre, l.fecha_publicacion, l.fecha_cierre,
            l.monto_estimado, l.moneda, l.estado, l.codigo_estado, l.criterios_evaluacion, d.seguimiento, d.responsable_id, d.nota, u.nombre AS responsable
        FROM licitaciones l LEFT JOIN decisiones d ON d.account_id = ? AND d.licitacion_id = l.id
        LEFT JOIN usuarios u ON u.id = d.responsable_id AND u.account_id = d.account_id WHERE l.codigo_externo = ?');
    $stmt->execute([$accountId, strtoupper(trim($codigo))]);
    $l = $stmt->fetch();
    if (!$l) {
        throw new InvalidArgumentException("La licitación $codigo no está en el índice.");
    }
    $l['id'] = (int) $l['id'];
    $l['seguimiento'] ??= 'nueva';
    return $l;
}

/** La deja en Seguimiento (Interesa) si aún no estaba: trabajar su carpeta es seguirla. */
function asegurarSeguimiento(int $accountId, int $licitacionId, array $autor): void
{
    $d = decisionDe($accountId, $licitacionId);
    if ($d === null || in_array($d['seguimiento'], ['nueva', 'descartada'], true)) {
        guardarDecision($accountId, $licitacionId, $autor['usuario_id'] ?? null, ['relevancia' => 'relevante', 'seguimiento' => 'interesa']);
        registrarActividad($accountId, cuentaDeLicitacion($accountId, $licitacionId)['id'] ?? null, 'licitacion', $licitacionId, 'cambio', $autor,
            'seguimiento', $d['seguimiento'] ?? 'nueva', 'interesa', $licitacionId);
    }
}

function ofertaDe(int $accountId, int $licitacionId): array
{
    $stmt = getDB()->prepare('SELECT * FROM oferta_datos WHERE account_id = ? AND licitacion_id = ?');
    $stmt->execute([$accountId, $licitacionId]);
    return $stmt->fetch() ?: ['account_id' => $accountId, 'licitacion_id' => $licitacionId, 'resumen' => null, 'recomendacion' => null,
        'recomendacion_motivo' => null, 'monto_oferta' => null, 'garantia_seriedad_monto' => null, 'garantia_seriedad_vence' => null, 'updated_at' => null];
}

/**
 * Guarda los datos que vengan (resumen, recomendacion, recomendacion_motivo, monto_oferta, garantia_seriedad_monto,
 * garantia_seriedad_vence); cada campo cambiado queda en la bitácora con su valor anterior.
 */
function guardarDatosOferta(int $accountId, int $licitacionId, array $d, array $autor): array
{
    $actual = ofertaDe($accountId, $licitacionId);
    $campos = [];
    if (array_key_exists('resumen', $d)) {
        $v = trim((string) $d['resumen']);
        $campos['resumen'] = mb_strlen($v) > 20000 ? throw new InvalidArgumentException('El resumen puede tener hasta 20.000 caracteres.') : ($v !== '' ? $v : null);
    }
    if (array_key_exists('recomendacion', $d)) {
        $v = (string) $d['recomendacion'];
        $campos['recomendacion'] = $v === '' ? null : (isset(RECOMENDACIONES_OFERTA[$v]) ? $v
            : throw new InvalidArgumentException('Recomendación: postular, revisar o no_postular.'));
    }
    if (array_key_exists('recomendacion_motivo', $d)) {
        $v = trim((string) $d['recomendacion_motivo']);
        $campos['recomendacion_motivo'] = mb_strlen($v) > 1000 ? throw new InvalidArgumentException('El motivo puede tener hasta 1.000 caracteres.') : ($v !== '' ? $v : null);
    }
    foreach (['monto_oferta', 'garantia_seriedad_monto'] as $k) {
        if (array_key_exists($k, $d)) {
            $campos[$k] = montoDesdeTexto(is_float($d[$k]) || is_int($d[$k]) ? (string) round($d[$k]) : $d[$k]);
        }
    }
    if (array_key_exists('garantia_seriedad_vence', $d)) {
        $campos['garantia_seriedad_vence'] = fechaDia($d['garantia_seriedad_vence']);
    }
    $cambiados = array_filter($campos, static fn ($v, string $k): bool => (string) $v !== (string) ($actual[$k] ?? ''), ARRAY_FILTER_USE_BOTH);
    if (!$cambiados) {
        return $actual;
    }
    asegurarSeguimiento($accountId, $licitacionId, $autor);
    $todos = array_merge(array_intersect_key($actual, array_flip(['resumen', 'recomendacion', 'recomendacion_motivo', 'monto_oferta', 'garantia_seriedad_monto',
        'garantia_seriedad_vence'])), $cambiados);
    getDB()->prepare('INSERT INTO oferta_datos (account_id, licitacion_id, resumen, recomendacion, recomendacion_motivo, monto_oferta, garantia_seriedad_monto,
            garantia_seriedad_vence, actualizado_por) VALUES (?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE resumen = VALUES(resumen), recomendacion = VALUES(recomendacion), recomendacion_motivo = VALUES(recomendacion_motivo),
            monto_oferta = VALUES(monto_oferta), garantia_seriedad_monto = VALUES(garantia_seriedad_monto), garantia_seriedad_vence = VALUES(garantia_seriedad_vence),
            actualizado_por = VALUES(actualizado_por)')
        ->execute([$accountId, $licitacionId, $todos['resumen'], $todos['recomendacion'], $todos['recomendacion_motivo'], $todos['monto_oferta'],
            $todos['garantia_seriedad_monto'], $todos['garantia_seriedad_vence'], $autor['usuario_id'] ?? null]);
    $cuentaId = cuentaDeLicitacion($accountId, $licitacionId)['id'] ?? null;
    foreach ($cambiados as $k => $v) {
        registrarActividad($accountId, $cuentaId, 'oferta', $licitacionId, 'cambio', $autor, $k, $actual[$k] ?? null, $v, $licitacionId);
    }
    return ofertaDe($accountId, $licitacionId);
}

/* ------------------------------------------------------------------ ítems */

function tiparItemOferta(array $i): array
{
    foreach (['id', 'account_id', 'licitacion_id', 'orden'] as $k) {
        $i[$k] = (int) $i[$k];
    }
    foreach (['responsable_id', 'tarea_id', 'documento_id'] as $k) {
        $i[$k] = $i[$k] !== null ? (int) $i[$k] : null;
    }
    $i['excluyente'] = (bool) $i['excluyente'];
    foreach (['ponderacion', 'autoevaluacion'] as $k) {
        $i[$k] = $i[$k] !== null ? (float) $i[$k] : null;
    }
    $i['anulado'] = $i['anulado_at'] !== null;
    return $i;
}

const SQL_ITEMS_OFERTA = 'SELECT i.*, u.nombre AS responsable, d.nombre AS documento_nombre, t.estado AS tarea_estado
    FROM oferta_items i LEFT JOIN usuarios u ON u.id = i.responsable_id AND u.account_id = i.account_id
    LEFT JOIN cuenta_documentos d ON d.id = i.documento_id AND d.account_id = i.account_id
    LEFT JOIN tareas t ON t.id = i.tarea_id AND t.account_id = i.account_id';

function itemOfertaPorId(int $accountId, int $id): ?array
{
    $stmt = getDB()->prepare(SQL_ITEMS_OFERTA . ' WHERE i.id = ? AND i.account_id = ?');
    $stmt->execute([$id, $accountId]);
    $i = $stmt->fetch();
    return $i ? tiparItemOferta($i) : null;
}

/** Ítems de la carpeta, por clase y orden (las fechas, por fecha). Los anulados solo si se piden. */
function itemsOferta(int $accountId, int $licitacionId, ?string $clase = null, bool $conAnulados = false): array
{
    $stmt = getDB()->prepare(SQL_ITEMS_OFERTA . ' WHERE i.account_id = ? AND i.licitacion_id = ?' . ($clase ? ' AND i.clase = ?' : '')
        . ($conAnulados ? '' : ' AND i.anulado_at IS NULL') . " ORDER BY FIELD(i.clase, 'requisito', 'criterio', 'fecha', 'riesgo'), i.fecha IS NULL, i.fecha, i.orden, i.id");
    $stmt->execute($clase ? [$accountId, $licitacionId, $clase] : [$accountId, $licitacionId]);
    return array_map('tiparItemOferta', $stmt->fetchAll());
}

/** "2026-10-20", "2026-10-20 15:00" o "2026-10-20T15:00" → DATETIME (las fechas clave pueden ser futuras). */
function fechaHoraOferta(mixed $valor): ?string
{
    $valor = trim(str_replace('T', ' ', (string) $valor));
    if ($valor === '') {
        return null;
    }
    foreach (['!Y-m-d H:i:s', '!Y-m-d H:i', '!Y-m-d'] as $formato) {
        $d = DateTime::createFromFormat($formato, $valor);
        if ($d && $d->format(substr($formato, 1)) === $valor && $valor >= '2000-01-01' && $valor <= '2100-12-31') {
            return $d->format('Y-m-d H:i:s');
        }
    }
    throw new InvalidArgumentException('Fecha no válida (AAAA-MM-DD y, opcional, HH:MM).');
}

/** Valida y normaliza un ítem según su clase. $actual: el ítem a editar (solo cambian los campos que vienen). */
function datosItemOferta(int $accountId, int $licitacionId, array $d, array $actual = []): array
{
    $clase = (string) ($d['clase'] ?? $actual['clase'] ?? '');
    if (!isset(CLASES_ITEM_OFERTA[$clase])) {
        throw new InvalidArgumentException('Clase de ítem: requisito, criterio, fecha o riesgo.');
    }
    $tiene = static fn (string $k): bool => array_key_exists($k, $d);
    $r = ['clase' => $clase];
    if ($tiene('titulo') || !$actual) {
        $titulo = trim((string) ($d['titulo'] ?? ''));
        if ($titulo === '' || mb_strlen($titulo) > 300) {
            throw new InvalidArgumentException('Cada ítem necesita un título (hasta 300 caracteres).');
        }
        $r['titulo'] = $titulo;
    }
    if ($tiene('detalle')) {
        $v = trim((string) $d['detalle']);
        $r['detalle'] = mb_strlen($v) > 5000 ? throw new InvalidArgumentException('El detalle puede tener hasta 5.000 caracteres.') : ($v !== '' ? $v : null);
    }
    if ($tiene('tipo')) {
        $v = (string) $d['tipo'];
        $r['tipo'] = $v === '' ? null : (isset(TIPOS_ITEM_OFERTA[$clase][$v]) ? $v
            : throw new InvalidArgumentException("Tipo de $clase desconocido. Opciones: " . implode(', ', array_keys(TIPOS_ITEM_OFERTA[$clase])) . '.'));
    }
    if ($tiene('excluyente')) {
        $r['excluyente'] = (int) !empty($d['excluyente']);
    }
    foreach (['ponderacion', 'autoevaluacion'] as $k) {
        if ($tiene($k)) {
            $v = $d[$k] === null || $d[$k] === '' ? null : (float) str_replace(',', '.', (string) $d[$k]);
            if ($v !== null && ($v < 0 || $v > 100)) {
                throw new InvalidArgumentException('La ponderación y la autoevaluación van de 0 a 100.');
            }
            $r[$k] = $v;
        }
    }
    if ($tiene('fecha')) {
        $r['fecha'] = fechaHoraOferta($d['fecha']);
        $r['recordatorio_at'] = null;
    }
    if ($tiene('estado')) {
        $v = (string) $d['estado'];
        $r['estado'] = isset(ESTADOS_ITEM_OFERTA[$v]) ? $v : throw new InvalidArgumentException('Estado: pendiente, listo o no_aplica.');
    }
    foreach (['fuente_archivo' => 200, 'fuente_pagina' => 20, 'fuente_cita' => 500] as $k => $max) {
        if ($tiene($k)) {
            $v = trim((string) $d[$k]);
            $r[$k] = $v !== '' ? mb_substr($v, 0, $max) : null;
        }
    }
    if ($tiene('responsable_id')) {
        $r['responsable_id'] = responsableValido($accountId, $d['responsable_id']);
    }
    if ($tiene('documento_id')) {
        $doc = (int) $d['documento_id'] ? documentoPorId($accountId, (int) $d['documento_id']) : null;
        if ((int) $d['documento_id'] && ($doc === null || $doc['licitacion_id'] !== $licitacionId)) {
            throw new InvalidArgumentException('El documento no es de esta licitación.');
        }
        $r['documento_id'] = $doc['id'] ?? null;
    }
    if ($tiene('orden')) {
        $r['orden'] = max(0, min(65535, (int) $d['orden']));
    }
    return $r;
}

/** Crea ($id null) o edita un ítem de la carpeta. Cada campo cambiado queda en la bitácora (para deshacer). */
function guardarItemOferta(int $accountId, int $licitacionId, array $d, array $autor, ?int $id = null): array
{
    $actual = $id !== null ? itemOfertaPorId($accountId, $id) : null;
    if ($id !== null && ($actual === null || $actual['licitacion_id'] !== $licitacionId)) {
        throw new InvalidArgumentException('El ítem no existe en esta carpeta.');
    }
    $datos = datosItemOferta($accountId, $licitacionId, $d, $actual ?? []);
    $cuentaId = cuentaDeLicitacion($accountId, $licitacionId)['id'] ?? null;
    $db = getDB();
    if ($actual === null) {
        asegurarSeguimiento($accountId, $licitacionId, $autor);
        $datos += ['account_id' => $accountId, 'licitacion_id' => $licitacionId, 'origen' => $autor['origen'] ?? 'panel', 'creado_por' => $autor['usuario_id'] ?? null,
            'api_key_id' => $autor['api_key_id'] ?? null];
        $db->prepare('INSERT INTO oferta_items (' . implode(', ', array_keys($datos)) . ') VALUES (' . implode(', ', array_fill(0, count($datos), '?')) . ')')
            ->execute(array_values($datos));
        $nuevo = (int) $db->lastInsertId();
        registrarActividad($accountId, $cuentaId, 'oferta_item', $nuevo, 'creado', $autor, 'clase', null, $datos['clase'] . ': ' . $datos['titulo'], $licitacionId);
        return itemOfertaPorId($accountId, $nuevo);
    }
    unset($datos['clase']);
    $cambiados = array_filter($datos, static fn ($v, string $k): bool => $k === 'recordatorio_at' || (string) $v !== (string) ($actual[$k] ?? ''), ARRAY_FILTER_USE_BOTH);
    if ($cambiados) {
        $set = implode(', ', array_map(static fn (string $k): string => "$k = ?", array_keys($cambiados)));
        $db->prepare("UPDATE oferta_items SET $set WHERE id = ? AND account_id = ?")->execute([...array_values($cambiados), $id, $accountId]);
        foreach (array_diff_key($cambiados, ['recordatorio_at' => 1]) as $k => $v) {
            registrarActividad($accountId, $cuentaId, 'oferta_item', $id, 'cambio', $autor, $k, $actual[$k] ?? null, $v, $licitacionId);
        }
    }
    return itemOfertaPorId($accountId, $id);
}

/** Saca un ítem de la carpeta (queda anulado, se puede deshacer). */
function anularItemOferta(int $accountId, int $id, array $autor): void
{
    $i = itemOfertaPorId($accountId, $id) ?? throw new InvalidArgumentException('El ítem no existe.');
    if (!$i['anulado']) {
        getDB()->prepare('UPDATE oferta_items SET anulado_at = NOW() WHERE id = ? AND account_id = ?')->execute([$id, $accountId]);
        registrarActividad($accountId, cuentaDeLicitacion($accountId, $i['licitacion_id'])['id'] ?? null, 'oferta_item', $id, 'anulado', $autor, 'titulo',
            $i['titulo'], null, $i['licitacion_id']);
    }
}

/**
 * Completa la carpeta de una vez (lo que hace el agente al leer las bases): datos (como guardarDatosOferta) y listas
 * requisitos, criterios, fechas y riesgos. Un ítem con el mismo título y clase que uno existente lo actualiza en vez
 * de duplicarlo. Con crear_tareas, cada requisito pendiente sin tarea recibe una (antes del cierre). Devuelve conteos.
 */
function completarOferta(int $accountId, int $licitacionId, array $paquete, array $autor): array
{
    $db = getDB();
    $r = ['datos' => 0, 'creados' => 0, 'actualizados' => 0, 'tareas' => 0];
    $db->beginTransaction();
    try {
        $datos = array_intersect_key($paquete, array_flip(['resumen', 'recomendacion', 'recomendacion_motivo', 'monto_oferta', 'garantia_seriedad_monto', 'garantia_seriedad_vence']));
        if ($datos) {
            $antes = ofertaDe($accountId, $licitacionId);
            $despues = guardarDatosOferta($accountId, $licitacionId, $datos, $autor);
            $r['datos'] = count(array_filter(array_keys($datos), static fn (string $k): bool => (string) ($antes[$k] ?? '') !== (string) ($despues[$k] ?? '')));
        }
        $existentes = [];
        foreach (itemsOferta($accountId, $licitacionId) as $i) {
            $existentes[$i['clase'] . '|' . normalizarTexto($i['titulo'])] = $i;
        }
        foreach (['requisito' => 'requisitos', 'criterio' => 'criterios', 'fecha' => 'fechas', 'riesgo' => 'riesgos'] as $clase => $lista) {
            foreach (array_slice((array) ($paquete[$lista] ?? []), 0, 100) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $item = ['clase' => $clase] + $item;
                $clave = $clase . '|' . normalizarTexto((string) ($item['titulo'] ?? ''));
                if (isset($existentes[$clave])) {
                    guardarItemOferta($accountId, $licitacionId, $item, $autor, $existentes[$clave]['id']);
                    $r['actualizados']++;
                } else {
                    $existentes[$clave] = guardarItemOferta($accountId, $licitacionId, $item, $autor);
                    $r['creados']++;
                }
            }
        }
        if (!empty($paquete['crear_tareas'])) {
            $r['tareas'] = crearTareasRequisitos($accountId, $licitacionId, $autor);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return $r;
}

/**
 * Una tarea por cada requisito pendiente que aún no tiene: "Requisito: …", para el responsable del requisito (o de la
 * licitación) y 3 días antes del cierre (o en 3 días si no hay cierre). Devuelve cuántas creó.
 */
function crearTareasRequisitos(int $accountId, int $licitacionId, array $autor): int
{
    $l = getDB()->prepare('SELECT fecha_cierre FROM licitaciones WHERE id = ?');
    $l->execute([$licitacionId]);
    $cierre = $l->fetchColumn();
    $fecha = $cierre ? date('Y-m-d', max(time(), strtotime((string) $cierre . ' -3 days'))) : date('Y-m-d', strtotime('+3 days'));
    $decision = decisionDe($accountId, $licitacionId);
    $n = 0;
    foreach (itemsOferta($accountId, $licitacionId, 'requisito') as $i) {
        if ($i['estado'] !== 'pendiente' || $i['tarea_id'] !== null) {
            continue;
        }
        $t = crearTarea($accountId, ['licitacion_id' => $licitacionId, 'titulo' => mb_strimwidth('Requisito: ' . $i['titulo'], 0, 200, '…'),
            'detalle' => $i['fuente_cita'] ? 'Bases: «' . $i['fuente_cita'] . '»' . ($i['fuente_pagina'] ? ' (p. ' . $i['fuente_pagina'] . ')' : '') : null,
            'fecha' => $fecha, 'responsable_id' => $i['responsable_id'] ?? ($decision['responsable_id'] ?? null), 'tipo' => 'requisito'], $autor);
        getDB()->prepare('UPDATE oferta_items SET tarea_id = ? WHERE id = ? AND account_id = ?')->execute([$t['id'], $i['id'], $accountId]);
        $n++;
    }
    return $n;
}

/** Cifras de la carpeta: requisitos listos y excluyentes pendientes, ponderación declarada, puntaje estimado y próxima fecha. */
function resumenOferta(array $items): array
{
    $req = array_filter($items, static fn (array $i): bool => $i['clase'] === 'requisito');
    $crit = array_filter($items, static fn (array $i): bool => $i['clase'] === 'criterio');
    $fechas = array_filter($items, static fn (array $i): bool => $i['clase'] === 'fecha' && $i['fecha'] !== null && $i['fecha'] >= date('Y-m-d H:i:s'));
    $evaluables = array_filter($crit, static fn (array $i): bool => $i['ponderacion'] !== null && $i['autoevaluacion'] !== null);
    return [
        'requisitos' => count($req),
        'listos' => count(array_filter($req, static fn (array $i): bool => $i['estado'] !== 'pendiente')),
        'excluyentes_pendientes' => count(array_filter($req, static fn (array $i): bool => $i['excluyente'] && $i['estado'] === 'pendiente')),
        'criterios' => count($crit),
        'ponderacion_total' => array_sum(array_map(static fn (array $i): float => (float) $i['ponderacion'], $crit)),
        'puntaje_estimado' => $evaluables ? round(array_sum(array_map(static fn (array $i): float => $i['ponderacion'] * $i['autoevaluacion'] / 100, $evaluables)), 1) : null,
        'proxima_fecha' => $fechas ? array_values($fechas)[0] : null,
        'riesgos_altos' => count(array_filter($items, static fn (array $i): bool => $i['clase'] === 'riesgo' && $i['tipo'] === 'alto' && $i['estado'] === 'pendiente')),
    ];
}

/* ------------------------------------------------------------------ estado, bitácora y deshacer */

/**
 * Cambia el estado de la licitación en Seguimiento. Postulada, ganada y perdida cierran el ciclo: exigen $confirmado
 * (el agente debe preguntarle a la persona antes). Queda en la bitácora.
 */
function cambiarEstadoLicitacion(int $accountId, int $licitacionId, string $etapa, array $autor, bool $confirmado = false): array
{
    if (!isset(SEGUIMIENTO[$etapa]) || $etapa === 'nueva') {
        throw new InvalidArgumentException('Estado: interesa, preparando, postulada, ganada, perdida o descartada.');
    }
    if (in_array($etapa, ETAPAS_CON_CONFIRMACION, true) && !$confirmado) {
        throw new InvalidArgumentException('Marcar la oferta como «' . SEGUIMIENTO[$etapa] . '» necesita la confirmación explícita de la persona: pregúntale y vuelve a intentarlo con confirmado.');
    }
    $antes = decisionDe($accountId, $licitacionId)['seguimiento'] ?? 'nueva';
    $d = guardarDecision($accountId, $licitacionId, $autor['usuario_id'] ?? null, ['seguimiento' => $etapa] + ($etapa === 'descartada' ? [] : ['relevancia' => 'relevante']));
    if ($antes !== $etapa) {
        registrarActividad($accountId, cuentaDeLicitacion($accountId, $licitacionId)['id'] ?? null, 'licitacion', $licitacionId, 'cambio', $autor, 'seguimiento', $antes, $etapa, $licitacionId);
    }
    // Decisión Go (incremento 8): al pasar a «Preparando oferta» se genera el BORRADOR de propuesta comercial y costos
    // si aún no existe. Es un borrador sin aprobar; nunca se envía solo. Si falla, el cambio de estado sigue igual.
    if ($etapa === 'preparando' && $antes !== 'preparando') {
        require_once __DIR__ . '/propuesta_comercial.php';
        $b = generarBorradorComercialSiGo($accountId, $licitacionId, $autor);
        if ($b !== null) {
            $d['borrador_comercial'] = ['propuesta_id' => $b['propuesta']['id'], 'version' => $b['propuesta']['version_actual'], 'estado' => $b['propuesta']['estado']];
        }
    }
    return $d;
}

/** Bitácora de la carpeta de oferta (todo lo que tocó esta licitación), lo más reciente primero. */
function bitacoraOferta(int $accountId, int $licitacionId, int $limite = 100): array
{
    $stmt = getDB()->prepare('SELECT a.*, u.nombre AS usuario, k.nombre AS key_nombre FROM actividad a
        LEFT JOIN usuarios u ON u.id = a.usuario_id AND u.account_id = a.account_id
        LEFT JOIN api_keys k ON k.id = a.api_key_id AND k.account_id = a.account_id
        WHERE a.account_id = ? AND a.licitacion_id = ? ORDER BY a.id DESC LIMIT ' . max(1, $limite));
    $stmt->execute([$accountId, $licitacionId]);
    return $stmt->fetchAll();
}

/** Lo último que hizo Claude en la empresa (o a nombre de una persona), con la licitación o cuenta donde verlo y deshacerlo. */
function cambiosDeClaude(int $accountId, ?int $usuarioId = null, int $limite = 15): array
{
    $sql = "SELECT a.*, u.nombre AS usuario, k.nombre AS key_nombre, l.codigo_externo AS licitacion_codigo, c.organismo_codigo FROM actividad a
        LEFT JOIN usuarios u ON u.id = a.usuario_id AND u.account_id = a.account_id
        LEFT JOIN api_keys k ON k.id = a.api_key_id AND k.account_id = a.account_id
        LEFT JOIN licitaciones l ON l.id = a.licitacion_id
        LEFT JOIN cuentas_objetivo c ON c.id = a.cuenta_id AND c.account_id = a.account_id
        WHERE a.account_id = ? AND a.origen = 'claude'" . ($usuarioId ? ' AND a.usuario_id = ?' : '') . ' ORDER BY a.id DESC LIMIT ' . max(1, $limite);
    $stmt = getDB()->prepare($sql);
    $stmt->execute($usuarioId ? [$accountId, $usuarioId] : [$accountId]);
    return $stmt->fetchAll();
}

/** Si una fila de la bitácora se puede deshacer desde el panel. */
function sePuedeDeshacer(array $a): bool
{
    if ($a['deshecha_at'] !== null || $a['accion'] === 'deshecho') {
        return false;
    }
    return match ($a['entidad']) {
        'oferta' => $a['accion'] === 'cambio',
        'oferta_item' => in_array($a['accion'], ['creado', 'cambio', 'anulado'], true),
        'tarea' => in_array($a['accion'], ['creada', 'registrada_hecha', 'cambio', 'hecha', 'cancelada', 'pendiente'], true),
        'propuesta' => $a['accion'] === 'cambio' && $a['campo'] === 'estado',
        'licitacion' => $a['campo'] === 'seguimiento',
        'registro' => $a['accion'] === 'creado',
        'cuenta' => $a['accion'] === 'cambio' && in_array($a['campo'], ['etapa', 'responsable_id', 'objetivo', 'meta_monto'], true),
        default => false,
    };
}

/**
 * Deshace un cambio de la bitácora (propio o del agente): restaura el valor anterior, quita lo creado o devuelve lo
 * anulado. La fila queda marcada como deshecha y el deshacer queda como fila nueva. Devuelve un texto para el aviso.
 */
function deshacerActividad(int $accountId, int $actividadId, array $usuario): string
{
    $stmt = getDB()->prepare('SELECT * FROM actividad WHERE id = ? AND account_id = ?');
    $stmt->execute([$actividadId, $accountId]);
    $a = $stmt->fetch();
    if (!$a || !sePuedeDeshacer($a)) {
        throw new InvalidArgumentException('Ese cambio no se puede deshacer (o ya se deshizo).');
    }
    $autor = autorPanel($usuario);
    $id = (int) $a['entidad_id'];
    $campo = (string) $a['campo'];
    $antes = $a['antes'];
    $texto = match ($a['entidad']) {
        'oferta' => (static function () use ($accountId, $id, $campo, $antes, $autor): string {
            guardarDatosOferta($accountId, $id, [$campo => $antes ?? ''], $autor);
            return 'Se restauró el valor anterior.';
        })(),
        'oferta_item' => (static function () use ($accountId, $id, $a, $campo, $antes, $autor): string {
            $i = itemOfertaPorId($accountId, $id) ?? throw new InvalidArgumentException('El ítem ya no existe.');
            if ($a['accion'] === 'creado') {
                anularItemOferta($accountId, $id, $autor);
                return 'Se quitó el ítem «' . $i['titulo'] . '».';
            }
            if ($a['accion'] === 'anulado') {
                getDB()->prepare('UPDATE oferta_items SET anulado_at = NULL WHERE id = ? AND account_id = ?')->execute([$id, $accountId]);
                return 'El ítem «' . $i['titulo'] . '» volvió a la carpeta.';
            }
            guardarItemOferta($accountId, $i['licitacion_id'], [$campo => $antes ?? ''], $autor, $id);
            return 'Se restauró el valor anterior del ítem.';
        })(),
        'tarea' => (static function () use ($accountId, $id, $a, $campo, $antes, $autor): string {
            if (in_array($a['accion'], ['creada', 'registrada_hecha'], true)) {
                actualizarTarea($accountId, $id, ['estado' => 'cancelada'], $autor);
                return 'Se canceló la tarea.';
            }
            actualizarTarea($accountId, $id, [$campo => $antes ?? ''], $autor);
            return 'La tarea volvió a como estaba.';
        })(),
        'propuesta' => (static function () use ($accountId, $id, $antes, $autor): string {
            require_once __DIR__ . '/propuestas.php';
            $p = propuestaPorId($accountId, $id) ?? throw new InvalidArgumentException('La propuesta ya no existe.');
            $estado = $antes !== null && $antes !== '' && isset(ESTADOS_PROPUESTA[$antes]) ? $antes : 'borrador';
            aplicarEstadoPropuesta($accountId, $p, $estado, $autor, false);
            return 'La propuesta volvió a «' . (ESTADOS_PROPUESTA[$estado] ?? $estado) . '».';
        })(),
        'licitacion' => (static function () use ($accountId, $id, $antes, $autor): string {
            guardarDecision($accountId, $id, $autor['usuario_id'], ['seguimiento' => $antes ?: 'nueva']);
            return 'La licitación volvió a «' . (SEGUIMIENTO[$antes ?: 'nueva'] ?? $antes) . '».';
        })(),
        'registro' => (static function () use ($accountId, $id, $autor): string {
            anularRegistro($accountId, $id, 'Deshecho desde la bitácora', $autor);
            return 'Se anuló el registro.';
        })(),
        'cuenta' => (static function () use ($accountId, $id, $campo, $antes, $usuario): string {
            $c = cuentaPorId($accountId, $id) ?? throw new InvalidArgumentException('La cuenta ya no existe.');
            guardarCuenta($accountId, $c['organismo_codigo'], [$campo => $antes ?? ''], (int) $usuario['id']);
            return 'La cuenta volvió a como estaba.';
        })(),
    };
    getDB()->prepare('UPDATE actividad SET deshecha_at = NOW(), deshecha_por = ? WHERE id = ? AND account_id = ?')->execute([(int) $usuario['id'], $actividadId, $accountId]);
    registrarActividad($accountId, $a['cuenta_id'] !== null ? (int) $a['cuenta_id'] : null, $a['entidad'], $id, 'deshecho', $autor, $campo ?: null, $a['despues'], $antes,
        $a['licitacion_id'] !== null ? (int) $a['licitacion_id'] : null);
    return $texto;
}

/* ------------------------------------------------------------------ recordatorios */

/**
 * Fechas clave de las ofertas en preparación (Interesa o Preparando) que vencen en los próximos DIAS_AVISO_FECHA_CLAVE
 * días: plazo del foro, visita, garantía, cierre. Para la agenda diaria (correo y Google Chat).
 */
function fechasClaveProximas(int $accountId, int $dias = DIAS_AVISO_FECHA_CLAVE): array
{
    $stmt = getDB()->prepare("SELECT i.*, l.codigo_externo, l.nombre AS licitacion_nombre, u.nombre AS responsable FROM oferta_items i
        JOIN licitaciones l ON l.id = i.licitacion_id
        JOIN decisiones d ON d.account_id = i.account_id AND d.licitacion_id = i.licitacion_id AND d.seguimiento IN ('interesa', 'preparando')
        LEFT JOIN usuarios u ON u.id = COALESCE(i.responsable_id, d.responsable_id) AND u.account_id = i.account_id
        WHERE i.account_id = ? AND i.clase = 'fecha' AND i.anulado_at IS NULL AND i.fecha >= NOW() AND i.fecha <= NOW() + INTERVAL ? DAY
        ORDER BY i.fecha");
    $stmt->execute([$accountId, $dias]);
    return array_map('tiparItemOferta', $stmt->fetchAll());
}
