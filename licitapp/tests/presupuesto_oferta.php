<?php
/**
 * Validación económica del presupuesto XLSX de la carpeta de oferta (journey del oferente, incremento 4).
 *
 * Fixtures REALES: los presupuestos de Los Boldos (B) y Los Aromos (A) del dataset Hack2026 CChC. Se tratan como datos
 * NO confiables: la ruta se pasa por variable de entorno (PRESUPUESTO_DATASET_DIR), se COPIAN a una carpeta temporal y
 * solo se leen las copias; al final se verifica con SHA-256 que los originales no cambiaron. Las mutaciones (errores
 * inyectados) se hacen sobre copias. Las aserciones NO dependen de cifras ni nombres de partidas fijos salvo para
 * comprobar que el hallazgo real del estudio (partida 2.4 de B) sale solo y que A no lo tiene.
 *
 * Cubre: lector (fórmulas, caché, compartidas, códigos como cadena), reglas P1–P5 con cita, decimales exactos, dato
 * faltante = null, generalización a un libro sintético con otra estructura, persistencia append-only (045), checklist,
 * viabilidad (eje económico), auditoría, API (permisos y aislamiento) y panel.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/presupuesto_oferta.php';
require_once __DIR__ . '/../config/viabilidad.php';
require_once __DIR__ . '/../config/auditoria_inadmisibilidad.php';
require_once __DIR__ . '/../config/inteligencia.php';

limpiarBase();
$db = getDB();

function api(string $ruta, ?string $key, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_endpoint.php') . ' ' . escapeshellarg($ruta) . ' '
        . escapeshellarg(json_encode(['key' => $key] + $opciones)));
    return json_decode((string) $salida, true) ?: ['ok' => false, 'error' => ['mensaje' => (string) $salida]];
}
function pagina(string $script, int $usuario, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_panel.php') . ' ' . escapeshellarg($script) . ' '
        . escapeshellarg(json_encode(['usuario' => $usuario] + $opciones)));
    return json_decode((string) $salida, true) ?: ['status' => 0, 'cuerpo' => (string) $salida, 'flashes' => []];
}

/** Hallazgos de una clave. */
function hallazgos(array $v, string $clave): array
{
    return array_values(array_filter($v['hallazgos'], static fn (array $h): bool => $h['clave'] === $clave));
}
/** Códigos de partida citados por los hallazgos de una clave. */
function partidasCitadas(array $v, string $clave): array
{
    $r = [];
    foreach (hallazgos($v, $clave) as $h) {
        foreach ($h['citas'] as $c) {
            if (isset($c['partida'])) {
                $r[] = $c['partida'];
            }
        }
    }
    return array_values(array_unique($r));
}

$dir = sys_get_temp_dir() . '/licitapp_presu_' . getmypid();
@mkdir($dir, 0700, true);

/* ------------------------------------------------------------------ 0. decimales exactos */

seccion('Decimales exactos (bcmath sobre el texto de la celda, nunca float)');
check(decPresupuesto('4.2390243902439') === '4.2390243902439' && decPresupuesto('1.5E-3') === '0.0015' && decPresupuesto('-2.5e2') === '-250'
    && decPresupuesto('000.100') === '0.1' && decPresupuesto('abc') === null && decPresupuesto('') === null, 'normaliza números de celda, incluida notación científica');
check(decMul('0.1', '3') === '0.3' && decSuma('0.1', '0.2') === '0.3', '0,1 × 3 = 0,3 y 0,1 + 0,2 = 0,3 exactos (en float darían 0,30000000000000004)');
check(decRedondear('26000.6429394495', 2) === '26000.64' && decRedondear('-1.005', 2) === '-1.01' && decLegible('1066026360.51743', 'CLP') === '1.066.026.361 CLP',
    'redondeo half-up y formato legible solo para mostrar');
check(numeroCelda(null)['estado'] === 'faltante' && numeroCelda(null)['valor'] === null, 'una celda vacía es dato FALTANTE con valor null (no cero)');
check(numeroCelda(['v' => '#DIV/0!', 't' => 'e', 'f' => 'A1/0'])['estado'] === 'error' && numeroCelda(['v' => null, 't' => 'n', 'f' => 'A1*2'])['estado'] === 'sin_calculo',
    'distingue celda con error y fórmula sin valor guardado');
check(trasladarFormula('D8*E8+$F$1', 2, 0) === 'D10*E10+$F$1' && trasladarFormula('SUM(A1:B1)', 0, 1) === 'SUM(B1:C1)' && trasladarFormula('"A1"&A1', 1, 0) === '"A1"&A2',
    'traslada fórmulas compartidas respetando $ y literales de texto');
check(unidadNormal('m³') === 'm3' && unidadNormal('M2') === 'm2' && unidadNormal('Kg.') === 'kg' && unidadNormal('gl') === 'gl' && unidadNormal('xyz') === null,
    'normaliza unidades');
check((unidadEnRotulo('Total por kg (UF)')[0] ?? null) === 'kg' && (unidadEnRotulo('Hormigón H30 en muros [m3]')[0] ?? null) === 'm3'
    && (unidadEnRotulo('Precio UF/m2')[0] ?? null) === 'm2' && monedaEnRotulo('Total por m3 ($)') === 'CLP' && monedaEnRotulo('P.U. (UF)') === 'UF',
    'lee unidad y moneda de los rótulos del libro');

/* ------------------------------------------------------------------ 1. dataset real (copias) */

$dataset = rtrim((string) (getenv('PRESUPUESTO_DATASET_DIR') ?: (getenv('HOME') . '/Downloads/Hack2026_CChC_Documentacion_Tipo')), '/');
$originales = ['B' => glob("$dataset/B_*/01_Presupuesto_*.xlsx")[0] ?? null, 'A' => glob("$dataset/A_*/01_Presupuesto_*.xlsx")[0] ?? null];
$hayDataset = $originales['A'] && $originales['B'] && is_file($originales['A']) && is_file($originales['B']);
check($hayDataset, 'el dataset real está disponible (PRESUPUESTO_DATASET_DIR=' . $dataset . ')');
if (!$hayDataset) {
    terminar();
}
$shaOriginal = array_map(static fn (string $r): string => hash_file('sha256', $r), $originales);
$B = "$dir/presupuesto_B.xlsx";
$A = "$dir/presupuesto_A.xlsx";
copy($originales['B'], $B);
copy($originales['A'], $A);

seccion('Dataset real B (Los Boldos): el hallazgo del estudio sale solo');
$vB = validarPresupuestoXlsx($B, ['monto_oferta' => null, 'moneda_oferta' => 'CLP']);
check($vB['estado'] === 'incoherente' && $vB['moneda'] === 'UF' && $vB['hoja'] !== null, 'lee el itemizado, su moneda (UF, del encabezado) y queda incoherente');
$uB = hallazgos($vB, 'unidad_incoherente');
check(count($uB) === 1 && partidasCitadas($vB, 'unidad_incoherente') === ['2.4'] && $uB[0]['severidad'] === 'bloquea' && $uB[0]['regla'] === 'P2',
    'detecta UNA incoherencia de unidad, en la partida 2.4, con severidad bloquea (regla P2)');
$citaRef = $uB[0]['citas'][2] ?? [];
check($uB[0]['datos']['unidad_partida'] === 'm3' && $uB[0]['datos']['unidad_precio'] === 'kg' && isset($citaRef['hoja'], $citaRef['celda'], $citaRef['rotulo'])
    && str_contains(normalPresupuesto($citaRef['rotulo']), 'por kg'), 'cita la celda de la partida, la fórmula del P.U. y la celda del APU con su rótulo «por kg»');
check(str_starts_with($uB[0]['citas'][1]['formula'] ?? '', '=') && ($uB[0]['citas'][1]['partida'] ?? null) === '2.4' && preg_match('/^E\d+$/', $uB[0]['citas'][1]['celda'] ?? ''),
    'la cita del P.U. trae hoja, celda, partida y fórmula original');
check(hallazgos($vB, 'aritmetica_partida') === [] && hallazgos($vB, 'suma_capitulo') === [] && hallazgos($vB, 'suma_costo_directo') === []
    && hallazgos($vB, 'aritmetica_iva') === [] && hallazgos($vB, 'aritmetica_total') === [], 'la aritmética del libro real cuadra (partidas, capítulos, pie)');
$cods = array_column($vB['partidas'], 'codigo');
check(in_array('3.10', $cods, true) && in_array('3.1', $cods, true) && count($cods) === count(array_unique($cods)), 'conserva el código como cadena: 3.10 y 3.1 son partidas distintas');
check($vB['resumen']['partidas'] > 20 && $vB['resumen']['capitulos'] > 3 && $vB['resumen']['con_iva'] !== null && $vB['valor_uf'] !== null,
    'lee partidas, capítulos, el total con IVA y el valor UF que declara el libro');
check(is_string($vB['resumen']['con_iva']) && decIgual(decSuma($vB['totales']['total_neto']['valor'], $vB['totales']['iva']['valor']), $vB['resumen']['con_iva'], '0.005'),
    'los totales son decimales exactos (texto) y neto + IVA = total');
check($vB['contraste']['estado'] === 'sin_monto' && $vB['contraste']['monto_oferta'] === null && count(hallazgos($vB, 'monto_oferta_faltante')) === 1,
    'sin monto a ofertar: contraste "sin monto", monto null (no cero) y hallazgo de dato faltante');

seccion('Dataset real A (Los Aromos): generaliza sin falsos positivos');
$vA = validarPresupuestoXlsx($A, ['monto_oferta' => null, 'moneda_oferta' => 'CLP']);
check($vA['moneda'] === 'UF' && $vA['resumen']['partidas'] > $vB['resumen']['partidas'] && hallazgos($vA, 'unidad_incoherente') === [],
    'lee el otro proyecto (más partidas) y NO reporta incoherencias de unidad');
check(!array_filter($vA['hallazgos'], static fn (array $h): bool => $h['severidad'] === 'bloquea') && $vA['estado'] === 'revisar',
    'A no tiene hallazgos que bloqueen (solo el monto a ofertar faltante por revisar)');
check(in_array('3.10', array_column($vA['partidas'], 'codigo'), true), 'también conserva 3.10 en A');

seccion('Contraste con el monto a ofertar (P5)');
$conIvaClp = $vB['totales_alternos']['CLP']['total']['valor'] ?? null;
$netoClp = $vB['totales_alternos']['CLP']['total_neto']['valor'] ?? null;
check($conIvaClp !== null && $netoClp !== null, 'el libro trae los totales en $ en su propia columna');
$c1 = validarPresupuestoXlsx($B, ['monto_oferta' => decRedondear($conIvaClp, 0), 'moneda_oferta' => 'CLP']);
check($c1['contraste']['estado'] === 'coincide' && $c1['contraste']['compara_con'] === 'con_iva' && $c1['contraste']['fuente']['tipo'] === 'columna_del_libro',
    'un monto igual al total con IVA en $ coincide (usa la columna $ del libro, sin convertir)');
$c2 = validarPresupuestoXlsx($B, ['monto_oferta' => decRedondear($netoClp, 0), 'moneda_oferta' => 'CLP']);
check($c2['contraste']['estado'] === 'coincide' && $c2['contraste']['compara_con'] === 'neto', 'un monto igual al neto también coincide (declara contra cuál)');
$c3 = validarPresupuestoXlsx($B, ['monto_oferta' => decSuma(decRedondear($conIvaClp, 0), '50000'), 'moneda_oferta' => 'CLP']);
check($c3['contraste']['estado'] === 'redondeo' && hallazgos($c3, 'monto_redondeo')[0]['severidad'] === 'revisar', 'una diferencia mínima es redondeo (revisar)');
$c4 = validarPresupuestoXlsx($B, ['monto_oferta' => '22500000', 'moneda_oferta' => 'CLP', 'monto_estimado' => '23000000']);
$h4 = hallazgos($c4, 'monto_no_coincide')[0] ?? null;
check($c4['contraste']['estado'] === 'no_coincide' && $h4 && $h4['severidad'] === 'bloquea' && ($h4['citas'][0]['celda'] ?? null) === 'monto_oferta',
    'un monto distinto no coincide (bloquea) y cita el monto de la carpeta y las celdas del libro');
check(count(hallazgos($c4, 'supera_estimado')) === 1, 'y avisa si el presupuesto supera el monto estimado de la licitación');
$c5 = validarPresupuestoXlsx($B, ['monto_oferta' => '1000', 'moneda_oferta' => 'USD']);
check($c5['contraste']['estado'] === 'no_contrastable' && $c5['contraste']['neto'] === null && count(hallazgos($c5, 'no_contrastable')) === 1,
    'en otra moneda sin conversión declarada: no contrastable, sin inventar un tipo de cambio');

/* ------------------------------------------------------------------ 2. errores inyectados en una copia */

/** Reemplaza en una copia del XLSX el contenido de la hoja $hoja (por nombre) aplicando $cambios: [patrón => reemplazo]. */
function mutarHoja(string $origen, string $destino, string $hoja, array $cambios): void
{
    copy($origen, $destino);
    $zip = new ZipArchive();
    $zip->open($destino);
    $wb = $zip->getFromName('xl/workbook.xml');
    $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
    preg_match('~<sheet\b[^>]*name="' . preg_quote(htmlspecialchars($hoja, ENT_XML1 | ENT_NOQUOTES), '~') . '"[^>]*r:id="([^"]+)"~', $wb, $m);
    preg_match('~Id="' . $m[1] . '"[^>]*Target="([^"]+)"|Target="([^"]+)"[^>]*Id="' . $m[1] . '"~', $rels, $t);
    $parte = 'xl/' . ltrim(preg_replace('~^/?xl/~', '', ($t[1] ?? '') ?: $t[2]), '/');
    $xml = $zip->getFromName($parte);
    foreach ($cambios as $patron => $reemplazo) {
        $nuevo = preg_replace_callback($patron, static fn (): string => $reemplazo, $xml, 1, $n); // reemplazo literal (sin $1)
        if ($n !== 1) {
            throw new RuntimeException("La mutación no aplicó: $patron");
        }
        $xml = $nuevo;
    }
    $zip->addFromString($parte, $xml);
    $zip->close();
}

/** Fila de la hoja Presupuesto de B donde está una partida (por código), leída del propio libro (no fija). */
$filaDe = static function (array $v, string $codigo): int {
    foreach ($v['partidas'] as $p) {
        if ($p['codigo'] === $codigo) {
            return $p['fila'];
        }
    }
    throw new RuntimeException("No está la partida $codigo");
};
// Partidas a dañar, elegidas del libro leído: las 8 primeras con P.U. escrito a mano y una con P.U. desde APU.
$manuales = array_values(array_filter($vB['partidas'], static fn (array $p): bool => $p['pu_origen'] === 'escrito'));
$conApu = array_values(array_filter($vB['partidas'], static fn (array $p): bool => str_contains((string) $p['pu_origen'], '!') && $p['codigo'] !== '2.4'));
[$pAr, $pPu, $pErr, $pRef, $pSin, $pInd] = array_slice($manuales, 0, 6);
$pMon = $conApu[0];
$hojaP = $vB['hoja'];
$celda = static fn (string $col, int $fila): string => '~<c r="' . $col . $fila . '"[^>]*?(?:/>|>.*?</c>)~s';
$Bmal = "$dir/presupuesto_B_errores.xlsx";
$refApuMon = $vB['partidas'][array_search($pMon['codigo'], array_column($vB['partidas'], 'codigo'), true)]['pu_origen'];
[$hojaApu, $celdaApu] = explode('!', $refApuMon);
// La celda en $ del mismo bloque APU: la fila anterior a la de "(UF)" (en el libro, "Total por … ($)").
$celdaApuClp = preg_replace_callback('/\d+$/', static fn (array $m): string => (string) ((int) $m[0] - 1), $celdaApu);
mutarHoja($B, $Bmal, $hojaP, [
    $celda('F', $pAr['fila']) => '<c r="F' . $pAr['fila'] . '"><f>D' . $pAr['fila'] . '*E' . $pAr['fila'] . '</f><v>99999.5</v></c>',          // total que no cuadra
    $celda('E', $pPu['fila']) => '',                                                                                                         // P.U. en blanco
    $celda('F', $pErr['fila']) => '<c r="F' . $pErr['fila'] . '" t="e"><f>D' . $pErr['fila'] . '*#REF!</f><v>#REF!</v></c>',               // error
    $celda('E', $pRef['fila']) => '<c r="E' . $pRef['fila'] . '"><f>Hoja_Borrada!F15</f><v>1</v></c>',                                     // hoja que no existe
    $celda('F', $pSin['fila']) => '<c r="F' . $pSin['fila'] . '"><f>D' . $pSin['fila'] . '*E' . $pSin['fila'] . '</f></c>',                // sin valor en caché
    $celda('E', $pInd['fila']) => '<c r="E' . $pInd['fila'] . '"><f>INDIRECT("APU!F25")</f><v>0.04</v></c>',                                // no rastreable
    $celda('E', $pMon['fila']) => '<c r="E' . $pMon['fila'] . '"><f>' . $hojaApu . '!$' . preg_replace('/(\d+)/', '\$$1', $celdaApuClp) . '</f><v>' . $pMon['pu'] . '</v></c>', // precio en $
]);
$vM = validarPresupuestoXlsx($Bmal, ['monto_oferta' => null, 'moneda_oferta' => 'CLP']);
seccion('Errores inyectados en una copia de B (cada uno con su cita)');
check(in_array($pAr['codigo'], partidasCitadas($vM, 'aritmetica_partida'), true) && hallazgos($vM, 'aritmetica_partida')[0]['severidad'] === 'bloquea',
    "cantidad × P.U. ≠ total en la partida {$pAr['codigo']} (P1, bloquea)");
$cAr = array_values(array_filter(hallazgos($vM, 'aritmetica_partida')[0]['citas'], static fn (array $c): bool => ($c['partida'] ?? null) === $pAr['codigo']))[0] ?? [];
check(($cAr['declarado'] ?? null) === '99999.5' && isset($cAr['calculado'], $cAr['diferencia']), 'la cita trae lo calculado, lo declarado y la diferencia exacta');
check(count(hallazgos($vM, 'suma_capitulo')) >= 1 && count(hallazgos($vM, 'suma_costo_directo')) === 1, 'el total de capítulo y el costo directo ya no cuadran con sus partidas');
check(partidasCitadas($vM, 'precio_faltante') === [$pPu['codigo']], "precio faltante en la partida {$pPu['codigo']} (null, no cero)");
$pPuLeida = array_values(array_filter($vM['partidas'], static fn (array $p): bool => $p['codigo'] === $pPu['codigo']))[0];
check($pPuLeida['pu'] === null && $pPuLeida['estado_datos']['pu'] === 'faltante', 'la partida conserva P.U. null con estado "faltante"');
check(in_array($pErr['codigo'], partidasCitadas($vM, 'celda_error'), true) && str_contains(hallazgos($vM, 'celda_error')[0]['texto'], '#REF!'), "celda con error #REF! en {$pErr['codigo']}");
$noRes = partidasCitadas($vM, 'referencia_no_resuelta');
check(in_array($pRef['codigo'], $noRes, true) && in_array($pErr['codigo'], $noRes, true), 'referencias no resueltas: hoja inexistente y #REF! en la fórmula');
check(partidasCitadas($vM, 'formula_sin_valor') === [$pSin['codigo']], "fórmula sin valor guardado en {$pSin['codigo']} (no recalculamos)");
check(partidasCitadas($vM, 'formula_no_soportada') === [$pInd['codigo']] && hallazgos($vM, 'formula_no_soportada')[0]['severidad'] === 'revisar', 'INDIRECT: fórmula no rastreable (revisar)');
$mm = hallazgos($vM, 'moneda_mezclada');
check(count($mm) === 1 && partidasCitadas($vM, 'moneda_mezclada') === [$pMon['codigo']] && $mm[0]['datos']['moneda_columna'] === 'UF' && $mm[0]['datos']['moneda_precio'] === 'CLP',
    "moneda mezclada: la partida {$pMon['codigo']} (columna en UF) toma un precio rotulado en \$ (P3)");
check(count(hallazgos($vM, 'unidad_incoherente')) === 1, 'el hallazgo de unidad 2.4 sigue ahí');

seccion('Código guardado como número (3.10 → 3.1)');
$Bnum = "$dir/presupuesto_B_codnum.xlsx";
$f310 = $filaDe($vB, '3.10');
mutarHoja($B, $Bnum, $hojaP, [$celda('A', $f310) => '<c r="A' . $f310 . '"><v>3.1</v></c>']);
$vN = validarPresupuestoXlsx($Bnum, []);
$dup = hallazgos($vN, 'codigo_duplicado');
check(count($dup) === 1 && str_contains($dup[0]['texto'], '3.1') && str_contains($dup[0]['texto'], 'como número'), 'detecta el choque 3.1/3.10 y explica que el código se guardó como número');

seccion('Archivos que no son presupuesto');
$gantt = glob("$dataset/B_*/02_Carta_Gantt_*.xlsx")[0] ?? null;
if ($gantt) {
    copy($gantt, "$dir/gantt.xlsx");
    $vG = validarPresupuestoXlsx("$dir/gantt.xlsx", []);
    check($vG['estado'] === 'no_legible' && hallazgos($vG, 'sin_itemizado') !== [], 'una carta Gantt no se confunde con un presupuesto (no legible: sin itemizado)');
}
file_put_contents("$dir/roto.xlsx", 'PK no es un zip');
check(validarPresupuestoXlsx("$dir/roto.xlsx", [])['estado'] === 'no_legible', 'un archivo dañado queda "no legible" con el motivo, sin romper');

/* ------------------------------------------------------------------ 3. libro sintético con otra estructura */

/** XLSX con varias hojas: [nombre => [[celda => valor|['f' => fórmula, 'v' => valor]|['e' => '#REF!']], ...]]. */
function xlsxLibro(string $ruta, array $hojas, array $extraPartes = []): string
{
    $zip = new ZipArchive();
    $zip->open($ruta, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $over = '';
    $sheets = '';
    $rels = '';
    $i = 0;
    foreach ($hojas as $nombre => $celdas) {
        $i++;
        $over .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $sheets .= '<sheet name="' . htmlspecialchars($nombre, ENT_XML1) . '" sheetId="' . $i . '" r:id="rId' . $i . '"/>';
        $rels .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
        $porFila = [];
        foreach ($celdas as $ref => $v) {
            preg_match('/^([A-Z]+)(\d+)$/', $ref, $m);
            $porFila[(int) $m[2]][$ref] = $v;
        }
        ksort($porFila);
        $xml = '';
        foreach ($porFila as $f => $cs) {
            $xml .= '<row r="' . $f . '">';
            foreach ($cs as $ref => $v) {
                if (is_array($v) && isset($v['e'])) {
                    $xml .= '<c r="' . $ref . '" t="e"><v>' . $v['e'] . '</v></c>';
                } elseif (is_array($v)) {
                    $xml .= '<c r="' . $ref . '"' . (isset($v['t']) ? ' t="' . $v['t'] . '"' : '') . '>' . (isset($v['f']) ? '<f' . ($v['fattr'] ?? '') . '>' . htmlspecialchars($v['f'], ENT_XML1) . '</f>' : ($v['fvacia'] ?? ''))
                        . (array_key_exists('v', $v) && $v['v'] !== null ? '<v>' . $v['v'] . '</v>' : '') . '</c>';
                } elseif (is_int($v) || is_float($v) || (is_string($v) && preg_match('/^-?\d+(\.\d+)?$/', $v) && !str_starts_with($v, '@'))) {
                    $xml .= '<c r="' . $ref . '"><v>' . $v . '</v></c>';
                } else {
                    $xml .= '<c r="' . $ref . '" t="inlineStr"><is><t>' . htmlspecialchars(ltrim((string) $v, '@'), ENT_XML1) . '</t></is></c>';
                }
            }
            $xml .= '</row>';
        }
        $zip->addFromString("xl/worksheets/sheet$i.xml", '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $xml . '</sheetData></worksheet>');
    }
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' . $over . '</Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $sheets . '</sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>');
    foreach ($extraPartes as $n => $c) {
        $zip->addFromString($n, $c);
    }
    $zip->close();
    return $ruta;
}

seccion('Libro sintético con otra estructura (en pesos, otras hojas y rótulos)');
// Itemizado en $ con encabezados distintos, partidas "01.02" y fórmulas compartidas; análisis de precios en otra hoja.
$sint = xlsxLibro("$dir/sintetico.xlsx", [
    'Itemizado oferta' => [
        'A1' => 'Oferta económica — valores en pesos', 'A3' => 'Código', 'B3' => 'Designación', 'C3' => 'Un.', 'D3' => 'Cant.', 'E3' => 'Precio unitario ($)', 'F3' => 'Subtotal ($)',
        'A4' => '@01', 'B4' => 'OBRAS PREVIAS', 'F4' => ['f' => 'SUM(F5:F6)', 'v' => '1450000'],
        'A5' => '@01.01', 'B5' => 'Trazado', 'C5' => 'gl', 'D5' => 1, 'E5' => 250000, 'F5' => ['f' => 'D5*E5', 'fattr' => ' t="shared" ref="F5:F9" si="0"', 'v' => '250000'],
        'A6' => '@01.02', 'B6' => 'Cierre de faena', 'C6' => 'ml', 'D6' => 100, 'E6' => ['f' => "'Análisis de precios'!D5", 'v' => '12000'], 'F6' => ['fvacia' => '<f t="shared" si="0"/>', 'v' => '1200000'],
        'A7' => '@02', 'B7' => 'PAVIMENTOS',
        'A8' => '@02.01', 'B8' => 'Baldosa microvibrada', 'C8' => 'm2', 'D8' => 40, 'E8' => ['f' => "'Análisis de precios'!D5", 'v' => '12000'], 'F8' => ['fvacia' => '<f t="shared" si="0"/>', 'v' => '480000'],
        'A9' => '@02.02', 'B9' => 'Solerillas', 'C9' => 'ml', 'D9' => '30.5', 'E9' => 8000, 'F9' => ['fvacia' => '<f t="shared" si="0"/>', 'v' => '244000'],
        'B11' => 'Subtotal costo directo', 'F11' => ['f' => 'SUM(F5:F9)', 'v' => '2174000'],
        'B12' => 'IVA', 'E12' => '0.19', 'F12' => ['f' => 'F11*E12', 'v' => '413060'],
        'B13' => 'Total general', 'F13' => ['f' => 'F11+F12', 'v' => '2587060'],
    ],
    'Análisis de precios' => [
        'A2' => 'Cierre provisorio [ml]', 'A3' => 'Insumo', 'B3' => 'Cant', 'C3' => 'Precio', 'A5' => 'Costo por ml ($)', 'D5' => ['f' => 'SUM(D3:D4)', 'v' => '12000'],
    ],
]);
$vS = validarPresupuestoXlsx($sint, ['monto_oferta' => '2587060', 'moneda_oferta' => 'CLP']);
check($vS['hoja'] === 'Itemizado oferta' && $vS['moneda'] === 'CLP' && $vS['resumen']['partidas'] === 4 && $vS['resumen']['capitulos'] === 2,
    'encuentra el itemizado por sus encabezados (otra hoja, otros rótulos, en $) y separa capítulos de partidas');
check(array_column($vS['partidas'], 'codigo') === ['01.01', '01.02', '02.01', '02.02'], 'códigos "01.02" se conservan como cadena, con su cero inicial');
check(partidasCitadas($vS, 'unidad_incoherente') === ['02.01'] && hallazgos($vS, 'unidad_incoherente')[0]['datos']['unidad_precio'] === 'ml',
    'unidad: la partida en m2 que toma el costo "por ml" del análisis sale sola; la partida en ml que usa el mismo precio, no');
check(hallazgos($vS, 'suma_capitulo') === [] && $vS['capitulos'][0]['suma_partidas'] === '1450000' && $vS['capitulos'][1]['total'] === null,
    'el capítulo 01 cuadra con sus partidas y el 02, sin total escrito, queda null (no se inventa)');
check(hallazgos($vS, 'aritmetica_partida') === [], 'las fórmulas compartidas (sin texto en las celdas hijas) se trasladan y la aritmética cuadra');
check($vS['contraste']['estado'] === 'coincide' && $vS['contraste']['fuente']['tipo'] === 'misma_moneda', 'el total general en $ coincide con el monto a ofertar');
$sintUf = xlsxLibro("$dir/sintetico_uf.xlsx", [
    'Presupuesto' => ['A2' => 'Ítem', 'B2' => 'Descripción', 'C2' => 'Unidad', 'D2' => 'Cantidad', 'E2' => 'P.U. (UF)', 'F2' => 'Total (UF)',
        'A3' => '@1.1', 'B3' => 'Partida única', 'C3' => 'un', 'D3' => 10, 'E3' => '2.5', 'F3' => ['f' => 'D3*E3', 'v' => '25'],
        'B5' => 'Total neto', 'F5' => ['f' => 'F3', 'v' => '25']],
    'Datos' => ['A1' => 'Valor UF', 'B1' => '40000'],
]);
$vU = validarPresupuestoXlsx($sintUf, ['monto_oferta' => '1000000', 'moneda_oferta' => 'CLP']);
check($vU['contraste']['estado'] === 'coincide' && $vU['contraste']['fuente']['tipo'] === 'conversion_uf_del_libro' && $vU['contraste']['neto'] === '1000000'
    && ($vU['contraste']['fuente']['citas'][0]['celda'] ?? null) === 'B1', 'sin columna en $: convierte con la UF que DECLARA el libro y la cita (25 UF × 40.000 = $1.000.000)');
$vU2 = validarPresupuestoXlsx(xlsxLibro("$dir/sin_uf.xlsx", ['P' => ['A1' => 'Item', 'B1' => 'Descripcion', 'C1' => 'Unidad', 'D1' => 'Cantidad', 'E1' => 'PU (UF)', 'F1' => 'Total (UF)',
    'A2' => '@1', 'B2' => 'x', 'C2' => 'gl', 'D2' => 1, 'E2' => 5, 'F2' => ['f' => 'D2*E2', 'v' => '5']]]), ['monto_oferta' => '200000', 'moneda_oferta' => 'CLP']);
check($vU2['contraste']['estado'] === 'no_contrastable' && $vU2['contraste']['neto'] === null, 'sin valor UF en el libro: no contrastable (no se asume una UF)');
$vX = validarPresupuestoXlsx(xlsxLibro("$dir/sin_moneda.xlsx", ['P' => ['A1' => 'Item', 'B1' => 'Descripcion', 'C1' => 'Unidad', 'D1' => 'Cantidad', 'E1' => 'PU', 'F1' => 'Total',
    'A2' => '@1', 'B2' => 'x', 'C2' => 'gl', 'D2' => 1, 'E2' => ['v' => null], 'F2' => ['f' => 'D2*E2', 'v' => '0']]]), ['monto_oferta' => '5', 'moneda_oferta' => 'CLP']);
check(count(hallazgos($vX, 'moneda_no_declarada')) === 1 && count(hallazgos($vX, 'precio_faltante')) === 1 && $vX['moneda'] === null,
    'sin moneda declarada ni precio: lo dice (moneda null, precio faltante), no asume pesos ni cero');
$ext = xlsxLibro("$dir/externo.xlsx", ['P' => ['A1' => 'Item', 'B1' => 'Descripcion', 'C1' => 'Unidad', 'D1' => 'Cantidad', 'E1' => 'PU ($)', 'F1' => 'Total ($)',
    'A2' => '@1', 'B2' => 'x', 'C2' => 'gl', 'D2' => 1, 'E2' => ['f' => '[1]Precios!B2', 'v' => '100'], 'F2' => ['f' => 'D2*E2', 'v' => '100']]]);
check(count(hallazgos(validarPresupuestoXlsx($ext, []), 'vinculo_externo')) === 1, 'un precio que viene de otro archivo ([1]Hoja!B2) se marca como vínculo externo');

/* ------------------------------------------------------------------ 4. flujo en la carpeta (044 + 045) */

seccion('Carpeta de oferta: subida por el flujo documental, historial append-only, checklist');
check(validacionPresupuestoDisponible(true), 'la migración 045 está aplicada en la base de tests');
$cebra = crearCuentaConPerfil('Constructora Uno', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@uno.test', 'Ana Pérez', 'admin');
$otra = crearCuentaConPerfil('Otra', perfilCebra());
$zoe = crearUsuario($otra['id'], 'zoe@otra.test', 'Zoe', 'admin');
$autor = ['usuario_id' => $ana['id'], 'api_key_id' => null, 'origen' => 'panel'];
$db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, organismo_codigo, organismo_nombre, region, moneda, monto_estimado,
        fecha_publicacion, fecha_cierre, huella, fuente_ultima, ingested_at)
    VALUES ('9991-12-LE26', 'Construcción de empalmes', 5, 'Publicada', '5001', 'I MUNICIPALIDAD DE PENCO', 'Región del Biobío', 'CLP', 23000000, NOW() - INTERVAL 3 DAY, ?, 'h1', 'api', NOW())")
    ->execute([date('Y-m-d 15:00:00', strtotime('+10 days'))]);
$l = licitacionDeOferta($cebra['id'], '9991-12-LE26');
$lid = $l['id'];
$eco = guardarItemOferta($cebra['id'], $lid, ['clase' => 'requisito', 'titulo' => 'Anexo económico: presupuesto detallado con precios unitarios', 'tipo' => 'economico', 'excluyente' => false], $autor);
$v0 = diagnosticarViabilidad($cebra['id'], '9991-12-LE26');
check(!in_array('presupuesto_estado', array_column($v0['ejes']['economica']['senales'], 'clave'), true), 'sin presupuesto, el eje económico queda como antes');

$r = subirDocumentoOferta($cebra['id'], $l, $B, 'Presupuesto Los Boldos.xlsx', ['item_id' => (string) $eco['id'], 'tipo' => 'anexo'], $autor, false);
check($r['presupuesto'] !== null && $r['presupuesto']['estado'] === 'incoherente' && $r['presupuesto']['guardada'], 'al subir el XLSX se revisa como presupuesto y se guarda el resultado');
check(!$r['requisito_marcado'] && $r['requisito']['estado'] === 'pendiente' && $r['requisito']['documento_id'] === $r['documento']['id'],
    'el anexo económico queda asociado pero NO se marca listo: su presupuesto es incoherente');
$fila = $db->query('SELECT * FROM presupuesto_validaciones ORDER BY id DESC LIMIT 1')->fetch();
check($fila && (int) $fila['account_id'] === $cebra['id'] && $fila['estado'] === 'incoherente' && $fila['regla_version'] === PRESUPUESTO_REGLA_VERSION
    && $fila['moneda'] === 'UF' && $fila['monto_oferta'] === null && $fila['contraste'] === 'sin_monto' && strlen($fila['huella']) === 64,
    'presupuesto_validaciones guarda estado, moneda, versión, huella y monto NULL (faltante, no cero)');
check(decIgual((string) $fila['total_con_iva'], $vB['resumen']['con_iva'], '0.000001') && (int) $fila['bloquean'] === 1, 'guarda el total exacto (DECIMAL) y cuántos hallazgos bloquean');
$hj = json_decode($fila['hallazgos'], true);
check(in_array('unidad_incoherente', array_column($hj, 'clave'), true) && isset(json_decode($fila['inputs'], true)['documento']['sha256']), 'guarda los hallazgos citados y la foto de insumos (sha256 del archivo)');

presupuestoCarpeta($cebra['id'], $lid, true, $autor);
check((int) valor('SELECT COUNT(*) FROM presupuesto_validaciones WHERE account_id = ?', [$cebra['id']]) === 1, 'revalidar sin cambios no agrega filas (append-only por huella)');
guardarDatosOferta($cebra['id'], $lid, ['monto_oferta' => '22500000'], $autor);
$pc = presupuestoCarpeta($cebra['id'], $lid, true, $autor);
check((int) valor('SELECT COUNT(*) FROM presupuesto_validaciones WHERE account_id = ?', [$cebra['id']]) === 2 && $pc['validacion']['contraste']['estado'] === 'no_coincide',
    'cambiar el monto a ofertar cambia el resultado: se agrega una fila nueva y se conserva la anterior');
check(count(historialValidacionesPresupuesto($cebra['id'], $r['documento']['id'])) === 2, 'el historial del documento muestra ambas revisiones');

seccion('Viabilidad (eje económico) y auditoría');
$vi = diagnosticarViabilidad($cebra['id'], '9991-12-LE26');
$sen = array_column($vi['ejes']['economica']['senales'], 'valor', 'clave');
check($vi['ejes']['economica']['estado'] === 'rojo' && $vi['go'] === 'no_go' && ($sen['presupuesto_estado'] ?? null) === 'incoherente' && ($sen['presupuesto_contraste'] ?? null) === 'no_coincide',
    'el presupuesto incoherente deja el eje económico en rojo (No-Go) y lo cita en sus señales');
check(str_contains($vi['ejes']['economica']['motivo'], 'Presupuesto «Presupuesto Los Boldos.xlsx»') && $vi['regla_version'] === 'v3' && $vi['inputs']['presupuesto']['estado'] === 'incoherente',
    'el motivo nombra el archivo y la viabilidad v3 guarda el presupuesto en sus insumos');
$au = auditarInadmisibilidad($cebra['id'], '9991-12-LE26');
$cl = array_column($au['causales'], 'severidad', 'clave');
check(($cl['presupuesto_monto_no_coincide'] ?? null) === 'bloquea' && ($cl['presupuesto_incoherente'] ?? null) === 'revisar' && $au['regla_version'] === 'v3',
    'auditoría v3: el monto que no cuadra bloquea y las incoherencias del presupuesto quedan por revisar');
// Corrige el monto (total con IVA en $) y sube la versión corregida de Los Aromos como presupuesto vigente.
guardarDatosOferta($cebra['id'], $lid, ['monto_oferta' => decRedondear($vA['totales_alternos']['CLP']['total']['valor'], 0)], $autor);
$rA = subirDocumentoOferta($cebra['id'], $l, $A, 'Presupuesto v2.xlsx', ['item_id' => (string) $eco['id'], 'tipo' => 'anexo'], $autor, false);
$pc2 = presupuestoCarpeta($cebra['id'], $lid);
check($pc2['documento']['id'] === $rA['documento']['id'] && $pc2['validacion']['contraste']['estado'] === 'coincide' && count($pc2['otros']) === 1,
    'el presupuesto vigente es el último asociado al anexo económico; el anterior queda en "otros"');
$vi2 = diagnosticarViabilidad($cebra['id'], '9991-12-LE26');
check(in_array($vi2['ejes']['economica']['estado'], ['verde', 'amarillo'], true) && ($vi2['inputs']['presupuesto']['contraste'] ?? null) === 'coincide',
    'con el presupuesto coherente y el monto cuadrado, el eje económico deja de estar en rojo por el presupuesto');
if (is_file("$dir/gantt.xlsx")) {
    subirDocumentoOferta($cebra['id'], $l, "$dir/gantt.xlsx", 'Carta Gantt.xlsx', ['tipo' => 'anexo'], $autor, false);
}
check(presupuestoCarpeta($cebra['id'], $lid)['documento']['id'] === $rA['documento']['id'], 'una carta Gantt subida después no desplaza al presupuesto');

seccion('API para el agente (presupuesto_oferta.php): permisos y aislamiento');
$keyLeer = emitirApiKey($cebra['id'], 'agente', ['cuentas:leer'], $ana['id']);
guardarDatosOferta($cebra['id'], $lid, ['monto_oferta' => '22500000'], $autor);
$rB = subirDocumentoOferta($cebra['id'], $l, $B, 'Presupuesto final.xlsx', ['item_id' => (string) $eco['id'], 'tipo' => 'anexo'], $autor, false);
$resp = api('presupuesto_oferta.php', $keyLeer, ['get' => ['codigo' => '9991-12-LE26']]);
$d = $resp['data'] ?? [];
check(($resp['ok'] ?? false) && $d['estado'] === 'incoherente' && $d['presupuesto']['nombre'] === 'Presupuesto final.xlsx' && $d['contraste']['estado'] === 'no_coincide',
    'la API devuelve el estado, el archivo vigente y el contraste');
$textoBloq = implode(' ', array_column($d['bloquean'] ?? [], 'texto'));
$citasApi = implode(' ', array_merge(...array_column($d['bloquean'] ?? [['citas' => []]], 'citas')));
check(str_contains($textoBloq, 'Partida 2.4') && preg_match('/!E\d+ \(partida 2\.4\) =/', $citasApi) && is_string($d['totales']['con_iva']),
    'cada hallazgo trae su cita legible (hoja!celda, partida, fórmula) y los montos van como texto exacto');
check(!isset($d['partidas']) && strlen(json_encode($d)) < 20000, 'no vuelca todas las partidas ni el archivo');
check((api('presupuesto_oferta.php', emitirApiKey($cebra['id'], 'sin', ['oportunidades:leer']), ['get' => ['codigo' => '9991-12-LE26']])['ok'] ?? true) === false,
    'sin cuentas:leer, la API rechaza');
$dOtra = api('presupuesto_oferta.php', emitirApiKey($otra['id'], 'otra', ['cuentas:leer'], $zoe['id']), ['get' => ['codigo' => '9991-12-LE26']])['data'] ?? [];
check(array_key_exists('presupuesto', $dOtra) && $dOtra['presupuesto'] === null, 'otra empresa no ve el presupuesto de la carpeta ajena');
check(presupuestoCarpeta($otra['id'], $lid)['documento'] === null, 'aislamiento también a nivel de servicio');

seccion('Panel: la carpeta muestra la validación del presupuesto');
$p = pagina('oferta.php', $ana['id'], ['get' => ['codigo' => '9991-12-LE26']]);
check($p['status'] === 200 && !preg_match('/(Warning|Notice|Deprecated|Fatal error)\b/', $p['cuerpo']), 'la carpeta de oferta carga sin avisos');
check(str_contains($p['cuerpo'], 'Validación del presupuesto') && str_contains($p['cuerpo'], 'partida 2.4') && str_contains($p['cuerpo'], 'unidad incoherente')
    && str_contains($p['cuerpo'], 'Reglas de presupuesto ' . PRESUPUESTO_REGLA_VERSION), 'muestra estado, hallazgos con cita y la versión de las reglas junto a viabilidad y auditoría');
$pOtra = pagina('oferta.php', $zoe['id'], ['get' => ['codigo' => '9991-12-LE26']]);
check(!str_contains($pOtra['cuerpo'], 'Presupuesto final.xlsx'), 'la carpeta de otra empresa no muestra el presupuesto ajeno');

/* ------------------------------------------------------------------ cierre */

seccion('Datos no confiables: los originales no se tocaron');
check(array_map(static fn (string $r): string => hash_file('sha256', $r), $originales) === $shaOriginal, 'el SHA-256 de los originales del dataset es el mismo del inicio');

array_map('unlink', glob("$dir/*"));
@rmdir($dir);
terminar();
