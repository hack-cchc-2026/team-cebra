<?php
/**
 * Cuentas objetivo (ABM) como pipeline de cuentas: cada cuenta avanza por etapas de relación (Identificada → Primer
 * contacto → En relación → Cliente activo). Arriba, el resumen por etapa; debajo, dos vistas del mismo pipeline:
 *   · Tablero (?vista=tablero): una columna por etapa; arrastrar para mover.
 *   · Lista (?vista=lista): una fila por cuenta, ordenable; la etapa se cambia en la misma fila.
 * Al final, la agenda de tareas de las cuentas. La pestaña Sugeridas (?vista=sugeridas) ordena por puntaje los
 * compradores que aún no son cuentas. Los filtros (texto y responsable) se aplican en el servidor.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require __DIR__ . '/../../config/cuentas.php';
require __DIR__ . '/../../config/vistas_mercado.php';
require __DIR__ . '/../../config/vistas_cuentas.php';
require_once __DIR__ . '/../../config/tareas.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$texto = static fn (string $k): string => is_string($_GET[$k] ?? null) ? mb_substr(trim($_GET[$k]), 0, 80) : '';
$vista = in_array($texto('vista'), ['sugeridas', 'lista'], true) ? $texto('vista') : 'tablero';
$usuarios = usuariosDeCuenta($cuenta);
$puntajes = puntajeCuentas($cuenta);
$todas = cuentasObjetivo($cuenta, [], $puntajes);
$resumen = resumenCuentas($todas);
$estado = estadoMercado($cuenta);
$n = static fn (int $x): string => number_format($x, 0, ',', '.');
$hoy = date('Y-m-d');

$f = [
    'q' => $texto('q'),
    'responsable_id' => isset($usuarios[(int) $texto('responsable')]) ? (int) $texto('responsable') : 0,
    'tipo' => isset(TIPOS_COMPRADOR[$texto('tipo')]) ? $texto('tipo') : '',
    'mias' => $texto('mias') === '1',
];
$cuentas = array_values(array_filter($todas, static fn (array $c): bool => (!$f['responsable_id'] || $c['responsable_id'] === $f['responsable_id'])
    && ($f['q'] === '' || mb_stripos(normalizarTexto($c['organismo_nombre']), normalizarTexto($f['q'])) !== false)));
$todasSugeridas = cuentasSugeridas($cuenta, $puntajes);
$sugeridas = cuentasSugeridas($cuenta, $puntajes, ['tipo' => $f['tipo'], 'q' => $vista === 'sugeridas' ? $f['q'] : '']);
$agenda = agendaTareas($cuenta, $f['mias'] ? (int) $u['id'] : null);
// La agenda de esta página es la de las cuentas; las de licitaciones y generales están en Tareas.
$agenda = array_map(static fn (array $g): array => array_values(array_filter($g, static fn (array $t): bool => $t['cuenta_id'] !== null)), $agenda);
$porPagina = 25;
$pagina = max(1, (int) $texto('p'));
$paginas = max(1, (int) ceil(count($sugeridas) / $porPagina));
$url = static fn (array $cambios = []): string => '?' . http_build_query(array_filter(array_merge(['vista' => $vista === 'tablero' ? '' : $vista,
    'q' => $f['q'], 'responsable' => $f['responsable_id'] ?: '', 'tipo' => $f['tipo'], 'mias' => $f['mias'] ? '1' : ''], $cambios),
    static fn ($v): bool => $v !== '' && $v !== null && $v !== 1));
$sugerencias = sugerenciasCliente($cuenta, $todas);
$porEtapa = array_merge(array_fill_keys(array_keys(ETAPAS_CUENTA), 0), array_count_values(array_column($todas, 'etapa')));
$potencialEtapa = array_fill_keys(array_keys(ETAPAS_CUENTA), 0.0);
foreach ($todas as $c) {
    $potencialEtapa[$c['etapa']] += potencialCuenta($c);
}
$potencialTotal = array_sum($potencialEtapa);
$porColumna = array_fill_keys(array_keys(ETAPAS_CUENTA), []);
foreach ($cuentas as $c) {
    $porColumna[$c['etapa']][] = $c;
}
$filtrado = $f['q'] !== '' || $f['responsable_id'];
$conteoTipos = array_count_values(array_column($todasSugeridas, 'tipo'));
$tiposSugeridas = array_filter(array_map(static fn (string $t): int => $conteoTipos[$t] ?? 0, array_combine(array_keys(TIPOS_COMPRADOR), array_keys(TIPOS_COMPRADOR))));

/**
 * Potencial de la cuenta: lo que el organismo adjudica al año en tu rubro (promedio de los últimos MESES_MERCADO
 * meses). Es el tamaño de la oportunidad, no una venta esperada.
 */
function potencialCuenta(array $c): float
{
    return (float) ($c['puntaje']['monto'] ?? 0) * 12 / MESES_MERCADO;
}

/** Próxima tarea de la cuenta en una línea: título y cuándo (en rojo si está atrasada). */
function proximaTarea(array $c, string $hoy): string
{
    $j = $c['proxima'];
    if ($j === null) {
        return '<span class="jugada-sin-fecha">' . icono('calendario', 15) . 'Sin tareas pendientes</span>';
    }
    $atrasada = $j['fecha'] !== null && $j['fecha'] < $hoy;
    return '<span class="proxima-titulo">' . e($j['titulo']) . '</span><small class="proxima-cuando' . ($atrasada ? ' atrasada' : '') . '">'
        . e(textoPlazoTarea($j['fecha'])) . ($c['atrasadas'] > 1 ? ' · ' . $c['atrasadas'] . ' atrasadas' : '')
        . ($j['contacto'] && $c['silencio'] ? ' · en pausa' : '') . '</small>';
}

/** Señales de la cuenta: ventana de silencio, contratos por vencer y licitaciones abiertas. */
function senalesCuenta(array $c): string
{
    $porVencer = (int) ($c['puntaje']['por_vencer'] ?? 0);
    $abiertas = (int) ($c['puntaje']['abiertas'] ?? 0);
    if (!$c['silencio'] && !$porVencer && !$abiertas) {
        return '';
    }
    return '<div class="senales">'
        . ($c['silencio'] ? '<span class="pill violeta" title="' . e($c['silencio'][0]['codigo_externo']) . '">' . icono('candado', 13) . 'Silencio</span>' : '')
        . ($porVencer ? '<span class="pill ambar">' . icono('calendario', 13) . $porVencer . ' por vencer</span>' : '')
        . ($abiertas ? '<span class="pill verde">' . icono('radar', 13) . $abiertas . ' abierta' . ($abiertas > 1 ? 's' : '') . '</span>' : '')
        . '</div>';
}

/** Días en la etapa actual; si nunca cambió de etapa, desde que es cuenta objetivo. */
function diasEtapaCuenta(array $c): string
{
    return diasEtapaHtml(diasEnEtapa($c['etapa_desde'] ?? $c['created_at']), DIAS_ESTANCADA_CUENTA[$c['etapa']] ?? null);
}

/** Datos comunes de tarjeta y fila para filtrar, ordenar y mover sin recargar. */
function atributosCuenta(array $c): string
{
    $j = $c['proxima'];
    return 'data-codigo="' . e($c['organismo_codigo']) . '" data-etapa="' . e($c['etapa']) . '"'
        . ' data-orden-nombre="' . e(mb_strtolower(nombrePropio($c['organismo_nombre']))) . '" data-orden-responsable="' . e(mb_strtolower((string) $c['responsable'])) . '"'
        . ' data-orden-jugada="' . e($j && $j['fecha'] ? (string) strtotime($j['fecha']) : '') . '"'
        . ' data-orden-dias="' . (int) diasEnEtapa($c['etapa_desde'] ?? $c['created_at']) . '" data-potencial="' . (int) round(potencialCuenta($c)) . '"';
}

/** Sugerencia "parece cliente" con su evidencia y el botón para confirmarla (lo resuelve cuentas.js). */
function sugerenciaClienteHtml(?array $s): string
{
    if ($s === null) {
        return '';
    }
    $motivo = $s['monto_12m'] > 0 ? 'Te adjudicó ' . montoCorto($s['monto_12m']) . ' en los últimos 12 meses.'
        : ($s['ganadas'] === 1 ? 'Ganaste 1 licitación suya en los últimos 12 meses.' : "Ganaste {$s['ganadas']} licitaciones suyas en los últimos 12 meses.");
    return '<div class="sugerencia-cliente" data-sugerencia-cliente>' . icono('trofeo', 14) . '<span><strong>¿Ya es cliente?</strong> ' . e($motivo) . '</span>'
        . '<button type="button" class="btn-enlace" data-mover="cliente">Pasar a Cliente activo</button></div>';
}

/** Menú "Mover a…" con las demás etapas: retroceder o saltar sin arrastrar (también en celular y con teclado). */
function menuMoverCuenta(array $c): string
{
    $html = '<details class="mover-menu"><summary aria-label="Mover a otra etapa" title="Mover a otra etapa">' . icono('opciones', 16) . '</summary><div class="mover-opciones">'
        . '<p>Mover a</p>';
    foreach (ETAPAS_CUENTA as $k => $et) {
        $html .= '<button type="button" data-mover="' . e($k) . '" data-etapa="' . e($k) . '"' . ($k === $c['etapa'] ? ' hidden' : '') . '>' . e($et['nombre']) . '</button>';
    }
    return $html . '</div></details>';
}

/** Tarjeta del tablero: responsable, cuenta, señales y próxima tarea. Se arrastra entre etapas. */
function tarjetaCuenta(array $c, string $hoy, ?array $sugerencia = null): string
{
    $plan = 'plan_cuenta.php?codigo=' . rawurlencode($c['organismo_codigo']);
    $nombre = nombrePropio($c['organismo_nombre']);
    $claves = array_keys(ETAPAS_CUENTA);
    $siguiente = $claves[array_search($c['etapa'], $claves, true) + 1] ?? null;
    ob_start(); ?>
    <article class="tarjeta tarjeta-cuenta" draggable="true" tabindex="0" <?= atributosCuenta($c) ?> data-plan="<?= e($plan) ?>" aria-label="<?= e($nombre) ?>">
      <div class="tarjeta-cab">
        <span class="tarjeta-tipo"><?= e(TIPOS_COMPRADOR[$c['tipo']]) ?></span>
        <?php if ($c['responsable']): ?><span class="avatar mini-avatar" title="Responsable: <?= e($c['responsable']) ?>"><?= e(inicialesNombre($c['responsable'])) ?></span>
        <?php else: ?><span class="avatar mini-avatar sin-asignar" title="Sin responsable">+</span><?php endif; ?>
      </div>
      <div class="cuenta-tarjeta-identidad"><?= emblemaComprador((string) $c['organismo_codigo'], $c['organismo_nombre']) ?>
        <div><h4 class="tarjeta-titulo"><a href="<?= e($plan) ?>"><?= e($nombre) ?></a></h4>
          <p class="tarjeta-org"><?= $c['puntaje'] ? (int) $c['puntaje']['puntaje'] . ' pts' : '' ?></p></div></div>
      <?php if (potencialCuenta($c) > 0): ?><p class="tarjeta-potencial" title="Lo que adjudica al año en tu rubro (promedio de <?= MESES_MERCADO ?> meses)"><strong><?= e(montoCorto(potencialCuenta($c))) ?></strong> al año en tu rubro</p><?php endif; ?>
      <?= senalesCuenta($c) ?>
      <div class="tarjeta-jugada"><?= icono('checklist', 15) ?><div><?= proximaTarea($c, $hoy) ?></div></div>
      <?= sugerenciaClienteHtml($sugerencia) ?>
      <div class="tarjeta-pie">
        <span class="mini-dato" title="Tareas pendientes"><?= count($c['pendientes']) ?> pendiente<?= count($c['pendientes']) === 1 ? '' : 's' ?></span>
        <?= diasEtapaCuenta($c) ?>
        <?= menuMoverCuenta($c) ?>
        <?php // Siempre presente (oculto en la última etapa): si la cuenta retrocede, el JS lo vuelve a mostrar. ?>
        <button type="button" class="tarjeta-avanzar" data-mover="<?= e((string) $siguiente) ?>"<?= $siguiente ? ' title="Mover a ' . e(ETAPAS_CUENTA[$siguiente]['nombre']) . '" aria-label="Mover a ' . e(ETAPAS_CUENTA[$siguiente]['nombre']) . '"' : ' hidden' ?>><?= icono('flecha', 15) ?></button>
      </div>
    </article>
    <?php
    return (string) ob_get_clean();
}

/** Fila de la lista: las mismas columnas que importan para trabajar la cuenta, con la etapa editable. */
function filaCuenta(array $c, string $hoy, ?array $sugerencia = null): string
{
    $plan = 'plan_cuenta.php?codigo=' . rawurlencode($c['organismo_codigo']);
    $nombre = nombrePropio($c['organismo_nombre']);
    ob_start(); ?>
    <tr class="fila-pipeline" <?= atributosCuenta($c) ?> data-plan="<?= e($plan) ?>">
      <th scope="row" class="col-principal"><div class="cuenta-identidad"><?= emblemaComprador((string) $c['organismo_codigo'], $c['organismo_nombre']) ?>
        <div><a class="fila-titulo" href="<?= e($plan) ?>"><?= e($nombre) ?></a><span class="fila-meta"><?= e(TIPOS_COMPRADOR[$c['tipo']]) ?></span><?= senalesCuenta($c) ?></div></div></th>
      <td class="col-etapa"><label class="sr" for="etapa-<?= e($c['organismo_codigo']) ?>">Etapa de <?= e($nombre) ?></label>
        <span class="etapa-select"><select id="etapa-<?= e($c['organismo_codigo']) ?>" data-cambiar-etapa="<?= e($c['organismo_codigo']) ?>">
          <?php foreach (ETAPAS_CUENTA as $k => $et): ?><option value="<?= e($k) ?>"<?= $k === $c['etapa'] ? ' selected' : '' ?>><?= e($et['nombre']) ?></option><?php endforeach; ?>
        </select></span><?= diasEtapaCuenta($c) ?><?= sugerenciaClienteHtml($sugerencia) ?></td>
      <td class="col-responsable"><span class="fila-responsable">
        <?php if ($c['responsable']): ?><span class="avatar mini-avatar"><?= e(inicialesNombre($c['responsable'])) ?></span><span class="fila-responsable-nombre"><?= e($c['responsable']) ?></span>
        <?php else: ?><span class="avatar mini-avatar sin-asignar">+</span><span class="fila-responsable-nombre tenue">Sin asignar</span><?php endif; ?></span></td>
      <td class="col-jugada"><?= proximaTarea($c, $hoy) ?></td>
      <td class="col-potencial"><?php if (potencialCuenta($c) > 0): ?><strong><?= e(montoCorto(potencialCuenta($c))) ?></strong><small>al año<?= $c['puntaje'] ? ' · ' . (int) $c['puntaje']['puntaje'] . ' pts' : '' ?></small>
        <?php else: ?><span class="tenue">—</span><?php endif; ?></td>
    </tr>
    <?php
    return (string) ob_get_clean();
}

shellInicio('cuentas', 'Cuentas objetivo', $u);
?>
<div class="vista-estilos vista-pipeline vista-cuentas" data-vista="<?= e($vista) ?>">
<header class="pipeline-cab">
  <div class="pipeline-cab-titulo">
    <h1>Cuentas <b>objetivo</b></h1>
    <p>Los compradores que decides trabajar, por etapa de la relación, con sus tareas, su expediente y lo que ha hecho tu agente.</p>
  </div>
  <div class="pipeline-cab-acciones">
    <?php if ($vista !== 'sugeridas' && $todas): ?>
    <nav class="selector-vista" aria-label="Vista de las cuentas">
      <?php foreach (['tablero' => ['Tablero', 'tablero'], 'lista' => ['Lista', 'tabla']] as $clave => [$rotulo, $ico]): ?>
        <a href="<?= e($url(['vista' => $clave === 'tablero' ? '' : $clave])) ?>" data-cambiar-vista="<?= $clave ?>"<?= $vista === $clave ? ' aria-current="page"' : '' ?>><?= icono($ico, 18) ?><span><?= $rotulo ?></span></a>
      <?php endforeach; ?>
    </nav>
    <?php endif; ?>
    <a class="btn primario" href="?vista=sugeridas"><?= icono('objetivo', 18) ?>Elegir cuentas</a>
  </div>
</header>

<?= avisoEstadoMercado($estado) ?>

<nav class="pestanas pestanas-cuentas" aria-label="Cuentas">
  <a href="cuentas_objetivo.php"<?= $vista !== 'sugeridas' ? ' class="activa" aria-current="page"' : '' ?>>Mis cuentas <span><?= $n($resumen['total']) ?></span></a>
  <a href="?vista=sugeridas"<?= $vista === 'sugeridas' ? ' class="activa" aria-current="page"' : '' ?>>Sugeridas <span><?= $n(count($todasSugeridas)) ?></span></a>
</nav>

<?php if ($vista !== 'sugeridas'): ?>
  <?php if (!$todas): ?>
    <div class="vacio"><span class="vacio-icono"><?= icono('objetivo', 28) ?></span>
      <h2>Aún no eliges cuentas objetivo</h2>
      <p>Parte por las sugeridas: están ordenadas por cuánto gastan en tu rubro, si tienen contratos por vencer, cuánta competencia hay y tu relación con ellas.</p>
      <a class="btn primario" href="?vista=sugeridas">Ver cuentas sugeridas<?= icono('flecha', 16) ?></a></div>
  <?php else: ?>
  <section class="pipeline-resumen" aria-label="Resumen de las cuentas">
    <dl class="pipeline-metricas">
      <div class="metrica-principal"><dt title="Lo que tus cuentas adjudican al año en tu rubro (promedio de <?= MESES_MERCADO ?> meses)">Potencial de tus cuentas</dt><dd><strong><?= e(montoCorto($potencialTotal)) ?> <small>al año</small></strong>
        <span><?= $n($resumen['total']) ?> cuentas</span></dd></div>
      <div><dt><?= icono('trofeo', 15) ?>Clientes activos</dt><dd><strong data-indicador="clientes"><?= $n($porEtapa['cliente']) ?></strong>
        <span data-indicador="clientes-pct"><?= (int) round(100 * $porEtapa['cliente'] / max(1, $resumen['total'])) ?> % de tus cuentas</span></dd></div>
      <div><dt><?= icono('reloj', 15) ?>Tareas atrasadas</dt><dd><strong><?= $n($resumen['atrasadas']) ?></strong>
        <span><?= $n($resumen['con_tareas']) ?> de <?= $n($resumen['total']) ?> cuentas con tareas pendientes</span></dd></div>
      <div><dt><?= icono('candado', 15) ?>En ventana de silencio</dt><dd><strong><?= $n($resumen['en_silencio']) ?></strong>
        <span>solo foro hasta la adjudicación</span></dd></div>
    </dl>
    <ol class="pipeline-etapas" aria-label="Cuentas por etapa">
      <?php foreach (ETAPAS_CUENTA as $etapa => $et): ?>
        <li data-etapa="<?= e($etapa) ?>" data-potencial="<?= (int) round($potencialEtapa[$etapa]) ?>" style="--peso: <?= max(1, $porEtapa[$etapa]) ?>">
          <button type="button" data-ir-etapa="<?= e($etapa) ?>" aria-label="<?= e($et['nombre']) ?>: ver en el pipeline">
            <span class="etapa-barra" aria-hidden="true"></span>
            <span class="etapa-nombre"><?= e($et['nombre']) ?></span>
            <span class="etapa-cifras"><strong data-cuenta-etapa="<?= e($etapa) ?>"><?= $n($porEtapa[$etapa]) ?></strong><span data-rotulo-etapa><?= $porEtapa[$etapa] === 1 ? 'cuenta' : 'cuentas' ?></span><span data-potencial-etapa>· <?= e(montoCorto($potencialEtapa[$etapa])) ?>/año</span></span>
          </button>
        </li>
      <?php endforeach; ?>
    </ol>
  </section>

  <form class="tablero-barra pipeline-barra" method="get" data-autoenvio role="search" aria-label="Filtrar cuentas">
    <input type="hidden" name="vista" value="<?= e($vista) ?>" data-defecto="tablero">
    <label class="buscador"><?= icono('lupa', 16) ?><span class="sr">Buscar cuenta</span><input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Buscar cuenta"></label>
    <?php if (count($usuarios) > 1): ?><select name="responsable" aria-label="Responsable"><option value="">Todo el equipo</option>
      <?php foreach ($usuarios as $id => $nombre): ?><option value="<?= (int) $id ?>"<?= (int) $id === $f['responsable_id'] ? ' selected' : '' ?>><?= e($nombre) ?></option><?php endforeach; ?></select><?php endif; ?>
    <noscript><button class="btn chico" type="submit">Aplicar</button></noscript>
    <p class="pipeline-total"><?= $filtrado ? $n(count($cuentas)) . ' de ' . $n($resumen['total']) . ' cuentas · <a href="' . e($url(['q' => '', 'responsable' => ''])) . '">Limpiar</a>' : $n($resumen['total']) . ' cuentas' ?></p>
  </form>

  <div class="vista-panel" data-panel-vista="tablero"<?= $vista === 'tablero' ? '' : ' hidden' ?>>
    <div class="tablero" id="tablero-cuentas">
      <?php foreach (ETAPAS_CUENTA as $etapa => $et): ?>
        <section class="carril" data-carril="<?= e($etapa) ?>" data-etapa="<?= e($etapa) ?>" data-nombre="<?= e($et['nombre']) ?>" aria-labelledby="carril-<?= e($etapa) ?>">
          <header class="carril-cab">
            <h3 id="carril-<?= e($etapa) ?>"><span class="carril-punto"></span><?= e($et['nombre']) ?> <span class="carril-cuenta" data-cuenta-columna="<?= e($etapa) ?>"><?= $n(count($porColumna[$etapa])) ?></span></h3>
            <p class="carril-total"><strong data-potencial-columna="<?= e($etapa) ?>"><?= e(montoCorto(array_sum(array_map('potencialCuenta', $porColumna[$etapa])))) ?></strong> <span>al año</span></p>
            <p class="carril-ayuda"><?= e($et['ayuda']) ?></p>
            <?php if (isset(DIAS_ESTANCADA_CUENTA[$etapa])): ?><p class="carril-estancadas" data-estancadas hidden></p><?php endif; ?>
          </header>
          <div class="zona<?= $porColumna[$etapa] ? '' : ' vacia' ?>" data-soltar="<?= e($etapa) ?>" data-etapa="<?= e($etapa) ?>" aria-label="<?= e($et['nombre']) ?>">
            <?php foreach ($porColumna[$etapa] as $c) {
                echo tarjetaCuenta($c, $hoy, $sugerencias[$c['organismo_codigo']] ?? null);
            } ?>
            <p class="zona-vacia"><?= icono('arrastrar', 15) ?><?= $filtrado ? 'Ninguna cuenta con estos filtros' : 'Arrastra aquí una cuenta' ?></p>
          </div>
        </section>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="vista-panel" data-panel-vista="lista"<?= $vista === 'lista' ? '' : ' hidden' ?>>
    <div class="lista-pipeline">
      <table class="tabla-pipeline">
        <caption class="sr">Cuentas objetivo. Los encabezados ordenan la tabla.</caption>
        <thead><tr>
          <?php foreach (['nombre' => ['Cuenta', 'col-principal'], 'etapa' => ['Etapa', 'col-etapa'], 'responsable' => ['Responsable', 'col-responsable'],
              'jugada' => ['Próxima tarea', 'col-jugada'], 'potencial' => ['Potencial', 'col-potencial']] as $clave => [$rotulo, $clase]): ?>
            <th scope="col" class="<?= $clase ?>"<?= $clave === 'etapa' ? ' aria-sort="ascending"' : '' ?>><button type="button" data-ordenar="<?= $clave ?>"><?= $rotulo ?><span class="orden-ico" aria-hidden="true"></span></button></th>
          <?php endforeach; ?>
        </tr></thead>
        <tbody id="lista-cuentas">
          <?php foreach ($porColumna as $lista) {
              foreach ($lista as $c) {
                  echo filaCuenta($c, $hoy, $sugerencias[$c['organismo_codigo']] ?? null);
              }
          } ?>
        </tbody>
      </table>
      <div class="lista-vacia"<?= $cuentas ? ' hidden' : '' ?>><span class="zona-ilustracion" aria-hidden="true"><?= icono('tabla', 32) ?></span>
        <strong>Ninguna cuenta con estos filtros</strong><p>Prueba con otro responsable o texto.</p></div>
    </div>
  </div>

  <div class="cuentas-apoyo">
    <section class="panel agenda">
      <div class="panel-cab"><div><h2 class="seccion-titulo"><?= icono('calendario', 22) ?>Tareas de las cuentas</h2><p>Próximos 30 días. Todas tus tareas, también las de ofertas, están en <a href="tareas.php">Tareas</a>.</p></div>
        <a class="btn chico texto" href="<?= e($url(['mias' => $f['mias'] ? '' : '1'])) ?>"><?= $f['mias'] ? 'Ver todo el equipo' : 'Solo las mías' ?></a></div>
      <?php $grupos = ['atrasadas' => 'Atrasadas', 'semana' => 'Próximos 7 días', 'proximas' => 'Más adelante'];
      if (!array_filter($agenda)): ?><div class="agenda-vacia"><span aria-hidden="true"><?= icono('calendario', 42) ?></span><p>No hay tareas con fecha en los próximos 30 días.</p></div><?php endif;
      foreach ($grupos as $g => $rotulo): if (!$agenda[$g]) continue; ?>
        <h3 class="agenda-grupo<?= $g === 'atrasadas' ? ' atrasada' : '' ?>"><?= e($rotulo) ?> <span><?= count($agenda[$g]) ?></span></h3>
        <ul class="proximos-avisos">
          <?php foreach ($agenda[$g] as $j): ?><li><span class="proximo-cuando<?= $g === 'atrasadas' ? ' ya' : '' ?>"><?= e(textoPlazoTarea($j['fecha'])) ?><?= $j['responsable'] ? ' · ' . e($j['responsable']) : '' ?></span>
            <a href="<?= e(enlaceTarea($j)) ?>"><?= e($j['titulo']) ?></a>
            <small><?= e(nombrePropio($j['organismo_nombre'])) ?><?= $j['en_pausa'] ? ' · en pausa por ventana de silencio' : '' ?></small></li><?php endforeach; ?>
        </ul>
      <?php endforeach; ?>
    </section>
    <section class="panel consejo-probidad">
      <h2><?= icono('candado', 17) ?>Ventana de silencio</h2>
      <p>Cuando una cuenta tiene una licitación de tu rubro publicada o en evaluación (o una que sigues), la ley solo permite consultas por el foro de Mercado Público hasta la adjudicación. Licitador.app lo detecta: no deja registrar contactos con el organismo y las tareas de contacto quedan en pausa.</p>
    </section>
  </div>
  <?php endif; ?>

<?php else: ?>
  <section class="resultados" aria-labelledby="sugeridas-titulo">
    <h2 id="sugeridas-titulo" class="sr">Cuentas sugeridas</h2>
    <div class="lista-cab lista-filtros">
      <form class="herramientas" method="get" data-autoenvio>
        <input type="hidden" name="vista" value="sugeridas">
        <label class="buscador"><?= icono('lupa', 16) ?><span class="sr">Buscar comprador</span><input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Buscar comprador"></label>
        <?= selectorTipoComprador($tiposSugeridas, $f['tipo']) ?>
        <button class="btn primario" type="submit">Aplicar</button>
      </form>
    </div>
    <div class="resultados-info"><span><?= $n(count($sugeridas)) ?> compradores de tu rubro que aún no son cuentas, por puntaje.</span><?php if ($f['q'] !== '' || $f['tipo'] !== ''): ?><a href="?vista=sugeridas">Limpiar filtros</a><?php endif; ?></div>
    <?php if (!$sugeridas): ?>
      <div class="vacio"><span class="vacio-icono"><?= icono('objetivo', 28) ?></span><h2>No hay compradores para sugerir</h2>
        <p><?= $puntajes ? 'Ya elegiste todos los compradores con estos filtros.' : 'Cuando se calcule tu mercado, aquí verás los compradores ordenados por puntaje.' ?></p></div>
    <?php else: ?>
    <div class="tabla-env"><table class="tabla-mercado tabla-sugeridas">
      <thead><tr><th class="numero">#</th><th>Comprador</th><th>Puntaje</th><th class="ocultar-movil">Gasto en tu rubro</th><th>Agregar como cuenta</th></tr></thead>
      <tbody>
      <?php foreach (array_slice($sugeridas, ($pagina - 1) * $porPagina, $porPagina) as $c): ?>
        <tr>
          <td class="numero tenue"><?= (int) $c['posicion'] ?></td>
          <td><?= enlaceComprador($c['codigo'], $c['nombre']) ?><small><?= e(TIPOS_COMPRADOR[$c['tipo']]) ?><?= $c['por_vencer'] ? ' · ' . $c['por_vencer'] . ' por vencer' : '' ?><?= $c['abiertas'] ? ' · ' . $c['abiertas'] . ' abierta' . ($c['abiertas'] > 1 ? 's' : '') : '' ?></small></td>
          <td><details class="por-que"><summary><strong class="numero"><?= (int) $c['puntaje'] ?></strong> pts</summary><?= desglosePuntajeCuenta($c) ?></details></td>
          <td class="ocultar-movil col-barra"><?= e(montoONada($c['monto'])) ?></td>
          <td><form method="post" action="cuentas_accion.php" class="form-en-linea agregar-cuenta"><?= campoCsrf() ?>
              <input type="hidden" name="accion" value="guardar_cuenta"><input type="hidden" name="volver" value="<?= e(volverAqui()) ?>">
              <input type="hidden" name="codigo" value="<?= e($c['codigo']) ?>">
              <input type="hidden" name="nivel" value="<?= (int) $c['nivel_sugerido'] ?>">
              <button class="btn chico" type="submit"><?= icono('mas', 15) ?>Agregar</button></form></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?= paginacionSimple($pagina, $paginas, static fn (int $p): string => $url(['p' => $p])) ?>
    <?php endif; ?>
  </section>
<?php endif; ?>
</div>
<?php shellFin(['panel.js', 'pipeline.js', 'cuentas.js']);
