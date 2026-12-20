<?php
/**
 * Arranque del panel web: sesión, login, CSRF y control de acceso.
 *
 * Patrones del SaaS de referencia (auth/auth.php): bcrypt, session_regenerate_id al entrar,
 * límite de intentos por IP y por correo, CSRF en todo POST. La cuenta sale siempre del usuario
 * en sesión (recargado de la base en cada petición), nunca de un parámetro.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/api_auth.php';
require_once __DIR__ . '/afinidad.php';
require_once __DIR__ . '/decisiones.php';

function esHttps(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

/** Ruta web de public/ (vacía si el subdominio apunta a public/, como en cPanel). */
function rutaBase(): string
{
    static $base = null;
    if ($base === null) {
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
        $base = preg_replace('#/panel$#', '', $dir);
    }
    return $base;
}

function url(string $ruta = ''): string
{
    return rutaBase() . '/' . ltrim($ruta, '/');
}

function e(mixed $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

function iniciarSesion(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('licitapp');
    // El navegador compara la ruta de la cookie con la URL codificada ("%20"), no con la de SCRIPT_NAME.
    $rutaCookie = implode('/', array_map('rawurlencode', explode('/', rutaBase())));
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $rutaCookie ?: '/',
        'secure' => esHttps(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function redirigir(string $ruta): void
{
    header('Location: ' . (str_starts_with($ruta, 'http') ? $ruta : url($ruta)));
    exit;
}

/* ------------------------------------------------------------------ CSRF */

function tokenCsrf(): string
{
    iniciarSesion();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function campoCsrf(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(tokenCsrf()) . '">';
}

function verificarCsrf(): void
{
    $enviado = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($enviado) || !hash_equals(tokenCsrf(), $enviado)) {
        http_response_code(419);
        exit('La sesión expiró o el formulario no es válido. Vuelve atrás y recarga la página.');
    }
}

/* ------------------------------------------------------------------ mensajes flash */

function flash(string $tipo, string $mensaje): void
{
    iniciarSesion();
    $_SESSION['flash'][] = ['tipo' => $tipo, 'mensaje' => $mensaje];
}

function tomarFlashes(): array
{
    iniciarSesion();
    $mensajes = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $mensajes;
}

/* ------------------------------------------------------------------ usuarios */

function crearUsuario(int $accountId, string $email, string $nombre, string $rol = 'miembro', ?string $clave = null): array
{
    $email = mb_strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Correo inválido');
    }
    $clave ??= rtrim(strtr(base64_encode(random_bytes(12)), '+/', 'Kx'), '=');
    if (mb_strlen($clave) < 10) {
        throw new InvalidArgumentException('La contraseña debe tener al menos 10 caracteres');
    }
    $existe = getDB()->prepare('SELECT COUNT(*) FROM usuarios WHERE email = ?');
    $existe->execute([$email]);
    if ((int) $existe->fetchColumn() > 0) {
        throw new InvalidArgumentException('Ya existe un usuario con ese correo');
    }
    getDB()->prepare('INSERT INTO usuarios (account_id, email, nombre, password_hash, rol) VALUES (?,?,?,?,?)')
        ->execute([$accountId, $email, mb_substr(trim($nombre) ?: $email, 0, 120), password_hash($clave, PASSWORD_DEFAULT),
            $rol === 'admin' ? 'admin' : 'miembro']);
    return ['id' => (int) getDB()->lastInsertId(), 'email' => $email, 'clave' => $clave];
}

/** Hash bcrypt real de un valor aleatorio descartado: iguala el tiempo de respuesta cuando el correo no existe. */
const HASH_FICTICIO = '$2y$10$pTu5lQKxh.mF0RQRhqfOIups3bZFRQdXIdZd4Lp1HF87OCTyp/bPK';

function ipCliente(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 45);
}

/** Devuelve null si entró, o el mensaje de error. */
function intentarLogin(string $email, string $clave): ?string
{
    $email = mb_strtolower(trim($email));
    if (!rateLimit('login-ip:' . ipCliente(), 10, 900) || !rateLimit('login-email:' . sha1($email), 5, 900)) {
        return 'Demasiados intentos. Espera 15 minutos antes de volver a intentar.';
    }
    $stmt = getDB()->prepare("SELECT u.*, a.estado AS cuenta_estado FROM usuarios u JOIN accounts a ON a.id = u.account_id WHERE u.email = ?");
    $stmt->execute([$email]);
    $u = $stmt->fetch();
    // password_verify siempre se ejecuta para no revelar por tiempo si el correo existe.
    $ok = password_verify($clave, $u['password_hash'] ?? HASH_FICTICIO);
    if (!$u || !$ok || !(int) $u['activo']) {
        return 'Correo o contraseña incorrectos.';
    }
    // Con la contraseña correcta se puede decir por qué no entra (no revela nada a quien no la conoce).
    if ($u['cuenta_estado'] === 'pendiente') {
        return 'Tu empresa está en revisión. Te avisaremos cuando quede habilitada.';
    }
    if ($u['cuenta_estado'] !== 'activa') {
        return 'El acceso de tu empresa está suspendido. Escríbenos para reactivarlo.';
    }
    iniciarSesion();
    session_regenerate_id(true);
    $_SESSION['usuario_id'] = (int) $u['id'];
    getDB()->prepare('UPDATE usuarios SET ultimo_login_at = NOW() WHERE id = ?')->execute([$u['id']]);
    if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
        getDB()->prepare('UPDATE usuarios SET password_hash = ? WHERE id = ?')->execute([password_hash($clave, PASSWORD_DEFAULT), $u['id']]);
    }
    return null;
}

function cerrarSesion(): void
{
    iniciarSesion();
    $_SESSION = [];
    session_destroy();
}

/** Usuario en sesión, recargado de la base (si lo desactivan, pierde acceso en la siguiente petición). */
function usuarioActual(): ?array
{
    static $cache = false;
    if ($cache !== false) {
        return $cache;
    }
    iniciarSesion();
    $id = (int) ($_SESSION['usuario_id'] ?? 0);
    $cache = null;
    if ($id > 0) {
        $stmt = getDB()->prepare("SELECT u.id, u.account_id, u.email, u.nombre, u.rol, u.es_superadmin, a.nombre AS cuenta, a.tipo
            FROM usuarios u JOIN accounts a ON a.id = u.account_id
            WHERE u.id = ? AND u.activo = 1 AND a.estado = 'activa'");
        $stmt->execute([$id]);
        $cache = $stmt->fetch() ?: null;
        if ($cache !== null) {
            $cache['es_superadmin'] = (bool) $cache['es_superadmin'];
        }
    }
    return $cache;
}

function requerirLogin(): array
{
    $u = usuarioActual();
    if ($u === null) {
        $volver = $_SERVER['REQUEST_URI'] ?? '';
        redirigir('login.php' . ($volver ? '?volver=' . rawurlencode($volver) : ''));
    }
    header('Cache-Control: no-store');
    header('X-Frame-Options: DENY');
    return $u;
}

/** Solo el dueño u operador de la plataforma (usuarios.es_superadmin): datos comunes a todas las empresas. */
function requerirSuperadmin(): array
{
    $u = requerirLogin();
    if (!$u['es_superadmin']) {
        http_response_code(403);
        exit('Solo el administrador de la plataforma.');
    }
    return $u;
}

function requerirAdmin(): array
{
    $u = requerirLogin();
    if ($u['rol'] !== 'admin') {
        http_response_code(403);
        exit('Solo administradores de la cuenta.');
    }
    return $u;
}

/** Solo se vuelve a rutas internas del panel (evita redirecciones abiertas). */
function destinoSeguro(?string $volver): string
{
    if ($volver && str_starts_with($volver, rutaBase() . '/panel/') && !str_contains(substr($volver, 1), '//') && !preg_match('/[\r\n]/', $volver)) {
        return $volver;
    }
    return url('panel/oportunidades.php');
}

function soloPost(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        exit;
    }
    verificarCsrf();
}

/* ------------------------------------------------------------------ cuenta propia */

/** Verifica la contraseña actual del usuario (para cambios sensibles). */
function claveCorrecta(int $usuarioId, string $clave): bool
{
    $stmt = getDB()->prepare('SELECT password_hash FROM usuarios WHERE id = ?');
    $stmt->execute([$usuarioId]);
    return password_verify($clave, (string) ($stmt->fetchColumn() ?: HASH_FICTICIO));
}

function cambiarClave(int $usuarioId, string $actual, string $nueva, string $repetida): void
{
    if (!rateLimit('cambio-clave:' . $usuarioId, 5, 900)) {
        throw new InvalidArgumentException('Demasiados intentos. Espera 15 minutos.');
    }
    if (!claveCorrecta($usuarioId, $actual)) {
        throw new InvalidArgumentException('La contraseña actual no es correcta.');
    }
    if (mb_strlen($nueva) < 10) {
        throw new InvalidArgumentException('La nueva contraseña debe tener al menos 10 caracteres.');
    }
    if ($nueva !== $repetida) {
        throw new InvalidArgumentException('Las contraseñas nuevas no coinciden.');
    }
    getDB()->prepare('UPDATE usuarios SET password_hash = ? WHERE id = ?')->execute([password_hash($nueva, PASSWORD_DEFAULT), $usuarioId]);
    session_regenerate_id(true);
}

/** Cambia nombre y correo; cambiar el correo exige la contraseña actual. */
function actualizarDatosUsuario(int $usuarioId, string $nombre, string $email, string $claveActual): void
{
    $email = mb_strtolower(trim($email));
    $nombre = mb_substr(trim($nombre), 0, 120);
    if ($nombre === '') {
        throw new InvalidArgumentException('El nombre no puede quedar vacío.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Correo inválido.');
    }
    $actual = getDB()->prepare('SELECT email FROM usuarios WHERE id = ?');
    $actual->execute([$usuarioId]);
    if ($email !== $actual->fetchColumn()) {
        if (!claveCorrecta($usuarioId, $claveActual)) {
            throw new InvalidArgumentException('Para cambiar el correo confirma tu contraseña actual.');
        }
        $existe = getDB()->prepare('SELECT COUNT(*) FROM usuarios WHERE email = ? AND id <> ?');
        $existe->execute([$email, $usuarioId]);
        if ((int) $existe->fetchColumn() > 0) {
            throw new InvalidArgumentException('Ese correo ya lo usa otro usuario.');
        }
    }
    getDB()->prepare('UPDATE usuarios SET nombre = ?, email = ? WHERE id = ?')->execute([$nombre, $email, $usuarioId]);
}

/** Un administrador genera una contraseña nueva para otro usuario de su cuenta. Devuelve la contraseña. */
function restablecerClave(int $accountId, int $usuarioId): string
{
    $clave = rtrim(strtr(base64_encode(random_bytes(12)), '+/', 'Kx'), '=');
    $stmt = getDB()->prepare('UPDATE usuarios SET password_hash = ? WHERE id = ? AND account_id = ?');
    $stmt->execute([password_hash($clave, PASSWORD_DEFAULT), $usuarioId, $accountId]);
    if ($stmt->rowCount() === 0) {
        throw new InvalidArgumentException('Usuario no encontrado en tu cuenta.');
    }
    return $clave;
}
