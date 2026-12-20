<?php
/**
 * GET /api/v1/oportunidades.php — licitaciones abiertas ordenadas por afinidad con el perfil de la cuenta.
 * Parámetros: umbral (0–100; por defecto el del perfil), desde (AAAA-MM-DD, publicadas desde),
 * incluir_descartadas (1 = también las marcadas como no relevantes, descartadas o perdidas), limit, cursor.
 */

require __DIR__ . '/../../../config/api.php';

[$limite, $offset] = paginacion();

$perfil = cargarPerfil($cuenta['account_id']);
if ($perfil === null) {
    jsonError(409, 'sin_perfil', 'La cuenta aún no tiene perfil comercial configurado');
}
$umbral = parametro('umbral') !== null ? max(0, min(100, (int) parametro('umbral'))) : $perfil['umbral'];
$desde = parametro('desde');
if ($desde !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde)) {
    jsonError(400, 'fecha_invalida', 'desde debe tener formato AAAA-MM-DD');
}

$sql = 'SELECT l.*, ' . SQL_ACTIVA . ' AS activa, o.score, o.desglose, o.cobertura, o.faltantes, o.calculado_at,
        o.licitacion_version AS o_version, d.relevancia, d.seguimiento, d.motivo
    FROM oportunidades o JOIN licitaciones l ON l.id = o.licitacion_id
    LEFT JOIN decisiones d ON d.account_id = o.account_id AND d.licitacion_id = o.licitacion_id
    WHERE o.account_id = ? AND o.descartada = 0 AND o.score >= ? AND ' . SQL_ACTIVA
    . (parametro('incluir_descartadas') === '1' ? '' : ' AND (d.relevancia IS NULL OR d.relevancia <> "no_relevante") AND COALESCE(d.seguimiento, "nueva") NOT IN ("descartada", "perdida")')
    . ($desde !== null ? ' AND l.fecha_publicacion >= ?' : '')
    . ' ORDER BY o.score DESC, l.fecha_cierre ASC, l.id DESC LIMIT ' . ($limite + 1) . ' OFFSET ' . $offset;
$params = [$cuenta['account_id'], $umbral];
if ($desde !== null) {
    $params[] = $desde;
}
$stmt = getDB()->prepare($sql);
$stmt->execute($params);
$filas = $stmt->fetchAll();
$hayMas = count($filas) > $limite;

$resultados = [];
foreach (array_slice($filas, 0, $limite) as $fila) {
    $desglose = decodificarJson($fila['desglose']);
    $resultados[] = presentarLicitacion($fila) + [
        'afinidad' => [
            'score' => (int) $fila['score'],
            'cobertura' => (int) $fila['cobertura'],
            'factores' => $desglose['factores'] ?? [],
            'faltantes' => decodificarJson($fila['faltantes']),
            'calculado_at' => $fila['calculado_at'],
            'desactualizada' => (int) $fila['o_version'] !== (int) $fila['version'],
        ],
        'decision' => $fila['relevancia'] === null && $fila['seguimiento'] === null ? null : [
            'relevancia' => $fila['relevancia'],
            'seguimiento' => $fila['seguimiento'],
        ],
    ];
}

jsonOk(['cuenta' => $cuenta['cuenta'], 'umbral' => $umbral, 'perfil' => presentarPerfil($perfil), 'resultados' => $resultados], [
    'cantidad' => count($resultados),
    'next_cursor' => cursorSiguiente($offset, $limite, $hayMas),
    'frescura' => frescuraIndice(),
    'aviso' => 'El puntaje mide afinidad con el perfil, no probabilidad de adjudicación.',
]);
