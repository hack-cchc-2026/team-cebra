<?php
/**
 * Ingesta de las descargas masivas mensuales de licitaciones (sin ticket, sin consumir cuota).
 *
 * Verificado en Etapa 1: el ZIP solo trae licitaciones con ofertas ya abiertas (cerradas,
 * adjudicadas, desiertas, revocadas). Sirve para histórico y para cerrar en el índice las que
 * la API trajo como publicadas; las oportunidades abiertas salen de la API (refrescar_api.php).
 */

require_once __DIR__ . '/licitaciones_repo.php';

const ZIP_BASE_URL = 'https://transparenciachc.blob.core.windows.net/lic-da/';
const ZIP_LOTE_LICITACIONES = 200;

function urlZipMes(string $mes): string
{
    [$anio, $numMes] = array_map('intval', explode('-', $mes));
    return ZIP_BASE_URL . $anio . '-' . $numMes . '.zip';
}

function validarMes(string $mes): string
{
    if (!preg_match('/^(\d{4})-(\d{1,2})$/', $mes, $m) || (int) $m[2] < 1 || (int) $m[2] > 12) {
        throw new InvalidArgumentException("Mes inválido '$mes' (usar AAAA-MM)");
    }
    return sprintf('%04d-%02d', $m[1], $m[2]);
}

/** HEAD del archivo remoto: status, last_modified, etag, bytes. */
function cabecerasRemotas(string $url): array
{
    $cabeceras = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_NOBODY => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $linea) use (&$cabeceras): int {
            if (str_contains($linea, ':')) {
                [$k, $v] = explode(':', $linea, 2);
                $cabeceras[strtolower(trim($k))] = trim($v);
            }
            return strlen($linea);
        },
    ]);
    curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($status === 0) {
        throw new RuntimeException("Sin respuesta de $url: $error");
    }
    return [
        'status' => $status,
        'last_modified' => $cabeceras['last-modified'] ?? null,
        'etag' => $cabeceras['etag'] ?? null,
        'bytes' => isset($cabeceras['content-length']) ? (int) $cabeceras['content-length'] : null,
    ];
}

function descargarArchivo(string $url, string $destino): void
{
    $fp = fopen($destino, 'wb');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 900,
        CURLOPT_FAILONERROR => true,
    ]);
    $ok = curl_exec($ch);
    $error = curl_error($ch);
    curl_close($ch);
    fclose($fp);
    if (!$ok) {
        @unlink($destino);
        throw new RuntimeException("Descarga fallida de $url: $error");
    }
}

function ultimoCorte(string $fuente, array $estados): ?array
{
    $marcas = implode(',', array_fill(0, count($estados), '?'));
    $stmt = getDB()->prepare("SELECT * FROM fuentes_cortes WHERE fuente = ? AND estado IN ($marcas) ORDER BY id DESC LIMIT 1");
    $stmt->execute(array_merge([$fuente], $estados));
    return $stmt->fetch() ?: null;
}

/**
 * El portal declara un día de desfase respecto de la base productiva: el contenido del ZIP
 * se fecha 24 h antes de su Last-Modified, para no pisar datos más recientes traídos por la API.
 */
function fechaFuenteZip(?string $lastModified, ?string $archivoLocal = null): string
{
    $ts = $lastModified ? strtotime($lastModified) : ($archivoLocal ? filemtime($archivoLocal) : time());
    return date('Y-m-d H:i:s', $ts - 86400);
}

/**
 * Descarga (si cambió) y procesa el ZIP de un mes.
 * Opciones: forzar (ignora "sin cambios"), dry (solo cuenta), archivo (ZIP local, para tests).
 */
function ingestarMes(string $mes, array $opciones = []): array
{
    $mes = validarMes($mes);
    $fuente = "zip:$mes";
    $url = urlZipMes($mes);
    $dry = !empty($opciones['dry']);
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
        if (empty($opciones['forzar']) && $previo
            && $previo['last_modified_remoto'] === $remoto['last_modified']
            && (int) $previo['bytes'] === (int) $remoto['bytes']) {
            return ['fuente' => $fuente, 'estado' => 'sin_cambios', 'last_modified' => $remoto['last_modified']];
        }
    }

    // ¿Quedó una ingesta a medias del mismo archivo remoto? Se reanuda desde su último lote confirmado.
    $corte = null;
    $filaInicio = 0;
    if (!$dry && $archivo === null) {
        $pendiente = ultimoCorte($fuente, ['procesando']);
        if ($pendiente && $pendiente['last_modified_remoto'] === $remoto['last_modified']
            && (int) $pendiente['bytes'] === (int) $remoto['bytes'] && is_file((string) $pendiente['archivo'])) {
            $corte = $pendiente;
            $archivo = $pendiente['archivo'];
            $filaInicio = (int) $pendiente['fila_progreso'];
            logMsg('info', "Reanudando $fuente desde la fila $filaInicio");
        }
    }

    if ($corte === null && !$dry) {
        $db->prepare("INSERT INTO fuentes_cortes (fuente, url, last_modified_remoto, etag, bytes, estado, inicio)
            VALUES (?, ?, ?, ?, ?, 'descargando', NOW())")
            ->execute([$fuente, $url, $remoto['last_modified'], $remoto['etag'], $remoto['bytes']]);
        $corte = ['id' => (int) $db->lastInsertId()];
    }

    try {
        if ($archivo === null) {
            $dir = dirname(__DIR__) . '/storage/fuentes';
            $archivo = sprintf('%s/lic-da_%s_%s.zip', $dir, $mes, date('Ymd-His'));
            descargarArchivo($url, $archivo);
        }
        $sha = hash_file('sha256', $archivo);
        if (!$dry) {
            $db->prepare("UPDATE fuentes_cortes SET estado = 'procesando', archivo = ?, sha256 = ?, bytes = ? WHERE id = ?")
                ->execute([$archivo, $sha, filesize($archivo), $corte['id']]);
        }

        $resultado = procesarZip($archivo, fechaFuenteZip($remoto['last_modified'], $archivo), $filaInicio, $dry,
            $dry ? null : (int) $corte['id']);

        if (!$dry) {
            $db->prepare("UPDATE fuentes_cortes SET estado = 'completado', filas = ?, fila_progreso = ?, licitaciones_upsert = ?,
                nuevas = ?, cambiadas = ?, fin = NOW() WHERE id = ?")
                ->execute([$resultado['filas'], $resultado['filas'], $resultado['licitaciones'],
                    $resultado['nuevas'], $resultado['cambiadas'], $corte['id']]);
            if (empty($opciones['archivo'])) {
                limpiarZipsAntiguos($mes);
            }
        }
        return ['fuente' => $fuente, 'estado' => $dry ? 'dry' : 'completado', 'sha256' => $sha] + $resultado;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if (!$dry && $corte) {
            $db->prepare("UPDATE fuentes_cortes SET estado = 'error', error = ?, fin = NOW() WHERE id = ?")
                ->execute([mb_substr($e->getMessage(), 0, 1000), $corte['id']]);
        }
        throw $e;
    }
}

/** Código de licitación válido ("1057417-24-LR25"); en marzo de 2026 el ZIP trae filas dañadas con códigos como "2446;68-LE26". */
const PATRON_CODIGO_LICITACION = '/^\d+-\d+-[A-Z0-9]+$/i';

/**
 * Lee el CSV en streaming. Las filas vienen agrupadas por CodigoExterno (una por línea × oferta):
 * al cambiar de código se guarda la licitación acumulada.
 */
function procesarZip(string $archivo, string $sourceUpdatedAt, int $filaInicio, bool $dry, ?int $corteId): array
{
    $zip = new ZipArchive();
    if ($zip->open($archivo) !== true || $zip->numFiles < 1) {
        throw new RuntimeException("ZIP ilegible: $archivo");
    }
    $codificacion = detectarCodificacionCsv((string) $zip->getFromIndex(0, 65536));
    $stream = $zip->getStream($zip->getNameIndex(0));
    $db = getDB();

    $stats = ['filas' => 0, 'licitaciones' => 0, 'nuevas' => 0, 'cambiadas' => 0, 'iguales' => 0, 'no_contiguos' => 0,
        'mal_formadas' => 0, 'codificacion' => $codificacion];
    $encabezado = fgetcsv($stream, 0, ';', '"', '');
    if (!is_array($encabezado) || count($encabezado) < 5) {
        $zip->close();
        return $stats; // mes sin datos todavía
    }
    $indice = indiceEncabezadoCsv($encabezado, $codificacion);

    $vistos = [];
    $actual = null;
    $loteAbierto = 0;
    $fila = 0;

    $guardar = static function (array $registro) use (&$stats, &$vistos, $sourceUpdatedAt, $dry): void {
        $codigo = $registro['licitacion']['codigo_externo'];
        if (isset($vistos[$codigo])) {
            $stats['no_contiguos']++;
        }
        $vistos[$codigo] = true;
        $stats['licitaciones']++;
        if ($dry) {
            return;
        }
        $res = guardarRegistro($registro, 'zip', $sourceUpdatedAt);
        $stats[$res === 'nueva' ? 'nuevas' : ($res === 'cambiada' ? 'cambiadas' : 'iguales')]++;
    };

    if (!$dry) {
        $db->beginTransaction();
    }
    while (($valores = fgetcsv($stream, 0, ';', '"', '')) !== false) {
        $fila++;
        if ($fila <= $filaInicio) {
            continue;
        }
        if ($valores === [null]) {
            continue; // línea vacía
        }
        if (count($valores) !== count($encabezado)) {
            // Fila dañada en origen (marzo de 2026 trae texto cortado con comillas sueltas): sus columnas no calzan.
            $stats['mal_formadas']++;
            continue;
        }
        $codigo = textoLimpio(campoCsv($valores, $indice, 'codigoexterno'), 40);
        if ($codigo === null) {
            continue;
        }
        if (!preg_match(PATRON_CODIGO_LICITACION, $codigo)) {
            $stats['mal_formadas']++; // texto dañado que justo calzó en número de columnas
            continue;
        }
        if ($actual !== null && $actual['licitacion']['codigo_externo'] !== $codigo) {
            $guardar($actual);
            $actual = null;
            $loteAbierto++;
            if (!$dry && $loteAbierto >= ZIP_LOTE_LICITACIONES) {
                // Todo lo anterior a esta fila quedó guardado: punto seguro para reanudar.
                $db->prepare('UPDATE fuentes_cortes SET fila_progreso = ?, filas = ? WHERE id = ?')
                    ->execute([$fila - 1, $fila - 1, $corteId]);
                $db->commit();
                $db->beginTransaction();
                $loteAbierto = 0;
            }
        }
        if ($actual === null) {
            $actual = ['licitacion' => licitacionDesdeCsv($valores, $indice), 'items' => [], 'ofertas' => []];
        }
        $item = itemDesdeCsv($valores, $indice);
        if ($item !== null && !isset($actual['items'][$item['correlativo']])) {
            $actual['items'][$item['correlativo']] = $item;
        }
        // Cada fila es una línea ofertada por un proveedor: se suman por proveedor.
        $oferta = ofertaDesdeCsv($valores, $indice);
        if ($oferta !== null) {
            acumularOferta($actual['ofertas'], $oferta);
        }
    }
    if ($actual !== null) {
        $guardar($actual);
    }
    if (!$dry) {
        $db->commit();
    }
    $zip->close();
    $stats['filas'] = $fila;
    if ($stats['no_contiguos'] > 0) {
        logMsg('warning', "El CSV trae {$stats['no_contiguos']} códigos repartidos en bloques no contiguos", ['archivo' => basename($archivo)]);
    }
    if ($stats['mal_formadas'] > 0) {
        logMsg('warning', "Se omitieron {$stats['mal_formadas']} filas con columnas de más o de menos", ['archivo' => basename($archivo)]);
    }
    return $stats;
}

function limpiarZipsAntiguos(string $mes): void
{
    $conservar = max(1, (int) env('INGESTA_ZIP_CONSERVAR', '2'));
    $archivos = glob(dirname(__DIR__) . "/storage/fuentes/lic-da_{$mes}_*.zip") ?: [];
    rsort($archivos);
    foreach (array_slice($archivos, $conservar) as $viejo) {
        @unlink($viejo);
    }
}
