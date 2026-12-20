<?php
/**
 * Conexiones para Claude (MCP) u otras integraciones: keys, qué puede hacer Claude y lo que hizo.
 * Cada persona crea su key personal: lo que Claude escriba con ella (si tiene el permiso de escritura) queda a su nombre
 * en la bitácora y se puede deshacer. El administrador crea además keys de la empresa, solo de consulta, y revoca
 * cualquiera. La key se muestra una sola vez; solo se guarda su sha256.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require __DIR__ . '/../../config/vistas_cuentas.php';
require_once __DIR__ . '/../../config/ofertas.php';

$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$esAdmin = $u['rol'] === 'admin';
$keyNueva = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verificarCsrf();
    if (($_POST['accion'] ?? '') === 'crear') {
        $personal = ($_POST['para'] ?? 'personal') !== 'empresa';
        $permisos = $_POST['permisos'] ?? [];
        if (!$personal && !$esAdmin) {
            flash('error', 'Solo un administrador puede crear conexiones de la empresa. Crea una personal.');
            redirigir('panel/conexion.php');
        }
        if (!is_array($permisos) || !$permisos || !permisosApiValidos($permisos)) {
            flash('error', 'Selecciona al menos un permiso válido para la conexión.');
            redirigir('panel/conexion.php');
        }
        if (!$personal && array_intersect($permisos, PERMISOS_API_ESCRITURA)) {
            flash('error', 'Una conexión que trabaja a nombre de alguien debe ser personal: las de la empresa son solo de consulta.');
            redirigir('panel/conexion.php');
        }
        $nombre = trim((string) ($_POST['nombre'] ?? '')) ?: 'Claude de ' . ($personal ? $u['nombre'] : $u['cuenta']);
        $keyNueva = emitirApiKey($cuenta, $nombre, $permisos, $personal ? (int) $u['id'] : null);
    } elseif (($_POST['accion'] ?? '') === 'revocar') {
        // El administrador revoca cualquiera; cada persona, las suyas.
        $stmt = getDB()->prepare('UPDATE api_keys SET revoked_at = NOW() WHERE id = ? AND account_id = ? AND revoked_at IS NULL' . ($esAdmin ? '' : ' AND usuario_id = ?'));
        $stmt->execute($esAdmin ? [(int) ($_POST['id'] ?? 0), $cuenta] : [(int) ($_POST['id'] ?? 0), $cuenta, (int) $u['id']]);
        $stmt->rowCount() ? flash('ok', 'Key revocada: deja de funcionar de inmediato.') : flash('error', 'Solo puedes revocar tus propias keys.');
        redirigir('panel/conexion.php');
    }
}

$keys = getDB()->prepare('SELECT k.id, k.nombre, k.prefijo, k.permisos, k.usuario_id, k.last_used_at, k.revoked_at, k.created_at, u.nombre AS persona
    FROM api_keys k LEFT JOIN usuarios u ON u.id = k.usuario_id AND u.account_id = k.account_id
    WHERE k.account_id = ? ORDER BY k.revoked_at IS NULL DESC, k.id DESC');
$keys->execute([$cuenta]);
$mcpUrl = env('MCP_PUBLIC_URL', 'http://localhost:3001/mcp');
$keyMostrada = $keyNueva ?? 'lk_TU_API_KEY';
// El administrador ve la actividad de todo el equipo; cada persona, la de sus conexiones.
$verDe = $esAdmin ? null : (int) $u['id'];
$cambios = cambiosDeClaude($cuenta, $verDe, 12);
$llamadas = llamadasApiRecientes($cuenta, $verDe, 12);
/** Endpoint de la API → herramienta de Claude que lo usa. */
$herramienta = ['licitaciones.php' => 'buscar_licitaciones', 'licitacion.php' => 'obtener_licitacion', 'oportunidades.php' => 'oportunidades_empresa',
    'analizar.php' => 'analizar_oportunidad', 'estado.php' => 'estado_actualizacion', 'panorama.php' => 'panorama_mercado', 'competencia.php' => 'donde_competir',
    'precios.php' => 'precios_para_ganar', 'perfil.php' => 'ver_perfil', 'simular_perfil.php' => 'simular_perfil', 'cuentas.php' => 'ver_cuentas',
    'cuenta.php' => 'ver_cuenta', 'agenda.php' => 'agenda', 'seguimiento.php' => 'ver_seguimiento', 'oferta.php' => 'ver_oferta', 'tareas.php' => 'ver_tareas',
    'registrar_nota.php' => 'registrar_nota', 'completar_oferta.php' => 'completar_oferta', 'item_oferta.php' => 'actualizar_item_oferta',
    'estado_licitacion.php' => 'cambiar_estado_licitacion', 'tarea.php' => 'guardar_tarea'];
$textoPermisos = static function (array $permisos): string {
    $consulta = array_values(array_intersect($permisos, PERMISOS_API_LECTURA));
    return match (count($consulta)) {
        0 => 'Sin permisos de consulta',
        count(PERMISOS_API_LECTURA) => 'Todas las consultas',
        default => implode(' · ', array_map(static fn (string $p): string => PERMISOS_API[$p], $consulta)),
    };
};
$dondeVer = static fn (array $a): string => match (true) {
    !empty($a['licitacion_codigo']) => 'oferta.php?codigo=' . rawurlencode($a['licitacion_codigo']) . '#bitacora',
    !empty($a['organismo_codigo']) => 'plan_cuenta.php?codigo=' . rawurlencode($a['organismo_codigo']) . '&vista=bitacora',
    default => 'tareas.php',
};

shellInicio('conexion', 'Integración con Claude', $u);
?>
<?= cabeceraConfiguracion('conexion', $u, 'Integración con <b>Claude</b>', 'Conecta tu Claude y pídele que te ayude con las ofertas: «lee estas bases y arma la carpeta de la 1234-56-LE26», «¿qué tengo pendiente esta semana?».') ?>

<?php if ($keyNueva): ?>
  <div class="aviso ok"><div><strong>Key creada.</strong> Cópiala ahora: no se volverá a mostrar.
    <div class="codigo" id="key-nueva" style="margin-top:8px"><?= e($keyNueva) ?></div>
    <button type="button" class="btn chico" data-copiar="#key-nueva" style="margin-top:8px">Copiar</button></div></div>
<?php endif; ?>

<div class="grilla2 grilla-ajustes">
  <div>
    <section class="panel">
      <h2 class="titulo-seccion"><span class="seccion-icono"><?= icono('enchufe', 19) ?></span>Claude Code</h2>
      <p class="suave" style="margin:6px 0 10px;font-size:14px">En una terminal:</p>
      <div class="codigo" id="cmd-code">claude mcp add --transport http licitapp <?= e($mcpUrl) ?> --header "Authorization: Bearer <?= e($keyMostrada) ?>"</div>
      <button type="button" class="btn chico" data-copiar="#cmd-code" style="margin-top:8px">Copiar</button>
    </section>
    <section class="panel">
      <h2 class="titulo-seccion"><span class="seccion-icono"><?= icono('panel', 19) ?></span>Claude Desktop</h2>
      <p class="suave" style="margin:6px 0 10px;font-size:14px">En <code>claude_desktop_config.json</code> (requiere Node.js en el computador):</p>
      <div class="codigo" id="cmd-desktop">{
  "mcpServers": {
    "licitapp": {
      "command": "npx",
      "args": ["-y", "mcp-remote", "<?= e($mcpUrl) ?>", "--header", "Authorization:${LICITAPP_AUTH}"],
      "env": { "LICITAPP_AUTH": "Bearer <?= e($keyMostrada) ?>" }
    }
  }
}</div>
      <button type="button" class="btn chico" data-copiar="#cmd-desktop" style="margin-top:8px">Copiar</button>
    </section>
    <section class="panel herramientas-claude">
      <h2 class="titulo-seccion"><span class="seccion-icono"><?= icono('rayo', 19) ?></span>Qué puede hacer Claude</h2>
      <h3>Buscar y analizar</h3>
      <ul class="lista-plana">
        <li><strong>oportunidades_empresa</strong> y <strong>buscar_licitaciones</strong>: tus oportunidades abiertas con su explicación, o cualquier búsqueda en el índice.</li>
        <li><strong>obtener_licitacion</strong> y <strong>analizar_oportunidad</strong>: ficha y análisis contra tu perfil, con el precio al que se suele ganar.</li>
        <li><strong>panorama_mercado</strong>, <strong>donde_competir</strong> y <strong>precios_para_ganar</strong>: tamaño y cuota de tu rubro, dónde se compite menos y a qué precio se gana.</li>
        <li><strong>ver_perfil</strong> y <strong>simular_perfil</strong>: revisa tu perfil y prueba cambios sin guardarlos; los aplicas tú en Perfil de empresa.</li>
      </ul>
      <h3>Tus ofertas, tareas y cuentas</h3>
      <ul class="lista-plana">
        <li><strong>ver_seguimiento</strong>, <strong>ver_oferta</strong> y <strong>ver_tareas</strong>: en qué está cada oferta, su carpeta (requisitos, criterios, fechas, riesgos) y lo pendiente.</li>
        <li><strong>ver_cuentas</strong> y <strong>ver_cuenta</strong>: tus cuentas objetivo, su expediente y si están en ventana de silencio.</li>
      </ul>
      <h3>Trabajar a tu nombre <span class="pill violeta">con permiso de escritura</span></h3>
      <ul class="lista-plana">
        <li><strong>completar_oferta</strong>: lee las bases que le compartes y llena la carpeta (requisitos, criterios con ponderación, fechas clave, riesgos y garantía), citando archivo y página.</li>
        <li><strong>actualizar_item_oferta</strong> y <strong>guardar_tarea</strong>: marca requisitos listos, crea, reprograma y cierra tareas; te llegan en el resumen diario y en Google Chat.</li>
        <li><strong>cambiar_estado_licitacion</strong>: mueve la oferta en Seguimiento. Para marcarla postulada, ganada o perdida te pregunta antes.</li>
        <li><strong>registrar_nota</strong>: deja reuniones, llamadas, notas y debriefs en el expediente de la cuenta (respeta la ventana de silencio).</li>
      </ul>
      <h3>Procesos listos</h3>
      <p class="suave">En Claude, búscalos en el menú de prompts de licitapp: <strong>preparar_oferta</strong>, <strong>revisar_pendientes</strong>, <strong>registrar_reunion</strong> y <strong>debrief_licitacion</strong>.</p>
      <p class="suave nota-claude">Lo que escribe Claude queda en la bitácora como «Claude (tu nombre)» y se deshace desde la carpeta de oferta o el expediente. Nunca cambia tu perfil, tus alertas ni los usuarios.</p>
    </section>
    <section class="panel">
      <h2 class="titulo-seccion"><span class="seccion-icono"><?= icono('historial', 19) ?></span>Actividad de Claude</h2>
      <p class="suave" style="margin-top:6px;font-size:13px"><?= $esAdmin ? 'De todo el equipo.' : 'De tus conexiones.' ?> Los cambios se deshacen donde ocurrieron.</p>
      <?php if (!$cambios && !$llamadas): ?>
        <p class="suave" style="margin-top:12px">Todavía no hay actividad. Cuando conectes Claude, aquí verás lo que consultó y lo que cambió.</p>
      <?php else: ?>
        <div class="actividad-claude">
          <div>
            <h3>Últimos cambios</h3>
            <?php if (!$cambios): ?><p class="suave">Claude aún no ha cambiado nada.</p><?php else: ?>
            <ul class="actividad-lista">
              <?php foreach ($cambios as $a): ?>
                <li class="<?= $a['deshecha_at'] ? 'deshecha' : '' ?>"><span class="actividad-quien es-claude"><?= e(textoAutor($a['usuario'], $a['origen'])) ?></span>
                  <a href="<?= e($dondeVer($a)) ?>"><?= e(textoActividadFila($a)) ?></a>
                  <small><?= e(fechaCorta($a['created_at'])) ?><?= $a['licitacion_codigo'] ? ' · ' . e($a['licitacion_codigo']) : '' ?><?= $a['deshecha_at'] ? ' · deshecho' : '' ?></small></li>
              <?php endforeach; ?>
            </ul>
            <?php endif; ?>
          </div>
          <div>
            <h3>Llamadas recientes</h3>
            <?php if (!$llamadas): ?><p class="suave">Sin llamadas registradas.</p><?php else: ?>
            <ul class="actividad-lista">
              <?php foreach ($llamadas as $l): ?>
                <li><span><code><?= e($herramienta[$l['endpoint']] ?? $l['endpoint']) ?></code>
                  <?= (int) $l['status'] < 300 ? '<span class="pill verde">OK</span>' : '<span class="pill ambar">' . (int) $l['status'] . '</span>' ?></span>
                  <small><?= e(fechaCorta($l['created_at'])) ?> · <?= e($l['usuario'] ?? $l['key_nombre'] ?? 'Conexión de la empresa') ?></small></li>
              <?php endforeach; ?>
            </ul>
            <?php endif; ?>
          </div>
        </div>
      <?php endif; ?>
    </section>
  </div>
  <aside>
    <section class="panel">
      <div class="panel-cab"><h2 class="titulo-seccion"><span class="seccion-icono"><?= icono('candado', 19) ?></span>API keys</h2></div>
      <form method="post" class="form" style="margin-bottom:16px"><?= campoCsrf() ?><input type="hidden" name="accion" value="crear">
        <label class="campo"><span>Nombre de la nueva key</span><input type="text" name="nombre" placeholder="p. ej. Claude de <?= e(strtok($u['nombre'], ' ')) ?>" maxlength="100"></label>
        <?php if ($esAdmin): ?>
        <fieldset class="campo"><legend>Para quién</legend>
          <label class="check"><input type="radio" name="para" value="personal" checked>Personal: Claude actúa a tu nombre</label>
          <label class="check"><input type="radio" name="para" value="empresa">De la empresa: solo consulta, sin nombre</label>
        </fieldset>
        <?php else: ?><input type="hidden" name="para" value="personal"><?php endif; ?>
        <fieldset class="campo"><legend>Qué podrá hacer esta conexión</legend>
          <?php foreach (PERMISOS_API as $permiso => $rotulo): $escribe = in_array($permiso, PERMISOS_API_ESCRITURA, true); ?>
            <label class="check"><input type="checkbox" name="permisos[]" value="<?= e($permiso) ?>"<?= $escribe ? '' : ' checked' ?>><?= e($rotulo) ?><?= $escribe ? ' <span class="pill violeta">solo personal</span>' : '' ?></label>
          <?php endforeach; ?>
          <small>Acceso solo a esta empresa. Ningún permiso cambia tu perfil, tus alertas ni los usuarios, ni consulta diagnósticos internos.</small>
        </fieldset>
        <button class="btn primario">Crear key</button></form>
      <div class="tabla-env tabla-keys" role="region" aria-label="Conexiones API" tabindex="0"><table><thead><tr><th>Key</th><th>Uso</th><th></th></tr></thead><tbody>
      <?php foreach ($keys->fetchAll() as $k): $permisosKey = leerPermisosApi($k['permisos']); ?>
        <tr><td><?= e($k['nombre']) ?><small><code><?= e($k['prefijo']) ?>…</code> · <?= $k['usuario_id'] ? 'de ' . e($k['persona'] ?? 'una persona que ya no está') : 'de la empresa' ?> · creada <?= e(fechaCorta($k['created_at'], false)) ?></small>
            <small><?= array_intersect($permisosKey, PERMISOS_API_ESCRITURA) ? '<span class="pill violeta">Trabaja a su nombre</span> ' : '' ?><?= e($textoPermisos($permisosKey)) ?></small></td>
          <td><?= $k['revoked_at'] ? '<span class="pill rojo">Revocada</span>' : ($k['last_used_at'] ? e(fechaCorta($k['last_used_at'])) : '<span class="suave">Sin uso</span>') ?></td>
          <td><?php if (!$k['revoked_at'] && ($esAdmin || (int) $k['usuario_id'] === (int) $u['id'])): ?><form method="post"><?= campoCsrf() ?><input type="hidden" name="accion" value="revocar"><input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
            <button class="btn chico peligro" onclick="return confirm('¿Revocar esta key? Las conexiones que la usen dejarán de funcionar.')">Revocar</button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    </section>
  </aside>
</div>
<?php shellFin();
