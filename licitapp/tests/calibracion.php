<?php
/**
 * Calibración del perfil por la API (solo lectura): cambios propuestos (agregar o quitar términos), simulación sobre
 * las abiertas y el mercado con ejemplos y aporte por término, perfil con señales del equipo, permisos y que nada se
 * guarde.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/afinidad.php';
require_once __DIR__ . '/../config/inteligencia.php';
require_once __DIR__ . '/../config/decisiones.php';
require_once __DIR__ . '/../config/calibracion.php';

limpiarBase();

function llamar(string $endpoint, array $get, string $key): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_endpoint.php') . ' ' . escapeshellarg($endpoint) . ' '
        . escapeshellarg(json_encode(['get' => $get, 'key' => $key])));
    return json_decode((string) $salida, true) ?: ['ok' => false, 'error' => ['codigo' => 'no_json', 'mensaje' => (string) $salida]];
}

// Licitaciones abiertas (también son el mercado de 36 meses): sin rubro UNSPSC para que solo cuente el texto.
$cierre = date('Y-m-d', strtotime('+8 days')) . 'T15:00:00';
$neutro = ['Items' => ['Listado' => [['CodigoProducto' => 99999999, 'Categoria' => 'Otros', 'NombreProducto' => 'Servicio', 'Descripcion' => 'Servicio requerido']]]];
getDB()->beginTransaction();
foreach ([['C-1', 'Servicio de marketing digital para campaña'], ['C-2', 'Marketing digital y redes sociales'],
    ['C-3', 'Producción de eventos aniversario comunal'], ['C-4', 'Producción de eventos y alumbrado navideño'], ['C-5', 'Compra de neumáticos']] as [$codigo, $nombre]) {
    guardarRegistro(registroDesdeApi(detalleApi($codigo, $nombre, $cierre, $neutro)['Listado'][0]), 'api', date('Y-m-d H:i:s'));
}
getDB()->commit();
$perfil = ['servicios' => ['marketing digital'], 'terminos_genericos' => [], 'rubros_unspsc' => [], 'exclusiones' => [], 'umbral' => 30];
$cebra = crearCuentaConPerfil('Cebra', $perfil);
$otra = crearCuentaConPerfil('Otra', ['servicios' => ['aseo'], 'umbral' => 30]);
calcularMercadoCuenta($cebra['id']);
recalcularAfinidadTodas();
$guardado = cargarPerfil($cebra['id']);

seccion('Cambios propuestos');
[$b, $aplicados] = borradorDesdeCambios($guardado, ['agregar_servicios' => 'producción de eventos; Marketing Digital ;', 'agregar_exclusiones' => 'alumbrado']);
check($b['servicios'] === ['marketing digital', 'producción de eventos'] && $b['exclusiones'] === ['alumbrado'], 'agrega términos sin repetir (ignora mayúsculas y vacíos)');
check($aplicados['agregar_servicios'] === ['producción de eventos', 'Marketing Digital'], 'informa los cambios pedidos');
$errores = 0;
foreach ([[], ['quitar_servicios' => 'marketing digital'], ['agregar_rubros' => '80A1'], ['agregar_servicios' => implode(';', range(1, 31))]] as $malo) {
    try {
        borradorDesdeCambios($guardado, $malo);
    } catch (InvalidArgumentException) {
        $errores++;
    }
}
check($errores === 4, 'rechaza: sin cambios, perfil sin servicios, rubro no numérico y demasiados términos');

seccion('Simulación');
$s = simularPerfil($cebra['id'], $guardado, $b, $aplicados);
$codigos = static fn (array $filas): array => array_column($filas, 'codigo');
check($s['mercado']['licitaciones_actual'] === 2 && $s['mercado']['licitaciones_borrador'] === 3 && $codigos($s['mercado']['ejemplos_entran']) === ['C-3'],
    'mercado: entra la de eventos y no la que trae "alumbrado" (excluida)');
check($s['mercado']['ejemplos_entran'][0]['por'] === ['producción de eventos'], 'cada ejemplo dice qué término lo trae');
$aporte = array_column($s['mercado']['aporte_por_termino'], 'licitaciones', 'termino');
check(($aporte['marketing digital'] ?? 0) === 2 && ($aporte['producción de eventos'] ?? 0) === 1, 'aporte de cada término al mercado');
check($s['abiertas']['sobre_umbral_actual'] === 2 && $s['abiertas']['sobre_umbral_borrador'] === 3 && $s['abiertas']['entran'] === 1
    && $codigos($s['abiertas']['ejemplos_entran']) === ['C-3'], 'abiertas: antes, después y ejemplos de las que entran');
[$b2, $ap2] = borradorDesdeCambios($guardado, ['agregar_exclusiones' => 'redes sociales']);
$s2 = simularPerfil($cebra['id'], $guardado, $b2, $ap2);
check($s2['mercado']['salen'] === 1 && $s2['mercado']['ejemplos_salen'][0]['codigo'] === 'C-2' && str_starts_with($s2['mercado']['ejemplos_salen'][0]['por'][0], 'excluida'),
    'una exclusión saca lo que corresponde y dice por qué');
check(cargarPerfil($cebra['id'])['version'] === $guardado['version'] && (int) valor('SELECT COUNT(*) FROM mercado_cuenta WHERE account_id = ?', [$cebra['id']]) === 2,
    'simular no guarda nada (ni perfil ni mercado)');
check(muestraRepartida(range(1, 100), 4) === [1, 26, 51, 76], 'los ejemplos se toman repartidos, no solo los primeros');

seccion('API');
guardarDecision($cebra['id'], licitacionIdPorCodigo('C-2'), null, ['relevancia' => 'no_relevante', 'motivo' => 'otro_rubro', 'score_al_decidir' => 60]);
$r = llamar('perfil.php', [], $cebra['key']);
check($r['ok'] && $r['data']['perfil']['servicios'] === ['marketing digital'] && $r['data']['calibracion']['revisadas_por_el_equipo'] === 1
    && $r['data']['calibracion']['ejemplos_no_aplica'][0]['codigo'] === 'C-2' && $r['data']['mercado']['licitaciones_36_meses'] === 2,
    'perfil.php: perfil, revisadas y ejemplos de "no aplica"');
$r = llamar('simular_perfil.php', ['agregar_servicios' => 'producción de eventos', 'agregar_exclusiones' => 'alumbrado'], $cebra['key']);
check($r['ok'] && $r['data']['mercado']['entran'] === 1 && $r['data']['perfil_actual']['servicios'] === ['marketing digital'] && str_contains($r['meta']['aviso'], 'no se guardó'),
    'simular_perfil.php: efecto, perfil actual y aviso');
$largo = implode(';', array_map(static fn (int $i): string => "servicio número $i", range(1, 20)));
check(llamar('simular_perfil.php', ['agregar_servicios' => $largo], $cebra['key'])['data']['cambios']['agregar_servicios'][19] === 'servicio número 20',
    'acepta listas largas (más de 200 caracteres)');
$r = llamar('simular_perfil.php', ['agregar_rubros' => 'xx'], $cebra['key']);
check(!$r['ok'] && $r['error']['codigo'] === 'cambios_invalidos', 'cambios inválidos: 400 con explicación');
$r = llamar('perfil.php', [], $otra['key']);
check($r['ok'] && $r['data']['perfil']['servicios'] === ['aseo'] && $r['data']['calibracion']['revisadas_por_el_equipo'] === 0, 'cada empresa ve solo su perfil');
$limitada = emitirApiKey($cebra['id'], 'solo búsqueda', ['licitaciones:leer']);
check(llamar('simular_perfil.php', ['umbral' => '40'], $limitada)['error']['codigo'] === 'permiso_insuficiente', 'sin analisis:leer no hay acceso');

seccion('Al guardar el perfil');
require_once __DIR__ . '/../config/compra_agil.php';
$caId = guardarCompraAgil(['codigo' => 'CA-EV-1', 'nombre' => 'Producción de eventos para aniversario', 'estado' => 'publicada', 'convocatoria' => 1,
    'organismo_nombre' => 'MUNICIPALIDAD DE PRUEBA', 'region' => 'Región de Valparaíso', 'region_codigo' => 5, 'fecha_publicacion' => date('Y-m-d H:i:s'),
    'fecha_cierre' => date('Y-m-d H:i:s', strtotime('+2 days')), 'moneda' => 'CLP', 'monto_disponible' => 900000, 'monto_clp' => 900000, 'total_ofertas' => 0])['id'];
reevaluarComprasAgiles(array_intersect_key(perfilesActivos(), [$cebra['id'] => true]));
$tieneCa = static fn (): bool => (bool) valor('SELECT COUNT(*) FROM oportunidades_ca WHERE account_id = ? AND compra_agil_id = ?', [$cebra['id'], $caId]);
check(!$tieneCa(), 'con el perfil de marketing, la Compra Ágil de eventos no es oportunidad');
guardarPerfil($cebra['id'], ['servicios' => ['marketing digital', 'producción de eventos']] + cargarPerfil($cebra['id']));
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/calcular_mercado.php') . ' --cuenta=' . $cebra['id'] . ' 2>&1', $salida, $codigo);
check($codigo === 0 && $tieneCa() && (int) valor('SELECT COUNT(*) FROM mercado_cuenta WHERE account_id = ?', [$cebra['id']]) === 4,
    'el proceso que se lanza al guardar recalcula el mercado y también reevalúa las Compras Ágiles');

terminar();
