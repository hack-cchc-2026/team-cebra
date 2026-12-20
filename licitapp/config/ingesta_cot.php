<?php
/**
 * Historial de Compra Ágil desde el ZIP mensual de cotizaciones de ChileCompra (sin ticket ni cuota):
 * https://transparenciachc.blob.core.windows.net/trnspchc/COT_{AAAA}-{MM}.zip. Trae uno o más CSV (separador ";",
 * Windows-1252) con una fila por producto × proveedor que cotizó. Septiembre de 2026: 80 MB, 1,1 millones de filas,
 * 72 mil Compras Ágiles; se publica a principios del mes siguiente y a veces se regenera.
 *
 * Las filas de una misma Compra Ágil no siempre vienen juntas, así que se lee dos veces: la primera marca las que le
 * sirven a alguna empresa (rubros UNSPSC o servicios de su perfil, o cotizó la propia empresa según el RUT del perfil)
 * y la segunda junta solo esas. De cada una se guardan sus datos, productos y cotizaciones (proveedor, tamaño, monto y
 * si fue seleccionada). El nombre del contacto del comprador no se guarda.
 *
 * Con el RUT de la empresa se registran solos sus resultados: ganada si la seleccionaron, perdida si eligieron a otro
 * y cotizada en los demás casos. Nunca se pisa un resultado que la empresa marcó a mano.
 *
 * La primera pasada también aprende el vocabulario del rubro (tabla vocabulario_ca): para cada palabra de los nombres,
 * cuántas Compras Ágiles la traían y cuántas de esas compraban productos del rubro de cada empresa.
 */

require_once __DIR__ . '/ingesta_zip.php';
require_once __DIR__ . '/compra_agil.php';
require_once __DIR__ . '/inteligencia.php';

const COT_BASE_URL = 'https://transparenciachc.blob.core.windows.net/trnspchc/';
const COT_LOTE = 200;

function urlCotMes(string $mes): string
{
    return COT_BASE_URL . 'COT_' . validarMes($mes) . '.zip';
}

/** Estado de la Compra Ágil según el texto del ZIP ("Proveedor seleccionado" → proveedor_seleccionado). */
function estadoCompraAgilZip(?string $texto): string
{
    $norm = str_replace(' ', '_', normalizarTexto((string) $texto));
    return isset(ESTADOS_COMPRA_AGIL[$norm]) ? $norm : ($norm !== '' ? mb_substr($norm, 0, 30) : 'cerrada');
}

/** Código de región (1–16) a partir del nombre que trae el ZIP. */
function regionCodigoDesdeTexto(?string $region): ?int
{
    $r = normalizarTexto((string) $region);
    foreach (['arica' => 15, 'tarapaca' => 1, 'antofagasta' => 2, 'atacama' => 3, 'coquimbo' => 4, 'valparaiso' => 5, 'metropolitana' => 13,
        'higgins' => 6, 'maule' => 7, 'nuble' => 16, 'biobio' => 8, 'araucania' => 9, 'los rios' => 14, 'los lagos' => 10, 'aysen' => 11,
        'magallanes' => 12] as $clave => $codigo) {
        if (str_contains($r, $clave)) {
            return $codigo;
        }
    }
    return null;
}

/** Lo que define qué Compras Ágiles se guardan: prefijos UNSPSC, una expresión con los servicios y los RUT propios. */
function criteriosHistorialCa(array $perfiles): array
{
    $prefijos = [];
    $terminos = [];
    $ruts = [];
    foreach ($perfiles as $accountId => $p) {
        foreach ($p['rubros_unspsc'] as $prefijo) {
            $prefijos[(string) $prefijo] = true;
        }
        foreach ($p['servicios'] as $t) {
            if (($n = normalizarTexto((string) $t)) !== '') {
                $terminos[$n] = preg_quote($n, '/');
            }
        }
        if (($rut = normalizarRut($p['rut_empresa'] ?? null)) !== null) {
            $ruts[$rut] = $accountId;
        }
    }
    return [
        'prefijos' => array_keys($prefijos),
        'patron' => $terminos ? '/(^| )(' . implode('|', $terminos) . ')(s|es)?( |$)/' : null,
        'ruts' => $ruts,
    ];
}

/** Recorre las filas de todos los CSV del ZIP: fn(array $fila con nombres de columna) por cada una. */
function recorrerCot(string $archivo, callable $porFila): int
{
    $zip = new ZipArchive();
    if ($zip->open($archivo) !== true) {
        throw new RuntimeException("No se pudo abrir el ZIP $archivo");
    }
    $filas = 0;
    try {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nombre = (string) $zip->getNameIndex($i);
            if (!str_ends_with(strtolower($nombre), '.csv')) {
                continue;
            }
            $stream = $zip->getStream($nombre);
            $encabezado = fgetcsv($stream, 0, ';', '"', '');
            if (!$encabezado) {
                fclose($stream);
                continue;
            }
            $columnas = array_map(static fn ($c): string => trim((string) mb_convert_encoding((string) $c, 'UTF-8', 'Windows-1252'), " \"\u{FEFF}"), $encabezado);
            while (($valores = fgetcsv($stream, 0, ';', '"', '')) !== false) {
                if (count($valores) !== count($columnas)) {
                    continue;
                }
                $filas++;
                $porFila(array_combine($columnas, $valores));
            }
            fclose($stream);
        }
    } finally {
        $zip->close();
    }
    return $filas;
}

/** Texto del CSV (Windows-1252) a UTF-8 limpio; "NA" y vacío son null. */
function textoCot(?string $valor, int $max = 0): ?string
{
    return $valor === null ? null : textoLimpio(mb_convert_encoding($valor, 'UTF-8', 'Windows-1252'), $max);
}

/**
 * Descarga (si cambió) y procesa el ZIP de cotizaciones de un mes.
 * Opciones: forzar (aunque no haya cambiado), archivo (ZIP local, para tests).
 */
function ingestarCotizacionesMes(string $mes, array $opciones = []): array
{
    $mes = validarMes($mes);
    $fuente = "cot:$mes";
    $url = urlCotMes($mes);
    $db = getDB();
    $archivo = $opciones['archivo'] ?? null;
    $remoto = ['status' => 200, 'last_modified' => null, 'etag' => null, 'bytes' => $archivo ? filesize($archivo) : null];
    if ($archivo === null) {
        $remoto = cabecerasRemotas($url);
        if ($remoto['status'] === 404) {
            return ['fuente' => $fuente, 'estado' => 'no_publicado'];
        }
        if ($remoto['status'] !== 200) {
            throw new RuntimeException("HEAD $url respondió {$remoto['status']}");
        }
        $previo = ultimoCorte($fuente, ['completado']);
        if (empty($opciones['forzar']) && $previo && $previo['last_modified_remoto'] === $remoto['last_modified']
            && (int) $previo['bytes'] === (int) $remoto['bytes']) {
            return ['fuente' => $fuente, 'estado' => 'sin_cambios', 'last_modified' => $remoto['last_modified']];
        }
    }
    $db->prepare("INSERT INTO fuentes_cortes (fuente, url, last_modified_remoto, etag, bytes, estado, inicio) VALUES (?, ?, ?, ?, ?, 'descargando', NOW())")
        ->execute([$fuente, $url, $remoto['last_modified'], $remoto['etag'], $remoto['bytes']]);
    $corteId = (int) $db->lastInsertId();
    try {
        if ($archivo === null) {
            $archivo = sprintf('%s/storage/fuentes/cot_%s_%s.zip', dirname(__DIR__), $mes, date('Ymd-His'));
            descargarArchivo($url, $archivo);
        }
        $db->prepare("UPDATE fuentes_cortes SET estado = 'procesando', archivo = ?, sha256 = ?, bytes = ? WHERE id = ?")
            ->execute([$archivo, hash_file('sha256', $archivo), filesize($archivo), $corteId]);
        $r = procesarCotizaciones($archivo, $mes);
        $db->prepare("UPDATE fuentes_cortes SET estado = 'completado', filas = ?, fila_progreso = ?, licitaciones_upsert = ?, nuevas = ?, fin = NOW() WHERE id = ?")
            ->execute([$r['filas'], $r['filas'], $r['guardadas'], $r['nuevas'], $corteId]);
        if (empty($opciones['archivo'])) {
            foreach (array_slice(array_reverse(glob(dirname(__DIR__) . "/storage/fuentes/cot_{$mes}_*.zip") ?: []), 1) as $viejo) {
                @unlink($viejo);
            }
        }
        return ['fuente' => $fuente, 'estado' => 'completado'] + $r;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $db->prepare("UPDATE fuentes_cortes SET estado = 'error', error = ?, fin = NOW() WHERE id = ?")->execute([mb_substr($e->getMessage(), 0, 1000), $corteId]);
        throw $e;
    }
}

/** Las dos pasadas sobre el ZIP, el vocabulario del rubro y el guardado. */
function procesarCotizaciones(string $archivo, string $mes): array
{
    $perfiles = perfilesActivos();
    $criterios = criteriosHistorialCa($perfiles);
    $prefijosPorCuenta = array_map(static fn (array $p): array => array_map('strval', $p['rubros_unspsc']), $perfiles);
    refrescarOrganismosNombres();

    // 1. Qué Compras Ágiles sirven (por producto, por texto o porque cotizó la empresa) y, de todas, las palabras del
    //    nombre y en qué rubros caen sus productos.
    $palabras = [];
    $enRubro = [];
    $relevantes = [];
    $filas = recorrerCot($archivo, static function (array $f) use ($criterios, $prefijosPorCuenta, &$palabras, &$enRubro, &$relevantes): void {
        $codigo = strtoupper(trim($f['CodigoCotizacion'] ?? ''));
        if ($codigo === '') {
            return;
        }
        if (!isset($palabras[$codigo])) {
            $nombre = textoCot($f['NombreCotizacion'] ?? null) ?? '';
            $palabras[$codigo] = implode(' ', palabrasNombre($nombre));
            if ($criterios['patron'] !== null && preg_match($criterios['patron'], normalizarTexto($nombre . ' ' . (textoCot($f['DescripcionCotizacion'] ?? null) ?? '')))) {
                $relevantes[$codigo] = true;
            }
        }
        $producto = (string) ($f['CodigoProducto'] ?? '');
        if ($producto !== '') {
            foreach ($prefijosPorCuenta as $accountId => $prefijos) {
                if (isset($enRubro[$codigo][$accountId])) {
                    continue;
                }
                foreach ($prefijos as $prefijo) {
                    if (str_starts_with($producto, $prefijo)) {
                        $enRubro[$codigo][$accountId] = true;
                        $relevantes[$codigo] = true;
                        break;
                    }
                }
            }
        }
        if (!isset($relevantes[$codigo]) && $criterios['ruts'] && isset($criterios['ruts'][normalizarRut($f['RUTProveedor'] ?? null) ?? ''])) {
            $relevantes[$codigo] = true;
        }
    });
    $total = count($palabras);
    $vocabulario = guardarVocabularioCa($mes, $palabras, $enRubro);
    unset($palabras, $enRubro);

    // 2. Juntar las filas de las que sirven.
    $cas = [];
    recorrerCot($archivo, static function (array $f) use (&$relevantes, &$cas): void {
        $codigo = strtoupper(trim($f['CodigoCotizacion'] ?? ''));
        if (!isset($relevantes[$codigo])) {
            return;
        }
        if (!isset($cas[$codigo])) {
            $monto = decimalONulo(str_replace(',', '.', (string) ($f['MontoTotalDisponble'] ?? '')));
            $cas[$codigo] = ['ca' => [
                'codigo' => $codigo,
                'nombre' => textoCot($f['NombreCotizacion'] ?? null, 500) ?? $codigo,
                'descripcion' => textoCot($f['DescripcionCotizacion'] ?? null, 20000),
                'estado' => estadoCompraAgilZip(textoCot($f['Estado'] ?? null)),
                'organismo_nombre' => textoCot($f['NombreOOPP'] ?? null, 255) ?? 'Organismo no informado',
                'organismo_rut' => normalizarRut($f['RUTUnidaddeCompra'] ?? null),
                'unidad_compra' => textoCot($f['NombreUnidaddeCompra'] ?? null, 255),
                'region' => textoCot($f['Region'] ?? null, 80),
                'region_codigo' => regionCodigoDesdeTexto(textoCot($f['Region'] ?? null)),
                'fecha_publicacion' => fechaONula($f['FechaPublicacionParaCotizar'] ?? null),
                'fecha_cierre' => fechaONula($f['FechaCierreParaCotizar'] ?? null),
                'plazo_entrega_dias' => enteroONulo($f['PlazoEntrega'] ?? null),
                'direccion_entrega' => textoCot($f['DireccionEntrega'] ?? null, 255),
                'moneda' => 'CLP',
                'monto_disponible' => $monto,
                'monto_clp' => $monto !== null ? round($monto) : null,
                'codigo_oc' => null,
                'motivo' => textoCot($f['MotivoCancelacion'] ?? null, 500),
            ], 'productos' => [], 'cotizaciones' => []];
        }
        $c = &$cas[$codigo];
        $producto = textoCot($f['CodigoProducto'] ?? null, 12);
        $clave = $producto . '|' . ($f['CantidadSolicitada'] ?? '');
        if (!isset($c['productos'][$clave])) {
            $c['productos'][$clave] = ['codigo_producto' => $producto, 'nombre' => textoCot($f['NombreProductoGenerico'] ?? null, 255),
                'descripcion' => textoCot($f['ProductoCotizado'] ?? null, 1000), 'cantidad' => decimalONulo($f['CantidadSolicitada'] ?? null), 'unidad' => null];
        }
        $rut = normalizarRut($f['RUTProveedor'] ?? null);
        if ($rut !== null) {
            $q = &$c['cotizaciones'][$rut];
            $moneda = textoCot($f['moneda'] ?? null, 5) ?? 'CLP';
            $monto = decimalONulo($f['MontoTotal'] ?? null);
            $seleccionada = strtolower(trim((string) ($f['ProveedorSeleccionado'] ?? ''))) === 'si';
            $q = [
                'proveedor_rut' => $rut,
                'proveedor_nombre' => $q['proveedor_nombre'] ?? textoCot($f['RazonSocialProveedor'] ?? null, 255),
                'tamano' => $q['tamano'] ?? textoCot($f['Tamano'] ?? null, 20),
                'moneda' => $moneda,
                'monto_total' => max((float) ($q['monto_total'] ?? 0), (float) $monto) ?: null,
                'seleccionada' => ($q['seleccionada'] ?? false) || $seleccionada,
            ];
            if ($seleccionada) {
                $c['ca']['codigo_oc'] = textoCot($f['CodigoOC'] ?? null, 40) ?? $c['ca']['codigo_oc'];
                $c['ca']['motivo'] ??= textoCot($f['NombreCriterio'] ?? null, 500);
            }
            unset($q);
        }
        unset($c);
    });

    // 3. Guardar por lotes y registrar los resultados de cada empresa que cotizó.
    $stats = ['filas' => $filas, 'compras_agiles' => $total, 'guardadas' => 0, 'nuevas' => 0, 'resultados_propios' => 0, 'vocabulario' => $vocabulario];
    $db = getDB();
    foreach (array_chunk($cas, COT_LOTE, true) as $lote) {
        $db->beginTransaction();
        foreach ($lote as $c) {
            $nuevasAntes = $stats['nuevas'];
            $id = guardarCompraAgilZip($c['ca'], array_values($c['productos']), array_values($c['cotizaciones']), $stats);
            // Afinidad con cada empresa, como las de la API: así la búsqueda muestra el puntaje también en el historial.
            evaluarCompraAgil(compraAgilPorId($id), productosCompraAgil([$id])[$id] ?? [], $perfiles, $stats['nuevas'] > $nuevasAntes);
            foreach ($c['cotizaciones'] as $rut => $q) {
                if (isset($criterios['ruts'][$rut])) {
                    $stats['resultados_propios'] += registrarResultadoPropioCa($criterios['ruts'][$rut], $id, $q, $c['ca']['estado'], $c['cotizaciones']);
                }
            }
        }
        $db->commit();
    }
    return $stats;
}

/**
 * Vocabulario del rubro de un mes: por empresa, las palabras que aparecen en al menos dos nombres de Compras Ágiles de
 * su rubro, con cuántas eran del rubro y cuántas había en total. Reemplaza lo que hubiera de ese mes. Devuelve las filas.
 */
function guardarVocabularioCa(string $mes, array $palabras, array $enRubro): int
{
    $total = [];
    foreach ($palabras as $lista) {
        foreach ($lista === '' ? [] : explode(' ', $lista) as $w) {
            $total[$w] = ($total[$w] ?? 0) + 1;
        }
    }
    $rubro = [];
    foreach ($enRubro as $codigo => $cuentas) {
        foreach (($palabras[$codigo] ?? '') === '' ? [] : explode(' ', $palabras[$codigo]) as $w) {
            foreach ($cuentas as $accountId => $_) {
                $rubro[$accountId][$w] = ($rubro[$accountId][$w] ?? 0) + 1;
            }
        }
    }
    $db = getDB();
    $db->beginTransaction();
    $db->prepare('DELETE FROM vocabulario_ca WHERE mes = ?')->execute([$mes]);
    $ins = $db->prepare('INSERT INTO vocabulario_ca (account_id, mes, palabra, en_rubro, total) VALUES (?,?,?,?,?)');
    $n = 0;
    foreach ($rubro as $accountId => $conteo) {
        foreach ($conteo as $w => $r) {
            if ($r >= 2 && strlen($w) <= 60) {
                $ins->execute([$accountId, $mes, $w, $r, $total[$w]]);
                $n++;
            }
        }
    }
    $db->commit();
    return $n;
}

/**
 * Guarda una Compra Ágil del ZIP. Si ya estaba (por la API), conserva sus fechas con hora, su descripción y sus
 * productos; actualiza el estado mientras no sea final y reemplaza las cotizaciones. Devuelve el id.
 */
function guardarCompraAgilZip(array $ca, array $productos, array $cotizaciones, array &$stats): int
{
    $db = getDB();
    $ca['organismo_codigo'] = organismoPorNombre($ca['organismo_nombre'])['codigo'] ?? null;
    $ca['total_ofertas'] = count($cotizaciones);
    $existe = compraAgilPorCodigo($ca['codigo']);
    $columnas = ['codigo', 'nombre', 'descripcion', 'estado', 'organismo_nombre', 'organismo_rut', 'organismo_codigo', 'unidad_compra', 'region',
        'region_codigo', 'fecha_publicacion', 'fecha_cierre', 'plazo_entrega_dias', 'direccion_entrega', 'moneda', 'monto_disponible', 'monto_clp',
        'total_ofertas', 'codigo_oc', 'motivo'];
    $db->prepare('INSERT INTO compras_agiles (' . implode(', ', $columnas) . ", fuente, detalle_at) VALUES ("
        . implode(', ', array_fill(0, count($columnas), '?')) . ", 'zip', NOW())
        ON DUPLICATE KEY UPDATE
            estado = IF(estado IN ('publicada', 'cerrada'), VALUES(estado), estado),
            descripcion = COALESCE(descripcion, VALUES(descripcion)),
            organismo_codigo = COALESCE(organismo_codigo, VALUES(organismo_codigo)),
            organismo_rut = COALESCE(organismo_rut, VALUES(organismo_rut)),
            region_codigo = COALESCE(region_codigo, VALUES(region_codigo)),
            fecha_publicacion = COALESCE(fecha_publicacion, VALUES(fecha_publicacion)),
            fecha_cierre = COALESCE(fecha_cierre, VALUES(fecha_cierre)),
            plazo_entrega_dias = COALESCE(plazo_entrega_dias, VALUES(plazo_entrega_dias)),
            direccion_entrega = COALESCE(direccion_entrega, VALUES(direccion_entrega)),
            total_ofertas = VALUES(total_ofertas), codigo_oc = COALESCE(VALUES(codigo_oc), codigo_oc), motivo = COALESCE(VALUES(motivo), motivo),
            fuente = 'zip', detalle_at = COALESCE(detalle_at, NOW())")
        ->execute(array_map(static fn (string $c) => $ca[$c] ?? null, $columnas));
    $id = $existe ? (int) $existe['id'] : (int) $db->lastInsertId();
    $stats['guardadas']++;
    $stats['nuevas'] += $existe ? 0 : 1;

    $tieneProductos = $existe && (int) $db->query('SELECT COUNT(*) FROM compra_agil_productos WHERE compra_agil_id = ' . $id)->fetchColumn() > 0;
    if (!$tieneProductos) {
        $ins = $db->prepare('INSERT INTO compra_agil_productos (compra_agil_id, linea, codigo_producto, nombre, descripcion, cantidad, unidad) VALUES (?,?,?,?,?,?,?)');
        foreach (array_slice($productos, 0, 100) as $i => $p) {
            $ins->execute([$id, $i + 1, $p['codigo_producto'], $p['nombre'], $p['descripcion'], $p['cantidad'], $p['unidad']]);
        }
    }
    $db->prepare('DELETE FROM compra_agil_cotizaciones WHERE compra_agil_id = ?')->execute([$id]);
    $ins = $db->prepare('INSERT INTO compra_agil_cotizaciones (compra_agil_id, proveedor_rut, proveedor_nombre, tamano, moneda, monto_total, monto_clp, seleccionada)
        VALUES (?,?,?,?,?,?,?,?)');
    foreach ($cotizaciones as $q) {
        $clp = $q['moneda'] === 'CLP' ? $q['monto_total'] : montoEnClp($q['monto_total'], $q['moneda']);
        $ins->execute([$id, $q['proveedor_rut'], $q['proveedor_nombre'], $q['tamano'], $q['moneda'], $q['monto_total'], $clp !== null ? round($clp) : null,
            $q['seleccionada'] ? 1 : 0]);
    }
    return $id;
}

/** Resultado de la empresa en una Compra Ágil que cotizó. No pisa ganada, perdida ni descartada marcadas a mano. Devuelve 1 si cambió. */
function registrarResultadoPropioCa(int $accountId, int $caId, array $cotizacion, string $estado, array $cotizaciones): int
{
    $otroSeleccionado = (bool) array_filter($cotizaciones, static fn (array $q): bool => $q['seleccionada'] && $q['proveedor_rut'] !== $cotizacion['proveedor_rut']);
    $resultado = match (true) {
        $cotizacion['seleccionada'] => 'ganada',
        $otroSeleccionado || in_array($estado, ['proveedor_seleccionado', 'oc_emitida'], true) => 'perdida',
        default => 'cotizada',
    };
    $stmt = getDB()->prepare("INSERT INTO decisiones_ca (account_id, compra_agil_id, estado) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE estado = IF(estado IN ('interesa', 'cotizada'), VALUES(estado), estado)");
    $stmt->execute([$accountId, $caId, $resultado]);
    return $stmt->rowCount() > 0 ? 1 : 0;
}
