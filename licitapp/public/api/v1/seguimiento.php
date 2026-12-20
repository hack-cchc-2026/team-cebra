<?php
/**
 * GET /api/v1/seguimiento.php — las licitaciones que la empresa está trabajando (Interesa, Preparando oferta y
 * Postulada, más las ganadas y perdidas de los últimos 30 días): estado, cierre, responsable, cómo va su carpeta de
 * oferta (requisitos listos, puntaje estimado, próxima fecha clave) y tareas pendientes. Filtro: estado.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';

$estado = parametro('estado');
if ($estado !== null && !in_array($estado, ['interesa', 'preparando', 'postulada', 'ganada', 'perdida'], true)) {
    jsonError(400, 'estado_invalido', 'Estados: interesa, preparando, postulada, ganada, perdida');
}
$stmt = getDB()->prepare("SELECT l.id, l.codigo_externo, l.nombre, l.organismo_nombre, l.fecha_cierre, l.monto_estimado, d.seguimiento, u.nombre AS responsable,
        o.recomendacion, (SELECT COUNT(*) FROM tareas t WHERE t.account_id = d.account_id AND t.licitacion_id = l.id AND t.estado = 'pendiente') AS tareas_pendientes
    FROM decisiones d JOIN licitaciones l ON l.id = d.licitacion_id
    LEFT JOIN usuarios u ON u.id = d.responsable_id AND u.account_id = d.account_id
    LEFT JOIN oferta_datos o ON o.account_id = d.account_id AND o.licitacion_id = l.id
    WHERE d.account_id = ? AND (d.seguimiento IN ('interesa', 'preparando', 'postulada') OR (d.seguimiento IN ('ganada', 'perdida') AND d.updated_at >= NOW() - INTERVAL 30 DAY))"
    . ($estado !== null ? ' AND d.seguimiento = ?' : '') . " ORDER BY FIELD(d.seguimiento, 'preparando', 'interesa', 'postulada', 'ganada', 'perdida'), l.fecha_cierre IS NULL, l.fecha_cierre");
$stmt->execute($estado !== null ? [$cuenta['account_id'], $estado] : [$cuenta['account_id']]);
$filas = array_map(static function (array $f) use ($cuenta): array {
    $r = resumenOferta(itemsOferta($cuenta['account_id'], (int) $f['id']));
    return ['codigo' => $f['codigo_externo'], 'nombre' => $f['nombre'], 'comprador' => nombrePropio($f['organismo_nombre']), 'estado' => $f['seguimiento'],
        'estado_nombre' => SEGUIMIENTO[$f['seguimiento']], 'cierre' => $f['fecha_cierre'], 'monto_estimado' => $f['monto_estimado'] !== null ? (float) $f['monto_estimado'] : null,
        'responsable' => $f['responsable'], 'recomendacion' => $f['recomendacion'], 'requisitos' => $r['requisitos'], 'requisitos_listos' => $r['listos'],
        'excluyentes_pendientes' => $r['excluyentes_pendientes'], 'puntaje_estimado' => $r['puntaje_estimado'],
        'proxima_fecha' => $r['proxima_fecha'] ? ['titulo' => $r['proxima_fecha']['titulo'], 'fecha' => $r['proxima_fecha']['fecha']] : null,
        'tareas_pendientes' => (int) $f['tareas_pendientes']];
}, $stmt->fetchAll());
jsonOk(['total' => count($filas), 'licitaciones' => $filas, 'equipo' => array_values(usuariosDeCuenta($cuenta['account_id']))], [
    'nota' => 'Usa ver_oferta con el código para ver la carpeta completa. ' . NOTA_ESCRITURA_API,
]);
