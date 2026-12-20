<?php
/**
 * Empresas de la plataforma (solo superadministrador): todas las cuentas con estado, plan, usuarios, último acceso,
 * perfil y actividad. Crear una empresa con su primer usuario (ventana), aprobar las que se registraron solas,
 * suspender o reactivar y cambiar el plan. Cada empresa tiene su ficha (empresa.php) con usuarios y API keys.
 * Las acciones redirigen; la contraseña inicial se muestra una vez (como en Usuarios).
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';

$u = requerirSuperadmin();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verificarCsrf();
    $accion = (string) ($_POST['accion'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    try {
        if ($accion === 'crear') {
            $r = crearEmpresa((string) ($_POST['empresa'] ?? ''), (string) ($_POST['plan'] ?? 'piloto'), (string) ($_POST['nombre'] ?? ''), (string) ($_POST['email'] ?? ''));
            $_SESSION['clave_unica'] = ['titulo' => 'Empresa creada', 'email' => $r['usuario']['email'], 'clave' => $r['usuario']['clave'],
                'texto' => 'Es el administrador de «' . trim((string) $_POST['empresa']) . '». Entrégale esta contraseña por un canal seguro; no se vuelve a mostrar.'];
        } elseif (in_array($accion, ['aprobar', 'suspender', 'reactivar'], true)) {
            cambiarEstadoEmpresa($id, $accion === 'suspender' ? 'suspendida' : 'activa', $u);
            flash('ok', match ($accion) {
                'aprobar' => 'Empresa aprobada: ya puede entrar al panel.',
                'suspender' => 'Empresa suspendida: sus usuarios y API keys pierden el acceso de inmediato. Sus datos se conservan.',
                default => 'Empresa reactivada.',
            });
        } elseif ($accion === 'plan') {
            cambiarPlanEmpresa($id, (string) ($_POST['plan'] ?? ''), (string) ($_POST['nota'] ?? ''));
            flash('ok', 'Plan actualizado.');
        }
    } catch (InvalidArgumentException $e) {
        if ($accion === 'crear') {
            $_SESSION['nueva_empresa'] = ['error' => $e->getMessage()] + array_map(static fn ($v): string => mb_substr((string) $v, 0, 190),
                array_intersect_key($_POST, array_flip(['empresa', 'plan', 'nombre', 'email'])));
        } else {
            flash('error', $e->getMessage());
        }
    }
    redirigir('panel/empresas.php' . (isset($_POST['volver_q']) ? '?' . http_build_query(['q' => $_POST['volver_q'], 'estado' => $_POST['volver_estado'] ?? '']) : ''));
}

$claveUnica = $_SESSION['clave_unica'] ?? null;
$reintento = $_SESSION['nueva_empresa'] ?? null;
unset($_SESSION['clave_unica'], $_SESSION['nueva_empresa']);

$f = ['q' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80), 'estado' => isset(ESTADOS_EMPRESA[$_GET['estado'] ?? '']) ? $_GET['estado'] : ''];
$empresas = listarEmpresas($f);
$r = resumenEmpresas();
$n = static fn (int $x): string => number_format($x, 0, ',', '.');

/** Botón de acción sobre una empresa (menú ⋮), conservando los filtros al volver. */
function accionEmpresa(int $id, string $accion, string $rotulo, array $f, ?string $confirmar = null, string $clase = ''): string
{
    return '<form method="post"' . ($confirmar ? ' data-confirmar="' . e($confirmar) . '"' : '') . '>' . campoCsrf()
        . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="accion" value="' . e($accion) . '">'
        . '<input type="hidden" name="volver_q" value="' . e($f['q']) . '"><input type="hidden" name="volver_estado" value="' . e($f['estado']) . '">'
        . '<button type="submit" class="' . e($clase) . '">' . e($rotulo) . '</button></form>';
}

shellInicio('empresas', 'Empresas', $u);
?>
<div class="vista-usuarios vista-empresas">
<header class="usuarios-cab">
  <div>
    <h1>Empresas de la <b>plataforma</b></h1>
    <p>Todas las cuentas: quién está activo, quién espera aprobación y cómo las usan. Registro público: <strong><?= ajustePlataforma('registro_abierto') === '1' ? 'abierto' . (ajustePlataforma('registro_aprobacion') === '1' ? ', con aprobación' : ', sin aprobación') : 'cerrado' ?></strong> · <a href="ajustes_plataforma.php">cambiar</a>.</p>
  </div>
  <button type="button" class="btn primario" data-abrir-modal="#modal-nueva-empresa"><?= icono('mas', 18) ?>Nueva empresa</button>
</header>

<section class="sistema-metricas" aria-label="Resumen de empresas">
  <div><span>Empresas activas</span><strong><?= $n($r['activa']) ?></strong><small><?= $n($r['usuarios']) ?> usuarios con acceso</small></div>
  <a class="<?= $r['pendiente'] ? 'alerta' : '' ?>" href="?estado=pendiente"><span>Pendientes de aprobación</span><strong><?= $n($r['pendiente']) ?></strong><small><?= $n($r['registradas_30d']) ?> registradas en 30 días</small></a>
  <div><span>Usaron el panel esta semana</span><strong><?= $n($r['activas_7d']) ?></strong><small>empresas con algún acceso en 7 días</small></div>
  <a href="?estado=suspendida"><span>Suspendidas</span><strong><?= $n($r['suspendida']) ?></strong><small>sin acceso; datos conservados</small></a>
</section>

<form class="tablero-barra empresas-filtros" method="get" data-autoenvio role="search" aria-label="Filtrar empresas">
  <label class="buscador"><?= icono('lupa', 16) ?><span class="sr">Buscar empresa</span><input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Buscar por empresa o correo"></label>
  <select name="estado" aria-label="Estado"><option value="">Todos los estados</option>
    <?php foreach (ESTADOS_EMPRESA as $k => $rotulo): ?><option value="<?= e($k) ?>"<?= $k === $f['estado'] ? ' selected' : '' ?>><?= e($rotulo) ?></option><?php endforeach; ?></select>
  <noscript><button class="btn chico" type="submit">Aplicar</button></noscript>
  <p class="pipeline-total"><?= $n(count($empresas)) ?> de <?= $n($r['total']) ?> empresas<?= $f['q'] !== '' || $f['estado'] ? ' · <a href="empresas.php">Limpiar</a>' : '' ?></p>
</form>

<section class="usuarios-lista" aria-label="Empresas">
  <table class="tabla-usuarios tabla-empresas">
    <thead><tr><th>Empresa</th><th>Estado</th><th>Plan</th><th>Equipo</th><th>Uso</th><th>Último acceso</th><th><span class="sr">Acciones</span></th></tr></thead>
    <tbody>
    <?php if (!$empresas): ?><tr><td colspan="7" class="suave">Ninguna empresa con estos filtros.</td></tr><?php endif; ?>
    <?php foreach ($empresas as $a): $propia = (int) $a['id'] === (int) $u['account_id']; ?>
      <tr<?= $a['estado'] === 'suspendida' ? ' class="inactivo"' : '' ?>>
        <th scope="row"><span class="usuario-identidad"><span class="avatar"><?= e(inicialesNombre($a['nombre'])) ?></span>
          <span><strong><a href="empresa.php?id=<?= (int) $a['id'] ?>"><?= e($a['nombre']) ?></a><?= $propia ? ' <span class="pill tu">Tu empresa</span>' : '' ?></strong>
            <small><?= e($a['admins'] ?: 'Sin administrador activo') ?></small></span></span></th>
        <td><span class="pill estado-empresa-<?= e($a['estado']) ?>"><?= e(ESTADOS_EMPRESA[$a['estado']]) ?></span>
          <small class="tenue"><?= $a['origen'] === 'registro' ? 'Se registró ' : 'Creada ' ?><?= e(haceCuanto($a['created_at'])) ?></small></td>
        <td><?= e(PLANES[$a['plan']] ?? $a['plan']) ?><?= $a['nota'] ? '<small class="tenue" title="' . e($a['nota']) . '">' . e(mb_strimwidth($a['nota'], 0, 40, '…')) . '</small>' : '' ?></td>
        <td><?= $n((int) $a['usuarios']) ?> usuario<?= (int) $a['usuarios'] === 1 ? '' : 's' ?><small class="tenue"><?= (int) $a['api_keys'] ? $n((int) $a['api_keys']) . ' API key' . ((int) $a['api_keys'] === 1 ? '' : 's') : 'Sin API keys' ?></small></td>
        <td><?php if (!(int) $a['con_perfil']): ?><span class="pill estado-empresa-pendiente">Sin perfil</span>
          <?php else: ?><?= $n((int) $a['seguimiento']) ?> en seguimiento<small class="tenue"><?= $n((int) $a['cuentas_objetivo']) ?> cuentas objetivo</small><?php endif; ?></td>
        <td class="ultimo-acceso"><?= e($a['ultimo_acceso'] ? haceCuanto($a['ultimo_acceso']) : 'Nunca') ?></td>
        <td class="col-acciones">
          <details class="menu-acciones-usuario">
            <summary aria-label="Acciones para <?= e($a['nombre']) ?>" title="Acciones"><?= icono('opciones', 18) ?></summary>
            <div class="menu-acciones-lista">
              <a class="menu-accion-enlace" href="empresa.php?id=<?= (int) $a['id'] ?>">Ver ficha y usuarios</a>
              <?php if ($a['estado'] === 'pendiente'): ?>
                <?= accionEmpresa((int) $a['id'], 'aprobar', 'Aprobar', $f) ?>
                <?= accionEmpresa((int) $a['id'], 'suspender', 'Rechazar (suspender)', $f, '¿Rechazar a ' . $a['nombre'] . '? Queda suspendida y no podrá entrar.', 'peligro') ?>
              <?php elseif ($a['estado'] === 'suspendida'): ?>
                <?= accionEmpresa((int) $a['id'], 'reactivar', 'Reactivar', $f) ?>
              <?php elseif (!$propia): ?>
                <?= accionEmpresa((int) $a['id'], 'suspender', 'Suspender', $f, '¿Suspender a ' . $a['nombre'] . '? Sus usuarios y API keys pierden el acceso de inmediato; sus datos se conservan.', 'peligro') ?>
              <?php endif; ?>
            </div>
          </details>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<dialog class="modal" id="modal-nueva-empresa" aria-labelledby="nueva-empresa-titulo"<?= $reintento ? ' data-abrir-al-cargar' : '' ?>>
  <form method="post" class="form modal-form"><?= campoCsrf() ?><input type="hidden" name="accion" value="crear">
    <header class="modal-cab">
      <h2 id="nueva-empresa-titulo">Nueva empresa</h2>
      <button type="button" class="btn-icono" data-cerrar-modal aria-label="Cerrar"><?= icono('no', 18) ?></button>
    </header>
    <p class="modal-ayuda">Se crea activa, con su primer usuario como administrador. Verás su contraseña inicial una sola vez.</p>
    <?php if ($reintento): ?><div class="aviso error" role="alert"><div><?= e($reintento['error']) ?></div></div><?php endif; ?>
    <label class="campo"><span>Empresa</span><input type="text" name="empresa" required maxlength="190" autocomplete="off" value="<?= e($reintento['empresa'] ?? '') ?>"></label>
    <label class="campo"><span>Plan</span><select name="plan">
      <?php foreach (PLANES as $k => $rotulo): ?><option value="<?= e($k) ?>"<?= ($reintento['plan'] ?? 'piloto') === $k ? ' selected' : '' ?>><?= e($rotulo) ?></option><?php endforeach; ?></select></label>
    <div class="modal-separador"><strong>Primer usuario (administrador)</strong></div>
    <label class="campo"><span>Nombre</span><input type="text" name="nombre" required maxlength="120" autocomplete="off" value="<?= e($reintento['nombre'] ?? '') ?>"></label>
    <label class="campo"><span>Correo</span><input type="email" name="email" required maxlength="190" autocomplete="off" value="<?= e($reintento['email'] ?? '') ?>"></label>
    <footer class="modal-pie">
      <button type="button" class="btn texto" data-cerrar-modal>Cancelar</button>
      <button type="submit" class="btn primario">Crear empresa</button>
    </footer>
  </form>
</dialog>

<?= modalClaveUnica($claveUnica) ?>
</div>
<?php shellFin();
