<?php
/**
 * GET /api/v1/panorama.php — panorama del rubro de la empresa: adjudicado y licitaciones de los últimos 12 meses
 * frente a los 12 anteriores, monto por año, estacionalidad, regiones, tipos de comprador y cuota de mercado (con la
 * posición de la empresa si su perfil tiene RUT). Filtros: region, tipo_comprador (texto).
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_mercado.php';

$id = $cuenta['account_id'];
$f = filtrosMercadoApi($id);
$p = panoramaRubro($id, $f);
$c = $p['cuota'];
$meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
$total = static fn (array $filas): float => array_sum(array_map(static fn (array $r): float => (float) $r['monto'], $filas));
$totalRegiones = $total($p['por_region']);
$totalTipos = $total($p['por_tipo']);
$pct = static fn (float $v, float $t): ?float => $t > 0 ? round(100 * $v / $t, 1) : null;

jsonOk([
    'cuenta' => $cuenta['cuenta'],
    'filtros' => filtrosMercadoTexto($f),
    'ultimos_12_meses' => [
        'monto_adjudicado_clp' => $p['monto_12'],
        'monto_adjudicado_12_anteriores_clp' => $p['monto_previo'],
        'variacion_monto_pct' => $p['variacion'],
        'licitaciones_publicadas' => $p['lic_12'],
        'licitaciones_12_anteriores' => $p['lic_previo'],
    ],
    'compradores' => $p['compradores'],
    'oferentes_promedio' => $p['oferentes'],
    'por_anio' => array_map(static fn (array $a): array => ['anio' => (int) $a['anio'], 'adjudicadas' => (int) $a['n'], 'monto_clp' => (float) $a['monto']], $p['por_anio']),
    'publicaciones_por_mes' => array_combine($meses, array_values($p['por_mes'])),
    'regiones' => array_map(static fn (array $r): array => ['region' => $r['region'], 'licitaciones' => (int) $r['n'], 'monto_clp' => (float) $r['monto'],
        'pct_monto' => $pct((float) $r['monto'], $totalRegiones)], array_slice($p['por_region'], 0, 10)),
    'tipos_comprador' => array_map(static fn (array $t): array => ['tipo_comprador' => TIPOS_COMPRADOR[$t['tipo']], 'compradores' => $t['compradores'],
        'licitaciones' => $t['n'], 'monto_clp' => $t['monto'], 'pct_monto' => $pct($t['monto'], $totalTipos)], $p['por_tipo']),
    'cuota_mercado' => [
        'monto_adjudicado_clp' => $c['monto'],
        'proveedores_que_ganaron' => $c['ganadores'],
        'concentracion_top10_pct' => $c['concentracion'],
        'top10' => array_map(static fn (array $r): array => ['proveedor' => $r['nombre'], 'monto_clp' => $r['monto'], 'pct' => round($r['pct'], 1),
            'adjudicaciones' => $r['ganadas'], 'compradores' => $r['compradores']], $c['top']),
        'tu_empresa' => $c['tu'] === null ? null : ['monto_clp' => $c['tu']['monto'], 'pct' => round($c['tu']['pct'], 2),
            'adjudicaciones' => $c['tu']['ganadas'], 'posicion' => $c['tu']['posicion']],
    ],
], metaMercado($id));
