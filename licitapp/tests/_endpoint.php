<?php
/**
 * Ejecuta un endpoint por CLI simulando una petición (para probar la API sin Apache).
 * Uso: php tests/_endpoint.php licitaciones.php '{"get":{...},"key":"lk_...","metodo":"GET"}'
 * Para POST: "cuerpo" (objeto o texto, llega a cuerpoJson()) y "cabeceras" ({"Idempotency-Key": "…"}).
 */

$peticion = json_decode($argv[2] ?? '{}', true) ?: [];
$_SERVER['REQUEST_METHOD'] = $peticion['metodo'] ?? 'GET';
$_GET = $peticion['get'] ?? [];
$_SERVER['SCRIPT_FILENAME'] = realpath(__DIR__ . '/../public/api/v1/' . basename($argv[1]));
if (!empty($peticion['key'])) {
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $peticion['key'];
}
if (array_key_exists('cuerpo', $peticion)) {
    $GLOBALS['CUERPO_PETICION'] = is_string($peticion['cuerpo']) ? $peticion['cuerpo'] : json_encode($peticion['cuerpo']);
}
foreach ($peticion['cabeceras'] ?? [] as $nombre => $valor) {
    $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $nombre))] = $valor;
}
require __DIR__ . '/../public/api/v1/' . basename($argv[1]);
