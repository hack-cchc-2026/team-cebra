<?php
/**
 * Exporta la propuesta comercial a PowerPoint (.pptx) con el brandeado de Licitadorapp (incremento 8).
 *
 * Sin dependencias: PHP trae ZipArchive y el .pptx es un ZIP de XML (Office Open XML). No se instaló ninguna librería
 * (PhpPresentation no está en el proyecto y no hay Composer). Se escribe un paquete mínimo y válido: presentación,
 * un patrón y un diseño en blanco, un tema con la paleta de marca (docs/paleta-marca.md: azul #0067D8, naranja #E64101)
 * y una diapositiva por sección, con el logo de Licitadorapp. Todo el contenido sale de la ESTRUCTURA guardada de la
 * versión (nada hardcodeado ni inventado): si falta un dato, la lámina lo dice.
 */

require_once __DIR__ . '/propuesta_comercial.php';

const PPTX_AZUL = '0067D8';
const PPTX_AZUL_OSC = '0055B3';
const PPTX_BANDA = '004A9C';
const PPTX_NARANJA = 'E64101';
const PPTX_NARANJA_TEXTO = 'B83400';
const PPTX_TINTA = '13233A';
const PPTX_SUAVE = '4A5A70';
const PPTX_LIENZO = 'F5FAFF';
const PPTX_BORDE = 'C9D6E4';
const PPTX_ROJO = 'A12020';
const PPTX_VERDE = '0D6B38';
const PPTX_AMBAR = '92650A';
const PPTX_EMU = 914400; // EMU por pulgada; lámina 13,333 × 7,5 pulgadas (16:9)

/** Escapa texto para XML (y quita caracteres de control que invalidan el paquete). */
function pptxX(string $s): string
{
    return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s) ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function pptxEmu(float $pulgadas): int
{
    return (int) round($pulgadas * PPTX_EMU);
}

/** Corta a $n caracteres con «…». */
function pptxCorto(?string $s, int $n): string
{
    $s = trim(preg_replace('/\s+/u', ' ', (string) $s));
    return mb_strimwidth($s, 0, $n, '…');
}

/** Constructor mínimo de láminas. */
final class LaminasPptx
{
    private array $laminas = [];
    private array $actual = [];
    private int $idForma = 2;

    public function nueva(): void
    {
        if ($this->actual) {
            $this->laminas[] = $this->actual;
        }
        $this->actual = ['formas' => [], 'imagenes' => []];
        $this->idForma = 2;
    }

    /** Rectángulo de color (sin texto). */
    public function rect(float $x, float $y, float $w, float $h, string $color, string $geom = 'rect'): void
    {
        $id = $this->idForma++;
        $this->actual['formas'][] = '<p:sp><p:nvSpPr><p:cNvPr id="' . $id . '" name="Forma ' . $id . '"/><p:cNvSpPr/><p:nvPr/></p:nvSpPr><p:spPr>'
            . $this->xfrm($x, $y, $w, $h) . '<a:prstGeom prst="' . $geom . '"><a:avLst/></a:prstGeom><a:solidFill><a:srgbClr val="' . $color . '"/></a:solidFill><a:ln><a:noFill/></a:ln></p:spPr>'
            . '<p:txBody><a:bodyPr/><a:lstStyle/><a:p><a:endParaRPr lang="es-CL"/></a:p></p:txBody></p:sp>';
    }

    /**
     * Cuadro de texto. $parrafos: lista de ['t' => texto | 'runs' => [[texto, opciones]], 'tam' => pt, 'color', 'negrita',
     * 'vineta' => bool, 'antes' => pt de espacio antes, 'alinear' => l|ctr|r]. $op: fondo, borde, margen, anclar (t|ctr|b).
     */
    public function texto(float $x, float $y, float $w, float $h, array $parrafos, array $op = []): void
    {
        $id = $this->idForma++;
        $m = pptxEmu($op['margen'] ?? 0.08);
        $relleno = isset($op['fondo']) ? '<a:solidFill><a:srgbClr val="' . $op['fondo'] . '"/></a:solidFill>' : '<a:noFill/>';
        $linea = isset($op['borde']) ? '<a:ln w="9525"><a:solidFill><a:srgbClr val="' . $op['borde'] . '"/></a:solidFill></a:ln>' : '<a:ln><a:noFill/></a:ln>';
        $xml = '<p:sp><p:nvSpPr><p:cNvPr id="' . $id . '" name="Texto ' . $id . '"/><p:cNvSpPr txBox="1"/><p:nvPr/></p:nvSpPr><p:spPr>' . $this->xfrm($x, $y, $w, $h)
            . '<a:prstGeom prst="' . ($op['geom'] ?? 'rect') . '"><a:avLst/></a:prstGeom>' . $relleno . $linea . '</p:spPr>'
            . '<p:txBody><a:bodyPr wrap="square" lIns="' . $m . '" tIns="' . $m . '" rIns="' . $m . '" bIns="' . $m . '" anchor="' . ($op['anclar'] ?? 't') . '"><a:normAutofit/></a:bodyPr><a:lstStyle/>';
        foreach ($parrafos as $p) {
            $xml .= $this->parrafo($p);
        }
        $this->actual['formas'][] = $xml . '</p:txBody></p:sp>';
    }

    public function imagen(float $x, float $y, float $w, float $h, string $media, string $descr): void
    {
        $id = $this->idForma++;
        $rid = 'rId' . (2 + count($this->actual['imagenes']));
        $this->actual['imagenes'][$rid] = $media;
        $this->actual['formas'][] = '<p:pic><p:nvPicPr><p:cNvPr id="' . $id . '" name="Imagen ' . $id . '" descr="' . pptxX($descr) . '"/><p:cNvPicPr><a:picLocks noChangeAspect="1"/></p:cNvPicPr><p:nvPr/></p:nvPicPr>'
            . '<p:blipFill><a:blip r:embed="' . $rid . '"/><a:stretch><a:fillRect/></a:stretch></p:blipFill><p:spPr>' . $this->xfrm($x, $y, $w, $h)
            . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr></p:pic>';
    }

    private function xfrm(float $x, float $y, float $w, float $h): string
    {
        return '<a:xfrm><a:off x="' . pptxEmu($x) . '" y="' . pptxEmu($y) . '"/><a:ext cx="' . pptxEmu($w) . '" cy="' . pptxEmu($h) . '"/></a:xfrm>';
    }

    private function run(string $t, array $o): string
    {
        $tam = (int) round(($o['tam'] ?? 14) * 100);
        return '<a:r><a:rPr lang="es-CL" sz="' . $tam . '"' . (!empty($o['negrita']) ? ' b="1"' : '') . (!empty($o['cursiva']) ? ' i="1"' : '') . ' dirty="0">'
            . '<a:solidFill><a:srgbClr val="' . ($o['color'] ?? PPTX_TINTA) . '"/></a:solidFill><a:latin typeface="Calibri"/><a:cs typeface="Calibri"/></a:rPr><a:t>' . pptxX($t) . '</a:t></a:r>';
    }

    private function parrafo(array $p): string
    {
        $ppr = '<a:pPr algn="' . ($p['alinear'] ?? 'l') . '"' . (!empty($p['vineta']) ? ' marL="228600" indent="-228600"' : '') . '>';
        if (!empty($p['antes'])) {
            $ppr .= '<a:spcBef><a:spcPts val="' . (int) ($p['antes'] * 100) . '"/></a:spcBef>';
        }
        $ppr .= !empty($p['vineta']) ? '<a:buClr><a:srgbClr val="' . ($p['color_vineta'] ?? PPTX_AZUL) . '"/></a:buClr><a:buFont typeface="Arial"/><a:buChar char="' . pptxX($p['char'] ?? '•') . '"/>' : '<a:buNone/>';
        $ppr .= '</a:pPr>';
        $runs = $p['runs'] ?? [[$p['t'] ?? '', $p]];
        $xml = '<a:p>' . $ppr;
        foreach ($runs as [$t, $o]) {
            if ($t !== '') {
                $xml .= $this->run((string) $t, $o + ['tam' => $p['tam'] ?? 14]);
            }
        }
        return $xml . '<a:endParaRPr lang="es-CL" sz="' . (int) round(($p['tam'] ?? 14) * 100) . '"/></a:p>';
    }

    public function laminas(): array
    {
        $l = $this->laminas;
        if ($this->actual) {
            $l[] = $this->actual;
        }
        return $l;
    }
}

/** Índice [n] de una fuente en la lista de fuentes del borrador (para citar en las láminas). */
function pptxIndiceFuente(array $fuentes, array $ev): ?int
{
    foreach ($fuentes as $i => $f) {
        if (($ev['fuente_url'] ?? null) !== null && $f['url'] === $ev['fuente_url']) {
            return $i + 1;
        }
    }
    return null;
}

/**
 * Arma las láminas de la propuesta. $o: version, estado, aprobada_version, empresa.
 * Devuelve el binario .pptx (string).
 */
function pptxPropuestaComercial(array $e, array $o): string
{
    $l = $e['licitacion'];
    $c = $e['costos'];
    $moneda = $c['moneda'] ?? 'CLP';
    $empresa = $e['empresa']['nombre'] ?? 'La empresa';
    $e = asegurarRedaccion($e);
    $esAprobada = ($o['estado'] ?? '') === 'aprobada' && ($o['aprobada_version'] ?? null) === ($o['version'] ?? null);
    // Incremento 10: en la pieza FINAL (Fase 3, KV oficial) el texto aprobado va íntegro (sin recortes) y el sello dice quién validó.
    $final = ($o['modo'] ?? '') === 'final';
    $sello = $final ? 'Versión final v' . (int) $o['version'] : ($esAprobada ? 'Versión aprobada v' . (int) $o['version'] : 'BORRADOR sin aprobar · v' . (int) ($o['version'] ?? 0));
    $f = $e['fuentes'];
    $ref = static fn (array $ev): string => ($n = pptxIndiceFuente($f, $ev)) !== null ? ' [' . $n . ']' : '';
    $L = new LaminasPptx();
    $porLamina = 4;
    $gruposCrit = $final ? array_chunk($e['criterios'], $porLamina) : [array_slice($e['criterios'], 0, $porLamina)];
    $gruposCrit = $gruposCrit ?: [[]];
    $total = 9 + count($gruposCrit);
    $n = 0;
    $largo = static fn (string $t, int $max): string => $final ? $t : pptxCorto($t, $max);

    // Marco común de las láminas de contenido: franja, título, sello y pie con logo.
    $marco = static function (string $titulo, string $num) use ($L, $l, $sello, $e, &$n, $total): void {
        $n++;
        $L->nueva();
        $L->rect(0, 0, 13.333, 0.12, PPTX_AZUL);
        $L->rect(0.45, 0.48, 0.09, 0.62, PPTX_NARANJA);
        $L->texto(0.65, 0.38, 9.4, 0.85, [['runs' => [[$num !== '' ? $num . '  ' : '', ['tam' => 26, 'negrita' => true, 'color' => PPTX_NARANJA]], [$titulo, ['tam' => 26, 'negrita' => true, 'color' => PPTX_AZUL_OSC]]]]], ['anclar' => 'ctr']);
        $L->texto(10.1, 0.42, 2.85, 0.4, [['t' => $l['codigo'], 'tam' => 11, 'color' => PPTX_SUAVE, 'alinear' => 'r']]);
        $L->rect(0, 6.98, 13.333, 0.52, PPTX_LIENZO);
        $L->texto(0.45, 7.02, 8.2, 0.42, [['runs' => [[$sello, ['tam' => 10, 'negrita' => true, 'color' => PPTX_NARANJA_TEXTO]],
            [($e['demo'] ? '  ·  Empresa ficticia (demo)' : '') . '  ·  ' . $n . '/' . $total, ['tam' => 10, 'color' => PPTX_SUAVE]]]]], ['anclar' => 'ctr']);
        $L->imagen(11.35, 7.04, 1.2, 0.4, 'logo_color', 'Licitadorapp');
    };

    // 1 ---------------------------------------------------------------- PORTADA
    $n++;
    $L->nueva();
    $L->rect(0, 0, 13.333, 7.5, PPTX_AZUL);
    $L->rect(0, 0, 4.2, 7.5, PPTX_BANDA);
    $L->imagen(0.6, 0.6, 2.7, 0.9, 'logo_blanco', 'Licitadorapp');
    $L->rect(4.75, 1.55, 1.1, 0.1, PPTX_NARANJA);
    $L->texto(4.7, 0.85, 8.2, 0.6, [['t' => 'PROPUESTA COMERCIAL · ' . $l['codigo'], 'tam' => 14, 'negrita' => true, 'color' => 'FFFFFF']]);
    $L->texto(4.7, 1.8, 8.2, 2.3, [['t' => pptxCorto(tituloPptx((string) $l['nombre']), 140), 'tam' => 32, 'negrita' => true, 'color' => 'FFFFFF']], ['anclar' => 't']);
    $L->texto(4.7, 4.1, 8.2, 0.9, [
        ['t' => pptxCorto(($l['organismo'] ?? '') . (($ubic = geoUbicacionTexto($l['comuna'] ?? null, $l['region'] ?? null, true)) !== '' ? ' · ' . $ubic : ''), 120), 'tam' => 16, 'color' => 'FFFFFF'],
        ['runs' => [['Presenta: ', ['tam' => 16, 'color' => 'FFFFFF']], [$empresa, ['tam' => 16, 'negrita' => true, 'color' => 'FFFFFF']]], 'antes' => 4],
    ]);
    $L->texto(4.7, 5.25, 5.6, 0.5, [['t' => $sello . '  ·  generado ' . date('d-m-Y', strtotime((string) $e['generado_at'])), 'tam' => 13, 'negrita' => true,
        'color' => $esAprobada || $final ? PPTX_VERDE : PPTX_NARANJA_TEXTO]], ['fondo' => 'FFFFFF', 'anclar' => 'ctr', 'geom' => 'roundRect', 'margen' => 0.12]);
    $avisos = [];
    if (!empty($o['validada'])) {
        $avisos[] = ['t' => $o['validada'], 'tam' => 11, 'color' => 'FFFFFF'];
    }
    if (!$esAprobada && !$final) {
        $avisos[] = ['t' => $e['aviso'], 'tam' => 11, 'color' => 'FFFFFF'];
    }
    if ($e['demo']) {
        $avisos[] = ['t' => 'Empresa ficticia, datos de demostración: la historia, obras, certificaciones y cifras de la empresa son inventadas y no describen una empresa real.', 'tam' => 11, 'color' => 'FFFFFF', 'antes' => 4];
    }
    if ($avisos) {
        $L->texto(4.7, 5.95, 8.2, 1.2, $avisos);
    }
    $L->texto(0.6, 6.7, 3.2, 0.5, [['t' => 'licitador.app', 'tam' => 12, 'color' => 'FFFFFF']]);

    // 1b --------------------------------------------------------------- RESUMEN EJECUTIVO (redacción iterada en la Fase 1)
    $marco('Resumen ejecutivo', '');
    $red = $e['redaccion'];
    $L->texto(0.65, 1.3, 12.2, 0.55, [['t' => $red['titulo'], 'tam' => 16, 'negrita' => true, 'color' => PPTX_AZUL_OSC]]);
    $L->texto(0.65, 1.9, 6.9, 4.95, [['t' => $largo($red['resumen'], 700), 'tam' => 13], ['t' => 'Enfoque', 'tam' => 13, 'negrita' => true, 'color' => PPTX_AZUL_OSC, 'antes' => 8],
        ['t' => $largo($red['enfoque'], 500), 'tam' => 12], ['t' => 'Alcance', 'tam' => 13, 'negrita' => true, 'color' => PPTX_AZUL_OSC, 'antes' => 8], ['t' => $largo($red['alcance'], 500), 'tam' => 12]]);
    $val = [['t' => 'Propuesta de valor', 'tam' => 14, 'negrita' => true, 'color' => PPTX_AZUL_OSC]];
    foreach ($red['propuesta_valor'] as $x) {
        $val[] = ['t' => $largo($x, 220), 'tam' => 12, 'vineta' => true, 'antes' => 4];
    }
    $L->texto(7.8, 1.9, 5.05, 4.95, $val, ['fondo' => PPTX_LIENZO, 'margen' => 0.18]);

    // 2 ---------------------------------------------------------------- QUIÉN ES LA EMPRESA E HISTORIA
    $marco('Quién es ' . pptxCorto($empresa, 40), '1');
    $emp = $e['empresa'];
    if (!$emp['historia'] && !$emp['hitos'] && !$emp['tamano']) {
        $L->texto(0.65, 1.5, 12, 1, [['t' => 'Sin contexto de empresa cargado (historia, hitos, tamaño). Dato faltante: no se rellena.', 'tam' => 16, 'color' => PPTX_ROJO]]);
    } else {
        $izq = [];
        foreach (array_slice($emp['historia'], 0, 2) as $h) {
            $izq[] = ['runs' => [[($h['anio'] ? $h['anio'] . ' · ' : '') . $h['titulo'], ['tam' => 15, 'negrita' => true, 'color' => PPTX_AZUL_OSC]], [$ref($h), ['tam' => 10, 'color' => PPTX_SUAVE]]], 'antes' => 6];
            if ($h['detalle']) {
                $izq[] = ['t' => pptxCorto($h['detalle'], 170), 'tam' => 12, 'color' => PPTX_TINTA];
            }
        }
        if ($emp['hitos']) {
            $izq[] = ['t' => 'Hitos', 'tam' => 14, 'negrita' => true, 'color' => PPTX_TINTA, 'antes' => 10];
            foreach (array_slice($emp['hitos'], 0, 6) as $h) {
                $izq[] = ['runs' => [[($h['anio'] ?? '') . '  ', ['tam' => 12, 'negrita' => true, 'color' => PPTX_AZUL]], [pptxCorto($h['titulo'], 80), ['tam' => 12]], [$ref($h), ['tam' => 9, 'color' => PPTX_SUAVE]]], 'vineta' => true, 'antes' => 2];
            }
        }
        $L->texto(0.65, 1.35, 6.6, 5.5, $izq);
        $der = [['t' => 'Tamaño y cobertura', 'tam' => 14, 'negrita' => true, 'color' => PPTX_AZUL_OSC]];
        foreach (array_slice(array_merge($emp['tamano'], $emp['cobertura']), 0, 5) as $x) {
            $der[] = ['runs' => [[pptxCorto($x['titulo'], 90), ['tam' => 12]], [$ref($x), ['tam' => 9, 'color' => PPTX_SUAVE]]], 'vineta' => true, 'antes' => 3];
        }
        if ($emp['lineas_negocio']) {
            $der[] = ['t' => 'Líneas de negocio', 'tam' => 14, 'negrita' => true, 'color' => PPTX_AZUL_OSC, 'antes' => 10];
            foreach (array_slice($emp['lineas_negocio'], 0, 4) as $x) {
                $der[] = ['runs' => [[pptxCorto($x['titulo'], 70), ['tam' => 12]], [$ref($x), ['tam' => 9, 'color' => PPTX_SUAVE]]], 'vineta' => true, 'antes' => 3];
            }
        }
        $L->texto(7.55, 1.35, 5.3, 5.5, $der, ['fondo' => PPTX_LIENZO, 'margen' => 0.2]);
    }

    // 3 ---------------------------------------------------------------- EXPERIENCIA Y LOGROS QUE CALZAN
    $marco('Experiencia y logros que calzan', '2');
    $exp = array_slice($e['experiencia_calza'], 0, 4);
    if (!$exp) {
        $L->texto(0.65, 1.5, 12, 1, [['t' => 'No hay experiencia en el contexto de la empresa que calce con esta licitación. Completar el contexto (con fuente).', 'tam' => 16, 'color' => PPTX_ROJO]]);
    }
    foreach ($exp as $i => $x) {
        $cx = 0.65 + ($i % 2) * 6.2;
        $cy = 1.35 + intdiv($i, 2) * 2.35;
        $L->rect($cx, $cy, 0.07, 2.15, PPTX_AZUL);
        $L->texto($cx + 0.12, $cy, 5.85, 2.15, [
            ['runs' => [[pptxCorto($x['titulo'], 85) . ($x['anio'] ? ' (' . $x['anio'] . ')' : ''), ['tam' => 13, 'negrita' => true, 'color' => PPTX_AZUL_OSC]], [$ref($x), ['tam' => 9, 'color' => PPTX_SUAVE]]]],
            ['t' => pptxCorto($x['detalle'] ?: $x['cita'], 190), 'tam' => 11, 'antes' => 3],
            ['t' => 'Calza por: ' . pptxCorto(implode(', ', $x['calza_por']), 120), 'tam' => 11, 'negrita' => true, 'color' => PPTX_NARANJA_TEXTO, 'antes' => 3],
        ], ['fondo' => PPTX_LIENZO, 'margen' => 0.14]);
    }
    if ($e['certificaciones_calzan']) {
        $runs = [['Certificaciones pertinentes: ', ['tam' => 11, 'negrita' => true, 'color' => PPTX_AZUL_OSC]]];
        foreach (array_slice($e['certificaciones_calzan'], 0, 4) as $i => $x) {
            $runs[] = [($i ? ' · ' : '') . pptxCorto($x['titulo'], 70) . $ref($x), ['tam' => 11]];
        }
        $L->texto(0.65, 6.15, 12.1, 0.75, [['runs' => $runs]]);
    }

    // 4 ---------------------------------------------------------------- ENTENDIMIENTO DEL ENCARGO
    $marco('Entendimiento del encargo', '3');
    $en = $e['entendimiento'];
    $fichas = [['Mandante', $l['organismo'] ?? '—'], ['Ubicación', geoUbicacionTexto($l['comuna'] ?? null, $l['region'] ?? null, true) ?: '—'],
        ['Monto estimado', $l['monto_estimado'] !== null ? montoBorrador((string) $l['monto_estimado'], $l['moneda'] ?: 'CLP') : 'No publicado'],
        ['Cierre', $l['fecha_cierre'] ? date('d-m-Y H:i', strtotime((string) $l['fecha_cierre'])) : '—']];
    foreach ($fichas as $i => [$k, $v]) {
        $L->texto(0.65 + $i * 3.07, 1.35, 2.95, 0.85, [['t' => $k, 'tam' => 10, 'color' => PPTX_SUAVE], ['t' => pptxCorto($v, 48), 'tam' => 13, 'negrita' => true, 'color' => PPTX_TINTA]],
            ['fondo' => PPTX_LIENZO, 'margen' => 0.12]);
    }
    $L->texto(0.65, 2.35, 7.3, 4.5, [['t' => $en['descripcion'] ? pptxCorto($en['descripcion'], 720) : 'La licitación no publica descripción.', 'tam' => 12, 'color' => $en['descripcion'] ? PPTX_TINTA : PPTX_ROJO],
        ['t' => 'Fuente: ' . $en['fuente'], 'tam' => 9, 'color' => PPTX_SUAVE, 'antes' => 6]]);
    $req = [['t' => 'Requisitos de las bases', 'tam' => 14, 'negrita' => true, 'color' => PPTX_AZUL_OSC]];
    foreach (array_slice($en['requisitos'], 0, 6) as $r) {
        $req[] = ['runs' => [[pptxCorto($red['titulo'], 70), ['tam' => 11]], [($r['excluyente'] ? ' · excluyente' : '') . ' · ' . (ESTADOS_ITEM_OFERTA[$r['estado']] ?? $r['estado']), ['tam' => 10, 'color' => $r['estado'] === 'listo' ? PPTX_VERDE : PPTX_NARANJA_TEXTO]]],
            'vineta' => true, 'char' => $r['estado'] === 'listo' ? '✓' : '○', 'color_vineta' => $r['estado'] === 'listo' ? PPTX_VERDE : PPTX_NARANJA, 'antes' => 4];
    }
    if (!$en['requisitos']) {
        $req[] = ['t' => 'Sin requisitos cargados en la carpeta.', 'tam' => 11, 'color' => PPTX_ROJO];
    }
    $L->texto(8.2, 2.35, 4.65, 4.5, $req, ['fondo' => PPTX_LIENZO, 'margen' => 0.18]);

    // 5 ---------------------------------------------------------------- CRITERIOS DE EVALUACIÓN
    foreach ($gruposCrit as $gi => $crit) {
    $marco('Cómo respondemos a los criterios' . ($gi > 0 ? ' (cont.)' : ''), '4');
    if (!$crit) {
        $L->texto(0.65, 1.5, 12, 1, [['t' => 'La carpeta no tiene criterios de evaluación cargados: dato faltante.', 'tam' => 16, 'color' => PPTX_ROJO]]);
    }
    $alto = $crit ? min(1.38, 5.45 / count($crit)) : 1.3;
    foreach ($crit as $i => $cr) {
        $cy = 1.35 + $i * ($alto + 0.06);
        $colorF = ['fuerte' => PPTX_VERDE, 'media' => PPTX_AMBAR, 'sin_evidencia' => PPTX_ROJO][$cr['fuerza']] ?? PPTX_SUAVE;
        $pond = $cr['ponderacion'] !== null ? rtrim(rtrim(number_format((float) $cr['ponderacion'], 2, ',', ''), '0'), ',') . '%' : 's/p';
        $L->texto(0.65, $cy, 1.3, $alto, [['t' => $pond, 'tam' => 22, 'negrita' => true, 'color' => 'FFFFFF', 'alinear' => 'ctr'], ['t' => pptxCorto($cr['criterio'], 28), 'tam' => 10, 'color' => 'FFFFFF', 'alinear' => 'ctr']],
            ['fondo' => PPTX_AZUL, 'anclar' => 'ctr']);
        $cuerpo = [['runs' => [[['fuerte' => 'Evidencia sólida', 'media' => 'Evidencia parcial', 'sin_evidencia' => 'Sin evidencia'][$cr['fuerza']] . ' · ', ['tam' => 10, 'negrita' => true, 'color' => $colorF]], [$cr['familia_nombre'], ['tam' => 10, 'color' => PPTX_SUAVE]]]],
            ['t' => $largo((string) $cr['argumento'], 300), 'tam' => $final ? 10 : 11, 'antes' => 2]];
        if ($cr['faltantes']) {
            $cuerpo[] = ['t' => 'Falta: ' . pptxCorto($cr['faltantes'][0], 150), 'tam' => 10, 'color' => PPTX_ROJO, 'antes' => 2];
        }
        $L->texto(2.0, $cy, 10.85, $alto, $cuerpo, ['fondo' => PPTX_LIENZO, 'margen' => 0.1]);
    }
    }

    // 6 ---------------------------------------------------------------- PROPUESTA TÉCNICA
    $marco('Propuesta técnica (resumen)', '5');
    $t = $e['propuesta_tecnica'];
    $L->texto(0.65, 1.35, 12.2, 5.4, $t ? array_values(array_filter([
        $t['titulo'] ? ['t' => $t['titulo'], 'tam' => 16, 'negrita' => true, 'color' => PPTX_AZUL_OSC] : null,
        ['t' => pptxCorto($t['resumen'], 1100), 'tam' => 13, 'antes' => 4],
        ['t' => 'Fuente: ' . $t['fuente'] . ' (' . $t['rotulo'] . ')', 'tam' => 9, 'color' => PPTX_SUAVE, 'antes' => 8],
    ])) : [['t' => 'No hay propuesta técnica redactada en la carpeta. Dato faltante.', 'tam' => 16, 'color' => PPTX_ROJO]]);

    // 7 ---------------------------------------------------------------- COSTOS
    $marco('Resumen de costos', '6');
    $L->texto(0.65, 1.3, 12.2, 0.45, [['t' => $c['origen'] === 'presupuesto_xlsx' ? 'Cifras del presupuesto «' . ($c['presupuesto']['nombre'] ?? '') . '» (' . ($c['presupuesto_estado'] ?? '') . '), ' . count($c['lineas']) . ' partidas.'
        : 'Sin presupuesto XLSX en la carpeta: hay ' . count($c['lineas']) . ' línea(s) publicadas en ChileCompra sin precio. No se inventan precios.', 'tam' => 12, 'color' => PPTX_SUAVE]]);
    $filas = array_slice(array_merge($c['totales'], $c['referencias']), 0, 8);
    foreach ($filas as $i => $x) {
        $cy = 1.85 + $i * 0.5;
        $L->texto(0.65, $cy, 4.2, 0.46, [['t' => $x['concepto'], 'tam' => 12, 'negrita' => true]], ['fondo' => $i % 2 ? 'FFFFFF' : PPTX_LIENZO, 'anclar' => 'ctr']);
        $L->texto(4.85, $cy, 2.7, 0.46, [['t' => $x['valor'] === null ? 'Dato faltante' : valorCostoTexto($x, $moneda), 'tam' => 12, 'negrita' => true, 'alinear' => 'r',
            'color' => $x['valor'] === null ? PPTX_ROJO : ($x['estado'] === 'referencia' ? PPTX_AZUL_OSC : PPTX_TINTA)]], ['fondo' => $i % 2 ? 'FFFFFF' : PPTX_LIENZO, 'anclar' => 'ctr']);
        $L->texto(7.55, $cy, 5.3, 0.46, [['t' => pptxCorto($x['fuente'], 80), 'tam' => 9, 'color' => PPTX_SUAVE]], ['fondo' => $i % 2 ? 'FFFFFF' : PPTX_LIENZO, 'anclar' => 'ctr']);
    }
    if ($c['supuestos']) {
        $sup = [['t' => 'Supuestos', 'tam' => 12, 'negrita' => true, 'color' => PPTX_AZUL_OSC]];
        foreach (array_slice($c['supuestos'], 0, 2) as $s) {
            $sup[] = ['t' => pptxCorto($s, 170), 'tam' => 10, 'vineta' => true, 'antes' => 2];
        }
        $L->texto(0.65, 1.95 + count($filas) * 0.5, 12.2, 6.9 - (1.95 + count($filas) * 0.5), $sup);
    }

    // 8 ---------------------------------------------------------------- CIERRE
    $marco('Cierre y próximos pasos', '7');
    $L->texto(0.65, 1.35, 12.2, 0.7, [['t' => $largo($red['cierre'], 220), 'tam' => 16, 'negrita' => true, 'color' => PPTX_AZUL_OSC]]);
    $pasos = [['t' => 'Próximos pasos', 'tam' => 14, 'negrita' => true]];
    foreach ($e['cierre']['proximos_pasos'] as $p) {
        $pasos[] = ['t' => pptxCorto($p, 160), 'tam' => 12, 'vineta' => true, 'antes' => 4];
    }
    $L->texto(0.65, 2.2, 6.0, 4.6, $pasos);
    $falt = [['t' => 'Datos faltantes (' . count($e['faltantes']) . ')', 'tam' => 14, 'negrita' => true, 'color' => PPTX_ROJO]];
    foreach (array_slice($e['faltantes'], 0, 6) as $x) {
        $falt[] = ['t' => pptxCorto($x, 140), 'tam' => 10, 'vineta' => true, 'color_vineta' => PPTX_ROJO, 'antes' => 3];
    }
    if (count($e['faltantes']) > 6) {
        $falt[] = ['t' => '… y ' . (count($e['faltantes']) - 6) . ' más en la carpeta de oferta.', 'tam' => 10, 'color' => PPTX_SUAVE, 'antes' => 3];
    }
    $L->texto(6.95, 2.2, 5.9, 4.6, $falt, ['fondo' => PPTX_LIENZO, 'margen' => 0.18]);

    // 9 ---------------------------------------------------------------- FUENTES
    $marco('Fuentes citadas', '');
    $fs = [];
    foreach (array_slice($f, 0, 10) as $i => $x) {
        $fs[] = ['runs' => [['[' . ($i + 1) . '] ', ['tam' => 11, 'negrita' => true, 'color' => PPTX_AZUL]], [pptxCorto($x['titulo'], 150), ['tam' => 11]],
            [$x['url'] ? '  ' . pptxCorto($x['url'], 120) : '', ['tam' => 9, 'color' => PPTX_SUAVE]]], 'antes' => 4];
    }
    $L->texto(0.65, 1.35, 12.2, 5.5, $fs ?: [['t' => 'Sin fuentes.', 'tam' => 12]]);

    return empaquetarPptx($L->laminas(), [
        'titulo' => 'Propuesta comercial ' . $l['codigo'], 'autor' => $empresa,
        'media' => ['logo_color' => dirname(__DIR__) . '/public/assets/licitadorapp-logo-aprobado.png', 'logo_blanco' => dirname(__DIR__) . '/public/assets/licitadorapp-logo-blanco-aprobado-v2.png'],
    ]);
}

function tituloPptx(string $t): string
{
    return $t !== '' && mb_strtoupper($t) === $t ? mb_strtoupper(mb_substr(mb_strtolower($t), 0, 1)) . mb_substr(mb_strtolower($t), 1) : $t;
}

/** Escribe el paquete OOXML y devuelve el binario. $meta: titulo, autor, media (clave => ruta PNG). */
function empaquetarPptx(array $laminas, array $meta): string
{
    $ns = 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"';
    $decl = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    $arbol = '<p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr><p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>';
    $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $ct = 'application/vnd.openxmlformats-officedocument.presentationml';

    $tmp = tempnam(sys_get_temp_dir(), 'pptx');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('No se pudo crear el archivo de presentación.');
    }
    $tipos = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/>'
        . '<Override PartName="/ppt/presentation.xml" ContentType="' . $ct . '.presentation.main+xml"/>'
        . '<Override PartName="/ppt/slideMasters/slideMaster1.xml" ContentType="' . $ct . '.slideMaster+xml"/>'
        . '<Override PartName="/ppt/slideLayouts/slideLayout1.xml" ContentType="' . $ct . '.slideLayout+xml"/>'
        . '<Override PartName="/ppt/theme/theme1.xml" ContentType="application/vnd.openxmlformats-officedocument.theme+xml"/>'
        . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
        . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>';
    foreach ($laminas as $i => $_) {
        $tipos .= '<Override PartName="/ppt/slides/slide' . ($i + 1) . '.xml" ContentType="' . $ct . '.slide+xml"/>';
    }
    $zip->addFromString('[Content_Types].xml', $decl . $tipos . '</Types>');
    $zip->addFromString('_rels/.rels', $decl . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="' . $rel . '/officeDocument" Target="ppt/presentation.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
        . '<Relationship Id="rId3" Type="' . $rel . '/extended-properties" Target="docProps/app.xml"/></Relationships>');
    $ahora = gmdate('Y-m-d\TH:i:s\Z');
    $zip->addFromString('docProps/core.xml', $decl . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
        . '<dc:title>' . pptxX($meta['titulo']) . '</dc:title><dc:creator>' . pptxX($meta['autor']) . '</dc:creator><cp:lastModifiedBy>Licitadorapp</cp:lastModifiedBy>'
        . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $ahora . '</dcterms:created><dcterms:modified xsi:type="dcterms:W3CDTF">' . $ahora . '</dcterms:modified></cp:coreProperties>');
    $zip->addFromString('docProps/app.xml', $decl . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>Licitadorapp</Application><Slides>' . count($laminas) . '</Slides></Properties>');

    $sldIds = '';
    $presRels = '<Relationship Id="rId1" Type="' . $rel . '/slideMaster" Target="slideMasters/slideMaster1.xml"/>';
    foreach ($laminas as $i => $_) {
        $sldIds .= '<p:sldId id="' . (256 + $i) . '" r:id="rId' . ($i + 2) . '"/>';
        $presRels .= '<Relationship Id="rId' . ($i + 2) . '" Type="' . $rel . '/slide" Target="slides/slide' . ($i + 1) . '.xml"/>';
    }
    $presRels .= '<Relationship Id="rId' . (count($laminas) + 2) . '" Type="' . $rel . '/theme" Target="theme/theme1.xml"/>';
    $zip->addFromString('ppt/presentation.xml', $decl . '<p:presentation ' . $ns . ' saveSubsetFonts="1"><p:sldMasterIdLst><p:sldMasterId id="2147483648" r:id="rId1"/></p:sldMasterIdLst>'
        . '<p:sldIdLst>' . $sldIds . '</p:sldIdLst><p:sldSz cx="12192000" cy="6858000"/><p:notesSz cx="6858000" cy="9144000"/></p:presentation>');
    $zip->addFromString('ppt/_rels/presentation.xml.rels', $decl . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $presRels . '</Relationships>');

    $zip->addFromString('ppt/slideMasters/slideMaster1.xml', $decl . '<p:sldMaster ' . $ns . '><p:cSld><p:bg><p:bgPr><a:solidFill><a:srgbClr val="FFFFFF"/></a:solidFill><a:effectLst/></p:bgPr></p:bg><p:spTree>' . $arbol . '</p:spTree></p:cSld>'
        . '<p:clrMap bg1="lt1" tx1="dk1" bg2="lt2" tx2="dk2" accent1="accent1" accent2="accent2" accent3="accent3" accent4="accent4" accent5="accent5" accent6="accent6" hlink="hlink" folHlink="folHlink"/>'
        . '<p:sldLayoutIdLst><p:sldLayoutId id="2147483649" r:id="rId1"/></p:sldLayoutIdLst><p:txStyles><p:titleStyle/><p:bodyStyle/><p:otherStyle/></p:txStyles></p:sldMaster>');
    $zip->addFromString('ppt/slideMasters/_rels/slideMaster1.xml.rels', $decl . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="' . $rel . '/slideLayout" Target="../slideLayouts/slideLayout1.xml"/><Relationship Id="rId2" Type="' . $rel . '/theme" Target="../theme/theme1.xml"/></Relationships>');
    $zip->addFromString('ppt/slideLayouts/slideLayout1.xml', $decl . '<p:sldLayout ' . $ns . ' type="blank" preserve="1"><p:cSld name="En blanco"><p:spTree>' . $arbol . '</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sldLayout>');
    $zip->addFromString('ppt/slideLayouts/_rels/slideLayout1.xml.rels', $decl . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . $rel . '/slideMaster" Target="../slideMasters/slideMaster1.xml"/></Relationships>');
    $zip->addFromString('ppt/theme/theme1.xml', $decl . temaPptx());

    $mediaUsada = [];
    foreach ($laminas as $i => $lam) {
        $zip->addFromString('ppt/slides/slide' . ($i + 1) . '.xml', $decl . '<p:sld ' . $ns . '><p:cSld><p:spTree>' . $arbol . implode('', $lam['formas']) . '</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sld>');
        $r = '<Relationship Id="rId1" Type="' . $rel . '/slideLayout" Target="../slideLayouts/slideLayout1.xml"/>';
        foreach ($lam['imagenes'] as $rid => $clave) {
            $r .= '<Relationship Id="' . $rid . '" Type="' . $rel . '/image" Target="../media/' . $clave . '.png"/>';
            $mediaUsada[$clave] = true;
        }
        $zip->addFromString('ppt/slides/_rels/slide' . ($i + 1) . '.xml.rels', $decl . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $r . '</Relationships>');
    }
    foreach (array_keys($mediaUsada) as $clave) {
        $ruta = $meta['media'][$clave] ?? null;
        if ($ruta === null || !is_file($ruta)) {
            throw new RuntimeException('Falta la imagen de marca: ' . $clave);
        }
        $zip->addFile($ruta, 'ppt/media/' . $clave . '.png');
    }
    $zip->close();
    $bin = (string) file_get_contents($tmp);
    @unlink($tmp);
    return $bin;
}

/** Tema con la paleta de marca (accent1 azul, accent2 naranja) y Calibri. */
function temaPptx(): string
{
    $estilo = '<a:solidFill><a:schemeClr val="phClr"/></a:solidFill>';
    $ln = '<a:ln w="9525"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln>';
    return '<a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" name="Licitadorapp"><a:themeElements>'
        . '<a:clrScheme name="Licitadorapp"><a:dk1><a:srgbClr val="' . PPTX_TINTA . '"/></a:dk1><a:lt1><a:srgbClr val="FFFFFF"/></a:lt1><a:dk2><a:srgbClr val="' . PPTX_BANDA . '"/></a:dk2>'
        . '<a:lt2><a:srgbClr val="' . PPTX_LIENZO . '"/></a:lt2><a:accent1><a:srgbClr val="' . PPTX_AZUL . '"/></a:accent1><a:accent2><a:srgbClr val="' . PPTX_NARANJA . '"/></a:accent2>'
        . '<a:accent3><a:srgbClr val="' . PPTX_AZUL_OSC . '"/></a:accent3><a:accent4><a:srgbClr val="' . PPTX_VERDE . '"/></a:accent4><a:accent5><a:srgbClr val="' . PPTX_AMBAR . '"/></a:accent5>'
        . '<a:accent6><a:srgbClr val="' . PPTX_ROJO . '"/></a:accent6><a:hlink><a:srgbClr val="' . PPTX_AZUL . '"/></a:hlink><a:folHlink><a:srgbClr val="' . PPTX_AZUL_OSC . '"/></a:folHlink></a:clrScheme>'
        . '<a:fontScheme name="Licitadorapp"><a:majorFont><a:latin typeface="Calibri"/><a:ea typeface=""/><a:cs typeface=""/></a:majorFont><a:minorFont><a:latin typeface="Calibri"/><a:ea typeface=""/><a:cs typeface=""/></a:minorFont></a:fontScheme>'
        . '<a:fmtScheme name="Licitadorapp"><a:fillStyleLst>' . str_repeat($estilo, 3) . '</a:fillStyleLst><a:lnStyleLst>' . str_repeat($ln, 3) . '</a:lnStyleLst>'
        . '<a:effectStyleLst>' . str_repeat('<a:effectStyle><a:effectLst/></a:effectStyle>', 3) . '</a:effectStyleLst><a:bgFillStyleLst>' . str_repeat($estilo, 3) . '</a:bgFillStyleLst></a:fmtScheme>'
        . '</a:themeElements><a:objectDefaults/><a:extraClrSchemeLst/></a:theme>';
}
