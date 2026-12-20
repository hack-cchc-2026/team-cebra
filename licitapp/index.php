<?php
// Entrada para instalaciones en subdirectorio; public/ resuelve la sesión existente.
header('Cache-Control: no-store');
header('Location: public/');
exit;
