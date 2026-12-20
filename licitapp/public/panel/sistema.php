<?php
/**
 * Sistema (solo el administrador de la plataforma): estado de los datos de Mercado Público, comunes a todas las
 * empresas — índice de licitaciones, Compra Ágil, cuota del ticket, cola de detalles y errores de la API — más el
 * historial de actualizaciones y "Actualizar ahora". Es lo mismo que bin/estado_sistema.php, para leer en el panel.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';

$u = requerirSuperadmin();
$d = diagnosticoSistema();
$act = estadoActualizacion();
$cuota = $d['api_oficial']['cuota_hoy'];
$n = static fn (int $x): string => number_format($x, 0, ',', '.');
$usada = $cuota['intentos'] + $cuota['reintentos'];
$rotuloEstado = ['pendiente' => 'En espera', 'en_curso' => 'En curso', 'completada' => 'Completada', 'con_errores' => 'Con errores'];
$duracion = static function (?string $inicio, ?string $fin): string {
    if (!$inicio || !$fin) {
        return '—';
    }
    $s = strtotime($fin) - strtotime($inicio);
    return $s < 60 ? "$s s" : (int) floor($s / 60) . ' min ' . ($s % 60) . ' s';
};

shellInicio('sistema', 'Sistema', $u);
?>
<div class="vista-sistema">
<header class="usuarios-cab">
  <div>
    <h1>Estado del <b>sistema</b></h1>
    <p>Los datos de Mercado Público son comunes a todas las empresas: se actualizan aquí, una vez para todas.</p>
  </div>
  <form method="post" action="actualizar.php"><?= campoCsrf() ?><input type="hidden" name="volver" value="<?= e(url('panel/sistema.php')) ?>">
    <button class="btn primario" type="submit"<?= $act['puede_pedir'] ? '' : ' disabled' ?>
      title="<?= e($act['puede_pedir'] ? 'Carga lo nuevo sin duplicar nada' : ($act['abierta'] ? 'Ya hay una actualización en marcha' : 'Podrás pedir otra en ' . (int) ceil($act['espera_segundos'] / 60) . ' min')) ?>"><?= icono('historial', 18) ?>Actualizar ahora</button>
  </form>
</header>

<p class="sistema-estado<?= $act['abierta'] ? ' en-curso' : '' ?>" data-estado-actualizacion="<?= e(url('panel/actualizar.php?estado=1')) ?>"<?= $act['abierta'] ? ' data-actualizando' : '' ?> aria-live="polite"><?= e(textoActualizacion($act)) ?></p>

<section class="sistema-metricas" aria-label="Resumen de los datos">
  <div><span>Licitaciones en el índice</span><strong><?= $n($d['indice']['licitaciones']) ?></strong><small><?= $n($d['indice']['activas']) ?> abiertas hoy</small></div>
  <div><span>Licitaciones abiertas (API)</span><strong><?= e(haceCuanto($d['indice']['ultimo_refresco_api'])) ?></strong><small>último refresco</small></div>
  <div><span>Compra Ágil</span><strong><?= $n($d['compra_agil']['total']) ?></strong><small>la más reciente, publicada <?= e(haceCuanto($d['compra_agil']['ultima_publicada'])) ?></small></div>
  <div class="<?= $cuota['detenida_motivo'] || $cuota['pausada_hasta'] ? 'alerta' : '' ?>"><span>Cuota del ticket hoy</span><strong><?= $n($usada) ?> <small>de <?= $n($cuota['tope_interno']) ?></small></strong>
    <small><?= $cuota['detenida_motivo'] ? 'Detenida: ' . e($cuota['detenida_motivo']) : ($cuota['pausada_hasta'] ? 'En pausa hasta ' . e(fechaCorta($cuota['pausada_hasta'])) : ($d['api_oficial']['ticket_configurado'] ? $n($cuota['disponibles']) . ' disponibles · ' . $n($cuota['errores']) . ' errores' : 'Falta el ticket en .env')) ?></small></div>
</section>

<div class="sistema-grilla">
  <section class="panel">
    <h2>Actualizaciones</h2>
    <p class="ayuda">Las automáticas (cron) y las pedidas aquí. Cada paso es seguro de repetir: no duplica datos.</p>
    <?php if (!$d['actualizaciones']): ?><p class="suave">Aún no hay actualizaciones registradas.</p><?php else: ?>
    <div class="tabla-env"><table class="tabla-sistema">
      <thead><tr><th>Inicio</th><th>Origen</th><th>Estado</th><th>Pasos</th><th>Duración</th></tr></thead>
      <tbody>
      <?php foreach ($d['actualizaciones'] as $a): ?>
        <tr>
          <td><?= e(fechaCorta($a['inicio_at'] ?? $a['solicitada_at'])) ?></td>
          <td><?= $a['origen'] === 'manual' ? 'Pedida' . ($a['usuario'] ? ' por ' . e($a['usuario']) : '') : 'Automática' ?></td>
          <td><span class="pill estado-<?= e($a['estado']) ?>"><?= e($rotuloEstado[$a['estado']]) ?></span></td>
          <td><span class="pasos-corrida"><?php foreach ($a['pasos'] as $p): ?><span class="paso-<?= e($p['estado']) ?>" title="<?= e($p['rotulo'] . ($p['segundos'] !== null ? ' · ' . $p['segundos'] . ' s' : '')) ?>"><?= e(explode(':', $p['rotulo'])[0]) ?></span><?php endforeach; ?></span></td>
          <td><?= e($duracion($a['inicio_at'], $a['fin_at'])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </section>

  <section class="panel">
    <h2>Descargas masivas</h2>
    <p class="ayuda"><?= e($d['descargas_masivas']['nota']) ?></p>
    <div class="tabla-env"><table class="tabla-sistema">
      <thead><tr><th>Archivo</th><th>Estado</th><th class="numero">Nuevas</th><th class="numero">Cambiadas</th><th>Terminó</th></tr></thead>
      <tbody>
      <?php foreach ($d['descargas_masivas']['cortes_recientes'] as $c): ?>
        <tr><td><?= e($c['fuente']) ?></td><td><?= e($c['estado']) ?><?= $c['error'] ? ' <small class="error-texto">' . e(mb_strimwidth($c['error'], 0, 80, '…')) . '</small>' : '' ?></td>
          <td class="numero"><?= $n((int) $c['nuevas']) ?></td><td class="numero"><?= $n((int) $c['cambiadas']) ?></td><td><?= e(haceCuanto($c['fin'])) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>

  <section class="panel">
    <h2>API oficial</h2>
    <dl class="sistema-datos">
      <div><dt>Detalles por cargar</dt><dd><?= $n((int) ($d['cola_detalles']['pendiente'] ?? 0)) ?></dd></div>
      <div><dt>Detalles cargados</dt><dd><?= $n((int) ($d['cola_detalles']['hecho'] ?? 0)) ?></dd></div>
      <div><dt>Ticket</dt><dd><?= $d['api_oficial']['ticket_configurado'] ? 'Configurado' : 'Falta en .env' ?></dd></div>
    </dl>
    <h3>Errores recientes</h3>
    <?php if (!$d['api_oficial']['errores_recientes']): ?><p class="suave">Sin errores recientes.</p><?php else: ?>
    <ul class="sistema-errores">
      <?php foreach ($d['api_oficial']['errores_recientes'] as $er): ?>
        <li><strong><?= e($er['endpoint']) ?></strong> · <?= e(haceCuanto($er['created_at'])) ?><small><?= e(mb_strimwidth((string) $er['error'], 0, 120, '…')) ?></small></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </section>

  <section class="panel">
    <h2>Carga automática</h2>
    <p class="ayuda">Los crons del servidor actualizan solos (descarga masiva 3 veces al día, API de noche, Compra Ágil cada 15 minutos).
      La línea <code>bin/actualizar.php --pedidos</code> cada 5 minutos atiende este botón si el servidor no puede lanzar procesos.
      Si no aparecen corridas automáticas en el historial, revisa los crons (<code>docs/despliegue.md</code>).</p>
    <p class="ayuda">Por terminal: <code>php bin/actualizar.php</code> (todo) o <code>--pasos=zip,api</code>; <code>php bin/estado_sistema.php</code> muestra este mismo diagnóstico.</p>
  </section>
</div>
</div>
<?php shellFin();
