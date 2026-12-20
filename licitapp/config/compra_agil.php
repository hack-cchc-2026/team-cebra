<?php
/**
 * Compra Ágil (hasta 100 UTM): sincronización desde la API v2, afinidad por empresa, decisiones, alertas y consultas
 * del panel. El primer llamado es solo para empresas de menor tamaño; el segundo, si se abre, para todas.
 *
 * Sincronización (bin/sincronizar_compra_agil.php, cada 15 minutos):
 * 1. Novedades: ventanas de publicación de 30 minutos desde la última leída (con 5 de traslape), en páginas de 10. Se
 *    guarda todo el listado (liviano) y se evalúa la afinidad solo con el nombre.
 * 2. Detalle (descripción y productos) solo de las candidatas: las que coinciden con algún servicio de algún perfil o
 *    traen en el nombre palabras que, según el historial del ZIP mensual, anticipan el rubro ("pendón", "letrero").
 *    Cada detalle tarda de 10 a 30 s y se publican unas 4.000 al día: pedirlos todos no es posible. Medido con
 *    septiembre de 2026: el nombre solo detecta el 12 % de las Compras Ágiles del rubro de Cebra; con el vocabulario,
 *    el 63 %, a cambio de unos 70 detalles más al día.
 * 3. Estado, después del cierre, de las candidatas sobre el umbral (por si pasan a segundo llamado) y de las que una
 *    empresa marcó para cotizar o ya cotizó (hasta que terminen).
 * 4. Una vez al día se borran las que cerraron hace más de 7 días y no le interesan a ninguna empresa.
 */

require_once __DIR__ . '/compra_agil_api.php';
require_once __DIR__ . '/afinidad.php';
require_once __DIR__ . '/inteligencia.php';
require_once __DIR__ . '/cola.php';

const ESTADOS_COMPRA_AGIL = [
    'publicada' => 'Abierta',
    'cerrada' => 'Cerrada',
    'desierta' => 'Desierta',
    'cancelada' => 'Cancelada',
    'proveedor_seleccionado' => 'Proveedor seleccionado',
    'oc_emitida' => 'Orden de compra emitida',
];
const DECISIONES_CA = ['interesa' => 'Cotizar', 'cotizada' => 'Cotizada', 'ganada' => 'Ganada', 'perdida' => 'Perdida', 'descartada' => 'Descartada'];
const SQL_CA_ABIERTA = "(c.estado = 'publicada' AND c.fecha_cierre >= NOW())";
const CA_VENTANA_MINUTOS = 30;
const CA_VENTANA_MINIMA_MINUTOS = 5;
const CA_TRASLAPE_MINUTOS = 5;
const CA_HORAS_PRIMERA_CARGA = 6;
const CA_DIAS_MAX_ATRAS = 3;
const CA_DIAS_CONSERVAR = 7;
const CA_DIAS_SEGUIR_ESTADO = 15;
const CA_HORAS_AVISO_CIERRE = 4;
/** Vocabulario del rubro: la palabra debe aparecer en al menos 4 Compras Ágiles del rubro y en el 30 % de las que la traen. */
const VOCABULARIO_MIN_RUBRO = 4;
const VOCABULARIO_MIN_PRECISION = 0.3;
const VOCABULARIO_MESES = 3;

function enlaceFichaCompraAgil(string $codigo): string
{
    return 'https://buscador.mercadopublico.cl/ficha?code=' . rawurlencode($codigo);
}

/* ------------------------------------------------------------------ organismos */

/**
 * Tabla nombre → código de organismo, a partir de las licitaciones (la API de Compra Ágil solo trae el nombre).
 * Se rehace una vez al día; tarda unos segundos con el histórico completo.
 */
function refrescarOrganismosNombres(bool $forzar = false): int
{
    $db = getDB();
    $ultimo = $db->query('SELECT MAX(actualizado_at) FROM organismos_nombres')->fetchColumn();
    if (!$forzar && $ultimo && strtotime($ultimo) > time() - 86400) {
        return 0;
    }
    $mejor = [];
    $filas = $db->query("SELECT organismo_codigo, organismo_nombre, MAX(NULLIF(sector, 'NA')) AS sector, COUNT(*) AS n
        FROM licitaciones WHERE origen = 'chilecompra' AND organismo_codigo IS NOT NULL AND organismo_nombre IS NOT NULL GROUP BY organismo_codigo, organismo_nombre");
    foreach ($filas as $f) {
        $norm = mb_substr(normalizarTexto($f['organismo_nombre']), 0, 191);
        if ($norm !== '' && (!isset($mejor[$norm]) || (int) $f['n'] > $mejor[$norm][3])) {
            $mejor[$norm] = [$f['organismo_codigo'], $f['organismo_nombre'], $f['sector'], (int) $f['n']];
        }
    }
    $db->beginTransaction();
    $db->exec('DELETE FROM organismos_nombres');
    $ins = $db->prepare('INSERT INTO organismos_nombres (nombre_norm, organismo_codigo, organismo_nombre, sector, licitaciones, actualizado_at)
        VALUES (?,?,?,?,?,NOW())');
    foreach ($mejor as $norm => [$codigo, $nombre, $sector, $n]) {
        $ins->execute([$norm, $codigo, mb_substr($nombre, 0, 255), $sector, $n]);
    }
    $db->commit();
    organismoPorNombre(null, true);
    return count($mejor);
}

/** ['codigo' => …, 'sector' => …] del organismo con ese nombre, o null si nunca publicó una licitación. */
function organismoPorNombre(?string $nombre, bool $reiniciar = false): ?array
{
    static $mapa = null;
    if ($reiniciar) {
        $mapa = null;
        return null;
    }
    if ($mapa === null) {
        $mapa = [];
        foreach (getDB()->query('SELECT nombre_norm, organismo_codigo, sector FROM organismos_nombres') as $f) {
            $mapa[$f['nombre_norm']] = ['codigo' => $f['organismo_codigo'], 'sector' => $f['sector']];
        }
    }
    return $mapa[mb_substr(normalizarTexto((string) $nombre), 0, 191)] ?? null;
}

/* ------------------------------------------------------------------ guardar */

const CAMPOS_LISTADO_CA = ['nombre', 'estado', 'convocatoria', 'organismo_nombre', 'organismo_rut', 'unidad_compra', 'region_codigo', 'region',
    'fecha_publicacion', 'fecha_cierre', 'fecha_cierre_segundo', 'fecha_ultimo_cambio', 'moneda', 'monto_disponible', 'monto_clp', 'total_ofertas',
    'motivo', 'documentos'];
const CAMPOS_DETALLE_CA = ['descripcion', 'plazo_entrega_dias', 'direccion_entrega', 'id_orden_compra'];

/**
 * Inserta o actualiza una Compra Ágil: del listado, o del detalle si vienen productos (null = no tocarlos).
 * Devuelve ['id', 'nueva', 'cambio' (cambió estado, llamado o cierre)].
 */
function guardarCompraAgil(array $ca, ?array $productos = null, string $fuente = 'api'): array
{
    $db = getDB();
    $stmt = $db->prepare('SELECT id, estado, convocatoria, fecha_cierre FROM compras_agiles WHERE codigo = ?');
    $stmt->execute([$ca['codigo']]);
    $antes = $stmt->fetch() ?: null;

    $valores = ['codigo' => $ca['codigo']] + array_intersect_key($ca, array_flip(CAMPOS_LISTADO_CA))
        + ['organismo_codigo' => organismoPorNombre($ca['organismo_nombre'])['codigo'] ?? null, 'fuente' => $fuente];
    $actualizar = array_diff(array_keys($valores), ['codigo']);
    if ($productos !== null) {
        $valores += array_intersect_key($ca, array_flip(CAMPOS_DETALLE_CA));
        $actualizar = array_merge($actualizar, array_intersect(CAMPOS_DETALLE_CA, array_keys($valores)));
    }
    $columnas = array_keys($valores);
    $sql = 'INSERT INTO compras_agiles (' . implode(', ', $columnas) . ($productos !== null ? ', detalle_at' : '') . ') VALUES ('
        . implode(', ', array_fill(0, count($columnas), '?')) . ($productos !== null ? ', NOW()' : '') . ') ON DUPLICATE KEY UPDATE '
        // Una con historial del ZIP (cotizaciones) no vuelve a ser solo de la API: la purga diaria la borraría.
        . implode(', ', array_map(static fn (string $c): string => $c === 'fuente' ? "fuente = IF(fuente = 'zip', 'zip', VALUES(fuente))" : "$c = VALUES($c)", $actualizar))
        . ($productos !== null ? ', detalle_at = NOW()' : '');

    $propia = !$db->inTransaction();
    if ($propia) {
        $db->beginTransaction();
    }
    try {
        $db->prepare($sql)->execute(array_values($valores));
        $id = $antes ? (int) $antes['id'] : (int) $db->lastInsertId();
        if ($productos !== null) {
            $db->prepare('DELETE FROM compra_agil_productos WHERE compra_agil_id = ?')->execute([$id]);
            $ins = $db->prepare('INSERT INTO compra_agil_productos (compra_agil_id, linea, codigo_producto, nombre, descripcion, cantidad, unidad) VALUES (?,?,?,?,?,?,?)');
            foreach ($productos as $i => $p) {
                $ins->execute([$id, $p['linea'] ?? $i + 1, $p['codigo_producto'], $p['nombre'], $p['descripcion'], $p['cantidad'], $p['unidad']]);
            }
        }
        if ($propia) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($propia && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    $cambio = $antes !== null && ($antes['estado'] !== $ca['estado'] || (int) $antes['convocatoria'] !== (int) $ca['convocatoria']
        || $antes['fecha_cierre'] !== $ca['fecha_cierre']);
    return ['id' => $id, 'nueva' => $antes === null, 'cambio' => $cambio];
}

function compraAgilPorId(int $id): ?array
{
    $stmt = getDB()->prepare('SELECT * FROM compras_agiles WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function compraAgilPorCodigo(string $codigo): ?array
{
    $stmt = getDB()->prepare('SELECT * FROM compras_agiles WHERE codigo = ?');
    $stmt->execute([strtoupper(trim($codigo))]);
    return $stmt->fetch() ?: null;
}

/** Productos por Compra Ágil: [id => [productos]]. */
function productosCompraAgil(array $ids): array
{
    $porId = [];
    foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 500) as $lote) {
        $stmt = getDB()->prepare('SELECT * FROM compra_agil_productos WHERE compra_agil_id IN (' . implode(',', array_fill(0, count($lote), '?')) . ') ORDER BY linea');
        $stmt->execute($lote);
        foreach ($stmt->fetchAll() as $p) {
            $porId[(int) $p['compra_agil_id']][] = $p;
        }
    }
    return $porId;
}

/* ------------------------------------------------------------------ afinidad */

/** Afinidad con las mismas reglas que las licitaciones (config/afinidad.php), sobre los datos de la Compra Ágil. */
function afinidadCompraAgil(array $perfil, array $ca, array $productos): array
{
    $org = organismoPorNombre($ca['organismo_nombre'] ?? null);
    $l = [
        'nombre' => $ca['nombre'],
        'descripcion' => $ca['descripcion'] ?? null,
        'criterios_evaluacion' => null,
        'sector' => $org['sector'] ?? null,
        'organismo_nombre' => $ca['organismo_nombre'] ?? null,
        'region' => $ca['region'] ?? null,
        'monto_estimado' => $ca['monto_clp'] ?? null,
        'moneda' => 'CLP',
        'tipo' => null,
    ];
    $items = array_map(static fn (array $p): array => ['codigo_producto_onu' => $p['codigo_producto'], 'nombre_producto' => $p['nombre'],
        'descripcion' => $p['descripcion']], $productos);
    $r = calcularAfinidad($perfil, $l, $items);
    if (empty($ca['detalle_at'])) {
        $r['faltantes'] = array_values(array_filter($r['faltantes'], static fn (string $f): bool => !str_starts_with($f, 'Sin líneas')));
        $r['faltantes'][] = 'Evaluada solo con el nombre: la descripción y los productos llegan con el detalle';
    }
    return $r;
}

function guardarOportunidadCa(int $accountId, int $caId, array $perfil, array $r, bool $soloNombre): void
{
    $db = getDB();
    if (!$r['coincide_servicios']) {
        $db->prepare('DELETE FROM oportunidades_ca WHERE account_id = ? AND compra_agil_id = ?')->execute([$accountId, $caId]);
        return;
    }
    $db->prepare('INSERT INTO oportunidades_ca (account_id, compra_agil_id, score, descartada, solo_nombre, desglose, perfil_version, calculado_at)
        VALUES (?,?,?,?,?,?,?,NOW())
        ON DUPLICATE KEY UPDATE score = VALUES(score), descartada = VALUES(descartada), solo_nombre = VALUES(solo_nombre),
            desglose = VALUES(desglose), perfil_version = VALUES(perfil_version), calculado_at = NOW()')
        ->execute([$accountId, $caId, $r['score'], $r['descartada'] ? 1 : 0, $soloNombre ? 1 : 0,
            codificarJson(['factores' => $r['desglose'], 'motivo_descarte' => $r['motivo_descarte'], 'formula' => $r['formula'],
                'faltantes' => $r['faltantes'], 'cobertura' => $r['cobertura']]),
            $perfil['version']]);
}

/** Perfiles de las empresas activas: [account_id => perfil]. */
function perfilesActivos(): array
{
    $perfiles = [];
    foreach (getDB()->query("SELECT a.id FROM accounts a JOIN perfiles p ON p.account_id = a.id WHERE a.estado = 'activa'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if (($p = cargarPerfil((int) $id)) !== null) {
            $perfiles[(int) $id] = $p;
        }
    }
    return $perfiles;
}

/**
 * Evalúa una Compra Ágil para todas las empresas. ['candidata' => coincide con alguna, 'sobre_umbral' => supera el umbral
 * de alguna]. Con $nueva no hay filas previas que borrar.
 */
function evaluarCompraAgil(array $ca, array $productos, array $perfiles, bool $nueva = false): array
{
    $r = ['candidata' => false, 'sobre_umbral' => false];
    foreach ($perfiles as $accountId => $perfil) {
        $a = afinidadCompraAgil($perfil, $ca, $productos);
        if ($a['coincide_servicios'] || !$nueva) {
            guardarOportunidadCa($accountId, (int) $ca['id'], $perfil, $a, empty($ca['detalle_at']));
        }
        if ($a['coincide_servicios'] && !$a['descartada']) {
            $r['candidata'] = true;
            $r['sobre_umbral'] = $r['sobre_umbral'] || $a['score'] >= $perfil['umbral'];
        }
    }
    return $r;
}

/**
 * Si cambió el perfil (o la empresa es nueva), reevalúa todas las Compras Ágiles guardadas, abiertas e historial, sin
 * llamar a la API y por lotes: la búsqueda muestra la afinidad vigente también en las cerradas.
 */
function reevaluarComprasAgiles(array $perfiles): int
{
    $db = getDB();
    $total = 0;
    foreach ($perfiles as $accountId => $perfil) {
        if (leerEstadoSync("ca_perfil:$accountId") === (string) $perfil['version']) {
            continue;
        }
        $existentes = $db->prepare('SELECT compra_agil_id FROM oportunidades_ca WHERE account_id = ?');
        $existentes->execute([$accountId]);
        $existentes = array_flip($existentes->fetchAll(PDO::FETCH_COLUMN));
        $lote = $db->prepare('SELECT * FROM compras_agiles WHERE id > ? ORDER BY id LIMIT 2000');
        $ultimo = 0;
        do {
            $lote->execute([$ultimo]);
            $filas = $lote->fetchAll();
            $productos = productosCompraAgil(array_column(array_filter($filas, static fn (array $c): bool => $c['detalle_at'] !== null), 'id'));
            $db->beginTransaction();
            foreach ($filas as $ca) {
                $a = afinidadCompraAgil($perfil, $ca, $productos[(int) $ca['id']] ?? []);
                // Sin coincidencia y sin fila previa no hay nada que guardar ni borrar.
                if ($a['coincide_servicios'] || isset($existentes[$ca['id']])) {
                    guardarOportunidadCa($accountId, (int) $ca['id'], $perfil, $a, $ca['detalle_at'] === null);
                }
                $ultimo = (int) $ca['id'];
            }
            $db->commit();
            $total += count($filas);
        } while (count($filas) === 2000);
        guardarEstadoSync("ca_perfil:$accountId", (string) $perfil['version']);
    }
    return $total;
}

/* ------------------------------------------------------------------ vocabulario del rubro */

/** Palabras que anticipan el rubro de alguna empresa, según los últimos meses del ZIP: [palabra => [account_id, …]]. */
function vocabularioCompraAgil(): array
{
    $stmt = getDB()->prepare('SELECT account_id, palabra FROM vocabulario_ca WHERE mes >= ? GROUP BY account_id, palabra
        HAVING SUM(en_rubro) >= ? AND SUM(en_rubro) >= ? * SUM(total)');
    $stmt->execute([date('Y-m', strtotime('first day of -' . (VOCABULARIO_MESES + 1) . ' months')), VOCABULARIO_MIN_RUBRO, VOCABULARIO_MIN_PRECISION]);
    $vocabulario = [];
    foreach ($stmt->fetchAll() as $f) {
        $vocabulario[$f['palabra']][] = (int) $f['account_id'];
    }
    return $vocabulario;
}

/** Palabras del nombre que están en el vocabulario del rubro de alguna empresa. */
function palabrasDelRubro(string $nombre, array $vocabulario): array
{
    return $vocabulario ? array_values(array_intersect(palabrasNombre($nombre), array_keys($vocabulario))) : [];
}

/* ------------------------------------------------------------------ sincronización */

/** Prioridad en la cola de detalles (menor = antes): las que cierran primero. */
function prioridadCompraAgil(?string $fechaCierre): int
{
    return $fechaCierre === null ? 500 : max(1, min(500, (int) floor((strtotime($fechaCierre) - time()) / 1800)));
}

function sincronizarCompraAgil(array $op = []): array
{
    $res = ['nuevas' => 0, 'actualizadas' => 0, 'paginas' => 0, 'candidatas' => 0, 'por_vocabulario' => 0, 'detalles' => 0, 'detalles_omitidos' => 0,
        'detalles_error' => 0, 'estados' => 0, 'reevaluadas' => 0, 'purgadas' => 0, 'leidas_hasta' => leerEstadoSync('ca_publicadas_hasta'), 'al_dia' => false];
    if (($motivo = compraAgilDetenidaHoy()) !== null) {
        return $res + ['detenida' => $motivo];
    }
    recuperarColgados(15);
    refrescarOrganismosNombres();
    $perfiles = perfilesActivos();
    $res['reevaluadas'] = reevaluarComprasAgiles($perfiles);
    try {
        if (empty($op['sin_novedades'])) {
            leerNovedadesCompraAgil($perfiles, $op, $res, vocabularioCompraAgil());
        }
        if (empty($op['sin_detalles'])) {
            cargarDetallesCompraAgil($perfiles, (int) ($op['max_detalles'] ?? env('CHILECOMPRA_CA_DETALLES_POR_CORRIDA', '15')), $res);
        }
        if (empty($op['sin_estados'])) {
            refrescarEstadosCompraAgil($perfiles, (int) ($op['max_estados'] ?? env('CHILECOMPRA_CA_ESTADOS_POR_CORRIDA', '15')), $res);
        }
    } catch (CuotaAgotada $e) {
        $res['sin_cuota'] = $e->getMessage();
        logMsg('warning', 'Compra Ágil sin cuota: ' . $e->getMessage());
    } catch (ErrorApiChileCompra $e) {
        $res['error'] = $e->getMessage();
        logMsg('warning', 'Compra Ágil: la API falló y se reintentará en la próxima corrida: ' . $e->getMessage());
    }
    $res['purgadas'] = purgarComprasAgiles();
    return $res;
}

/**
 * Ventanas de publicación desde la última leída hasta ahora, ordenadas por publicación (orden estable: paginar no
 * salta registros). La marca avanza solo con ventanas completas; si una ventana no cabe en las páginas que quedan en
 * esta corrida, se achica (hasta 5 minutos) antes de leerla.
 */
function leerNovedadesCompraAgil(array $perfiles, array $op, array &$res, array $vocabulario = []): void
{
    $maxPaginas = (int) ($op['max_paginas'] ?? env('CHILECOMPRA_CA_PAGINAS_POR_CORRIDA', '40'));
    $marca = leerEstadoSync('ca_publicadas_hasta');
    $desde = $op['desde'] ?? ($marca !== null
        ? date('Y-m-d H:i:s', strtotime($marca) - CA_TRASLAPE_MINUTOS * 60)
        : date('Y-m-d H:i:s', time() - CA_HORAS_PRIMERA_CARGA * 3600));
    // La API se cae con consultas antiguas, y lo publicado hace más de 3 días ya cerró casi todo.
    $desde = max($desde, date('Y-m-d H:i:s', time() - CA_DIAS_MAX_ATRAS * 86400));
    $ahora = date('Y-m-d H:i:s');
    $minutos = CA_VENTANA_MINUTOS;
    while ($desde < $ahora) {
        $restantes = $maxPaginas - $res['paginas'];
        if ($restantes <= 0) {
            return;
        }
        $hasta = min(date('Y-m-d H:i:s', strtotime($desde) + $minutos * 60), $ahora);
        $pagina = static fn (int $n): array => listarComprasAgilesApi(['publicado_desde' => fechaParaApiCompraAgil($desde),
            'publicado_hasta' => fechaParaApiCompraAgil($hasta), 'numero_pagina' => $n, 'ordenar_por' => 'FechaPublicacion']);
        $r = $pagina(1);
        $res['paginas']++;
        foreach ($r['items'] as $ca) {
            procesarCompraAgilListada($ca, $perfiles, $res, $vocabulario);
        }
        $paginas = max(1, $r['total_paginas']);
        if ($paginas > $restantes) {
            if ($minutos <= CA_VENTANA_MINIMA_MINUTOS) {
                return; // ni la ventana mínima cabe: sigue en la próxima corrida
            }
            $minutos = max(CA_VENTANA_MINIMA_MINUTOS, (int) floor($minutos * ($restantes - 1) / $paginas));
            continue;
        }
        for ($n = 2; $n <= $paginas; $n++) {
            $r = $pagina($n);
            $res['paginas']++;
            foreach ($r['items'] as $ca) {
                procesarCompraAgilListada($ca, $perfiles, $res, $vocabulario);
            }
        }
        guardarEstadoSync('ca_publicadas_hasta', $hasta);
        $res['leidas_hasta'] = $hasta;
        $desde = $hasta;
    }
    $res['al_dia'] = true;
}

function procesarCompraAgilListada(array $ca, array $perfiles, array &$res, array $vocabulario = []): void
{
    $g = guardarCompraAgil($ca);
    $res[$g['nueva'] ? 'nuevas' : 'actualizadas']++;
    if (!$g['nueva'] && !$g['cambio']) {
        return;
    }
    $fila = compraAgilPorId($g['id']);
    $productos = $fila['detalle_at'] !== null ? (productosCompraAgil([$g['id']])[$g['id']] ?? []) : [];
    $ev = evaluarCompraAgil($fila, $productos, $perfiles, $g['nueva']);
    if ($ev['candidata']) {
        $res['candidatas']++;
        if ($fila['detalle_at'] === null && $fila['estado'] === 'publicada') {
            encolarTrabajo('detalle_ca', $fila['codigo'], prioridadCompraAgil($fila['fecha_cierre']));
        }
    } elseif ($g['nueva'] && $fila['detalle_at'] === null && $fila['estado'] === 'publicada' && palabrasDelRubro($fila['nombre'], $vocabulario)) {
        // Sin servicios del perfil en el nombre, pero con palabras que en el historial anticipan el rubro: sus productos dirán.
        $res['por_vocabulario']++;
        encolarTrabajo('detalle_ca', $fila['codigo'], 200 + prioridadCompraAgil($fila['fecha_cierre']));
    }
}

/**
 * Detalle de las candidatas en cola. Las que cerraron sin que nadie las marcara ya no valen la llamada; una que no está
 * en el índice se pide igual (la pidió alguien desde el panel).
 */
function cargarDetallesCompraAgil(array $perfiles, int $maximo, array &$res): void
{
    $db = getDB();
    $limite = time() + (int) env('CHILECOMPRA_CA_SEGUNDOS_DETALLES', '300');
    $procesados = 0;
    while ($procesados < $maximo && time() < $limite && ($trabajo = reclamarTrabajo('detalle_ca')) !== null) {
        $procesados++;
        $stmt = $db->prepare("SELECT (" . SQL_CA_ABIERTA . " OR EXISTS (SELECT 1 FROM decisiones_ca d WHERE d.compra_agil_id = c.id)) AS vale
            FROM compras_agiles c WHERE c.codigo = ?");
        $stmt->execute([$trabajo['clave']]);
        $vale = $stmt->fetchColumn();
        if ($vale !== false && !(int) $vale) {
            completarTrabajo((int) $trabajo['id']);
            $res['detalles_omitidos']++;
            continue;
        }
        try {
            $d = detalleCompraAgilApi($trabajo['clave']);
            if ($d !== null) {
                $g = guardarCompraAgil($d['ca'], $d['productos']);
                evaluarCompraAgil(compraAgilPorId($g['id']), $d['productos'], $perfiles);
                $res['detalles']++;
            }
            completarTrabajo((int) $trabajo['id']);
        } catch (CuotaAgotada $e) {
            devolverTrabajo($trabajo);
            throw $e;
        } catch (Throwable $e) {
            fallarTrabajo($trabajo, $e->getMessage());
            $res['detalles_error']++;
        }
    }
}

/**
 * Estado después del cierre: las candidatas sobre el umbral de alguna empresa (una vez, para ver si pasan a segundo
 * llamado) y las marcadas para cotizar o cotizadas (cada 12 horas, hasta que terminen o pasen 15 días). También, una
 * vez, las que el ZIP mensual trajo todavía abiertas y sobre el umbral: el ZIP es una foto de días atrás y trae el
 * cierre sin hora, así que se confirman el estado y la hora en la API antes de confiar en ellas.
 */
function refrescarEstadosCompraAgil(array $perfiles, int $maximo, array &$res): void
{
    if ($maximo <= 0) {
        return;
    }
    $umbralMinimo = $perfiles ? min(array_column($perfiles, 'umbral')) : 50;
    $sobreUmbral = 'EXISTS (SELECT 1 FROM oportunidades_ca o WHERE o.compra_agil_id = c.id AND o.descartada = 0 AND o.score >= ?)';
    $stmt = getDB()->prepare("SELECT c.codigo FROM compras_agiles c
        WHERE c.estado IN ('publicada', 'cerrada') AND c.fecha_cierre >= NOW() - INTERVAL " . CA_DIAS_SEGUIR_ESTADO . " DAY
          AND (
            (c.fecha_cierre < NOW() AND EXISTS (SELECT 1 FROM decisiones_ca d WHERE d.compra_agil_id = c.id AND d.estado IN ('interesa', 'cotizada'))
                AND (c.estado_at IS NULL OR c.estado_at < NOW() - INTERVAL 12 HOUR))
            OR (c.estado = 'publicada' AND (c.estado_at IS NULL OR c.estado_at < c.fecha_cierre)
                AND c.fecha_cierre < NOW() - INTERVAL 1 HOUR AND $sobreUmbral)
            OR (c.fuente = 'zip' AND c.estado = 'publicada' AND c.fecha_cierre >= NOW() AND c.estado_at IS NULL AND $sobreUmbral)
          )
        ORDER BY c.fuente = 'zip' DESC, c.fecha_cierre DESC LIMIT " . $maximo);
    $stmt->execute([$umbralMinimo, $umbralMinimo]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $codigo) {
        $r = listarComprasAgilesApi(['id' => $codigo]);
        $item = null;
        foreach ($r['items'] as $it) {
            if ($it['codigo'] === $codigo) {
                $item = $it;
            }
        }
        if ($item !== null) {
            procesarCompraAgilListada($item, $perfiles, $res);
        }
        getDB()->prepare('UPDATE compras_agiles SET estado_at = NOW() WHERE codigo = ?')->execute([$codigo]);
        $res['estados']++;
    }
}

/** Una vez al día: borra las que cerraron hace más de 7 días sin interés de ninguna empresa, y los trabajos viejos. */
function purgarComprasAgiles(bool $forzar = false): int
{
    $ultima = leerEstadoSync('ca_purga');
    if (!$forzar && $ultima !== null && strtotime($ultima) > time() - 86400) {
        return 0;
    }
    $db = getDB();
    $stmt = $db->prepare("DELETE c FROM compras_agiles c
        LEFT JOIN oportunidades_ca o ON o.compra_agil_id = c.id
        LEFT JOIN decisiones_ca d ON d.compra_agil_id = c.id
        LEFT JOIN alertas_eventos e ON e.compra_agil_id = c.id
        WHERE c.fuente = 'api' AND c.fecha_cierre < NOW() - INTERVAL " . CA_DIAS_CONSERVAR . " DAY
          AND o.compra_agil_id IS NULL AND d.compra_agil_id IS NULL AND e.id IS NULL");
    $stmt->execute();
    $db->exec("DELETE FROM trabajos WHERE tipo = 'detalle_ca' AND estado IN ('hecho', 'fallido') AND updated_at < NOW() - INTERVAL " . CA_DIAS_CONSERVAR . ' DAY');
    guardarEstadoSync('ca_purga', date('Y-m-d H:i:s'));
    return $stmt->rowCount();
}

/** Para el riel y la página: cuántas abiertas hay y hasta cuándo se leyó. */
function estadoCompraAgil(): array
{
    $db = getDB();
    return [
        'abiertas' => (int) $db->query('SELECT COUNT(*) FROM compras_agiles c WHERE ' . SQL_CA_ABIERTA)->fetchColumn(),
        'leidas_hasta' => leerEstadoSync('ca_publicadas_hasta'),
        'detenida' => compraAgilDetenidaHoy(),
        'detalles_pendientes' => (int) $db->query("SELECT COUNT(*) FROM trabajos WHERE tipo = 'detalle_ca' AND estado = 'pendiente'")->fetchColumn(),
    ];
}

/* ------------------------------------------------------------------ decisiones */

function decisionCompraAgil(int $accountId, int $caId): ?array
{
    $stmt = getDB()->prepare('SELECT * FROM decisiones_ca WHERE account_id = ? AND compra_agil_id = ?');
    $stmt->execute([$accountId, $caId]);
    return $stmt->fetch() ?: null;
}

/** Cambia la decisión de la empresa sobre una Compra Ágil ('' la quita). La nota es opcional (null = no tocarla). */
function guardarDecisionCompraAgil(int $accountId, string $codigo, ?int $usuarioId, string $estado, ?string $nota = null): ?array
{
    $ca = compraAgilPorCodigo($codigo) ?? throw new InvalidArgumentException('Esa Compra Ágil no está en el índice.');
    $db = getDB();
    if ($estado === '') {
        $db->prepare('DELETE FROM decisiones_ca WHERE account_id = ? AND compra_agil_id = ?')->execute([$accountId, $ca['id']]);
        return null;
    }
    if (!isset(DECISIONES_CA[$estado])) {
        throw new InvalidArgumentException('Estado inválido para una Compra Ágil.');
    }
    $nota = $nota === null ? null : (mb_substr(trim($nota), 0, 1000) ?: '');
    $db->prepare('INSERT INTO decisiones_ca (account_id, compra_agil_id, estado, nota, usuario_id) VALUES (?,?,?,?,?)
        ON DUPLICATE KEY UPDATE estado = VALUES(estado), nota = IF(? IS NULL, nota, NULLIF(VALUES(nota), \'\')), usuario_id = VALUES(usuario_id)')
        ->execute([$accountId, $ca['id'], $estado, $nota === '' ? null : $nota, $usuarioId, $nota]);
    return decisionCompraAgil($accountId, (int) $ca['id']);
}

/* ------------------------------------------------------------------ consultas del panel */

const VISTAS_CA = [
    'abiertas' => 'Abiertas para ti',
    'cotizando' => 'Cotizando',
    'resultados' => 'Resultados',
    'descartadas' => 'Descartadas',
];

/** FROM + WHERE comunes y sus parámetros. Filtros: q, region, llamado (1|2), cuentas (solo cuentas objetivo), umbral. */
function baseComprasAgilesCuenta(int $accountId, array $f): array
{
    $sql = 'FROM compras_agiles c
        LEFT JOIN oportunidades_ca o ON o.compra_agil_id = c.id AND o.account_id = ?
        LEFT JOIN decisiones_ca d ON d.compra_agil_id = c.id AND d.account_id = ?
        LEFT JOIN cuentas_objetivo co ON co.account_id = ? AND co.organismo_codigo = c.organismo_codigo AND co.archivada_at IS NULL
        WHERE (o.compra_agil_id IS NOT NULL OR d.compra_agil_id IS NOT NULL)';
    $params = [$accountId, $accountId, $accountId];
    if (($f['q'] ?? '') !== '') {
        $sql .= ' AND (c.nombre LIKE ? OR c.organismo_nombre LIKE ? OR c.codigo = ?)';
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $f['q']) . '%';
        array_push($params, $like, $like, strtoupper($f['q']));
    }
    if (!empty($f['region'])) {
        $sql .= ' AND c.region_codigo = ?';
        $params[] = (int) $f['region'];
    }
    if (in_array((string) ($f['llamado'] ?? ''), ['1', '2'], true)) {
        $sql .= ' AND c.convocatoria = ?';
        $params[] = (int) $f['llamado'];
    }
    if (!empty($f['cuentas'])) {
        $sql .= ' AND co.id IS NOT NULL';
    }
    if (!empty($f['cierre_dias'])) {
        $sql .= ' AND c.fecha_cierre < NOW() + INTERVAL ' . (int) $f['cierre_dias'] . ' DAY';
    }
    return [$sql, $params];
}

/** Condición de cada vista; las abiertas exigen el umbral. */
function condicionVistaCa(string $vista): string
{
    return match ($vista) {
        'cotizando' => "d.estado IN ('interesa', 'cotizada')",
        'resultados' => "d.estado IN ('ganada', 'perdida')",
        // Las que chocan con exclusiones del perfil solo mientras están abiertas: el historial no llena esta vista.
        'descartadas' => "(d.estado = 'descartada' OR (o.descartada = 1 AND " . SQL_CA_ABIERTA . '))',
        default => SQL_CA_ABIERTA . ' AND d.estado IS NULL AND o.descartada = 0 AND o.score >= ?',
    };
}

function conteosComprasAgiles(int $accountId, int $umbral, array $f): array
{
    [$base, $params] = baseComprasAgilesCuenta($accountId, $f);
    $select = [];
    $extra = [];
    foreach (array_keys(VISTAS_CA) as $v) {
        $select[] = 'SUM(' . condicionVistaCa($v) . ") AS $v";
        if ($v === 'abiertas') {
            $extra[] = $umbral;
        }
    }
    $stmt = getDB()->prepare('SELECT ' . implode(', ', $select) . ", SUM(d.estado = 'interesa' AND " . SQL_CA_ABIERTA
        . ' AND c.fecha_cierre < NOW() + INTERVAL ' . CA_HORAS_AVISO_CIERRE . " HOUR) AS por_cerrar $base");
    $stmt->execute([...$extra, ...$params]);
    return array_map('intval', $stmt->fetch() ?: []);
}

function listarComprasAgilesCuenta(int $accountId, string $vista, int $umbral, array $f, string $orden, int $limite, int $offset): array
{
    [$base, $params] = baseComprasAgilesCuenta($accountId, $f);
    $condicion = condicionVistaCa($vista);
    if ($vista === 'abiertas' || !isset(VISTAS_CA[$vista])) {
        $params[] = $umbral;
    }
    $ordenSql = match (true) {
        $orden === 'score' => 'o.score DESC, c.fecha_cierre ASC',
        $vista === 'abiertas' || $vista === 'cotizando' => 'c.fecha_cierre ASC, o.score DESC',
        default => 'c.fecha_cierre DESC',
    };
    $stmt = getDB()->prepare("SELECT c.*, o.score, o.desglose, o.solo_nombre, o.descartada AS op_descartada, d.estado AS decision, d.nota,
            co.nivel AS cuenta_nivel
        $base AND $condicion ORDER BY $ordenSql LIMIT " . max(1, $limite) . ' OFFSET ' . max(0, $offset));
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/* ------------------------------------------------------------------ búsqueda en todas */

const ESTADOS_BUSQUEDA_CA = ['abiertas' => 'Abiertas', 'cerradas' => 'Cerradas', 'todas' => 'Todas'];
const ORDENES_BUSQUEDA_CA = ['cierre' => 'Cierre más próximo', 'recientes' => 'Más recientes', 'monto' => 'Mayor monto'];

/**
 * Búsqueda en todas las Compras Ágiles guardadas, calcen o no con el perfil: las abiertas de todo Chile, las cerradas de
 * los últimos 7 días y el historial del rubro de las empresas (ZIP mensual). Cada palabra (en singular y sin importar
 * tildes) debe aparecer en el nombre, la descripción, el organismo o los productos; un código exacto la trae directo.
 * Filtros: q, estado (abiertas|cerradas|todas), afinidad ('perfil' = sobre el umbral del perfil, o un mínimo), region,
 * llamado, cuentas.
 */
function baseBusquedaCa(int $accountId, array $f): array
{
    $sql = 'FROM compras_agiles c
        LEFT JOIN oportunidades_ca o ON o.compra_agil_id = c.id AND o.account_id = ?
        LEFT JOIN decisiones_ca d ON d.compra_agil_id = c.id AND d.account_id = ?
        LEFT JOIN cuentas_objetivo co ON co.account_id = ? AND co.organismo_codigo = c.organismo_codigo AND co.archivada_at IS NULL
        WHERE 1 = 1';
    $params = [$accountId, $accountId, $accountId];
    $estado = $f['estado'] ?? 'abiertas';
    if ($estado === 'abiertas') {
        $sql .= ' AND ' . SQL_CA_ABIERTA;
    } elseif ($estado === 'cerradas') {
        $sql .= ' AND NOT ' . SQL_CA_ABIERTA;
    }
    $q = trim((string) ($f['q'] ?? ''));
    if (preg_match('/^\d+-\d+-COT\d+$/i', $q)) {
        $sql .= ' AND c.codigo = ?';
        $params[] = strtoupper($q);
    } elseif ($q !== '') {
        foreach (array_slice(palabrasNombre($q) ?: [mb_strtolower($q)], 0, 6) as $palabra) {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $palabra) . '%';
            $sql .= ' AND (c.nombre LIKE ? OR c.descripcion LIKE ? OR c.organismo_nombre LIKE ?
                OR EXISTS (SELECT 1 FROM compra_agil_productos pr WHERE pr.compra_agil_id = c.id AND (pr.nombre LIKE ? OR pr.descripcion LIKE ?)))';
            array_push($params, $like, $like, $like, $like, $like);
        }
    }
    if (($f['afinidad'] ?? '') !== '') {
        $sql .= ' AND o.descartada = 0 AND o.score >= ?';
        $params[] = $f['afinidad'] === 'perfil' ? (int) ($f['umbral'] ?? 50) : (int) $f['afinidad'];
    }
    if (!empty($f['region'])) {
        $sql .= ' AND c.region_codigo = ?';
        $params[] = (int) $f['region'];
    }
    if (in_array((string) ($f['llamado'] ?? ''), ['1', '2'], true)) {
        $sql .= ' AND c.convocatoria = ?';
        $params[] = (int) $f['llamado'];
    }
    if (!empty($f['cuentas'])) {
        $sql .= ' AND co.id IS NOT NULL';
    }
    return [$sql, $params];
}

function contarBusquedaCa(int $accountId, array $f): int
{
    [$base, $params] = baseBusquedaCa($accountId, $f);
    $stmt = getDB()->prepare("SELECT COUNT(*) $base");
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

function buscarComprasAgiles(int $accountId, array $f, string $orden, int $limite, int $offset): array
{
    [$base, $params] = baseBusquedaCa($accountId, $f);
    $ordenSql = match (true) {
        $orden === 'monto' => 'c.monto_clp IS NULL, c.monto_clp DESC',
        $orden === 'recientes' || ($orden !== 'cierre' && ($f['estado'] ?? 'abiertas') !== 'abiertas') => 'c.fecha_publicacion DESC',
        default => 'c.fecha_cierre ASC',
    };
    $stmt = getDB()->prepare("SELECT c.*, o.score, o.desglose, o.solo_nombre, o.descartada AS op_descartada, d.estado AS decision, d.nota,
            co.nivel AS cuenta_nivel
        $base ORDER BY $ordenSql, c.id DESC LIMIT " . max(1, $limite) . ' OFFSET ' . max(0, $offset));
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Compras Ágiles abiertas de un organismo que calzan con el perfil (para la ficha del comprador y el plan de cuenta). */
function comprasAgilesDeOrganismo(int $accountId, string $organismoCodigo, int $limite = 5): array
{
    $stmt = getDB()->prepare('SELECT c.*, o.score, d.estado AS decision FROM compras_agiles c
        JOIN oportunidades_ca o ON o.compra_agil_id = c.id AND o.account_id = ?
        LEFT JOIN decisiones_ca d ON d.compra_agil_id = c.id AND d.account_id = o.account_id
        WHERE c.organismo_codigo = ? AND o.descartada = 0 AND ' . SQL_CA_ABIERTA . "
          AND COALESCE(d.estado, '') <> 'descartada'
        ORDER BY c.fecha_cierre LIMIT " . max(1, $limite));
    $stmt->execute([$accountId, $organismoCodigo]);
    return $stmt->fetchAll();
}

/* ------------------------------------------------------------------ precios de referencia */

/**
 * Compras Ágiles ya resueltas con alguno de los mismos productos (código UNSPSC), en los últimos 12 meses: primero las
 * del mismo comprador. Devuelve filas (con ganador y monto), cuántas hay y el rango típico de los montos ganadores.
 */
function referenciasCompraAgil(array $ca, array $productos, int $limite = 8): array
{
    $codigos = array_values(array_unique(array_filter(array_column($productos, 'codigo_producto'))));
    $vacio = ['filas' => [], 'n' => 0, 'p25' => null, 'mediana' => null, 'p75' => null];
    if (!$codigos) {
        return $vacio;
    }
    $marcas = implode(',', array_fill(0, count($codigos), '?'));
    $stmt = getDB()->prepare("SELECT c.id, c.codigo, c.nombre, c.organismo_nombre, c.organismo_codigo, c.fecha_publicacion, c.total_ofertas,
            q.monto_clp AS monto_ganador, q.proveedor_nombre AS ganador,
            (SELECT p.cantidad FROM compra_agil_productos p WHERE p.compra_agil_id = c.id AND p.codigo_producto IN ($marcas) LIMIT 1) AS cantidad
        FROM compras_agiles c
        JOIN compra_agil_cotizaciones q ON q.compra_agil_id = c.id AND q.seleccionada = 1
        WHERE c.id <> ? AND c.fecha_publicacion >= NOW() - INTERVAL 12 MONTH AND q.monto_clp > 0
          AND EXISTS (SELECT 1 FROM compra_agil_productos p WHERE p.compra_agil_id = c.id AND p.codigo_producto IN ($marcas))
        ORDER BY (c.organismo_nombre = ?) DESC, c.fecha_publicacion DESC LIMIT 200");
    $stmt->execute([...$codigos, (int) $ca['id'], ...$codigos, $ca['organismo_nombre']]);
    $filas = $stmt->fetchAll();
    if (!$filas) {
        return $vacio;
    }
    $montos = array_map(static fn (array $f): float => (float) $f['monto_ganador'], $filas);
    sort($montos);
    $percentil = static fn (float $p): float => $montos[(int) floor($p * (count($montos) - 1))];
    return ['filas' => array_slice($filas, 0, $limite), 'n' => count($filas), 'p25' => $percentil(0.25), 'mediana' => $percentil(0.5), 'p75' => $percentil(0.75)];
}

/** Cotizaciones de una Compra Ágil (del ZIP mensual): la seleccionada primero, luego de menor a mayor monto. */
function cotizacionesCompraAgil(int $caId): array
{
    $stmt = getDB()->prepare('SELECT * FROM compra_agil_cotizaciones WHERE compra_agil_id = ? ORDER BY seleccionada DESC, monto_clp IS NULL, monto_clp');
    $stmt->execute([$caId]);
    return $stmt->fetchAll();
}

/* ------------------------------------------------------------------ alertas */

/**
 * Eventos de Compra Ágil de una empresa (lo llama generarEventosAlertas):
 * - ca_nueva: abierta, sobre el umbral, sin decisión y con al menos una hora para cotizar.
 * - ca_cierre: marcada "Cotizar" que cierra en las próximas 4 horas sin haberse marcado como cotizada.
 * La primera vez fija una línea base: lo que ya estaba abierto no se anuncia.
 */
function generarEventosCompraAgil(int $accountId, array $c, int $umbral, string $estadoChat, string $estadoEmail): array
{
    $db = getDB();
    $stats = ['ca_nueva' => 0, 'ca_cierre' => 0];
    $base = 'FROM oportunidades_ca o JOIN compras_agiles c ON c.id = o.compra_agil_id
        LEFT JOIN decisiones_ca d ON d.account_id = o.account_id AND d.compra_agil_id = o.compra_agil_id
        WHERE o.account_id = ? AND o.descartada = 0 AND ' . SQL_CA_ABIERTA;
    if ($c['ca_linea_base_at'] === null) {
        $db->prepare("INSERT IGNORE INTO alertas_eventos (account_id, compra_agil_id, tipo, clave, chat_estado, email_estado)
            SELECT o.account_id, o.compra_agil_id, 'ca_nueva', CONCAT('ca:', o.compra_agil_id), 'omitido', 'omitido' $base AND o.score >= ?")
            ->execute([$accountId, $umbral]);
        $db->prepare('UPDATE alertas_config SET ca_linea_base_at = NOW() WHERE account_id = ?')->execute([$accountId]);
        return $stats;
    }
    $insertar = $db->prepare('INSERT IGNORE INTO alertas_eventos (account_id, compra_agil_id, tipo, clave, detalle, chat_estado, email_estado)
        VALUES (?,?,?,?,?,?,?)');
    $stmt = $db->prepare("SELECT o.compra_agil_id, o.score $base AND o.score >= ? AND d.estado IS NULL AND c.fecha_cierre >= NOW() + INTERVAL 1 HOUR");
    $stmt->execute([$accountId, $umbral]);
    foreach ($stmt->fetchAll() as $f) {
        $insertar->execute([$accountId, $f['compra_agil_id'], 'ca_nueva', 'ca:' . $f['compra_agil_id'], codificarJson(['score' => (int) $f['score']]), $estadoChat, $estadoEmail]);
        $stats['ca_nueva'] += $insertar->rowCount();
    }
    $stmt = $db->prepare("SELECT o.compra_agil_id, o.score $base AND d.estado = 'interesa' AND c.fecha_cierre < NOW() + INTERVAL " . CA_HORAS_AVISO_CIERRE . ' HOUR');
    $stmt->execute([$accountId]);
    foreach ($stmt->fetchAll() as $f) {
        $insertar->execute([$accountId, $f['compra_agil_id'], 'ca_cierre', 'ca_cierre:' . $f['compra_agil_id'], codificarJson(['score' => (int) $f['score']]), $estadoChat, $estadoEmail]);
        $stats['ca_cierre'] += $insertar->rowCount();
    }
    return $stats;
}

/* ------------------------------------------------------------------ ventana de silencio */

/**
 * Compras Ágiles que la empresa cotiza (o va a cotizar) y siguen en proceso, por organismo: mientras se evalúan, el
 * contacto con el comprador se hace solo por Mercado Público. Misma forma que las licitaciones de ventanasSilencio.
 */
function silenciosCompraAgil(int $accountId, array $codigos): array
{
    if (!$codigos) {
        return [];
    }
    $stmt = getDB()->prepare("SELECT c.id, c.codigo AS codigo_externo, c.nombre, c.organismo_codigo, NULL AS codigo_estado, c.estado,
            c.fecha_publicacion, c.fecha_cierre, d.estado AS seguimiento, " . SQL_CA_ABIERTA . " AS abierta, 'compra_agil' AS tipo
        FROM compras_agiles c JOIN decisiones_ca d ON d.compra_agil_id = c.id AND d.account_id = ?
        WHERE c.organismo_codigo IN (" . implode(',', array_fill(0, count($codigos), '?')) . ")
          AND d.estado IN ('interesa', 'cotizada') AND c.estado IN ('publicada', 'cerrada', 'proveedor_seleccionado')
          AND c.fecha_cierre >= NOW() - INTERVAL " . CA_DIAS_SEGUIR_ESTADO . ' DAY
        ORDER BY c.fecha_cierre');
    $stmt->execute([$accountId, ...$codigos]);
    $r = [];
    foreach ($stmt->fetchAll() as $s) {
        $s['abierta'] = (bool) $s['abierta'];
        $r[$s['organismo_codigo']][] = $s;
    }
    return $r;
}
