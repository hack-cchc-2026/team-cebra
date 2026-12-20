<?php
/**
 * HTML de la propuesta comercial (incremento 8): el mismo render para la vista del panel y para el enlace en vivo
 * público. Solo lee la ESTRUCTURA guardada de una versión (oferta_propuesta_versiones.estructura): no consulta otras
 * tablas, así que el enlace público no puede filtrar nada fuera de la propuesta. Requiere e() (config/web.php).
 * Estilos: public/assets/propuesta-vivo.css (paleta de docs/paleta-marca.md).
 */

require_once __DIR__ . '/propuesta_comercial.php';

/** Escapa, o '—' si vacío. */
function pcTexto(mixed $v): string
{
    return $v === null || $v === '' ? '—' : e((string) $v);
}

/** Fuente citada: enlace si hay URL (rel noopener noreferrer, nueva pestaña). */
function pcFuente(array $ev): string
{
    $txt = e(preg_replace('/ — https?:.*$/u', '', (string) $ev['fuente']));
    $url = $ev['fuente_url'] ?? null;
    return '<small class="pc-fuente">Fuente: ' . ($url ? '<a href="' . e($url) . '" target="_blank" rel="noopener noreferrer nofollow">' . $txt . '</a>' : $txt)
        . (!empty($ev['es_demo']) ? ' <span class="pc-demo-chip">ficticio · demo</span>' : '') . '</small>';
}

function pcEvidencia(array $ev, bool $conCita = true): string
{
    $h = '<li class="pc-ev"><strong>' . e($ev['titulo']) . '</strong>' . ($ev['anio'] ? ' <span class="pc-anio">' . (int) $ev['anio'] . '</span>' : '');
    if (!empty($ev['entidad'])) {
        $h .= ' <span class="pc-entidad">' . e($ev['entidad']) . '</span>';
    }
    if (!empty($ev['detalle'])) {
        $h .= '<p>' . e($ev['detalle']) . '</p>';
    }
    if (!empty($ev['calza_por'])) {
        $h .= '<p class="pc-calza">Calza por: ' . e(implode(' · ', $ev['calza_por'])) . '</p>';
    }
    if ($conCita && !empty($ev['cita'])) {
        $h .= '<blockquote>«' . e(mb_strimwidth((string) $ev['cita'], 0, 420, '…')) . '»</blockquote>';
    }
    return $h . pcFuente($ev) . '</li>';
}

function pcCifra(array $t, string $moneda): string
{
    $clase = 'pc-cifra estado-' . e($t['estado']);
    $val = $t['valor'] === null ? '<span class="pc-faltante">Dato faltante</span>' : e(valorCostoTexto($t, $moneda));
    return '<span class="' . $clase . '">' . $val . '</span>';
}

/**
 * Render completo. $o: version (int), estado (clave de ESTADOS_PROPUESTA), aprobada_version (?int), publica (bool),
 * empresa (nombre a mostrar), logo_url (logo Licitadorapp).
 */
function htmlPropuestaComercial(array $e, array $o): string
{
    $e = asegurarRedaccion($e);
    $l = $e['licitacion'];
    $c = $e['costos'];
    $moneda = $c['moneda'] ?? 'CLP';
    $esAprobada = ($o['estado'] ?? '') === 'aprobada' && ($o['aprobada_version'] ?? null) === ($o['version'] ?? null);
    // Incremento 10: modo de la pieza — borrador (Fase 1), maqueta (Fase 2, sobria, para validar) o final (Fase 3, KV oficial).
    $modo = $o['modo'] ?? 'borrador';
    $empresa = $e['empresa']['nombre'] ?? 'La empresa';
    $h = '<article class="pc pc-modo-' . e($modo) . '">';

    // ---------------------------------------------------------------- portada
    $h .= '<section class="pc-lamina pc-portada" aria-label="Portada"><div class="pc-portada-marca">';
    if (!empty($o['logo_url'])) {
        $h .= '<img src="' . e($o['logo_url']) . '" alt="Licitadorapp" class="pc-logo" width="2172" height="724">';
    }
    $h .= '</div><p class="pc-sobretitulo">Propuesta comercial · ' . e($l['codigo']) . '</p><h1>' . e(tituloPc((string) $l['nombre'])) . '</h1>'
        . '<p class="pc-para">' . e($l['organismo'] ?? '') . (($ubic = geoUbicacionTexto($l['comuna'] ?? null, $l['region'] ?? null, true)) !== '' ? ' · ' . e($ubic) : '') . '</p>'
        . '<p class="pc-de">Presenta: <strong>' . e($empresa) . '</strong></p>'
        . '<div class="pc-sellos"><span class="pc-sello ' . ($esAprobada || $modo === 'final' ? 'ok' : 'borrador') . '">'
        . match ($modo) { 'final' => 'Versión final', 'maqueta' => 'MAQUETA · para validar', default => $esAprobada ? 'Versión aprobada' : 'BORRADOR · sin aprobar' } . '</span>'
        . '<span class="pc-sello">v' . (int) ($o['version'] ?? 0) . '</span>'
        . (!empty($o['fase']) ? '<span class="pc-sello pc-sello-fase">' . e($o['fase']) . '</span>' : '')
        . '<span class="pc-sello">Generado ' . e(date('d-m-Y', strtotime((string) $e['generado_at']))) . '</span></div>';
    if (!empty($o['validada'])) {
        $h .= '<p class="pc-validada">' . e($o['validada']) . '</p>';
    }
    if (!$esAprobada && $modo !== 'final') {
        $h .= '<p class="pc-aviso">' . e($e['aviso']) . '</p>';
    }
    if (!empty($e['demo'])) {
        $h .= '<p class="pc-aviso pc-aviso-demo"><strong>Empresa ficticia, datos de demostración.</strong> La historia, obras, certificaciones y cifras de la empresa son inventadas para mostrar la funcionalidad: no describen una empresa real.</p>';
    }
    $h .= '</section>';

    // ---------------------------------------------------------------- resumen ejecutivo (redacción, incremento 10)
    $red = $e['redaccion'];
    $h .= '<section class="pc-lamina pc-resumen" aria-labelledby="pc-res"><p class="pc-titulo-propuesta">' . e($red['titulo']) . '</p>'
        . '<h2 id="pc-res">Resumen ejecutivo</h2><p class="pc-desc">' . e($red['resumen']) . '</p>'
        . '<h3>Propuesta de valor</h3><ul class="pc-lista pc-valor">' . implode('', array_map(static fn (string $x): string => '<li>' . e($x) . '</li>', $red['propuesta_valor'])) . '</ul>'
        . '<h3>Enfoque</h3><p class="pc-desc">' . e($red['enfoque']) . '</p><h3>Alcance</h3><p class="pc-desc">' . e($red['alcance']) . '</p></section>';

    // ---------------------------------------------------------------- empresa e historia
    $emp = $e['empresa'];
    $h .= '<section class="pc-lamina" aria-labelledby="pc-quien"><h2 id="pc-quien"><span>1</span>Quién es ' . e($empresa) . '</h2>';
    if (!$emp['historia'] && !$emp['tamano'] && !$emp['lineas_negocio']) {
        $h .= '<p class="pc-faltante-bloque">Sin contexto de empresa cargado (historia, tamaño, líneas de negocio). Dato faltante: no se rellena.</p>';
    } else {
        $h .= '<ul class="pc-evs">' . implode('', array_map(static fn (array $x): string => pcEvidencia($x), $emp['historia'])) . '</ul>';
        if ($emp['tamano'] || $emp['cobertura']) {
            $h .= '<h3>Tamaño, capacidad y cobertura</h3><ul class="pc-datos">';
            foreach (array_merge($emp['tamano'], $emp['cobertura']) as $x) {
                $h .= '<li><strong>' . e($x['titulo']) . '</strong>' . pcFuente($x) . '</li>';
            }
            $h .= '</ul>';
        }
        if ($emp['lineas_negocio']) {
            $h .= '<h3>Líneas de negocio</h3><ul class="pc-datos">';
            foreach ($emp['lineas_negocio'] as $x) {
                $h .= '<li><strong>' . e($x['titulo']) . '</strong>' . ($x['detalle'] ? '<p>' . e($x['detalle']) . '</p>' : '') . pcFuente($x) . '</li>';
            }
            $h .= '</ul>';
        }
        if ($emp['hitos']) {
            $h .= '<h3>Hitos</h3><ol class="pc-linea">';
            foreach ($emp['hitos'] as $x) {
                $h .= '<li><span class="pc-anio">' . ($x['anio'] ? (int) $x['anio'] : '—') . '</span><span>' . e($x['titulo']) . pcFuente($x) . '</span></li>';
            }
            $h .= '</ol>';
        }
    }
    $h .= '</section>';

    // ---------------------------------------------------------------- experiencia que calza
    $h .= '<section class="pc-lamina" aria-labelledby="pc-exp"><h2 id="pc-exp"><span>2</span>Experiencia y logros que calzan con esta licitación</h2>';
    if (!$e['experiencia_calza'] && !$e['certificaciones_calzan']) {
        $h .= '<p class="pc-faltante-bloque">No hay experiencia en el contexto de la empresa que calce con lo que pide esta licitación. Completa el contexto con obras de este tipo (con su fuente).</p>';
    } else {
        $h .= '<ul class="pc-evs">' . implode('', array_map(static fn (array $x): string => pcEvidencia($x), $e['experiencia_calza'])) . '</ul>';
        if ($e['certificaciones_calzan']) {
            $h .= '<h3>Certificaciones y reconocimientos pertinentes</h3><ul class="pc-evs">' . implode('', array_map(static fn (array $x): string => pcEvidencia($x, false), $e['certificaciones_calzan'])) . '</ul>';
        }
    }
    $h .= '</section>';

    // ---------------------------------------------------------------- entendimiento del encargo
    $en = $e['entendimiento'];
    $h .= '<section class="pc-lamina" aria-labelledby="pc-ent"><h2 id="pc-ent"><span>3</span>Entendimiento del encargo</h2>';
    $h .= '<dl class="pc-ficha"><div><dt>Mandante</dt><dd>' . pcTexto($l['organismo']) . '</dd></div><div><dt>Ubicación</dt><dd>' . pcTexto(geoUbicacionTexto($l['comuna'] ?? null, $l['region'] ?? null, true)) . '</dd></div>'
        . '<div><dt>Monto estimado</dt><dd>' . ($l['monto_estimado'] !== null ? e(montoBorrador((string) $l['monto_estimado'], $l['moneda'] ?: 'CLP')) : '<span class="pc-faltante">No publicado</span>') . '</dd></div>'
        . '<div><dt>Cierre de ofertas</dt><dd>' . ($l['fecha_cierre'] ? e(date('d-m-Y H:i', strtotime((string) $l['fecha_cierre']))) : '—') . '</dd></div></dl>';
    $h .= $en['descripcion'] ? '<p class="pc-desc">' . nl2br(e($en['descripcion'])) . '</p><small class="pc-fuente">Fuente: ' . e($en['fuente']) . '</small>'
        : '<p class="pc-faltante-bloque">La licitación no publica descripción.</p>';
    if ($en['requisitos']) {
        $h .= '<h3>Requisitos de las bases</h3><ul class="pc-req">';
        foreach ($en['requisitos'] as $r) {
            $h .= '<li class="req-' . e($r['estado']) . '"><span class="pc-check" aria-hidden="true">' . ($r['estado'] === 'listo' ? '✓' : '○') . '</span>' . e($red['titulo'])
                . ($r['excluyente'] ? ' <span class="pc-chip">excluyente</span>' : '') . ' <span class="pc-chip suave">' . e(ESTADOS_ITEM_OFERTA[$r['estado']] ?? $r['estado']) . '</span></li>';
        }
        $h .= '</ul>';
    }
    $h .= '</section>';

    // ---------------------------------------------------------------- criterios
    $h .= '<section class="pc-lamina" aria-labelledby="pc-crit"><h2 id="pc-crit"><span>4</span>Cómo respondemos a los criterios de evaluación</h2>';
    if (!$e['criterios']) {
        $h .= '<p class="pc-faltante-bloque">La carpeta no tiene criterios de evaluación cargados: dato faltante.</p>';
    }
    foreach ($e['criterios'] as $cr) {
        $pond = $cr['ponderacion'] !== null ? rtrim(rtrim(number_format((float) $cr['ponderacion'], 2, ',', ''), '0'), ',') . ' %' : 's/p';
        $h .= '<div class="pc-criterio fuerza-' . e($cr['fuerza']) . '"><div class="pc-criterio-cab"><strong>' . e($cr['criterio']) . '</strong><span class="pc-pond">' . e($pond) . '</span></div>'
            . '<p class="pc-fuerza">' . e(['fuerte' => 'Evidencia sólida', 'media' => 'Evidencia parcial', 'sin_evidencia' => 'Sin evidencia'][$cr['fuerza']] ?? '') . ' · ' . e($cr['familia_nombre']) . '</p>'
            . '<p>' . e($cr['argumento']) . '</p>';
        if ($cr['evidencias']) {
            $h .= '<details><summary>Evidencia citada (' . count($cr['evidencias']) . ')</summary><ul class="pc-evs">' . implode('', array_map(static fn (array $x): string => pcEvidencia($x), $cr['evidencias'])) . '</ul></details>';
        }
        foreach ($cr['faltantes'] as $f) {
            $h .= '<p class="pc-falta">Falta: ' . e($f) . '</p>';
        }
        $h .= '<small class="pc-fuente">Criterio: ' . e($cr['fuente_criterio']) . '</small></div>';
    }
    $h .= '</section>';

    // ---------------------------------------------------------------- propuesta técnica
    $h .= '<section class="pc-lamina" aria-labelledby="pc-tec"><h2 id="pc-tec"><span>5</span>Propuesta técnica (resumen)</h2>';
    $t = $e['propuesta_tecnica'];
    $h .= $t ? ($t['titulo'] ? '<h3>' . e($t['titulo']) . '</h3>' : '') . '<p class="pc-desc">' . nl2br(e($t['resumen'])) . '</p><small class="pc-fuente">Fuente: ' . e($t['fuente']) . ' (' . e($t['rotulo']) . ')</small>'
        : '<p class="pc-faltante-bloque">No hay propuesta técnica redactada en la carpeta. Dato faltante.</p>';
    $h .= '</section>';

    // ---------------------------------------------------------------- costos
    $h .= '<section class="pc-lamina" aria-labelledby="pc-cos"><h2 id="pc-cos"><span>6</span>Resumen de costos</h2>';
    $h .= '<p class="pc-origen">' . ($c['origen'] === 'presupuesto_xlsx' ? 'Cifras del presupuesto «' . e($c['presupuesto']['nombre'] ?? '') . '» (' . e($c['presupuesto_estado'] ?? '') . ').'
        : 'Sin presupuesto XLSX en la carpeta: se listan las líneas publicadas en ChileCompra, sin precios (no se inventan).') . '</p>';
    $h .= '<div class="pc-totales">';
    foreach (array_merge($c['totales'], $c['referencias']) as $x) {
        $h .= '<div class="pc-total"><span>' . e($x['concepto']) . '</span>' . pcCifra($x, $moneda) . '<small>' . e($x['fuente']) . '</small></div>';
    }
    $h .= '</div>';
    if ($c['lineas']) {
        $h .= '<details class="pc-partidas"' . (count($c['lineas']) <= 6 ? ' open' : '') . '><summary>Partidas (' . count($c['lineas']) . ')</summary><div class="pc-tabla-scroll"><table class="pc-tabla"><thead><tr><th>Ítem</th><th>Concepto</th><th>Unid.</th><th>Cant.</th><th>P. unitario</th><th>Total</th></tr></thead><tbody>';
        foreach ($c['lineas'] as $ln) {
            $h .= '<tr><td>' . pcTexto($ln['codigo']) . '</td><td>' . pcTexto($ln['concepto']) . ($ln['apu'] ? ' <span class="pc-chip">APU</span>' : '') . '</td><td>' . pcTexto($ln['unidad']) . '</td>'
                . '<td>' . ($ln['cantidad']['valor'] !== null ? e(rtrim(rtrim(number_format((float) $ln['cantidad']['valor'], 3, ',', '.'), '0'), ',')) : '<span class="pc-faltante">—</span>') . '</td>'
                . '<td>' . pcCifra($ln['precio_unitario'], $moneda) . '</td><td>' . pcCifra($ln['total'], $moneda) . '</td></tr>';
        }
        $h .= '</tbody></table></div><small class="pc-fuente">Fuente de cada fila: ' . e($c['lineas'][0]['cantidad']['fuente']) . ($c['origen'] === 'presupuesto_xlsx' ? ' (y siguientes)' : '') . '</small></details>';
    }
    if ($c['supuestos']) {
        $h .= '<h3>Supuestos</h3><ul class="pc-lista">' . implode('', array_map(static fn (string $x): string => '<li>' . e($x) . '</li>', $c['supuestos'])) . '</ul>';
    }
    $h .= '</section>';

    // ---------------------------------------------------------------- cierre
    $h .= '<section class="pc-lamina pc-cierre" aria-labelledby="pc-fin"><h2 id="pc-fin"><span>7</span>Cierre</h2>';
    $h .= '<p class="pc-cierre-frase">' . e($red['cierre']) . '</p>';
    $h .= '<h3>Próximos pasos</h3><ul class="pc-lista">' . implode('', array_map(static fn (string $x): string => '<li>' . e($x) . '</li>', $e['cierre']['proximos_pasos'])) . '</ul>';
    if ($e['faltantes']) {
        $h .= '<h3>Datos faltantes</h3><ul class="pc-lista pc-faltantes">' . implode('', array_map(static fn (string $x): string => '<li>' . e($x) . '</li>', $e['faltantes'])) . '</ul>';
    }
    $h .= '</section>';

    // ---------------------------------------------------------------- fuentes
    $h .= '<section class="pc-lamina pc-fuentes" aria-labelledby="pc-src"><h2 id="pc-src">Fuentes citadas</h2><ol>';
    foreach ($e['fuentes'] as $f) {
        $h .= '<li>' . ($f['url'] ? '<a href="' . e($f['url']) . '" target="_blank" rel="noopener noreferrer nofollow">' . e($f['titulo']) . '</a>' : e($f['titulo'])) . '</li>';
    }
    $h .= '</ol><p class="pc-pie">Hecho con Licitadorapp · regla ' . e($e['regla_version']) . '</p></section>';
    return $h . '</article>';
}

/** Título en minúsculas legibles si viene TODO EN MAYÚSCULAS (como publica ChileCompra). */
function tituloPc(string $t): string
{
    if ($t !== '' && mb_strtoupper($t) === $t) {
        $t = mb_strtoupper(mb_substr(mb_strtolower($t), 0, 1)) . mb_substr(mb_strtolower($t), 1);
    }
    return $t;
}
