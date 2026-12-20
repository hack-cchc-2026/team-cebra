<?php
/**
 * Ficha de una licitación: decisión a mano en la cabecera, puntaje explicado en lenguaje simple,
 * datos clave, qué piden, checklist antes de ofertar, nota interna e historial.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require __DIR__ . '/../../config/fuentes_oficiales.php';
require __DIR__ . '/../../config/seguimiento.php';
require_once __DIR__ . '/../../config/inteligencia.php';
require __DIR__ . '/../../config/vistas_mercado.php';
require __DIR__ . '/../../config/cuentas.php';
require __DIR__ . '/../../config/vistas_cuentas.php';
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
    $id = licitacionIdPorCodigo($codigo, $cuenta);
    if (($_POST['accion'] ?? '') === 'nota' && $id !== null) {
        guardarDecision($cuenta, $id, (int) $u['id'], ['nota' => (string) ($_POST['nota'] ?? '')]);
        flash('ok', 'Nota guardada.');
    } elseif (($_POST['accion'] ?? '') === 'solicitar' && $id === null) {
        require_once __DIR__ . '/../../config/cola.php';
        encolarTrabajo('detalle', $codigo, 0, 'usuario', $cuenta);
        flash('ok', 'Listo: la pediremos a ChileCompra en la próxima actualización.');
    }
    redirigir('panel/licitacion.php?codigo=' . rawurlencode($codigo));
}

$analisis = analizarLicitacionParaCuenta($cuenta, $codigo);
$ficha = $analisis ? obtenerLicitacionPorCodigo($codigo, $cuenta) : null;

shellInicio('oportunidades', $analisis ? tituloLegible($analisis['licitacion']['nombre']) : $codigo, $u);

if (!$analisis): ?>
  <a class="volver" href="oportunidades.php"><?= icono('atras', 16) ?>Oportunidades</a>
  <div class="vacio">
    <h2>Aún no tenemos la licitación <?= e($codigo) ?></h2>
    <p>Puede ser muy reciente o anterior al período cargado. Podemos pedirla a ChileCompra en la próxima actualización.</p>
    <form method="post" style="margin-top:16px"><?= campoCsrf() ?><input type="hidden" name="accion" value="solicitar">
      <button class="btn primario">Pedir esta licitación</button></form>
  </div>
<?php shellFin(); exit; endif;

$l = $analisis['licitacion'];
$urlOficial = urlFichaOficial($codigo);
$a = $analisis['afinidad'];
$licitacionId = (int) $ficha['_id'];
$decision = decisionDe($cuenta, $licitacionId);
$historial = historialDecision($cuenta, $licitacionId);
$score = (int) ($a['score'] ?? 0);
$montoFila = ['monto_estimado' => $l['monto']['valor'], 'moneda' => $l['monto']['moneda'], 'tipo' => $l['tipo']];
$monto = montoPartes($montoFila);
$veredictos = [
    'REVISAR' => ['verde', 'Vale la pena revisarla'],
    'DESCARTADA' => ['rojo', 'Descartada por tus exclusiones'],
    'SIN AFINIDAD' => ['', 'No calza con tu perfil'],
    'NO DISPONIBLE' => ['', 'Ya no recibe ofertas'],
    'SIN PERFIL' => ['ambar', 'Falta configurar el perfil'],
];
[$claseVeredicto, $textoVeredicto] = $veredictos[$analisis['decision']] ?? ['', $analisis['decision']];
$factores = ['servicios' => 'Lo que vendes', 'sector' => 'Sector del comprador', 'region' => 'Región', 'presupuesto' => 'Presupuesto', 'capacidades' => 'Tus capacidades'];
$camposCambio = ['fecha_cierre' => 'Cierre', 'codigo_estado' => 'Estado', 'monto_estimado' => 'Monto', 'nombre' => 'Nombre', 'descripcion' => 'Descripción',
    'criterios_evaluacion' => 'Criterios', 'tipo' => 'Tipo', 'moneda' => 'Moneda'];
$usuariosEquipo = usuariosDeCuenta($cuenta);
$ofertas = ofertasLicitacion($licitacionId);
$referencias = referenciasPrecio($cuenta, ['id' => $licitacionId, 'nombre' => $l['nombre'], 'organismo_codigo' => $ficha['organismo_codigo'] ?? null]);
$precioGanar = rangoPrecioPara($cuenta, 'licitaciones', $ficha['organismo_codigo'] ?? null, $l['organismo'], $l['monto']['clp_aprox'], $l['sector']);
$maxOferta = $ofertas ? max(array_map(static fn ($o): float => (float) $o['total_ofertado_clp'], $ofertas)) : 0;
$enTablero = in_array($decision['seguimiento'] ?? 'nueva', ETAPAS_TABLERO, true);
$silencio = silencioLicitacion($cuenta, ['organismo_codigo' => $ficha['organismo_codigo'] ?? null, 'codigo_externo' => $l['codigo']]);
?>
<div class="vista-estilos vista-licitacion">
<a class="volver" href="oportunidades.php"><?= icono('atras', 16) ?>Oportunidades</a>

<section class="ficha-cab">
  <div>
    <div class="chips" style="margin-bottom:12px">
      <?= $l['activa'] ? '<span class="pill punto verde">Abierta</span>' : '<span class="pill punto">' . e($l['estado']) . '</span>' ?>
      <?= $l['activa'] ? pillCierre($l['fecha_cierre']) : '' ?>
      <span class="pill violeta">Licitación <?= e($l['tipo'] ?? 's/i') ?></span>
    </div>
    <h1><?= e(tituloLegible($l['nombre'])) ?></h1>
    <div class="op-meta">
      <span><?= icono('edificio', 15) ?><?= enlaceComprador($ficha['organismo_codigo'] ?? null, $l['organismo']) ?></span>
      <?php if ($l['region']): ?><span><?= icono('mapa', 15) ?><?= e(regionCorta($l['region'])) ?></span><?php endif; ?>
      <span class="tenue"><?= e($l['codigo']) ?></span>
    </div>
  </div>
  <div class="ficha-puntaje">
    <?= anillo($score) ?>
    <span class="afinidad-rotulo">Afinidad con tu perfil</span>
    <span class="pill punto <?= e($claseVeredicto) ?>"><?= e($textoVeredicto) ?></span>
  </div>
  <div class="ficha-acciones">
    <?= controlesDecision($l['codigo'], $decision) ?>
    <a class="btn" href="oferta.php?codigo=<?= e(rawurlencode($l['codigo'])) ?>"><?= icono('nota', 16) ?>Carpeta de oferta</a>
    <?php if ($enTablero): ?><a class="btn texto" href="seguimiento.php?abrir=<?= e(rawurlencode($l['codigo'])) ?>"><?= icono('tablero', 16) ?>Ver en el tablero</a><?php endif; ?>
    <a class="btn" href="<?= e($urlOficial) ?>" target="_blank" rel="noopener noreferrer">Ver en Mercado Público <?= icono('externo', 16) ?></a>
  </div>
</section>

<?= $silencio ? avisoSilencio([$silencio], false) : '' ?>

<div class="grilla2">
  <div>
    <section class="panel ficha-informacion" aria-labelledby="titulo-informacion">
      <div class="panel-cab"><div><h2 id="titulo-informacion" class="seccion-titulo"><?= icono('nota', 23) ?>Información general</h2><p>Fechas, montos y datos clave de la licitación.</p></div></div>
      <div class="datos">
        <div class="dato"><?= icono('calendario', 21) ?><small>Cierre</small><strong><?= e(fechaCorta($l['fecha_cierre'])) ?></strong><?= $l['cierre_con_hora'] ? '' : '<div class="ayuda">Hora por confirmar en la ficha oficial</div>' ?></div>
        <div class="dato"><?= icono('dinero', 21) ?><small>Monto estimado</small><strong title="<?= e($monto['detalle']) ?>"><?= e($monto['detalle'] ?: $monto['corto']) ?></strong></div>
        <div class="dato"><?= icono('nota', 21) ?><small>Publicada</small><strong><?= e(fechaCorta($l['fecha_publicacion'], false)) ?></strong></div>
        <?php if ($l['fecha_adjudicacion']): ?><div class="dato"><?= icono('calendario', 21) ?><small>Adjudicación estimada</small><strong><?= e(fechaCorta($l['fecha_adjudicacion'], false)) ?></strong></div><?php endif; ?>
        <?php if ($l['unidad_compra'] && mb_strtolower($l['unidad_compra']) !== mb_strtolower((string) $l['organismo'])): ?>
          <div class="dato"><?= icono('edificio', 21) ?><small>Unidad de compra</small><strong><?= e(nombrePropio($l['unidad_compra'])) ?></strong></div><?php endif; ?>
        <?php if ($l['sector']): ?><div class="dato"><?= icono('edificio', 21) ?><small>Sector</small><strong><?= e($l['sector']) ?></strong></div><?php endif; ?>
        <?php if ($l['numero_oferentes'] !== null): ?><div class="dato"><?= icono('usuarios', 21) ?><small>Oferentes</small><strong><?= (int) $l['numero_oferentes'] ?></strong></div><?php endif; ?>
        <div class="dato"><?= icono('enchufe', 21) ?><small>Datos</small><strong><?= $l['frescura']['fuente_ultima'] === 'api' ? 'API oficial' : 'Descarga masiva' ?></strong><div class="ayuda">Actualizados hace <?= e($l['frescura']['antiguedad_horas']) ?> h</div></div>
      </div>
    </section>

    <section class="panel fuentes-oficiales" aria-labelledby="titulo-fuentes">
      <div class="panel-cab">
        <div><h2 id="titulo-fuentes" class="seccion-titulo"><?= icono('nota', 23) ?>Documentos e información oficial</h2><p>Consulta los antecedentes para preparar tu oferta.</p></div>
        <span class="pill">Mercado Público <?= icono('externo', 13) ?></span>
      </div>
      <div class="fuentes-grilla">
        <?php foreach ([
            'adjuntos' => ['descargar', 'Bases y adjuntos', 'Revisa los documentos y anexos publicados.'],
            'preguntas' => ['usuarios', 'Preguntas y respuestas', 'Consulta el foro cuando esté habilitado.'],
            'historial' => ['pendiente', 'Historial oficial', 'Revisa los movimientos de la licitación.'],
        ] as $recurso => [$ico, $titulo, $descripcion]): ?>
          <a class="fuente-enlace" href="<?= e(url('panel/fuente_oficial.php?codigo=' . rawurlencode($codigo) . '&recurso=' . $recurso)) ?>" target="_blank" rel="noopener noreferrer">
            <span class="fuente-icono"><?= icono($ico, 20) ?></span><span><strong><?= e($titulo) ?></strong><small><?= e($descripcion) ?></small></span><?= icono('externo', 15) ?>
          </a>
        <?php endforeach; ?>
        <a class="fuente-enlace" href="<?= e($urlOficial . '#Ficha3') ?>" target="_blank" rel="noopener noreferrer">
          <span class="fuente-icono"><?= icono('reloj', 20) ?></span><span><strong>Etapas y plazos</strong><small>Revisa las fechas en la ficha oficial.</small></span><?= icono('externo', 15) ?>
        </a>
      </div>
      <p class="ayuda fuentes-descripcion">Se abren en otra pestaña. La disponibilidad depende de lo publicado por el comprador. Si un acceso no está habilitado, podrás continuar en la ficha oficial.</p>
      <details class="fuentes-datos">
        <summary>Descargas de datos: CSV, JSON y OCDS</summary>
        <p>Son formatos para trabajar con los datos de la licitación. Para revisar las bases y los anexos, usa «Bases y adjuntos».</p>
        <div class="fuentes-acciones">
          <a href="<?= e($urlOficial . '#btnOCDS') ?>" target="_blank" rel="noopener noreferrer">Ir a las descargas en Mercado Público <?= icono('externo', 14) ?></a>
          <a href="https://standard.open-contracting.org/latest/es/" target="_blank" rel="noopener noreferrer">Qué es OCDS <?= icono('externo', 14) ?></a>
        </div>
      </details>
    </section>

    <section class="panel">
      <h2 class="seccion-titulo"><?= icono('pendiente', 23) ?>Qué piden</h2>
      <?php if ($l['descripcion']): ?><p style="margin-top:10px"><?= nl2br(e($l['descripcion'])) ?></p><?php endif; ?>
      <?php if ($ficha['items']): ?>
        <div class="tabla-env" style="margin-top:16px"><table>
          <thead><tr><th>Producto o servicio</th><th>Rubro</th><th>Cantidad</th></tr></thead>
          <tbody><?php foreach ($ficha['items'] as $i): ?>
            <tr><td><?= e(tituloLegible($i['nombre_producto'] ?? 's/i')) ?><?php if ($i['descripcion']): ?><small><?= e(mb_strimwidth(tituloLegible($i['descripcion']), 0, 240, '…')) ?></small><?php endif; ?></td>
              <td class="tenue"><?= e($i['codigo_producto_onu'] ?? '') ?></td>
              <td><?= e(rtrim(rtrim((string) $i['cantidad'], '0'), '.')) ?> <?= e($i['unidad'] ?? '') ?></td></tr>
          <?php endforeach; ?></tbody>
        </table></div>
      <?php endif; ?>
      <?php if ($l['criterios_evaluacion']): ?>
        <h3 style="margin-top:18px">Cómo evalúan</h3>
        <div class="chips" style="margin-top:8px"><?php foreach (array_filter(array_map('trim', explode(';', $l['criterios_evaluacion']))) as $c): ?><span class="pill"><?= e(tituloLegible($c)) ?></span><?php endforeach; ?></div>
      <?php endif; ?>
    </section>

    <?php if ($ofertas): ?>
    <section class="panel">
      <div class="panel-cab"><div><h2>Ofertas recibidas</h2><p>Quién ofertó y cuánto, según la descarga oficial de ChileCompra (montos en pesos aproximados).</p></div></div>
      <div class="tabla-env"><table class="tabla-mercado">
        <thead><tr><th>Proveedor</th><th>Ofertó</th><th>Resultado</th></tr></thead>
        <tbody>
        <?php foreach ($ofertas as $o): ?>
          <tr<?= $o['lineas_ganadas'] > 0 ? ' class="fila-propia"' : '' ?>>
            <td><?= enlaceCompetidor((int) $o['id'], $o['nombre']) ?><small>RUT <?= e($o['rut']) ?><?= (int) $o['lineas_ofertadas'] > 1 ? ' · ' . (int) $o['lineas_ofertadas'] . ' líneas' : '' ?></small></td>
            <td class="col-barra"><?= barraRelativa((float) $o['total_ofertado_clp'], $maxOferta, montoONada($o['total_ofertado_clp'] !== null ? (float) $o['total_ofertado_clp'] : null)) ?></td>
            <td><?php if ($o['lineas_ganadas'] > 0): ?><span class="pill verde"><?= icono('trofeo', 13) ?>Ganó <?= e(montoONada($o['total_adjudicado_clp'] !== null ? (float) $o['total_adjudicado_clp'] : null)) ?></span>
              <?php elseif ($o['rechazada']): ?><span class="pill rojo">Rechazada</span><?php else: ?><span class="tenue">No ganó</span><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </section>
    <?php endif; ?>

    <?php if ($referencias['filas']): ?>
    <section class="panel">
      <div class="panel-cab"><div><h2>Precios de referencia</h2><p>Licitaciones parecidas ya adjudicadas<?= $referencias['en_rubro'] ? ' en tu rubro' : '' ?>, primero las del mismo comprador.</p></div>
        <?php if ($referencias['mediana'] !== null): ?><span class="pill verde" title="Entre el 25 % y el 75 % de <?= (int) $referencias['n'] ?> adjudicaciones parecidas. Referencia histórica; no garantiza la adjudicación.">Rango típico <?= e(montoCorto($referencias['p25'])) ?> – <?= e(montoCorto($referencias['p75'])) ?></span><?php endif; ?></div>
      <p class="ayuda" style="margin-top:4px">Referencia histórica (adjudicaciones pasadas); no garantiza la adjudicación.</p>
      <div class="tabla-env"><table class="tabla-mercado">
        <thead><tr><th>Licitación</th><th>Adjudicado</th><th class="ocultar-movil">Oferentes</th></tr></thead>
        <tbody>
        <?php foreach ($referencias['filas'] as $rf): ?>
          <tr>
            <td><a class="enlace-fila" href="licitacion.php?codigo=<?= e(rawurlencode($rf['codigo_externo'])) ?>"><?= e(mb_strimwidth(tituloLegible($rf['nombre']), 0, 80, '…')) ?></a>
              <small><?= enlaceComprador($rf['organismo_codigo'], $rf['organismo_nombre']) ?> · <?= e(fechaCorta($rf['fecha_adjudicacion'], false)) ?></small></td>
            <td class="numero"><?= e(montoONada((float) $rf['monto_adjudicado_clp'])) ?><?php if ($rf['ganador']): ?><small><?= e(nombrePropio($rf['ganador'])) ?></small><?php endif; ?></td>
            <td class="ocultar-movil numero"><?= $rf['numero_oferentes'] !== null ? (int) $rf['numero_oferentes'] : '—' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </section>
    <?php endif; ?>

    <?php if ($ficha['cambios']): ?>
    <section class="panel">
      <h2>Cambios desde que la seguimos</h2>
      <ul class="lista-plana">
      <?php foreach ($ficha['cambios'] as $c): ?>
        <li><strong><?= e(fechaCorta($c['created_at'])) ?></strong> — <?= e(implode('; ', array_map(
            static fn ($campo, $v) => ($camposCambio[$campo] ?? $campo) . ': ' . ($v[0] ?? '—') . ' → ' . ($v[1] ?? '—'), array_keys($c['cambios']), $c['cambios']))) ?></li>
      <?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>
  </div>

  <aside>
    <?= recuadroPrecioGanar($precioGanar) ?>

    <section class="panel">
      <h2 class="seccion-titulo"><?= icono('objetivo', 23) ?>¿Por qué <?= $score ?> puntos?</h2>
      <p class="ayuda afinidad-intro">Tu afinidad se calcula a partir de las coincidencias con el perfil de tu empresa.</p>
      <?php if ($a): ?>
        <p class="resumen-puntaje" style="margin-top:12px"><?= e(resumenAfinidad($a)) ?></p>
        <p class="ayuda" style="margin-top:6px">Ese porcentaje es la <strong>fuerza de coincidencia de tus servicios</strong>, no el puntaje. El puntaje total suma los factores de abajo, ponderando los demás por esa fuerza.</p>
        <div class="factores">
          <?php foreach ($a['desglose'] as $clave => $factor):
              $clase = $factor['puntos'] >= $factor['max'] ? 'lleno' : ($factor['puntos'] > 0 ? 'parcial' : 'sin-puntos'); ?>
            <div class="factor" data-factor="<?= e($clave) ?>">
              <span class="factor-ico <?= $clase ?>"><?= icono(['servicios' => 'pendiente', 'sector' => 'edificio', 'region' => 'mapa', 'presupuesto' => 'dinero', 'capacidades' => 'usuarios'][$clave] ?? 'info', 19) ?></span>
              <div><strong style="font-weight:500"><?= e($factores[$clave] ?? $clave) ?></strong>
                <?php if ($clave === 'servicios' && !empty($factor['coincidencias']) && $a['coincide_servicios']): ?><div style="margin-top:6px"><?= chipsCoincidencias($factor, 10) ?></div>
                <?php else: ?><p><?= e(implode(' · ', $factor['evidencia'])) ?></p><?php endif; ?></div>
              <span class="factor-medida"><span class="factor-pista" aria-hidden="true"><span style="width:<?= $factor['max'] > 0 ? max(0, min(100, round(100 * $factor['puntos'] / $factor['max']))) : 0 ?>%"></span></span><span class="pts"><?= (int) $factor['puntos'] ?>/<?= (int) $factor['max'] ?></span></span>
            </div>
          <?php endforeach; ?>
        </div>
        <?php if ($a['faltantes']): ?><div class="chips" style="margin-top:14px"><?php foreach ($a['faltantes'] as $f): ?><span class="chip falta"><?= e($f) ?></span><?php endforeach; ?></div><?php endif; ?>
        <div class="calculo calculo-visible" style="margin-top:12px;padding-top:10px;border-top:1px solid var(--linea,#e5e7eb)">
          <strong style="font-weight:600">Cómo se llega a <?= $score ?> puntos</strong>
          <p style="margin-top:6px"><?= e($a['formula']) ?>. Cobertura de datos: <?= (int) $a['cobertura'] ?> %.</p>
          <p class="ayuda" style="margin-top:4px">El puntaje mide afinidad con tu perfil, no probabilidad de adjudicación.</p>
        </div>
      <?php else: ?>
        <p class="suave" style="margin-top:10px"><?= e($analisis['fundamento']) ?></p>
      <?php endif; ?>
    </section>

    <section class="panel">
      <h2 class="seccion-titulo"><?= icono('checklist', 23) ?>Antes de ofertar</h2>
      <ul class="lista-check"><?php foreach (array_filter($analisis['checklist'], static fn ($i) => !str_starts_with($i, 'Ficha oficial')) as $item): ?><li><span><?= e($item) ?></span></li><?php endforeach; ?></ul>
    </section>

    <section class="panel">
      <h2 class="seccion-titulo"><?= icono('usuarios', 23) ?>Nota del equipo</h2>
      <form method="post" class="form" style="margin-top:12px"><?= campoCsrf() ?><input type="hidden" name="accion" value="nota">
        <label class="campo"><span class="sr">Nota interna</span><textarea name="nota" placeholder="Responsable, requisitos a conseguir, dudas para el foro…"><?= e($decision['nota'] ?? '') ?></textarea></label>
        <div class="acciones"><button class="btn chico">Guardar nota</button></div>
      </form>
    </section>

    <?php if ($historial): ?>
    <section class="panel">
      <h2>Historial</h2>
      <ul class="lista-plana">
        <?php foreach ($historial as $h): ?><li><span class="tenue"><?= e(fechaCorta($h['created_at'])) ?></span> · <?= e($h['usuario'] ?? 'Sistema') ?>:
          <?= e(textoCambioDecision($h, $usuariosEquipo)) ?></li><?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>
  </aside>
</div>
</div>
<?php shellFin();
