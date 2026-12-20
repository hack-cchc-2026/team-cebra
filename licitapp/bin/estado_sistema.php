<?php
/** Diagnóstico global reservado al operador del servidor: php bin/estado_sistema.php (lo mismo que la página Sistema). */
require __DIR__ . '/../config/bootstrap.php';
soloCli();
require_once __DIR__ . '/../config/actualizaciones.php';

echo json_encode(diagnosticoSistema(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
