<?php
/**
 * GET /api/v1/presupuesto_oferta.php?codigo=… — validación económica del PRESUPUESTO (XLSX) de la carpeta de oferta
 * (journey del oferente, incremento 4): estado (coherente / revisar / incoherente / no legible), totales leídos del
 * libro (decimales exactos, como texto), contraste con el monto a ofertar y hallazgos con su CITA (hoja!celda, partida,
 * fórmula). DETERMINISTA y de solo lectura (no persiste: el panel guarda el historial al abrir la carpeta). No devuelve
 * el archivo ni todas las partidas. Lo usa el agente de WhatsApp (revisar_presupuesto) y el MCP.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';
require_once __DIR__ . '/../../../config/presupuesto_oferta.php';

$l = licitacionApi($cuenta, parametro('codigo'));
$p = presupuestoCarpeta($cuenta['account_id'], (int) $l['id']);
jsonOk(
    ['licitacion' => ['codigo' => $l['codigo_externo'], 'nombre' => $l['nombre']]] + presupuestoParaApi($p),
    ['nota' => 'Reglas de presupuesto ' . PRESUPUESTO_REGLA_VERSION . ': aritmética, unidad de la partida vs. la de su precio, moneda, datos faltantes y contraste con el monto a ofertar. '
        . ($p['disponible'] ? '' : 'Historial desactivado (migración 045 sin aplicar).')],
);
