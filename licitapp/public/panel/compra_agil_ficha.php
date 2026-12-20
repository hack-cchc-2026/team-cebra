<?php
/**
 * Ficha de una Compra Ágil: estado, cierre y llamado, decisión, qué piden (descripción y productos), afinidad explicada,
 * cómo cotizar, nota del equipo y otras del mismo comprador. La cotización se ingresa en Mercado Público.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require __DIR__ . '/../../config/vistas_mercado.php';
require __DIR__ . '/../../config/cuentas.php';
require __DIR__ . '/../../config/vistas_cuentas.php';
require __DIR__ . '/../../config/vistas_compra_agil.php';
require_once __DIR__ . '/../../config/inteligencia.php';
require __DIR__ . '/../../config/precios.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$codigo = strtoupper(trim((string) ($_GET['codigo'] ?? '')));
if (!preg_match('/^[A-Z0-9][A-Z0-9\-]{2,39}$/', $codigo)) {
    http_response_code(400);
    exit('Código inválido');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verificarCsrf();
    if (($_POST['accion'] ?? '') === 'pedir_detalle') {
        // Cada pedido gasta cuota de la API: tope diario por empresa (el mismo que para las licitaciones vía API).
        $hoy = getDB()->prepare("SELECT COUNT(*) FROM trabajos WHERE tipo = 'detalle_ca' AND origen = 'usuario' AND account_id = ? AND created_at >= CURDATE()");
        $hoy->execute([$cuenta]);
        if ((int) $hoy->fetchColumn() >= (int) env('API_SOLICITUDES_DETALLE_DIA', '20')) {
            flash('error', 'Ya pediste muchas Compras Ágiles hoy. Puedes verla en la ficha oficial de Mercado Público.');
        } else {
            encolarTrabajo('detalle_ca', $codigo, 0, 'usuario', $cuenta);
            flash('ok', 'Listo: la pediremos a ChileCompra en la próxima actualización (cada 15 minutos).');
        }
    }
    redirigir('panel/compra_agil_ficha.php?codigo=' . rawurlencode($codigo));
}

$ca = compraAgilPorCodigo($codigo);
$cola = getDB()->prepare("SELECT COUNT(*) FROM trabajos WHERE tipo = 'detalle_ca' AND clave = ? AND estado IN ('pendiente', 'procesando')");
$cola->execute([$codigo]);
$enCola = (int) $cola->fetchColumn() > 0;

shellInicio('oportunidades', $ca ? tituloLegible($ca['nombre']) : $codigo, $u);

if (!$ca): ?>
  <a class="volver" href="oportunidades.php?tipo=compra_agil"><?= icono('atras', 16) ?>Oportunidades · Compra Ágil</a>
  <div class="vacio">
    <h2>Aún no tenemos la Compra Ágil <?= e($codigo) ?></h2>
    <p><?= $enCola ? 'Ya la pedimos a ChileCompra: llega en la próxima actualización.' : 'Puede ser muy reciente o anterior a lo cargado. Podemos pedirla a ChileCompra en la próxima actualización.' ?></p>
    <div class="acciones" style="justify-content:center;margin-top:16px">
      <?php if (!$enCola): ?><form method="post"><?= campoCsrf() ?><input type="hidden" name="accion" value="pedir_detalle"><button class="btn primario">Pedir esta Compra Ágil</button></form><?php endif; ?>
      <a class="btn" href="<?= e(enlaceFichaCompraAgil($codigo)) ?>" target="_blank" rel="noopener noreferrer">Ver en Mercado Público <?= icono('externo', 16) ?></a>
    </div>
  </div>
<?php shellFin(); exit; endif;

$id = (int) $ca['id'];
$productos = productosCompraAgil([$id])[$id] ?? [];
$perfil = cargarPerfil($cuenta);
$a = $perfil ? afinidadCompraAgil($perfil, $ca, $productos) : null;
$score = (int) ($a['score'] ?? 0);
$decision = decisionCompraAgil($cuenta, $id);
$abierta = compraAgilAbierta($ca);
$cuentaObjetivo = $ca['organismo_codigo'] ? cuentaPorOrganismo($cuenta, $ca['organismo_codigo']) : null;
$otras = $ca['organismo_codigo'] ? array_values(array_filter(comprasAgilesDeOrganismo($cuenta, $ca['organismo_codigo'], 6),
    static fn (array $o): bool => $o['codigo'] !== $ca['codigo'])) : [];
$documentos = decodificarJson($ca['documentos']);
$cotizaciones = cotizacionesCompraAgil($id);
$referencias = referenciasCompraAgil($ca, $productos);
$precioGanar = rangoPrecioPara($cuenta, 'compra_agil', $ca['organismo_codigo'], $ca['organismo_nombre'], $ca['monto_clp'] !== null ? (float) $ca['monto_clp'] : null);
$volver = 'compra_agil_ficha.php?codigo=' . rawurlencode($codigo);
$factores = ['servicios' => 'Lo que vendes', 'sector' => 'Sector del comprador', 'region' => 'Región', 'presupuesto' => 'Presupuesto', 'capacidades' => 'Tus capacidades'];
[$claseVeredicto, $textoVeredicto] = match (true) {
    $a === null => ['ambar', 'Falta configurar el perfil'],
    $a['descartada'] => ['rojo', 'Descartada por tus exclusiones'],
    !$a['coincide_servicios'] => ['', 'No calza con tu perfil'],
    !$abierta => ['', 'Ya no recibe cotizaciones'],
    $ca['detalle_at'] === null => ['ambar', 'Evaluada solo con el nombre'],
    $score >= (int) $perfil['umbral'] => ['verde', 'Vale la pena cotizarla'],
    default => ['', 'Afinidad baja'],
};
$enProceso = in_array($decision['estado'] ?? null, ['interesa', 'cotizada'], true) && in_array($ca['estado'], ['publicada', 'cerrada', 'proveedor_seleccionado'], true);
?>
<a class="volver" href="oportunidades.php?tipo=compra_agil"><?= icono('atras', 16) ?>Oportunidades · Compra Ágil</a>

<section class="ficha-cab">
  <div>
    <div class="chips" style="margin-bottom:12px">
      <?= pillEstadoCa($ca) ?>
      <?= $abierta ? pillCierreCa($ca['fecha_cierre']) : '' ?>
      <?= pillLlamado((int) $ca['convocatoria']) ?>
    </div>
    <h1><?= e(tituloLegible($ca['nombre'])) ?></h1>
    <div class="op-meta">
      <span><?= icono('edificio', 15) ?><?= enlaceComprador($ca['organismo_codigo'], $ca['organismo_nombre']) ?></span>
      <?php if ($ca['region']): ?><span><?= icono('mapa', 15) ?><?= e(regionCorta($ca['region'])) ?></span><?php endif; ?>
      <?php if ($cuentaObjetivo && $cuentaObjetivo['activa']): ?><span><?= icono('objetivo', 15) ?><a href="plan_cuenta.php?codigo=<?= e(rawurlencode($ca['organismo_codigo'])) ?>">Cuenta objetivo: ver plan</a></span><?php endif; ?>
      <span class="tenue"><?= e($ca['codigo']) ?></span>
    </div>
  </div>
  <div class="ficha-puntaje">
    <?= anillo($score) ?>
    <span class="pill punto <?= e($claseVeredicto) ?>"><?= e($textoVeredicto) ?></span>
  </div>
  <div class="ficha-acciones">
    <?= botonesDecisionCa($ca['codigo'], $decision['estado'] ?? null, $volver) ?>
    <a class="btn" href="<?= e(enlaceFichaCompraAgil($ca['codigo'])) ?>" target="_blank" rel="noopener noreferrer"><?= $abierta ? 'Cotizar en Mercado Público' : 'Ver en Mercado Público' ?> <?= icono('externo', 16) ?></a>
  </div>
</section>

<?php if ($enProceso): ?>
  <?= avisoSilencio([['abierta' => $abierta, 'fecha_cierre' => $ca['fecha_cierre'], 'codigo_externo' => $ca['codigo'], 'nombre' => $ca['nombre'], 'tipo' => 'compra_agil']], false) ?>
<?php endif; ?>

<div class="grilla2">
  <div>
    <section class="panel">
      <div class="datos">
        <div class="dato"><small>Cierre</small><strong><?= e(fechaCorta($ca['fecha_cierre'])) ?></strong>
          <?php if ((int) $ca['convocatoria'] === 1 && $ca['fecha_cierre_segundo'] && $abierta): ?><div class="ayuda">Si no hay ofertas convenientes, un segundo llamado cerraría el <?= e(fechaCorta($ca['fecha_cierre_segundo'])) ?></div><?php endif; ?></div>
        <div class="dato"><small>Monto disponible</small><strong><?= $ca['monto_clp'] !== null ? '$' . number_format((float) $ca['monto_clp'], 0, ',', '.') : 'No informado' ?></strong>
          <?php if ($ca['moneda'] && $ca['moneda'] !== 'CLP' && $ca['monto_disponible'] !== null): ?><div class="ayuda"><?= e(rtrim(rtrim(number_format((float) $ca['monto_disponible'], 2, ',', '.'), '0'), ',') . ' ' . $ca['moneda']) ?></div><?php endif; ?></div>
        <div class="dato"><small>Publicada</small><strong><?= e(fechaCorta($ca['fecha_publicacion'])) ?></strong></div>
        <?php if ($ca['plazo_entrega_dias'] !== null): ?><div class="dato"><small>Plazo de entrega</small><strong><?= (int) $ca['plazo_entrega_dias'] ?> <?= (int) $ca['plazo_entrega_dias'] === 1 ? 'día' : 'días' ?></strong></div><?php endif; ?>
        <?php if ($ca['total_ofertas'] !== null): ?><div class="dato"><small>Cotizaciones recibidas</small><strong><?= (int) $ca['total_ofertas'] ?></strong><div class="ayuda">En el llamado actual</div></div><?php endif; ?>
        <?php if ($ca['unidad_compra']): ?><div class="dato"><small>Unidad de compra</small><strong><?= e(nombrePropio($ca['unidad_compra'])) ?></strong></div><?php endif; ?>
        <?php if ($ca['direccion_entrega']): ?><div class="dato"><small>Entrega</small><strong><?= e(nombrePropio($ca['direccion_entrega'])) ?></strong></div><?php endif; ?>
        <?php if ($ca['motivo']): ?><div class="dato"><small>Motivo informado</small><strong><?= e($ca['motivo']) ?></strong></div><?php endif; ?>
        <div class="dato"><small>Datos</small><strong><?= $ca['fuente'] === 'zip' ? 'API y descarga mensual' : 'API oficial' ?></strong><div class="ayuda">Actualizados el <?= e(fechaCorta($ca['updated_at'])) ?></div></div>
      </div>
    </section>

    <section class="panel">
      <h2>Qué piden</h2>
      <?php if ($ca['detalle_at'] === null): ?>
        <div class="aviso" style="margin:12px 0 0"><?= icono('info', 18) ?><div>
          <?php if ($enCola): ?>La descripción y los productos se están descargando: llegan en la próxima actualización (cada 15 minutos).
          <?php else: ?>Solo descargamos automáticamente el detalle de las que calzan con tu perfil. Puedes pedirlo o verlo en la ficha oficial.
            <form method="post" style="margin-top:10px"><?= campoCsrf() ?><input type="hidden" name="accion" value="pedir_detalle"><button class="btn chico">Pedir el detalle</button></form>
          <?php endif; ?></div></div>
      <?php else: ?>
        <?php if ($ca['descripcion']): ?><p style="margin-top:10px"><?= nl2br(e($ca['descripcion'])) ?></p><?php endif; ?>
        <?php if ($productos): ?>
          <div class="tabla-env" style="margin-top:16px"><table>
            <thead><tr><th>Producto o servicio</th><th>Rubro</th><th>Cantidad</th></tr></thead>
            <tbody><?php foreach ($productos as $p): ?>
              <tr><td><?= e(tituloLegible($p['nombre'] ?? 's/i')) ?><?php if ($p['descripcion'] && $p['descripcion'] !== $ca['descripcion']): ?><small><?= e(mb_strimwidth($p['descripcion'], 0, 240, '…')) ?></small><?php endif; ?></td>
                <td class="tenue"><?= e($p['codigo_producto'] ?? '') ?></td>
                <td><?= e(rtrim(rtrim((string) $p['cantidad'], '0'), '.')) ?> <?= e($p['unidad'] ?? '') ?></td></tr>
            <?php endforeach; ?></tbody>
          </table></div>
        <?php endif; ?>
      <?php endif; ?>
    </section>

    <?php if ($cotizaciones): ?>
    <section class="panel">
      <div class="panel-cab"><div><h2>Cotizaciones recibidas</h2><p>Quién cotizó y cuánto, según la descarga mensual de ChileCompra.</p></div></div>
      <div class="tabla-env"><table class="tabla-mercado">
        <thead><tr><th>Proveedor</th><th>Cotizó</th><th>Resultado</th></tr></thead>
        <tbody>
        <?php foreach ($cotizaciones as $q): ?>
          <tr<?= (int) $q['seleccionada'] === 1 ? ' class="fila-propia"' : '' ?>>
            <td><?= e(nombrePropio($q['proveedor_nombre'] ?? 's/i')) ?><small>RUT <?= e($q['proveedor_rut']) ?><?= $q['tamano'] ? ' · ' . e($q['tamano']) : '' ?></small></td>
            <td class="numero"><?= $q['monto_clp'] !== null ? '$' . number_format((float) $q['monto_clp'], 0, ',', '.') : '—' ?></td>
            <td><?= (int) $q['seleccionada'] === 1 ? '<span class="pill verde">' . icono('trofeo', 13) . 'Seleccionada</span>' : '<span class="tenue">No seleccionada</span>' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php if ($ca['motivo']): ?><p class="ayuda" style="margin-top:10px">Criterio del comprador: <?= e($ca['motivo']) ?></p><?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($referencias['filas']): ?>
    <section class="panel">
      <div class="panel-cab"><div><h2>Precios de Compras Ágiles parecidas</h2><p>Ya resueltas en los últimos 12 meses con alguno de los mismos productos; primero las de este comprador.</p></div>
        <?php if ($referencias['n'] >= 3): ?><span class="pill verde" title="Entre el 25 % y el 75 % de <?= (int) $referencias['n'] ?> montos ganadores">Rango típico <?= e(montoCorto($referencias['p25'])) ?> – <?= e(montoCorto($referencias['p75'])) ?></span><?php endif; ?></div>
      <div class="tabla-env"><table class="tabla-mercado">
        <thead><tr><th>Compra Ágil</th><th>Ganó con</th><th class="ocultar-movil">Cantidad</th><th class="ocultar-movil">Cotizaciones</th></tr></thead>
        <tbody>
        <?php foreach ($referencias['filas'] as $rf): ?>
          <tr>
            <td><a class="enlace-fila" href="compra_agil_ficha.php?codigo=<?= e(rawurlencode($rf['codigo'])) ?>"><?= e(mb_strimwidth(tituloLegible($rf['nombre']), 0, 80, '…')) ?></a>
              <small><?= enlaceComprador($rf['organismo_codigo'], $rf['organismo_nombre']) ?> · <?= e(fechaCorta($rf['fecha_publicacion'], false)) ?></small></td>
            <td class="numero">$<?= e(number_format((float) $rf['monto_ganador'], 0, ',', '.')) ?><?php if ($rf['ganador']): ?><small><?= e(nombrePropio($rf['ganador'])) ?></small><?php endif; ?></td>
            <td class="ocultar-movil numero"><?= $rf['cantidad'] !== null ? e(rtrim(rtrim((string) $rf['cantidad'], '0'), '.')) : '—' ?></td>
            <td class="ocultar-movil numero"><?= $rf['total_ofertas'] !== null ? (int) $rf['total_ofertas'] : '—' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </section>
    <?php endif; ?>

    <section class="panel">
      <div class="panel-cab"><div><h2>Documentos adjuntos</h2><p>Se descargan desde la ficha oficial en Mercado Público.</p></div></div>
      <?php if ($documentos): ?>
        <ul class="lista-plana"><?php foreach ($documentos as $d): ?><li><?= icono('nota', 15) ?> <?= e($d) ?></li><?php endforeach; ?></ul>
      <?php else: ?><p class="suave" style="font-size:14px"><?= $ca['detalle_at'] === null && $ca['documentos'] === null ? 'Sin información de adjuntos.' : 'El comprador no adjuntó documentos.' ?></p><?php endif; ?>
      <a class="btn chico" style="margin-top:12px" href="<?= e(enlaceFichaCompraAgil($ca['codigo'])) ?>" target="_blank" rel="noopener noreferrer">Abrir la ficha oficial <?= icono('externo', 15) ?></a>
    </section>
  </div>

  <aside>
    <?= recuadroPrecioGanar($precioGanar) ?>

    <section class="panel">
      <h2>¿Por qué <?= $score ?> puntos?</h2>
      <?php if ($a): ?>
        <p class="resumen-puntaje" style="margin-top:12px"><?= e(resumenAfinidad($a)) ?></p>
        <div class="factores">
          <?php foreach ($a['desglose'] as $clave => $factor):
              $clase = $factor['puntos'] >= $factor['max'] ? 'lleno' : ($factor['puntos'] > 0 ? 'parcial' : 'sin-puntos'); ?>
            <div class="factor">
              <span class="factor-ico <?= $clase ?>"><?= $clase === 'lleno' ? '✓' : ($clase === 'parcial' ? '~' : '–') ?></span>
              <div><strong style="font-weight:500"><?= e($factores[$clave] ?? $clave) ?></strong>
                <?php if ($clave === 'servicios' && !empty($factor['coincidencias']) && $a['coincide_servicios']): ?><div style="margin-top:6px"><?= chipsCoincidencias($factor, 10) ?></div>
                <?php else: ?><p><?= e(implode(' · ', $factor['evidencia'])) ?></p><?php endif; ?></div>
              <span class="pts"><?= (int) $factor['puntos'] ?>/<?= (int) $factor['max'] ?></span>
            </div>
          <?php endforeach; ?>
        </div>
        <?php if ($a['faltantes']): ?><div class="chips" style="margin-top:14px"><?php foreach ($a['faltantes'] as $falta): ?><span class="chip falta"><?= e($falta) ?></span><?php endforeach; ?></div><?php endif; ?>
        <details class="calculo"><summary>Ver el cálculo</summary><p style="margin-top:6px"><?= e($a['formula']) ?>. Cobertura de datos: <?= (int) $a['cobertura'] ?> %. El puntaje mide afinidad con tu perfil, no probabilidad de ganar.</p></details>
      <?php else: ?>
        <p class="suave" style="margin-top:10px">Configura el <a href="perfil.php">perfil de tu empresa</a> para calcular la afinidad.</p>
      <?php endif; ?>
    </section>

    <section class="panel">
      <h2>Cómo cotizar</h2>
      <ul class="lista-check">
        <li><span>Revisa la descripción, los adjuntos y los requisitos en la ficha oficial.</span></li>
        <li><span><?= (int) $ca['convocatoria'] === 2 ? 'Segundo llamado: puede cotizar cualquier empresa.' : 'Primer llamado: solo cotizan empresas de menor tamaño (ventas anuales hasta 100.000 UF).' ?></span></li>
        <li><span><?= $abierta ? 'Ingresa la cotización en Mercado Público antes del cierre: ' . e(fechaCorta($ca['fecha_cierre'])) . '.' : 'El plazo para cotizar ya terminó.' ?></span></li>
        <li><span>Mientras se evalúa, consulta solo por Mercado Público: nada de contacto directo con quien compra.</span></li>
        <li><span>Marca «Ya cotizamos» aquí para seguir el resultado.</span></li>
      </ul>
    </section>

    <?php if ($decision): ?>
    <section class="panel">
      <h2>Nota del equipo</h2>
      <form method="post" action="compra_agil_accion.php" class="form" style="margin-top:12px"><?= campoCsrf() ?>
        <input type="hidden" name="codigo" value="<?= e($ca['codigo']) ?>"><input type="hidden" name="estado" value="<?= e($decision['estado']) ?>">
        <input type="hidden" name="solo_nota" value="1"><input type="hidden" name="volver" value="<?= e($volver) ?>">
        <label class="campo"><span class="sr">Nota interna</span><textarea name="nota" placeholder="Quién cotiza, precio ofrecido, dudas…"><?= e($decision['nota'] ?? '') ?></textarea></label>
        <div class="acciones"><button class="btn chico">Guardar nota</button></div>
      </form>
    </section>
    <?php endif; ?>

    <?php if ($otras): ?>
    <section class="panel">
      <h2>Otras abiertas de este comprador</h2>
      <ul class="lista-plana" style="margin-top:10px">
        <?php foreach ($otras as $o): ?>
          <li><a href="compra_agil_ficha.php?codigo=<?= e(rawurlencode($o['codigo'])) ?>"><?= e(mb_strimwidth(tituloLegible($o['nombre']), 0, 70, '…')) ?></a>
            <small class="suave">· <?= (int) $o['score'] ?> pts · <?= e(textoCierre($o['fecha_cierre'])) ?></small></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>
  </aside>
</div>
<?php shellFin();
