<?php
/**
 * Compra Ágil ahora vive en la bandeja única de Oportunidades (tipo=compra_agil). Esta dirección se conserva para
 * los enlaces ya enviados (correos, alertas, marcadores): redirige con sus filtros. Un texto buscado sigue yendo a
 * Buscar Compras Ágiles, que busca en todas y no solo en las del perfil.
 */

require __DIR__ . '/../../config/web.php';

requerirLogin();
$texto = static fn (string $k): string => is_string($_GET[$k] ?? null) ? mb_substr(trim($_GET[$k]), 0, 100) : '';
if ($texto('q') !== '') {
    redirigir('panel/compra_agil_buscar.php?' . http_build_query(array_filter(['q' => $texto('q'), 'region' => $texto('region'),
        'llamado' => $texto('llamado'), 'cuentas' => $texto('cuentas')], static fn (string $v): bool => $v !== '')));
}
$filtros = array_filter(array_map($texto, array_combine($claves = ['vista', 'nivel', 'region', 'llamado', 'cuentas', 'orden', 'p'], $claves)),
    static fn (string $v): bool => $v !== '');
redirigir('panel/oportunidades.php?' . http_build_query(['tipo' => 'compra_agil'] + $filtros));
