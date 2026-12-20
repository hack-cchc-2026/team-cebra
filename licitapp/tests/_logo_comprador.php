<?php
require_once __DIR__ . '/../config/bootstrap.php';
soloCli();
if (!str_ends_with((string) env('DB_NAME'), '_test')) exit('Solo base de pruebas');
ob_start();
$r = json_decode($argv[1] ?? '{}', true) ?: [];
$_SERVER['SCRIPT_NAME'] = '/panel/logo_comprador.php';
$_SERVER['REQUEST_METHOD'] = $r['metodo'] ?? 'GET';
$_GET = $r['get'] ?? [];
session_name('licitapp');
session_save_path(sys_get_temp_dir());
session_start();
if (isset($r['usuario'])) $_SESSION['usuario_id'] = $r['usuario'];
register_shutdown_function(static function (): void {
    echo '\nESTADO_HTTP:' . (http_response_code() ?: 200);
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    session_destroy();
});
require __DIR__ . '/../public/panel/logo_comprador.php';
