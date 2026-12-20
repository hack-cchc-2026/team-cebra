<?php
/**
 * Arranque común de los endpoints public/api/v1/*.php.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/http.php';
require_once __DIR__ . '/api_auth.php';
require_once __DIR__ . '/api_permisos.php';
require_once __DIR__ . '/afinidad.php';
require_once __DIR__ . '/cola.php';
require_once __DIR__ . '/cuota.php';

registrarManejadorErrores();

// Obligatorio al cargar cualquier endpoint: método, clave activa, permiso y empresa autenticada.
$cuenta = protegerPeticionApi();

function validarCodigo(?string $codigo): string
{
    if ($codigo === null || !preg_match('/^[A-Za-z0-9][A-Za-z0-9\-]{2,39}$/', $codigo)) {
        jsonError(400, 'codigo_invalido', 'Indicar el código oficial de la licitación, p. ej. 1234-56-LE26');
    }
    return strtoupper($codigo);
}

/** Frescura global del índice para acompañar listados. */
function frescuraIndice(): array
{
    $db = getDB();
    $zip = $db->query("SELECT fuente, last_modified_remoto, fin FROM fuentes_cortes WHERE estado = 'completado' ORDER BY id DESC LIMIT 1")->fetch() ?: null;
    $api = $db->query('SELECT MAX(created_at) FROM api_llamadas WHERE http_status = 200')->fetchColumn() ?: null;
    return [
        'ultimo_corte_masivo' => $zip,
        'ultima_llamada_api_ok' => $api,
        'nota' => 'Datos del índice local de licitapp; no son consultas en tiempo real a ChileCompra.',
    ];
}

/**
 * Pide a la cola el detalle de una licitación que no está en el índice, con un límite diario por cuenta.
 * Nunca llama a ChileCompra en línea: lo procesa el próximo refresco programado.
 */
function solicitarDetalleNoIndexado(int $accountId, string $codigo): string
{
    if (!env('CHILECOMPRA_TICKET')) {
        return 'No está en el índice local y el refresco por API aún no está configurado.';
    }
    $stmt = getDB()->prepare("SELECT COUNT(*) FROM trabajos WHERE origen = 'usuario' AND account_id = ? AND updated_at >= CURDATE()");
    $stmt->execute([$accountId]);
    if ((int) $stmt->fetchColumn() >= (int) env('API_SOLICITUDES_DETALLE_DIA', '20')) {
        return 'No está en el índice local y la cuenta alcanzó su límite diario de solicitudes de actualización.';
    }
    encolarTrabajo('detalle', $codigo, 0, 'usuario', $accountId);
    return 'No está en el índice local; se solicitó su actualización y quedará disponible después del próximo refresco programado.';
}
