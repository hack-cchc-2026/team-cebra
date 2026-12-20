<?php
/**
 * Tareas: todo lo pendiente del equipo (de cuentas, de ofertas y generales), por plazo: atrasadas, hoy, próximos 7 días,
 * más adelante y sin fecha, más las hechas en los últimos 30 días. Por defecto, las mías (?todas=1 para el equipo).
 * Las crea y cierra el equipo o el agente (Claude); cada cambio queda en la bitácora.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require __DIR__ . '/../../config/vistas_mercado.php';
require __DIR__ . '/../../config/vistas_cuentas.php';
require_once __DIR__ . '/../../config/tareas.php';
require_once __DIR__ . '/../../config/vistas_tareas.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$texto = static fn (string $k): string => is_string($_GET[$k] ?? null) ? mb_substr(trim($_GET[$k]), 0, 80) : '';
$usuarios = usuariosDeCuenta($cuenta);
$todas = $texto('todas') === '1';
$responsable = $todas ? (isset($usuarios[(int) $texto('responsable')]) ? (int) $texto('responsable') : null) : (int) $u['id'];
$resumen = resumenTareas($cuenta, $responsable);
// Sin vista elegida, abre en la primera que tenga algo: atrasadas y de hoy, la semana, más adelante o sin fecha.
$porDefecto = $resumen['atrasadas'] + $resumen['hoy'] > 0 ? 'urgentes'
    : (array_key_first(array_filter(['semana' => $resumen['semana'], 'despues' => $resumen['despues'], 'sin_fecha' => $resumen['sin_fecha']])) ?? 'semana');
$vista = isset(VISTAS_TAREAS[$texto('vista')]) || $texto('vista') === 'urgentes' ? $texto('vista') : $porDefecto;
$f = ['responsable_id' => $responsable, 'q' => $texto('q')];
$tareas = $vista === 'urgentes'
    ? array_merge(listarTareas($cuenta, $f + ['vista' => 'atrasadas']), listarTareas($cuenta, $f + ['vista' => 'hoy']))
    : listarTareas($cuenta, $f + ['vista' => $vista]);
$silencio = ventanasSilencio($cuenta, array_filter(array_column($tareas, 'organismo_codigo')));
$url = static fn (array $cambios = []): string => '?' . http_build_query(array_filter(array_merge(['todas' => $todas ? '1' : '', 'responsable' => $todas && $responsable ? $responsable : '',
    'vista' => $vista, 'q' => $f['q']], $cambios), static fn ($v): bool => $v !== '' && $v !== null));
$pestanas = ['urgentes' => ['Atrasadas y de hoy', $url(['vista' => 'urgentes']), $resumen['atrasadas'] + $resumen['hoy']]];
foreach (array_diff_key(VISTAS_TAREAS, ['atrasadas' => 1, 'hoy' => 1]) as $clave => $rotulo) {
    $pestanas[$clave] = [$rotulo, $url(['vista' => $clave]), $resumen[$clave]];
}
$n = static fn (int $x): string => number_format($x, 0, ',', '.');

shellInicio('tareas', 'Tareas', $u);
?>
<div class="vista-estilos vista-tareas">
<div class="cabecera">
  <div>
    <span class="eyebrow">GESTIONAR</span>
    <h1><?= $todas ? 'Tareas del <b>equipo</b>' : 'Tus <b>tareas</b>' ?><span class="titulo-punto">.</span></h1>
    <p>Lo pendiente de tus ofertas, tus cuentas y lo general. Tu agente también las crea, las reprograma y las cierra: cada cambio queda registrado y te llega el recordatorio.</p>
  </div>
  <div class="acciones"><a class="btn" href="<?= e($url(['todas' => $todas ? '' : '1', 'responsable' => ''])) ?>"><?= icono('usuarios', 18) ?><?= $todas ? 'Solo las mías' : 'Ver todo el equipo' ?></a></div>
</div>

<section class="kpis indicadores-seg" aria-label="Resumen de tareas">
  <div class="kpi kpi-destacado"><span class="kpi-ico ambar"><?= icono('reloj', 21) ?></span>
    <span class="kpi-txt"><small>Atrasadas</small><strong><?= $n($resumen['atrasadas']) ?></strong><span>vencieron y siguen pendientes</span></span></div>
  <div class="kpi"><span class="kpi-ico agua"><?= icono('calendario', 21) ?></span>
    <span class="kpi-txt"><small>Para hoy</small><strong><?= $n($resumen['hoy']) ?></strong><span>te llegan en el resumen y en Google Chat</span></span></div>
  <div class="kpi"><span class="kpi-ico violeta"><?= icono('checklist', 21) ?></span>
    <span class="kpi-txt"><small>Próximos 7 días</small><strong><?= $n($resumen['semana']) ?></strong><span><?= $n($resumen['despues'] + $resumen['sin_fecha']) ?> más adelante o sin fecha</span></span></div>
  <div class="kpi"><span class="kpi-ico verde"><?= icono('si', 21) ?></span>
    <span class="kpi-txt"><small>Hechas en 30 días</small><strong><?= $n($resumen['hechas']) ?></strong><span><?= $todas ? 'por el equipo' : 'por ti' ?> o tu agente</span></span></div>
</section>

<div class="grilla2">
  <section class="panel">
    <form method="get" data-autoenvio class="tareas-filtros">
      <?php if ($todas): ?><input type="hidden" name="todas" value="1"><?php endif; ?><input type="hidden" name="vista" value="<?= e($vista) ?>">
      <?= panelFiltros(array_filter([
          campoFiltroTexto('q', 'Buscar', $f['q'], 'Tarea, comprador o licitación'),
          $todas && count($usuarios) > 1 ? campoFiltro('responsable', 'Responsable', ['' => 'Todo el equipo'] + array_map('strval', $usuarios), $responsable ? (string) $responsable : '') : null,
      ]), $f['q'] !== '' || ($todas && $responsable) ? $url(['q' => '', 'responsable' => '']) : null, 'Filtrar tareas') ?>
    </form>
    <?= pestanasEstado($pestanas, $vista, 'Tareas por plazo') ?>
    <?php if (!$tareas): ?>
      <div class="vacio"><span class="vacio-icono"><?= icono('checklist', 28) ?></span><h2>Nada por aquí</h2>
        <p><?= $vista === 'urgentes' ? 'No tienes tareas atrasadas ni para hoy.' : 'No hay tareas en esta vista.' ?></p></div>
    <?php else: ?>
      <ul class="jugadas">
        <?php foreach ($tareas as $t) {
            echo itemTarea($t, $usuarios, true, $t['contacto'] && !empty($silencio[$t['organismo_codigo'] ?? '']));
        } ?>
      </ul>
    <?php endif; ?>
  </section>
  <aside>
    <section class="panel">
      <h2>Nueva tarea</h2>
      <p class="ayuda" style="margin-top:4px">Para una oferta, créala desde su carpeta; para una cuenta, desde su expediente. Aquí, las generales.</p>
      <?= formNuevaTarea([], $usuarios, (int) $u['id']) ?>
    </section>
    <section class="panel consejo-probidad">
      <h2><?= icono('rayo', 17) ?>Tu agente</h2>
      <p>Con la <a href="conexion.php">integración con Claude</a> puedes pedirle: «¿qué tengo pendiente esta semana?», «crea las tareas para la oferta 1234-56-LE26» o «marca hecha la garantía».</p>
      <p>Lo que hace queda a tu nombre en la bitácora y se puede deshacer.</p>
    </section>
  </aside>
</div>
</div>
<?php shellFin();
