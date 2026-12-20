<?php
/** Proceso hijo del test de concurrencia: intenta N reservas e imprime cuántas obtuvo. */
require __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/cuota.php';
$ok = 0;
for ($i = 0; $i < (int) $argv[1]; $i++) {
    try {
        reservarIntento();
        $ok++;
    } catch (CuotaAgotada) {
    }
}
echo $ok;
