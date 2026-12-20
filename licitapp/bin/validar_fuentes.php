<?php
/**
 * Etapa 1 — Validación de fuentes. No escribe licitaciones; genera un reporte.
 *
 *   (a) Descargas masivas: cabeceras, codificación, filas, códigos, estados, nulos por columna clave,
 *       agrupación, última fecha de cierre (desfase), tiempo y memoria.
 *   (b) API (si hay ticket): estado=activas, fecha=ayer y una muestra de detalles: campos presentes,
 *       latencia y cuota usada (pasa por el controlador de cuota).
 *
 * Uso: php bin/validar_fuentes.php [--meses=2] [--muestra=10] [--sin-api] [--escribir]
 *      --escribir guarda el reporte en docs/etapa1_reporte.md
 */

require __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/ingesta_zip.php';
require_once __DIR__ . '/../config/chilecompra_api.php';
soloCli();

$args = argumentos($argv);
$meses = max(1, (int) ($args['meses'] ?? 2));
$muestra = max(1, min(50, (int) ($args['muestra'] ?? 10)));
$md = ["# Etapa 1 — Reporte de validación de fuentes", '', '_Generado: ' . date('Y-m-d H:i') . ' (hora de Chile) con `php bin/validar_fuentes.php`._', ''];

/* ------------------------------------------------------------------ (a) ZIP */

$md[] = '## Descargas masivas (sin ticket)';
$md[] = '';
$hoy = new DateTimeImmutable('first day of this month');
for ($i = $meses - 1; $i >= 0; $i--) {
    $mes = $hoy->modify("-$i month")->format('Y-m');
    $url = urlZipMes($mes);
    $md[] = "### $mes";
    $md[] = "`$url`";
    $md[] = '';
    try {
        $cab = cabecerasRemotas($url);
        $md[] = sprintf('- HTTP %d · %s bytes · Last-Modified: %s', $cab['status'], number_format((int) $cab['bytes'], 0, ',', '.'), $cab['last_modified'] ?? '—');
        if ($cab['status'] !== 200) {
            $md[] = '';
            continue;
        }
        $local = sys_get_temp_dir() . "/licitapp_validacion_$mes.zip";
        $t0 = microtime(true);
        descargarArchivo($url, $local);
        $tDescarga = microtime(true) - $t0;

        $t0 = microtime(true);
        $zip = new ZipArchive();
        $zip->open($local);
        $codificacion = detectarCodificacionCsv((string) $zip->getFromIndex(0, 65536));
        $stream = $zip->getStream($zip->getNameIndex(0));
        $encabezado = fgetcsv($stream, 0, ';', '"', '');
        if (!is_array($encabezado) || count($encabezado) < 5) {
            $md[] = '- Archivo sin filas todavía (mes recién iniciado o sin licitaciones con ofertas abiertas).';
            $md[] = '';
            continue;
        }
        $indice = indiceEncabezadoCsv($encabezado, $codificacion);
        $clave = ['descripcion', 'sector', 'regionunidad', 'montoestimado', 'fechacierre', 'codigoproductoonu', 'criteriosevaluacion'];
        $nulos = array_fill_keys($clave, 0);
        $filas = 0;
        $codigos = [];
        $bloques = 0;
        $anterior = null;
        $estados = [];
        $maxCierre = '';
        $publicadas = 0;
        while (($v = fgetcsv($stream, 0, ';', '"', '')) !== false) {
            if ($v === [null]) {
                continue;
            }
            $filas++;
            $codigo = (string) campoCsv($v, $indice, 'codigoexterno');
            if ($codigo !== $anterior) {
                $bloques++;
                $anterior = $codigo;
            }
            if (isset($codigos[$codigo])) {
                continue;
            }
            $codigos[$codigo] = true;
            $estado = (string) campoCsv($v, $indice, 'estado');
            $estados[$estado] = ($estados[$estado] ?? 0) + 1;
            $publicadas += (int) campoCsv($v, $indice, 'codigoestado') === 5 ? 1 : 0;
            foreach ($clave as $col) {
                $valor = campoCsv($v, $indice, $col);
                if ($valor === null || trim($valor) === '' || $valor === '1900-01-01' || ($col === 'montoestimado' && (float) str_replace(',', '.', $valor) == 0)) {
                    $nulos[$col]++;
                }
            }
            $cierre = (string) campoCsv($v, $indice, 'fechacierre');
            $maxCierre = max($maxCierre, $cierre);
        }
        $zip->close();
        @unlink($local);
        $n = count($codigos);
        if ($filas === 0) {
            $md[] = sprintf('- Solo encabezado, sin filas todavía (mes recién iniciado). Codificación de la muestra: %s', $codificacion);
            $md[] = '';
            continue;
        }
        arsort($estados);
        $md[] = sprintf('- Codificación: **%s** · %s filas (línea × oferta) · **%s licitaciones** · %s',
            $codificacion, number_format($filas, 0, ',', '.'), number_format($n, 0, ',', '.'),
            $bloques === $n ? 'agrupadas de forma contigua por código' : "**no contiguas** ($bloques bloques)");
        $md[] = '- Estados: ' . implode(' · ', array_map(static fn ($e, $c) => "$e $c", array_keys($estados), $estados));
        $md[] = sprintf('- Publicadas (abiertas) en el archivo: **%d** · última fecha de cierre: **%s**', $publicadas, $maxCierre ?: '—');
        $md[] = '- Vacíos por licitación: ' . implode(' · ', array_map(
            static fn ($c, $k) => sprintf('%s %d%%', $c, $n ? round(100 * $k / $n) : 0), array_keys($nulos), $nulos));
        $md[] = sprintf('- Descarga %.1f s · lectura %.1f s · memoria pico %.1f MB', $tDescarga, microtime(true) - $t0, memory_get_peak_usage() / 1048576);
    } catch (Throwable $e) {
        $md[] = '- ❌ Error: ' . $e->getMessage();
    }
    $md[] = '';
}

/* ------------------------------------------------------------------ (b) API */

$md[] = '## API oficial (con ticket)';
$md[] = '';
if (isset($args['sin-api'])) {
    $md[] = '_Omitida con --sin-api._';
} elseif (!env('CHILECOMPRA_TICKET')) {
    $md[] = '**Pendiente:** falta `CHILECOMPRA_TICKET` en `.env` (se pide en chilecompra.cl/api con Clave Única).';
    $md[] = 'Sin ticket no hay licitaciones abiertas en el índice: el ZIP solo trae procesos con ofertas ya abiertas.';
} else {
    $cuotaAntes = estadoCuota()['intentos'];
    try {
        $t0 = microtime(true);
        $activas = listarActivasApi();
        $md[] = sprintf('- `estado=activas`: **%d** licitaciones en %.1f s', count($activas), microtime(true) - $t0);
        $conHora = count(array_filter($activas, static fn ($a) => $a['fecha_cierre'] && !esFechaSinHora($a['fecha_cierre'])));
        $md[] = sprintf('- Con hora de cierre en el listado: %d%%', count($activas) ? round(100 * $conHora / count($activas)) : 0);

        $ayer = date('dmY', strtotime('-1 day'));
        $t0 = microtime(true);
        $porFecha = llamarApiLicitaciones(['fecha' => $ayer], 'fecha', "fecha=$ayer");
        $md[] = sprintf('- `fecha=%s`: %d licitaciones en %.1f s', $ayer, count($porFecha['Listado']), microtime(true) - $t0);

        $codigos = array_slice(array_keys($activas), 0, $muestra);
        $campos = ['descripcion' => 0, 'region' => 0, 'monto_estimado' => 0, 'items' => 0, 'cierre_con_hora' => 0, 'tipo' => 0];
        $latencias = [];
        foreach ($codigos as $codigo) {
            $t0 = microtime(true);
            $registro = obtenerDetalleApi($codigo);
            $latencias[] = microtime(true) - $t0;
            if ($registro === null) {
                continue;
            }
            $l = $registro['licitacion'];
            $campos['descripcion'] += $l['descripcion'] ? 1 : 0;
            $campos['region'] += $l['region'] ? 1 : 0;
            $campos['monto_estimado'] += $l['monto_estimado'] ? 1 : 0;
            $campos['items'] += $registro['items'] ? 1 : 0;
            $campos['cierre_con_hora'] += $l['fecha_cierre'] && !esFechaSinHora($l['fecha_cierre']) ? 1 : 0;
            $campos['tipo'] += $l['tipo'] ? 1 : 0;
        }
        $k = max(1, count($codigos));
        $md[] = sprintf('- Muestra de %d detalles (`codigo=`): latencia media %.2f s', count($codigos), $latencias ? array_sum($latencias) / count($latencias) : 0);
        $md[] = '- Campos presentes: ' . implode(' · ', array_map(static fn ($c, $v) => sprintf('%s %d%%', $c, round(100 * $v / $k)), array_keys($campos), $campos));
        $md[] = sprintf('- Estimación de carga inicial: %d detalles (1 por activa) ≈ %d%% del tope diario interno (%d)',
            count($activas), round(100 * count($activas) / max(1, topeDiario())), topeDiario());
    } catch (Throwable $e) {
        $md[] = '- ❌ ' . get_class($e) . ': ' . redactarTicket($e->getMessage());
    }
    $md[] = sprintf('- Cuota usada en esta validación: %d intentos', estadoCuota()['intentos'] - $cuotaAntes);
}
$md[] = '';

$reporte = implode("\n", $md) . "\n";
echo $reporte;
if (isset($args['escribir'])) {
    file_put_contents(__DIR__ . '/../docs/etapa1_reporte.md', $reporte);
    fwrite(STDERR, "Reporte guardado en docs/etapa1_reporte.md\n");
}
