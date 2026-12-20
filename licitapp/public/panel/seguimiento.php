<?php
/**
 * Pipeline comercial: de la señal a la adjudicación, como un pipeline de negocios de un CRM. Arriba, el resumen (métricas
 * y licitaciones por etapa); debajo, una barra de filtros común y dos vistas del mismo pipeline:
 *   · Tablero (?vista=tablero): columnas por etapa; arrastrar para mover. La columna de señales (negocio probable antes
 *     de que exista la licitación) solo aparece si SENALES_EN_SEGUIMIENTO es true; hoy se trabajan en el Plan de cuenta.
 *   · Lista (?vista=lista): una fila por licitación, ordenable por columna; la etapa se cambia en la misma fila.
 * Ambas abren el panel lateral (responsable, pasos de preparación y nota). Al final, el radar de cierres.
 * Sin JavaScript se ve la vista pedida en la URL y se edita en la ficha.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require __DIR__ . '/../../config/seguimiento.php';
require __DIR__ . '/../../config/senales.php';
require __DIR__ . '/../../config/vistas_mercado.php';
require __DIR__ . '/../../config/vistas_cuentas.php';

$u = requerirLogin();
$t = tableroSeguimiento((int) $u['account_id']);
$senales = SENALES_EN_SEGUIMIENTO ? senalesAbiertas((int) $u['account_id']) : [];
$resumenSenales = SENALES_EN_SEGUIMIENTO ? resumenSenales((int) $u['account_id'], $senales) : ['publicadas' => 0];
$niveles = nivelesPorOrganismo((int) $u['account_id']);
$cuentasObjetivo = cuentasObjetivo((int) $u['account_id'], [], []);
$m = $t['metricas'];
$usuarios = $t['usuarios'];
$carriles = ['senal' => [], 'interesa' => ['interesa'], 'preparando' => ['preparando'], 'postulada' => ['postulada'], 'resultado' => ['ganada', 'perdida']];
if (!SENALES_EN_SEGUIMIENTO) {
    unset($carriles['senal']);
}
$rotuloCarril = ['senal' => 'Señal', 'interesa' => 'Interesa', 'preparando' => 'Preparando oferta', 'postulada' => 'Postulada', 'resultado' => 'Resultado'];
$ayudaCarril = [
    'senal' => 'Negocio probable antes de publicarse',
    'interesa' => 'Evalúa si conviene postular',
    'preparando' => 'Arma la oferta antes del cierre',
    'postulada' => 'Oferta enviada, espera la adjudicación',
    'resultado' => 'Lo que ya se adjudicó',
];
$rotuloZona = ['ganada' => 'Ganadas', 'perdida' => 'No ganadas'];
$rotuloEtapa = ['interesa' => 'Interesa', 'preparando' => 'Preparando', 'postulada' => 'Postulada', 'ganada' => 'Ganadas', 'perdida' => 'No ganadas'];
// Vista del pipeline: tablero (kanban) o lista (tabla). Sin parámetro, el JS respeta la última que eligió esta persona.
$vista = ($_GET['vista'] ?? '') === 'lista' ? 'lista' : 'tablero';
$n = static fn (int $x): string => number_format($x, 0, ',', '.');
$cuentaCarril = ['senal' => count($senales), 'interesa' => count($t['columnas']['interesa']), 'preparando' => count($t['columnas']['preparando']),
    'postulada' => count($t['columnas']['postulada']), 'resultado' => $t['totales']['ganada']['n'] + $t['totales']['perdida']['n']];
// Se ve primero la lista de resultados con la tarjeta más reciente.
$ultima = static fn (string $e): string => (string) ($t['columnas'][$e][0]['etapa_desde'] ?? '');
$vistaResultado = $ultima('perdida') > $ultima('ganada') ? 'perdida' : 'ganada';
$monto = static fn (?float $v): string => $v ? montoCorto($v) : '$0';
$datos = [];

/** Tarjeta del tablero; deja en $datos lo que necesita el panel lateral. */
function tarjetaSeguimiento(array $c, array $usuarios, array &$datos): string
{
    $siguiente = ['interesa' => 'preparando', 'preparando' => 'postulada'];
    $abierta = in_array($c['etapa'], ETAPAS_ABIERTAS, true);
    $urgencia = $c['dias'] === null ? 'baja' : ($c['dias'] <= 1 ? 'alta' : ($c['dias'] <= 3 ? 'media' : 'baja'));
    $titulo = tituloLegible($c['nombre']);
    $organismo = nombrePropio($c['organismo'] ?? '');
    $ficha = 'licitacion.php?codigo=' . rawurlencode($c['codigo']);
    // Texto del plazo mientras se evalúa o prepara; después importa el estado oficial.
    $textoAbierta = $c['cierre'] === null ? 'Sin fecha de cierre' : ($c['activa'] ? textoCierre($c['cierre']) : 'Cerró el ' . fechaCorta($c['cierre'], false));
    $textoOficial = 'Estado oficial: ' . ($c['estado_oficial'] ?? 's/i');
    $datos[$c['codigo']] = [
        'nombre' => $titulo,
        'meta' => implode(' · ', array_filter([$organismo, regionCorta($c['region'])])),
        'estado' => (string) $c['estado_oficial'],
        'cierre' => $textoAbierta . ($c['cierre'] && $c['activa'] ? ' · ' . fechaCorta($c['cierre']) : ''),
        'monto' => $c['monto'] ? montoCorto($c['monto']) . ' estimado' : 'No publicado' . ($c['tipo'] ? ' (licitación ' . $c['tipo'] . ')' : ''),
        'score' => $c['score'],
        'ficha' => $ficha,
        'oferta' => 'oferta.php?codigo=' . rawurlencode($c['codigo']),
        'link' => $c['link'],
        'preparacion' => $c['preparacion'],
        'responsable_id' => $c['responsable_id'],
        'nota' => (string) $c['nota'],
        'actividad' => $c['etapa_desde'] ? 'En esta etapa desde el ' . fechaCorta($c['etapa_desde'], false) . ($c['movida_por'] ? ' · la movió ' . $c['movida_por'] : '') : '',
    ];
    $hechos = count($c['preparacion']);
    ob_start(); ?>
    <article class="tarjeta" draggable="true" tabindex="0" data-codigo="<?= e($c['codigo']) ?>" data-etapa="<?= e($c['etapa']) ?>"
      data-monto="<?= e((string) ($c['monto'] ?? 0)) ?>" data-dias="<?= e((string) ($c['dias'] ?? '')) ?>" data-activa="<?= $c['activa'] ? '1' : '0' ?>"
      data-cierre="<?= e((string) ($c['cierre_ts'] ?? '')) ?>" data-responsable="<?= e((string) ($c['responsable_id'] ?? '')) ?>"
      data-busqueda="<?= e(mb_strtolower($titulo . ' ' . $organismo . ' ' . $c['codigo'])) ?>" aria-label="<?= e($titulo) ?>">
      <div class="tarjeta-cab">
        <span class="tarjeta-codigo"><?= e($c['codigo']) ?></span>
        <?php if ($c['responsable']): ?><span class="avatar mini-avatar" title="Responsable: <?= e($c['responsable']) ?>"><?= e(inicialesNombre($c['responsable'])) ?></span>
        <?php else: ?><span class="avatar mini-avatar sin-asignar" title="Sin responsable">+</span><?php endif; ?>
      </div>
      <h4 class="tarjeta-titulo"><?= e($titulo) ?></h4>
      <p class="tarjeta-org"><?= e($organismo) ?></p>
      <?php if ($c['activa'] && $c['ventana'] !== null): ?>
        <div class="ventana" data-urgencia="<?= $urgencia ?>" title="Ya pasó el <?= $c['ventana'] ?> % del plazo para ofertar"><span style="width:<?= $c['ventana'] ?>%"></span></div>
      <?php endif; ?>
      <p class="tarjeta-plazo" data-urgencia="<?= $c['activa'] ? $urgencia : 'baja' ?>" data-abierta="<?= e($textoAbierta) ?>" data-oficial="<?= e($textoOficial) ?>"><?= icono('reloj', 13) ?><span><?= e($abierta ? $textoAbierta : $textoOficial) ?></span></p>
      <div class="tarjeta-pie">
        <span class="tarjeta-monto"><?= e($c['monto'] ? montoCorto($c['monto']) : 'Sin monto') ?></span>
        <?php if ($c['score'] !== null): ?><span class="mini-dato" title="Afinidad con tu perfil"><?= icono('objetivo', 13) ?><?= $c['score'] ?></span><?php endif; ?>
        <span class="mini-dato dato-pasos<?= $hechos ? '' : ' vacio-dato' ?>" title="Pasos de la oferta completados"><?= icono('checklist', 13) ?><span><?= $hechos ?>/<?= count(PASOS_PREPARACION) ?></span></span>
        <span class="mini-dato dato-nota"<?= $c['nota'] ? '' : ' hidden' ?> title="Tiene nota del equipo"><?= icono('nota', 13) ?></span>
        <?= diasEtapaHtml(diasEnEtapa($c['etapa_desde']), DIAS_ESTANCADA_SEGUIMIENTO[$c['etapa']] ?? null) ?>
        <?php if (isset($siguiente[$c['etapa']])): ?>
          <button type="button" class="tarjeta-avanzar" data-mover="<?= e($siguiente[$c['etapa']]) ?>" title="Mover a <?= e(SEGUIMIENTO[$siguiente[$c['etapa']]]) ?>" aria-label="Mover a <?= e(SEGUIMIENTO[$siguiente[$c['etapa']]]) ?>"><?= icono('flecha', 15) ?></button>
        <?php endif; ?>
      </div>
      <?php if ($c['aviso']): ?>
        <div class="tarjeta-aviso" data-tipo="<?= e($c['aviso']['tipo']) ?>"><span><?= e($c['aviso']['texto']) ?></span>
          <span class="tarjeta-aviso-acciones"><?php foreach ($c['aviso']['acciones'] as $destino => $rotulo): ?><button type="button" data-mover="<?= e($destino) ?>"><?= e($rotulo) ?></button><?php endforeach; ?></span></div>
      <?php endif; ?>
      <a class="sr" href="<?= e($ficha) ?>">Abrir la ficha de <?= e($titulo) ?></a>
    </article>
    <?php
    return (string) ob_get_clean();
}

/** Fila de la vista Lista: los mismos datos de la tarjeta, ordenables por columna. La etapa se cambia en la misma fila. */
function filaSeguimiento(array $c, array $usuarios): string
{
    $titulo = tituloLegible($c['nombre']);
    $organismo = nombrePropio($c['organismo'] ?? '');
    $urgencia = !$c['activa'] || $c['dias'] === null ? 'baja' : ($c['dias'] <= 1 ? 'alta' : ($c['dias'] <= 3 ? 'media' : 'baja'));
    $hechos = count($c['preparacion']);
    $total = count(PASOS_PREPARACION);
    $diasEtapa = diasEnEtapa($c['etapa_desde']);
    ob_start(); ?>
    <tr class="fila-pipeline" data-codigo="<?= e($c['codigo']) ?>" data-etapa="<?= e($c['etapa']) ?>" data-monto="<?= e((string) ($c['monto'] ?? 0)) ?>"
      data-dias="<?= e((string) ($c['dias'] ?? '')) ?>" data-activa="<?= $c['activa'] ? '1' : '0' ?>" data-cierre="<?= e((string) ($c['cierre_ts'] ?? '')) ?>"
      data-responsable="<?= e((string) ($c['responsable_id'] ?? '')) ?>" data-busqueda="<?= e(mb_strtolower($titulo . ' ' . $organismo . ' ' . $c['codigo'])) ?>"
      data-orden-nombre="<?= e(mb_strtolower($titulo)) ?>" data-orden-etapa="<?= (int) array_search($c['etapa'], ETAPAS_TABLERO, true) ?>"
      data-orden-responsable="<?= e(mb_strtolower((string) $c['responsable'])) ?>" data-orden-score="<?= e((string) ($c['score'] ?? '')) ?>" data-orden-pasos="<?= $hechos ?>" data-orden-dias="<?= e((string) ($diasEtapa ?? '')) ?>">
      <th scope="row" class="col-principal">
        <a class="fila-titulo" href="licitacion.php?codigo=<?= e(rawurlencode($c['codigo'])) ?>" data-abrir="<?= e($c['codigo']) ?>"><?= e($titulo) ?></a>
        <span class="fila-meta"><span class="fila-codigo"><?= e($c['codigo']) ?></span> · <?= e($organismo) ?></span>
        <?php if ($c['aviso']): ?><span class="fila-aviso" data-tipo="<?= e($c['aviso']['tipo']) ?>"><?= icono('alerta', 13) ?><?= e($c['aviso']['texto']) ?></span><?php endif; ?>
      </th>
      <td class="col-etapa">
        <label class="sr" for="etapa-<?= e($c['codigo']) ?>">Etapa de <?= e($titulo) ?></label>
        <span class="etapa-select"><select id="etapa-<?= e($c['codigo']) ?>" data-cambiar-etapa="<?= e($c['codigo']) ?>">
          <?php foreach (ETAPAS_TABLERO as $etapa): ?><option value="<?= e($etapa) ?>"<?= $etapa === $c['etapa'] ? ' selected' : '' ?>><?= e(SEGUIMIENTO[$etapa]) ?></option><?php endforeach; ?>
        </select></span>
        <?= diasEtapaHtml($diasEtapa, DIAS_ESTANCADA_SEGUIMIENTO[$c['etapa']] ?? null) ?>
      </td>
      <td class="col-responsable"><span class="fila-responsable">
        <?php if ($c['responsable']): ?><span class="avatar mini-avatar"><?= e(inicialesNombre($c['responsable'])) ?></span><span class="fila-responsable-nombre"><?= e($c['responsable']) ?></span>
        <?php else: ?><span class="avatar mini-avatar sin-asignar">+</span><span class="fila-responsable-nombre tenue">Sin asignar</span><?php endif; ?>
      </span></td>
      <td class="col-monto"><?= e($c['monto'] ? montoCorto($c['monto']) : '—') ?></td>
      <td class="col-cierre"><span class="fila-cierre" data-urgencia="<?= $urgencia ?>"><?= e($c['cierre'] ? fechaCorta($c['cierre'], false) : 'Sin fecha') ?></span>
        <small><?= e($c['cierre'] === null ? '' : ($c['activa'] ? textoCierre($c['cierre']) : 'Cerrada')) ?></small></td>
      <td class="col-pasos"><span class="fila-pasos" title="<?= $hechos ?> de <?= $total ?> pasos de la oferta"><span class="fila-pasos-barra"><span style="width:<?= (int) round(100 * $hechos / $total) ?>%"></span></span><span class="fila-pasos-n"><?= $hechos ?>/<?= $total ?></span></span></td>
      <td class="col-score"><?= $c['score'] !== null ? '<span class="fila-score">' . (int) $c['score'] . '</span>' : '<span class="tenue">—</span>' ?></td>
    </tr>
    <?php
    return (string) ob_get_clean();
}

/** Tarjeta de una señal (sin licitación todavía): no se arrastra; se confirma la licitación publicada o se descarta. */
function tarjetaSenal(array $s, array $niveles): string
{
    $organismo = nombrePropio($s['organismo_nombre']);
    $cuando = $s['fecha_estimada'] === null ? 'Sin fecha estimada'
        : ($s['origen'] === 'contrato' ? ucfirst(textoFinContrato($s['fecha_estimada'])) : 'Se espera hacia ' . fechaCorta($s['fecha_estimada'], false));
    $l = $s['candidata'];
    ob_start(); ?>
    <article class="senal<?= $l ? ' con-candidata' : '' ?>" data-busqueda="<?= e(mb_strtolower(tituloLegible($s['titulo']) . ' ' . $organismo . ' ' . ($s['contrato_codigo'] ?? ''))) ?>"
      data-responsable="<?= e((string) ($s['responsable_id'] ?? '')) ?>" data-dias="" data-activa="0">
      <div class="tarjeta-cab">
        <span class="senal-origen"><?= $s['origen'] === 'contrato' ? icono('calendario', 13) . 'Contrato por vencer' : icono('radar', 13) . 'Señal del equipo' ?></span>
        <?php if ($s['responsable']): ?><span class="avatar mini-avatar" title="Responsable: <?= e($s['responsable']) ?>"><?= e(inicialesNombre($s['responsable'])) ?></span>
        <?php else: ?><span class="avatar mini-avatar sin-asignar" title="Sin responsable">+</span><?php endif; ?>
      </div>
      <h4 class="tarjeta-titulo"><?= e(tituloLegible($s['titulo'])) ?></h4>
      <p class="tarjeta-org"><?= e($organismo) ?><?= isset($niveles[$s['organismo_codigo']]) ? ' ' . pillNivel($niveles[$s['organismo_codigo']]) : '' ?></p>
      <p class="tarjeta-plazo"><?= icono('reloj', 13) ?><span><?= e($cuando) ?><?= $s['fecha_estimada'] && $s['origen'] === 'contrato' ? ' · ' . e(fechaCorta($s['fecha_estimada'], false)) : '' ?></span></p>
      <div class="tarjeta-pie">
        <span class="tarjeta-monto"><?= e($s['monto_referencia'] ? montoCorto($s['monto_referencia']) : 'Sin monto') ?></span>
        <?php if ($s['incumbente']): ?><span class="mini-dato" title="Quién tiene hoy el contrato"><?= icono('trofeo', 13) ?><?= e(mb_strimwidth(nombrePropio($s['incumbente']), 0, 26, '…')) ?></span><?php endif; ?>
      </div>
      <?php if ($l): ?>
        <div class="senal-candidata">
          <p><strong><?= $l['abierta'] ? 'Ya publicó, abierta:' : 'Ya publicó:' ?></strong> <a href="licitacion.php?codigo=<?= e(rawurlencode($l['codigo_externo'])) ?>"><?= e(mb_strimwidth(tituloLegible($l['nombre']), 0, 70, '…')) ?></a>
            <small><?= e($l['codigo_externo']) ?> · publicada <?= e(fechaCorta($l['fecha_publicacion'], false)) ?><?= $l['abierta'] && $l['fecha_cierre'] ? ' · ' . e(mb_strtolower(textoCierre($l['fecha_cierre']))) : '' ?></small></p>
          <?= formAccionCuenta('convertir_senal', ['senal_id' => $s['id'], 'licitacion' => $l['codigo_externo']], icono('flecha', 14) . 'Es esta: pasar a Interesa', 'btn chico primario') ?>
        </div>
      <?php endif; ?>
      <div class="senal-acciones">
        <?php if ($s['contrato_codigo']): ?><a class="btn-enlace" href="licitacion.php?codigo=<?= e(rawurlencode($s['contrato_codigo'])) ?>">Ver el contrato actual</a><?php endif; ?>
        <?= formAccionCuenta('estado_senal', ['senal_id' => $s['id'], 'estado' => 'descartada'], 'Descartar', 'btn-enlace tenue') ?>
      </div>
    </article>
    <?php
    return (string) ob_get_clean();
}

$proxima = $m['cierran_semana']['proxima'];
$diasSemana = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];

shellInicio('seguimiento', 'Seguimiento', $u);
?>
<div class="vista-estilos vista-pipeline vista-seguimiento" data-vista="<?= e($vista) ?>">
<header class="pipeline-cab">
  <div class="pipeline-cab-titulo">
    <h1>Seguimiento de <b>licitaciones</b></h1>
    <p><?= e(fraseEmbudo($m)) ?></p>
  </div>
  <div class="pipeline-cab-acciones">
    <nav class="selector-vista" aria-label="Vista del pipeline">
      <?php foreach (['tablero' => ['Tablero', 'tablero'], 'lista' => ['Lista', 'tabla']] as $clave => [$rotulo, $ico]): ?>
        <a href="?vista=<?= $clave ?>" data-cambiar-vista="<?= $clave ?>"<?= $vista === $clave ? ' aria-current="page"' : '' ?>><?= icono($ico, 18) ?><span><?= $rotulo ?></span></a>
      <?php endforeach; ?>
    </nav>
    <a class="btn primario" href="oportunidades.php"><?= icono('mas', 18) ?>Buscar oportunidades</a>
  </div>
</header>

<section class="pipeline-resumen" aria-label="Resumen del pipeline">
  <dl class="pipeline-metricas">
    <div class="metrica-principal"><dt>En juego</dt><dd><strong data-indicador="en-juego"><?= e($monto($m['en_juego']['valor'])) ?></strong>
      <span data-indicador="en-juego-n"><?= $m['en_juego']['n'] ?> <?= $m['en_juego']['n'] === 1 ? 'licitación abierta o postulada' : 'licitaciones abiertas o postuladas' ?></span></dd></div>
    <div><dt><?= icono('reloj', 15) ?>Cierran en 7 días</dt><dd><strong data-indicador="semana"><?= $m['cierran_semana']['n'] ?></strong>
      <span><?= $proxima ? 'La próxima ' . e(mb_strtolower(textoCierre($proxima['cierre']))) : 'Nada urgente esta semana' ?></span></dd></div>
    <div><dt><?= icono('porcentaje', 15) ?>Tasa de adjudicación</dt><dd><strong data-indicador="tasa"><?= $m['tasa'] !== null ? $m['tasa'] . '%' : '—' ?></strong>
      <span data-indicador="tasa-detalle"><?= $m['resueltas'] ? $m['ganado']['n'] . ' de ' . $m['resueltas'] . ' resueltas' : 'Aún sin resultados' ?></span></dd></div>
    <div><dt><?= icono('trofeo', 15) ?>Ganado</dt><dd><strong data-indicador="ganado"><?= e($monto($m['ganado']['valor'])) ?></strong>
      <span data-indicador="ganado-n"><?= $m['ganado']['n'] ?> <?= $m['ganado']['n'] === 1 ? 'adjudicación' : 'adjudicaciones' ?></span></dd></div>
  </dl>
  <ol class="pipeline-etapas" aria-label="Licitaciones por etapa">
    <?php foreach (ETAPAS_TABLERO as $etapa):
        $cuantas = $m['por_etapa'][$etapa]['n']; ?>
      <li data-etapa="<?= e($etapa) ?>" style="--peso: <?= max(1, $cuantas) ?>">
        <button type="button" data-ir-etapa="<?= e($etapa) ?>" aria-label="<?= e(SEGUIMIENTO[$etapa]) ?>: ver en el pipeline">
          <span class="etapa-barra" aria-hidden="true"></span>
          <span class="etapa-nombre"><?= e($rotuloEtapa[$etapa]) ?></span>
          <span class="etapa-cifras"><strong data-cuenta-etapa="<?= e($etapa) ?>"><?= $n($cuantas) ?></strong><span data-valor-etapa="<?= e($etapa) ?>"><?= e($monto($m['por_etapa'][$etapa]['valor'])) ?></span></span>
        </button>
      </li>
    <?php endforeach; ?>
  </ol>
</section>

<?php if ($m['total'] === 0): ?>
  <div class="seg-bienvenida">
    <span class="vacio-icono"><?= icono('tablero', 28) ?></span>
    <div>
      <h2>Tu tablero está listo</h2>
      <ol>
        <li>En <strong>Oportunidades</strong> o en la ficha, cambia el estado a <strong>Interesa</strong>.</li>
        <li>Aquí, arrastra la tarjeta a medida que avanzas: preparando, postulada y resultado.</li>
        <li>Abre una tarjeta para asignar un responsable, marcar los pasos de la oferta y dejar notas.</li>
      </ol>
    </div>
    <a class="btn primario" href="oportunidades.php">Ver oportunidades<?= icono('flecha', 16) ?></a>
  </div>
<?php endif; ?>

<div class="tablero-barra pipeline-barra" role="group" aria-label="Filtros del pipeline">
  <label class="buscador"><?= icono('lupa', 16) ?><span class="sr">Filtrar licitaciones</span><input type="search" id="filtro-texto" placeholder="Buscar por nombre, organismo o código" autocomplete="off"></label>
  <select id="filtro-responsable" class="control" aria-label="Responsable">
    <option value="">Todo el equipo</option>
    <option value="<?= (int) $u['id'] ?>">Asignadas a mí</option>
    <option value="sin">Sin responsable</option>
    <?php foreach ($usuarios as $id => $nombre): if ((int) $id === (int) $u['id']) continue; ?><option value="<?= (int) $id ?>"><?= e($nombre) ?></option><?php endforeach; ?>
  </select>
  <select id="filtro-etapa" class="control" aria-label="Etapa">
    <option value="">Todas las etapas</option>
    <?php foreach (ETAPAS_TABLERO as $etapa): ?><option value="<?= e($etapa) ?>"><?= e(SEGUIMIENTO[$etapa]) ?></option><?php endforeach; ?>
  </select>
  <label class="filtro-plazo"><input type="checkbox" id="filtro-semana"><?= icono('reloj', 15) ?>Cierran en 7 días</label>
  <p class="pipeline-total" id="pipeline-total"><?= $n(array_sum(array_map('count', $t['columnas']))) ?> licitaciones</p>
</div>
<p class="tablero-filtrado" id="tablero-filtrado" aria-live="polite" hidden></p>

<div class="vista-panel" id="vista-tablero" data-panel-vista="tablero"<?= $vista === 'tablero' ? '' : ' hidden' ?>>
<nav class="etapas-movil" aria-label="Etapas">
  <?php foreach ($carriles as $clave => $etapas): ?>
    <button type="button" data-ver-carril="<?= e($clave) ?>" data-etapa="<?= e($clave) ?>" aria-controls="tablero"><?= e($rotuloCarril[$clave]) ?> <span data-cuenta-carril="<?= e($clave) ?>"><?= $n($cuentaCarril[$clave]) ?></span></button>
  <?php endforeach; ?>
</nav>

<div class="tablero" id="tablero" data-usuario="<?= (int) $u['id'] ?>" data-limite-resultados="<?= LIMITE_RESULTADOS ?>">
  <?php foreach ($carriles as $clave => $etapas): ?>
    <section class="carril" data-carril="<?= e($clave) ?>" aria-labelledby="carril-<?= e($clave) ?>">
      <header class="carril-cab">
        <h3 id="carril-<?= e($clave) ?>"><span class="carril-punto"></span><?= e($rotuloCarril[$clave]) ?> <span class="carril-cuenta" data-cuenta-carril="<?= e($clave) ?>"><?= $n($cuentaCarril[$clave]) ?></span></h3>
        <?php if (isset(DIAS_ESTANCADA_SEGUIMIENTO[$clave])): ?><p class="carril-estancadas" data-estancadas hidden></p><?php endif; ?>
        <p class="carril-total"><?php if ($clave === 'senal'): ?><strong><?= $resumenSenales['publicadas'] ? $resumenSenales['publicadas'] . ' ya ' . ($resumenSenales['publicadas'] === 1 ? 'publicada' : 'publicadas') : 'Antes de publicarse' ?></strong>
          <?php elseif ($clave === 'resultado'): ?><strong>Adjudicadas</strong>
          <?php else: ?><strong data-valor-etapa="<?= e($clave) ?>"><?= e($monto($m['por_etapa'][$clave]['valor'])) ?></strong><?php endif; ?></p>
        <p class="carril-ayuda"><?= e($ayudaCarril[$clave]) ?></p>
      </header>
      <?php if ($clave === 'senal'): ?>
        <div class="zona zona-senal<?= $senales ? '' : ' vacia' ?>" aria-label="Señales">
          <?php foreach ($senales as $sn) {
              echo tarjetaSenal($sn, $niveles);
          } ?>
          <p class="zona-vacia"><?= icono('radar', 15) ?>Los contratos por vencer de tus cuentas objetivo aparecen aquí</p>
          <details class="nueva-senal">
            <summary><?= icono('mas', 14) ?>Agregar señal</summary>
            <?php if (!$cuentasObjetivo): ?><p class="ayuda">No hay cuentas objetivo configuradas.</p>
            <?php else: ?>
            <form method="post" action="cuentas_accion.php" class="form"><?= campoCsrf() ?>
              <input type="hidden" name="accion" value="crear_senal"><input type="hidden" name="volver" value="seguimiento.php">
              <label class="campo"><span>Cuenta</span><select name="organismo" required>
                <?php foreach ($cuentasObjetivo as $co): ?><option value="<?= e($co['organismo_codigo']) ?>"><?= e(nombrePropio($co['organismo_nombre'])) ?></option><?php endforeach; ?></select></label>
              <label class="campo"><span>Qué esperas que compre</span><input type="text" name="titulo" maxlength="255" required placeholder="Ej.: campaña de verano, como cada año"></label>
              <label class="campo"><span>Cuándo, más o menos</span><input type="date" name="fecha_estimada"></label>
              <button class="btn chico primario" type="submit">Agregar</button>
            </form>
            <?php endif; ?>
          </details>
        </div>
      <?php elseif ($clave === 'resultado'): ?>
        <div class="resultado-zonas" role="tablist" aria-label="Resultados recientes">
          <?php foreach (ETAPAS_RESULTADO as $etapa): ?>
            <button type="button" class="zona-resultado" role="tab" id="pestana-<?= e($etapa) ?>" aria-controls="lista-<?= e($etapa) ?>"
              aria-selected="<?= $etapa === $vistaResultado ? 'true' : 'false' ?>" data-soltar="<?= e($etapa) ?>" data-ver-resultado="<?= e($etapa) ?>" data-etapa="<?= e($etapa) ?>">
              <span class="zona-resultado-ico"><?= icono($etapa === 'ganada' ? 'trofeo' : 'no', 16) ?></span>
              <span class="zona-resultado-txt"><small><?= e($rotuloZona[$etapa]) ?></small><strong data-cuenta-etapa="<?= e($etapa) ?>"><?= $n($t['totales'][$etapa]['n']) ?></strong></span>
              <span class="zona-resultado-valor" data-valor-etapa="<?= e($etapa) ?>"><?= e($monto($t['totales'][$etapa]['valor'])) ?></span>
              <span class="zona-resultado-soltar"><?= icono('arrastrar', 13) ?>Suelta aquí</span>
            </button>
          <?php endforeach; ?>
        </div>
        <?php foreach (ETAPAS_RESULTADO as $etapa):
            $mostradas = $t['columnas'][$etapa];
            $valorMostrado = array_sum(array_filter(array_column($mostradas, 'monto'), 'is_numeric')); ?>
          <div class="lista-resultado<?= $mostradas ? '' : ' vacia' ?>" id="lista-<?= e($etapa) ?>" role="tabpanel" aria-labelledby="pestana-<?= e($etapa) ?>"
            data-lista="<?= e($etapa) ?>" data-etapa="<?= e($etapa) ?>" data-ocultas="<?= $t['totales'][$etapa]['n'] - count($mostradas) ?>"
            data-valor-oculto="<?= e((string) max(0, $t['totales'][$etapa]['valor'] - $valorMostrado)) ?>"<?= $etapa === $vistaResultado ? '' : ' hidden' ?>>
            <?php foreach ($mostradas as $c) {
                echo tarjetaSeguimiento($c, $usuarios, $datos);
            } ?>
            <p class="zona-vacia"><?= icono('arrastrar', 15) ?><?= $etapa === 'ganada' ? 'Aún no registras adjudicaciones ganadas' : 'Sin licitaciones no ganadas' ?></p>
          </div>
        <?php endforeach; ?>
        <a class="ver-historial" href="resultados.php"><?= icono('tablero', 15) ?><span>Historial completo · <span data-cuenta-carril="resultado"><?= $n($cuentaCarril['resultado']) ?></span></span><?= icono('flecha', 15) ?></a>
      <?php else: ?>
        <div class="zona<?= $t['columnas'][$clave] ? '' : ' vacia' ?>" data-soltar="<?= e($clave) ?>" data-lista="<?= e($clave) ?>" data-etapa="<?= e($clave) ?>" aria-label="<?= e(SEGUIMIENTO[$clave]) ?>">
          <?php foreach ($t['columnas'][$clave] as $c) {
              echo tarjetaSeguimiento($c, $usuarios, $datos);
          } ?>
          <div class="zona-vacia zona-orientacion">
            <span class="zona-ilustracion" aria-hidden="true"><?= icono($clave === 'interesa' ? 'lupa' : ($clave === 'postulada' ? 'rayo' : 'nota'), 38) ?></span>
            <strong><?= $clave === 'interesa' ? 'Aún no tienes licitaciones en Interesa' : ($clave === 'postulada' ? 'Aún no tienes licitaciones postuladas' : 'Prepara tu próxima oferta') ?></strong>
            <p><?= $clave === 'interesa' ? 'Marca una oportunidad como Interesa para evaluarla aquí.' : ($clave === 'postulada' ? 'Cuando envíes una oferta, muévela a esta etapa para hacer seguimiento.' : 'Mueve aquí una licitación cuando empieces a preparar la oferta.') ?></p>
            <a class="btn chico" href="oportunidades.php"><?= icono('lupa', 15) ?>Ver oportunidades</a>
          </div>
        </div>
      <?php endif; ?>
    </section>
  <?php endforeach; ?>
</div>
</div>

<div class="vista-panel" id="vista-lista" data-panel-vista="lista"<?= $vista === 'lista' ? '' : ' hidden' ?>>
  <div class="lista-pipeline">
    <table class="tabla-pipeline">
      <caption class="sr">Licitaciones en seguimiento. Los encabezados ordenan la tabla.</caption>
      <thead><tr>
        <?php foreach (['nombre' => ['Licitación', 'col-principal'], 'etapa' => ['Etapa', 'col-etapa'], 'responsable' => ['Responsable', 'col-responsable'],
            'monto' => ['Monto', 'col-monto'], 'cierre' => ['Cierre', 'col-cierre'], 'pasos' => ['Oferta', 'col-pasos'], 'score' => ['Afinidad', 'col-score']] as $clave => [$rotulo, $clase]): ?>
          <th scope="col" class="<?= $clase ?>"<?= $clave === 'etapa' ? ' aria-sort="ascending"' : '' ?>><button type="button" data-ordenar="<?= $clave ?>"><?= $rotulo ?><span class="orden-ico" aria-hidden="true"></span></button></th>
        <?php endforeach; ?>
      </tr></thead>
      <tbody id="lista-filas">
        <?php foreach (ETAPAS_TABLERO as $etapa) {
            foreach ($t['columnas'][$etapa] as $c) {
                echo filaSeguimiento($c, $usuarios);
            }
        } ?>
      </tbody>
    </table>
    <div class="lista-vacia"<?= array_filter($t['columnas']) ? ' hidden' : '' ?>>
      <span class="zona-ilustracion" aria-hidden="true"><?= icono('tabla', 32) ?></span>
      <strong data-lista-vacia-titulo>Aún no sigues licitaciones</strong>
      <p data-lista-vacia-texto>Marca una oportunidad como Interesa para verla aquí.</p>
    </div>
  </div>
  <p class="lista-nota"><?= icono('info', 15) ?><?php if (SENALES_EN_SEGUIMIENTO): ?>Las señales (negocio antes de publicarse) se ven en el tablero. <?php endif; ?>De los resultados se muestran los <?= LIMITE_RESULTADOS ?> más recientes; el resto está en el <a href="resultados.php">historial completo</a>.</p>
</div>

<section class="radar-cierres radar-secundario" aria-labelledby="radar-titulo">
  <div class="radar-cab">
    <div><h2 id="radar-titulo"><?= icono('calendario', 18) ?>Radar de cierres</h2><p>Lo que estás evaluando o preparando, en las próximas dos semanas.</p></div>
    <div class="radar-leyenda"><span data-etapa="interesa">Interesa</span><span data-etapa="preparando">Preparando</span></div>
  </div>
  <div class="radar-dias" role="list">
    <?php foreach ($t['radar'] as $dias => $lista):
        $ts = strtotime("+$dias days");
        $finde = in_array((int) date('w', $ts), [0, 6], true); ?>
      <div class="radar-dia<?= $dias === 0 ? ' hoy' : '' ?><?= $finde ? ' finde' : '' ?>" role="listitem" aria-label="<?= e(($dias === 0 ? 'Hoy' : $diasSemana[(int) date('w', $ts)] . ' ' . date('j', $ts)) . ': ' . count($lista) . ' cierres') ?>">
        <span class="radar-fecha"><small><?= $dias === 0 ? 'hoy' : e($diasSemana[(int) date('w', $ts)]) ?></small><?= date('j', $ts) ?></span>
        <span class="radar-puntos">
          <?php foreach (array_slice($lista, 0, 4) as $c): ?><button type="button" class="radar-punto" data-abrir="<?= e($c['codigo']) ?>" data-etapa="<?= e($c['etapa']) ?>"
            title="<?= e(tituloLegible($c['nombre']) . ' — ' . textoCierre($c['cierre'])) ?>" aria-label="<?= e(tituloLegible($c['nombre']) . ', ' . mb_strtolower(textoCierre($c['cierre']))) ?>"></button><?php endforeach; ?>
          <?php if (count($lista) > 4): ?><span class="radar-mas" title="<?= e(implode(' · ', array_map(static fn ($c) => tituloLegible($c['nombre']), array_slice($lista, 4)))) ?>">+<?= count($lista) - 4 ?></span><?php endif; ?>
        </span>
      </div>
    <?php endforeach; ?>
  </div>
  <?php if ($proxima): ?>
    <p class="radar-proxima"><strong>Próximo cierre:</strong> <button type="button" class="btn-enlace" data-abrir="<?= e($proxima['codigo']) ?>"><?= e(mb_strimwidth(tituloLegible($proxima['nombre']), 0, 80, '…')) ?></button> · <?= e(mb_strtolower(textoCierre($proxima['cierre']))) ?></p>
  <?php elseif (!array_filter($t['radar'])): ?>
    <p class="radar-proxima">Sin cierres en las próximas dos semanas.</p>
  <?php endif; ?>
</section>

<dialog class="cajon" id="cajon" aria-labelledby="cajon-titulo">
  <div class="cajon-cab">
    <span class="cajon-codigo" data-c="codigo"></span>
    <span class="pill" data-c="estado"></span>
    <button type="button" class="btn-icono" data-cerrar aria-label="Cerrar"><?= icono('no', 18) ?></button>
  </div>
  <div class="cajon-cuerpo">
    <h2 id="cajon-titulo" data-c="nombre"></h2>
    <p class="cajon-meta" data-c="meta"></p>
    <dl class="cajon-datos">
      <div><dt>Cierre</dt><dd data-c="cierre"></dd></div>
      <div><dt>Monto</dt><dd data-c="monto"></dd></div>
      <div><dt>Afinidad</dt><dd data-c="score"></dd></div>
    </dl>
    <section>
      <h3>Etapa</h3>
      <div class="selector-etapa" role="radiogroup" aria-label="Etapa">
        <?php foreach (ETAPAS_TABLERO as $etapa): ?><button type="button" role="radio" aria-checked="false" data-etapa="<?= e($etapa) ?>"><?= e($etapa === 'preparando' ? 'Preparando' : SEGUIMIENTO[$etapa]) ?></button><?php endforeach; ?>
      </div>
      <p class="cajon-actividad" data-c="actividad"></p>
    </section>
    <section>
      <h3><label for="cajon-responsable">Responsable</label></h3>
      <select id="cajon-responsable" class="control">
        <option value="">Sin responsable</option>
        <?php foreach ($usuarios as $id => $nombre): ?><option value="<?= (int) $id ?>"><?= e($nombre) ?></option><?php endforeach; ?>
      </select>
    </section>
    <section>
      <h3>Preparación de la oferta <span class="cajon-progreso" data-c="progreso"></span></h3>
      <div class="barra-avance"><div data-c="barra"></div></div>
      <ul class="pasos-oferta">
        <?php foreach (PASOS_PREPARACION as $clave => $rotulo): ?><li><label><input type="checkbox" value="<?= e($clave) ?>"><span><?= e($rotulo) ?></span></label></li><?php endforeach; ?>
      </ul>
    </section>
    <section>
      <h3><label for="cajon-nota">Nota del equipo</label></h3>
      <textarea id="cajon-nota" rows="4" placeholder="Responsable de cada documento, dudas para el foro, precio objetivo…"></textarea>
      <div class="acciones"><span class="cajon-guardado" data-c="nota-estado" aria-live="polite"></span><button type="button" class="btn chico" data-guardar-nota>Guardar nota</button></div>
    </section>
  </div>
  <div class="cajon-pie">
    <a class="btn chico primario" data-c="oferta" href="#"><?= icono('nota', 15) ?>Carpeta de oferta</a>
    <a class="btn chico" data-c="ficha" href="#">Ficha<?= icono('flecha', 15) ?></a>
    <a class="btn chico texto" data-c="link" href="#" target="_blank" rel="noopener">Mercado Público<?= icono('externo', 15) ?></a>
    <button type="button" class="btn chico texto quitar" data-dejar>Dejar de seguir</button>
  </div>
</dialog>

<script type="application/json" id="datos-seguimiento"><?= json_encode([
    'tarjetas' => $datos,
    'etapas' => SEGUIMIENTO,
    'pasos' => count(PASOS_PREPARACION),
    'usuarios' => array_map(static fn (string $n): array => ['nombre' => $n, 'iniciales' => inicialesNombre($n)], $usuarios),
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
</div>
<?php shellFin(['panel.js', 'pipeline.js', 'seguimiento.js']);
