<?php
/**
 * GET /api/v1/licitacion.php?codigo=… — ficha completa desde el índice local (líneas, cambios, frescura).
 */

require __DIR__ . '/../../../config/api.php';

$codigo = validarCodigo(parametro('codigo'));

$ficha = obtenerLicitacionPorCodigo($codigo, (int) $cuenta['account_id']);
if ($ficha === null) {
    jsonError(404, 'no_indexada', solicitarDetalleNoIndexado($cuenta['account_id'], $codigo));
}
unset($ficha['_id']);
jsonOk($ficha);
