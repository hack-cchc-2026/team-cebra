<?php
/**
 * Refresco desde la API con un transporte simulado (sin red): listado de activas, detalles, cambios,
 * afinidad y manejo de errores (429, 500 con reintento, ticket rechazado, tope interno).
 */

putenv('CHILECOMPRA_TOPE_DIARIO=50');
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/refresco_api.php';

limpiarBase();
$cebra = crearCuentaConPerfil('Cebra', perfilCebra());

$cierre1 = date('Y-m-d', strtotime('+5 days')) . 'T15:00:00';
$cierre2 = date('Y-m-d', strtotime('+2 days')) . 'T12:00:00';

/** Estado del simulador: respuestas por clave ('activas' o código) y registro de llamadas. */
$sim = ['activas' => [], 'detalles' => [], 'llamadas' => [], 'forzar' => []];

transporteChileCompra(static function (string $url) use (&$sim): array {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    $clave = $q['estado'] ?? $q['codigo'] ?? '?';
    $sim['llamadas'][] = $clave;
    if (!empty($sim['forzar'][$clave])) {
        return array_shift($sim['forzar'][$clave]);
    }
    if ($clave === 'activas') {
        return ['status' => 200, 'body' => json_encode(['Cantidad' => count($sim['activas']), 'Listado' => $sim['activas']]), 'error' => null];
    }
    $detalle = $sim['detalles'][$clave] ?? ['Cantidad' => 0, 'Listado' => []];
    return ['status' => 200, 'body' => json_encode($detalle), 'error' => null];
});

function activa(string $codigo, string $nombre, string $cierre): array
{
    return ['CodigoExterno' => $codigo, 'Nombre' => $nombre, 'CodigoEstado' => 5, 'FechaCierre' => $cierre];
}

seccion('Primera sincronización');
$sim['activas'] = [
    activa('111-1-LE26', 'Servicio de marketing digital y redes sociales', $cierre1),
    activa('222-2-LE26', 'Servicio de aseo industrial', $cierre2),
];
$sim['detalles']['111-1-LE26'] = detalleApi('111-1-LE26', 'Servicio de marketing digital y redes sociales', $cierre1);
$sim['detalles']['222-2-LE26'] = detalleApi('222-2-LE26', 'Servicio de aseo industrial', $cierre2, [
    'Items' => ['Listado' => [['Correlativo' => 1, 'CodigoProducto' => 76111500, 'Categoria' => 'Servicios de limpieza / Aseo / Edificios',
        'NombreProducto' => 'Servicio de aseo']]],
]);
$r = ejecutarRefrescoApi();
check($r['activas_api'] === 2 && $r['encoladas_nuevas'] === 2 && $r['detalles_ok'] === 2, '2 activas nuevas encoladas y detalladas');
check($sim['llamadas'] === ['activas', '111-1-LE26', '222-2-LE26'], 'orden: primero la que coincide con un perfil, aunque cierre después');
check($r['priorizadas_por_perfil'] === 1, '1 priorizada por coincidir con los servicios de Cebra');
check(estadoCuota()['intentos'] === 3, 'cuota: 3 intentos registrados');
$l = getDB()->query("SELECT * FROM licitaciones WHERE codigo_externo = '111-1-LE26'")->fetch();
check($l['fuente_ultima'] === 'api' && $l['refreshed_at'] !== null, 'guardada con fuente api y refreshed_at');
check($l['fecha_cierre'] === str_replace('T', ' ', $cierre1), 'cierre con hora exacta');
check(valor('SELECT rubro2 FROM licitacion_items WHERE licitacion_id = ?', [$l['id']]) === 'Marketing y distribución', 'categoría separada en rubros');
$score = valor('SELECT score FROM oportunidades WHERE account_id = ? AND licitacion_id = ?', [$cebra['id'], $l['id']]);
check($score !== false && (int) $score >= 40, "oportunidad calculada para Cebra (score $score)");
check(valor("SELECT COUNT(*) FROM oportunidades o JOIN licitaciones l ON l.id = o.licitacion_id
    WHERE l.codigo_externo = '222-2-LE26' AND o.descartada = 0") == 0, 'aseo no aparece como oportunidad');

seccion('Sin cambios: solo el listado');
$sim['llamadas'] = [];
$r = ejecutarRefrescoApi();
check($r['encoladas_nuevas'] === 0 && $r['encoladas_cambio'] === 0 && $sim['llamadas'] === ['activas'], '1 sola llamada cuando nada cambió');

seccion('Cambio de cierre');
$nuevoCierre = date('Y-m-d', strtotime('+9 days')) . 'T16:00:00';
$sim['activas'][0]['FechaCierre'] = $nuevoCierre;
$sim['detalles']['111-1-LE26'] = detalleApi('111-1-LE26', 'Servicio de marketing digital y redes sociales', $nuevoCierre);
$r = ejecutarRefrescoApi();
check($r['encoladas_cambio'] === 1 && $r['detalles_ok'] === 1, 'cierre distinto en el listado → nuevo detalle');
check((int) valor("SELECT version FROM licitaciones WHERE codigo_externo = '111-1-LE26'") === 2, 'versión 2');
check((int) valor('SELECT licitacion_version FROM oportunidades WHERE account_id = ? AND licitacion_id = ?', [$cebra['id'], $l['id']]) === 2,
    'oportunidad recalculada con la nueva versión');

seccion('Publicada que desaparece del listado');
$sim['activas'] = [$sim['activas'][0]];
$sim['detalles']['222-2-LE26']['Listado'][0]['CodigoEstado'] = 6;
$sim['detalles']['222-2-LE26']['Listado'][0]['Estado'] = 'Cerrada';
$r = ejecutarRefrescoApi();
check($r['encoladas_baja'] === 1, 'se encola con baja prioridad');
check((int) valor("SELECT codigo_estado FROM licitaciones WHERE codigo_externo = '222-2-LE26'") === 6, 'queda cerrada tras el detalle');

seccion('Error 500 y reintento');
getDB()->exec('TRUNCATE api_cuota');
$sim['activas'][] = activa('444-4-LE26', 'Desarrollo web institucional', $cierre1);
$sim['detalles']['444-4-LE26'] = detalleApi('444-4-LE26', 'Desarrollo web institucional', $cierre1);
$sim['forzar']['444-4-LE26'] = [['status' => 500, 'body' => '{"Codigo":500,"Mensaje":"Error interno"}', 'error' => null]];
$r = ejecutarRefrescoApi();
check($r['detalles_ok'] === 1 && estadoCuota()['reintentos'] === 1, 'un 500 se reintenta y se registra como reintento');

seccion('HTTP 429 aislado: espera y reintenta');
getDB()->exec('TRUNCATE api_cuota');
$sim['activas'][] = activa('333-3-LE26', 'Campaña comunicacional', $cierre1);
$sim['detalles']['333-3-LE26'] = detalleApi('333-3-LE26', 'Campaña comunicacional', $cierre1);
$sim['forzar']['333-3-LE26'] = [['status' => 429, 'body' => '', 'error' => null, 'retry_after' => 0]];
$r = ejecutarRefrescoApi();
$cuota = estadoCuota();
check($r['detalles_ok'] === 1 && $cuota['reintentos'] === 1, 'un 429 se reintenta y la licitación se guarda');
check($cuota['detenida_motivo'] === null && $cuota['pausada_hasta'] === null, 'un 429 aislado no detiene ni pausa');

seccion('HTTP 429 repetido: pausa temporal, no el día');
getDB()->exec('TRUNCATE api_cuota');
$sim['activas'][] = activa('777-7-LE26', 'Diseño gráfico institucional', $cierre1);
$sim['detalles']['777-7-LE26'] = detalleApi('777-7-LE26', 'Diseño gráfico institucional', $cierre1);
$sim['forzar']['777-7-LE26'] = array_fill(0, 3, ['status' => 429, 'body' => '', 'error' => null]);
$sim['llamadas'] = [];
$r = ejecutarRefrescoApi();
$cuota = estadoCuota();
check($r['detalles_ok'] === 0 && $cuota['pausada_hasta'] !== null && $cuota['detenida_motivo'] === null, '3 429 seguidos: pausa temporal');
check(str_contains((string) $cuota['pausa_motivo'], 'velocidad'), 'motivo de la pausa visible');
check(valor("SELECT estado FROM trabajos WHERE clave = '777-7-LE26'") === 'pendiente'
    && (int) valor("SELECT intentos FROM trabajos WHERE clave = '777-7-LE26'") === 0, 'el trabajo vuelve a la cola sin gastar intento');
$llamadasAntes = count($sim['llamadas']);
$r = ejecutarRefrescoApi();
check(count($sim['llamadas']) === $llamadasAntes, 'durante la pausa no sale ninguna llamada');
getDB()->exec('UPDATE api_cuota SET pausada_hasta = NOW() - INTERVAL 1 MINUTE');
$r = ejecutarRefrescoApi();
check($r['detalles_ok'] === 1 && valor("SELECT estado FROM trabajos WHERE clave = '777-7-LE26'") === 'hecho', 'terminada la pausa, retoma solo');

seccion('Ticket rechazado');
getDB()->exec('TRUNCATE api_cuota');
$sim['forzar']['activas'] = [['status' => 500, 'body' => '{"Codigo":203,"Mensaje":"Ticket no válido."}', 'error' => null]];
$r = ejecutarRefrescoApi(['sin_afinidad' => true]);
check(str_contains((string) estadoCuota()['detenida_motivo'], 'Ticket'), 'ticket inválido detiene la cuota (no se insiste)');

seccion('Tope interno');
getDB()->exec('TRUNCATE api_cuota');
putenv('CHILECOMPRA_TOPE_DIARIO=1');
$sim['activas'][] = activa('888-8-LE26', 'Taller de automatización', $cierre1);
$sim['llamadas'] = [];
$r = ejecutarRefrescoApi();
check($sim['llamadas'] === ['activas'] && $r['detalles_ok'] === 0, 'con tope 1 solo se hace el listado');
check(valor("SELECT estado FROM trabajos WHERE clave = '888-8-LE26'") === 'pendiente', 'los detalles esperan al día siguiente');

seccion('Redacción del ticket');
check(redactarTicket('https://x/licitaciones.json?codigo=1&ticket=ABC-123') === 'https://x/licitaciones.json?codigo=1&ticket=***', 'el ticket no llega a logs');

terminar();
