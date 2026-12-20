<?php
/**
 * Cliente de la API v1 de Mercado Público (licitaciones.json).
 *
 * - Cada intento (incluidos reintentos) pasa antes por el controlador de cuota.
 * - Secuencial y con ritmo propio: entre dos llamadas cualesquiera pasa al menos CHILECOMPRA_PAUSA_MS.
 *   Verificado el 2026-10-04: la API acepta ráfagas cortas y luego responde HTTP 429 "peticiones simultáneas"
 *   (límite de velocidad, no diario: se libera en segundos). El ritmo sostenido seguro ronda 1 llamada cada 4–5 s.
 * - Ante un 429: espera (Retry-After si viene), baja el ritmo y reintenta; con 3 seguidos pausa 30 min.
 * - Ante 401/403, ticket rechazado o límite diario explícito: detiene la cuota del día.
 * - El ticket nunca se registra: las URL se redactan antes de ir al log.
 */

require_once __DIR__ . '/cuota.php';
require_once __DIR__ . '/normalizar.php';

const CHILECOMPRA_API_URL = 'https://api.mercadopublico.cl/servicios/v1/publico/licitaciones.json';
const CHILECOMPRA_MAX_429_SEGUIDOS = 3;
const CHILECOMPRA_PAUSA_429_MINUTOS = 30;

final class ErrorApiChileCompra extends RuntimeException
{
    public function __construct(string $mensaje, public readonly ?int $status = null)
    {
        parent::__construct($mensaje);
    }
}

/**
 * Transporte HTTP reemplazable en tests:
 * fn(string $url): array{status:int, body:string, error:?string, retry_after?:?int}.
 * Llamar con un callable lo reemplaza; sin argumentos devuelve el vigente.
 */
function transporteChileCompra(?callable $nuevo = null): callable
{
    static $transporte = null;
    if ($nuevo !== null) {
        $transporte = $nuevo;
    }
    return $transporte ?? 'httpGetChileCompra';
}

function httpGetChileCompra(string $url): array
{
    $retryAfter = null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERAGENT => 'licitapp/0.1',
        CURLOPT_HEADERFUNCTION => static function ($ch, string $linea) use (&$retryAfter): int {
            if (stripos($linea, 'retry-after:') === 0) {
                $valor = trim(substr($linea, 12));
                $retryAfter = ctype_digit($valor) ? (int) $valor : max(0, (int) strtotime($valor) - time());
            }
            return strlen($linea);
        },
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch) ?: null;
    curl_close($ch);
    return ['status' => $status, 'body' => is_string($body) ? $body : '', 'error' => $error, 'retry_after' => $retryAfter];
}

function redactarTicket(string $texto): string
{
    return preg_replace('/ticket=[^&\s]+/i', 'ticket=***', $texto);
}

/**
 * Pausa vigente entre llamadas (ms). Arranca en CHILECOMPRA_PAUSA_MS, se duplica con cada 429
 * (máximo ×8) y vuelve a bajar despacio (−0,1 por respuesta correcta) para no rozar el límite otra vez.
 */
function ritmoApi(?string $evento = null): int
{
    static $factor = 1.0;
    if ($evento === 'lento') {
        $factor = min(8.0, $factor * 2);
    } elseif ($evento === 'ok' && $factor > 1) {
        $factor = max(1.0, $factor - 0.1);
    } elseif ($evento === 'reiniciar') {
        $factor = 1.0;
    }
    return (int) round(max(0, (int) env('CHILECOMPRA_PAUSA_MS', '5000')) * $factor);
}

/** Espera lo necesario para respetar la pausa desde la llamada anterior de este proceso. */
function esperarTurnoApi(): void
{
    static $ultima = 0.0;
    $faltan = $ultima + ritmoApi() / 1000 - microtime(true);
    if ($faltan > 0) {
        usleep((int) ($faltan * 1_000_000));
    }
    $ultima = microtime(true);
}

/** ['ok', datos] | ['limitar', motivo] | ['detener', motivo] | ['reintentar', motivo] | ['error', motivo] */
function clasificarRespuestaApi(array $r): array
{
    if ($r['status'] === 0) {
        return ['reintentar', 'Sin respuesta: ' . ($r['error'] ?? 'error de red')];
    }
    $json = json_decode($r['body'], true);
    if (is_array($json) && isset($json['Listado']) && is_array($json['Listado']) && $r['status'] === 200) {
        return ['ok', $json];
    }
    $mensaje = is_array($json) && isset($json['Mensaje']) ? (string) $json['Mensaje'] : mb_substr(trim(strip_tags($r['body'])), 0, 200);
    $normal = normalizarTexto($mensaje);
    if (in_array($r['status'], [401, 403], true)) {
        return ['detener', "HTTP {$r['status']}: acceso denegado (revisar ticket o posible bloqueo)" . ($mensaje !== '' ? ": $mensaje" : '')];
    }
    if (str_contains($normal, 'ticket')) {
        return ['detener', "Ticket rechazado: $mensaje"];
    }
    if (preg_match('/diari|por dia|del dia/', $normal) && preg_match('/limite|cuota|excedid|maximo/', $normal)) {
        return ['detener', "Límite diario informado por la API: $mensaje"];
    }
    if ($r['status'] === 429 || str_contains($normal, 'simult')) {
        return ['limitar', "HTTP {$r['status']}: límite de velocidad" . ($mensaje !== '' ? " ($mensaje)" : '')];
    }
    if (preg_match('/bloque|suspend/', $normal)) {
        return ['detener', "Bloqueo informado por la API: $mensaje"];
    }
    if ($r['status'] >= 500) {
        return ['reintentar', "HTTP {$r['status']}: $mensaje"];
    }
    return ['error', "HTTP {$r['status']}: " . ($mensaje !== '' ? $mensaje : 'respuesta inesperada')];
}

function registrarLlamadaApi(string $endpoint, ?string $parametro, ?int $status, int $ms, ?string $error): void
{
    getDB()->prepare('INSERT INTO api_llamadas (endpoint, parametro, http_status, ms, error) VALUES (?,?,?,?,?)')
        ->execute([$endpoint, $parametro, $status, $ms, $error ? mb_substr(redactarTicket($error), 0, 255) : null]);
}

/** Cuenta los 429 seguidos del proceso (se reinicia con una respuesta correcta o al pausar). */
function contador429(?int $nuevo = null): int
{
    static $seguidos = 0;
    if ($nuevo !== null) {
        $seguidos = $nuevo;
    }
    return $seguidos;
}

function llamarApiLicitaciones(array $params, string $endpoint, string $parametroLog): array
{
    $ticket = env('CHILECOMPRA_TICKET');
    if (!$ticket) {
        throw new ErrorApiChileCompra('Falta CHILECOMPRA_TICKET en .env');
    }
    $url = CHILECOMPRA_API_URL . '?' . http_build_query($params + ['ticket' => $ticket]);
    $esperas = array_map('intval', explode(',', env('CHILECOMPRA_ESPERAS_REINTENTO', '2,8')));
    $esperas429 = array_map('intval', explode(',', env('CHILECOMPRA_ESPERAS_429', '20,60')));
    $reintentosError = 0;

    for ($intento = 0; ; $intento++) {
        reservarIntento($intento > 0);
        esperarTurnoApi();
        $inicio = microtime(true);
        $respuesta = (transporteChileCompra())($url);
        $ms = (int) round((microtime(true) - $inicio) * 1000);
        [$resultado, $detalle] = clasificarRespuestaApi($respuesta);
        registrarLlamadaApi($endpoint, $parametroLog, $respuesta['status'] ?: null, $ms, $resultado === 'ok' ? null : $detalle);
        registrarResultadoCuota($resultado === 'ok');

        if ($resultado === 'ok') {
            contador429(0);
            ritmoApi('ok');
            return $detalle;
        }
        if ($resultado === 'detener') {
            detenerCuotaHoy($detalle);
            throw new CuotaAgotada($detalle);
        }
        if ($resultado === 'limitar') {
            $seguidos = contador429(contador429() + 1);
            ritmoApi('lento');
            if ($seguidos >= CHILECOMPRA_MAX_429_SEGUIDOS) {
                contador429(0);
                pausarCuota(CHILECOMPRA_PAUSA_429_MINUTOS, "$detalle, $seguidos seguidos");
                throw new CuotaAgotada('Límite de velocidad repetido: pausa de ' . CHILECOMPRA_PAUSA_429_MINUTOS . ' min');
            }
            $espera = $respuesta['retry_after'] ?? ($esperas429[$seguidos - 1] ?? end($esperas429));
            logMsg('warning', "429 de la API ($endpoint $parametroLog): espera {$espera} s; pausa entre llamadas " . ritmoApi() . ' ms');
            sleep(max(0, min(300, (int) $espera)));
            continue;
        }
        if ($resultado === 'reintentar' && $reintentosError < count($esperas)) {
            logMsg('warning', "Reintento API ($endpoint $parametroLog): $detalle");
            sleep(max(0, $esperas[$reintentosError++]));
            continue;
        }
        throw new ErrorApiChileCompra($detalle, $respuesta['status'] ?: null);
    }
}

/** Una llamada: todas las licitaciones publicadas, con datos básicos. */
function listarActivasApi(): array
{
    $datos = llamarApiLicitaciones(['estado' => 'activas'], 'activas', 'estado=activas');
    $activas = [];
    foreach ($datos['Listado'] as $l) {
        $codigo = textoLimpio($l['CodigoExterno'] ?? null, 40);
        if ($codigo === null) {
            continue;
        }
        $activas[$codigo] = [
            'codigo' => $codigo,
            'nombre' => textoLimpio($l['Nombre'] ?? null, 500),
            'codigo_estado' => enteroONulo($l['CodigoEstado'] ?? null),
            'fecha_cierre' => fechaONula($l['FechaCierre'] ?? null),
        ];
    }
    return $activas;
}

/** Detalle completo de una licitación (null si la API no la encuentra). */
function obtenerDetalleApi(string $codigo): ?array
{
    $datos = llamarApiLicitaciones(['codigo' => $codigo], 'detalle', "codigo=$codigo");
    $primero = $datos['Listado'][0] ?? null;
    return is_array($primero) ? registroDesdeApi($primero) : null;
}
