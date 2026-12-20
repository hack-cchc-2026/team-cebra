<?php
/** Administración de empresas, registro y datos compartidos. */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require_once __DIR__ . '/../../config/cuota.php';

$u = requerirSuperadmin();
$empresas = resumenEmpresas();
$datos = estadoDatos();
$fuentes = frescuraFuentes();
$act = estadoActualizacion();
$cuota = estadoCuota();
$registroAbierto = ajustePlataforma('registro_abierto') === '1';
$registroAprobacion = ajustePlataforma('registro_aprobacion') === '1';
$registroAviso = ajustePlataforma('registro_aviso');
$recientes = getDB()->query('SELECT id, nombre, estado, plan, origen, created_at FROM accounts ORDER BY created_at DESC, id DESC LIMIT 5')->fetchAll();
$n = static fn (int $x): string => number_format($x, 0, ',', '.');
$plural = static fn (int $x, string $uno, string $varios): string => $n($x) . ' ' . ($x === 1 ? $uno : $varios);

// Lo que espera al superadministrador, de lo más urgente a lo menos: [ícono, texto, detalle, enlace, tono].
$atender = [];
if ($empresas['pendiente'] > 0) {
    $atender[] = ['empresa', $plural($empresas['pendiente'], 'empresa espera', 'empresas esperan') . ' aprobación',
        'Se registraron solas: revisa quiénes son antes de darles acceso.', 'empresas.php?estado=pendiente', 'alerta'];
}
if ($cuota['detenida_motivo'] || $cuota['pausada_hasta']) {
    $atender[] = ['alerta', $cuota['detenida_motivo'] ? 'La cuota de la API está detenida hoy' : 'La cuota de la API está en pausa',
        $cuota['detenida_motivo'] ?: ('Hasta ' . fechaCorta($cuota['pausada_hasta']) . ($cuota['pausa_motivo'] ? ' · ' . $cuota['pausa_motivo'] : '')), 'sistema.php', 'mal'];
}
if ($datos['clase'] === 'mal') {
    $atender[] = ['historial', $datos['titulo'], $datos['detalle'], 'sistema.php', 'mal'];
}
if (!env('CHILECOMPRA_TICKET')) {
    $atender[] = ['candado', 'Falta el ticket de Mercado Público', 'Sin ticket en .env no se cargan las licitaciones abiertas.', 'sistema.php', 'mal'];
}
if ($registroAbierto && $registroAviso === '') {
    $atender[] = ['campana', 'El registro está abierto y nadie recibe el aviso', 'Indica un correo para enterarte de cada empresa nueva.', 'ajustes_plataforma.php', 'info'];
}

$usada = $cuota['intentos'] + $cuota['reintentos'];
$textoRegistro = $registroAbierto ? ($registroAprobacion ? 'Abierto, con aprobación' : 'Abierto, sin aprobación') : 'Cerrado';

shellInicio('plataforma', 'Resumen', $u);
?>
<div class="vista-plataforma">
<header class="usuarios-cab plataforma-cab">
  <div>
    <p class="plataforma-eyebrow">Administración de la plataforma</p>
    <h1>Hola, <?= e(explode(' ', trim($u['nombre']))[0]) ?>. Esto es lo <b>común a todas las empresas</b></h1>
    <p>Empresas, registro y datos de Mercado Público que comparten todas las cuentas. Lo de tu empresa sigue en el <a href="oportunidades.php">panel</a>.</p>
  </div>
  <form method="post" action="actualizar.php"><?= campoCsrf() ?><input type="hidden" name="volver" value="<?= e(url('panel/plataforma.php')) ?>">
    <button class="btn" type="submit"<?= $act['puede_pedir'] ? '' : ' disabled' ?>
      title="<?= e($act['puede_pedir'] ? 'Carga lo nuevo de Mercado Público sin duplicar nada' : ($act['abierta'] ? 'Ya hay una actualización en marcha' : 'Podrás pedir otra en ' . (int) ceil($act['espera_segundos'] / 60) . ' min')) ?>"><?= icono('historial', 18) ?>Actualizar datos</button>
  </form>
</header>

<section class="plataforma-atender" aria-labelledby="titulo-atender">
  <h2 id="titulo-atender">Para atender<?= $atender ? ' <span class="plataforma-cuenta">' . $n(count($atender)) . '</span>' : '' ?></h2>
  <?php if (!$atender): ?>
  <p class="plataforma-al-dia"><?= icono('ok', 22) ?><span><strong>Todo al día.</strong> No hay empresas por aprobar ni problemas con los datos.</span></p>
  <?php else: ?>
  <ul>
    <?php foreach ($atender as [$ico, $texto, $detalle, $enlace, $tono]): ?>
    <li><a class="plataforma-tarea tono-<?= e($tono) ?>" href="<?= e($enlace) ?>">
      <span class="plataforma-tarea-ico"><?= icono($ico, 20) ?></span>
      <span class="plataforma-tarea-texto"><strong><?= e($texto) ?></strong><small><?= e($detalle) ?></small></span>
      <?= icono('flecha', 18) ?>
    </a></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>

<section class="sistema-metricas" aria-label="Cifras de la plataforma">
  <a href="empresas.php?estado=activa"><span>Empresas activas</span><strong><?= $n($empresas['activa']) ?></strong><small><?= $plural($empresas['usuarios'], 'usuario', 'usuarios') ?> con acceso</small></a>
  <div><span>Usaron el panel esta semana</span><strong><?= $n($empresas['activas_7d']) ?></strong><small>empresas con algún acceso en 7 días</small></div>
</section>

<div class="plataforma-areas">
  <article class="plataforma-area">
    <header><span class="plataforma-area-ico"><?= icono('empresa', 22) ?></span><h2><a href="empresas.php">Empresas</a></h2></header>
    <p>Cuentas de clientes: aprobar registros, crear empresas, cambiar plan y suspender.</p>
    <dl>
      <div><dt>Activas</dt><dd><?= $n($empresas['activa']) ?></dd></div>
      <div<?= $empresas['pendiente'] ? ' class="destacar"' : '' ?>><dt>Por aprobar</dt><dd><?= $n($empresas['pendiente']) ?></dd></div>
      <div><dt>Suspendidas</dt><dd><?= $n($empresas['suspendida']) ?></dd></div>
      <div><dt>Registradas en 30 días</dt><dd><?= $n($empresas['registradas_30d']) ?></dd></div>
    </dl>
    <a class="btn chico" href="empresas.php">Abrir Empresas</a>
  </article>



  <article class="plataforma-area">
    <header><span class="plataforma-area-ico"><?= icono('historial', 22) ?></span><h2><a href="sistema.php">Datos y actualización</a></h2></header>
    <span class="plataforma-senal <?= e($datos['clase']) ?>"><?= e($datos['titulo']) ?></span>
    <p data-estado-actualizacion="<?= e(url('panel/actualizar.php?estado=1')) ?>"<?= $act['abierta'] ? ' data-actualizando' : '' ?> aria-live="polite"><?= e(textoActualizacion($act)) ?></p>
    <dl>
      <div><dt>Descarga mensual</dt><dd><?= e(haceCuanto($fuentes['zip'])) ?></dd></div>
      <div><dt>Abiertas (API)</dt><dd><?= e(haceCuanto($fuentes['api'])) ?></dd></div>
      <div><dt>Compra Ágil</dt><dd><?= e(haceCuanto($fuentes['compra_agil'])) ?></dd></div>
      <div<?= $cuota['detenida_motivo'] || $cuota['pausada_hasta'] ? ' class="destacar"' : '' ?>><dt>Cuota del ticket hoy</dt><dd><?= $n($usada) ?> de <?= $n($cuota['tope_interno']) ?></dd></div>
    </dl>
    <a class="btn chico" href="sistema.php">Ver el estado del sistema</a>
  </article>

  <article class="plataforma-area">
    <header><span class="plataforma-area-ico"><?= icono('perfil', 22) ?></span><h2><a href="ajustes_plataforma.php">Registro y ajustes</a></h2></header>
    <p>Quién puede crear una empresa desde la página de registro y con qué plan nace.</p>
    <dl>
      <div><dt>Registro público</dt><dd><?= e($textoRegistro) ?></dd></div>
      <div><dt>Plan inicial</dt><dd><?= e(PLANES[ajustePlataforma('registro_plan')] ?? ajustePlataforma('registro_plan')) ?></dd></div>
      <div<?= $registroAbierto && $registroAviso === '' ? ' class="destacar"' : '' ?>><dt>Aviso de registros</dt><dd title="<?= e($registroAviso) ?>"><?= e($registroAviso !== '' ? $registroAviso : 'Sin aviso') ?></dd></div>
    </dl>
    <a class="btn chico" href="ajustes_plataforma.php">Abrir Registro y ajustes</a>
  </article>
</div>

<div class="plataforma-recientes">
  <section class="panel">
    <div class="plataforma-recientes-cab"><h2>Empresas recientes</h2><a href="empresas.php">Ver todas</a></div>
    <?php if (!$recientes): ?><p class="suave">Aún no hay empresas.</p><?php else: ?>
    <ul class="plataforma-lista">
      <?php foreach ($recientes as $a): ?>
      <li><span class="avatar"><?= e(inicialesNombre($a['nombre'])) ?></span>
        <span class="plataforma-lista-texto"><a href="empresa.php?id=<?= (int) $a['id'] ?>"><?= e($a['nombre']) ?></a>
          <small><?= $a['origen'] === 'registro' ? 'Se registró' : 'Creada' ?> <?= e(haceCuanto($a['created_at'])) ?> · <?= e(PLANES[$a['plan']] ?? $a['plan']) ?></small></span>
        <span class="pill estado-empresa-<?= e($a['estado']) ?>"><?= e(ESTADOS_EMPRESA[$a['estado']] ?? $a['estado']) ?></span></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </section>

</div>
</div>
<?php shellFin();
