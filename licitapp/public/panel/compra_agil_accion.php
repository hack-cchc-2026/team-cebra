<?php
/**
 * Decisión de la empresa sobre una Compra Ágil (formularios POST de la lista y la ficha): cotizar, cotizada, ganada,
 * perdida, descartada o quitar la marca. Vuelve a la página de origen con un mensaje.
 */

require __DIR__ . '/../../config/web.php';
require_once __DIR__ . '/../../config/compra_agil.php';

soloPost();
$u = requerirLogin();
$texto = static fn (string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
// Vuelve a una página del panel (nombre de archivo y consulta); cualquier otra cosa va a la lista.
$volver = preg_match('/^[a-z_]+\.php(\?[^\s#]*)?$/', $texto('volver')) ? $texto('volver') : 'oportunidades.php?tipo=compra_agil';
$estado = $texto('estado');

try {
    guardarDecisionCompraAgil((int) $u['account_id'], mb_substr(trim($texto('codigo')), 0, 40), (int) $u['id'], $estado,
        array_key_exists('nota', $_POST) ? $texto('nota') : null);
    flash('ok', $texto('solo_nota') === '1' ? 'Nota guardada.' : match ($estado) {
        'interesa' => 'Marcada para cotizar: queda en «Cotizando» y te avisamos ' . CA_HORAS_AVISO_CIERRE . ' horas antes del cierre si aún no la cotizas.',
        'cotizada' => 'Marcada como cotizada. Cuando el comprador decida, registra si la ganaste.',
        'ganada' => 'Registrada como ganada.',
        'perdida' => 'Registrada como perdida.',
        'descartada' => 'Descartada: ya no aparece entre las abiertas.',
        default => 'Quitaste la marca: vuelve a las abiertas si sigue abierta.',
    });
} catch (InvalidArgumentException $e) {
    flash('error', $e->getMessage());
}
redirigir('panel/' . $volver);
