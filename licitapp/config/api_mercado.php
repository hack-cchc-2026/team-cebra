<?php
/**
 * Piezas comunes de los endpoints de mercado (panorama.php, competencia.php, precios.php): filtros por texto
 * (región y tipo de comprador, como los escribiría una persona o un agente) y el aviso cuando el mercado de la cuenta
 * no está calculado. Las páginas del panel usan las mismas funciones de panorama.php y precios.php.
 */

require_once __DIR__ . '/inteligencia.php';
require_once __DIR__ . '/cuentas.php';
require_once __DIR__ . '/panorama.php';
require_once __DIR__ . '/precios.php';
require_once __DIR__ . '/geo_chile.php';

/**
 * Filtros desde la URL: region (cualquier redacción: "biobio", "RM", "Santiago", "VIII") y tipo_comprador (clave o parte del rótulo,
 * p. ej. "municipalidades"). Un valor que no calza con el mercado de la cuenta responde 400 con las opciones.
 */
function filtrosMercadoApi(int $accountId): array
{
    $opciones = opcionesMercado($accountId);
    $f = ['region' => '', 'tipo' => ''];
    $region = parametro('region');
    if ($region !== null) {
        // Primero por el catálogo oficial ("RM", "Santiago", "Metropolitana", "VIII", "Bío Bío"); si no es una región
        // conocida, por parte del nombre como antes.
        $cut = geoResolverRegion($region);
        $buscado = normalizarTexto($region);
        $calzan = array_values(array_filter($opciones['regiones'], static fn (string $r): bool => $cut !== null
            ? geoResolverRegion($r) === $cut : str_contains(normalizarTexto($r), $buscado)));
        if (count($calzan) !== 1) {
            jsonError(400, 'region_invalida', ($calzan ? 'La región es ambigua' : 'No hay licitaciones del rubro en esa región')
                . '. Opciones: ' . implode(', ', $calzan ?: $opciones['regiones']));
        }
        $f['region'] = $calzan[0];
    }
    $tipo = parametro('tipo_comprador');
    if ($tipo !== null) {
        $buscado = normalizarTexto($tipo);
        $calzan = array_values(array_filter(array_keys($opciones['tipos']),
            static fn (string $t): bool => $t === $tipo || str_contains(normalizarTexto(TIPOS_COMPRADOR[$t]), $buscado)));
        // "municipal" calza con Municipalidades y Corporaciones municipales: gana el rótulo que empieza así.
        $alInicio = array_values(array_filter($calzan, static fn (string $t): bool => str_starts_with(normalizarTexto(TIPOS_COMPRADOR[$t]), $buscado)));
        if (count($calzan) > 1 && count($alInicio) === 1) {
            $calzan = $alInicio;
        }
        if (count($calzan) !== 1) {
            jsonError(400, 'tipo_comprador_invalido', ($calzan ? 'El tipo de comprador es ambiguo' : 'Tipo de comprador desconocido')
                . '. Opciones: ' . implode(', ', array_map(static fn (string $t): string => TIPOS_COMPRADOR[$t], $calzan ?: array_keys($opciones['tipos']))));
        }
        $f['tipo'] = $calzan[0];
    }
    return $f;
}

/** Filtros aplicados, en texto legible, para devolverlos en la respuesta. */
function filtrosMercadoTexto(array $f): array
{
    return [
        'region' => $f['region'] !== '' ? $f['region'] : null,
        'tipo_comprador' => $f['tipo'] !== '' ? TIPOS_COMPRADOR[$f['tipo']] : null,
    ];
}

/** Meta común: ventana de análisis, estado del cálculo del mercado y frescura. */
function metaMercado(int $accountId): array
{
    $estado = estadoMercado($accountId);
    return [
        'ventana_meses' => MESES_MERCADO,
        'mercado_calculado_at' => $estado['calculado_at'] ?? null,
        'aviso' => match (true) {
            $estado === null => 'El mercado de la empresa aún no se calcula: los resultados pueden venir vacíos.',
            $estado['desactualizado'] => 'El perfil cambió y el mercado se está recalculando: los datos corresponden al perfil anterior.',
            default => 'Licitaciones del rubro de la empresa (según su perfil) de los últimos ' . MESES_MERCADO . ' meses, desde el índice local de licitapp.',
        },
        'frescura' => frescuraIndice(),
    ];
}

/** Resumen de precios sin la lista completa de proporciones (solo la usa el simulador del panel). */
function resumenPreciosApi(array $r): array
{
    $pct = static fn (?float $p): ?float => $p === null ? null : round(100 * $p, 1);
    return [
        'casos' => $r['n'],
        'precio_ganador_pct' => ['p25' => $pct($r['p25']), 'mediana' => $pct($r['mediana']), 'p75' => $pct($r['p75'])],
        'gano_la_mas_barata_pct' => $r['pct_mas_barato'],
        'casos_comparables' => $r['medibles'],
        'competidores_promedio' => $r['competidores'],
        'por_competencia' => array_map(static fn (array $t): array => ['casos' => $t['n'], 'mediana_pct' => $pct($t['mediana']), 'gano_la_mas_barata_pct' => $t['pct_mas_barato']], $r['tramos']),
        'por_tipo_comprador' => array_values(array_map(static fn (string $tipo, array $t): array => ['tipo_comprador' => TIPOS_COMPRADOR[$tipo], 'casos' => $t['n'],
            'mediana_pct' => $pct($t['mediana']), 'gano_la_mas_barata_pct' => $t['pct_mas_barato']], array_keys($r['por_tipo']), $r['por_tipo'])),
    ];
}
