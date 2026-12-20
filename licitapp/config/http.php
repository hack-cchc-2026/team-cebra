<?php
/**
 * Respuestas JSON con un solo formato (la referencia mezclaba 'error' y 'message'):
 *   {ok, data, meta: {fuente, ...}, error: {codigo, mensaje} | null}
 */

function responderJson(int $status, array $cuerpo): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    // Decimales cortos (4.1 y no 4.0999999999999996): algunos php.ini (XAMPP) traen serialize_precision = 100.
    ini_set('serialize_precision', '-1');
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function jsonOk(mixed $data, array $meta = []): void
{
    responderJson(200, ['ok' => true, 'data' => $data, 'meta' => ['fuente' => FUENTE_ATRIBUCION] + $meta, 'error' => null]);
}

function jsonError(int $status, string $codigo, string $mensaje, array $meta = []): void
{
    responderJson($status, [
        'ok' => false,
        'data' => null,
        'meta' => ['fuente' => FUENTE_ATRIBUCION] + $meta,
        'error' => ['codigo' => $codigo, 'mensaje' => $mensaje],
    ]);
}

function soloGet(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        header('Allow: GET');
        jsonError(405, 'metodo_no_permitido', 'Esta API es de solo lectura (GET)');
    }
}

/**
 * Cuerpo JSON de una petición POST de la API (objeto, hasta 256 KB). Los tests por CLI lo pasan en
 * $GLOBALS['CUERPO_PETICION']. Corta con 400 si no es un objeto JSON.
 */
function cuerpoJson(): array
{
    $crudo = PHP_SAPI === 'cli' && array_key_exists('CUERPO_PETICION', $GLOBALS) ? (string) $GLOBALS['CUERPO_PETICION']
        : (string) file_get_contents('php://input', false, null, 0, 262145);
    if (strlen($crudo) > 262144) {
        jsonError(413, 'cuerpo_demasiado_grande', 'El cuerpo de la petición supera los 256 KB.');
    }
    $datos = json_decode($crudo, true);
    if (!is_array($datos) || array_is_list($datos) && $datos !== []) {
        jsonError(400, 'cuerpo_invalido', 'El cuerpo debe ser un objeto JSON.');
    }
    return $datos;
}

function parametro(string $clave): ?string
{
    $valor = $_GET[$clave] ?? null;
    if (!is_string($valor)) {
        return null;
    }
    $valor = trim($valor);
    return $valor === '' ? null : mb_substr($valor, 0, 200);
}

/** limit (1–25, por defecto 10) y cursor opaco (offset en base64url, máximo 500 resultados recorridos). */
function paginacion(int $porDefecto = 10): array
{
    $limite = max(1, min(25, (int) (parametro('limit') ?? $porDefecto)));
    $offset = 0;
    $cursor = parametro('cursor');
    if ($cursor !== null) {
        $decodificado = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);
        if (!is_array($decodificado) || !isset($decodificado['o']) || !is_int($decodificado['o'])) {
            jsonError(400, 'cursor_invalido', 'El cursor no es válido; repetir la búsqueda sin cursor');
        }
        $offset = max(0, min(500, $decodificado['o']));
    }
    return [$limite, $offset];
}

function cursorSiguiente(int $offset, int $limite, bool $hayMas): ?string
{
    if (!$hayMas || $offset + $limite >= 500) {
        return null;
    }
    return rtrim(strtr(base64_encode(json_encode(['o' => $offset + $limite])), '+/', '-_'), '=');
}

function registrarManejadorErrores(): void
{
    set_exception_handler(static function (Throwable $e): void {
        logMsg('error', 'Error no controlado en API: ' . $e->getMessage(), ['archivo' => basename($e->getFile()), 'linea' => $e->getLine()]);
        jsonError(500, 'error_interno', 'Error interno. Se registró para revisión.');
    });
}
