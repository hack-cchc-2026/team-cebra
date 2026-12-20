<?php
require __DIR__ . '/../config/web.php';

redirigir(usuarioActual() ? 'panel/oportunidades.php' : 'login.php');
