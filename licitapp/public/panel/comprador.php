<?php
/**
 * Ficha de un comprador (organismo) para la cuenta: cuánto gasta en el rubro, cuándo compra, a quién le
 * compra, qué contratos vencen, qué tiene abierto y la relación de la empresa con él.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require_once __DIR__ . '/../../config/inteligencia.php';
require __DIR__ . '/../../config/vistas_mercado.php';
require __DIR__ . '/../../config/cuentas.php';
require __DIR__ . '/../../config/vistas_cuentas.php';
require_once __DIR__ . '/../../config/expediente.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$codigo = is_string($_GET['codigo'] ?? null) ? mb_substr(trim($_GET['codigo']), 0, 20) : '';
$c = $codigo !== '' ? fichaComprador($cuenta, $codigo) : null;

if ($c === null) {
    http_response_code(404);
    shellInicio('compradores', 'Comprador no encontrado', $u); ?>
    <div class="vacio"><span class="vacio-icono"><?= icono('edificio', 28) ?></span><h2>No encontramos ese comprador</h2>
      <p>Puede que no tenga licitaciones en los últimos <?= MESES_MERCADO ?> meses.</p><a class="btn" href="compradores.php">Ver compradores<?= icono('flecha', 16) ?></a></div>
    <?php shellFin();
    exit;
}

$objetivo = cuentaPorOrganismo($cuenta, $codigo);
$esObjetivo = $objetivo !== null && $objetivo['activa'];
$nivelSugerido = $esObjetivo ? null : (puntajeCuentas($cuenta)[$codigo]['nivel_sugerido'] ?? 2);
$silencio = ventanasSilencio($cuenta, [$codigo])[$codigo] ?? [];
$compras = comprasAgilesDeOrganismo($cuenta, $codigo, 5);

require __DIR__ . '/../../config/vista_comprador.php';
shellInicio('compradores', nombrePropio($c['nombre']), $u);
vistaComprador($c, $objetivo, $nivelSugerido, $silencio, $compras, perfilEvaluacionComprador($cuenta, $codigo));
shellFin();
