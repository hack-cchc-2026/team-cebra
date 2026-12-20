<?php
/**
 * Validación económica del PRESUPUESTO de la oferta (journey del oferente, paso 13, incremento 4).
 *
 * El oferente sube su presupuesto / itemizado / APU en XLSX por el MISMO flujo documental de la 044 (seguridad,
 * almacenamiento privado por sha256, asociación al requisito). Este módulo lo LEE como bytes (zip + regex sobre el XML,
 * sin DOM, sin recalcular, sin ejecutar nada) y aplica reglas deterministas versionadas:
 *
 *   P1 aritmética       cantidad × P.U. = total de la partida; suma de partidas = total de capítulo y = costo directo;
 *                       GG, utilidades, neto, IVA y total al pie.
 *   P2 unidad           la unidad de la partida vs. la unidad del precio al que apunta su P.U. (p. ej. un APU "por kg"
 *                       usado en una partida en m3). Se deduce de los RÓTULOS del libro ("Total por kg (UF)", "[kg]",
 *                       "UF/kg"), nunca de nombres de partidas ni cifras fijas.
 *   P3 moneda           columna en UF que toma un precio rotulado en $ (o al revés), moneda no declarada.
 *   P4 datos            precios / cantidades / totales faltantes o no numéricos, celdas con error (#REF!, #DIV/0!…),
 *                       referencias que no resuelven, fórmulas sin valor calculado, vínculos externos y funciones que
 *                       no se pueden rastrear (INDIRECT/OFFSET).
 *   P5 oferta           total del presupuesto vs. el MONTO A OFERTAR declarado en la carpeta (neto o con IVA, en la
 *                       moneda de la licitación; conversión UF→$ solo con el valor UF que declara el propio libro) y
 *                       vs. el monto estimado de la licitación.
 *
 * Reglas de datos: el código de partida se conserva como CADENA ("3.10" ≠ "3.1"); el dinero se maneja como decimal
 * exacto (bcmath sobre el texto de la celda, nunca float); un dato desconocido es null con su estado "faltante", nunca 0.
 * Cada hallazgo trae CITA (hoja, celda, código de partida, fórmula y valor), severidad (ok / revisar / bloquea), la
 * versión de la regla y la foto de insumos. Persistencia append-only en presupuesto_validaciones (migración 045);
 * sin la 045 el cálculo funciona igual (no se guarda historial).
 */

require_once __DIR__ . '/documentos_oferta.php';

/** Versión de las reglas de presupuesto. Súbela si cambia la lógica. */
const PRESUPUESTO_REGLA_VERSION = 'v1';
/** Escala de bcmath para los cálculos intermedios (las celdas traen ~15 cifras significativas). */
const PRESUPUESTO_ESCALA = 12;
/** Topes de lectura (además de los de documentos_seguridad.php). */
const PRESUPUESTO_MAX_HOJAS = 60;
const PRESUPUESTO_MAX_CELDAS = 400000;
const PRESUPUESTO_MAX_CITAS = 12;
/** Diferencia relativa bajo la cual un monto distinto se considera redondeo (revisar) y no incoherencia (bloquea). */
const PRESUPUESTO_TOLERANCIA_REDONDEO = '0.001';

const ESTADOS_PRESUPUESTO = ['coherente' => 'Coherente', 'revisar' => 'Revisar', 'incoherente' => 'Incoherente', 'no_legible' => 'No se pudo leer'];
const CONTRASTES_PRESUPUESTO = ['coincide' => 'Coincide con el monto a ofertar', 'redondeo' => 'Difiere por redondeo', 'no_coincide' => 'No coincide con el monto a ofertar',
    'sin_monto' => 'Falta el monto a ofertar en la carpeta', 'no_contrastable' => 'No se puede contrastar'];
/** Funciones cuyo destino no se puede rastrear sin recalcular. */
const PRESUPUESTO_FUNCIONES_NO_SOPORTADAS = ['INDIRECT', 'OFFSET', 'INDIRECTO', 'DESREF', 'INDIREKT', 'BERSCHIEBUNG'];

/* ================================================================== decimales exactos */

/** Texto numérico de una celda ("4.2390243902439", "1.5E-3", "-0") → decimal normalizado, o null si no es número. */
function decPresupuesto(?string $v): ?string
{
    if ($v === null) {
        return null;
    }
    $v = trim($v);
    if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?(?:[eE]([+-]?\d{1,3}))?$/', $v, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
        return null;
    }
    $signo = $m[1] === '-' ? '-' : '';
    $ent = $m[2] === '' ? '0' : $m[2];
    $frac = $m[3] ?? '';
    $exp = isset($m[4]) && $m[4] !== '' ? (int) $m[4] : 0;
    $digitos = $ent . $frac;
    $punto = strlen($ent) + $exp; // posición del punto decimal dentro de $digitos
    if ($punto <= 0) {
        $digitos = str_repeat('0', 1 - $punto) . $digitos;
        $punto = 1;
    } elseif ($punto > strlen($digitos)) {
        $digitos .= str_repeat('0', $punto - strlen($digitos));
    }
    $e = ltrim(substr($digitos, 0, $punto), '0');
    $f = rtrim(substr($digitos, $punto), '0');
    $r = ($e === '' ? '0' : $e) . ($f !== '' ? ".$f" : '');
    return $r === '0' ? '0' : $signo . $r;
}

/** Quita ceros sobrantes de un resultado de bcmath. */
function decLimpio(string $v): string
{
    if (str_contains($v, '.')) {
        $v = rtrim(rtrim($v, '0'), '.');
    }
    return $v === '-0' || $v === '' ? '0' : $v;
}

function decSuma(string ...$v): string
{
    $s = '0';
    foreach ($v as $x) {
        $s = bcadd($s, $x, PRESUPUESTO_ESCALA);
    }
    return decLimpio($s);
}

function decMul(string $a, string $b): string
{
    return decLimpio(bcmul($a, $b, PRESUPUESTO_ESCALA));
}

function decResta(string $a, string $b): string
{
    return decLimpio(bcsub($a, $b, PRESUPUESTO_ESCALA));
}

function decAbs(string $a): string
{
    return ltrim($a, '-');
}

/** Redondeo half-up a $d decimales (para mostrar y comparar montos). */
function decRedondear(string $v, int $d): string
{
    $ajuste = '0.' . str_repeat('0', $d) . '5';
    $r = str_starts_with($v, '-') ? bcsub($v, $ajuste, $d) : bcadd($v, $ajuste, $d);
    return decLimpio($r);
}

/** |a − b| ≤ tolerancia. */
function decIgual(string $a, string $b, string $tolerancia): bool
{
    return bccomp(decAbs(decResta($a, $b)), $tolerancia, PRESUPUESTO_ESCALA) <= 0;
}

/** Diferencia relativa |a − b| / |b| (b ≠ 0). */
function decRelativa(string $a, string $b): ?string
{
    return bccomp($b, '0', PRESUPUESTO_ESCALA) === 0 ? null : decLimpio(bcdiv(decAbs(decResta($a, $b)), decAbs($b), PRESUPUESTO_ESCALA));
}

/** Monto legible: "1.066.026.360" (CLP) o "26.000,64" (UF). Solo presentación; el dato se guarda exacto. */
function decLegible(?string $v, ?string $moneda): string
{
    if ($v === null) {
        return 's/d';
    }
    $d = $moneda === 'CLP' ? 0 : 2;
    $r = decRedondear($v, $d);
    $neg = str_starts_with($r, '-');
    [$e, $f] = array_pad(explode('.', ltrim($r, '-')), 2, '');
    $e = strrev(implode('.', str_split(strrev($e), 3)));
    return ($neg ? '-' : '') . $e . ($d > 0 ? ',' . str_pad($f, $d, '0') : '') . ($moneda ? " $moneda" : '');
}

/** Tolerancia absoluta de una diferencia aritmética según la moneda (medio peso; media centésima de UF/USD). */
function toleranciaMoneda(?string $moneda): string
{
    return $moneda === 'CLP' ? '0.5' : '0.005';
}

/* ================================================================== lectura del libro (sin recalcular) */

function columnaANumero(string $col): int
{
    $n = 0;
    foreach (str_split(strtoupper($col)) as $c) {
        $n = $n * 26 + (ord($c) - 64);
    }
    return $n;
}

function numeroAColumna(int $n): string
{
    $s = '';
    while ($n > 0) {
        $m = ($n - 1) % 26;
        $s = chr(65 + $m) . $s;
        $n = intdiv($n - 1, 26);
    }
    return $s;
}

function textoXmlPresupuesto(string $s): string
{
    return html_entity_decode($s, ENT_QUOTES | ENT_XML1 | ENT_HTML5, 'UTF-8');
}

/** Minúsculas, sin tildes y con espacios colapsados (conserva paréntesis, $, / y corchetes para rótulos). */
function normalPresupuesto(?string $t): string
{
    $t = strtr(mb_strtolower(trim((string) $t)), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', '³' => '3', '²' => '2', "\u{00A0}" => ' ']);
    return trim(preg_replace('/\s+/u', ' ', $t));
}

/**
 * Traslada una fórmula compartida (Excel guarda la maestra una vez y las demás celdas la heredan corrida): mueve las
 * referencias relativas $dr filas y $dc columnas; las absolutas ($A$1) quedan igual.
 */
function trasladarFormula(string $f, int $dr, int $dc): string
{
    if ($dr === 0 && $dc === 0) {
        return $f;
    }
    // No tocar literales de texto.
    $partes = preg_split('/("(?:[^"]|"")*")/', $f, -1, PREG_SPLIT_DELIM_CAPTURE);
    foreach ($partes as $i => $p) {
        if ($i % 2 === 1) {
            continue;
        }
        $partes[$i] = preg_replace_callback('/(?<![A-Za-z0-9_.])(\$?)([A-Z]{1,3})(\$?)(\d+)(?![A-Za-z0-9_(])/', static function (array $m) use ($dr, $dc): string {
            $col = $m[1] === '$' ? $m[2] : numeroAColumna(max(1, columnaANumero($m[2]) + $dc));
            $fila = $m[3] === '$' ? $m[4] : (string) max(1, (int) $m[4] + $dr);
            return $m[1] . $col . $m[3] . $fila;
        }, $p);
    }
    return implode('', $partes);
}

/**
 * Lee un XLSX: hojas en orden con sus celdas [ref => ['v' => texto|null, 't' => tipo, 'f' => fórmula|null,
 * 'col' => int, 'fila' => int]]. Usa el valor EN CACHÉ que guardó la planilla (no recalcula). También devuelve los
 * vínculos externos y nombres definidos. Lanza RuntimeException si no se puede leer.
 */
function leerLibroXlsx(string $ruta): array
{
    $zip = new ZipArchive();
    if ($zip->open($ruta, ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('No se pudo abrir el XLSX.');
    }
    try {
        $compartidos = [];
        $ss = $zip->getFromName('xl/sharedStrings.xml');
        if ($ss !== false && preg_match_all('~<si>(.*?)</si>~s', $ss, $m)) {
            foreach ($m[1] as $si) {
                $si = preg_replace('~<rPh\b.*?</rPh>~s', '', $si);
                preg_match_all('~<t\b[^>]*>(.*?)</t>~s', $si, $tt);
                $compartidos[] = textoXmlPresupuesto(implode('', $tt[1]));
            }
        }
        $wb = (string) $zip->getFromName('xl/workbook.xml');
        $rels = (string) $zip->getFromName('xl/_rels/workbook.xml.rels');
        preg_match_all('~<sheet\b([^>]*)/?>~', $wb, $sh);
        $hojas = [];
        foreach ($sh[1] as $attrs) {
            if (!preg_match('~\bname="([^"]*)"~', $attrs, $n) || !preg_match('~\br:id="([^"]*)"~', $attrs, $rid)) {
                continue;
            }
            if (preg_match('~<Relationship\b[^>]*Id="' . preg_quote($rid[1], '~') . '"[^>]*Target="([^"]*)"~', $rels, $t)
                || preg_match('~<Relationship\b[^>]*Target="([^"]*)"[^>]*Id="' . preg_quote($rid[1], '~') . '"~', $rels, $t)) {
                $hojas[textoXmlPresupuesto($n[1])] = 'xl/' . ltrim(preg_replace('~^/?xl/~', '', $t[1]), '/');
            }
            if (count($hojas) >= PRESUPUESTO_MAX_HOJAS) {
                break;
            }
        }
        $nombres = [];
        if (preg_match_all('~<definedName\b[^>]*name="([^"]*)"[^>]*>(.*?)</definedName>~s', $wb, $dn, PREG_SET_ORDER)) {
            foreach ($dn as $d) {
                $nombres[textoXmlPresupuesto($d[1])] = textoXmlPresupuesto($d[2]);
            }
        }
        $externos = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (str_starts_with((string) $zip->getNameIndex($i), 'xl/externalLinks/externalLink')) {
                $externos++;
            }
        }
        $libro = ['hojas' => [], 'nombres' => $nombres, 'vinculos_externos' => $externos];
        $totalCeldas = 0;
        foreach ($hojas as $nombre => $parte) {
            $xml = $zip->getFromName($parte);
            if ($xml === false) {
                continue;
            }
            $celdas = [];
            $maestras = []; // si => [formula, fila, col]
            preg_match_all('~<c\b([^>]*?)(?:/>|>(.*?)</c>)~s', $xml, $cs, PREG_SET_ORDER);
            foreach ($cs as $c) {
                if (!preg_match('~\br="([A-Z]{1,3})(\d+)"~', $c[1], $r)) {
                    continue;
                }
                if (++$totalCeldas > PRESUPUESTO_MAX_CELDAS) {
                    throw new RuntimeException('La planilla tiene demasiadas celdas para revisarla.');
                }
                $interior = $c[2] ?? '';
                $tipo = preg_match('~\bt="([^"]*)"~', $c[1], $t) ? $t[1] : 'n';
                $col = columnaANumero($r[1]);
                $fila = (int) $r[2];
                $f = null;
                if (preg_match('~<f\b([^>]*)>(.*?)</f>~s', $interior, $ff)) {
                    $f = textoXmlPresupuesto($ff[2]);
                    if (preg_match('~\bt="shared"~', $ff[1]) && preg_match('~\bsi="(\d+)"~', $ff[1], $si)) {
                        $maestras[$si[1]] = [$f, $fila, $col];
                    }
                } elseif (preg_match('~<f\b([^>]*)/>~', $interior, $ff) && preg_match('~\bsi="(\d+)"~', $ff[1], $si)) {
                    $f = isset($maestras[$si[1]]) ? trasladarFormula($maestras[$si[1]][0], $fila - $maestras[$si[1]][1], $col - $maestras[$si[1]][2]) : '(fórmula compartida sin maestra)';
                }
                $v = null;
                if ($tipo === 'inlineStr') {
                    preg_match_all('~<t\b[^>]*>(.*?)</t>~s', $interior, $tt);
                    $v = textoXmlPresupuesto(implode('', $tt[1]));
                } elseif (preg_match('~<v>(.*?)</v>~s', $interior, $vv)) {
                    $v = $tipo === 's' ? ($compartidos[(int) $vv[1]] ?? null) : textoXmlPresupuesto($vv[1]);
                }
                if ($v === null && $f === null) {
                    continue;
                }
                $celdas[$r[1] . $r[2]] = ['v' => $v, 't' => $tipo, 'f' => $f, 'col' => $col, 'fila' => $fila];
            }
            $libro['hojas'][$nombre] = $celdas;
        }
        return $libro;
    } finally {
        $zip->close();
    }
}

/** Valor de una celda como texto visible (o null). */
function textoCelda(?array $c): ?string
{
    if ($c === null || $c['v'] === null || $c['t'] === 'e') {
        return null;
    }
    $v = trim((string) $c['v']);
    return $v === '' ? null : $v;
}

/** Valor numérico exacto de una celda: ['estado' => ok|faltante|no_numerico|error|sin_calculo, 'valor' => ?string]. */
function numeroCelda(?array $c): array
{
    if ($c === null || ($c['v'] === null && $c['f'] === null) || ($c['v'] !== null && trim((string) $c['v']) === '' && $c['f'] === null)) {
        return ['estado' => 'faltante', 'valor' => null];
    }
    if ($c['t'] === 'e') {
        return ['estado' => 'error', 'valor' => null, 'error' => (string) $c['v']];
    }
    if ($c['v'] === null) {
        return ['estado' => 'sin_calculo', 'valor' => null]; // fórmula sin valor en caché: no recalculamos
    }
    if (in_array($c['t'], ['s', 'str', 'inlineStr'], true)) {
        return ['estado' => 'no_numerico', 'valor' => null, 'texto' => (string) $c['v']];
    }
    if ($c['t'] === 'b') {
        return ['estado' => 'no_numerico', 'valor' => null, 'texto' => (string) $c['v']];
    }
    $d = decPresupuesto((string) $c['v']);
    return $d === null ? ['estado' => 'no_numerico', 'valor' => null, 'texto' => (string) $c['v']] : ['estado' => 'ok', 'valor' => $d];
}

/** Filas de una hoja: [fila => [col => celda]] ordenadas. */
function filasHoja(array $celdas): array
{
    $filas = [];
    foreach ($celdas as $ref => $c) {
        $filas[$c['fila']][$c['col']] = $c + ['ref' => $ref];
    }
    ksort($filas);
    foreach ($filas as &$f) {
        ksort($f);
    }
    return $filas;
}

/* ================================================================== unidades y monedas desde rótulos */

/** Unidad normalizada ("m³" → m3, "mts" → ml, "u" → un…), o null si no se reconoce. */
function unidadNormal(?string $u): ?string
{
    $u = normalPresupuesto($u);
    $u = trim($u, " .\t");
    if ($u === '') {
        return null;
    }
    $mapa = [
        'm3' => ['m3', 'mt3', 'mts3', 'm 3', 'metro cubico', 'metros cubicos'],
        'm2' => ['m2', 'mt2', 'mts2', 'm 2', 'metro cuadrado', 'metros cuadrados'],
        'ml' => ['ml', 'm', 'mt', 'mts', 'm.l', 'metro lineal', 'metros lineales', 'metro', 'metros'],
        'kg' => ['kg', 'kgs', 'kilo', 'kilos', 'kilogramo', 'kilogramos'],
        'ton' => ['ton', 't', 'tonelada', 'toneladas'],
        'gl' => ['gl', 'gbl', 'glb', 'global', 'gl.'],
        'un' => ['un', 'u', 'und', 'unid', 'unidad', 'unidades', 'c/u', 'n°', 'nº', 'no', 'pza', 'pieza'],
        'lt' => ['lt', 'l', 'lts', 'litro', 'litros'],
        'hh' => ['hh', 'h-h', 'h/h', 'hora hombre', 'horas hombre'],
        'mes' => ['mes', 'meses'],
        'dia' => ['dia', 'dias'],
        'km' => ['km'],
        'm3xkm' => ['m3xkm', 'm3-km', 'm3/km'],
    ];
    foreach ($mapa as $norm => $variantes) {
        if (in_array($u, $variantes, true)) {
            return $norm;
        }
    }
    return null;
}

/** Unidad declarada en un rótulo: "[kg]", "por m3", "UF/m2", "$/kg". Devuelve [unidad normalizada, texto] o null. */
function unidadEnRotulo(string $rotulo): ?array
{
    $n = normalPresupuesto($rotulo);
    $candidatos = [];
    if (preg_match_all('~\[([^\]]{1,12})\]~u', $n, $m)) {
        $candidatos = array_merge($candidatos, $m[1]);
    }
    if (preg_match_all('~\bpor\s+([a-z0-9/\-]{1,8})~u', $n, $m)) {
        $candidatos = array_merge($candidatos, $m[1]);
    }
    if (preg_match_all('~(?:uf|clp|\$|usd)\s*/\s*([a-z0-9]{1,6})~u', $n, $m)) {
        $candidatos = array_merge($candidatos, $m[1]);
    }
    foreach ($candidatos as $c) {
        if (($u = unidadNormal($c)) !== null) {
            return [$u, $c];
        }
    }
    return null;
}

/** Moneda declarada en un rótulo: UF, CLP o USD (o null). */
function monedaEnRotulo(string $rotulo): ?string
{
    $n = normalPresupuesto($rotulo);
    if (preg_match('~\busd\b|us\$|dolar~u', $n)) {
        return 'USD';
    }
    if (preg_match('~\buf\b~u', $n)) {
        return 'UF';
    }
    if (preg_match('~\(\s*\$\s*\)|\$|\bclp\b|\bpesos\b~u', $n)) {
        return 'CLP';
    }
    return null;
}

/* ================================================================== referencias de fórmulas */

/** Quita literales de texto de una fórmula (para no confundir su contenido con referencias). */
function formulaSinTextos(string $f): string
{
    return preg_replace('/"(?:[^"]|"")*"/', '""', $f);
}

/** Referencias de una fórmula: [['hoja' => ?string, 'celda' => 'F25', 'crudo' => "APU!$F$25"]]. Los rangos dan sus extremos. */
function referenciasFormula(string $f): array
{
    $f = formulaSinTextos($f);
    $r = [];
    if (preg_match_all("/(?:(?:'((?:[^']|'')+)'|([A-Za-z0-9_.\x{00C0}-\x{024F}]+))!)?(?<![A-Za-z0-9_.])\\$?([A-Z]{1,3})\\$?(\\d+)(?![A-Za-z0-9_(])/u", $f, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            $hoja = ($x[1] ?? '') !== '' ? str_replace("''", "'", $x[1]) : (($x[2] ?? '') !== '' ? $x[2] : null);
            $r[] = ['hoja' => $hoja, 'celda' => $x[3] . $x[4], 'crudo' => $x[0]];
        }
    }
    return $r;
}

/** ¿La fórmula es UNA sola referencia (=APU!$F$25, ='Hoja 1'!F2, =F25)? Devuelve la referencia o null. */
function referenciaUnica(?string $f): ?array
{
    if ($f === null) {
        return null;
    }
    $limpia = trim(ltrim(trim($f), '='));
    $refs = referenciasFormula($limpia);
    return count($refs) === 1 && trim($refs[0]['crudo']) === $limpia ? $refs[0] : null;
}

/* ================================================================== detección del itemizado */

const PRESUPUESTO_ENCABEZADOS = [
    'item' => '~^(item|it\.?|cod\.?|codigo|n°|nº|no\.?|partida n°|#)$~u',
    'descripcion' => '~^(descripcion|designacion|detalle|partida|partidas|descripcion de la partida|glosa|nombre)\b~u',
    'unidad' => '~^(unidad|unid\.?|un\.?|und\.?|ud\.?|u\.?)$~u',
    'cantidad' => '~^(cantidad|cant\.?|cubicacion)\b~u',
    'pu' => '~^(p\.?\s?u\.?|precio unit|precio unitario|valor unit|valor unitario|unitario|pu)\b~u',
    'total' => '~^(total|sub ?total|precio total|valor total|monto|importe)\b~u',
];

/** Fila de encabezado del itemizado en una hoja: ['fila', 'cols' => [rol => col], 'moneda_cols' => [col => moneda]] o null. */
function encabezadoItemizado(array $filas): ?array
{
    foreach ($filas as $n => $celdas) {
        if ($n > 60) {
            break;
        }
        $cols = [];
        $monedas = [];
        foreach ($celdas as $col => $c) {
            $t = normalPresupuesto(textoCelda($c));
            if ($t === '') {
                continue;
            }
            foreach (PRESUPUESTO_ENCABEZADOS as $rol => $re) {
                if (preg_match($re, $t)) {
                    if ($rol === 'total') {
                        $cols['totales'][] = $col;
                    } elseif (!isset($cols[$rol])) {
                        $cols[$rol] = $col;
                    }
                    if ($m = monedaEnRotulo($t)) {
                        $monedas[$col] = $m;
                    }
                    break;
                }
            }
        }
        if (isset($cols['unidad'], $cols['cantidad'], $cols['pu']) && !empty($cols['totales'])) {
            // El total de la partida es el primero a la derecha del P.U. con su misma moneda (o el primero a la derecha).
            $aDerecha = array_values(array_filter($cols['totales'], static fn (int $c): bool => $c > $cols['pu']));
            $monedaPu = $monedas[$cols['pu']] ?? null;
            $total = null;
            foreach ($aDerecha as $c) {
                if ($monedaPu !== null && ($monedas[$c] ?? null) === $monedaPu) {
                    $total = $c;
                    break;
                }
            }
            $total ??= $aDerecha[0] ?? $cols['totales'][0];
            $cols['total'] = $total;
            $cols['item'] ??= null;
            $cols['descripcion'] ??= null;
            return ['fila' => $n, 'cols' => $cols, 'moneda_cols' => $monedas];
        }
    }
    return null;
}

const PRESUPUESTO_PIE = [
    'costo_directo' => '~^(total )?costo directo|^sub ?total costo directo|^total costo directo|^total obras?$~u',
    'gastos_generales' => '~^gastos generales|^g\.?\s?g\.?(\s|$)~u',
    'utilidades' => '~^utilidad~u',
    'total_neto' => '~total neto|^neto$|^valor neto|^sub ?total neto~u',
    'iva' => '~^i\.?\s?v\.?\s?a\.?(\s|\(|$)~u',
    'total' => '~^total (presupuesto|general|con iva|oferta|final)|^total \(?iva incluido\)?$|^total$~u',
];

/** Rótulo de pie de presupuesto de una fila (costo_directo, gastos_generales…), o null. */
function rotuloPie(array $celdas, array $cols): ?string
{
    foreach ([$cols['descripcion'], $cols['item']] as $col) {
        if ($col === null || !isset($celdas[$col])) {
            continue;
        }
        $t = normalPresupuesto(textoCelda($celdas[$col]));
        if ($t === '' || preg_match('~\bpor\s+(m|un|depto|vivienda)|/\s*m2|uf/m~u', $t)) {
            continue;
        }
        foreach (PRESUPUESTO_PIE as $clave => $re) {
            if ($clave === 'total' && preg_match('~neto~u', $t)) {
                continue;
            }
            if (preg_match($re, $t)) {
                return $clave;
            }
        }
    }
    return null;
}

/** Moneda declarada en las notas sobre el encabezado ("Precios unitarios en UF…"). */
function monedaEnNotas(array $filas, int $hastaFila): ?string
{
    foreach ($filas as $n => $celdas) {
        if ($n >= $hastaFila) {
            break;
        }
        foreach ($celdas as $c) {
            $t = normalPresupuesto(textoCelda($c));
            if ($t !== '' && preg_match('~(precios?|valores?|montos?)[^.]{0,40}\ben\s+(uf|pesos|clp|\$|usd|dolares)~u', $t, $m)) {
                return match ($m[2]) {
                    'uf' => 'UF', 'usd', 'dolares' => 'USD', default => 'CLP',
                };
            }
        }
    }
    return null;
}

/** Valor UF que DECLARA el libro (fila rotulada "uf" / "valor UF…" con un número). Devuelve [valor, hoja, celda, rotulo] o null. */
function valorUfDelLibro(array $libro): ?array
{
    foreach ($libro['hojas'] as $hoja => $celdas) {
        foreach (filasHoja($celdas) as $fila) {
            $rotulo = null;
            foreach ($fila as $c) {
                $t = normalPresupuesto(textoCelda($c));
                if ($t !== '' && preg_match('~^(uf|valor uf|valor de la uf|valor u\.f\.|uf referencial|valor uf referencial|uf de referencia)\b~u', $t)
                    && !preg_match('~/|por\b~u', $t)) {
                    $rotulo = $t;
                    break;
                }
            }
            if ($rotulo === null) {
                continue;
            }
            foreach ($fila as $c) {
                $n = numeroCelda($c);
                if ($n['estado'] === 'ok' && bccomp($n['valor'], '1', 6) > 0) {
                    return ['valor' => $n['valor'], 'hoja' => $hoja, 'celda' => $c['ref'], 'rotulo' => $rotulo];
                }
            }
        }
    }
    return null;
}

/**
 * Contexto de una celda referenciada (p. ej. APU!F25): rótulos de su fila a la izquierda y, si no traen unidad, el
 * encabezado del bloque más cercano hacia arriba con "[unidad]". Devuelve ['unidad','unidad_texto','moneda','rotulo',
 * 'bloque', 'bloque_celda'].
 */
function contextoCeldaReferida(array $libro, string $hoja, string $celda): array
{
    $celdas = $libro['hojas'][$hoja] ?? [];
    $c = $celdas[$celda] ?? null;
    $r = ['unidad' => null, 'unidad_texto' => null, 'moneda' => null, 'rotulo' => null, 'rotulo_celda' => null, 'bloque' => null, 'bloque_celda' => null];
    if ($c === null) {
        return $r;
    }
    $filas = filasHoja($celdas);
    $rotulo = [];
    foreach ($filas[$c['fila']] ?? [] as $col => $x) {
        if ($col < $c['col'] && ($t = textoCelda($x)) !== null && decPresupuesto($t) === null) {
            $rotulo[] = $t;
            $r['rotulo_celda'] ??= $x['ref'];
        }
    }
    $r['rotulo'] = $rotulo ? implode(' · ', $rotulo) : null;
    if ($r['rotulo'] !== null) {
        if ($u = unidadEnRotulo($r['rotulo'])) {
            [$r['unidad'], $r['unidad_texto']] = $u;
        }
        $r['moneda'] = monedaEnRotulo($r['rotulo']);
    }
    for ($f = $c['fila'] - 1; $f >= max(1, $c['fila'] - 40); $f--) {
        foreach ($filas[$f] ?? [] as $x) {
            $t = textoCelda($x);
            if ($t !== null && preg_match('~\[[^\]]{1,12}\]\s*$~u', $t) && ($u = unidadEnRotulo($t))) {
                $r['bloque'] = $t;
                $r['bloque_celda'] = $x['ref'];
                if ($r['unidad'] === null) {
                    [$r['unidad'], $r['unidad_texto']] = $u;
                }
                break 2;
            }
        }
    }
    return $r;
}

/* ================================================================== reglas */

/**
 * Lee y valida un presupuesto XLSX. PURA respecto de la base: $ctx = ['monto_oferta' => ?string (decimal),
 * 'moneda_oferta' => ?string, 'monto_estimado' => ?string, 'documento' => [id,nombre,sha256]]. Devuelve ['estado',
 * 'estado_nombre','moneda','totales','partidas','capitulos','hallazgos','contraste','resumen','regla_version','huella',
 * 'inputs']. Un archivo que no es un presupuesto legible devuelve estado 'no_legible' con el motivo.
 */
function validarPresupuestoXlsx(string $ruta, array $ctx = []): array
{
    $hallazgos = [];
    $agregar = static function (string $regla, string $clave, string $severidad, string $texto, array $citas = [], array $datos = []) use (&$hallazgos): void {
        $hallazgos[] = ['regla' => $regla, 'clave' => $clave, 'severidad' => $severidad, 'texto' => $texto,
            'citas' => array_slice($citas, 0, PRESUPUESTO_MAX_CITAS), 'total_citas' => count($citas), 'datos' => $datos];
    };
    $docCtx = $ctx['documento'] ?? ['id' => null, 'nombre' => basename($ruta), 'sha256' => is_file($ruta) ? hash_file('sha256', $ruta) : null];
    $base = ['moneda' => null, 'totales' => [], 'totales_alternos' => [], 'partidas' => [], 'capitulos' => [], 'hoja' => null, 'valor_uf' => null];

    try {
        inspeccionarArchivo($ruta, 'xlsx'); // mismo rechazo de contenido peligroso que la subida
        $libro = leerLibroXlsx($ruta);
    } catch (Throwable $e) {
        $agregar('P4', 'no_legible', 'bloquea', 'No se pudo leer el presupuesto: ' . $e->getMessage());
        return armarResultadoPresupuesto($base, $hallazgos, $ctx, $docCtx, 'no_legible');
    }

    // ---- Itemizado: la hoja con encabezado (unidad, cantidad, P.U., total) y más partidas.
    $mejor = null;
    foreach ($libro['hojas'] as $hoja => $celdas) {
        $filas = filasHoja($celdas);
        $enc = encabezadoItemizado($filas);
        if ($enc === null) {
            continue;
        }
        $parseo = partidasItemizado($filas, $enc);
        if ($mejor === null || count($parseo['partidas']) > count($mejor['parseo']['partidas'])) {
            $mejor = ['hoja' => $hoja, 'filas' => $filas, 'enc' => $enc, 'parseo' => $parseo];
        }
    }
    if ($mejor === null || !$mejor['parseo']['partidas']) {
        $agregar('P4', 'sin_itemizado', 'bloquea', 'No se encontró un itemizado: ninguna hoja tiene encabezados de unidad, cantidad, precio unitario y total con partidas debajo.');
        return armarResultadoPresupuesto($base, $hallazgos, $ctx, $docCtx, 'no_legible');
    }
    $hoja = $mejor['hoja'];
    $enc = $mejor['enc'];
    $cols = $enc['cols'];
    $partidas = $mejor['parseo']['partidas'];
    $capitulos = $mejor['parseo']['capitulos'];
    $pie = $mejor['parseo']['pie'];
    $L = static fn (int $col, int $fila): string => numeroAColumna($col) . $fila;
    $cita = static fn (string $celda, ?string $partida = null, array $extra = []): array => array_filter(['hoja' => $hoja, 'celda' => $celda, 'partida' => $partida] + $extra,
        static fn ($v): bool => $v !== null);

    // ---- Moneda del itemizado (P3).
    $monedaPu = $enc['moneda_cols'][$cols['pu']] ?? null;
    $monedaTotal = $enc['moneda_cols'][$cols['total']] ?? null;
    $monedaNotas = monedaEnNotas($mejor['filas'], $enc['fila']);
    $moneda = $monedaTotal ?? $monedaPu ?? $monedaNotas;
    if ($monedaPu !== null && $monedaTotal !== null && $monedaPu !== $monedaTotal) {
        $agregar('P3', 'moneda_mezclada', 'bloquea', "El precio unitario está en $monedaPu y el total de la partida en $monedaTotal: el producto mezcla monedas.",
            [$cita($L($cols['pu'], $enc['fila'])), $cita($L($cols['total'], $enc['fila']))]);
    }
    if ($moneda === null) {
        $agregar('P3', 'moneda_no_declarada', 'revisar', 'El itemizado no declara su moneda (ni en los encabezados ni en las notas): no se puede contrastar con la oferta sin saberla.',
            [$cita($L($cols['pu'], $enc['fila']))]);
    }
    $tol = toleranciaMoneda($moneda);

    // ---- Partidas: datos faltantes, errores, aritmética (P1, P4) y origen del P.U. (P2, P3).
    $faltaPu = $faltaCant = $faltaTotal = $noNum = $errores = $sinCalculo = $aritm = $unidad = $monedaRef = $noResuelta = $noSoportada = $externas = [];
    $puManual = 0;
    $puApu = 0;
    $codigos = [];
    $sumaPartidas = '0';
    $partidasConTotal = 0;
    foreach ($partidas as &$p) {
        $cod = $p['codigo'];
        if ($cod !== null) {
            $codigos[$cod][] = $p['fila'];
        }
        foreach (['cantidad' => 'cantidad', 'pu' => 'precio unitario', 'total' => 'total'] as $k => $nombre) {
            $n = $p[$k];
            $celda = $L($cols[$k], $p['fila']);
            $f = $p['celdas'][$k]['f'] ?? null;
            if ($n['estado'] === 'faltante') {
                if ($k === 'pu') {
                    $faltaPu[] = $cita($celda, $cod, ['texto' => $p['descripcion']]);
                } elseif ($k === 'cantidad') {
                    $faltaCant[] = $cita($celda, $cod, ['texto' => $p['descripcion']]);
                } else {
                    $faltaTotal[] = $cita($celda, $cod, ['texto' => $p['descripcion']]);
                }
            } elseif ($n['estado'] === 'error') {
                $errores[$hoja . '!' . $celda] = $cita($celda, $cod, ['valor' => $n['error'], 'formula' => $f]);
            } elseif ($n['estado'] === 'sin_calculo') {
                $sinCalculo[] = $cita($celda, $cod, ['formula' => $f]);
            } elseif ($n['estado'] === 'no_numerico') {
                $noNum[] = $cita($celda, $cod, ['valor' => $n['texto'] ?? null, 'campo' => $nombre]);
            }
            if ($f !== null) {
                $fl = formulaSinTextos($f);
                if (str_contains($fl, '#REF!')) {
                    $noResuelta[] = $cita($celda, $cod, ['formula' => "=$f", 'motivo' => 'la fórmula apunta a una celda eliminada (#REF!)']);
                } elseif (preg_match('~\[\d+\]~', $fl)) {
                    $externas[] = $cita($celda, $cod, ['formula' => "=$f"]);
                } elseif (preg_match('~\b(' . implode('|', PRESUPUESTO_FUNCIONES_NO_SOPORTADAS) . ')\s*\(~i', $fl)) {
                    $noSoportada[] = $cita($celda, $cod, ['formula' => "=$f"]);
                } else {
                    foreach (referenciasFormula($f) as $ref) {
                        $hRef = $ref['hoja'] ?? $hoja;
                        if (!isset($libro['hojas'][$hRef])) {
                            $noResuelta[] = $cita($celda, $cod, ['formula' => "=$f", 'motivo' => "la hoja «{$hRef}» no existe en el libro"]);
                            break;
                        }
                        if ($k === 'pu' && !isset($libro['hojas'][$hRef][$ref['celda']])) {
                            $noResuelta[] = $cita($celda, $cod, ['formula' => "=$f", 'motivo' => "la celda {$hRef}!{$ref['celda']} está vacía"]);
                            break;
                        }
                    }
                }
            }
        }
        // P1: cantidad × P.U. = total.
        if ($p['cantidad']['estado'] === 'ok' && $p['pu']['estado'] === 'ok' && $p['total']['estado'] === 'ok') {
            $calc = decMul($p['cantidad']['valor'], $p['pu']['valor']);
            if (!decIgual($calc, $p['total']['valor'], $tol)) {
                $aritm[] = $cita($L($cols['total'], $p['fila']), $cod, ['texto' => $p['descripcion'], 'cantidad' => $p['cantidad']['valor'], 'pu' => $p['pu']['valor'],
                    'calculado' => $calc, 'declarado' => $p['total']['valor'], 'diferencia' => decResta($p['total']['valor'], $calc)]);
            }
        }
        if ($p['total']['estado'] === 'ok') {
            $sumaPartidas = decSuma($sumaPartidas, $p['total']['valor']);
            $partidasConTotal++;
        }
        // P2/P3: de dónde sale el P.U.
        $fPu = $p['celdas']['pu']['f'] ?? null;
        $p['pu_origen'] = $fPu === null ? ($p['pu']['estado'] === 'ok' ? 'escrito' : null) : 'formula';
        if ($fPu === null && $p['pu']['estado'] === 'ok') {
            $puManual++;
        }
        $ref = referenciaUnica($fPu);
        if ($ref !== null) {
            $hRef = $ref['hoja'] ?? $hoja;
            if (isset($libro['hojas'][$hRef][$ref['celda']])) {
                $puApu++;
                $ctxRef = contextoCeldaReferida($libro, $hRef, $ref['celda']);
                $p['pu_origen'] = "$hRef!{$ref['celda']}";
                $p['pu_ref'] = ['hoja' => $hRef, 'celda' => $ref['celda']] + $ctxRef;
                $uPartida = unidadNormal($p['unidad']);
                $citaPu = $cita($L($cols['pu'], $p['fila']), $cod, ['formula' => "=$fPu", 'valor' => $p['pu']['valor']]);
                $citaRef = array_filter(['hoja' => $hRef, 'celda' => $ref['celda'], 'rotulo' => $ctxRef['rotulo'], 'rotulo_celda' => $ctxRef['rotulo_celda'],
                    'bloque' => $ctxRef['bloque'], 'bloque_celda' => $ctxRef['bloque_celda']], static fn ($v): bool => $v !== null);
                if ($uPartida !== null && $ctxRef['unidad'] !== null && $uPartida !== $ctxRef['unidad']) {
                    $unidad[] = ['partida' => $cod, 'descripcion' => $p['descripcion'], 'unidad_partida' => $p['unidad'], 'unidad_precio' => $ctxRef['unidad_texto'],
                        'citas' => [$cita($L($cols['unidad'], $p['fila']), $cod, ['valor' => $p['unidad']]), $citaPu, $citaRef],
                        'total' => $p['total']['valor'], 'cantidad' => $p['cantidad']['valor'], 'pu' => $p['pu']['valor']];
                }
                $mRef = $ctxRef['moneda'];
                if ($moneda !== null && $mRef !== null && $mRef !== ($monedaPu ?? $moneda)) {
                    $monedaRef[] = ['partida' => $cod, 'descripcion' => $p['descripcion'], 'moneda_columna' => $monedaPu ?? $moneda, 'moneda_precio' => $mRef,
                        'citas' => [$citaPu, $citaRef]];
                }
            }
        }
    }
    unset($p);

    // Errores en cualquier celda del libro (no solo en el itemizado).
    $erroresFuera = [];
    foreach ($libro['hojas'] as $h => $celdas) {
        foreach ($celdas as $ref => $c) {
            if ($c['t'] === 'e' && !isset($errores["$h!$ref"])) {
                $erroresFuera[] = ['hoja' => $h, 'celda' => $ref, 'valor' => (string) $c['v'], 'formula' => $c['f'] !== null ? '=' . $c['f'] : null];
            }
        }
    }

    $fmtCod = static fn (array $cs): string => implode(', ', array_slice(array_unique(array_filter(array_map(static fn (array $c): ?string => $c['partida'] ?? $c['celda'], $cs))), 0, 8));
    if ($faltaPu) {
        $agregar('P4', 'precio_faltante', 'bloquea', sprintf('%d partida(s) sin precio unitario: %s. Un itemizado con precios en blanco queda incompleto.', count($faltaPu), $fmtCod($faltaPu)), $faltaPu);
    }
    if ($faltaCant) {
        $agregar('P4', 'cantidad_faltante', 'revisar', sprintf('%d partida(s) sin cantidad: %s.', count($faltaCant), $fmtCod($faltaCant)), $faltaCant);
    }
    if ($faltaTotal) {
        $agregar('P4', 'total_faltante', 'bloquea', sprintf('%d partida(s) sin total: %s.', count($faltaTotal), $fmtCod($faltaTotal)), $faltaTotal);
    }
    if ($noNum) {
        $agregar('P4', 'valor_no_numerico', 'bloquea', sprintf('%d celda(s) de cantidad, precio o total tienen texto en vez de número: %s.', count($noNum), $fmtCod($noNum)), $noNum);
    }
    if ($errores) {
        $agregar('P4', 'celda_error', 'bloquea', sprintf('%d celda(s) del itemizado con error de cálculo (%s): %s.', count($errores),
            implode(', ', array_unique(array_column($errores, 'valor'))), $fmtCod(array_values($errores))), array_values($errores));
    }
    if ($erroresFuera) {
        $agregar('P4', 'celda_error_libro', 'revisar', sprintf('%d celda(s) con error en otras hojas del libro (%s).', count($erroresFuera),
            implode(', ', array_slice(array_map(static fn (array $c): string => "{$c['hoja']}!{$c['celda']} {$c['valor']}", $erroresFuera), 0, 5))), $erroresFuera);
    }
    if ($sinCalculo) {
        $agregar('P4', 'formula_sin_valor', 'bloquea', sprintf('%d celda(s) con fórmula sin valor calculado guardado (%s). No recalculamos la planilla: ábrela y guárdala en Excel/LibreOffice y vuelve a subirla.',
            count($sinCalculo), $fmtCod($sinCalculo)), $sinCalculo);
    }
    if ($noResuelta) {
        $agregar('P4', 'referencia_no_resuelta', 'bloquea', sprintf('%d referencia(s) que no resuelven: %s.', count($noResuelta),
            implode('; ', array_slice(array_map(static fn (array $c): string => ($c['partida'] ?? $c['celda']) . ' (' . $c['motivo'] . ')', $noResuelta), 0, 5))), $noResuelta);
    }
    if ($externas || $libro['vinculos_externos'] > 0) {
        $agregar('P4', 'vinculo_externo', 'bloquea', sprintf('El presupuesto depende de otro archivo (%d vínculo(s) externo(s)%s): esos valores no vienen en lo que entregas.',
            max($libro['vinculos_externos'], count($externas)), $externas ? ', p. ej. ' . $fmtCod($externas) : ''), $externas);
    }
    if ($noSoportada) {
        $agregar('P4', 'formula_no_soportada', 'revisar', sprintf('%d celda(s) usan funciones cuyo destino no se puede rastrear (INDIRECT/OFFSET): %s. Se usa el valor guardado, sin verificar su origen.',
            count($noSoportada), $fmtCod($noSoportada)), $noSoportada);
    }
    if ($aritm) {
        $agregar('P1', 'aritmetica_partida', 'bloquea', sprintf('%d partida(s) donde cantidad × precio unitario ≠ total: %s.', count($aritm),
            implode('; ', array_slice(array_map(static fn (array $c): string => sprintf('%s: %s × %s = %s, pero dice %s', $c['partida'] ?? $c['celda'],
                $c['cantidad'], $c['pu'], decRedondear($c['calculado'], 4), decRedondear($c['declarado'], 4)), $aritm), 0, 4))), $aritm);
    }
    foreach ($unidad as $u) {
        $agregar('P2', 'unidad_incoherente', 'bloquea', sprintf('Partida %s «%s» se mide en %s, pero su precio unitario sale de %s!%s, que es un precio por %s%s. Resultado: %s %s × %s = %s. Revisa el precio correcto de la partida.',
            $u['partida'] ?? 's/c', mb_strimwidth((string) $u['descripcion'], 0, 70, '…'), $u['unidad_partida'], $u['citas'][2]['hoja'], $u['citas'][2]['celda'],
            $u['unidad_precio'], isset($u['citas'][2]['rotulo']) ? ' («' . $u['citas'][2]['rotulo'] . '»)' : '',
            $u['cantidad'] ?? 's/d', $u['unidad_partida'], $u['pu'] ?? 's/d', $u['total'] !== null ? decLegible($u['total'], $moneda) : 's/d'),
            $u['citas'], ['unidad_partida' => $u['unidad_partida'], 'unidad_precio' => $u['unidad_precio']]);
    }
    foreach ($monedaRef as $m) {
        $agregar('P3', 'moneda_mezclada', 'bloquea', sprintf('Partida %s: la columna de precio unitario está en %s, pero el precio sale de %s!%s, rotulado en %s.',
            $m['partida'] ?? 's/c', $m['moneda_columna'], $m['citas'][1]['hoja'], $m['citas'][1]['celda'], $m['moneda_precio']), $m['citas'],
            ['moneda_columna' => $m['moneda_columna'], 'moneda_precio' => $m['moneda_precio']]);
    }
    $duplicados = array_filter($codigos, static fn (array $f): bool => count($f) > 1);
    if ($duplicados) {
        $citasDup = [];
        foreach ($duplicados as $c => $fs) {
            foreach ($fs as $f) {
                $citasDup[] = $cita($L($cols['item'] ?? 1, $f), (string) $c);
            }
        }
        $agregar('P4', 'codigo_duplicado', 'revisar', 'Códigos de partida repetidos: ' . implode(', ', array_map('strval', array_keys($duplicados)))
            . (array_filter($partidas, static fn (array $p): bool => $p['codigo_numerico']) ? '. Hay códigos guardados como número (3.10 se guarda como 3.1): escríbelos como texto.' : '.'), $citasDup);
    }

    // ---- Capítulos: total = suma de sus partidas (P1).
    foreach ($capitulos as &$cap) {
        $suma = '0';
        $n = 0;
        foreach ($partidas as $p) {
            if ($p['codigo'] !== null && str_starts_with($p['codigo'], $cap['codigo'] . '.') && $p['total']['estado'] === 'ok') {
                $suma = decSuma($suma, $p['total']['valor']);
                $n++;
            }
        }
        $cap['suma_partidas'] = $n ? $suma : null;
        $cap['partidas'] = $n;
        if ($n && $cap['total']['estado'] === 'ok' && !decIgual($suma, $cap['total']['valor'], $tol)) {
            $agregar('P1', 'suma_capitulo', 'bloquea', sprintf('El capítulo %s «%s» dice %s, pero sus %d partidas suman %s (diferencia %s).', $cap['codigo'],
                mb_strimwidth((string) $cap['descripcion'], 0, 60, '…'), decLegible($cap['total']['valor'], $moneda), $n, decLegible($suma, $moneda),
                decLegible(decResta($cap['total']['valor'], $suma), $moneda)),
                [$cita($L($cols['total'], $cap['fila']), $cap['codigo'], ['formula' => isset($cap['celda_total']['f']) ? '=' . $cap['celda_total']['f'] : null, 'valor' => $cap['total']['valor']])],
                ['declarado' => $cap['total']['valor'], 'suma_partidas' => $suma]);
        }
    }
    unset($cap);

    // ---- Pie: costo directo, GG, utilidades, neto, IVA, total (P1).
    $tot = [];
    foreach ($pie as $clave => $fila) {
        $tot[$clave] = $fila;
    }
    $valorPie = static fn (string $k): ?string => ($tot[$k]['monto']['estado'] ?? null) === 'ok' ? $tot[$k]['monto']['valor'] : null;
    $citaPie = static fn (string $k): array => $cita($L($cols['total'], $tot[$k]['fila']), null, ['rotulo' => $tot[$k]['rotulo'],
        'formula' => isset($tot[$k]['celda']['f']) ? '=' . $tot[$k]['celda']['f'] : null, 'valor' => $tot[$k]['monto']['valor'] ?? null]);
    $cd = $valorPie('costo_directo');
    if ($cd !== null && $partidasConTotal > 0 && !decIgual($cd, $sumaPartidas, $tol)) {
        $agregar('P1', 'suma_costo_directo', 'bloquea', sprintf('El costo directo dice %s, pero las %d partidas suman %s (diferencia %s).', decLegible($cd, $moneda), $partidasConTotal,
            decLegible($sumaPartidas, $moneda), decLegible(decResta($cd, $sumaPartidas), $moneda)), [$citaPie('costo_directo')], ['declarado' => $cd, 'suma_partidas' => $sumaPartidas]);
    }
    foreach (['gastos_generales' => 'Gastos generales', 'utilidades' => 'Utilidades', 'iva' => 'IVA'] as $k => $nombre) {
        if (!isset($tot[$k])) {
            continue;
        }
        $baseK = $k === 'iva' ? $valorPie('total_neto') : $cd;
        $tasa = $tot[$k]['tasa'];
        $monto = $valorPie($k);
        if ($tot[$k]['monto']['estado'] !== 'ok') {
            $agregar('P4', "{$k}_faltante", 'revisar', "$nombre sin monto legible en el pie del presupuesto.", [$citaPie($k)]);
            continue;
        }
        if ($tasa !== null && $baseK !== null && !decIgual(decMul($baseK, $tasa['valor']), $monto, $tol)) {
            $agregar('P1', "aritmetica_$k", 'bloquea', sprintf('%s: %s × %s = %s, pero dice %s.', $nombre, decLegible($baseK, $moneda), $tasa['valor'],
                decLegible(decMul($baseK, $tasa['valor']), $moneda), decLegible($monto, $moneda)), [$citaPie($k), $cita($tasa['celda'])]);
        }
        if ($k === 'iva' && $tasa !== null && bccomp($tasa['valor'], '0.19', 6) !== 0) {
            $agregar('P1', 'tasa_iva', 'revisar', "La tasa de IVA del presupuesto es {$tasa['valor']} y no 0,19.", [$cita($tasa['celda'], null, ['valor' => $tasa['valor']])]);
        }
    }
    $neto = $valorPie('total_neto');
    if ($neto !== null && $cd !== null) {
        $esperado = decSuma($cd, $valorPie('gastos_generales') ?? '0', $valorPie('utilidades') ?? '0');
        if (!decIgual($esperado, $neto, $tol)) {
            $agregar('P1', 'aritmetica_neto', 'bloquea', sprintf('Total neto dice %s, pero costo directo + GG + utilidades = %s.', decLegible($neto, $moneda), decLegible($esperado, $moneda)), [$citaPie('total_neto')]);
        }
    }
    $total = $valorPie('total');
    if ($total !== null && $neto !== null && ($iva = $valorPie('iva')) !== null && !decIgual(decSuma($neto, $iva), $total, $tol)) {
        $agregar('P1', 'aritmetica_total', 'bloquea', sprintf('Total dice %s, pero neto + IVA = %s.', decLegible($total, $moneda), decLegible(decSuma($neto, $iva), $moneda)), [$citaPie('total')]);
    }
    if ($cd === null && $total === null) {
        $agregar('P4', 'sin_totales', 'revisar', 'No se encontraron los totales al pie (costo directo / total): se usa la suma de las partidas.', [$cita($L($cols['total'], $enc['fila']))]);
    }

    // Totales en otra moneda en la misma fila (p. ej. columna "Total ($)") para contrastar sin convertir.
    $alternos = [];
    foreach ($enc['moneda_cols'] as $col => $m) {
        if ($col === $cols['total'] || $col === $cols['pu'] || $m === $moneda || !in_array($col, $cols['totales'], true)) {
            continue;
        }
        foreach (['total_neto', 'total', 'costo_directo'] as $k) {
            if (isset($tot[$k])) {
                $n = numeroCelda($mejor['filas'][$tot[$k]['fila']][$col] ?? null);
                if ($n['estado'] === 'ok') {
                    $alternos[$m][$k] = ['valor' => $n['valor'], 'celda' => $L($col, $tot[$k]['fila'])];
                }
            }
        }
    }

    if ($puManual > 0 && $puApu > 0) {
        $agregar('P2', 'pu_sin_respaldo', 'ok', sprintf('%d partida(s) usan un precio escrito a mano (sin APU de respaldo) y %d toman su precio de un análisis de precios.', $puManual, $puApu));
    }

    $base = [
        'hoja' => $hoja, 'fila_encabezado' => $enc['fila'], 'moneda' => $moneda, 'moneda_fuente' => $monedaTotal !== null || $monedaPu !== null ? 'encabezado' : ($monedaNotas !== null ? 'notas' : null),
        'totales' => array_map(static fn (string $k): ?array => isset($tot[$k]) ? ['valor' => $valorPie($k), 'estado' => $tot[$k]['monto']['estado'], 'celda' => $L($cols['total'], $tot[$k]['fila']),
            'rotulo' => $tot[$k]['rotulo'], 'tasa' => $tot[$k]['tasa']['valor'] ?? null] : null, array_combine(array_keys(PRESUPUESTO_PIE), array_keys(PRESUPUESTO_PIE))),
        'suma_partidas' => $partidasConTotal ? $sumaPartidas : null,
        'totales_alternos' => $alternos,
        'valor_uf' => valorUfDelLibro($libro),
        'partidas' => array_map(static fn (array $p): array => ['codigo' => $p['codigo'], 'fila' => $p['fila'], 'descripcion' => $p['descripcion'], 'unidad' => $p['unidad'],
            'cantidad' => $p['cantidad']['valor'], 'pu' => $p['pu']['valor'], 'total' => $p['total']['valor'], 'pu_origen' => $p['pu_origen'] ?? null,
            'estado_datos' => ['cantidad' => $p['cantidad']['estado'], 'pu' => $p['pu']['estado'], 'total' => $p['total']['estado']]], $partidas),
        'capitulos' => array_map(static fn (array $c): array => ['codigo' => $c['codigo'], 'descripcion' => $c['descripcion'], 'total' => $c['total']['valor'],
            'suma_partidas' => $c['suma_partidas'], 'partidas' => $c['partidas']], $capitulos),
        'pu_escritos' => $puManual, 'pu_referenciados' => $puApu,
    ];
    return armarResultadoPresupuesto($base, $hallazgos, $ctx, $docCtx, null);
}

/**
 * Recorre las filas bajo el encabezado: partidas (con unidad / cantidad / precio), capítulos (código sin unidad ni
 * cantidad) y pie (costo directo, GG, utilidades, neto, IVA, total). El código se lee como CADENA.
 */
function partidasItemizado(array $filas, array $enc): array
{
    $cols = $enc['cols'];
    $partidas = [];
    $capitulos = [];
    $pie = [];
    foreach ($filas as $n => $celdas) {
        if ($n <= $enc['fila']) {
            continue;
        }
        $clavePie = rotuloPie($celdas, $cols);
        if ($clavePie !== null) {
            if (!isset($pie[$clavePie])) {
                $tasa = null;
                foreach ($celdas as $col => $c) {
                    if ($col === $cols['total'] || in_array($col, $cols['totales'], true)) {
                        continue;
                    }
                    $num = numeroCelda($c);
                    if ($num['estado'] === 'ok' && bccomp($num['valor'], '0', 6) > 0 && bccomp($num['valor'], '1', 6) < 0) {
                        $tasa = ['valor' => $num['valor'], 'celda' => $c['ref']];
                        break;
                    }
                }
                $pie[$clavePie] = ['fila' => $n, 'rotulo' => textoCelda($celdas[$cols['descripcion'] ?? 0] ?? null) ?? textoCelda($celdas[$cols['item'] ?? 0] ?? null),
                    'monto' => numeroCelda($celdas[$cols['total']] ?? null), 'celda' => $celdas[$cols['total']] ?? null, 'tasa' => $tasa];
            }
            continue;
        }
        if ($pie) {
            continue; // después del pie no hay partidas (métricas por m², notas…)
        }
        $codCelda = $cols['item'] !== null ? ($celdas[$cols['item']] ?? null) : null;
        $codigo = textoCelda($codCelda);
        $codigoNumerico = $codCelda !== null && $codigo !== null && !in_array($codCelda['t'], ['s', 'str', 'inlineStr'], true);
        $descripcion = $cols['descripcion'] !== null ? textoCelda($celdas[$cols['descripcion']] ?? null) : null;
        $unidad = textoCelda($celdas[$cols['unidad']] ?? null);
        $cant = numeroCelda($celdas[$cols['cantidad']] ?? null);
        $pu = numeroCelda($celdas[$cols['pu']] ?? null);
        $tot = numeroCelda($celdas[$cols['total']] ?? null);
        if ($codigo === null && $descripcion === null && $unidad === null && $cant['estado'] === 'faltante' && $pu['estado'] === 'faltante') {
            continue; // fila vacía o solo con un total suelto
        }
        $esPartida = $unidad !== null || $cant['estado'] !== 'faltante' || $pu['estado'] !== 'faltante';
        if (!$esPartida) {
            if ($codigo !== null) {
                $capitulos[] = ['codigo' => $codigo, 'fila' => $n, 'descripcion' => $descripcion, 'total' => $tot, 'celda_total' => $celdas[$cols['total']] ?? null];
            }
            continue;
        }
        $partidas[] = ['codigo' => $codigo, 'codigo_numerico' => $codigoNumerico, 'fila' => $n, 'descripcion' => $descripcion, 'unidad' => $unidad,
            'cantidad' => $cant, 'pu' => $pu, 'total' => $tot,
            'celdas' => ['cantidad' => $celdas[$cols['cantidad']] ?? null, 'pu' => $celdas[$cols['pu']] ?? null, 'total' => $celdas[$cols['total']] ?? null]];
    }
    return ['partidas' => $partidas, 'capitulos' => $capitulos, 'pie' => $pie];
}

/**
 * P5 (contraste con la oferta) + estado final + huella. $base: lo leído del libro; $forzado: estado si no se pudo leer.
 */
function armarResultadoPresupuesto(array $base, array $hallazgos, array $ctx, array $docCtx, ?string $forzado): array
{
    $agregar = static function (string $regla, string $clave, string $severidad, string $texto, array $citas = [], array $datos = []) use (&$hallazgos): void {
        $hallazgos[] = ['regla' => $regla, 'clave' => $clave, 'severidad' => $severidad, 'texto' => $texto, 'citas' => $citas, 'total_citas' => count($citas), 'datos' => $datos];
    };
    $moneda = $base['moneda'];
    $monto = isset($ctx['monto_oferta']) && $ctx['monto_oferta'] !== null && $ctx['monto_oferta'] !== '' ? decPresupuesto((string) $ctx['monto_oferta']) : null;
    $monedaOferta = $ctx['moneda_oferta'] ?? null;
    $monedaOferta = $monedaOferta ? strtoupper((string) $monedaOferta) : null;
    $contraste = ['estado' => $forzado ? 'no_contrastable' : 'sin_monto', 'monto_oferta' => $monto, 'moneda_oferta' => $monedaOferta,
        'neto' => null, 'con_iva' => null, 'fuente' => null, 'compara_con' => null, 'diferencia' => null, 'diferencia_relativa' => null];

    if ($forzado === null) {
        $t = $base['totales'];
        $neto = $t['total_neto']['valor'] ?? null;
        $conIva = $t['total']['valor'] ?? null;
        $netoCelda = $t['total_neto']['celda'] ?? null;
        $ivaCelda = $t['total']['celda'] ?? null;
        if ($neto === null && $conIva === null) {
            $neto = $t['costo_directo']['valor'] ?? $base['suma_partidas'];
            $netoCelda = $t['costo_directo']['celda'] ?? null;
        }
        // Llevar a la moneda de la oferta: misma moneda / columna alterna del libro / conversión con el valor UF del libro.
        $fuente = null;
        if ($monedaOferta === null || $moneda === null) {
            $neto = $conIva = null;
        } elseif ($monedaOferta === $moneda) {
            $fuente = ['tipo' => 'misma_moneda', 'citas' => array_values(array_filter([$netoCelda ? ['hoja' => $base['hoja'], 'celda' => $netoCelda] : null,
                $ivaCelda ? ['hoja' => $base['hoja'], 'celda' => $ivaCelda] : null]))];
        } elseif (isset($base['totales_alternos'][$monedaOferta])) {
            $alt = $base['totales_alternos'][$monedaOferta];
            $neto = $alt['total_neto']['valor'] ?? (isset($t['total_neto']) ? null : ($alt['costo_directo']['valor'] ?? null));
            $conIva = $alt['total']['valor'] ?? null;
            $fuente = ['tipo' => 'columna_del_libro', 'citas' => array_values(array_filter(array_map(static fn (?array $a): ?array => $a ? ['hoja' => $base['hoja'], 'celda' => $a['celda']] : null,
                [$alt['total_neto'] ?? null, $alt['total'] ?? null])))];
        } elseif ($moneda === 'UF' && $monedaOferta === 'CLP' && $base['valor_uf'] !== null) {
            $uf = $base['valor_uf'];
            $neto = $neto !== null ? decMul($neto, $uf['valor']) : null;
            $conIva = $conIva !== null ? decMul($conIva, $uf['valor']) : null;
            $fuente = ['tipo' => 'conversion_uf_del_libro', 'valor_uf' => $uf['valor'], 'citas' => [['hoja' => $uf['hoja'], 'celda' => $uf['celda'], 'rotulo' => $uf['rotulo']]]];
        } else {
            $neto = $conIva = null;
        }
        $contraste['neto'] = $neto;
        $contraste['con_iva'] = $conIva;
        $contraste['fuente'] = $fuente;
        if ($monto === null) {
            $agregar('P5', 'monto_oferta_faltante', 'revisar', 'La carpeta no tiene el monto a ofertar: decláralo en Datos de la oferta para contrastarlo con el presupuesto.');
        } elseif ($neto === null && $conIva === null) {
            $contraste['estado'] = 'no_contrastable';
            $motivo = $moneda === null ? 'el presupuesto no declara su moneda'
                : ($monedaOferta === null ? 'la licitación no informa su moneda'
                : "el presupuesto está en $moneda, la oferta en $monedaOferta y el libro no trae el total en $monedaOferta ni el valor UF para convertir");
            $agregar('P5', 'no_contrastable', 'revisar', "No se puede contrastar el presupuesto con el monto a ofertar: $motivo. Dato faltante (no se asume ningún valor).");
        } else {
            $tol = $fuente['tipo'] === 'conversion_uf_del_libro' ? decMul('0.005', $fuente['valor_uf']) : toleranciaMoneda($monedaOferta);
            $tol = bccomp($tol, '1', 6) < 0 && $monedaOferta === 'CLP' ? '1' : $tol;
            $candidatos = array_filter(['con_iva' => $conIva, 'neto' => $neto], static fn ($v): bool => $v !== null);
            $mejor = null;
            foreach ($candidatos as $k => $v) {
                $dif = decResta($monto, $v);
                if ($mejor === null || bccomp(decAbs($dif), decAbs($mejor['dif']), PRESUPUESTO_ESCALA) < 0) {
                    $mejor = ['k' => $k, 'v' => $v, 'dif' => $dif];
                }
            }
            $rel = decRelativa($monto, $mejor['v']);
            $contraste['compara_con'] = $mejor['k'];
            $contraste['diferencia'] = $mejor['dif'];
            $contraste['diferencia_relativa'] = $rel;
            $nombreK = $mejor['k'] === 'con_iva' ? 'total con IVA' : 'total neto';
            $citasOferta = array_merge([['hoja' => 'Carpeta de oferta', 'celda' => 'monto_oferta', 'valor' => $monto]], $fuente['citas'] ?? []);
            $conv = $fuente['tipo'] === 'conversion_uf_del_libro' ? " (convertido con la UF que declara el libro: {$fuente['valor_uf']})" : '';
            if (decIgual($monto, $mejor['v'], $tol)) {
                $contraste['estado'] = 'coincide';
                $agregar('P5', 'monto_coincide', 'ok', sprintf('El monto a ofertar (%s) coincide con el %s del presupuesto (%s)%s.', decLegible($monto, $monedaOferta), $nombreK,
                    decLegible($mejor['v'], $monedaOferta), $conv), $citasOferta);
            } elseif ($rel !== null && bccomp($rel, PRESUPUESTO_TOLERANCIA_REDONDEO, PRESUPUESTO_ESCALA) <= 0) {
                $contraste['estado'] = 'redondeo';
                $agregar('P5', 'monto_redondeo', 'revisar', sprintf('El monto a ofertar (%s) difiere del %s del presupuesto (%s) en %s%s: parece redondeo, pero el anexo económico y la oferta deben coincidir.',
                    decLegible($monto, $monedaOferta), $nombreK, decLegible($mejor['v'], $monedaOferta), decLegible($mejor['dif'], $monedaOferta), $conv), $citasOferta);
            } else {
                $contraste['estado'] = 'no_coincide';
                $agregar('P5', 'monto_no_coincide', 'bloquea', sprintf('El monto a ofertar (%s) no coincide con el presupuesto: total neto %s, total con IVA %s%s. Diferencia con el más cercano (%s): %s (%s %%).',
                    decLegible($monto, $monedaOferta), decLegible($neto, $monedaOferta), decLegible($conIva, $monedaOferta), $conv, $nombreK,
                    decLegible($mejor['dif'], $monedaOferta), $rel !== null ? decRedondear(decMul($rel, '100'), 2) : 's/d'), $citasOferta);
            }
        }
        // vs. el monto estimado de la licitación (en su moneda).
        $estimado = isset($ctx['monto_estimado']) && $ctx['monto_estimado'] !== null ? decPresupuesto((string) $ctx['monto_estimado']) : null;
        $comparable = $contraste['neto'] ?? $contraste['con_iva'];
        if ($estimado !== null && bccomp($estimado, '0', 2) > 0 && $comparable !== null && bccomp($comparable, $estimado, PRESUPUESTO_ESCALA) > 0) {
            $agregar('P5', 'supera_estimado', 'revisar', sprintf('El presupuesto (%s %s) supera el monto estimado de la licitación (%s).', decLegible($comparable, $monedaOferta),
                $contraste['neto'] !== null ? 'neto' : 'con IVA', decLegible($estimado, $monedaOferta)), [['hoja' => 'Licitación', 'celda' => 'monto_estimado', 'valor' => $estimado]]);
        }
    }

    $sev = array_count_values(array_column($hallazgos, 'severidad'));
    $estado = $forzado ?? (($sev['bloquea'] ?? 0) > 0 ? 'incoherente' : (($sev['revisar'] ?? 0) > 0 ? 'revisar' : 'coherente'));
    $orden = ['bloquea' => 0, 'revisar' => 1, 'ok' => 2];
    usort($hallazgos, static fn (array $a, array $b): int => $orden[$a['severidad']] <=> $orden[$b['severidad']]);
    $resumen = ['partidas' => count($base['partidas']), 'capitulos' => count($base['capitulos']), 'bloquean' => $sev['bloquea'] ?? 0, 'revisar' => $sev['revisar'] ?? 0,
        'ok' => $sev['ok'] ?? 0, 'moneda' => $moneda, 'neto' => $base['totales']['total_neto']['valor'] ?? null, 'con_iva' => $base['totales']['total']['valor'] ?? null,
        'costo_directo' => $base['totales']['costo_directo']['valor'] ?? null, 'contraste' => $contraste['estado']];
    $huellaBase = ['estado' => $estado, 'resumen' => $resumen, 'hallazgos' => array_map(static fn (array $h): string => $h['clave'] . ':' . $h['texto'], $hallazgos),
        'contraste' => $contraste, 'regla' => PRESUPUESTO_REGLA_VERSION, 'sha256' => $docCtx['sha256'] ?? null];
    return [
        'estado' => $estado,
        'estado_nombre' => ESTADOS_PRESUPUESTO[$estado],
        'moneda' => $moneda,
        'hoja' => $base['hoja'],
        'totales' => $base['totales'],
        'totales_alternos' => $base['totales_alternos'],
        'valor_uf' => $base['valor_uf'],
        'suma_partidas' => $base['suma_partidas'] ?? null,
        'partidas' => $base['partidas'],
        'capitulos' => $base['capitulos'],
        'hallazgos' => $hallazgos,
        'contraste' => $contraste + ['estado_nombre' => CONTRASTES_PRESUPUESTO[$contraste['estado']]],
        'resumen' => $resumen,
        'regla_version' => PRESUPUESTO_REGLA_VERSION,
        'huella' => hash('sha256', json_encode($huellaBase, JSON_UNESCAPED_UNICODE)),
        'inputs' => [
            'regla_version' => PRESUPUESTO_REGLA_VERSION,
            'documento' => $docCtx,
            'monto_oferta' => $monto, 'moneda_oferta' => $monedaOferta, 'monto_estimado' => $ctx['monto_estimado'] ?? null,
            'hoja_itemizado' => $base['hoja'], 'fila_encabezado' => $base['fila_encabezado'] ?? null, 'moneda_fuente' => $base['moneda_fuente'] ?? null,
            'valor_uf' => $base['valor_uf'], 'pu_escritos' => $base['pu_escritos'] ?? null, 'pu_referenciados' => $base['pu_referenciados'] ?? null,
        ],
    ];
}

/* ================================================================== carpeta de oferta, persistencia y API */

/** ¿Está aplicada la migración 045? (cacheado por proceso). */
function validacionPresupuestoDisponible(bool $refrescar = false): bool
{
    static $ok = null;
    if ($ok === null || $refrescar) {
        try {
            $ok = (int) getDB()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'presupuesto_validaciones'")->fetchColumn() === 1;
        } catch (Throwable) {
            $ok = false;
        }
    }
    return $ok;
}

/** ¿El documento es un XLSX? (por MIME o extensión del nombre original). */
function esDocumentoXlsx(array $doc): bool
{
    $ext = strtolower(pathinfo((string) ($doc['nombre_original'] ?? $doc['nombre']), PATHINFO_EXTENSION));
    return $ext === 'xlsx' || ($doc['mime'] ?? '') === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
}

/** Contexto de la oferta para el contraste: monto a ofertar (decimal exacto), moneda y monto estimado de la licitación. */
function contextoPresupuesto(int $accountId, int $licitacionId, array $doc): array
{
    $stmt = getDB()->prepare('SELECT l.moneda, l.monto_estimado, d.monto_oferta FROM licitaciones l LEFT JOIN oferta_datos d ON d.account_id = ? AND d.licitacion_id = l.id WHERE l.id = ?');
    $stmt->execute([$accountId, $licitacionId]);
    $f = $stmt->fetch() ?: [];
    return ['monto_oferta' => isset($f['monto_oferta']) ? (string) $f['monto_oferta'] : null, 'moneda_oferta' => $f['moneda'] ?? null,
        'monto_estimado' => isset($f['monto_estimado']) ? (string) $f['monto_estimado'] : null,
        'documento' => ['id' => $doc['id'], 'nombre' => $doc['nombre'], 'sha256' => $doc['sha256']]];
}

/** Valida un documento XLSX de la carpeta (sin persistir). Cacheado por proceso (sha256 + monto + moneda). */
function validarPresupuestoDocumento(int $accountId, array $doc): array
{
    static $cache = [];
    $ctx = contextoPresupuesto($accountId, (int) $doc['licitacion_id'], $doc);
    $clave = $accountId . ':' . $doc['id'] . ':' . $doc['sha256'] . ':' . $ctx['monto_oferta'] . ':' . $ctx['moneda_oferta'] . ':' . $ctx['monto_estimado'];
    if (!isset($cache[$clave])) {
        $ruta = rutaDocumento($doc);
        $cache[$clave] = is_file($ruta) ? validarPresupuestoXlsx($ruta, $ctx)
            : armarResultadoPresupuesto(['moneda' => null, 'totales' => [], 'totales_alternos' => [], 'partidas' => [], 'capitulos' => [], 'hoja' => null, 'valor_uf' => null],
                [['regla' => 'P4', 'clave' => 'no_legible', 'severidad' => 'bloquea', 'texto' => 'El archivo no está en el almacenamiento.', 'citas' => [], 'total_citas' => 0, 'datos' => []]],
                $ctx, $ctx['documento'], 'no_legible');
    }
    return $cache[$clave];
}

function ultimaValidacionPresupuesto(int $accountId, int $documentoId): ?array
{
    if (!validacionPresupuestoDisponible()) {
        return null;
    }
    $stmt = getDB()->prepare('SELECT * FROM presupuesto_validaciones WHERE account_id = ? AND documento_id = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$accountId, $documentoId]);
    return $stmt->fetch() ?: null;
}

/** Historial append-only de validaciones de presupuesto de un documento. */
function historialValidacionesPresupuesto(int $accountId, int $documentoId): array
{
    if (!validacionPresupuestoDisponible()) {
        return [];
    }
    $stmt = getDB()->prepare('SELECT id, estado, contraste, total_neto, total_con_iva, moneda, monto_oferta, regla_version, origen, validado_por, created_at
        FROM presupuesto_validaciones WHERE account_id = ? AND documento_id = ? ORDER BY id');
    $stmt->execute([$accountId, $documentoId]);
    return $stmt->fetchAll();
}

/**
 * Valida un presupuesto de la carpeta y guarda el resultado si cambió respecto del último (append-only por huella).
 * Devuelve la validación + 'guardada' + 'validacion_id'.
 */
function validarYGuardarPresupuesto(int $accountId, int $documentoId, array $autor): array
{
    $doc = documentoPorId($accountId, $documentoId) ?? throw new InvalidArgumentException('El documento no existe.');
    if ($doc['licitacion_id'] === null) {
        throw new InvalidArgumentException('El documento no es de una carpeta de oferta.');
    }
    $v = validarPresupuestoDocumento($accountId, $doc);
    $ultima = ultimaValidacionPresupuesto($accountId, $documentoId);
    $v['guardada'] = false;
    $v['validacion_id'] = isset($ultima['id']) ? (int) $ultima['id'] : null;
    if (validacionPresupuestoDisponible() && ($ultima === null || $ultima['huella'] !== $v['huella'])) {
        $db = getDB();
        $db->prepare('INSERT INTO presupuesto_validaciones (account_id, documento_id, licitacion_id, estado, moneda, costo_directo, total_neto, total_con_iva,
                monto_oferta, moneda_oferta, contraste, diferencia, partidas, bloquean, revisar, hallazgos, huella, regla_version, inputs, validado_por, origen)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$accountId, $documentoId, $doc['licitacion_id'], $v['estado'], $v['moneda'], $v['resumen']['costo_directo'], $v['resumen']['neto'], $v['resumen']['con_iva'],
                $v['contraste']['monto_oferta'], $v['contraste']['moneda_oferta'], $v['contraste']['estado'], $v['contraste']['diferencia'],
                $v['resumen']['partidas'], $v['resumen']['bloquean'], $v['resumen']['revisar'],
                json_encode($v['hallazgos'], JSON_UNESCAPED_UNICODE), $v['huella'], $v['regla_version'], json_encode($v['inputs'], JSON_UNESCAPED_UNICODE),
                $autor['usuario_id'] ?? null, $autor['origen'] ?? 'sistema']);
        $v['guardada'] = true;
        $v['validacion_id'] = (int) $db->lastInsertId();
    }
    return $v;
}

/**
 * Presupuesto VIGENTE de la carpeta: entre los XLSX no retirados que se leen como itemizado, el asociado a un requisito
 * económico (o el más reciente). Devuelve ['disponible' (045), 'documento', 'validacion', 'otros' => [...]] o
 * ['documento' => null] si no hay presupuesto. $persistir: guarda la validación si cambió (el panel, al abrir).
 */
function presupuestoCarpeta(int $accountId, int $licitacionId, bool $persistir = false, ?array $autor = null): array
{
    $xlsx = array_values(array_filter(documentosLicitacion($accountId, $licitacionId), static fn (array $d): bool => !$d['anulado'] && esDocumentoXlsx($d)));
    $r = ['disponible' => validacionPresupuestoDisponible(), 'documento' => null, 'validacion' => null, 'otros' => [], 'regla_version' => PRESUPUESTO_REGLA_VERSION];
    if (!$xlsx) {
        return $r;
    }
    $economicos = [];
    foreach (itemsOferta($accountId, $licitacionId, 'requisito') as $i) {
        if ($i['documento_id'] !== null && ($i['tipo'] === 'economico' || preg_match('~presupuesto|itemizado|economic|precios? unitarios|apu~u', normalPresupuesto($i['titulo'])))) {
            $economicos[(int) $i['documento_id']] = $i;
        }
    }
    $candidatos = [];
    foreach ($xlsx as $d) {
        $v = validarPresupuestoDocumento($accountId, $d);
        if ($v['estado'] === 'no_legible' && !isset($economicos[$d['id']])) {
            continue; // un XLSX que no es itemizado (p. ej. una carta Gantt) no compite
        }
        $candidatos[] = ['doc' => $d, 'v' => $v, 'eco' => isset($economicos[$d['id']])];
    }
    if (!$candidatos) {
        return $r;
    }
    usort($candidatos, static fn (array $a, array $b): int => [$b['eco'], $b['doc']['created_at'], $b['doc']['id']] <=> [$a['eco'], $a['doc']['created_at'], $a['doc']['id']]);
    $elegido = $candidatos[0];
    $v = $persistir ? validarYGuardarPresupuesto($accountId, $elegido['doc']['id'], $autor ?? ['usuario_id' => null, 'origen' => 'sistema']) : $elegido['v'];
    $r['documento'] = ['id' => $elegido['doc']['id'], 'nombre' => $elegido['doc']['nombre'], 'sha256' => $elegido['doc']['sha256'], 'subido' => $elegido['doc']['created_at'],
        'requisito' => $economicos[$elegido['doc']['id']]['titulo'] ?? null];
    $r['validacion'] = $v;
    $r['otros'] = array_map(static fn (array $c): array => ['id' => $c['doc']['id'], 'nombre' => $c['doc']['nombre'], 'estado' => $c['v']['estado']], array_slice($candidatos, 1));
    return $r;
}

/** Forma corta para la API / el agente (sin todas las partidas). */
function presupuestoParaApi(array $p): array
{
    $v = $p['validacion'];
    if ($v === null) {
        return ['presupuesto' => null, 'mensaje' => 'La carpeta no tiene un presupuesto XLSX legible. Súbelo en la carpeta de oferta (o por WhatsApp) asociado al anexo económico.',
            'regla_version' => PRESUPUESTO_REGLA_VERSION, 'historial_disponible' => $p['disponible']];
    }
    $hall = array_map(static fn (array $h): array => ['severidad' => $h['severidad'], 'regla' => $h['regla'], 'clave' => $h['clave'], 'texto' => $h['texto'],
        'citas' => array_map(static fn (array $c): string => citaPresupuestoTexto($c), array_slice($h['citas'], 0, 4))], $v['hallazgos']);
    return [
        'presupuesto' => $p['documento'],
        'estado' => $v['estado'], 'estado_nombre' => $v['estado_nombre'],
        'moneda' => $v['moneda'], 'hoja' => $v['hoja'],
        'totales' => ['costo_directo' => $v['resumen']['costo_directo'], 'neto' => $v['resumen']['neto'], 'con_iva' => $v['resumen']['con_iva']],
        'contraste' => array_intersect_key($v['contraste'], array_flip(['estado', 'estado_nombre', 'monto_oferta', 'moneda_oferta', 'neto', 'con_iva', 'compara_con', 'diferencia'])),
        'resumen' => $v['resumen'],
        'bloquean' => array_values(array_filter($hall, static fn (array $h): bool => $h['severidad'] === 'bloquea')),
        'revisar' => array_values(array_filter($hall, static fn (array $h): bool => $h['severidad'] === 'revisar')),
        'informativos' => array_values(array_filter($hall, static fn (array $h): bool => $h['severidad'] === 'ok')),
        'otros_xlsx' => $p['otros'],
        'regla_version' => $v['regla_version'], 'huella' => $v['huella'], 'historial_disponible' => $p['disponible'],
        'aviso' => 'Revisión determinista del archivo (no recalcula la planilla ni valida precios de mercado). Una persona decide la corrección.',
    ];
}

/** "Presupuesto!E18 (partida 2.4) =APU!$F$25 → 0.0430…" */
function citaPresupuestoTexto(array $c): string
{
    $s = ($c['hoja'] ?? '') . '!' . ($c['celda'] ?? '');
    if (!empty($c['partida'])) {
        $s .= ' (partida ' . $c['partida'] . ')';
    }
    if (!empty($c['formula'])) {
        $s .= ' ' . $c['formula'];
    }
    if (isset($c['valor']) && $c['valor'] !== null && $c['valor'] !== '') {
        $s .= ' → ' . (is_string($c['valor']) ? mb_strimwidth($c['valor'], 0, 40, '…') : (string) $c['valor']);
    }
    if (!empty($c['rotulo'])) {
        $s .= ' «' . mb_strimwidth((string) $c['rotulo'], 0, 60, '…') . '»';
    }
    if (!empty($c['bloque'])) {
        $s .= ' [bloque ' . ($c['bloque_celda'] ?? '') . ' «' . mb_strimwidth((string) $c['bloque'], 0, 60, '…') . '»]';
    }
    return $s;
}
