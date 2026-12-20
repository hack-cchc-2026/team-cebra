<?php
/**
 * POST /api/v1/viabilidad.php — calcula y PERSISTE el diagnóstico de viabilidad en 4 ejes (técnica, económica,
 * operativa, documental) de una licitación para la cuenta, con su Go/No-Go determinista. Cuerpo: { codigo }.
 * Lo usa el MCP/agente con una key personal (cuentas:escribir); el diagnóstico queda en la carpeta de oferta y
 * se ve en el panel. La lectura sin persistir va por analizar.php (incluye 'viabilidad').
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';
require_once __DIR__ . '/../../../config/viabilidad.php';

$autor = autorApi($cuenta);
$d = cuerpoJson();
$codigo = validarCodigo(is_string($d['codigo'] ?? null) ? $d['codigo'] : null);

try {
    $diag = diagnosticarYGuardarViabilidad($cuenta['account_id'], $codigo, $autor);
} catch (InvalidArgumentException $e) {
    errorEscrituraApi($e);
}
if ($diag === null) {
    jsonError(404, 'no_indexada', solicitarDetalleNoIndexado($cuenta['account_id'], $codigo));
}
jsonOk(['codigo' => $diag['codigo'], 'ejes' => $diag['ejes'], 'go' => $diag['go'], 'regla_version' => $diag['regla_version'], 'aviso' => $diag['aviso']],
    ['nota' => 'Diagnóstico determinista; queda en la carpeta de oferta del panel.']);
