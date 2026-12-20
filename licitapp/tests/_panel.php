<?php
/**
 * Ejecuta una página o acción del panel por CLI con una sesión iniciada (para probarlas sin Apache).
 * Uso: php tests/_panel.php cuentas_objetivo.php '{"usuario":1,"get":{},"post":{},"metodo":"GET","json":false,"csrf":true,"cabeceras":{}}'
 * Con "publico": true ejecuta una página de public/ (login.php, registro.php) en vez de public/panel/; "usuario": 0 = sin sesión.
 * Imprime JSON: {status, cuerpo, flashes, sesion}. Los mensajes flash y los datos de una sola vez que deja la sesión
 * (clave_unica, nuevo_usuario) permiten revisar las acciones que redirigen.
 */

$peticion = json_decode($argv[2] ?? '{}', true) ?: [];
$script = basename($argv[1]);
$_SERVER['REQUEST_METHOD'] = $peticion['metodo'] ?? 'GET';
$carpeta = !empty($peticion['publico']) ? '' : '/panel';
$_SERVER['SCRIPT_NAME'] = $carpeta . '/' . $script;
$_SERVER['REQUEST_URI'] = $carpeta . '/' . $script;
$_SERVER['REMOTE_ADDR'] = $peticion['ip'] ?? '127.0.0.1';
$_SERVER['HTTP_ACCEPT'] = !empty($peticion['json']) ? 'application/json' : 'text/html';
// Cabeceras extra de la petición, p. ej. {"Origin": "https://sitio"} → $_SERVER['HTTP_ORIGIN'].
foreach ($peticion['cabeceras'] ?? [] as $nombre => $valor) {
    $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $nombre))] = $valor;
}
$_GET = $peticion['get'] ?? [];

ob_start();
register_shutdown_function(static function (): void {
    $cuerpo = (string) ob_get_clean();
    echo json_encode(['status' => http_response_code() ?: 200, 'cuerpo' => $cuerpo, 'flashes' => $_SESSION['flash'] ?? [],
        'sesion' => array_intersect_key($_SESSION ?? [], ['clave_unica' => 1, 'nuevo_usuario' => 1, 'nueva_empresa' => 1, 'usuario_id' => 1])], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
});

// La sesión se abre aquí sin cargar config/web.php (la página lo carga con require): mismo nombre que iniciarSesion().
session_name('licitapp');
session_start();
if (!empty($peticion['usuario'])) {
    $_SESSION['usuario_id'] = (int) $peticion['usuario'];
}
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$_POST = ($peticion['post'] ?? []) + (($peticion['csrf'] ?? true) ? ['_csrf' => $_SESSION['csrf']] : []);
chdir(__DIR__ . '/../public' . $carpeta);
require __DIR__ . '/../public' . $carpeta . '/' . $script;
