<?php
/**
 * API REST por CLI (sin Apache): autenticación, aislamiento entre empresas, búsqueda, ficha,
 * análisis, solicitudes de licitaciones no indexadas y validaciones.
 */

putenv('API_SOLICITUDES_DETALLE_DIA=1');
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/afinidad.php';

limpiarBase();

function llamar(string $endpoint, array $get = [], ?string $key = null, string $metodo = 'GET'): array
{
    $peticion = json_encode(['get' => $get, 'key' => $key, 'metodo' => $metodo]);
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_endpoint.php') . ' '
        . escapeshellarg($endpoint) . ' ' . escapeshellarg($peticion));
    $json = json_decode((string) $salida, true);
    if (!is_array($json)) {
        echo "    salida no JSON de $endpoint: " . substr((string) $salida, 0, 300) . "\n";
        return ['ok' => false, 'error' => ['codigo' => 'no_json']];
    }
    return $json;
}

// Datos: una licitación abierta de marketing y dos empresas con perfiles distintos.
$cierre = date('Y-m-d', strtotime('+6 days')) . 'T15:00:00';
getDB()->beginTransaction();
guardarRegistro(registroDesdeApi(detalleApi('555-5-LE26', 'Servicio de marketing digital para campaña municipal', $cierre)['Listado'][0]), 'api', date('Y-m-d H:i:s'));
guardarRegistro(registroDesdeApi(detalleApi('666-6-LE26', 'Servicio de aseo y limpieza de oficinas', $cierre, [
    'Items' => ['Listado' => [['Correlativo' => 1, 'CodigoProducto' => 76111500, 'Categoria' => 'Limpieza', 'NombreProducto' => 'Aseo']]],
])['Listado'][0]), 'api', date('Y-m-d H:i:s'));
getDB()->commit();

$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$aseo = crearCuentaConPerfil('Aseos del Sur', ['servicios' => ['aseo', 'limpieza'], 'umbral' => 30]);
recalcularAfinidadTodas();

seccion('Autenticación');
$r = llamar('licitaciones.php');
check(!$r['ok'] && $r['error']['codigo'] === 'sin_credenciales', 'sin key → sin_credenciales');
$r = llamar('licitaciones.php', [], 'lk_inventada');
check(!$r['ok'] && $r['error']['codigo'] === 'credenciales_invalidas', 'key inventada → credenciales_invalidas');
$r = llamar('licitaciones.php', [], $cebra['key'], 'POST');
check(!$r['ok'] && $r['error']['codigo'] === 'metodo_no_permitido', 'POST rechazado (solo lectura)');

seccion('Aislamiento entre empresas');
$r = llamar('oportunidades.php', [], $cebra['key']);
$codigos = array_column($r['data']['resultados'] ?? [], 'codigo');
check($r['ok'] && $r['data']['cuenta'] === 'Cebra' && $codigos === ['555-5-LE26'], 'Cebra ve solo su oportunidad de marketing');
$r = llamar('oportunidades.php', ['account_id' => (string) $cebra['id'], 'cuenta' => 'Cebra'], $aseo['key']);
$codigos = array_column($r['data']['resultados'] ?? [], 'codigo');
check($r['ok'] && $r['data']['cuenta'] === 'Aseos del Sur' && $codigos === ['666-6-LE26'],
    'pasar account_id de otra cuenta no cambia nada: la cuenta sale de la key');
check($r['data']['perfil']['servicios'] === ['aseo', 'limpieza'], 'el perfil devuelto es el propio');
$r = llamar('analizar.php', ['codigo' => '555-5-LE26'], $aseo['key']);
check($r['ok'] && $r['data']['decision'] === 'SIN AFINIDAD', 'el análisis usa el perfil de quien pregunta');
getDB()->prepare('UPDATE api_keys SET revoked_at = NOW() WHERE account_id = ?')->execute([$aseo['id']]);
$r = llamar('oportunidades.php', [], $aseo['key']);
check(!$r['ok'] && $r['error']['codigo'] === 'credenciales_invalidas', 'key revocada → rechazada');

seccion('Oportunidades');
$r = llamar('oportunidades.php', [], $cebra['key']);
$o = $r['data']['resultados'][0];
check($o['afinidad']['score'] >= 40 && isset($o['afinidad']['factores']['servicios']['evidencia']), 'incluye score y evidencia por factor');
check($o['frescura']['fuente_ultima'] === 'api' && $o['cierre_con_hora'] === true, 'incluye frescura y cierre con hora');
check(str_contains($r['meta']['fuente'], 'ChileCompra') && isset($r['meta']['aviso']), 'atribución a ChileCompra y aviso de afinidad');
$r = llamar('oportunidades.php', ['umbral' => '100'], $cebra['key']);
check($r['ok'] && $r['meta']['cantidad'] === 0, 'umbral 100 filtra todo');

seccion('Búsqueda');
$r = llamar('licitaciones.php', ['q' => 'marketing digital'], $cebra['key']);
check($r['ok'] && array_column($r['data']['resultados'], 'codigo') === ['555-5-LE26'], 'q exige todas las palabras');
$r = llamar('licitaciones.php', ['estado' => 'todas', 'limit' => '1'], $cebra['key']);
check($r['meta']['cantidad'] === 1 && $r['meta']['next_cursor'] !== null, 'paginación con cursor');
$r2 = llamar('licitaciones.php', ['estado' => 'todas', 'limit' => '1', 'cursor' => $r['meta']['next_cursor']], $cebra['key']);
check($r2['ok'] && $r2['data']['resultados'][0]['codigo'] !== $r['data']['resultados'][0]['codigo'] && $r2['meta']['next_cursor'] === null,
    'la segunda página trae el resto');
$r = llamar('licitaciones.php', ['cursor' => 'basura'], $cebra['key']);
check(!$r['ok'] && $r['error']['codigo'] === 'cursor_invalido', 'cursor inválido');
$r = llamar('licitaciones.php', ['estado' => 'abiertas'], $cebra['key']);
check(!$r['ok'] && $r['error']['codigo'] === 'estado_invalido', 'estado inválido');
$r = llamar('licitaciones.php', ['monto_min' => '25000000'], $cebra['key']);
check($r['ok'] && $r['meta']['cantidad'] === 0, 'filtro de monto en CLP');

seccion('Ficha y análisis');
$r = llamar('licitacion.php', ['codigo' => '555-5-le26'], $cebra['key']);
check($r['ok'] && $r['data']['codigo'] === '555-5-LE26' && count($r['data']['items']) === 1 && !isset($r['data']['_id']), 'ficha con líneas (código sin distinguir mayúsculas)');
$r = llamar('analizar.php', ['codigo' => '555-5-LE26'], $cebra['key']);
check($r['ok'] && $r['data']['decision'] === 'REVISAR' && count($r['data']['checklist']) >= 4, 'análisis: REVISAR con checklist');
$r = llamar('licitacion.php', ['codigo' => "1' OR '1'='1"], $cebra['key']);
check(!$r['ok'] && $r['error']['codigo'] === 'codigo_invalido', 'código con caracteres inválidos rechazado');

seccion('No indexadas: solicitud a la cola con límite diario');
$r = llamar('licitacion.php', ['codigo' => '999-9-LE26'], $cebra['key']);
check(!$r['ok'] && $r['error']['codigo'] === 'no_indexada' && str_contains($r['error']['mensaje'], 'se solicitó'), 'encola la actualización');
check(valor("SELECT origen FROM trabajos WHERE clave = '999-9-LE26'") === 'usuario'
    && (int) valor("SELECT prioridad FROM trabajos WHERE clave = '999-9-LE26'") === 0, 'trabajo de usuario con prioridad máxima');
$r = llamar('licitacion.php', ['codigo' => '888-8-LE26'], $cebra['key']);
check(str_contains($r['error']['mensaje'], 'límite diario') && valor("SELECT COUNT(*) FROM trabajos WHERE clave = '888-8-LE26'") == 0,
    'respeta el límite diario por cuenta (no abre llamadas ilimitadas)');

seccion('Estado');
$r = llamar('estado.php', ['codigo' => '555-5-LE26'], $cebra['key']);
check($r['ok'] && $r['data']['indice']['activas'] === 2 && isset($r['data']['oportunidades_cuenta']['total']) && !isset($r['data']['api_oficial']), 'estado público y oportunidades de la cuenta');
check(!str_contains(json_encode($r), 'ticket-de-prueba'), 'el ticket nunca se expone');
check($r['data']['licitacion']['indexada'] === true && $r['data']['licitacion']['frescura']['fuente_ultima'] === 'api', 'frescura de una licitación');

terminar();
