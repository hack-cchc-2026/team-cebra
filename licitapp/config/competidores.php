<?php
/** Competidores seguidos por la cuenta; el seguimiento se comparte con su equipo. */

require_once __DIR__ . '/bootstrap.php';

/** Mapa proveedor => fecha de seguimiento, limitado siempre a la cuenta. */
function competidoresSeguidos(int $accountId): array
{
    $stmt = getDB()->prepare('SELECT proveedor_id, created_at FROM competidores_seguidos WHERE account_id = ? ORDER BY created_at DESC, proveedor_id');
    $stmt->execute([$accountId]);
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

/** Acciones explícitas e idempotentes: reenviar un formulario no invierte el estado. */
function cambiarSeguimientoCompetidor(int $accountId, int $proveedorId, bool $seguir, int $usuarioId): void
{
    $db = getDB();
    $usuario = $db->prepare("SELECT u.id FROM usuarios u JOIN accounts a ON a.id = u.account_id
        WHERE u.id = ? AND u.account_id = ? AND u.activo = 1 AND a.estado = 'activa'");
    $usuario->execute([$usuarioId, $accountId]);
    if (!$usuario->fetchColumn()) {
        throw new InvalidArgumentException('No tienes acceso a esta cuenta.');
    }
    $proveedor = $db->prepare('SELECT id FROM proveedores WHERE id = ?');
    $proveedor->execute([$proveedorId]);
    if (!$proveedor->fetchColumn()) {
        throw new InvalidArgumentException('No encontramos ese proveedor.');
    }
    if ($seguir) {
        $db->prepare('INSERT INTO competidores_seguidos (account_id, proveedor_id, creado_por) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE proveedor_id = VALUES(proveedor_id)')->execute([$accountId, $proveedorId, $usuarioId]);
    } else {
        $db->prepare('DELETE FROM competidores_seguidos WHERE account_id = ? AND proveedor_id = ?')->execute([$accountId, $proveedorId]);
    }
}
