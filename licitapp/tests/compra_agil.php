<?php
/**
 * Compra Ágil: normalización de la API (fechas locales con "Z", RUT, montos), cliente (ticket en el header, cuota,
 * reintentos, 400/404/429), sincronización por ventanas (que se achican si no caben), detalle solo de candidatas,
 * reevaluación al cambiar el perfil, estado después del cierre y segundo llamado, decisiones y vistas del panel,
 * alertas (línea base, nuevas, por cerrar, omitidas al cerrar), ventana de silencio, purga y aislamiento.
 * La API se simula: ninguna prueba sale a la red.
 */

putenv('APP_ENCRYPTION_KEY=' . base64_encode(str_repeat('k', 32)));
putenv('APP_URL=https://app.licitapp.test');
putenv('MAIL_TRANSPORT=log');
putenv('MAIL_LOG_DIR=' . sys_get_temp_dir() . '/licitapp_tests_ca_' . getmypid());
putenv('CHILECOMPRA_CA_PAUSA_MS=0');
putenv('CHILECOMPRA_CA_ESPERAS=0,0');
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/alertas.php';
require_once __DIR__ . '/../config/cuentas.php';

limpiarBase();

/* ------------------------------------------------------------------ API simulada */

function itemCa(string $codigo, string $nombre, array $extra = []): array
{
    $cierre = time() + 30 * 3600;
    return array_replace_recursive([
        'codigo' => $codigo,
        'nombre' => $nombre,
        'estado' => ['id_estado' => 2, 'codigo' => 'publicada', 'glosa' => 'Publicada'],
        'convocatoria' => ['estado_convocatoria' => 1, 'descripcion' => 'Primer llamado'],
        'documentos' => [['id' => 'a1', 'nombre' => 'bases.pdf']],
        'fechas' => [
            'fecha_publicacion' => date('Y-m-d H:i', time() - 600),
            'fecha_cierre' => date('Y-m-d H:i', $cierre),
            'fecha_ultimo_cambio' => date('Y-m-d\TH:i:s', time() - 300) . '.530Z',
            'fecha_cierre_primer_llamado' => date('Y-m-d\TH:i:00', $cierre) . 'Z',
            'fecha_cierre_segundo_llamado' => date('Y-m-d\TH:i:00', $cierre + 86400) . 'Z',
        ],
        'montos' => ['moneda' => 'CLP', 'monto_disponible' => 3000000, 'monto_disponible_clp' => 3000000],
        'institucion' => ['organismo_comprador' => 'MUNICIPALIDAD DE PRUEBA', 'rut' => '69.000.000-1', 'unidad_compra' => ' Adquisiciones',
            'region' => 5, 'nombre_region' => 'Región de Valparaíso '],
        'resumen' => ['total_ofertas_recibidas' => 0],
        'motivos' => ['motivo_cancelacion' => null, 'motivo_desierta' => null, 'motivo_seleccion' => null],
        'links' => ['detalle' => "/v2/compra-agil/$codigo"],
    ], $extra);
}

function detalleCa(array $item, array $productos, array $extra = []): array
{
    $d = $item;
    unset($d['montos'], $d['links']);
    return array_replace_recursive($d, [
        'descripcion' => 'Descripción de ' . $item['nombre'],
        'entrega' => ['direccion_entrega' => 'CALLE 123', 'plazo_entrega_dias' => 5],
        'presupuesto' => ['tipo_presupuesto' => 'Disponible', 'moneda' => 'CLP', 'presupuesto_estimado' => $item['montos']['monto_disponible'],
            'monto_disponible' => $item['montos']['monto_disponible'], 'monto_disponible_clp' => $item['montos']['monto_disponible_clp']],
        'id_orden_compra' => null,
        'productos_solicitados' => $productos,
        'proveedores_cotizando' => [],
        'resumen' => ['multa_sancion' => 0, 'total_ofertas_recibidas' => 0, 'total_demandas' => 0],
    ], $extra);
}

function pillCierreCaPrueba(string $fecha): string
{
    require_once __DIR__ . '/../config/web.php';
    require_once __DIR__ . '/../config/vistas.php';
    require_once __DIR__ . '/../config/vistas_compra_agil.php';
    return pillCierreCa($fecha);
}

function respuestaCa(array $payload): array
{
    return ['status' => 200, 'body' => json_encode(['success' => 'OK', 'trace' => null, 'payload' => $payload, 'errors' => null]), 'error' => null];
}

function errorCa(int $status, string $mensaje): array
{
    return ['status' => $status, 'body' => json_encode(['success' => 'NOK', 'trace' => null, 'payload' => null,
        'errors' => [['codigo' => (string) $status, 'mensaje' => $mensaje, 'detalle' => null]]]), 'error' => null];
}

$llamadas = [];
$cabeceras = [];
$cola = [];
$listado = [];
$detalles = [];
$porId = [];
transporteCompraAgil(static function (string $url, array $headers) use (&$llamadas, &$cabeceras, &$cola, &$listado, &$detalles, &$porId): array {
    $llamadas[] = $url;
    $cabeceras = $headers;
    if ($cola) {
        return array_shift($cola);
    }
    $partes = parse_url($url);
    parse_str($partes['query'] ?? '', $q);
    if (preg_match('#/v2/compra-agil/([^/?]+)$#', $partes['path'], $m)) {
        $codigo = rawurldecode($m[1]);
        return isset($detalles[$codigo]) ? respuestaCa($detalles[$codigo]) : errorCa(404, 'No existe la Compra Ágil');
    }
    $tam = (int) ($q['tamano_pagina'] ?? 15);
    if ($tam < 10 || $tam > 50) {
        return errorCa(400, 'tamano_pagina debe estar entre 10 y 50');
    }
    if (isset($q['id'])) {
        $items = isset($porId[$q['id']]) ? [$porId[$q['id']]] : [];
        return respuestaCa(['items' => $items, 'paginacion' => ['total_paginas' => $items ? 1 : 0, 'numero_pagina' => 1, 'tamano_pagina' => $tam, 'total_resultados' => count($items)]]);
    }
    $desde = substr(str_replace('T', ' ', $q['publicado_desde']), 0, 16);
    $hasta = substr(str_replace('T', ' ', $q['publicado_hasta']), 0, 16);
    $enVentana = array_values(array_filter($listado, static fn (array $it): bool => $it['fechas']['fecha_publicacion'] >= $desde && $it['fechas']['fecha_publicacion'] <= $hasta));
    usort($enVentana, static fn (array $a, array $b): int => strcmp($b['fechas']['fecha_publicacion'], $a['fechas']['fecha_publicacion']));
    $pagina = max(1, (int) ($q['numero_pagina'] ?? 1));
    return respuestaCa(['items' => array_slice($enVentana, ($pagina - 1) * $tam, $tam), 'paginacion' => ['total_paginas' => (int) ceil(count($enVentana) / $tam),
        'numero_pagina' => $pagina, 'tamano_pagina' => $tam, 'total_resultados' => count($enVentana)]]);
});

$enviados = [];
transporteChat(static function (string $url, array $cuerpo) use (&$enviados): array {
    $enviados[] = $cuerpo;
    return ['ok' => true, 'error' => ''];
});

// Una licitación del mismo organismo para que su nombre se asocie a un código y un sector.
getDB()->beginTransaction();
guardarRegistro(registroDesdeApi(detalleApi('7000-1-LE26', 'Servicio de publicidad', date('Y-m-d', strtotime('+10 days')) . 'T15:00:00')['Listado'][0]), 'api', date('Y-m-d H:i:s'));
getDB()->commit();
$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$acc = $cebra['id'];
$intentos = static fn (): int => estadoCuota()['intentos'];

seccion('Normalización de la API');
$fila = filaDesdeListadoCompraAgil(itemCa('1234-5-cot26', 'Servicio de difusión', ['fechas' => ['fecha_ultimo_cambio' => '2026-10-05T14:00:01.530Z'],
    'montos' => ['moneda' => 'UTM', 'monto_disponible' => 3, 'monto_disponible_clp' => 216453]]));
check($fila['codigo'] === '1234-5-COT26', 'El código queda en mayúsculas');
check($fila['fecha_ultimo_cambio'] === '2026-10-05 14:00:01', 'La "Z" de la API se lee como hora de Chile (no se convierte desde UTC)');
check($fila['organismo_rut'] === '69000000-1' && $fila['region_codigo'] === 5 && $fila['region'] === 'Región de Valparaíso', 'RUT normalizado, región con código y nombre sin espacios');
check($fila['moneda'] === 'UTM' && (float) $fila['monto_clp'] === 216453.0, 'Montos en UTM usan el equivalente en pesos que informa la API');
check(decodificarJson($fila['documentos']) === ['bases.pdf'], 'Guarda los nombres de los adjuntos');
check(filaDesdeListadoCompraAgil(['nombre' => 'Sin código']) === null, 'Un ítem sin código se ignora');
check(fechaParaApiCompraAgil('2026-10-05 14:18:44') === '2026-10-05T14:18:44Z', 'Los filtros se envían en hora local con la "Z" que espera la API');
$d = detalleDesdeApiCompraAgil(detalleCa(itemCa('9-9-COT26', 'Pendones'), [['codigo_producto' => 82101504, 'nombre' => 'Pendones', 'descripcion' => null, 'cantidad' => 10, 'unidad_medida' => 'UN']]));
check($d['ca']['descripcion'] === 'Descripción de Pendones' && $d['ca']['plazo_entrega_dias'] === 5 && $d['productos'][0]['codigo_producto'] === '82101504',
    'El detalle trae descripción, plazo de entrega y productos con su código UNSPSC');

seccion('Cliente: ticket, cuota y errores');
$antes = $intentos();
$llamadas = [];
$cola = [respuestaCa(['items' => [], 'paginacion' => ['total_paginas' => 0, 'numero_pagina' => 1, 'tamano_pagina' => 10, 'total_resultados' => 0]])];
listarComprasAgilesApi(['estado' => 'publicada']);
check(in_array('ticket: ticket-de-prueba', $cabeceras, true) && !str_contains($llamadas[0], 'ticket'), 'El ticket va en el header, nunca en la URL');
check(str_contains($llamadas[0], 'tamano_pagina=10'), 'Pide páginas de 10 (con 50 la API cae con 504)');
check($intentos() === $antes + 1, 'Cada llamada pasa por el controlador de cuota común');
$cola = [['status' => 504, 'body' => '{"message": "Endpoint request timed out"}', 'error' => null],
    respuestaCa(['items' => [], 'paginacion' => ['total_paginas' => 0, 'numero_pagina' => 1, 'tamano_pagina' => 10, 'total_resultados' => 0]])];
$r = listarComprasAgilesApi(['estado' => 'publicada']);
check($r['total'] === 0 && !$cola, 'Un 504 se reintenta y la segunda respuesta sirve');
check((int) valor("SELECT COUNT(*) FROM api_llamadas WHERE endpoint = 'ca_listado' AND http_status = 504") === 1, 'El 504 queda en el registro de llamadas');
$cola = [errorCa(400, 'Parámetros de consulta inválidos.')];
$n = count($llamadas);
try {
    listarComprasAgilesApi(['estado' => 'publicada']);
    $lanzo = false;
} catch (ErrorApiChileCompra $e) {
    $lanzo = str_contains($e->getMessage(), 'Parámetros de consulta inválidos');
}
check($lanzo && count($llamadas) === $n + 1, 'Un 400 no se reintenta y explica el motivo');
check(detalleCompraAgilApi('NO-EXISTE-COT26') === null, 'Un 404 en el detalle significa que no existe (null)');
$cola = [errorCa(429, 'Se ha alcanzado el límite de solicitudes permitido.')];
try {
    listarComprasAgilesApi(['estado' => 'publicada']);
    $lanzo = false;
} catch (CuotaAgotada) {
    $lanzo = true;
}
check($lanzo && compraAgilDetenidaHoy() !== null, 'Un 429 (cuota diaria del ticket) detiene la Compra Ágil por hoy');
$n = count($llamadas);
try {
    listarComprasAgilesApi(['estado' => 'publicada']);
} catch (CuotaAgotada) {
}
check(count($llamadas) === $n, 'Detenida, no vuelve a llamar a la API');
check(isset(sincronizarCompraAgil()['detenida']), 'La sincronización informa que está detenida y no hace nada');
check(estadoCuota()['detenida_motivo'] === null, 'La detención no afecta a la API de licitaciones');
guardarEstadoSync('ca_detenida', date('Y-m-d', strtotime('-1 day')) . '|cuota agotada ayer');
check(compraAgilDetenidaHoy() === null, 'Al día siguiente se puede volver a consultar');

seccion('Sincronización por ventanas de publicación');
$hace = static fn (int $min): string => date('Y-m-d H:i', time() - $min * 60);
$itemA = itemCa('100-1-COT26', 'Servicio de difusión radial para campaña de invierno', ['fechas' => ['fecha_publicacion' => $hace(12)]]);
$itemB = itemCa('100-2-COT26', 'Compra de agua mineral', ['fechas' => ['fecha_publicacion' => $hace(11)]]);
$itemC = itemCa('100-3-COT26', 'Diseño gráfico de pendones', ['fechas' => ['fecha_publicacion' => $hace(10), 'fecha_cierre' => date('Y-m-d H:i', time() + 31 * 3600)],
    'institucion' => ['organismo_comprador' => 'HOSPITAL SIN LICITACIONES', 'region' => 13, 'nombre_region' => 'Región Metropolitana de Santiago']]);
$itemD = itemCa('100-4-COT26', 'Difusión y uniformes para el personal', ['fechas' => ['fecha_publicacion' => $hace(9)]]);
$listado = [$itemA, $itemB, $itemC, $itemD];
$detalles = [
    '100-1-COT26' => detalleCa($itemA, [['codigo_producto' => 82101504, 'nombre' => 'Publicidad radial', 'descripcion' => 'Frases radiales', 'cantidad' => 1, 'unidad_medida' => 'UN']]),
    '100-3-COT26' => detalleCa($itemC, [['codigo_producto' => 82141502, 'nombre' => 'Diseño gráfico', 'descripcion' => null, 'cantidad' => 20, 'unidad_medida' => 'UN']]),
];
refrescarOrganismosNombres(true);
$llamadas = [];
$res = sincronizarCompraAgil(['desde' => date('Y-m-d H:i:s', time() - 1200), 'max_estados' => 0]);
check($res['nuevas'] === 4 && $res['al_dia'] === true, 'Guarda las cuatro publicadas en la ventana y queda al día');
check($res['candidatas'] === 2, 'Candidatas: las dos que calzan con el perfil (la de uniformes cae por exclusión)');
check($res['detalles'] === 2 && count(array_filter($llamadas, static fn (string $u): bool => str_contains($u, '/v2/compra-agil/'))) === 2,
    'Pide el detalle solo de las candidatas');
$a = compraAgilPorCodigo('100-1-COT26');
$c = compraAgilPorCodigo('100-3-COT26');
check($a['organismo_codigo'] === '7000' && $c['organismo_codigo'] === null, 'Asocia el organismo por su nombre; uno sin licitaciones queda sin código');
check($a['detalle_at'] !== null && $a['descripcion'] !== null && (int) valor('SELECT COUNT(*) FROM compra_agil_productos WHERE compra_agil_id = ?', [$a['id']]) === 1,
    'La candidata queda con descripción y productos');
check(compraAgilPorCodigo('100-2-COT26')['detalle_at'] === null, 'La que no calza queda solo con los datos del listado');
$op = static function (string $codigo, int $cuenta): array|false {
    $s = getDB()->prepare('SELECT o.* FROM oportunidades_ca o JOIN compras_agiles c ON c.id = o.compra_agil_id WHERE c.codigo = ? AND o.account_id = ?');
    $s->execute([$codigo, $cuenta]);
    return $s->fetch();
};
$opA = $op('100-1-COT26', $acc);
check($opA !== false && (int) $opA['solo_nombre'] === 0 && (int) $opA['score'] >= 60, "Con el detalle suma el rubro UNSPSC: {$opA['score']} puntos");
check($op('100-2-COT26', $acc) === false, 'Sin coincidencia no hay oportunidad');
check((int) $op('100-4-COT26', $acc)['descartada'] === 1, 'La de uniformes queda descartada por la exclusión del perfil');
check(leerEstadoSync('ca_publicadas_hasta') !== null, 'Guarda hasta dónde leyó');
$llamadas = [];
$res = sincronizarCompraAgil(['max_estados' => 0]);
check($res['nuevas'] === 0 && $res['detalles'] === 0 && count($llamadas) === 1, 'La siguiente corrida relee solo el traslape de 5 minutos y no repite detalles');

$listado = [];
for ($i = 0; $i < 35; $i++) {
    $listado[] = itemCa("200-$i-COT26", "Compra de insumos $i", ['fechas' => ['fecha_publicacion' => $hace(29 - (int) floor($i * 0.8))]]);
}
guardarEstadoSync('ca_publicadas_hasta', null);
$llamadas = [];
$res = sincronizarCompraAgil(['desde' => date('Y-m-d H:i:s', time() - 1800), 'max_paginas' => 3, 'sin_detalles' => true, 'max_estados' => 0]);
$marca = leerEstadoSync('ca_publicadas_hasta');
check($res['paginas'] === 3 && $res['al_dia'] === false, 'Con pocas páginas disponibles no alcanza a quedar al día');
check($marca !== null && $marca < date('Y-m-d H:i:s', time() - 300), 'La ventana se achicó para caber: la marca avanzó solo hasta lo leído completo');
$res = sincronizarCompraAgil(['sin_detalles' => true, 'max_estados' => 0]);
check($res['al_dia'] === true && (int) valor("SELECT COUNT(*) FROM compras_agiles WHERE codigo LIKE '200-%'") === 35, 'La corrida siguiente completa el resto sin perder ninguna');

seccion('Reevaluación al cambiar el perfil');
$perfil = perfilCebra();
$perfil['servicios'][] = 'agua mineral';
guardarPerfil($acc, $perfil);
$res = sincronizarCompraAgil(['sin_novedades' => true, 'sin_detalles' => true, 'max_estados' => 0]);
check($res['reevaluadas'] > 0 && $op('100-2-COT26', $acc) !== false, 'Al agregar «agua mineral» al perfil, esa Compra Ágil pasa a ser oportunidad sin llamar a la API');
guardarPerfil($acc, perfilCebra());
sincronizarCompraAgil(['sin_novedades' => true, 'sin_detalles' => true, 'max_estados' => 0]);
check($op('100-2-COT26', $acc) === false, 'Al quitarlo, deja de serlo');

seccion('Decisiones y vistas del panel');
$umbral = 50;
$abiertas = listarComprasAgilesCuenta($acc, 'abiertas', $umbral, [], 'cierre', 20, 0);
check(array_column($abiertas, 'codigo') === ['100-1-COT26', '100-3-COT26'], 'Abiertas para ti: las dos sobre el umbral, la que cierra primero arriba');
check(count(listarComprasAgilesCuenta($acc, 'abiertas', $umbral, ['region' => 13], 'cierre', 20, 0)) === 1, 'Filtra por región');
check(count(listarComprasAgilesCuenta($acc, 'abiertas', $umbral, ['q' => 'pendones'], 'cierre', 20, 0)) === 1, 'Busca por nombre');
check(count(listarComprasAgilesCuenta($acc, 'abiertas', $umbral, ['llamado' => '2'], 'cierre', 20, 0)) === 0, 'Filtra por llamado');
getDB()->prepare('INSERT INTO cuentas_objetivo (account_id, organismo_codigo, organismo_nombre, nivel) VALUES (?, ?, ?, 1)')->execute([$acc, '7000', 'MUNICIPALIDAD DE PRUEBA']);
$soloCuentas = listarComprasAgilesCuenta($acc, 'abiertas', $umbral, ['cuentas' => true], 'cierre', 20, 0);
check(array_column($soloCuentas, 'codigo') === ['100-1-COT26'] && (int) $soloCuentas[0]['cuenta_nivel'] === 1, 'Solo cuentas objetivo, con su nivel');
guardarDecisionCompraAgil($acc, '100-1-cot26', null, 'interesa', 'La cotiza Ana');
$conteos = conteosComprasAgiles($acc, $umbral, []);
check($conteos['abiertas'] === 1 && $conteos['cotizando'] === 1, 'Marcarla «Cotizar» la mueve de Abiertas a Cotizando');
guardarDecisionCompraAgil($acc, '100-1-COT26', null, 'cotizada');
check(decisionCompraAgil($acc, (int) $a['id'])['nota'] === 'La cotiza Ana', 'Cambiar el estado sin nota conserva la nota');
guardarDecisionCompraAgil($acc, '100-1-COT26', null, 'cotizada', '');
check(decisionCompraAgil($acc, (int) $a['id'])['nota'] === null, 'Una nota vacía la borra');
guardarDecisionCompraAgil($acc, '100-3-COT26', null, 'descartada');
$conteos = conteosComprasAgiles($acc, $umbral, []);
check($conteos['abiertas'] === 0 && $conteos['descartadas'] === 2, 'Descartadas: la marcada y la que choca con exclusiones');
try {
    guardarDecisionCompraAgil($acc, '100-1-COT26', null, 'adjudicada');
    $lanzo = false;
} catch (InvalidArgumentException) {
    $lanzo = true;
}
check($lanzo, 'Un estado inventado se rechaza');
try {
    guardarDecisionCompraAgil($acc, 'NO-EXISTE', null, 'interesa');
    $lanzo = false;
} catch (InvalidArgumentException) {
    $lanzo = true;
}
check($lanzo, 'Una Compra Ágil que no está en el índice se rechaza');
guardarDecisionCompraAgil($acc, '100-3-COT26', null, '');
check(decisionCompraAgil($acc, (int) $c['id']) === null, 'Quitar la marca borra la decisión');
check(array_column(comprasAgilesDeOrganismo($acc, '7000'), 'codigo') === ['100-1-COT26'], 'Ficha del comprador: sus Compras Ágiles abiertas que calzan');

seccion('Estado después del cierre y segundo llamado');
getDB()->prepare("UPDATE compras_agiles SET fecha_cierre = NOW() - INTERVAL 2 HOUR WHERE codigo IN ('100-1-COT26', '100-3-COT26')")->execute();
$porId['100-1-COT26'] = itemCa('100-1-COT26', $itemA['nombre'], ['estado' => ['id_estado' => 3, 'codigo' => 'cerrada', 'glosa' => 'Cerrada'],
    'fechas' => ['fecha_publicacion' => $itemA['fechas']['fecha_publicacion'], 'fecha_cierre' => date('Y-m-d H:i', time() - 7200)], 'resumen' => ['total_ofertas_recibidas' => 4]]);
$porId['100-3-COT26'] = itemCa('100-3-COT26', $itemC['nombre'], ['convocatoria' => ['estado_convocatoria' => 2, 'descripcion' => 'Segundo llamado'],
    'fechas' => ['fecha_publicacion' => $itemC['fechas']['fecha_publicacion'], 'fecha_cierre' => date('Y-m-d H:i', time() + 20 * 3600)],
    'institucion' => $itemC['institucion']]);
$res = sincronizarCompraAgil(['sin_novedades' => true, 'sin_detalles' => true]);
$a = compraAgilPorCodigo('100-1-COT26');
$c = compraAgilPorCodigo('100-3-COT26');
check($res['estados'] === 2, 'Consulta el estado de la cotizada y de la candidata sobre el umbral');
check($a['estado'] === 'cerrada' && (int) $a['total_ofertas'] === 4 && $a['estado_at'] !== null, 'La cotizada queda cerrada con sus cotizaciones recibidas');
check((int) $c['convocatoria'] === 2 && $c['estado'] === 'publicada', 'La otra pasó a segundo llamado y vuelve a estar abierta');
check(array_column(listarComprasAgilesCuenta($acc, 'abiertas', $umbral, ['llamado' => '2'], 'cierre', 20, 0), 'codigo') === ['100-3-COT26'], 'Aparece en las abiertas del segundo llamado');
$res = sincronizarCompraAgil(['sin_novedades' => true, 'sin_detalles' => true]);
check($res['estados'] === 0, 'No vuelve a consultar lo que ya revisó');

seccion('Alertas');
guardarConfigAlertas($acc, ['chat_activo' => 1, 'chat_webhook' => 'https://chat.googleapis.com/v1/spaces/AAAA/messages?key=k&token=t',
    'avisar_nuevas' => 1, 'avisar_cambios' => 1, 'avisar_cierre_dias' => 3, 'avisar_compra_agil' => 1]);
$ev = generarEventosAlertas($acc);
check($ev['ca_nueva'] === 0 && configAlertas($acc)['ca_linea_base_at'] !== null, 'La primera revisión fija la línea base: lo ya abierto no se anuncia');
$itemE = itemCa('100-5-COT26', 'Campaña de difusión en redes sociales', ['fechas' => ['fecha_publicacion' => date('Y-m-d H:i')]]);
$itemF = itemCa('100-6-COT26', 'Diseño gráfico de afiches', ['fechas' => ['fecha_publicacion' => date('Y-m-d H:i'), 'fecha_cierre' => date('Y-m-d H:i', time() + 1800)]]);
$listado = [$itemE, $itemF];
sincronizarCompraAgil(['sin_detalles' => true, 'max_estados' => 0]);
$ev = generarEventosAlertas($acc);
check($ev['ca_nueva'] === 1, 'Avisa la nueva sobre el umbral; la que cierra en menos de una hora no');
guardarDecisionCompraAgil($acc, '100-3-COT26', null, 'interesa');
getDB()->prepare("UPDATE compras_agiles SET fecha_cierre = NOW() + INTERVAL 2 HOUR WHERE codigo = '100-3-COT26'")->execute();
$ev = generarEventosAlertas($acc);
check($ev['ca_cierre'] === 1 && $ev['ca_nueva'] === 0, 'Avisa la marcada «Cotizar» que cierra en las próximas 4 horas, una sola vez');
$enviados = [];
$envio = enviarChatPendientes($acc);
$texto = $enviados[0]['text'] ?? '';
check($envio['enviados'] === 2 && str_contains($texto, '⚡ Compra Ágil') && str_contains($texto, '⏰ Compra Ágil cierra'), 'Google Chat recibe un mensaje con las dos');
check(str_contains($texto, 'https://app.licitapp.test/panel/compra_agil_ficha.php?codigo=100-5-COT26'), 'El enlace lleva a la ficha de la Compra Ágil en el panel');
check(strpos($texto, '⏰ Compra Ágil cierra') < strpos($texto, '⚡ Compra Ágil:'), 'Lo que está por cerrar va primero');
$itemG = itemCa('100-7-COT26', 'Producción audiovisual de video institucional', ['fechas' => ['fecha_publicacion' => date('Y-m-d H:i')]]);
$listado = [$itemG];
sincronizarCompraAgil(['sin_detalles' => true, 'max_estados' => 0]);
generarEventosAlertas($acc);
getDB()->prepare("UPDATE compras_agiles SET fecha_cierre = NOW() - INTERVAL 1 MINUTE WHERE codigo = '100-7-COT26'")->execute();
$enviados = [];
enviarChatPendientes($acc);
check($enviados === [] && valor("SELECT e.chat_estado FROM alertas_eventos e JOIN compras_agiles c ON c.id = e.compra_agil_id WHERE c.codigo = '100-7-COT26'") === 'omitido',
    'Si cerró antes de enviarse, el aviso se omite en vez de llegar tarde');
guardarConfigAlertas($acc, ['chat_activo' => 1, 'avisar_nuevas' => 1, 'avisar_compra_agil' => 0]);
$listado = [itemCa('100-8-COT26', 'Servicio de community manager', ['fechas' => ['fecha_publicacion' => date('Y-m-d H:i')]])];
sincronizarCompraAgil(['sin_detalles' => true, 'max_estados' => 0]);
check(generarEventosAlertas($acc)['ca_nueva'] === 0, 'Con el aviso de Compra Ágil apagado no se generan eventos');

seccion('Ventana de silencio');
$silencio = ventanasSilencio($acc, ['7000'])['7000'] ?? [];
$compra = array_values(array_filter($silencio, static fn (array $s): bool => $s['tipo'] === 'compra_agil'));
check(count($compra) === 1 && $compra[0]['codigo_externo'] === '100-1-COT26', 'La Compra Ágil cotizada impone silencio con su organismo mientras se evalúa');
check(str_contains(mensajeSilencio($compra), 'la Compra Ágil 100-1-COT26'), 'El mensaje nombra la Compra Ágil');
guardarDecisionCompraAgil($acc, '100-1-COT26', null, 'perdida');
check(array_filter(ventanasSilencio($acc, ['7000'])['7000'] ?? [], static fn (array $s): bool => $s['tipo'] === 'compra_agil') === [], 'Con el resultado registrado, el silencio termina');

seccion('Historial desde el ZIP mensual de cotizaciones');
require_once __DIR__ . '/../config/ingesta_cot.php';
const CAB_COT = ['NombreOOPP', 'RazonSocialUnidaddeCompra', 'NombreUnidaddeCompra', 'RUTUnidaddeCompra', 'CodigoUnidaddeCompra', 'CodigoCotizacion',
    'NombreCotizacion', 'DescripcionCotizacion', 'DireccionEntrega', 'Region', 'FechaPublicacionParaCotizar', 'FechaCierreParaCotizar', 'PlazoEntrega',
    'MontoTotalDisponble', 'ProductoCotizado', 'CodigoProducto', 'NombreProductoGenerico', 'CantidadSolicitada', 'Estado', 'NOMBRECONTACTO',
    'RazonSocialProveedor', 'RUTProveedor', 'Tamano', 'DetalleCotizacion', 'ProveedorSeleccionado', 'moneda', 'MontoTotal', 'NombreCriterio',
    'CodigoOC', 'EstadoOC', 'FechaAceptacionOCProveedor', 'MotivoCancelacion', 'ConsideraRequisitosMedioambientales', 'ConsideraRequisitosImpactoSocialEconomico'];

function filaCot(string $codigo, string $nombre, string $producto, string $rut, string $proveedor, string $monto, bool $seleccionada): array
{
    return array_merge(array_fill_keys(CAB_COT, 'NA'), [
        'NombreOOPP' => 'MUNICIPALIDAD DE PRUEBA', 'NombreUnidaddeCompra' => 'ADQUISICIONES', 'RUTUnidaddeCompra' => '69.000.000-1',
        'CodigoCotizacion' => $codigo, 'NombreCotizacion' => $nombre, 'DescripcionCotizacion' => "Detalle de $nombre", 'Region' => 'Región de Valparaíso',
        'FechaPublicacionParaCotizar' => date('Y-m-d', strtotime('-20 days')), 'FechaCierreParaCotizar' => date('Y-m-d', strtotime('-19 days')),
        'PlazoEntrega' => '5', 'MontoTotalDisponble' => '6e+05', 'ProductoCotizado' => "Detalle de $nombre", 'CodigoProducto' => $producto,
        'NombreProductoGenerico' => 'Producto genérico', 'CantidadSolicitada' => '10', 'Estado' => 'Proveedor seleccionado',
        'NOMBRECONTACTO' => 'JUANA CONTACTO PRIVADO', 'RazonSocialProveedor' => $proveedor, 'RUTProveedor' => $rut, 'Tamano' => 'MiPyme',
        'ProveedorSeleccionado' => $seleccionada ? 'si' : 'no', 'moneda' => 'CLP', 'MontoTotal' => $monto,
        'NombreCriterio' => $seleccionada ? 'Precio más bajo' : 'NA', 'CodigoOC' => $seleccionada ? '1-1-AG26' : 'NA',
    ]);
}

function zipCot(array $archivos): string
{
    $ruta = tempnam(sys_get_temp_dir(), 'licitapp_cot_') . '.zip';
    $zip = new ZipArchive();
    $zip->open($ruta, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($archivos as $nombre => $filas) {
        $csv = fopen('php://temp', 'w+');
        fputcsv($csv, CAB_COT, ';', '"', '');
        foreach ($filas as $f) {
            fputcsv($csv, array_values($f), ';', '"', '');
        }
        rewind($csv);
        $zip->addFromString($nombre, mb_convert_encoding(stream_get_contents($csv), 'Windows-1252', 'UTF-8'));
    }
    $zip->close();
    return $ruta;
}

check(estadoCompraAgilZip('Proveedor seleccionado') === 'proveedor_seleccionado' && estadoCompraAgilZip('Cerrada') === 'cerrada', 'Lee el estado en texto del ZIP');
check(regionCodigoDesdeTexto('Región del Libertador General Bernardo O´Higgins') === 6 && regionCodigoDesdeTexto('Región de Los Ríos') === 14
    && regionCodigoDesdeTexto('Región de Los Lagos') === 10, 'Convierte el nombre de la región en su código');
// Meses relativos a hoy: el vocabulario solo considera los últimos meses cargados.
$mesCot = date('Y-m', strtotime('first day of last month'));
$mesVocabulario = date('Y-m', strtotime('first day of -2 months'));
getDB()->prepare('UPDATE perfiles SET rut_empresa = ? WHERE account_id = ?')->execute(['76.123.456-7', $acc]);
$zipCot = zipCot([
    'COT1_2026-09.csv' => [
        filaCot('900-1-COT26', 'Impresión de pendones', '82101504', '76.123.456-7', 'CEBRA SPA', '450000', true),
        filaCot('900-1-COT26', 'Impresión de pendones', '82101504', '77.000.000-1', 'IMPRENTA RIVAL LTDA', '520000', false),
        filaCot('900-2-COT26', 'Compra de agua mineral', '50202310', '78.000.000-2', 'AGUAS DEL SUR', '90000', true),
        filaCot('900-3-COT26', 'Servicio de difusión radial', '80111600', '79.000.000-3', 'RADIO UNO', '700000', false),
    ],
    'COT2_2026-09.csv' => [
        filaCot('900-3-COT26', 'Servicio de difusión radial', '80111600', '79.500.000-4', 'RADIO DOS', '650000', true),
        filaCot('900-4-COT26', 'Compra de resmas de papel', '14111500', '76.123.456-7', 'CEBRA SPA', '100000', false),
        filaCot('900-4-COT26', 'Compra de resmas de papel', '14111500', '80.000.000-5', 'PAPELERA', '90000', true),
        filaCot('100-1-COT26', 'Servicio de difusión radial para campaña de invierno', '82101504', '76.123.456-7', 'CEBRA SPA', '800000', true),
        filaCot('100-1-COT26', 'Servicio de difusión radial para campaña de invierno', '82101504', '81.000.000-6', 'OTRA AGENCIA', '900000', false),
    ],
]);
$cierreApi = compraAgilPorCodigo('100-1-COT26')['fecha_cierre'];
$r = ingestarCotizacionesMes($mesCot, ['archivo' => $zipCot]);
check($r['estado'] === 'completado' && $r['filas'] === 9 && $r['compras_agiles'] === 5, 'Lee los dos CSV del ZIP: 9 filas de 5 Compras Ágiles');
check($r['guardadas'] === 4 && $r['nuevas'] === 3 && compraAgilPorCodigo('900-2-COT26') === null,
    'Guarda solo las que sirven: por rubro, por texto o porque cotizó la empresa (la de agua mineral no)');
$c1 = compraAgilPorCodigo('900-1-COT26');
check($c1['fuente'] === 'zip' && $c1['estado'] === 'proveedor_seleccionado' && $c1['organismo_codigo'] === '7000' && (int) $c1['region_codigo'] === 5,
    'Guarda estado, organismo asociado y región');
check((float) $c1['monto_disponible'] === 600000.0 && $c1['codigo_oc'] === '1-1-AG26' && $c1['motivo'] === 'Precio más bajo',
    'Monto disponible en notación científica, orden de compra y criterio de selección');
$q1 = cotizacionesCompraAgil((int) $c1['id']);
check(count($q1) === 2 && (int) $q1[0]['seleccionada'] === 1 && $q1[0]['proveedor_rut'] === '76123456-7' && (int) $q1[0]['monto_clp'] === 450000,
    'Cotizaciones con proveedor, monto y la seleccionada primero');
$c3 = compraAgilPorCodigo('900-3-COT26');
check(count(cotizacionesCompraAgil((int) $c3['id'])) === 2 && (int) $c3['total_ofertas'] === 2, 'Junta las filas de una Compra Ágil repartida en los dos archivos');
check((int) valor("SELECT COUNT(*) FROM compras_agiles WHERE CONCAT_WS(' ', nombre, descripcion, unidad_compra, direccion_entrega, motivo) LIKE '%JUANA%'") === 0,
    'El nombre del contacto del comprador no se guarda');
check(decisionCompraAgil($acc, (int) $c1['id'])['estado'] === 'ganada', 'Con el RUT del perfil, la que la empresa ganó queda como ganada');
check(decisionCompraAgil($acc, (int) compraAgilPorCodigo('900-4-COT26')['id'])['estado'] === 'perdida', 'La que cotizó y eligieron a otro queda como perdida');
check(decisionCompraAgil($acc, (int) $a['id'])['estado'] === 'perdida', 'Nunca pisa un resultado marcado a mano');
$a = compraAgilPorCodigo('100-1-COT26');
check($a['fecha_cierre'] === $cierreApi && $a['estado'] === 'proveedor_seleccionado' && $a['fuente'] === 'zip',
    'Si ya estaba por la API conserva su cierre con hora y actualiza el estado');
check(array_column(productosCompraAgil([(int) $a['id']])[(int) $a['id']], 'nombre') === ['Publicidad radial'], 'Conserva los productos que trajo la API');
$opPendones = $op('900-1-COT26', $acc);
check($opPendones !== false && (int) $opPendones['score'] > 0 && (int) $opPendones['solo_nombre'] === 0,
    'El historial del ZIP también queda con afinidad (la búsqueda no lo muestra «fuera de tu perfil»)');
check(compraAgilPorCodigo('900-4-COT26') !== null && $op('900-4-COT26', $acc) === false,
    'Una guardada solo porque cotizó la empresa, y que no calza con el perfil, sigue sin afinidad');
guardarCompraAgil(filaDesdeListadoCompraAgil($porId['100-1-COT26']));
check(compraAgilPorCodigo('100-1-COT26')['fuente'] === 'zip', 'Si la API la vuelve a tocar, sigue marcada con historial y la purga no la borra');
$r = ingestarCotizacionesMes($mesCot, ['archivo' => $zipCot]);
check($r['nuevas'] === 0 && $r['resultados_propios'] === 0 && (int) valor('SELECT COUNT(*) FROM compra_agil_cotizaciones') === 8,
    'Procesar el mismo archivo otra vez no duplica nada');
$ref = referenciasCompraAgil(compraAgilPorCodigo('100-5-COT26'), [['codigo_producto' => '82101504']]);
check($ref['n'] === 2 && array_column($ref['filas'], 'codigo') === ['100-1-COT26', '900-1-COT26'] && (int) $ref['filas'][1]['monto_ganador'] === 450000,
    'Precios de referencia: Compras Ágiles resueltas con el mismo producto, la más reciente primero');
check(referenciasCompraAgil(compraAgilPorCodigo('100-5-COT26'), [])['filas'] === [], 'Sin productos no hay con qué comparar');

$filasVocabulario = [];
foreach (['Pendones roller para feria', 'Pendón colgante para operativo', 'Impresión de pendones institucionales', 'Pendones para aniversario'] as $i => $n) {
    $filasVocabulario[] = filaCot("910-$i-COT26", $n, '82101504', '77.000.000-1', 'IMPRENTA RIVAL LTDA', '300000', true);
}
$filasVocabulario[] = filaCot('910-9-COT26', 'Pendones de tela para gimnasio', '56101500', '77.000.000-1', 'IMPRENTA RIVAL LTDA', '300000', true);
$filasVocabulario[] = filaCot('911-1-COT26', 'Compra de resmas para oficina', '14111500', '80.000.000-5', 'PAPELERA', '90000', true);
$r = ingestarCotizacionesMes($mesVocabulario, ['archivo' => zipCot(['COT1_2026-08.csv' => $filasVocabulario])]);
$pendon = getDB()->prepare("SELECT en_rubro, total FROM vocabulario_ca WHERE account_id = ? AND mes = ? AND palabra = 'pendon'");
$pendon->execute([$acc, $mesVocabulario]);
check($r['vocabulario'] > 0 && $pendon->fetch(PDO::FETCH_NUM) === [4, 5], 'Aprende el vocabulario del rubro: «pendón» aparece en 5 nombres y 4 eran del rubro');
check(array_keys(vocabularioCompraAgil()) === ['pendon'], 'Solo pasa al vocabulario la palabra con historial suficiente (4 del rubro y 30 % de precisión)');
check(palabrasDelRubro('PENDÓN ROLLER PARA LA FERIA COSTUMBRISTA', vocabularioCompraAgil()) === ['pendon'], 'Reconoce la palabra en un nombre nuevo, sin tildes y en singular');
$listado = [itemCa('100-9-COT26', 'Pendón roller para la feria costumbrista', ['fechas' => ['fecha_publicacion' => date('Y-m-d H:i')]]),
    itemCa('100-10-COT26', 'Compra de agua mineral para operativo', ['fechas' => ['fecha_publicacion' => date('Y-m-d H:i')]])];
$res = sincronizarCompraAgil(['sin_detalles' => true, 'max_estados' => 0]);
check($res['por_vocabulario'] === 1 && $res['candidatas'] === 0, 'Sin servicios del perfil en el nombre, la del pendón se marca para pedir su detalle por el vocabulario');
check((int) valor("SELECT COUNT(*) FROM trabajos WHERE tipo = 'detalle_ca' AND clave = '100-9-COT26' AND estado = 'pendiente' AND prioridad > 200") === 1,
    'Queda en la cola detrás de las que calzan por el nombre');
check((int) valor("SELECT COUNT(*) FROM trabajos WHERE tipo = 'detalle_ca' AND clave = '100-10-COT26'") === 0, 'La de agua mineral no gasta una llamada');

seccion('Historial abierto en el ZIP y reevaluación del historial');
// Una del ZIP mensual que seguía abierta: el ZIP trae el cierre sin hora y es una foto de días atrás.
$filasAbierta = [filaCot('920-1-COT26', 'Diseño gráfico de afiches para campaña', '82141502', '77.000.000-1', 'IMPRENTA RIVAL LTDA', '300000', false)];
$filasAbierta[0]['Estado'] = 'Publicada';
$filasAbierta[0]['FechaPublicacionParaCotizar'] = date('Y-m-d', strtotime('-2 days'));
$filasAbierta[0]['FechaCierreParaCotizar'] = date('Y-m-d', strtotime('+2 days'));
ingestarCotizacionesMes($mesCot, ['archivo' => zipCot(['COT1.csv' => $filasAbierta])]);
$abiertaZip = compraAgilPorCodigo('920-1-COT26');
check(str_ends_with($abiertaZip['fecha_cierre'], ' 00:00:00') && str_contains(pillCierreCaPrueba($abiertaZip['fecha_cierre']), 'Cierra el'),
    'Una abierta del ZIP muestra solo el día de cierre, sin inventar la hora');
$porId['920-1-COT26'] = itemCa('920-1-COT26', 'Diseño gráfico de afiches para campaña', ['fechas' => ['fecha_publicacion' => date('Y-m-d H:i', strtotime('-2 days')),
    'fecha_cierre' => date('Y-m-d', strtotime('+2 days')) . ' 15:30']]);
$res = sincronizarCompraAgil(['sin_novedades' => true, 'sin_detalles' => true]);
$abiertaZip = compraAgilPorCodigo('920-1-COT26');
check($abiertaZip['fecha_cierre'] === date('Y-m-d', strtotime('+2 days')) . ' 15:30:00' && $abiertaZip['estado_at'] !== null && $abiertaZip['fuente'] === 'zip',
    'La sincronización confirma en la API su estado y la hora real de cierre, y conserva su historial');
$perfil = perfilCebra();
$perfil['servicios'][] = 'afiches';
guardarPerfil($acc, $perfil);
$antes = (int) $op('900-1-COT26', $acc)['score'];
sincronizarCompraAgil(['sin_novedades' => true, 'sin_detalles' => true, 'max_estados' => 0]);
check(str_contains((string) $op('920-1-COT26', $acc)['desglose'], 'afiches') && (int) $op('900-1-COT26', $acc)['score'] === $antes,
    'Al cambiar el perfil se reevalúa todo lo guardado, también lo cerrado');
guardarPerfil($acc, perfilCebra());
sincronizarCompraAgil(['sin_novedades' => true, 'sin_detalles' => true, 'max_estados' => 0]);

seccion('Búsqueda en todas las Compras Ágiles');
$codigos = static fn (array $filas): array => array_column($filas, 'codigo');
$agua = buscarComprasAgiles($acc, ['q' => 'agua mineral'], 'cierre', 20, 0);
$ordenados = $codigos($agua);
sort($ordenados);
check($ordenados === ['100-10-COT26', '100-2-COT26'] && $agua[0]['score'] === null && $agua[1]['score'] === null, 'Encuentra las que no calzan con el perfil, sin puntaje');
check($codigos(buscarComprasAgiles($acc, ['q' => 'PENDONES'], 'cierre', 20, 0)) === ['100-3-COT26', '100-9-COT26'],
    'Plural y mayúsculas encuentran «Pendón» sin importar tildes, la que cierra primero arriba');
check(count(buscarComprasAgiles($acc, ['q' => 'pendones', 'estado' => 'cerradas'], 'recientes', 20, 0)) === 5, 'En las cerradas busca también el historial del ZIP');
check($codigos(buscarComprasAgiles($acc, ['q' => 'publicidad radial', 'estado' => 'todas'], 'recientes', 20, 0)) === ['100-1-COT26'], 'Busca en los productos de la Compra Ágil');
check($codigos(buscarComprasAgiles($acc, ['q' => 'hospital sin licitaciones'], 'cierre', 20, 0)) === ['100-3-COT26'], 'Busca por organismo');
check($codigos(buscarComprasAgiles($acc, ['q' => '100-9-cot26', 'estado' => 'todas'], 'cierre', 20, 0)) === ['100-9-COT26'], 'Un código exacto la trae directo');
check(contarBusquedaCa($acc, ['q' => 'agua']) === 2 && contarBusquedaCa($acc, ['q' => 'agua', 'estado' => 'todas']) >= 2, 'Los conteos coinciden con la lista');
check(buscarComprasAgiles($acc, ['q' => 'agua mineral', 'region' => 13], 'cierre', 20, 0) === [], 'Respeta el filtro de región');
$conPerfil = buscarComprasAgiles($acc, ['q' => 'pendones', 'estado' => 'todas', 'afinidad' => 'perfil', 'umbral' => 50], 'recientes', 50, 0);
check($conPerfil && !array_filter($conPerfil, static fn (array $c): bool => (int) $c['score'] < 50 || (int) $c['op_descartada'] === 1),
    'El filtro «Calzan con tu perfil» deja solo las sobre el umbral');
check(contarBusquedaCa($acc, ['q' => 'pendones', 'estado' => 'todas', 'afinidad' => 'perfil', 'umbral' => 50]) < contarBusquedaCa($acc, ['q' => 'pendones', 'estado' => 'todas']),
    'Sin ese filtro aparecen también las que no calzan');

seccion('Purga y aislamiento');
check(conteosComprasAgiles($acc, 50, [])['descartadas'] === (int) valor("SELECT COUNT(*) FROM decisiones_ca WHERE account_id = ? AND estado = 'descartada'", [$acc])
    + (int) valor('SELECT COUNT(*) FROM oportunidades_ca o JOIN compras_agiles c ON c.id = o.compra_agil_id LEFT JOIN decisiones_ca d ON d.compra_agil_id = c.id AND d.account_id = o.account_id
        WHERE o.account_id = ? AND o.descartada = 1 AND d.compra_agil_id IS NULL AND ' . SQL_CA_ABIERTA, [$acc]),
    'Descartadas: solo las marcadas y las abiertas que chocan con exclusiones (no el historial)');
$otra = crearCuentaConPerfil('Otra', ['servicios' => ['agua mineral'], 'umbral' => 40]);
sincronizarCompraAgil(['sin_novedades' => true, 'sin_detalles' => true, 'max_estados' => 0]);
check($op('100-2-COT26', $otra['id']) !== false && $op('100-1-COT26', $otra['id']) === false, 'Cada empresa tiene sus propias oportunidades');
check(listarComprasAgilesCuenta($otra['id'], 'resultados', 40, [], 'cierre', 20, 0) === [], 'Las decisiones de una empresa no aparecen en otra');
guardarDecisionCompraAgil($otra['id'], '100-1-COT26', null, 'interesa');
check(decisionCompraAgil($acc, (int) $a['id'])['estado'] === 'perdida', 'Decidir en otra empresa no cambia la propia');
getDB()->exec("INSERT INTO compras_agiles (codigo, nombre, estado, organismo_nombre, fecha_publicacion, fecha_cierre)
    VALUES ('300-1-COT26', 'Vieja sin interés', 'cerrada', 'X', NOW() - INTERVAL 10 DAY, NOW() - INTERVAL 9 DAY),
           ('300-2-COT26', 'Vieja del ZIP', 'cerrada', 'X', NOW() - INTERVAL 10 DAY, NOW() - INTERVAL 9 DAY)");
getDB()->exec("UPDATE compras_agiles SET fuente = 'zip' WHERE codigo = '300-2-COT26'");
getDB()->exec("UPDATE compras_agiles SET fecha_cierre = NOW() - INTERVAL 9 DAY WHERE codigo = '100-1-COT26'");
check(purgarComprasAgiles(true) === 1, 'La purga borra solo la cerrada hace más de 7 días sin interés de nadie');
check(compraAgilPorCodigo('100-1-COT26') !== null && compraAgilPorCodigo('300-2-COT26') !== null, 'Conserva las que alguien decidió y el historial del ZIP');

seccion('Cuota agotada');
getDB()->prepare('UPDATE api_cuota SET intentos = ? WHERE fecha = ?')->execute([topeDiario(), fechaCuota()]);
$llamadas = [];
$res = sincronizarCompraAgil(['max_estados' => 0]);
check(isset($res['sin_cuota']) && $llamadas === [], 'Sin presupuesto del día no llama a la API y lo informa');

terminar();
