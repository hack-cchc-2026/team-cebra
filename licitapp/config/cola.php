<?php
/**
 * Cola de trabajos en MySQL (patrón correo_envios del SaaS de referencia).
 *
 * Mejora respecto de la referencia: recuperarColgados() devuelve a 'pendiente' los trabajos
 * que quedaron en 'procesando' porque el proceso murió (cPanel corta crons largos).
 */

const COLA_BACKOFF_MINUTOS = [1 => 5, 2 => 15, 3 => 60, 4 => 240];
const COLA_INTENTOS_MAX = 5;

/**
 * Encola sin duplicar (UNIQUE tipo+clave). Si ya existía conserva la prioridad más urgente;
 * si estaba terminado o fallido, lo reabre.
 */
function encolarTrabajo(string $tipo, string $clave, int $prioridad = 100, string $origen = 'sync', ?int $accountId = null): void
{
    // En ON DUPLICATE KEY UPDATE las asignaciones se evalúan en orden: 'estado' va al final
    // para que las condiciones anteriores vean el estado previo.
    getDB()->prepare("INSERT INTO trabajos (tipo, clave, prioridad, origen, account_id) VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            prioridad = IF(estado IN ('hecho','fallido'), VALUES(prioridad), LEAST(prioridad, VALUES(prioridad))),
            intentos = IF(estado IN ('hecho','fallido'), 0, intentos),
            programado_en = IF(estado IN ('hecho','fallido'), NOW(), programado_en),
            origen = IF(estado IN ('hecho','fallido'), VALUES(origen), origen),
            account_id = IF(estado IN ('hecho','fallido'), VALUES(account_id), account_id),
            estado = IF(estado IN ('hecho','fallido'), 'pendiente', estado)")
        ->execute([$tipo, $clave, $prioridad, $origen, $accountId]);
}

function recuperarColgados(int $minutos = 15): int
{
    $stmt = getDB()->prepare("UPDATE trabajos SET estado = 'pendiente'
        WHERE estado = 'procesando' AND reclamado_at < NOW() - INTERVAL ? MINUTE");
    $stmt->execute([$minutos]);
    return $stmt->rowCount();
}

/** Reclama el siguiente trabajo de forma atómica; null si no hay. */
function reclamarTrabajo(string $tipo): ?array
{
    $db = getDB();
    for ($i = 0; $i < 5; $i++) {
        $stmt = $db->prepare("SELECT * FROM trabajos WHERE tipo = ? AND estado = 'pendiente' AND programado_en <= NOW()
            ORDER BY prioridad, programado_en, id LIMIT 1");
        $stmt->execute([$tipo]);
        $trabajo = $stmt->fetch();
        if (!$trabajo) {
            return null;
        }
        $upd = $db->prepare("UPDATE trabajos SET estado = 'procesando', intentos = intentos + 1, reclamado_at = NOW()
            WHERE id = ? AND estado = 'pendiente'");
        $upd->execute([$trabajo['id']]);
        if ($upd->rowCount() === 1) {
            $trabajo['intentos'] = (int) $trabajo['intentos'] + 1;
            return $trabajo;
        }
        // Otro proceso lo tomó primero: probar con el siguiente.
    }
    return null;
}

function completarTrabajo(int $id): void
{
    getDB()->prepare("UPDATE trabajos SET estado = 'hecho', ultimo_error = NULL WHERE id = ?")->execute([$id]);
}

/** Reprograma con espera creciente; al llegar al máximo queda 'fallido'. */
function fallarTrabajo(array $trabajo, string $error): void
{
    $intentos = (int) $trabajo['intentos'];
    if ($intentos >= COLA_INTENTOS_MAX) {
        getDB()->prepare("UPDATE trabajos SET estado = 'fallido', ultimo_error = ? WHERE id = ?")
            ->execute([mb_substr($error, 0, 500), $trabajo['id']]);
        return;
    }
    $espera = COLA_BACKOFF_MINUTOS[$intentos] ?? 720;
    getDB()->prepare("UPDATE trabajos SET estado = 'pendiente', ultimo_error = ?, programado_en = NOW() + INTERVAL ? MINUTE WHERE id = ?")
        ->execute([mb_substr($error, 0, 500), $espera, $trabajo['id']]);
}

/** Devuelve el trabajo a la cola sin contar el intento (p. ej. se agotó la cuota antes de llamar). */
function devolverTrabajo(array $trabajo): void
{
    getDB()->prepare("UPDATE trabajos SET estado = 'pendiente', intentos = GREATEST(intentos - 1, 0) WHERE id = ?")
        ->execute([$trabajo['id']]);
}

function resumenCola(): array
{
    $filas = getDB()->query("SELECT tipo, estado, COUNT(*) n FROM trabajos GROUP BY tipo, estado")->fetchAll();
    $resumen = [];
    foreach ($filas as $f) {
        $resumen[$f['tipo']][$f['estado']] = (int) $f['n'];
    }
    return $resumen;
}
