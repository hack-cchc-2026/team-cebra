<?php
/**
 * Historial de resultados (ganadas y no ganadas) sin límite: filtros por resultado, año y texto,
 * paginación y descarga en CSV. El tablero de seguimiento solo muestra los más recientes.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require __DIR__ . '/../../config/seguimiento.php';
require_once __DIR__ . '/../../config/vistas_mercado.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$anios = aniosResultados($cuenta);
$texto = static fn (string $k): string => is_string($_GET[$k] ?? null) ? mb_substr(trim($_GET[$k]), 0, 80) : '';
$f = [
    'resultado' => in_array($texto('resultado'), ETAPAS_RESULTADO, true) ? $texto('resultado') : '',
    'anio' => in_array((int) $texto('anio'), $anios, true) ? (int) $texto('anio') : null,
    'q' => $texto('q'),
];
$pagina = max(1, (int) $texto('p'));
$porPagina = 25;

if ($texto('formato') === 'csv') {
    $datos = historialResultados($cuenta, $f, 10000, 0);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="resultados-licitaciones-' . date('Y-m-d') . '.csv"');
    $salida = fopen('php://output', 'w');
    fwrite($salida, "\xEF\xBB\xBF"); // BOM: Excel reconoce los acentos
    fputcsv($salida, ['Código', 'Licitación', 'Organismo', 'Región', 'Resultado', 'Monto estimado (CLP)', 'Fecha del resultado', 'Responsable', 'Enlace'], ';');
    foreach ($datos['filas'] as $r) {
        fputcsv($salida, array_map('celdaCsv', [$r['codigo_externo'], $r['nombre'], $r['organismo_nombre'], $r['region'],
            $r['seguimiento'] === 'ganada' ? 'Ganada' : 'No ganada', $r['monto'] !== null ? (string) round($r['monto']) : '',
            substr((string) $r['fecha_resultado'], 0, 10), $r['responsable'], $r['link']]), ';');
    }
    exit;
}

$totales = totalesResultados($cuenta, $f['anio']);
$resueltas = $totales['ganada']['n'] + $totales['perdida']['n'];
$filtrosSinResultado = $f;
$filtrosSinResultado['resultado'] = '';
$conteos = ['' => historialResultados($cuenta, $filtrosSinResultado, 1, 0)['total']];
foreach (ETAPAS_RESULTADO as $etapa) {
    $conteos[$etapa] = historialResultados($cuenta, ['resultado' => $etapa] + $f, 1, 0)['total'];
}
$total = $conteos[$f['resultado']];
$paginas = max(1, (int) ceil($total / $porPagina));
$pagina = min($pagina, $paginas);
$filas = historialResultados($cuenta, $f, $porPagina, ($pagina - 1) * $porPagina)['filas'];
$n = static fn (int $x): string => number_format($x, 0, ',', '.');

function urlResultados(array $f, array $cambios = []): string
{
    $p = array_merge(['resultado' => $f['resultado'], 'anio' => $f['anio'], 'q' => $f['q']], $cambios);
    if ((int) ($p['p'] ?? 0) <= 1) {
        unset($p['p']);
    }
    return '?' . http_build_query(array_filter($p, static fn ($v): bool => $v !== '' && $v !== null));
}

$pestanas = ['' => 'Todas', 'ganada' => 'Ganadas', 'perdida' => 'No ganadas'];
$periodo = $f['anio'] ? "en {$f['anio']}" : 'en total';

shellInicio('seguimiento', 'Resultados', $u);
?>
<a class="volver" href="seguimiento.php"><?= icono('atras', 16) ?>Volver al tablero</a>
<div class="cabecera">
  <div>
    <span class="eyebrow">HISTORIAL DE ADJUDICACIONES</span>
    <h1>Resultados<span class="titulo-punto">.</span></h1>
    <p>Todas las licitaciones que tu equipo postuló y ya tienen resultado. El tablero muestra solo las <?= LIMITE_RESULTADOS ?> más recientes de cada tipo.</p>
  </div>
  <div class="acciones">
    <a class="btn" href="<?= e(urlResultados($f, ['formato' => 'csv'])) ?>" download><?= icono('descargar', 18) ?>Descargar CSV</a>
  </div>
</div>

<section class="kpis indicadores-seg" aria-label="Resumen de resultados">
  <div class="kpi kpi-destacado"><span class="kpi-ico verde"><?= icono('trofeo', 21) ?></span>
    <span class="kpi-txt"><small>Ganadas</small><strong><?= $n($totales['ganada']['n']) ?></strong><span><?= e($periodo) ?></span></span></div>
  <div class="kpi"><span class="kpi-ico ambar"><?= icono('no', 21) ?></span>
    <span class="kpi-txt"><small>No ganadas</small><strong><?= $n($totales['perdida']['n']) ?></strong><span><?= e($periodo) ?></span></span></div>
  <div class="kpi"><span class="kpi-ico violeta"><?= icono('tablero', 21) ?></span>
    <span class="kpi-txt"><small>Tasa de adjudicación</small><strong><?= $resueltas ? round(100 * $totales['ganada']['n'] / $resueltas) . '%' : '—' ?></strong><span><?= $resueltas ? $n($totales['ganada']['n']) . ' de ' . $n($resueltas) . ' resueltas' : 'Aún sin resultados' ?></span></span></div>
  <div class="kpi"><span class="kpi-ico agua"><?= icono('objetivo', 21) ?></span>
    <span class="kpi-txt"><small>Monto ganado</small><strong><?= e($totales['ganada']['valor'] ? montoCorto($totales['ganada']['valor']) : '$0') ?></strong><span>Según el monto estimado publicado</span></span></div>
</section>

<section class="resultados" aria-labelledby="historial-titulo">
<h2 id="historial-titulo" class="sr">Historial</h2>
<div class="lista-cab lista-filtros">
  <nav class="pestanas" aria-label="Resultado">
    <?php foreach ($pestanas as $clave => $rotulo): ?>
      <a href="<?= e(urlResultados($f, ['resultado' => $clave])) ?>"<?= $clave === $f['resultado'] ? ' class="activa" aria-current="true"' : '' ?>><?= e($rotulo) ?> <span><?= $n($conteos[$clave]) ?></span></a>
    <?php endforeach; ?>
  </nav>
  <form class="herramientas" method="get" data-autoenvio>
    <?php if ($f['resultado']): ?><input type="hidden" name="resultado" value="<?= e($f['resultado']) ?>"><?php endif; ?>
    <label class="buscador"><?= icono('lupa', 16) ?><span class="sr">Buscar</span><input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Nombre, organismo o código"></label>
    <select name="anio" aria-label="Año">
      <option value="">Todos los años</option>
      <?php foreach ($anios as $anio): ?><option value="<?= $anio ?>"<?= $anio === $f['anio'] ? ' selected' : '' ?>><?= $anio ?></option><?php endforeach; ?>
    </select>
    <button class="btn primario" type="submit">Buscar</button>
  </form>
</div>

<?php if (!$filas): ?>
  <div class="vacio">
    <span class="vacio-icono"><?= icono('trofeo', 28) ?></span>
    <h2><?= $conteos[''] || $f['q'] || $f['anio'] ? 'No hay resultados con estos filtros' : 'Aún no hay resultados' ?></h2>
    <p><?= $conteos[''] || $f['q'] || $f['anio'] ? 'Prueba con otro año u otras palabras.' : 'Cuando una licitación postulada se adjudique, márcala como ganada o no ganada en el tablero.' ?></p>
    <a class="btn" href="<?= $f['q'] || $f['anio'] || $f['resultado'] ? '?' : 'seguimiento.php' ?>"><?= $f['q'] || $f['anio'] || $f['resultado'] ? 'Quitar filtros' : 'Ir al tablero' ?><?= icono('flecha', 16) ?></a>
  </div>
<?php else: ?>
  <div class="resultados-info"><span><?= $n(($pagina - 1) * $porPagina + 1) ?>–<?= $n(min($pagina * $porPagina, $total)) ?> de <?= $n($total) ?> · lo más reciente primero</span></div>
  <div class="tabla-env"><table class="tabla-resultados">
    <thead><tr><th>Licitación</th><th>Resultado</th><th>Monto</th><th>Fecha</th><th>Responsable</th></tr></thead>
    <tbody>
    <?php foreach ($filas as $r): ?>
      <tr>
        <td><a class="enlace-fila" href="licitacion.php?codigo=<?= e(rawurlencode($r['codigo_externo'])) ?>"><?= e(tituloLegible($r['nombre'])) ?></a>
          <small><?= e(implode(' · ', array_filter([nombrePropio($r['organismo_nombre'] ?? ''), $r['codigo_externo']]))) ?></small></td>
        <td><?= $r['seguimiento'] === 'ganada' ? '<span class="pill verde">' . icono('trofeo', 13) . 'Ganada</span>' : '<span class="pill">' . icono('no', 13) . 'No ganada</span>' ?></td>
        <td class="numero"><?= e($r['monto'] ? montoCorto($r['monto']) : '—') ?></td>
        <td><?= e(fechaCorta($r['fecha_resultado'], false)) ?></td>
        <td><?= e($r['responsable'] ?? '—') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if ($paginas > 1): ?>
  <?= paginacionSimple($pagina, $paginas, static fn (int $p): string => urlResultados($f, ['p' => $p])) ?>
  <?php endif; ?>
<?php endif; ?>
</section>
<?php shellFin();
