<?php
/**
 * Sincronización de licitaciones abiertas desde la API oficial (lógica de bin/refrescar_api.php).
 *
 * 1. Una llamada a estado=activas: lo nuevo o cambiado (estado/cierre) va a la cola de detalles.
 *    Prioridad: primero las que por su nombre coinciden con los servicios de algún perfil, y dentro
 *    de cada grupo, las que cierran antes. Las que dejaron de estar activas van con baja prioridad.
 * 2. Vacía la cola con codigo=… hasta el presupuesto disponible (el cliente pone el ritmo).
 * 3. Recalcula la afinidad de lo que cambió.
 *
 * Opciones: max (detalles por corrida), sin_listado, sin_afinidad.
 */

require_once __DIR__ . '/chilecompra_api.php';
require_once __DIR__ . '/cola.php';
require_once __DIR__ . '/afinidad.php';

function prioridadPorCierre(?string $fechaCierre): int
{
    if ($fechaCierre === null) {
        return 30;
    }
    return max(1, (int) floor((strtotime($fechaCierre) - time()) / 86400) + 1);
}

/** Términos de servicio de todos los perfiles activos, normalizados (para priorizar la cola). */
function terminosDePerfiles(): array
{
    $filas = getDB()->query("SELECT p.servicios FROM perfiles p JOIN accounts a ON a.id = p.account_id WHERE a.estado = 'activa'")
        ->fetchAll(PDO::FETCH_COLUMN);
    $terminos = [];
    foreach ($filas as $json) {
        foreach (decodificarJson($json) as $termino) {
            $terminos[normalizarTexto((string) $termino)] = (string) $termino;
        }
    }
    return array_values($terminos);
}

/** Prioridad en la cola (menor = antes): +100 si el nombre no coincide con ningún perfil. */
function prioridadActiva(array $activa, array $terminos): int
{
    $nombre = normalizarTexto($activa['nombre'] ?? '');
    $coincide = $terminos && terminosEncontrados($terminos, $nombre);
    // Acotado a 99 para que una coincidente que cierra en meses nunca quede detrás de una no coincidente.
    return ($coincide ? 0 : 100) + min(99, prioridadPorCierre($activa['fecha_cierre']));
}

function ejecutarRefrescoApi(array $opciones = []): array
{
    $db = getDB();
    $recuperados = recuperarColgados(15);
    $db->exec('DELETE FROM api_llamadas WHERE created_at < NOW() - INTERVAL 30 DAY');
    $resumen = ['recuperados' => $recuperados, 'activas_api' => 0, 'encoladas_nuevas' => 0, 'encoladas_cambio' => 0,
        'encoladas_baja' => 0, 'detalles_ok' => 0, 'detalles_error' => 0, 'no_encontradas' => 0];

    // 1. Listado de activas (1 llamada)
    if (empty($opciones['sin_listado'])) {
        try {
            $activas = listarActivasApi();
            $resumen['activas_api'] = count($activas);
            $terminos = terminosDePerfiles();
            $resumen['priorizadas_por_perfil'] = 0;

            $locales = [];
            foreach (array_chunk(array_keys($activas), 500) as $lote) {
                // Refresco contra la API de ChileCompra: ignora licitaciones privadas, que no vienen de ahí.
                $stmt = $db->prepare("SELECT codigo_externo, codigo_estado, fecha_cierre FROM licitaciones WHERE origen = 'chilecompra' AND codigo_externo IN ("
                    . implode(',', array_fill(0, count($lote), '?')) . ")");
                $stmt->execute($lote);
                foreach ($stmt->fetchAll() as $fila) {
                    $locales[$fila['codigo_externo']] = $fila;
                }
            }
            foreach ($activas as $codigo => $a) {
                $local = $locales[$codigo] ?? null;
                $prioridad = prioridadActiva($a, $terminos);
                if ($local === null) {
                    encolarTrabajo('detalle', $codigo, $prioridad);
                    $resumen['priorizadas_por_perfil'] += $prioridad < 100 ? 1 : 0;
                    $resumen['encoladas_nuevas']++;
                    continue;
                }
                $cierreLocal = $local['fecha_cierre'];
                $cierreDistinto = $a['fecha_cierre'] !== null && $cierreLocal !== null && (esFechaSinHora($cierreLocal)
                    ? substr($cierreLocal, 0, 10) !== substr($a['fecha_cierre'], 0, 10)
                    : $cierreLocal !== $a['fecha_cierre']);
                if ((int) $local['codigo_estado'] !== (int) $a['codigo_estado'] || $cierreDistinto) {
                    encolarTrabajo('detalle', $codigo, $prioridad);
                    $resumen['encoladas_cambio']++;
                }
            }
            // Publicadas en el índice que ya no aparecen como activas: cambiaron de estado.
            // Baja prioridad: el ZIP también las actualizará cuando se abran las ofertas.
            $publicadas = $db->query("SELECT codigo_externo FROM licitaciones WHERE origen = 'chilecompra' AND codigo_estado = 5")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($publicadas as $codigo) {
                if (!isset($activas[$codigo])) {
                    encolarTrabajo('detalle', $codigo, 500);
                    $resumen['encoladas_baja']++;
                }
            }
        } catch (CuotaAgotada $e) {
            logMsg('warning', 'Sin cuota para el listado de activas: ' . $e->getMessage());
        } catch (ErrorApiChileCompra $e) {
            logMsg('error', 'Falló el listado de activas: ' . $e->getMessage());
        }
    }

    // 2. Detalles desde la cola
    $maximo = (int) ($opciones['max'] ?? env('CHILECOMPRA_DETALLES_POR_CORRIDA', '600'));
    $procesados = 0;
    while ($procesados < $maximo && ($trabajo = reclamarTrabajo('detalle')) !== null) {
        try {
            $registro = obtenerDetalleApi($trabajo['clave']);
            if ($registro === null) {
                $resumen['no_encontradas']++;
            } else {
                $db->beginTransaction();
                guardarRegistro($registro, 'api', date('Y-m-d H:i:s'));
                $db->commit();
                $resumen['detalles_ok']++;
            }
            completarTrabajo((int) $trabajo['id']);
        } catch (CuotaAgotada $e) {
            devolverTrabajo($trabajo);
            logMsg('warning', 'Cuota agotada durante los detalles: ' . $e->getMessage());
            break;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            fallarTrabajo($trabajo, $e->getMessage());
            $resumen['detalles_error']++;
        }
        $procesados++;
    }

    // 3. Afinidad de lo nuevo o cambiado
    if (empty($opciones['sin_afinidad']) && $resumen['detalles_ok'] > 0) {
        $resumen['afinidad'] = recalcularAfinidadTodas();
    }

    $resumen['cuota'] = estadoCuota();
    $resumen['cola'] = resumenCola()['detalle'] ?? [];
    return $resumen;
}
