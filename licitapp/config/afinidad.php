<?php
/**
 * Afinidad perfil ↔ licitación con reglas explicables (propuesta v2, sección 4).
 *
 * Pesos sobre 100: servicios 40, sector 20, región 15, presupuesto 15, capacidades 10.
 * El puntaje mide afinidad, NO probabilidad de adjudicación.
 *
 * Calibración v2 (4 oct 2026, con datos reales): con un perfil sin restricción de sector, región ni presupuesto,
 * esos factores regalaban 50 puntos y cualquier coincidencia mínima superaba el umbral ("curso de confección
 * de uniformes" = 90 para una agencia de marketing). Ahora:
 * - Puntaje = servicios + contexto × (servicios / 40). El contexto (sector, región, presupuesto, capacidades)
 *   solo pesa en proporción a la fuerza con que coincide el servicio.
 * - Servicios: tema en el nombre 25 (+5 por cada tema adicional), si no en las líneas 18, si no solo en la
 *   descripción 8; +5 por un término genérico en el nombre; +5 por rubro UNSPSC (10 si es lo único).
 * - Términos genéricos ("curso", "taller", "capacitación"): solo suman si aparece un tema del perfil.
 *
 * Reglas:
 * - Sin coincidencia de servicios no hay oportunidad (puntaje 0): región o presupuesto por sí solos no bastan.
 * - Un término de exclusión del perfil descarta la licitación, con motivo.
 * - Una preferencia vacía en el perfil (p. ej. sin regiones) significa "sin restricción" y da el puntaje completo.
 * - Un dato que falta en la licitación da 0 en ese factor, baja la cobertura y queda en "faltantes".
 */

require_once __DIR__ . '/licitaciones_repo.php';

const PESOS_AFINIDAD = ['servicios' => 40, 'sector' => 20, 'region' => 15, 'presupuesto' => 15, 'capacidades' => 10];
const CAMPOS_LISTA_PERFIL = ['servicios', 'terminos_genericos', 'rubros_unspsc', 'sectores', 'regiones', 'capacidades', 'exclusiones'];

/* ------------------------------------------------------------------ perfiles */

function cargarPerfil(int $accountId): ?array
{
    $stmt = getDB()->prepare('SELECT * FROM perfiles WHERE account_id = ?');
    $stmt->execute([$accountId]);
    $p = $stmt->fetch();
    if (!$p) {
        return null;
    }
    foreach (CAMPOS_LISTA_PERFIL as $campo) {
        $p[$campo] = decodificarJson($p[$campo]);
    }
    $p['monto_min_clp'] = $p['monto_min_clp'] !== null ? (float) $p['monto_min_clp'] : null;
    $p['monto_max_clp'] = $p['monto_max_clp'] !== null ? (float) $p['monto_max_clp'] : null;
    $p['umbral'] = (int) $p['umbral'];
    $p['version'] = (int) $p['version'];
    return $p;
}

/** Crea o reemplaza el perfil; cada cambio sube la versión (obliga a recalcular oportunidades). */
function guardarPerfil(int $accountId, array $datos): void
{
    $listas = [];
    foreach (CAMPOS_LISTA_PERFIL as $campo) {
        $valores = array_values(array_filter(array_map(
            static fn ($v): string => trim((string) $v),
            (array) ($datos[$campo] ?? [])
        ), static fn (string $v): bool => $v !== ''));
        $listas[$campo] = codificarJson($valores);
    }
    if ($listas['servicios'] === '[]') {
        throw new InvalidArgumentException('El perfil necesita al menos un servicio');
    }
    getDB()->prepare('INSERT INTO perfiles (account_id, servicios, terminos_genericos, rubros_unspsc, sectores, regiones, capacidades,
            exclusiones, monto_min_clp, monto_max_clp, umbral)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE servicios = VALUES(servicios), terminos_genericos = VALUES(terminos_genericos),
            rubros_unspsc = VALUES(rubros_unspsc), sectores = VALUES(sectores),
            regiones = VALUES(regiones), capacidades = VALUES(capacidades), exclusiones = VALUES(exclusiones),
            monto_min_clp = VALUES(monto_min_clp), monto_max_clp = VALUES(monto_max_clp), umbral = VALUES(umbral),
            version = version + 1')
        ->execute([
            $accountId, $listas['servicios'], $listas['terminos_genericos'], $listas['rubros_unspsc'], $listas['sectores'], $listas['regiones'],
            $listas['capacidades'], $listas['exclusiones'],
            isset($datos['monto_min_clp']) ? (float) $datos['monto_min_clp'] : null,
            isset($datos['monto_max_clp']) ? (float) $datos['monto_max_clp'] : null,
            (int) ($datos['umbral'] ?? 40),
        ]);
}

function presentarPerfil(array $p): array
{
    return [
        'servicios' => $p['servicios'],
        'terminos_genericos' => $p['terminos_genericos'],
        'rubros_unspsc' => $p['rubros_unspsc'],
        'sectores' => $p['sectores'],
        'regiones' => $p['regiones'],
        'capacidades' => $p['capacidades'],
        'exclusiones' => $p['exclusiones'],
        'monto_min_clp' => $p['monto_min_clp'],
        'monto_max_clp' => $p['monto_max_clp'],
        'umbral' => $p['umbral'],
        'version' => $p['version'],
        'actualizado' => $p['updated_at'],
    ];
}

/* ------------------------------------------------------------------ cálculo */

/** Busca el término como palabra/frase completa; tolera plural simple (s/es). */
function contieneTermino(string $textoNormalizado, string $termino): bool
{
    $t = normalizarTexto($termino);
    if ($t === '' || $textoNormalizado === '') {
        return false;
    }
    return (bool) preg_match('/(^| )' . preg_quote($t, '/') . '(s|es)?( |$)/', $textoNormalizado);
}

/** @return string[] términos encontrados */
function terminosEncontrados(array $terminos, string $textoNormalizado): array
{
    return array_values(array_filter($terminos, static fn (string $t): bool => contieneTermino($textoNormalizado, $t)));
}

/**
 * Quita los términos contenidos en otro ya encontrado: "marketing" dentro de "marketing digital"
 * es una sola mención, no dos temas.
 */
function sinTerminosContenidos(array $terminos): array
{
    return array_values(array_filter($terminos, static function (string $t) use ($terminos): bool {
        $corto = normalizarTexto($t);
        foreach ($terminos as $otro) {
            $largo = normalizarTexto($otro);
            if ($largo !== $corto && strlen($largo) > strlen($corto) && contieneTermino($largo, $corto)) {
                return false;
            }
        }
        return true;
    }));
}

/**
 * @param array $l     fila de licitaciones (MySQL)
 * @param array $items filas de licitacion_items
 */
function calcularAfinidad(array $perfil, array $l, array $items): array
{
    $nombre = normalizarTexto($l['nombre'] ?? '');
    $descripcion = normalizarTexto($l['descripcion'] ?? '');
    // Rubro1-3 son etiquetas de la taxonomía UNSPSC ("MARKETING Y DISTRIBUCIÓN"), no palabras del comprador:
    // no cuentan como tema. El rubro se evalúa aparte por su código.
    $textoItems = normalizarTexto(implode(' ', array_map(
        static fn (array $i): string => implode(' ', array_filter([$i['nombre_producto'] ?? null, $i['descripcion'] ?? null])),
        $items
    )));
    $criterios = normalizarTexto($l['criterios_evaluacion'] ?? '');
    $todo = trim("$nombre $descripcion $textoItems");

    $desglose = [];
    $faltantes = [];
    $disponibles = 0;

    // Exclusiones
    $excluidos = terminosEncontrados($perfil['exclusiones'], $todo);

    // Servicios (40): dónde aparece el tema importa más que cuántas veces
    $enNombre = sinTerminosContenidos(terminosEncontrados($perfil['servicios'], $nombre));
    $enLineas = array_values(array_diff(sinTerminosContenidos(terminosEncontrados($perfil['servicios'], $textoItems)), $enNombre));
    $enDescripcion = array_values(array_diff(sinTerminosContenidos(terminosEncontrados($perfil['servicios'], $descripcion)), $enNombre, $enLineas));
    $hayTema = $enNombre || $enLineas || $enDescripcion;
    $genericosNombre = terminosEncontrados($perfil['terminos_genericos'] ?? [], $nombre);
    $puntosTexto = match (true) {
        (bool) $enNombre => 25 + 5 * (count($enNombre) - 1),
        (bool) $enLineas => 18,
        (bool) $enDescripcion => 8,
        default => 0,
    };
    if ($hayTema && $genericosNombre) {
        $puntosTexto += 5;
    }
    $puntosTexto = min(35, $puntosTexto);
    $codigosCoinciden = [];
    foreach ($items as $item) {
        $codigo = (string) ($item['codigo_producto_onu'] ?? '');
        foreach ($perfil['rubros_unspsc'] as $prefijo) {
            if ($codigo !== '' && str_starts_with($codigo, (string) $prefijo)) {
                $codigosCoinciden[$codigo] = $item['nombre_producto'] ?? $codigo;
            }
        }
    }
    $puntosServicios = min(PESOS_AFINIDAD['servicios'], $puntosTexto + ($codigosCoinciden ? ($hayTema ? 5 : 10) : 0));
    $evidencia = [];
    if ($enNombre) {
        $evidencia[] = 'En el nombre: ' . implode(', ', $enNombre);
    }
    if ($enLineas) {
        $evidencia[] = 'En las líneas: ' . implode(', ', $enLineas);
    }
    if ($enDescripcion) {
        $evidencia[] = 'Solo en la descripción: ' . implode(', ', $enDescripcion);
    }
    if ($genericosNombre) {
        $evidencia[] = $hayTema
            ? 'Genéricos en el nombre: ' . implode(', ', $genericosNombre)
            : 'Genéricos sin tema del perfil (no suman): ' . implode(', ', $genericosNombre);
    }
    if ($codigosCoinciden) {
        $evidencia[] = 'Rubros UNSPSC del perfil: ' . implode('; ', array_map(
            static fn ($c, $n): string => "$c ($n)", array_keys($codigosCoinciden), $codigosCoinciden
        ));
    }
    $hayTexto = $descripcion !== '' || $items;
    $disponibles += $hayTexto ? 1 : 0;
    if (!$items) {
        $faltantes[] = 'Sin líneas de productos/servicios en el índice (solo nombre y descripción)';
    }
    $desglose['servicios'] = [
        'puntos' => $puntosServicios, 'max' => PESOS_AFINIDAD['servicios'],
        'evidencia' => $evidencia ?: ['Ningún servicio del perfil aparece en la licitación'],
        // Estructurado para la interfaz (etiquetas por dónde aparece cada término).
        'coincidencias' => [
            'nombre' => $enNombre,
            'lineas' => $enLineas,
            'descripcion' => $enDescripcion,
            'genericos' => $hayTema ? $genericosNombre : [],
            'rubros' => array_map(static fn ($c, $n): array => ['codigo' => (string) $c, 'nombre' => $n],
                array_keys($codigosCoinciden), $codigosCoinciden),
        ],
    ];

    // Sector (20)
    if (!$perfil['sectores']) {
        $desglose['sector'] = ['puntos' => PESOS_AFINIDAD['sector'], 'max' => PESOS_AFINIDAD['sector'], 'evidencia' => ['Perfil sin restricción de sector']];
        $disponibles++;
    } elseif (empty($l['sector'])) {
        $desglose['sector'] = ['puntos' => 0, 'max' => PESOS_AFINIDAD['sector'], 'evidencia' => ['Sector del organismo no informado']];
        $faltantes[] = 'Sector del organismo comprador no informado';
    } else {
        $ok = terminosEncontrados($perfil['sectores'], normalizarTexto($l['sector'] . ' ' . ($l['organismo_nombre'] ?? '')));
        $desglose['sector'] = ['puntos' => $ok ? PESOS_AFINIDAD['sector'] : 0, 'max' => PESOS_AFINIDAD['sector'],
            'evidencia' => [$ok ? "Sector {$l['sector']} está entre los preferidos" : "Sector {$l['sector']} no está entre los preferidos"]];
        $disponibles++;
    }

    // Región (15)
    if (!$perfil['regiones']) {
        $desglose['region'] = ['puntos' => PESOS_AFINIDAD['region'], 'max' => PESOS_AFINIDAD['region'], 'evidencia' => ['Perfil atiende todo Chile']];
        $disponibles++;
    } elseif (empty($l['region'])) {
        $desglose['region'] = ['puntos' => 0, 'max' => PESOS_AFINIDAD['region'], 'evidencia' => ['Región no informada']];
        $faltantes[] = 'Región de la unidad compradora no informada';
    } else {
        // Por código CUT ("Ñuble" = "Región del Ñuble", "Aysén" = "Región Aisén del Gral. ..."); una región del perfil que
        // no está en el catálogo se busca como texto, como antes.
        require_once __DIR__ . '/geo_chile.php';
        $cutLicitacion = geoResolverRegion($l['region']);
        $ok = array_filter($perfil['regiones'], static fn (string $r): bool => ($cut = geoResolverRegion($r)) !== null
            ? $cut === $cutLicitacion : contieneTermino(normalizarTexto($l['region']), $r));
        $desglose['region'] = ['puntos' => $ok ? PESOS_AFINIDAD['region'] : 0, 'max' => PESOS_AFINIDAD['region'],
            'evidencia' => [($ok ? 'Región dentro del perfil: ' : 'Región fuera del perfil: ') . trim($l['region'])]];
        $disponibles++;
    }

    // Presupuesto (15)
    $min = $perfil['monto_min_clp'];
    $max = $perfil['monto_max_clp'];
    $monto = $l['monto_estimado'] !== null ? (float) $l['monto_estimado'] : null;
    $clp = montoEnClp($monto, $l['moneda'] ?? null);
    if ($min === null && $max === null) {
        $desglose['presupuesto'] = ['puntos' => PESOS_AFINIDAD['presupuesto'], 'max' => PESOS_AFINIDAD['presupuesto'], 'evidencia' => ['Perfil sin rango de presupuesto']];
        $disponibles++;
    } elseif ($clp !== null) {
        $dentro = ($min === null || $clp >= $min) && ($max === null || $clp <= $max);
        $cerca = ($min === null || $clp >= $min * 0.7) && ($max === null || $clp <= $max * 1.3);
        $puntos = $dentro ? PESOS_AFINIDAD['presupuesto'] : ($cerca ? 7 : 0);
        $texto = sprintf('Monto estimado ≈ $%s CLP', number_format($clp, 0, ',', '.'))
            . (($l['moneda'] ?? 'CLP') !== 'CLP' ? " ({$monto} {$l['moneda']}, conversión aproximada)" : '');
        $desglose['presupuesto'] = ['puntos' => $puntos, 'max' => PESOS_AFINIDAD['presupuesto'],
            'evidencia' => [$texto . ($dentro ? ' dentro del rango' : ($cerca ? ' cerca del rango' : ' fuera del rango'))]];
        $disponibles++;
    } elseif (isset(TRAMOS_UTM_POR_TIPO[$l['tipo'] ?? ''])) {
        [$desdeUtm, $hastaUtm] = TRAMOS_UTM_POR_TIPO[$l['tipo']];
        $utm = (float) env('VALOR_UTM', '69000');
        $desde = $desdeUtm * $utm;
        $hasta = $hastaUtm !== null ? $hastaUtm * $utm : null;
        $solapa = ($max === null || $desde <= $max) && ($min === null || $hasta === null || $hasta >= $min);
        $desglose['presupuesto'] = ['puntos' => $solapa ? 8 : 0, 'max' => PESOS_AFINIDAD['presupuesto'],
            'evidencia' => [sprintf('Monto no publicado; estimado por tipo %s (%s–%s UTM)%s', $l['tipo'], $desdeUtm, $hastaUtm ?? '∞',
                $solapa ? ', compatible con el rango' : ', fuera del rango')]];
        $faltantes[] = "Monto no publicado: se estimó con el tramo del tipo {$l['tipo']}";
    } else {
        $desglose['presupuesto'] = ['puntos' => 0, 'max' => PESOS_AFINIDAD['presupuesto'], 'evidencia' => ['Monto no publicado y tipo sin tramo conocido']];
        $faltantes[] = 'Monto no publicado';
    }

    // Capacidades (10)
    if (!$perfil['capacidades']) {
        $desglose['capacidades'] = ['puntos' => 0, 'max' => PESOS_AFINIDAD['capacidades'], 'evidencia' => ['Perfil sin capacidades declaradas']];
    } else {
        $caps = terminosEncontrados($perfil['capacidades'], "$todo $criterios");
        $desglose['capacidades'] = ['puntos' => min(PESOS_AFINIDAD['capacidades'], 5 * count($caps)), 'max' => PESOS_AFINIDAD['capacidades'],
            'evidencia' => [$caps ? 'Mencionadas: ' . implode(', ', $caps) : 'Ninguna capacidad declarada aparece en el texto']];
    }
    $disponibles++;

    $contexto = array_sum(array_column($desglose, 'puntos')) - $puntosServicios;
    $ponderacion = $puntosServicios / PESOS_AFINIDAD['servicios'];
    $contextoPonderado = (int) round($contexto * $ponderacion);
    $sinServicios = $puntosServicios === 0;
    $score = ($excluidos || $sinServicios) ? 0 : min(100, $puntosServicios + $contextoPonderado);

    return [
        'score' => $score,
        'descartada' => (bool) $excluidos,
        'motivo_descarte' => $excluidos ? 'Coincide con exclusiones del perfil: ' . implode(', ', $excluidos) : null,
        'coincide_servicios' => !$sinServicios,
        'formula' => sprintf('servicios %d + contexto %d × %.2f = %d', $puntosServicios, $contexto, $ponderacion, $puntosServicios + $contextoPonderado),
        'desglose' => $desglose,
        'cobertura' => (int) round(100 * $disponibles / count(PESOS_AFINIDAD)),
        'faltantes' => $faltantes,
    ];
}

/* ------------------------------------------------------------------ persistencia */

function itemsPorLicitacion(array $ids): array
{
    $porId = [];
    foreach (array_chunk($ids, 500) as $lote) {
        $stmt = getDB()->prepare('SELECT * FROM licitacion_items WHERE licitacion_id IN (' . implode(',', array_fill(0, count($lote), '?')) . ')');
        $stmt->execute($lote);
        foreach ($stmt->fetchAll() as $item) {
            $porId[(int) $item['licitacion_id']][] = $item;
        }
    }
    return $porId;
}

function guardarOportunidad(int $accountId, array $l, array $perfil, array $r): void
{
    $db = getDB();
    if (!$r['coincide_servicios']) {
        // No es oportunidad para esta empresa: no se guarda (y se borra si antes lo era).
        $db->prepare('DELETE FROM oportunidades WHERE account_id = ? AND licitacion_id = ?')->execute([$accountId, $l['id']]);
        return;
    }
    $db->prepare('INSERT INTO oportunidades (account_id, licitacion_id, score, descartada, desglose, cobertura, faltantes,
            licitacion_version, perfil_version, calculado_at)
        VALUES (?,?,?,?,?,?,?,?,?,NOW())
        ON DUPLICATE KEY UPDATE score = VALUES(score), descartada = VALUES(descartada), desglose = VALUES(desglose),
            cobertura = VALUES(cobertura), faltantes = VALUES(faltantes), licitacion_version = VALUES(licitacion_version),
            perfil_version = VALUES(perfil_version), calculado_at = NOW()')
        ->execute([
            $accountId, $l['id'], $r['score'], $r['descartada'] ? 1 : 0,
            codificarJson(['factores' => $r['desglose'], 'motivo_descarte' => $r['motivo_descarte'], 'formula' => $r['formula']]),
            $r['cobertura'], codificarJson($r['faltantes']), $l['version'], $perfil['version'],
        ]);
}

/** Recalcula las licitaciones activas nuevas o cambiadas (o todas con $todas) para una cuenta. */
function recalcularAfinidadCuenta(int $accountId, bool $todas = false): array
{
    $perfil = cargarPerfil($accountId);
    if ($perfil === null) {
        return ['account_id' => $accountId, 'evaluadas' => 0, 'sin_perfil' => true];
    }
    // Las oportunidades se calculan solo sobre ChileCompra público; las privadas no entran al cálculo masivo.
    $stmt = getDB()->prepare('SELECT l.*, o.licitacion_version AS o_lv, o.perfil_version AS o_pv
        FROM licitaciones l
        LEFT JOIN oportunidades o ON o.licitacion_id = l.id AND o.account_id = ?
        WHERE ' . SQL_ACTIVA . ' AND ' . SQL_LICITACIONES_PUBLICAS);
    $stmt->execute([$accountId]);
    $pendientes = array_filter($stmt->fetchAll(), static fn (array $l): bool => $todas || $l['o_lv'] === null
        || (int) $l['o_lv'] !== (int) $l['version'] || (int) $l['o_pv'] !== $perfil['version']);

    $items = itemsPorLicitacion(array_map(static fn (array $l): int => (int) $l['id'], array_values($pendientes)));
    $stats = ['account_id' => $accountId, 'evaluadas' => 0, 'oportunidades' => 0, 'sobre_umbral' => 0];
    foreach ($pendientes as $l) {
        $r = calcularAfinidad($perfil, $l, $items[(int) $l['id']] ?? []);
        guardarOportunidad($accountId, $l, $perfil, $r);
        $stats['evaluadas']++;
        if ($r['coincide_servicios']) {
            $stats['oportunidades']++;
            $stats['sobre_umbral'] += $r['score'] >= $perfil['umbral'] ? 1 : 0;
        }
    }
    return $stats;
}

function recalcularAfinidadTodas(bool $todas = false): array
{
    $cuentas = getDB()->query("SELECT a.id FROM accounts a JOIN perfiles p ON p.account_id = a.id WHERE a.estado = 'activa'")
        ->fetchAll(PDO::FETCH_COLUMN);
    return array_map(static fn ($id): array => recalcularAfinidadCuenta((int) $id, $todas), $cuentas);
}

/* ------------------------------------------------------------------ análisis de una licitación */

/** Afinidad + checklist para una licitación concreta (abierta o no). */
function analizarLicitacionParaCuenta(int $accountId, string $codigo): ?array
{
    require_once __DIR__ . '/licitaciones_privadas.php';
    $perfil = cargarPerfil($accountId);
    [$vis, $paramsVis] = sqlVisibleLicitaciones($accountId);
    $stmt = getDB()->prepare('SELECT l.*, ' . SQL_ACTIVA . ' AS activa FROM licitaciones l WHERE l.codigo_externo = ? AND ' . $vis);
    $stmt->execute(array_merge([$codigo], $paramsVis));
    $l = $stmt->fetch();
    if (!$l) {
        return null;
    }
    $items = itemsPorLicitacion([(int) $l['id']])[(int) $l['id']] ?? [];
    $activa = (bool) $l['activa'];

    if ($perfil === null) {
        $r = null;
        $decision = 'SIN PERFIL';
        $fundamento = 'La cuenta no tiene perfil comercial configurado.';
    } else {
        $r = calcularAfinidad($perfil, $l, $items);
        if ($activa) {
            guardarOportunidad($accountId, $l, $perfil, $r);
        }
        [$decision, $fundamento] = match (true) {
            $r['descartada'] => ['DESCARTADA', $r['motivo_descarte']],
            !$r['coincide_servicios'] => ['SIN AFINIDAD', 'Ningún servicio ni rubro del perfil aparece en la licitación.'],
            !$activa => ['NO DISPONIBLE', "La licitación no está abierta a ofertas (estado: {$l['estado']})."],
            default => ['REVISAR', 'Hay afinidad con el perfil, pero los requisitos de las bases aún no se analizan automáticamente; revisar antes de decidir.'],
        };
    }

    return [
        'licitacion' => presentarLicitacion($l, true),
        'decision' => $decision,
        'fundamento' => $fundamento,
        'afinidad' => $r,
        'checklist' => checklistLicitacion($l, $activa),
        'perfil_version' => $perfil['version'] ?? null,
        'aviso' => 'El puntaje mide afinidad con el perfil, no probabilidad de adjudicación. Una persona debe validar antes de ofertar.',
    ];
}

function checklistLicitacion(array $l, bool $activa): array
{
    $lista = [];
    if ($l['fecha_cierre']) {
        $dias = (int) floor((strtotime($l['fecha_cierre']) - strtotime('today')) / 86400);
        $lista[] = esFechaSinHora($l['fecha_cierre'])
            ? "Cierre: " . substr($l['fecha_cierre'], 0, 10) . " (hora no informada en la descarga masiva; confirmar en la ficha)"
            : "Cierre: {$l['fecha_cierre']}" . ($activa ? " (faltan $dias días)" : '');
    } else {
        $lista[] = 'Fecha de cierre no informada: confirmar en la ficha';
    }
    if (!empty($l['criterios_evaluacion'])) {
        $criterios = array_filter(array_map('trim', explode(';', $l['criterios_evaluacion'])));
        $lista[] = 'Criterios de evaluación declarados: ' . implode(' · ', $criterios);
    } else {
        $lista[] = 'Criterios de evaluación: revisar en las bases';
    }
    $lista[] = $l['monto_estimado'] !== null
        ? sprintf('Monto estimado: %s %s', number_format((float) $l['monto_estimado'], 0, ',', '.'), $l['moneda'])
        : "Monto no publicado (tipo {$l['tipo']})";
    $lista[] = 'Revisar en las bases: garantías, experiencia exigida, documentos administrativos y requisitos excluyentes';
    if ($l['link']) {
        $lista[] = "Ficha oficial: {$l['link']}";
    }
    return $lista;
}
