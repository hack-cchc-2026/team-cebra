<?php
/**
 * GET /api/v1/propuesta_comercial.php?codigo=…[&version=N] — BORRADOR de propuesta comercial y costos de la carpeta
 * (incremento 8): estado (borrador/en_revision/aprobada), versión, argumentos por criterio de evaluación con su
 * evidencia citada, costos con la fuente de cada cifra (null = dato faltante), supuestos, faltantes, y los enlaces en
 * vivo de la propuesta con sus accesos (sin token: el token solo se entrega al crearlo). Solo lectura.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';
require_once __DIR__ . '/../../../config/propuesta_enlaces.php';
require_once __DIR__ . '/../../../config/propuesta_fases.php';

$l = licitacionApi($cuenta, parametro('codigo'));
$version = parametro('version') !== null && ctype_digit((string) parametro('version')) ? (int) parametro('version') : null;
$b = borradorComercialParaApi($cuenta['account_id'], $l['id'], $version);
$p = propuestaComercial($cuenta['account_id'], $l['id']);
jsonOk(['licitacion' => ['codigo' => $l['codigo_externo'], 'nombre' => $l['nombre']]] + $b
    + ['enlaces' => $p !== null ? array_map('enlaceParaApi', enlacesDePropuesta($cuenta['account_id'], $p['id'])) : []]
    + ['fases' => fasePropuestaParaApi($cuenta['account_id'], $l['id'])],
    ['nota' => 'Es un BORRADOR sujeto a revisión humana: nunca se envía ni se presenta solo. Para compartirlo, crea un enlace en vivo (propuesta_comercial_accion.php accion=enlace).']);
