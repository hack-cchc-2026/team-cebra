<?php
/** Estado para clientes: fechas del índice público y oportunidades de la empresa autenticada. */
require __DIR__ . '/../../../config/api.php';
$db = getDB();

// El índice global solo cuenta licitaciones públicas de ChileCompra; las privadas de cada cuenta no entran aquí.
$indice = $db->query("SELECT COUNT(*) AS licitaciones, SUM(" . SQL_ACTIVA . ") AS activas, MAX(l.ingested_at) AS ultima_escritura,
    MAX(l.refreshed_at) AS ultimo_refresco_api FROM licitaciones l WHERE " . SQL_LICITACIONES_PUBLICAS)->fetch();
$oport = $db->prepare('SELECT COUNT(*) AS total, MAX(calculado_at) AS ultimo_calculo FROM oportunidades WHERE account_id = ?');
$oport->execute([$cuenta['account_id']]);
$propias = $oport->fetch();

// Lista explícita de campos públicos; nunca serializar logs, configuración, cuota o trabajos compartidos.
$datos = [
    'indice' => [
        'licitaciones' => (int) $indice['licitaciones'],
        'activas' => (int) $indice['activas'],
        'ultima_escritura' => $indice['ultima_escritura'],
        'ultimo_refresco_api' => $indice['ultimo_refresco_api'],
        'antiguedad_horas' => antiguedadHoras($indice['ultima_escritura']),
    ],
    'oportunidades_cuenta' => [
        'total' => (int) $propias['total'],
        'ultimo_calculo' => $propias['ultimo_calculo'],
    ],
];
$codigo = parametro('codigo');
if ($codigo !== null) {
    $codigo = validarCodigo($codigo);
    $ficha = obtenerLicitacionPorCodigo($codigo, (int) $cuenta['account_id']);
    $datos['licitacion'] = [
        'codigo' => $codigo,
        'indexada' => $ficha !== null,
        'estado' => $ficha['estado'] ?? null,
        'frescura' => $ficha['frescura'] ?? null,
        'cambios_registrados' => $ficha ? count($ficha['cambios']) : 0,
    ];
}
jsonOk($datos, ['aviso' => 'Fechas del índice local de Licitapp; no son consultas en tiempo real a ChileCompra.']);
