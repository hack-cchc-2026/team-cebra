<?php
/**
 * Piezas del buscador protagonista (Buscar licitaciones y Buscar Compras Ágiles): selector de alcance, sugerencias para
 * empezar y filtros como pastillas. Requiere vistas.php.
 *
 *   <form class="hero-busqueda" id="form-busqueda" data-autoenvio …>
 *     alcanceBusqueda('licitaciones', $q) · campo grande · sugerenciasBusqueda(…) · <div class="filtros-barra">pastillaSelect(…)</div>
 *   </form>
 */

/** Alcances del buscador: [rótulo, página, ícono]. */
const ALCANCES_BUSQUEDA = [
    'licitaciones' => ['Licitaciones', 'buscar.php', 'lupa'],
    'compra_agil' => ['Compras Ágiles', 'compra_agil_buscar.php', 'rayo'],
];

/**
 * Selector de alcance: cambia de buscador conservando lo escrito. $abiertasOtros = [alcance => n] muestra, en el otro
 * alcance, cuántas abiertas hay con el mismo texto (así nadie se pierde las Compras Ágiles de lo que busca).
 */
function alcanceBusqueda(string $actual, string $q, array $abiertasOtros = []): string
{
    $html = '<nav class="alcance" aria-label="Qué quieres buscar">';
    foreach (ALCANCES_BUSQUEDA as $clave => [$rotulo, $pagina, $ico]) {
        $url = $pagina . ($q !== '' ? '?' . http_build_query(['q' => $q]) : '');
        $n = $clave !== $actual ? ($abiertasOtros[$clave] ?? null) : null;
        $html .= '<a href="' . e($url) . '"' . ($clave === $actual ? ' aria-current="page"' : '')
            . ($n ? ' title="' . e(number_format($n, 0, ',', '.') . ' abiertas con «' . $q . '»') . '"' : '') . '>' . icono($ico, 16) . e($rotulo)
            . ($n ? '<span class="alcance-n">' . e(number_format($n, 0, ',', '.')) . '</span>' : '') . '</a>';
    }
    return $html . '</nav>';
}

/** Hasta $max servicios del perfil, cortos (una o dos palabras) y sin repetir temas, para sugerir la primera búsqueda. */
function sugerenciasDePerfil(?array $perfil, int $max = 6): array
{
    $palabras = static fn (string $t): int => count(preg_split('/\s+/u', trim($t)));
    $candidatos = array_values(array_filter(array_map('strval', $perfil['servicios'] ?? []),
        static fn (string $t): bool => mb_strlen($t) >= 4 && $palabras($t) <= 2));
    usort($candidatos, static fn (string $a, string $b): int => $palabras($a) <=> $palabras($b));
    $elegidos = [];
    foreach ($candidatos as $t) {
        $n = normalizarTexto($t);
        foreach ($elegidos as $otro) {
            $o = normalizarTexto($otro);
            if (str_contains($n, $o) || str_contains($o, $n)) {
                continue 2;
            }
        }
        $elegidos[] = $t;
        if (count($elegidos) >= $max) {
            break;
        }
    }
    return $elegidos;
}

/**
 * Sugerencias para empezar: las búsquedas recientes (las completa panel.js desde el navegador, sin guardarlas en el
 * servidor) y lo que vende la empresa según su perfil.
 */
function sugerenciasBusqueda(string $alcance, string $pagina, array $terminos): string
{
    $html = '<div class="sugerencias" data-recientes="' . e($alcance) . '" data-pagina="' . e($pagina) . '">'
        . '<div class="sugerencias-fila" data-fila-recientes hidden></div>';
    if ($terminos) {
        $html .= '<div class="sugerencias-fila"><span class="sugerencias-rotulo">Prueba con lo que vendes:</span>';
        foreach ($terminos as $t) {
            $html .= '<a class="sugerencia" href="' . e($pagina . '?' . http_build_query(['q' => $t])) . '">' . e($t) . '</a>';
        }
        $html .= '</div>';
    }
    return $html . '</div>';
}

/**
 * Filtro como pastilla (rótulo y lista en una sola pieza compacta). Se resalta cuando no está en su primera opción
 * ("cualquiera"); $atributos se agregan al select (p. ej. form y data-enviar para un control fuera del formulario).
 */
function pastillaSelect(string $nombre, string $rotulo, array $opciones, string $elegido, array $atributos = [], bool $resaltar = true): string
{
    $activa = $resaltar && $elegido !== '' && $elegido !== (string) array_key_first($opciones);
    $html = '<label class="pastilla' . ($activa ? ' activa' : '') . '"><span>' . e($rotulo) . '</span><select name="' . e($nombre) . '"';
    foreach ($atributos as $k => $v) {
        $html .= ' ' . e($k) . '="' . e($v) . '"';
    }
    $html .= '>';
    foreach ($opciones as $valor => $texto) {
        $html .= '<option value="' . e((string) $valor) . '"' . ((string) $valor === $elegido ? ' selected' : '') . '>' . e($texto) . '</option>';
    }
    return $html . '</select></label>';
}
