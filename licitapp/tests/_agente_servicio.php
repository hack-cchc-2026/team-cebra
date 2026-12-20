<?php
/**
 * Ejecuta un endpoint de servicio del agente de WhatsApp (token AGENTE_WA_TOKEN) por CLI, simulando la petición.
 * Uso: php tests/_agente_servicio.php agente_wa_alertas.php '{"metodo":"POST","token":"...","get":{...},"cuerpo":{...}}'
 */

$peticion = json_decode($argv[2] ?? '{}', true) ?: [];
putenv('AGENTE_WA_TOKEN=' . ($peticion['env_token'] ?? 'token-de-servicio-de-prueba'));
$_SERVER['REQUEST_METHOD'] = $peticion['metodo'] ?? 'GET';
// En una petición HTTP real todos los valores de $_GET son strings; replicarlo (parametro() ignora no-strings).
$_GET = array_map(static fn ($v) => is_scalar($v) ? (string) $v : $v, $peticion['get'] ?? []);
$_SERVER['SCRIPT_FILENAME'] = realpath(__DIR__ . '/../public/api/v1/' . basename($argv[1]));
if (array_key_exists('token', $peticion)) {
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $peticion['token'];
}
if (array_key_exists('cuerpo', $peticion)) {
    $GLOBALS['CUERPO_PETICION'] = is_string($peticion['cuerpo']) ? $peticion['cuerpo'] : json_encode($peticion['cuerpo']);
}
require __DIR__ . '/../public/api/v1/' . basename($argv[1]);
