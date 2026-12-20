<?php
/**
 * Precios para ganar: muestra comparable de licitaciones (un solo ganador, estimado en pesos, proporción plausible) y de
 * Compras Ágiles del rubro, "ganó la más barata" solo cuando se puede medir, percentiles, tramos de competencia y la página.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/inteligencia.php';
require_once __DIR__ . '/../config/precios.php';

limpiarBase();
$db = getDB();

function pagina(string $script, int $usuario, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_panel.php') . ' ' . escapeshellarg($script) . ' '
        . escapeshellarg(json_encode(['usuario' => $usuario] + $opciones)));
    return json_decode((string) $salida, true) ?: ['status' => 0, 'cuerpo' => (string) $salida, 'flashes' => []];
}

$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$proveedores = [];
foreach (['A', 'B', 'C'] as $i => $letra) {
    $db->prepare('INSERT INTO proveedores (rut, nombre) VALUES (?, ?)')->execute(['7700000' . $i . '-1', "PROVEEDOR $letra"]);
    $proveedores[$letra] = (int) $db->lastInsertId();
}

/** Licitación adjudicada del rubro, estimado $10 M; $ofertas = [[proveedor, ofertado, líneas ofertadas, líneas ganadas]]. */
$licitacion = static function (string $codigo, array $ofertas, string $region = 'Región de Valparaíso') use ($db, $cebra, $proveedores): void {
    $db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, organismo_codigo, organismo_nombre, region, moneda, monto_estimado,
            fecha_publicacion, fecha_adjudicacion, numero_oferentes, huella, fuente_ultima, ingested_at)
        VALUES (?, ?, 8, 'Adjudicada', '5001', 'I MUNICIPALIDAD DE ALFA', ?, 'CLP', 10000000, NOW() - INTERVAL 3 MONTH, NOW() - INTERVAL 2 MONTH, ?, ?, 'zip', NOW())")
        ->execute([$codigo, "Campaña $codigo", $region, count($ofertas), sha1($codigo)]);
    $id = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO mercado_cuenta (account_id, licitacion_id, coincidencia) VALUES (?, ?, 60)')->execute([$cebra['id'], $id]);
    foreach ($ofertas as [$p, $monto, $lineas, $ganadas]) {
        $db->prepare("INSERT INTO ofertas (licitacion_id, proveedor_id, lineas_ofertadas, lineas_ganadas, moneda, total_ofertado_clp, total_adjudicado_clp)
            VALUES (?, ?, ?, ?, 'CLP', ?, ?)")->execute([$id, $proveedores[$p], $lineas, $ganadas, $monto, $ganadas ? $monto : null]);
    }
};
$licitacion('L-1', [['A', 8000000, 1, 1], ['B', 9000000, 1, 0]]);            // 80 %, ganó la más barata
$licitacion('L-2', [['A', 9000000, 1, 1], ['B', 7000000, 1, 0], ['C', 9500000, 1, 0]]); // 90 %, no ganó la más barata
$licitacion('L-3', [['B', 10000000, 1, 1]]);                                 // 100 %, un solo oferente: no se mide
$licitacion('L-4', [['A', 50000, 1, 1], ['B', 60000, 1, 0]]);                // 0,5 %: precio unitario, fuera
$licitacion('L-5', [['A', 4000000, 2, 1], ['B', 5000000, 2, 1]]);            // dos ganadores, fuera
$licitacion('L-6', [['C', 7000000, 3, 3], ['A', 2000000, 1, 0]], 'Región del Biobío'); // 70 %, líneas distintas: no se mide

/** Compra Ágil del rubro con $1 M disponible; $cotizaciones = [[rut, monto, seleccionada]]. */
$compra = static function (string $codigo, array $cotizaciones, bool $descartada = false) use ($db, $cebra): void {
    $db->prepare("INSERT INTO compras_agiles (codigo, nombre, estado, organismo_nombre, region, monto_clp, fecha_publicacion, fuente)
        VALUES (?, ?, 'cerrada', 'I MUNICIPALIDAD DE ALFA', 'Región de Valparaíso', 1000000, NOW() - INTERVAL 1 MONTH, 'zip')")->execute([$codigo, "Afiches $codigo"]);
    $id = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO oportunidades_ca (account_id, compra_agil_id, score, descartada, perfil_version) VALUES (?, ?, 70, ?, 1)')->execute([$cebra['id'], $id, (int) $descartada]);
    foreach ($cotizaciones as [$rut, $monto, $sel]) {
        $db->prepare("INSERT INTO compra_agil_cotizaciones (compra_agil_id, proveedor_rut, moneda, monto_total, monto_clp, seleccionada) VALUES (?, ?, 'CLP', ?, ?, ?)")
            ->execute([$id, $rut, $monto, $monto, (int) $sel]);
    }
};
$compra('C-1', [['1-9', 900000, true], ['2-7', 950000, false]]);   // 90 %, ganó la más barata
$compra('C-2', [['1-9', 1000000, true]]);                          // 100 %, sola
$compra('C-3', [['1-9', 2000000, true], ['2-7', 2100000, false]]); // 200 %: fuera
$compra('C-4', [['1-9', 500000, true]], true);                     // descartada: fuera del rubro

seccion('Licitaciones');
$lic = resumenPrecios(casosPrecioLicitaciones($cebra['id'], []));
check($lic['n'] === 4 && $lic['proporciones'] === [0.7, 0.8, 0.9, 1.0], 'muestra: un ganador, proporción plausible (sin precios unitarios ni dos ganadores)');
check(abs($lic['mediana'] - 0.85) < 1e-9 && abs($lic['p25'] - 0.775) < 1e-9 && abs($lic['p75'] - 0.925) < 1e-9, 'mediana y rango típico (p25–p75)');
check($lic['medibles'] === 2 && $lic['pct_mas_barato'] === 50, '"ganó la más barata" solo con 2+ oferentes y las mismas líneas');
check(abs($lic['margen_mediano'] - ((9000000 / 8000000 - 1) + (7000000 / 9000000 - 1)) / 2) < 1e-9, 'margen frente a la mejor oferta perdedora');
check($lic['tramos']['1']['n'] === 1 && $lic['tramos']['2 a 3']['n'] === 3 && $lic['tramos']['2 a 3']['mediana'] === null, 'tramos de competencia (sin mediana con pocos casos)');
check($lic['histograma']['70%'] === 1 && $lic['histograma']['100%'] === 1 && array_sum($lic['histograma']) === 4, 'histograma por tramos de 10 puntos');
check(resumenPrecios(casosPrecioLicitaciones($cebra['id'], ['region' => 'Región del Biobío']))['n'] === 1, 'el filtro de región se aplica');

seccion('Compra Ágil');
$ca = resumenPrecios(casosPrecioComprasAgiles($cebra['id'], []));
check($ca['n'] === 2 && $ca['proporciones'] === [0.9, 1.0], 'muestra: del rubro (no descartadas), una seleccionada y proporción plausible');
check($ca['medibles'] === 1 && $ca['pct_mas_barato'] === 100, 'la más barata ganó (solo cuenta con más de una cotización)');
check(resumenPrecios(casosPrecioComprasAgiles($cebra['id'], ['tipo' => 'universidad']))['n'] === 0, 'el filtro de tipo de comprador se aplica');
check(resumenPrecios([])['mediana'] === null && pctPrecio(null) === '—' && pctPrecio(0.834) === '83 %', 'sin casos no hay mediana');

seccion('Página');
// Precios para ganar es una pestaña de Tu mercado; precios.php redirige a ella.
$p = pagina('mercado.php', $ana['id'], ['get' => ['vista' => 'precios']]);
check($p['status'] === 200 && !preg_match('/(Warning|Notice|Deprecated|Fatal error)\b/', $p['cuerpo']), 'Precios para ganar carga sin avisos');
check(str_contains($p['cuerpo'], 'id="datos-precios"') && str_contains($p['cuerpo'], 'precios.js') && !str_contains($p['cuerpo'], 'panel/mercado.php'),
    'conserva el simulador autorizado sin acceso desde el menú');
check(!str_contains(pagina('mercado.php', $ana['id'])['cuerpo'], 'precios.js'), 'las otras pestañas no cargan el script del simulador');
check(str_contains($p['cuerpo'], '85 %') && str_contains($p['cuerpo'], '50 %'), 'muestra la mediana y cuánto ganó la más barata');

seccion('Precio para ganar de un negocio');
check(rangoPrecioPara($cebra['id'], 'licitaciones', '5001', 'I MUNICIPALIDAD DE ALFA', 20000000.0) === null, 'con menos de 10 casos no hay rango');
for ($i = 0; $i < 8; $i++) {
    $licitacion("L-X$i", [['A', 8000000 + $i * 100000, 1, 1], ['B', 9900000, 1, 0]]);
}
$db->exec("UPDATE licitaciones SET organismo_codigo = '5009', organismo_nombre = 'HOSPITAL OMEGA' WHERE codigo_externo = 'L-6'");
$r = rangoPrecioPara($cebra['id'], 'licitaciones', '5001', 'I MUNICIPALIDAD DE ALFA', 20000000.0);
check($r['base'] === 'comprador' && $r['casos'] === 11 && $r['competidores_tipicos'] === 2 && $r['montos']['mediana'] === round(20000000 * $r['mediana']),
    'con 10 o más casos del mismo comprador, usa ese comprador y lo pasa a pesos');
$r = rangoPrecioPara($cebra['id'], 'licitaciones', '5009', 'HOSPITAL OMEGA', null);
$p = pagina('licitacion.php', $ana['id'], ['get' => ['codigo' => 'L-X1']]);
check($p['status'] === 200 && str_contains($p['cuerpo'], 'Precio para ganar') && str_contains($p['cuerpo'], 'de este comprador'), 'la ficha de la licitación muestra el recuadro');
check($r['base'] === 'rubro' && $r['casos'] === 12 && $r['montos'] === null && $r['competidores_tipicos'] === null, 'si no, el tipo de comprador o el rubro; sin monto, solo porcentajes');

terminar();
