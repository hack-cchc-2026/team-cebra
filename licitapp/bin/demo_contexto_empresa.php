<?php
/**
 * Carga o borra el lote DEMO de contexto de empresa: «Constructora Quillay Andino SpA», empresa FICTICIA (no existe).
 *
 *   php bin/demo_contexto_empresa.php --ver                 # cuántas filas demo hay y en qué cuenta
 *   php bin/demo_contexto_empresa.php --cargar [--cuenta=2] # carga el lote (no duplica: si ya está, no hace nada)
 *   php bin/demo_contexto_empresa.php --borrar [--cuenta=2] # borra SOLO las filas es_demo = 1 del lote
 *
 * Requiere la migración 049. Todo queda con es_demo = 1 y lote_demo = 'demo-ficticia-quillay-2026-12', y cada fila
 * dice en su fuente que es un perfil ficticio. Para poner la empresa real: --borrar y cargar sus datos con su fuente
 * verdadera (mismo formato). Ver docs/journey-oferente-incremento-8-propuesta-comercial.md.
 */

require __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/contexto_empresa.php';
soloCli();
$args = argumentos($argv);
$datos = require __DIR__ . '/datos/demo_contexto_ficticio.php';
$cuenta = (int) ($args['cuenta'] ?? 2);

if (!contextoEmpresaDisponible()) {
    fwrite(STDERR, "Falta aplicar la migración 049 (sql/049_contexto_empresa_propuesta_comercial.sql).\n");
    exit(1);
}
$contar = static function () use ($cuenta): int {
    $s = getDB()->prepare('SELECT COUNT(*) FROM empresa_contexto WHERE es_demo = 1 AND lote_demo = ? AND account_id = ?');
    $s->execute([LOTE_DEMO_FICTICIO, $cuenta]);
    return (int) $s->fetchColumn();
};

if (isset($args['borrar'])) {
    $n = borrarLoteDemoContexto(LOTE_DEMO_FICTICIO, $cuenta);
    echo "Borradas $n filas demo del lote " . LOTE_DEMO_FICTICIO . " en la cuenta $cuenta.\n";
    exit(0);
}
if (isset($args['cargar'])) {
    $nombre = getDB()->prepare('SELECT nombre FROM accounts WHERE id = ?');
    $nombre->execute([$cuenta]);
    if (($n = $nombre->fetchColumn()) === false) {
        fwrite(STDERR, "La cuenta $cuenta no existe.\n");
        exit(1);
    }
    if ($contar() > 0) {
        echo "La cuenta $cuenta ($n) ya tiene el lote demo (" . $contar() . " filas). Bórralo primero con --borrar si quieres recargarlo.\n";
        exit(0);
    }
    $db = getDB();
    $db->beginTransaction();
    foreach ($datos as $fila) {
        guardarEntradaContexto($cuenta, $fila + ['es_demo' => 1, 'lote_demo' => LOTE_DEMO_FICTICIO], ['usuario_id' => null, 'origen' => 'sistema']);
    }
    $db->commit();
    echo 'Cargadas ' . count($datos) . " filas demo en la cuenta $cuenta ($n), lote " . LOTE_DEMO_FICTICIO . ".\n";
    exit(0);
}
echo 'Lote ' . LOTE_DEMO_FICTICIO . ': ' . $contar() . " filas en la cuenta $cuenta (el archivo trae " . count($datos) . ").\n";
