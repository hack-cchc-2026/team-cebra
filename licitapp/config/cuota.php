<?php
/**
 * Controlador único de cuota de la API oficial.
 *
 * Toda llamada a api.mercadopublico.cl pasa por reservarIntento() ANTES de salir. La reserva es un
 * UPDATE condicional (atómico en InnoDB), así que dos procesos simultáneos nunca superan el tope.
 * El día es calendario en hora de Chile (la guía de la API de Compra Ágil indica reinicio por día
 * calendario; confirmar para la API v1 en el piloto). Sin tickets adicionales ni rotación de IP.
 *
 * Dos tipos de freno:
 * - pausa temporal (pausada_hasta): 429 repetidos = límite de velocidad; se reanuda solo.
 * - detención del día (detenida_motivo): ticket rechazado, 401/403 o límite diario explícito.
 */

final class CuotaAgotada extends RuntimeException
{
}

function fechaCuota(): string
{
    return date('Y-m-d'); // bootstrap fija America/Santiago
}

function topeDiario(): int
{
    return max(0, (int) env('CHILECOMPRA_TOPE_DIARIO', '8000'));
}

function topeReintentos(): int
{
    return max(0, (int) env('CHILECOMPRA_TOPE_REINTENTOS', '1000'));
}

/** Reserva un intento; lanza CuotaAgotada si no queda presupuesto, hay una pausa vigente o la cuota del día fue detenida. */
function reservarIntento(bool $esReintento = false): void
{
    $db = getDB();
    $fecha = fechaCuota();
    $db->prepare('INSERT IGNORE INTO api_cuota (fecha) VALUES (?)')->execute([$fecha]);

    $sql = 'UPDATE api_cuota SET intentos = intentos + 1' . ($esReintento ? ', reintentos = reintentos + 1' : '')
        . ' WHERE fecha = ? AND intentos < ? AND detenida_motivo IS NULL AND (pausada_hasta IS NULL OR pausada_hasta <= NOW())'
        . ($esReintento ? ' AND reintentos < ?' : '');
    $params = [$fecha, topeDiario()];
    if ($esReintento) {
        $params[] = topeReintentos();
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    if ($stmt->rowCount() === 0) {
        $estado = estadoCuota();
        throw new CuotaAgotada(match (true) {
            $estado['detenida_motivo'] !== null => 'Cuota detenida hoy: ' . $estado['detenida_motivo'],
            $estado['pausada_hasta'] !== null => "API en pausa hasta {$estado['pausada_hasta']}: {$estado['pausa_motivo']}",
            $esReintento => 'Sin presupuesto de reintentos hoy',
            default => 'Presupuesto diario agotado (' . topeDiario() . ')',
        });
    }
}

function registrarResultadoCuota(bool $ok): void
{
    getDB()->prepare('UPDATE api_cuota SET ' . ($ok ? 'exitos = exitos + 1' : 'errores = errores + 1') . ' WHERE fecha = ?')
        ->execute([fechaCuota()]);
}

/** Bloquea el resto del día (ticket inválido, acceso denegado o límite diario explícito): no se insiste. */
function detenerCuotaHoy(string $motivo): void
{
    $db = getDB();
    $db->prepare('INSERT IGNORE INTO api_cuota (fecha) VALUES (?)')->execute([fechaCuota()]);
    $db->prepare('UPDATE api_cuota SET detenida_motivo = ? WHERE fecha = ?')->execute([mb_substr($motivo, 0, 255), fechaCuota()]);
    logMsg('error', 'Cuota de ChileCompra detenida por hoy', ['motivo' => $motivo]);
}

/** Bloquea las llamadas por unos minutos (límite de velocidad); vale para todos los procesos. */
function pausarCuota(int $minutos, string $motivo): void
{
    $db = getDB();
    $db->prepare('INSERT IGNORE INTO api_cuota (fecha) VALUES (?)')->execute([fechaCuota()]);
    $db->prepare('UPDATE api_cuota SET pausada_hasta = NOW() + INTERVAL ? MINUTE, pausa_motivo = ? WHERE fecha = ?')
        ->execute([$minutos, mb_substr($motivo, 0, 255), fechaCuota()]);
    logMsg('warning', "API de ChileCompra en pausa por $minutos min", ['motivo' => $motivo]);
}

function estadoCuota(): array
{
    $stmt = getDB()->prepare('SELECT * FROM api_cuota WHERE fecha = ?');
    $stmt->execute([fechaCuota()]);
    $fila = $stmt->fetch() ?: ['intentos' => 0, 'reintentos' => 0, 'exitos' => 0, 'errores' => 0, 'detenida_motivo' => null,
        'pausada_hasta' => null, 'pausa_motivo' => null];
    return [
        'fecha' => fechaCuota(),
        'intentos' => (int) $fila['intentos'],
        'reintentos' => (int) $fila['reintentos'],
        'exitos' => (int) $fila['exitos'],
        'errores' => (int) $fila['errores'],
        'tope_interno' => topeDiario(),
        'maximo_oficial' => 10000,
        'disponibles' => max(0, topeDiario() - (int) $fila['intentos']),
        'detenida_motivo' => $fila['detenida_motivo'],
        // Solo se informa una pausa vigente
        'pausada_hasta' => $fila['pausada_hasta'] !== null && strtotime($fila['pausada_hasta']) > time() ? $fila['pausada_hasta'] : null,
        'pausa_motivo' => $fila['pausada_hasta'] !== null && strtotime($fila['pausada_hasta']) > time() ? $fila['pausa_motivo'] : null,
    ];
}
