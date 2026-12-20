<?php
/** Precios para ganar ahora es la pestaña Precios para ganar de Tu mercado (mercado.php): los enlaces antiguos llevan ahí con el mismo filtro. */

require __DIR__ . '/../../config/web.php';

$q = http_build_query(['vista' => 'precios'] + array_filter(['region' => $_GET['region'] ?? '', 'tipo' => $_GET['tipo'] ?? ''], static fn ($v): bool => is_string($v) && $v !== ''));
redirigir('panel/mercado.php' . ($q !== '' ? '?' . $q : ''));
