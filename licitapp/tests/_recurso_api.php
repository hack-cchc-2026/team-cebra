<?php
/** Simula un recurso privado para comprobar empresa y permiso con una clave real. Solo CLI. */
require __DIR__ . '/../config/bootstrap.php';
soloCli();
require_once __DIR__ . '/../config/http.php';
require_once __DIR__ . '/../config/api_auth.php';
$entrada = json_decode($argv[1] ?? '{}', true);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . ($entrada['key'] ?? '');
$cuenta = autenticarApi();
requerirCuentaApi($cuenta, (int) ($entrada['account_id'] ?? 0), $entrada['permiso'] ?? '');
jsonOk(['autorizado' => true]);
