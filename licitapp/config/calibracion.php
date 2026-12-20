<?php
/**
 * Calibración del perfil (API y MCP, solo lectura): el perfil con sus métricas de calibración y ejemplos de lo que el
 * equipo marcó, y la simulación de cambios (agregar o quitar servicios, exclusiones y rubros) sobre las licitaciones
 * abiertas y sobre el mercado de 36 meses, con ejemplos de lo que entra y sale, qué término trae cada coincidencia y
 * los competidores que resultarían. Nunca guarda: el perfil se aplica en el panel.
 * Requiere afinidad.php, inteligencia.php y decisiones.php.
 */

/** Listas que se pueden modificar al simular: parámetro → campo del perfil. */
const CAMBIOS_PERFIL = [
    'agregar_servicios' => ['servicios', true], 'quitar_servicios' => ['servicios', false],
    'agregar_exclusiones' => ['exclusiones', true], 'quitar_exclusiones' => ['exclusiones', false],
    'agregar_rubros' => ['rubros_unspsc', true], 'quitar_rubros' => ['rubros_unspsc', false],
    'agregar_genericos' => ['terminos_genericos', true], 'quitar_genericos' => ['terminos_genericos', false],
];
const MAX_TERMINOS_CAMBIO = 30;
const MAX_TERMINOS_LISTA = 80;
const MUESTRA_CALIBRACION = 10;

/** Perfil en lenguaje de la API: listas completas, montos y umbral. */
function perfilParaCalibrar(array $p): array
{
    return array_intersect_key($p, array_flip([...CAMPOS_LISTA_PERFIL, 'monto_min_clp', 'monto_max_clp', 'umbral', 'version']));
}

/**
 * Lee los cambios ("término 1; término 2" por parámetro) y arma el borrador. Lanza InvalidArgumentException si no hay
 * cambios, si son demasiados o si el borrador queda sin servicios.
 */
function borradorDesdeCambios(array $perfil, array $parametros): array
{
    $borrador = $perfil;
    $aplicados = [];
    foreach (CAMBIOS_PERFIL as $parametro => [$campo, $agregar]) {
        $terminos = array_values(array_filter(array_map(static fn (string $t): string => mb_substr(trim($t), 0, 80),
            preg_split('/[;\n]/', (string) ($parametros[$parametro] ?? ''))), static fn (string $t): bool => $t !== ''));
        if (!$terminos) {
            continue;
        }
        if (count($terminos) > MAX_TERMINOS_CAMBIO) {
            throw new InvalidArgumentException("Demasiados términos en $parametro (máximo " . MAX_TERMINOS_CAMBIO . ').');
        }
        if ($campo === 'rubros_unspsc' && ($malos = array_filter($terminos, static fn (string $c): bool => !preg_match('/^\d{2,8}$/', $c)))) {
            throw new InvalidArgumentException('Los rubros son códigos UNSPSC de 2 a 8 dígitos: ' . implode(', ', $malos));
        }
        $actuales = $borrador[$campo];
        $clave = static fn (string $t): string => mb_strtolower($t);
        if ($agregar) {
            $existentes = array_map($clave, $actuales);
            foreach ($terminos as $t) {
                if (!in_array($clave($t), $existentes, true)) {
                    $actuales[] = $t;
                    $existentes[] = $clave($t);
                }
            }
        } else {
            $quitar = array_map($clave, $terminos);
            $actuales = array_values(array_filter($actuales, static fn (string $t): bool => !in_array($clave($t), $quitar, true)));
        }
        if (count($actuales) > MAX_TERMINOS_LISTA) {
            throw new InvalidArgumentException("El perfil quedaría con más de " . MAX_TERMINOS_LISTA . " términos en $campo.");
        }
        $borrador[$campo] = $actuales;
        $aplicados[$parametro] = $terminos;
    }
    if (isset($parametros['umbral']) && $parametros['umbral'] !== '') {
        $borrador['umbral'] = max(0, min(100, (int) $parametros['umbral']));
        $aplicados['umbral'] = $borrador['umbral'];
    }
    if (!$aplicados) {
        throw new InvalidArgumentException('Indica al menos un cambio: ' . implode(', ', array_keys(CAMBIOS_PERFIL)) . ' o umbral.');
    }
    if (!$borrador['servicios']) {
        throw new InvalidArgumentException('El perfil quedaría sin servicios: debe tener al menos uno.');
    }
    return [$borrador, $aplicados];
}

/** Términos del perfil que explican una coincidencia (nombre, líneas, descripción y rubros). */
function terminosCoincidencia(array $r): array
{
    $c = $r['desglose']['servicios']['coincidencias'] ?? [];
    $terminos = [...($c['nombre'] ?? []), ...($c['lineas'] ?? []), ...($c['descripcion'] ?? [])];
    foreach ($c['rubros'] ?? [] as $rubro) {
        $terminos[] = 'UNSPSC ' . $rubro['codigo'];
    }
    return array_values(array_unique($terminos));
}

/**
 * Evalúa un perfil sobre licitaciones (por id) y devuelve las del rubro: [id => ['puntos', 'terminos']]. Mismo criterio
 * que calcularMercadoCuenta: no descartada y al menos COINCIDENCIA_MINIMA_RUBRO puntos en "lo que vendes".
 */
function evaluarRubro(array $perfil, array $ids): array
{
    $db = getDB();
    $rubro = [];
    foreach (array_chunk(array_values(array_unique($ids)), LOTE_MERCADO) as $lote) {
        // Calibración: solo ChileCompra; las privadas no entran al mercado.
        $stmt = $db->prepare("SELECT * FROM licitaciones WHERE origen = 'chilecompra' AND id IN (" . implode(',', array_fill(0, count($lote), '?')) . ")");
        $stmt->execute($lote);
        $items = itemsPorLicitacion($lote);
        foreach ($stmt->fetchAll() as $l) {
            $r = calcularAfinidad($perfil, $l, $items[(int) $l['id']] ?? []);
            $puntos = (int) ($r['desglose']['servicios']['puntos'] ?? 0);
            if (!$r['descartada'] && $puntos >= COINCIDENCIA_MINIMA_RUBRO) {
                $rubro[(int) $l['id']] = ['puntos' => $puntos, 'terminos' => terminosCoincidencia($r)];
            }
        }
    }
    return $rubro;
}

/** Fichas cortas de licitaciones (código, nombre, comprador, fecha) en el orden de $ids. */
function muestraLicitaciones(array $ids, array $terminos = []): array
{
    if (!$ids) {
        return [];
    }
    $stmt = getDB()->prepare('SELECT id, codigo_externo, nombre, organismo_nombre, fecha_publicacion FROM licitaciones WHERE id IN ('
        . implode(',', array_fill(0, count($ids), '?')) . ')');
    $stmt->execute($ids);
    $porId = array_column($stmt->fetchAll(), null, 'id');
    return array_values(array_filter(array_map(static fn (int $id): ?array => isset($porId[$id]) ? [
        'codigo' => $porId[$id]['codigo_externo'], 'nombre' => $porId[$id]['nombre'], 'organismo' => $porId[$id]['organismo_nombre'],
        'publicada' => substr((string) $porId[$id]['fecha_publicacion'], 0, 10),
    ] + (isset($terminos[$id]) ? ['por' => $terminos[$id]] : []) : null, $ids)));
}

/** Muestra repartida (no solo las primeras): hasta $n ids tomados a intervalos regulares. */
function muestraRepartida(array $ids, int $n = MUESTRA_CALIBRACION): array
{
    $ids = array_values($ids);
    if (count($ids) <= $n) {
        return $ids;
    }
    $paso = count($ids) / $n;
    return array_map(static fn (int $i): int => $ids[(int) floor($i * $paso)], range(0, $n - 1));
}

/**
 * Simula el borrador frente al perfil guardado:
 * - abiertas: cuántas coinciden y superan el umbral, cuántas entran o salen, con ejemplos;
 * - mercado (36 meses): licitaciones del rubro antes y después, ejemplos de las que entran y salen con el término que
 *   las trae, cuánto aporta cada servicio (para detectar términos ruidosos) y los competidores que resultarían.
 * Candidatas del mercado: el mercado actual más lo que encuentran los servicios agregados (como calcularMercadoCuenta).
 */
function simularPerfil(int $accountId, array $perfil, array $borrador, array $aplicados): array
{
    $db = getDB();
    // Abiertas: antes y después, con ejemplos de las que entran o salen del umbral.
    $abiertas = $db->query('SELECT l.* FROM licitaciones l WHERE ' . SQL_ACTIVA . ' AND ' . SQL_LICITACIONES_PUBLICAS)->fetchAll();
    $items = itemsPorLicitacion(array_map(static fn ($l) => (int) $l['id'], $abiertas));
    $entranAbiertas = $salenAbiertas = [];
    $porId = [];
    $coinciden = $sobreActual = $sobreBorrador = 0;
    foreach ($abiertas as $l) {
        $antes = calcularAfinidad($perfil, $l, $items[(int) $l['id']] ?? []);
        $despues = calcularAfinidad($borrador + ['version' => 0], $l, $items[(int) $l['id']] ?? []);
        $sobreAntes = $antes['coincide_servicios'] && !$antes['descartada'] && $antes['score'] >= $perfil['umbral'];
        $sobreDespues = $despues['coincide_servicios'] && !$despues['descartada'] && $despues['score'] >= $borrador['umbral'];
        $coinciden += (int) ($despues['coincide_servicios'] && !$despues['descartada']);
        $sobreActual += (int) $sobreAntes;
        $sobreBorrador += (int) $sobreDespues;
        if ($sobreAntes !== $sobreDespues) {
            $porId[(int) $l['id']] = $sobreDespues ? terminosCoincidencia($despues) : ($despues['descartada'] ? ['excluida: ' . $despues['motivo_descarte']] : []);
            $sobreDespues ? $entranAbiertas[] = (int) $l['id'] : $salenAbiertas[] = (int) $l['id'];
        }
    }

    // Mercado de 36 meses.
    $actual = $db->prepare('SELECT m.licitacion_id FROM mercado_cuenta m JOIN licitaciones l ON l.id = m.licitacion_id WHERE m.account_id = ? AND l.fecha_publicacion >= ?');
    $actual->execute([$accountId, desdeMercado()]);
    $idsActuales = array_map('intval', $actual->fetchAll(PDO::FETCH_COLUMN));
    $candidatas = $idsActuales;
    $agregados = $aplicados['agregar_servicios'] ?? [];
    if ($agregados && ($consulta = consultaRubroBooleana(['servicios' => $agregados])) !== null) {
        $stmt = $db->prepare("SELECT id FROM licitaciones WHERE origen = 'chilecompra' AND fecha_publicacion >= ? AND MATCH(texto_busqueda) AGAINST (? IN BOOLEAN MODE)");
        $stmt->execute([desdeMercado(), $consulta]);
        $candidatas = array_merge($candidatas, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }
    $rubro = evaluarRubro($borrador + ['version' => 0], $candidatas);
    $enActual = array_flip($idsActuales);
    $entran = array_values(array_diff(array_keys($rubro), $idsActuales));
    $salen = array_values(array_filter($idsActuales, static fn (int $id): bool => !isset($rubro[$id])));
    // Por qué sale: se reevalúan solo los ejemplos.
    $muestraSalen = muestraRepartida($salen);
    $motivosSalida = [];
    if ($muestraSalen) {
        $stmt = $db->prepare("SELECT * FROM licitaciones WHERE origen = 'chilecompra' AND id IN (" . implode(',', array_fill(0, count($muestraSalen), '?')) . ")");
        $stmt->execute($muestraSalen);
        $itemsSalen = itemsPorLicitacion($muestraSalen);
        foreach ($stmt->fetchAll() as $l) {
            $r = calcularAfinidad($borrador + ['version' => 0], $l, $itemsSalen[(int) $l['id']] ?? []);
            $motivosSalida[(int) $l['id']] = [$r['descartada'] ? 'excluida: ' . $r['motivo_descarte'] : 'ya no coincide con los servicios'];
        }
    }
    // Aporte de cada término: cuántas licitaciones del mercado borrador trae (una licitación puede contar en varios).
    $aporte = [];
    foreach ($rubro as $r) {
        foreach ($r['terminos'] as $t) {
            $aporte[$t] = ($aporte[$t] ?? 0) + 1;
        }
    }
    arsort($aporte);
    $soloNuevas = array_intersect_key($rubro, array_flip($entran));

    return [
        'cambios' => $aplicados,
        'borrador' => perfilParaCalibrar($borrador),
        'abiertas' => [
            'total_abiertas' => count($abiertas),
            'coinciden' => $coinciden,
            'sobre_umbral_actual' => $sobreActual,
            'sobre_umbral_borrador' => $sobreBorrador,
            'entran' => count($entranAbiertas),
            'salen' => count($salenAbiertas),
            'ejemplos_entran' => muestraLicitaciones(muestraRepartida($entranAbiertas), $porId),
            'ejemplos_salen' => muestraLicitaciones(muestraRepartida($salenAbiertas), $porId),
        ],
        'mercado' => [
            'ventana_meses' => MESES_MERCADO,
            'licitaciones_actual' => count($idsActuales),
            'licitaciones_borrador' => count($rubro),
            'entran' => count($entran),
            'salen' => count($salen),
            'ejemplos_entran' => muestraLicitaciones(muestraRepartida($entran), array_map(static fn (array $r): array => $r['terminos'], $soloNuevas)),
            'ejemplos_salen' => muestraLicitaciones($muestraSalen, $motivosSalida),
            'aporte_por_termino' => array_map(static fn (string $t, int $n): array => ['termino' => $t, 'licitaciones' => $n],
                array_keys(array_slice($aporte, 0, 25, true)), array_slice($aporte, 0, 25)),
            'competidores_borrador' => competidoresDeLicitaciones(array_keys($rubro)),
            'mercado_actual_desactualizado' => (estadoMercado($accountId)['desactualizado'] ?? false),
        ],
        'aviso' => 'Simulación: no se guardó nada. Para aplicar el perfil, edítalo en el panel (Perfil de empresa).',
    ];
}

/** Los proveedores que más ganan en un conjunto de licitaciones (para ver si el mercado simulado "se ve" bien). */
function competidoresDeLicitaciones(array $ids, int $limite = 8): array
{
    if (!$ids) {
        return [];
    }
    $db = getDB();
    $db->exec('CREATE TEMPORARY TABLE IF NOT EXISTS tmp_calibracion (id INT UNSIGNED PRIMARY KEY)');
    $db->exec('TRUNCATE tmp_calibracion');
    foreach (array_chunk($ids, 1000) as $lote) {
        $db->exec('INSERT IGNORE INTO tmp_calibracion (id) VALUES (' . implode('),(', array_map('intval', $lote)) . ')');
    }
    $filas = $db->query('SELECT COALESCE(MAX(p.nombre), MAX(p.razon_social)) AS proveedor, COUNT(*) AS adjudicaciones, COALESCE(SUM(o.total_adjudicado_clp), 0) AS monto_clp
        FROM tmp_calibracion t JOIN ofertas o ON o.licitacion_id = t.id AND o.lineas_ganadas > 0 JOIN proveedores p ON p.id = o.proveedor_id
        GROUP BY o.proveedor_id ORDER BY monto_clp DESC LIMIT ' . max(1, $limite))->fetchAll();
    return array_map(static fn (array $f): array => ['proveedor' => $f['proveedor'], 'adjudicaciones' => (int) $f['adjudicaciones'], 'monto_clp' => (float) $f['monto_clp']], $filas);
}

/** Perfil y señales para calibrarlo: métricas por tramo de puntaje, motivos y ejemplos de lo que el equipo marcó. */
function estadoCalibracion(int $accountId): array
{
    $perfil = cargarPerfil($accountId);
    $metricas = metricasCalibracion($accountId);
    $ejemplos = static function (string $relevancia) use ($accountId): array {
        $stmt = getDB()->prepare('SELECT l.codigo_externo AS codigo, l.nombre, l.organismo_nombre AS organismo, d.motivo, d.score_al_decidir AS puntaje
            FROM decisiones d JOIN licitaciones l ON l.id = d.licitacion_id
            WHERE d.account_id = ? AND d.relevancia = ? AND d.origen <> \'omision\' ORDER BY d.updated_at DESC LIMIT ' . MUESTRA_CALIBRACION);
        $stmt->execute([$accountId, $relevancia]);
        return $stmt->fetchAll();
    };
    $mercado = estadoMercado($accountId);
    return [
        'perfil' => $perfil !== null ? perfilParaCalibrar($perfil) : null,
        'calibracion' => [
            'revisadas_por_el_equipo' => $metricas['revisadas'],
            'precision_por_tramo' => $metricas['por_tramo'],
            'motivos_no_aplica' => $metricas['motivos'],
            'omisiones' => array_slice($metricas['omisiones'], 0, MUESTRA_CALIBRACION),
            'ejemplos_no_aplica' => $ejemplos('no_relevante'),
            'ejemplos_me_sirve' => $ejemplos('relevante'),
        ],
        'mercado' => ['licitaciones_36_meses' => $mercado !== null ? (int) $mercado['licitaciones'] : null, 'calculado_at' => $mercado['calculado_at'] ?? null,
            'desactualizado' => $mercado['desactualizado'] ?? null],
    ];
}
