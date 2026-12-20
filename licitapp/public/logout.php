<?php
require __DIR__ . '/../config/web.php';

soloPost();
cerrarSesion();
redirigir('login.php');
