<?php
/**
 * Cliente de la API de Compra Ágil v2 (https://api2.mercadopublico.cl/v2/compra-agil), probado el 5 de octubre de 2026.
 *
 * - El ticket va en el header "ticket" (nunca en la URL ni en el log). Cada intento pasa antes por el controlador de
 *   cuota común (config/cuota.php): las dos APIs comparten el mismo ticket y el mismo tope interno diario.
 * - Comportamiento real, distinto de la guía oficial:
 *   · tamano_pagina debe ir entre 10 y 50 (con menos responde 400), pero con 50 la consulta pasa de 29 s y cae con
 *     504: se usan páginas de 10 (unos 10 s cada una). Una consulta sin filtros responde 500;
 *   · las fechas vienen en hora de Chile aunque terminen en "Z"; se leen como hora local y se envían igual;
 *   · las consultas pesadas (ventanas de cambios, días antiguos) también caen con 504.
 * - Ante 401/403 o 429 (cuota diaria del ticket) se detiene solo la Compra Ágil por el resto del día: la API de
 *   licitaciones sigue con su propio control.
 */

require_once __DIR__ . '/cuota.php';
require_once __DIR__ . '/chilecompra_api.php';
require_once __DIR__ . '/normalizar.php';

const CA_API_URL = 'https://api2.mercadopublico.cl/v2/compra-agil';

/** Resultados por página (la API exige entre 10 y 50; con más de 10 se arriesga el 504). */
function tamanoPaginaCompraAgil(): int
{
    return max(10, min(50, (int) env('CHILECOMPRA_CA_TAMANO_PAGINA', '10')));
}

/* ------------------------------------------------------------------ marcas de sincronización */

function leerEstadoSync(string $clave): ?string
{
    $stmt = getDB()->prepare('SELECT valor FROM estado_sync WHERE clave = ?');
    $stmt->execute([$clave]);
    $valor = $stmt->fetchColumn();
    return $valor === false ? null : $valor;
}

function guardarEstadoSync(string $clave, ?string $valor): void
{
    getDB()->prepare('INSERT INTO estado_sync (clave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor), actualizado_at = NOW()')
        ->execute([$clave, $valor === null ? null : mb_substr($valor, 0, 255)]);
}

/** Motivo si la Compra Ágil quedó detenida hoy (ticket rechazado o cuota diaria agotada); null si se puede consultar. */
function compraAgilDetenidaHoy(): ?string
{
    $valor = leerEstadoSync('ca_detenida');
    if ($valor === null || !str_starts_with($valor, fechaCuota() . '|')) {
        return null;
    }
    return substr($valor, 11);
}

function detenerCompraAgilHoy(string $motivo): void
{
    guardarEstadoSync('ca_detenida', fechaCuota() . '|' . $motivo);
    logMsg('error', 'API de Compra Ágil detenida por hoy', ['motivo' => $motivo]);
}

/* ------------------------------------------------------------------ transporte */

/**
 * Transporte HTTP reemplazable en tests: fn(string $url, array $headers): array{status:int, body:string, error:?string}.
 * Llamar con un callable lo reemplaza; sin argumentos devuelve el vigente.
 */
function transporteCompraAgil(?callable $nuevo = null): callable
{
    static $transporte = null;
    if ($nuevo !== null) {
        $transporte = $nuevo;
    }
    return $transporte ?? 'httpGetCompraAgil';
}

function httpGetCompraAgil(string $url, array $headers): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
        CURLOPT_USERAGENT => 'licitapp/0.1',
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch) ?: null;
    curl_close($ch);
    return ['status' => $status, 'body' => is_string($body) ? $body : '', 'error' => $error];
}

/** Pausa mínima entre dos llamadas de este proceso (la API ya es lenta; esto evita ráfagas tras respuestas rápidas). */
function esperarTurnoCompraAgil(): void
{
    static $ultima = 0.0;
    $faltan = $ultima + max(0, (int) env('CHILECOMPRA_CA_PAUSA_MS', '1000')) / 1000 - microtime(true);
    if ($faltan > 0) {
        usleep((int) ($faltan * 1_000_000));
    }
    $ultima = microtime(true);
}

/** ['ok', payload] | ['no_encontrada', motivo] | ['detener', motivo] | ['reintentar', motivo] | ['error', motivo] */
function clasificarRespuestaCompraAgil(array $r): array
{
    if ($r['status'] === 0) {
        return ['reintentar', 'Sin respuesta: ' . ($r['error'] ?? 'error de red')];
    }
    $json = json_decode($r['body'], true);
    if ($r['status'] === 200 && is_array($json) && ($json['success'] ?? null) === 'OK' && is_array($json['payload'] ?? null)) {
        return ['ok', $json['payload']];
    }
    $error = is_array($json['errors'][0] ?? null) ? $json['errors'][0] : [];
    $mensaje = trim(implode(': ', array_filter([(string) ($error['mensaje'] ?? $json['message'] ?? ''), (string) ($error['detalle'] ?? '')])));
    if ($mensaje === '') {
        $mensaje = mb_substr(trim(strip_tags($r['body'])), 0, 200);
    }
    return match (true) {
        $r['status'] === 404 => ['no_encontrada', "HTTP 404: $mensaje"],
        in_array($r['status'], [401, 403], true) => ['detener', "HTTP {$r['status']}: el ticket no tiene acceso a la API de Compra Ágil ($mensaje)"],
        $r['status'] === 429 => ['detener', "HTTP 429: cuota diaria del ticket agotada en la API de Compra Ágil ($mensaje)"],
        $r['status'] >= 500 => ['reintentar', "HTTP {$r['status']}: $mensaje"],
        default => ['error', "HTTP {$r['status']}: $mensaje"],
    };
}

/**
 * Una consulta a la API (listado o detalle). Devuelve el payload, o null si la Compra Ágil no existe (404).
 * Lanza CuotaAgotada si no hay presupuesto o la API quedó detenida hoy, y ErrorApiChileCompra ante otros errores.
 */
function llamarApiCompraAgil(string $ruta, array $params, string $endpointLog): ?array
{
    $ticket = env('CHILECOMPRA_TICKET');
    if (!$ticket) {
        throw new ErrorApiChileCompra('Falta CHILECOMPRA_TICKET en .env');
    }
    if (($motivo = compraAgilDetenidaHoy()) !== null) {
        throw new CuotaAgotada("API de Compra Ágil detenida hoy: $motivo");
    }
    $url = CA_API_URL . $ruta . ($params ? '?' . http_build_query($params) : '');
    $parametroLog = mb_substr(($ruta !== '' ? ltrim($ruta, '/') . ' ' : '') . http_build_query($params), 0, 80);
    $esperas = array_map('intval', explode(',', env('CHILECOMPRA_CA_ESPERAS', '5,15')));
    $reintentos = 0;

    for ($intento = 0; ; $intento++) {
        reservarIntento($intento > 0);
        esperarTurnoCompraAgil();
        $inicio = microtime(true);
        $respuesta = (transporteCompraAgil())($url, ['ticket: ' . $ticket]);
        $ms = (int) round((microtime(true) - $inicio) * 1000);
        [$resultado, $detalle] = clasificarRespuestaCompraAgil($respuesta);
        registrarLlamadaApi($endpointLog, $parametroLog, $respuesta['status'] ?: null, $ms, in_array($resultado, ['ok', 'no_encontrada'], true) ? null : $detalle);
        registrarResultadoCuota($resultado === 'ok' || $resultado === 'no_encontrada');

        if ($resultado === 'ok') {
            return $detalle;
        }
        if ($resultado === 'no_encontrada') {
            return null;
        }
        if ($resultado === 'detener') {
            detenerCompraAgilHoy($detalle);
            throw new CuotaAgotada($detalle);
        }
        if ($resultado === 'reintentar' && $reintentos < count($esperas)) {
            logMsg('warning', "Reintento API Compra Ágil ($endpointLog $parametroLog): $detalle");
            sleep(max(0, $esperas[$reintentos++]));
            continue;
        }
        throw new ErrorApiChileCompra($detalle, $respuesta['status'] ?: null);
    }
}

/* ------------------------------------------------------------------ normalización */

/** Fecha para los filtros: hora local de Chile con la "Z" que la API espera (y que trata como hora local). */
function fechaParaApiCompraAgil(string $fechaLocal): string
{
    return date('Y-m-d\TH:i:s', strtotime($fechaLocal)) . 'Z';
}

/** Campos comunes del listado y del detalle. */
function filaCompraAgil(array $it, array $montos): ?array
{
    $codigo = textoLimpio($it['codigo'] ?? null, 40);
    $nombre = textoLimpio($it['nombre'] ?? null, 500);
    if ($codigo === null || $nombre === null) {
        return null;
    }
    $inst = is_array($it['institucion'] ?? null) ? $it['institucion'] : [];
    $fechas = is_array($it['fechas'] ?? null) ? $it['fechas'] : [];
    $conv = is_array($it['convocatoria'] ?? null) ? $it['convocatoria'] : [];
    $motivos = is_array($it['motivos'] ?? null) ? $it['motivos'] : [];
    $moneda = textoLimpio($montos['moneda'] ?? null, 5) ?? 'CLP';
    $monto = decimalONulo($montos['monto_disponible'] ?? null);
    $montoClp = decimalONulo($montos['monto_disponible_clp'] ?? null) ?? ($moneda === 'CLP' ? $monto : montoEnClp($monto, $moneda));
    $documentos = array_values(array_filter(array_map(
        static fn ($d): ?string => is_array($d) ? textoLimpio($d['nombre'] ?? null, 120) : null,
        array_slice(is_array($it['documentos'] ?? null) ? $it['documentos'] : [], 0, 20)
    )));
    $documentosJson = $documentos ? codificarJson($documentos) : null;
    $region = enteroONulo($inst['region'] ?? null);
    return [
        'codigo' => strtoupper($codigo),
        'nombre' => $nombre,
        'estado' => strtolower((string) (textoLimpio($it['estado']['codigo'] ?? null, 30) ?? 'publicada')),
        'convocatoria' => max(1, min(2, (int) ($conv['estado_convocatoria'] ?? 1))),
        'organismo_nombre' => textoLimpio($inst['organismo_comprador'] ?? null, 255) ?? 'Organismo no informado',
        'organismo_rut' => normalizarRut($inst['rut'] ?? null),
        'unidad_compra' => textoLimpio($inst['unidad_compra'] ?? null, 255),
        'region_codigo' => $region !== null && $region >= 1 && $region <= 16 ? $region : null,
        'region' => textoLimpio($inst['nombre_region'] ?? null, 80),
        'fecha_publicacion' => fechaONula($fechas['fecha_publicacion'] ?? null),
        'fecha_cierre' => fechaONula($fechas['fecha_cierre'] ?? null),
        'fecha_cierre_segundo' => fechaONula($conv['fecha_cierre_segundo_llamado'] ?? $fechas['fecha_cierre_segundo_llamado'] ?? null),
        'fecha_ultimo_cambio' => fechaONula($fechas['fecha_ultimo_cambio'] ?? null),
        'moneda' => $moneda,
        'monto_disponible' => $monto,
        'monto_clp' => $montoClp !== null ? round($montoClp) : null,
        'total_ofertas' => enteroONulo($it['resumen']['total_ofertas_recibidas'] ?? null),
        'motivo' => textoLimpio($motivos['motivo_cancelacion'] ?? $motivos['motivo_desierta'] ?? $motivos['motivo_seleccion'] ?? null, 500),
        'documentos' => $documentosJson !== null && strlen($documentosJson) <= 2000 ? $documentosJson : null,
    ];
}

function filaDesdeListadoCompraAgil(array $it): ?array
{
    return filaCompraAgil($it, is_array($it['montos'] ?? null) ? $it['montos'] : []);
}

/** Detalle: ['ca' => fila, 'productos' => [...]] o null si no trae lo mínimo. */
function detalleDesdeApiCompraAgil(array $p): ?array
{
    $fila = filaCompraAgil($p, is_array($p['presupuesto'] ?? null) ? $p['presupuesto'] : []);
    if ($fila === null) {
        return null;
    }
    $entrega = is_array($p['entrega'] ?? null) ? $p['entrega'] : [];
    $fila += [
        'descripcion' => textoLimpio($p['descripcion'] ?? null, 20000),
        'plazo_entrega_dias' => enteroONulo($entrega['plazo_entrega_dias'] ?? null),
        'direccion_entrega' => textoLimpio($entrega['direccion_entrega'] ?? null, 255),
        'id_orden_compra' => enteroONulo($p['id_orden_compra'] ?? $p['orden_compra']['id_orden_compra'] ?? null),
    ];
    $productos = [];
    foreach (is_array($p['productos_solicitados'] ?? null) ? $p['productos_solicitados'] : [] as $i => $prod) {
        if (!is_array($prod)) {
            continue;
        }
        $productos[] = [
            'linea' => $i + 1,
            'codigo_producto' => textoLimpio($prod['codigo_producto'] ?? null, 12),
            'nombre' => textoLimpio($prod['nombre'] ?? null, 255),
            'descripcion' => textoLimpio($prod['descripcion'] ?? null, 1000),
            'cantidad' => decimalONulo($prod['cantidad'] ?? null),
            'unidad' => textoLimpio($prod['unidad_medida'] ?? null, 30),
        ];
    }
    return ['ca' => $fila, 'productos' => $productos];
}

/** Una página del listado: ['items' => filas, 'total_paginas' => n, 'total' => n]. */
function listarComprasAgilesApi(array $params): array
{
    $payload = llamarApiCompraAgil('', $params + ['tamano_pagina' => tamanoPaginaCompraAgil()], 'ca_listado') ?? [];
    $items = [];
    foreach (is_array($payload['items'] ?? null) ? $payload['items'] : [] as $it) {
        if (is_array($it) && ($fila = filaDesdeListadoCompraAgil($it)) !== null) {
            $items[] = $fila;
        }
    }
    return [
        'items' => $items,
        'total_paginas' => (int) ($payload['paginacion']['total_paginas'] ?? 0),
        'total' => (int) ($payload['paginacion']['total_resultados'] ?? 0),
    ];
}

/** Detalle de una Compra Ágil (null si la API no la encuentra). */
function detalleCompraAgilApi(string $codigo): ?array
{
    $payload = llamarApiCompraAgil('/' . rawurlencode($codigo), [], 'ca_detalle');
    return $payload === null ? null : detalleDesdeApiCompraAgil($payload);
}
