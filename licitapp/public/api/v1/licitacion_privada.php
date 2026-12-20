<?php
/**
 * POST /api/v1/licitacion_privada.php — crea o edita una licitación privada de la cuenta autenticada.
 * Cuerpo JSON:
 *   {nombre, descripcion?, organismo_nombre?, tipo?, moneda?, monto_estimado?, fecha_cierre?, id?}
 * Devuelve: {id, codigo, ...} con el resto de los campos.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/licitaciones_privadas.php';

$autor = autorApi($cuenta);
$cuerpo = cuerpoJson();
$accountId = (int) $cuenta['account_id'];

try {
    if (!empty($cuerpo['id'])) {
        $priv = editarLicitacionPrivada($accountId, (int) $cuerpo['id'], $cuerpo, $autor);
    } else {
        $priv = crearLicitacionPrivada($accountId, $cuerpo, $autor);
    }
} catch (InvalidArgumentException $e) {
    jsonError(400, 'datos_invalidos', $e->getMessage());
}

jsonOk($priv);
