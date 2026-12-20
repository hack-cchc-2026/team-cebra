<?php
/**
 * Piezas visuales de las páginas de inteligencia de mercado (compradores, competidores, contratos por vencer).
 * Se cargan después de vistas.php y de inteligencia.php.
 */

require_once __DIR__ . '/busqueda_panel.php';

/** Barra horizontal proporcional al máximo de la tabla, con su etiqueta al lado. */
function barraRelativa(float $valor, float $maximo, string $etiqueta): string
{
    $ancho = $maximo > 0 ? max(2, (int) round(100 * $valor / $maximo)) : 0;
    return '<span class="barra-rel"><span class="barra-rel-pista"><span style="width:' . $ancho . '%"></span></span><span class="barra-rel-txt">' . e($etiqueta) . '</span></span>';
}

/** Barras verticales: [rótulo => valor]; $formato da el texto del valor. */
function graficoBarras(array $datos, callable $formato, string $etiqueta): string
{
    $max = $datos ? max(array_map('floatval', $datos)) : 0;
    $html = '<div class="grafico-barras" role="img" aria-label="' . e($etiqueta) . '">';
    foreach ($datos as $rotulo => $valor) {
        $alto = $max > 0 ? max(3, (int) round(100 * $valor / $max)) : 0;
        $html .= '<span class="grafico-col" title="' . e($rotulo . ': ' . $formato($valor)) . '"><span class="grafico-valor">' . ($valor > 0 ? e($formato($valor)) : '') . '</span>'
            . '<span class="grafico-barra"><span style="height:' . ($valor > 0 ? $alto : 0) . '%"></span></span><span class="grafico-rotulo">' . e((string) $rotulo) . '</span></span>';
    }
    return $html . '</div>';
}

/** Dos escalas independientes, desde cero: monto adjudicado y cantidad anual de licitaciones. */
function graficoGastoComprador(array $anios): string
{
    if (!$anios) {
        return '<p class="suave">Sin licitaciones de tu rubro en el período.</p>';
    }
    $maxMonto = max(1, max(array_column($anios, 'monto')) * 1.2);
    $maxCantidad = max(4, ceil(max(array_column($anios, 'n')) / 4) * 4);
    $paso = 440 / count($anios);
    $puntos = [];
    $barras = $etiquetas = $filas = '';
    $html = '<figure class="comprador-gasto"><figcaption class="comprador-leyenda"><span>Monto adjudicado (CLP)</span><span>N.º de licitaciones</span></figcaption>'
        . '<svg viewBox="0 0 580 265" role="img" aria-label="Gasto y licitaciones por año. Cifras exactas disponibles en Ver datos del gráfico.">';
    for ($i = 0; $i <= 4; $i++) {
        $y = 215 - $i * 45;
        $html .= '<path d="M75 ' . $y . 'H515" class="gasto-guia"/>'
            . '<text x="65" y="' . ($y + 4) . '" text-anchor="end" class="gasto-eje">' . e(montoCorto($maxMonto * $i / 4)) . '</text>'
            . '<text x="530" y="' . ($y + 4) . '" class="gasto-eje">' . (int) ($maxCantidad * $i / 4) . '</text>';
    }
    foreach (array_values($anios) as $i => $a) {
        $monto = max(0, (float) $a['monto']);
        $cantidad = max(0, (int) $a['n']);
        $x = 75 + $paso * ($i + .5);
        $alto = 180 * $monto / $maxMonto;
        $y = 215 - 180 * $cantidad / $maxCantidad;
        $ancho = min(54, $paso * .42);
        $puntos[] = $x . ',' . $y;
        $barras .= '<rect x="' . ($x - $ancho / 2) . '" y="' . (215 - $alto) . '" width="' . $ancho . '" height="' . $alto . '" rx="3" class="gasto-barra"><title>'
            . e($a['anio'] . ': ' . montoCorto($monto)) . '</title></rect>'
            . '<text x="' . $x . '" y="' . (205 - $alto) . '" text-anchor="middle" class="gasto-monto">' . e(montoCorto($monto)) . '</text>'
            . '<text x="' . $x . '" y="244" text-anchor="middle" class="gasto-eje">' . e((string) $a['anio']) . '</text>';
        $etiquetas .= '<circle cx="' . $x . '" cy="' . $y . '" r="4" class="gasto-punto"/>'
            . '<rect x="' . ($x - 15) . '" y="' . ($y - 26) . '" width="30" height="19" rx="5" class="gasto-cantidad-fondo"/>'
            . '<text x="' . $x . '" y="' . ($y - 12) . '" text-anchor="middle" class="gasto-cantidad">' . $cantidad . '</text>';
        $filas .= '<tr><th scope="row">' . e((string) $a['anio']) . '</th><td>$' . number_format($monto, 0, ',', '.') . '</td><td>' . $cantidad . '</td></tr>';
    }
    return $html . $barras . '<polyline points="' . implode(' ', $puntos) . '" class="gasto-linea"/>' . $etiquetas . '</svg>'
        . '<details class="comprador-datos-grafico"><summary>Ver datos del gráfico</summary><div class="tabla-env"><table><caption class="sr">Gasto y licitaciones por año</caption>'
        . '<thead><tr><th scope="col">Año</th><th scope="col">Monto adjudicado (CLP)</th><th scope="col">Licitaciones</th></tr></thead><tbody>' . $filas . '</tbody></table></div></details></figure>';
}

/** Monto compacto o guion. */
function montoONada(?float $v): string
{
    return $v ? montoCorto($v) : '—';
}

/**
 * Texto relativo del fin del contrato, que es una FECHA ESTIMADA (adjudicación + duración declarada), no un dato
 * oficial de término: "en 3 meses", "en 12 días", "fin estimado hace 20 días". El pasado se rotula como estimado
 * para no afirmar un vencimiento que puede no haber ocurrido (prórrogas, renovación tácita, duración imprecisa).
 */
function textoFinContrato(string $fin): string
{
    $dias = (int) round((strtotime(substr($fin, 0, 10)) - strtotime('today')) / 86400);
    return match (true) {
        $dias < 0 => 'fin estimado hace ' . abs($dias) . (abs($dias) === 1 ? ' día' : ' días'),
        $dias === 0 => 'fin estimado hoy',
        $dias < 60 => "en $dias " . ($dias === 1 ? 'día' : 'días'),
        default => 'en ' . (int) round($dias / 30.44) . ' meses',
    };
}

/** Duración en meses legible: "24 meses", "3 meses", "6 semanas". */
function textoDuracion(?float $meses): string
{
    if ($meses === null) {
        return 's/i';
    }
    return $meses >= 1 ? (int) round($meses) . ((int) round($meses) === 1 ? ' mes' : ' meses') : (int) round($meses * 30.44 / 7) . ' semanas';
}

/** Aviso cuando el mercado de la cuenta no está calculado o quedó desactualizado por un cambio de perfil. */
function avisoEstadoMercado(?array $estado): string
{
    if ($estado !== null && !$estado['desactualizado']) {
        return '';
    }
    $texto = $estado === null
        ? '<strong>Todavía no calculamos tu mercado.</strong> Se arma con las licitaciones históricas de tu rubro (36 meses) y se actualiza después de cada carga de ChileCompra.'
        : '<strong>Estamos recalculando tu mercado con el perfil nuevo.</strong> Toma un par de minutos; mientras tanto ves lo del perfil anterior.';
    return '<div class="aviso alerta">' . icono('info', 18) . '<div>' . $texto . '</div></div>';
}

/** Enlace a la ficha de un comprador (organismo). */
function enlaceComprador(?string $codigo, ?string $nombre): string
{
    $texto = e(nombrePropio($nombre ?? 's/i'));
    return $texto;
}

/** Select de región: las del mercado, de norte a sur y con su nombre corto. */
function selectorRegion(array $regiones, string $elegida): string
{
    usort($regiones, static fn (string $a, string $b): int => etiquetaRegion($a)[1] <=> etiquetaRegion($b)[1] ?: strcmp($a, $b));
    $html = '<select name="region" aria-label="Región"><option value="">Todas las regiones</option>';
    foreach ($regiones as $r) {
        $html .= '<option value="' . e($r) . '"' . ($r === $elegida ? ' selected' : '') . '>' . e(etiquetaRegion($r)[0]) . '</option>';
    }
    return $html . '</select>';
}

/** Select de tipo de comprador: solo los tipos presentes en el mercado, con cuántos organismos hay de cada uno. */
function selectorTipoComprador(array $tipos, string $elegido): string
{
    $html = '<select name="tipo" aria-label="Tipo de comprador"><option value="">Todos los compradores</option>';
    foreach ($tipos as $t => $cuantos) {
        $html .= '<option value="' . e($t) . '"' . ($t === $elegido ? ' selected' : '') . '>'
            . e(TIPOS_COMPRADOR[$t] . ' (' . number_format($cuantos, 0, ',', '.') . ')') . '</option>';
    }
    return $html . '</select>';
}

/** Opciones de región para campoFiltro(): las del mercado, de norte a sur y con su nombre corto. */
function opcionesRegion(array $regiones): array
{
    usort($regiones, static fn (string $a, string $b): int => etiquetaRegion($a)[1] <=> etiquetaRegion($b)[1] ?: strcmp($a, $b));
    $opciones = ['' => 'Todas las regiones'];
    foreach ($regiones as $r) {
        $opciones[$r] = etiquetaRegion($r)[0];
    }
    return $opciones;
}

/** Opciones de tipo de comprador para campoFiltro(), con cuántos organismos hay de cada uno. */
function opcionesTipoComprador(array $tipos): array
{
    $opciones = ['' => 'Todos los compradores'];
    foreach ($tipos as $t => $cuantos) {
        $opciones[$t] = TIPOS_COMPRADOR[$t] . ' (' . number_format($cuantos, 0, ',', '.') . ')';
    }
    return $opciones;
}

/** Enlace a la ficha de un competidor (proveedor). */
function enlaceCompetidor(?int $id, ?string $nombre): string
{
    $texto = e(nombrePropio($nombre ?? 's/i'));
    return $id ? '<a href="competidor.php?id=' . $id . '">' . $texto . '</a>' : $texto;
}

/**
 * Paginación numerada estilo Google: Anterior · 1 … 4 5 [6] 7 8 … 184 · Siguiente. Siempre muestra la primera y
 * la última página y dos a cada lado de la actual; los saltos se marcan con "…". Enlaces construidos por $url(p).
 */
function paginacionSimple(int $pagina, int $paginas, callable $url): string
{
    if ($paginas <= 1) {
        return '';
    }
    $numeros = array_unique(array_filter([1, ...range($pagina - 2, $pagina + 2), $paginas], static fn (int $p): bool => $p >= 1 && $p <= $paginas));
    sort($numeros);
    $fmt = static fn (int $p): string => number_format($p, 0, ',', '.');
    $html = '<nav class="paginacion" aria-label="Paginación"><span class="paginacion-info">Página ' . $fmt($pagina) . ' de ' . $fmt($paginas) . '</span><span class="paginas">';
    $html .= $pagina > 1
        ? '<a class="pagina-paso" href="' . e($url($pagina - 1)) . '" rel="prev" aria-label="Página anterior">' . icono('atras', 15) . '<span class="pagina-rotulo">Anterior</span></a>'
        : '<span class="pagina-paso inactiva" aria-hidden="true">' . icono('atras', 15) . '<span class="pagina-rotulo">Anterior</span></span>';
    $anterior = 0;
    foreach ($numeros as $p) {
        if ($p - $anterior > 1) {
            $html .= '<span class="pagina-salto" aria-hidden="true">…</span>';
        }
        $html .= $p === $pagina
            ? '<span class="pagina actual" aria-current="page">' . $fmt($p) . '</span>'
            : '<a class="pagina" href="' . e($url($p)) . '" aria-label="Página ' . $p . '">' . $fmt($p) . '</a>';
        $anterior = $p;
    }
    $html .= $pagina < $paginas
        ? '<a class="pagina-paso" href="' . e($url($pagina + 1)) . '" rel="next" aria-label="Página siguiente"><span class="pagina-rotulo">Siguiente</span>' . icono('flecha', 15) . '</a>'
        : '<span class="pagina-paso inactiva" aria-hidden="true"><span class="pagina-rotulo">Siguiente</span>' . icono('flecha', 15) . '</span>';
    return $html . '</span></nav>';
}
