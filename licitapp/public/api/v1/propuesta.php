<?php
/**
 * POST /api/v1/propuesta.php — trabaja una propuesta de la carpeta de oferta. Dos acciones:
 *   · guardar una VERSIÓN nueva: { codigo, tipo, contenido, titulo?, insumos? } — no sobrescribe; agrega al historial.
 *   · cambiar de ESTADO:         { codigo, tipo, estado, confirmado? } — estado: borrador|en_revision|aprobada|descartada.
 *     Aprobar (estado='aprobada') exige confirmado:true (acto explícito del oferente).
 * La empresa sale de la key; la licitación, del código. Queda en la bitácora y se puede deshacer desde el panel.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';
require_once __DIR__ . '/../../../config/propuestas.php';

$autor = autorApi($cuenta);
$d = cuerpoJson();
$l = licitacionApi($cuenta, is_string($d['codigo'] ?? null) ? $d['codigo'] : null);

try {
    $tipo = tipoPropuestaValido($d['tipo'] ?? null);
    if (array_key_exists('estado', $d) && (string) $d['estado'] !== '') {
        $prop = propuestaPorTipo($cuenta['account_id'], $l['id'], $tipo);
        if ($prop === null) {
            jsonError(404, 'propuesta_no_encontrada', 'Aún no hay una ' . mb_strtolower(TIPOS_PROPUESTA[$tipo]) . ' para esta licitación. Guarda primero su contenido.');
        }
        $p = cambiarEstadoPropuesta($cuenta['account_id'], $prop['id'], (string) $d['estado'], $autor, !empty($d['confirmado']));
    } else {
        $datos = array_intersect_key($d, array_flip(['titulo', 'contenido', 'insumos']));
        $p = guardarVersionPropuesta($cuenta['account_id'], $l['id'], $tipo, $datos, $autor);
    }
} catch (InvalidArgumentException $e) {
    errorEscrituraApi($e);
}
jsonOk(['propuesta' => array_values(array_filter(propuestasParaApi($cuenta['account_id'], $l['id'], true),
    static fn (array $x): bool => $x['id'] === $p['id']))[0] ?? null], ['nota' => NOTA_ESCRITURA_API]);
