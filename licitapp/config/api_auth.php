<?php
/**
 * API keys por empresa (Bearer). La empresa sale siempre de la key, nunca de un parámetro:
 * así un agente no puede pedir datos privados de otra cuenta.
 */

/** Permisos disponibles: las escrituras y la administración no se conceden implícitamente. */
const PERMISOS_API = [
    'licitaciones:leer' => 'Buscar y ver licitaciones',
    'oportunidades:leer' => 'Ver oportunidades y decisiones de la empresa',
    'analisis:leer' => 'Analizar afinidad con el perfil de la empresa',
    'estado:leer' => 'Consultar actualización de datos',
    'mercado:leer' => 'Consultar el mercado de tu rubro (panorama, competencia y precios)',
    'cuentas:leer' => 'Ver tu seguimiento, tus carpetas de oferta, tus tareas y tus cuentas objetivo',
    'cuentas:escribir' => 'Trabajar tus cuentas y ofertas: registrar notas, completar ofertas, cambiar estados y crear tareas (queda en la bitácora y se puede deshacer)',
    'licitaciones_privadas:escribir' => 'Crear licitaciones privadas y subir sus documentos (invitación directa, sin ChileCompra)',
];
const PERMISOS_API_LECTURA = ['licitaciones:leer', 'oportunidades:leer', 'analisis:leer', 'estado:leer', 'mercado:leer', 'cuentas:leer'];
/** Permisos que escriben: solo en keys personales (con usuario), para que cada escritura tenga autor. */
const PERMISOS_API_ESCRITURA = ['cuentas:escribir', 'licitaciones_privadas:escribir'];

/** Una lista inválida nunca se convierte en acceso completo. */
function permisosApiValidos(array $permisos): bool
{
    if (!array_is_list($permisos)) return false;
    foreach ($permisos as $permiso) {
        if (!is_string($permiso) || !array_key_exists($permiso, PERMISOS_API)) return false;
    }
    return true;
}

function leerPermisosApi(?string $json): array
{
    $permisos = json_decode($json ?? '', true);
    return is_array($permisos) && permisosApiValidos($permisos) ? array_values(array_unique($permisos)) : [];
}

/**
 * Emite una key (se muestra una sola vez). $usuarioId la hace personal: lo que escriba quedará a nombre de esa persona,
 * y deja de funcionar si la persona pierde el acceso. Los permisos de escritura exigen una key personal.
 */
function emitirApiKey(int $accountId, string $nombre = 'principal', array $permisos = PERMISOS_API_LECTURA, ?int $usuarioId = null): string
{
    if (!permisosApiValidos($permisos)) {
        throw new InvalidArgumentException('Permisos de conexión inválidos.');
    }
    if ($usuarioId !== null) {
        $existe = getDB()->prepare('SELECT COUNT(*) FROM usuarios WHERE id = ? AND account_id = ? AND activo = 1');
        $existe->execute([$usuarioId, $accountId]);
        if (!(int) $existe->fetchColumn()) {
            throw new InvalidArgumentException('La persona de la conexión debe ser un usuario activo de la empresa.');
        }
    } elseif (array_intersect($permisos, PERMISOS_API_ESCRITURA)) {
        throw new InvalidArgumentException('Una conexión que escribe debe ser personal: indica a quién pertenece.');
    }
    $key = 'lk_' . bin2hex(random_bytes(24));
    getDB()->prepare('INSERT INTO api_keys (account_id, usuario_id, nombre, prefijo, hash, permisos) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$accountId, $usuarioId, mb_substr($nombre, 0, 100), substr($key, 0, 11), hash('sha256', $key),
            codificarJson(array_values(array_unique($permisos)))]);
    return $key;
}

/** Últimas llamadas a la API (de toda la empresa o de una persona): qué consultó o escribió cada conexión y cómo respondió. */
function llamadasApiRecientes(int $accountId, ?int $usuarioId = null, int $limite = 20): array
{
    $sql = 'SELECT r.endpoint, r.metodo, r.status, r.created_at, k.nombre AS key_nombre, u.nombre AS usuario FROM api_registro r
        LEFT JOIN api_keys k ON k.id = r.api_key_id AND k.account_id = r.account_id
        LEFT JOIN usuarios u ON u.id = r.usuario_id AND u.account_id = r.account_id
        WHERE r.account_id = ?' . ($usuarioId ? ' AND r.usuario_id = ?' : '') . ' ORDER BY r.id DESC LIMIT ' . max(1, $limite);
    $stmt = getDB()->prepare($sql);
    $stmt->execute($usuarioId ? [$accountId, $usuarioId] : [$accountId]);
    return $stmt->fetchAll();
}

function leerBearer(): ?string
{
    // Apache/CGI en cPanel puede no pasar Authorization: public/.htaccess lo copia a HTTP_AUTHORIZATION.
    $cabecera = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
    if ($cabecera === null && function_exists('getallheaders')) {
        foreach (getallheaders() as $nombre => $valor) {
            if (strcasecmp($nombre, 'Authorization') === 0) {
                $cabecera = $valor;
            }
        }
    }
    if ($cabecera === null || !preg_match('/^Bearer\s+(\S+)$/i', trim($cabecera), $m)) {
        return null;
    }
    return $m[1];
}

/** Ventana fija por clave (tabla rate_limits, como rateLimit() de la referencia). true = permitido. */
function rateLimit(string $clave, int $maximo, int $ventanaSegundos): bool
{
    $db = getDB();
    // 'conteo' va antes que 'ventana_inicio': así evalúa la ventana anterior.
    $db->prepare('INSERT INTO rate_limits (clave, ventana_inicio, conteo) VALUES (?, NOW(), 1)
        ON DUPLICATE KEY UPDATE
            conteo = IF(ventana_inicio < NOW() - INTERVAL ? SECOND, 1, conteo + 1),
            ventana_inicio = IF(ventana_inicio < NOW() - INTERVAL ? SECOND, NOW(), ventana_inicio)')
        ->execute([$clave, $ventanaSegundos, $ventanaSegundos]);
    $stmt = $db->prepare('SELECT conteo FROM rate_limits WHERE clave = ?');
    $stmt->execute([$clave]);
    return (int) $stmt->fetchColumn() <= $maximo;
}

/** Resuelve la key o corta con 401/429. Devuelve la empresa y los permisos persistidos de la clave. */
function autenticarApi(): array
{
    $key = leerBearer();
    if ($key === null) {
        header('WWW-Authenticate: Bearer');
        jsonError(401, 'sin_credenciales', 'Falta el header Authorization: Bearer <api key de licitapp>');
    }
    // Una key personal deja de funcionar si su persona ya no tiene acceso.
    $stmt = getDB()->prepare("SELECT k.id AS key_id, k.account_id, k.permisos, k.usuario_id, u.nombre AS usuario, a.nombre AS cuenta
        FROM api_keys k JOIN accounts a ON a.id = k.account_id
        LEFT JOIN usuarios u ON u.id = k.usuario_id AND u.account_id = k.account_id AND u.activo = 1
        WHERE k.hash = ? AND k.revoked_at IS NULL AND a.estado = 'activa' AND (k.usuario_id IS NULL OR u.id IS NOT NULL)");
    $stmt->execute([hash('sha256', $key)]);
    $fila = $stmt->fetch();
    if (!$fila) {
        header('WWW-Authenticate: Bearer error="invalid_token"');
        jsonError(401, 'credenciales_invalidas', 'API key inválida, revocada o de una cuenta suspendida');
    }
    if (!rateLimit('key:' . $fila['key_id'], (int) env('API_RATE_LIMIT_MINUTO', '120'), 60)) {
        header('Retry-After: 60');
        jsonError(429, 'demasiadas_solicitudes', 'Límite de solicitudes por minuto alcanzado; reintentar en un minuto');
    }
    getDB()->prepare('UPDATE api_keys SET last_used_at = NOW() WHERE id = ? AND (last_used_at IS NULL OR last_used_at < NOW() - INTERVAL 1 MINUTE)')
        ->execute([$fila['key_id']]);
    return ['account_id' => (int) $fila['account_id'], 'cuenta' => $fila['cuenta'], 'key_id' => (int) $fila['key_id'],
        'usuario_id' => $fila['usuario_id'] !== null ? (int) $fila['usuario_id'] : null, 'usuario' => $fila['usuario'],
        'permisos' => leerPermisosApi($fila['permisos'])];
}

/** Autor de una escritura por la API: la persona dueña de la key, actuando por medio de Claude. 403 si la key no es personal. */
function autorApi(array $cuenta): array
{
    if (empty($cuenta['usuario_id'])) {
        jsonError(403, 'key_sin_usuario', 'Esta conexión no es personal: para escribir, crea en el panel una key a nombre de una persona.');
    }
    return ['usuario_id' => (int) $cuenta['usuario_id'], 'api_key_id' => (int) $cuenta['key_id'], 'origen' => 'claude'];
}

/** Comprobar antes de acceder a un recurso privado o ejecutar una operación. */
function requerirPermisoApi(array $cuenta, string $permiso): void
{
    if (!isset(PERMISOS_API[$permiso]) || !in_array($permiso, $cuenta['permisos'] ?? [], true)) {
        jsonError(403, 'permiso_insuficiente', 'Esta conexión no tiene permiso para realizar la operación.');
    }
}

/** Para operaciones que reciben un recurso privado: nunca confiar en su empresa enviada por el cliente. */
function requerirCuentaApi(array $cuenta, int $accountId, string $permiso): void
{
    requerirPermisoApi($cuenta, $permiso);
    if ($accountId !== (int) ($cuenta['account_id'] ?? 0) || $accountId <= 0) {
        jsonError(404, 'recurso_no_disponible', 'El recurso solicitado no está disponible para esta conexión.');
    }
}
