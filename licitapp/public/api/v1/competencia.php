<?php
/**
 * GET /api/v1/competencia.php — dónde competir con ventaja: licitaciones con un solo oferente, compradores con poca
 * competencia (y su proveedor dominante), desiertas o revocadas del último año (y si volvieron a publicarse) y
 * contratos de la competencia que vencen en las cuentas objetivo. Filtros: region, tipo_comprador (texto); los
 * contratos para arrebatar no se filtran (dependen de las cuentas objetivo).
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_mercado.php';

$id = $cuenta['account_id'];
$f = filtrosMercadoApi($id);
$resumen = resumenCompetencia($id, $f);
$poca = compradoresPocaCompetencia($id, $f, 15);
$desiertas = desiertasRecientes($id, $f, 15);
$arrebatar = contratosParaArrebatar($id, 15);

jsonOk([
    'cuenta' => $cuenta['cuenta'],
    'filtros' => filtrosMercadoTexto($f),
    'resumen' => [
        'licitaciones_con_un_oferente_pct' => $resumen['pct_un_oferente'],
        'licitaciones_con_un_oferente' => $resumen['un_oferente'],
        'licitaciones_con_oferentes_conocidos' => $resumen['con_oferentes'],
        'compradores_poca_competencia' => $poca['total'],
        'desiertas_12_meses' => $desiertas['total'],
        'desiertas_sin_volver_a_publicarse' => $desiertas['pendientes'],
        'contratos_para_arrebatar' => $arrebatar['total'],
        'cuentas_objetivo' => $arrebatar['cuentas'],
    ],
    'compradores_poca_competencia' => array_map(static fn (array $c): array => [
        'organismo' => $c['nombre'], 'organismo_codigo' => $c['codigo'], 'tipo_comprador' => TIPOS_COMPRADOR[$c['tipo']],
        'monto_adjudicado_clp' => $c['monto'], 'licitaciones' => $c['licitaciones'], 'con_un_oferente_pct' => $c['pct_un_oferente'],
        'oferentes_promedio' => $c['oferentes'], 'abiertas_ahora' => $c['abiertas'],
        'proveedor_dominante' => $c['dominante'] ? ['proveedor' => $c['dominante']['nombre'], 'pct_monto' => $c['dominante']['pct']] : null,
    ], $poca['filas']),
    'desiertas' => array_map(static fn (array $d): array => [
        'codigo' => $d['codigo_externo'], 'nombre' => $d['nombre'], 'estado' => $d['estado'], 'organismo' => $d['organismo_nombre'],
        'fecha_publicacion' => $d['fecha_publicacion'], 'monto_estimado_clp' => $d['monto_estimado'] !== null ? (float) $d['monto_estimado'] : null,
        'volvio_a_publicarse' => $d['republicada'] ? ['codigo' => $d['republicada']['codigo'], 'fecha' => $d['republicada']['fecha'], 'abierta' => $d['republicada']['activa']] : null,
    ], $desiertas['filas']),
    'contratos_para_arrebatar' => array_map(static fn (array $c): array => [
        'codigo' => $c['codigo_externo'], 'nombre' => $c['nombre'], 'organismo' => $c['organismo_nombre'],
        'proveedor_actual' => $c['ganador'], 'monto_adjudicado_clp' => $c['monto_adjudicado_clp'] !== null ? (float) $c['monto_adjudicado_clp'] : null,
        'fin_estimado' => $c['fin'], 'gano_sin_competencia' => (int) $c['numero_oferentes'] === 1, 'posible_relicitacion' => $c['posible_relicitacion'],
    ], $arrebatar['filas']),
], metaMercado($id));
