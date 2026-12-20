<?php
/**
 * Enlaces en vivo de la propuesta comercial (incremento 8; migración 049).
 *
 * Un enlace muestra UNA versión de UNA propuesta comercial de UNA cuenta, sin sesión y solo para leer.
 * Seguridad:
 *   · Token de 256 bits de random_bytes (base64url, 43 caracteres): no adivinable ni correlativo. En la base se guarda
 *     solo su SHA-256 (y 6 caracteres de pista para reconocerlo en el panel); el token completo no se puede recuperar.
 *   · Caducidad obligatoria (ENLACE_DIAS_MIN..ENLACE_DIAS_MAX días) y revocación manual desde el panel.
 *   · La página pública (public/propuesta.php) solo lee la estructura guardada de esa versión: no hay formularios, no
 *     enlaza a otras licitaciones ni documentos y no muestra datos de la cuenta fuera de la propuesta. noindex.
 *   · Registro de accesos: contador, primer y último acceso, y una fila por apertura (IP solo como HMAC, agente truncado).
 */

require_once __DIR__ . '/propuesta_comercial.php';

const ENLACE_DIAS_MIN = 1;
const ENLACE_DIAS_MAX = 90;
const ENLACE_DIAS_DEFECTO = 7;
const ENLACE_OPCIONES_DIAS = [1, 3, 7, 14, 30];

/** ¿Está la tabla de enlaces (049)? */
function enlacesPropuestaDisponibles(bool $refrescar = false): bool
{
    static $ok = null;
    if ($ok === null || $refrescar) {
        try {
            $ok = (int) getDB()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'propuesta_enlaces'")->fetchColumn() === 1;
        } catch (Throwable) {
            $ok = false;
        }
    }
    return $ok;
}

/** Token aleatorio de 256 bits en base64url (43 caracteres). */
function nuevoTokenEnlace(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

function tokenEnlaceValido(mixed $t): bool
{
    return is_string($t) && preg_match('/^[A-Za-z0-9_-]{43}$/', $t) === 1;
}

/** ¿Es una URL que abre desde un teléfono? HTTPS y host público (no localhost, 127.x, redes privadas ni .local). */
function esUrlPublica(string $u): bool
{
    if (!preg_match('~^https://([^/\s:"<>]+)(:\d+)?(/[^\s"<>]*)?$~i', $u, $m)) {
        return false;
    }
    $host = strtolower($m[1]);
    if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || !str_contains($host, '.')) {
        return false;
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }
    return true;
}

/**
 * URL pública vigente según el agente de WhatsApp, que corre como el usuario del Mac y lee en cada consulta el archivo
 * donde el túnel escribe su URL (Apache corre como «daemon» y no puede leer el home). Cacheada solo durante el request.
 */
function urlPublicaDelServicio(): string
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = '';
    $servicio = (string) env('URL_PUBLICA_SERVICIO', 'http://127.0.0.1:8790/url-publica');
    if ($servicio === '' || $servicio === '0' || !function_exists('curl_init')) {
        return $cache;
    }
    $ch = curl_init($servicio);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 2000, CURLOPT_CONNECTTIMEOUT_MS => 1000, CURLOPT_NOSIGNAL => true]);
    $r = curl_exec($ch);
    $codigo = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $j = $codigo === 200 && is_string($r) ? json_decode($r, true) : null;
    $url = rtrim(trim((string) ($j['url'] ?? '')), '/');
    return $cache = esUrlPublica($url) ? $url : '';
}

/**
 * Base pública de los enlaces que se comparten (la carpeta public/), resuelta EN EL MOMENTO: URL_PUBLICA (fija, si se
 * definió) → la URL vigente del túnel según el agente (URL_PUBLICA_SERVICIO) → el archivo URL_PUBLICA_ARCHIVO (si este
 * proceso puede leerlo) → APP_URL → el host del request. Solo vale una URL HTTPS pública: nunca localhost ni una IP
 * privada. Sin barra final; '' si no hay ninguna (entonces no se crea ni se envía el enlace).
 */
function urlPublicaBase(): string
{
    $candidatas = [static fn (): string => (string) env('URL_PUBLICA', ''), 'urlPublicaDelServicio',
        static function (): string {
            $archivo = (string) env('URL_PUBLICA_ARCHIVO', '');
            return $archivo !== '' && @is_readable($archivo) ? trim((string) @file_get_contents($archivo, false, null, 0, 300)) : '';
        },
        static fn (): string => (string) env('APP_URL', ''),
        static fn (): string => PHP_SAPI !== 'cli' && isset($_SERVER['HTTP_HOST']) && function_exists('rutaBase')
            ? (function_exists('esHttps') && esHttps() ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . rutaBase() : ''];
    foreach ($candidatas as $f) {
        $c = rtrim(trim($f()), '/');
        if ($c !== '' && esUrlPublica($c)) {
            return $c;
        }
    }
    return '';
}

/** Base pública o error claro: sin URL pública no se crea un enlace que no abriría en el teléfono. */
function exigirUrlPublica(): string
{
    $b = urlPublicaBase();
    if ($b === '') {
        throw new InvalidArgumentException('El enlace no está disponible ahora: no hay una URL pública activa (el túnel no está publicado). No se creó ningún enlace; inténtalo en un rato.');
    }
    return $b;
}

function urlEnlacePropuesta(string $token): string
{
    return exigirUrlPublica() . '/propuesta.php?t=' . $token;
}

function tiparEnlace(array $x): array
{
    foreach (['id', 'account_id', 'propuesta_id', 'version', 'accesos'] as $k) {
        $x[$k] = (int) $x[$k];
    }
    $x['proposito'] = $x['proposito'] ?? 'lectura'; // 052: 'validacion' = maqueta con formulario de validación
    $x['revocado'] = $x['revocado_at'] !== null;
    $x['expirado'] = strtotime((string) $x['expira_at']) <= time();
    $x['vigente'] = !$x['revocado'] && !$x['expirado'];
    $x['estado'] = $x['revocado'] ? 'revocado' : ($x['expirado'] ? 'expirado' : 'vigente');
    return $x;
}

/**
 * Crea un enlace para una versión de la propuesta COMERCIAL de la cuenta. $version null = la versión actual.
 * Devuelve ['enlace' => fila, 'token' => token en claro (solo esta vez), 'url' => URL completa].
 */
function crearEnlacePropuesta(int $accountId, int $propuestaId, ?int $version, int $dias, array $autor): array
{
    if (!enlacesPropuestaDisponibles()) {
        throw new InvalidArgumentException('Los enlaces en vivo aún no están activados (falta aplicar la migración 049).');
    }
    $p = propuestaPorId($accountId, $propuestaId) ?? throw new InvalidArgumentException('La propuesta no existe.');
    if ($p['tipo'] !== 'comercial') {
        throw new InvalidArgumentException('Solo la propuesta comercial se comparte por enlace en vivo.');
    }
    $version ??= $p['version_actual'];
    $v = versionComercial($accountId, $propuestaId, $version) ?? throw new InvalidArgumentException('Esa versión no existe.');
    if ($v['estructura'] === null) {
        throw new InvalidArgumentException('Esa versión no tiene el borrador estructurado (se editó a mano como texto). Genera un borrador nuevo para compartirlo.');
    }
    if ($dias < ENLACE_DIAS_MIN || $dias > ENLACE_DIAS_MAX) {
        throw new InvalidArgumentException('La caducidad va de ' . ENLACE_DIAS_MIN . ' a ' . ENLACE_DIAS_MAX . ' días.');
    }
    exigirUrlPublica(); // antes de crear nada
    $token = nuevoTokenEnlace();
    getDB()->prepare('INSERT INTO propuesta_enlaces (account_id, propuesta_id, version, token_sha256, token_pista, expira_at, creado_por, origen)
        VALUES (?,?,?,?,?, NOW() + INTERVAL ? DAY, ?, ?)')
        ->execute([$accountId, $propuestaId, $version, hash('sha256', $token), substr($token, 0, 6), $dias, $autor['usuario_id'] ?? null, $autor['origen'] ?? 'panel']);
    $id = (int) getDB()->lastInsertId();
    registrarActividad($accountId, cuentaDeLicitacion($accountId, $p['licitacion_id'])['id'] ?? null, 'enlace', $id, 'creado', $autor, null, null,
        'v' . $version . ', ' . $dias . ' día' . ($dias === 1 ? '' : 's'), $p['licitacion_id']);
    return ['enlace' => enlacePorId($accountId, $id), 'token' => $token, 'url' => urlEnlacePropuesta($token)];
}

function enlacePorId(int $accountId, int $id): ?array
{
    $s = getDB()->prepare('SELECT * FROM propuesta_enlaces WHERE id = ? AND account_id = ?');
    $s->execute([$id, $accountId]);
    $x = $s->fetch();
    return $x ? tiparEnlace($x) : null;
}

/** Enlaces de una propuesta (de la cuenta), el más reciente primero. */
function enlacesDePropuesta(int $accountId, int $propuestaId): array
{
    if (!enlacesPropuestaDisponibles()) {
        return [];
    }
    $s = getDB()->prepare('SELECT * FROM propuesta_enlaces WHERE account_id = ? AND propuesta_id = ? ORDER BY id DESC');
    $s->execute([$accountId, $propuestaId]);
    return array_map('tiparEnlace', $s->fetchAll());
}

function revocarEnlacePropuesta(int $accountId, int $id, array $autor): array
{
    $x = enlacePorId($accountId, $id) ?? throw new InvalidArgumentException('El enlace no existe.');
    if ($x['revocado']) {
        return $x;
    }
    getDB()->prepare('UPDATE propuesta_enlaces SET revocado_at = NOW(), revocado_por = ? WHERE id = ? AND account_id = ?')
        ->execute([$autor['usuario_id'] ?? null, $id, $accountId]);
    $p = propuestaPorId($accountId, $x['propuesta_id']);
    registrarActividad($accountId, $p ? (cuentaDeLicitacion($accountId, $p['licitacion_id'])['id'] ?? null) : null, 'enlace', $id, 'revocado', $autor, null,
        'v' . $x['version'] . ' · …' . $x['token_pista'], null, $p['licitacion_id'] ?? null);
    return enlacePorId($accountId, $id);
}

/**
 * Resuelve un token para la vista pública. Devuelve ['estado' => 'vigente'|'revocado'|'expirado'|'no_existe', 'enlace',
 * 'propuesta', 'version'] — la propuesta y la versión solo si está vigente. No distingue «no existe» de «mal formado».
 */
function resolverEnlacePropuesta(mixed $token): array
{
    if (!tokenEnlaceValido($token) || !enlacesPropuestaDisponibles()) {
        return ['estado' => 'no_existe'];
    }
    $s = getDB()->prepare('SELECT * FROM propuesta_enlaces WHERE token_sha256 = ?');
    $s->execute([hash('sha256', $token)]);
    $x = $s->fetch();
    if (!$x || !hash_equals((string) $x['token_sha256'], hash('sha256', $token))) {
        return ['estado' => 'no_existe'];
    }
    $x = tiparEnlace($x);
    if (!$x['vigente']) {
        return ['estado' => $x['estado'], 'enlace' => $x];
    }
    // La propuesta y la versión se leen con el account_id DEL ENLACE: nunca se cruza a otra cuenta.
    $p = propuestaPorId($x['account_id'], $x['propuesta_id']);
    $v = $p ? versionComercial($x['account_id'], $p['id'], $x['version']) : null;
    if ($p === null || $v === null || $v['estructura'] === null) {
        return ['estado' => 'no_existe'];
    }
    return ['estado' => 'vigente', 'enlace' => $x, 'propuesta' => $p, 'version' => $v];
}

/** Registra una apertura del enlace (contador + fila de acceso). IP como HMAC: sirve para contar visitantes, no para identificarlos. */
function registrarAccesoEnlace(array $enlace, ?string $ip, ?string $agente): void
{
    $clave = (string) env('APP_ENCRYPTION_KEY', '') ?: 'licitapp-enlaces';
    getDB()->prepare('UPDATE propuesta_enlaces SET accesos = accesos + 1, primer_acceso_at = COALESCE(primer_acceso_at, NOW()), ultimo_acceso_at = NOW() WHERE id = ?')
        ->execute([$enlace['id']]);
    getDB()->prepare('INSERT INTO propuesta_enlace_accesos (enlace_id, account_id, ip_sha256, agente) VALUES (?,?,?,?)')
        ->execute([$enlace['id'], $enlace['account_id'], $ip !== null && $ip !== '' ? hash_hmac('sha256', $ip, $clave) : null, $agente !== null ? mb_substr($agente, 0, 200) : null]);
}

/** Últimos accesos de un enlace de la cuenta (para el panel). */
function accesosEnlace(int $accountId, int $enlaceId, int $limite = 20): array
{
    $s = getDB()->prepare('SELECT a.created_at, a.agente, a.ip_sha256 FROM propuesta_enlace_accesos a JOIN propuesta_enlaces e ON e.id = a.enlace_id
        WHERE a.enlace_id = ? AND e.account_id = ? ORDER BY a.id DESC LIMIT ' . max(1, min(200, $limite)));
    $s->execute([$enlaceId, $accountId]);
    return $s->fetchAll();
}

/** Enlace como lo ve la API / el agente (sin hash). */
function enlaceParaApi(array $x): array
{
    return ['id' => $x['id'], 'version' => $x['version'], 'proposito' => $x['proposito'], 'estado' => $x['estado'], 'pista' => '…' . $x['token_pista'], 'expira_at' => $x['expira_at'],
        'accesos' => $x['accesos'], 'primer_acceso_at' => $x['primer_acceso_at'], 'ultimo_acceso_at' => $x['ultimo_acceso_at'], 'creado_at' => $x['created_at']];
}
