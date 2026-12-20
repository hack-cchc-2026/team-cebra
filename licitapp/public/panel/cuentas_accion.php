<?php
/**
 * Acciones de cuentas, tareas y expedientes (formularios POST que vuelven a la página de origen con un mensaje; con
 * "Accept: application/json" responden {ok, cuenta|error} sin redirigir, para el tablero de cuentas):
 * guardar_cuenta · archivar_cuenta · crear_tarea · actualizar_tarea · crear_sugeridas ·
 * crear_senal · convertir_senal · estado_senal · expediente: guardar_contacto · desactivar_contacto · crear_registro ·
 * editar_registro · anular_registro · subir_documento · retirar_documento.
 * La empresa sale de la sesión; códigos e ids se validan contra ella en config/cuentas.php.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require __DIR__ . '/../../config/senales.php';
require __DIR__ . '/../../config/http.php';
require_once __DIR__ . '/../../config/tareas.php';

soloPost();
$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$usuario = (int) $u['id'];
$texto = static fn (string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
/** Solo esos campos del formulario, como texto (lo que no es texto queda vacío). */
$campos = static fn (array $claves): array => array_map(static fn ($v): string => is_string($v) ? $v : '', array_intersect_key($_POST, array_flip($claves)));
// Vuelve a una página del panel (nombre de archivo y consulta); cualquier otra cosa va a la lista.
$volver = preg_match('/^[a-z_]+\.php(\?[^\s#]*)?$/', $texto('volver')) ? $texto('volver') : 'cuentas_objetivo.php';
$codigo = mb_substr(trim($texto('codigo')), 0, 20);
/** Si fue la primera interacción, la cuenta pasó sola a "Primer contacto": se avisa junto al mensaje. */
$avisoContacto = static fn (array $j): string => !empty($j['paso_a_contacto']) ? ' Como fue el primer contacto, la cuenta pasó a la etapa «Primer contacto».' : '';
$json = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
$autor = autorPanel($u);
/** Cuenta objetivo activa del código del formulario. */
$cuentaDelForm = static fn (): array => ($c = cuentaPorOrganismo($cuenta, $codigo)) && $c['activa'] ? $c : throw new InvalidArgumentException('Ese comprador no es una cuenta objetivo.');

try {
    switch ($texto('accion')) {
        case 'guardar_cuenta':
            $era = cuentaPorOrganismo($cuenta, $codigo);
            // Cambiar la etapa (tablero, lista o plan) no reactiva una cuenta que otra persona quitó mientras tanto.
            if (isset($_POST['etapa']) && ($era === null || !$era['activa'])) {
                throw new InvalidArgumentException('Esta cuenta ya no está entre tus cuentas objetivo. Recarga la página para ver la lista al día.');
            }
            $c = guardarCuenta($cuenta, $codigo, $campos(['nivel', 'etapa', 'responsable_id', 'objetivo', 'meta_monto']), $usuario);
            if ($json) {
                responderJson(200, ['ok' => true, 'cuenta' => ['codigo' => $c['organismo_codigo'], 'etapa' => $c['etapa'], 'nivel' => $c['nivel']]]);
            }
            if ($era === null || !$era['activa']) {
                $senales = sincronizarSenales($cuenta, $codigo);
                flash('ok', 'Ahora ' . nombrePropio($c['organismo_nombre']) . ' es una cuenta objetivo.'
                    . ($senales ? ' Sus contratos por vencer quedaron como ' . ($senales === 1 ? '1 señal' : "$senales señales") . ' en su plan.' : ''));
                if (!empty($_POST['ir_al_plan'])) {
                    $volver = 'plan_cuenta.php?codigo=' . rawurlencode($codigo);
                }
            } else {
                flash('ok', 'Cuenta actualizada.');
            }
            break;
        case 'archivar_cuenta':
            if (!archivarCuenta($cuenta, $codigo, $usuario)) {
                throw new InvalidArgumentException('Ese comprador no está entre tus cuentas objetivo.');
            }
            flash('ok', 'La quitaste de tus cuentas objetivo. Su plan y su historia se conservan si la vuelves a agregar.');
            $volver = 'cuentas_objetivo.php';
            break;
        case 'crear_tarea':
            // De una cuenta (codigo), de una licitación (licitacion) o general.
            $t = crearTarea($cuenta, $campos(['codigo', 'licitacion', 'titulo', 'detalle', 'fecha', 'responsable_id', 'contacto', 'hecha', 'resultado']), $autor);
            flash('ok', ($t['estado'] === 'hecha' ? 'Tarea registrada como hecha.' : 'Tarea agregada: «' . $t['titulo'] . '».') . $avisoContacto($t));
            break;
        case 'actualizar_tarea':
            $cambios = $campos(['estado', 'resultado', 'fecha', 'responsable_id', 'titulo', 'detalle']);
            $t = actualizarTarea($cuenta, (int) $texto('tarea_id'), $cambios, $autor);
            flash('ok', match ($cambios['estado'] ?? null) {
                'hecha' => 'Tarea hecha.',
                'cancelada' => 'Tarea cancelada.',
                'pendiente' => 'Tarea reabierta.',
                default => 'Tarea actualizada.',
            } . $avisoContacto($t));
            break;
        case 'crear_sugeridas':
            $plan = planCuenta($cuenta, $codigo) ?? throw new InvalidArgumentException('Ese comprador no es una cuenta objetivo.');
            // Solo las marcadas, por su clave estable (si nada viene marcado, no se agrega nada).
            $elegidas = array_filter((array) ($_POST['sugerencia'] ?? []), 'is_string');
            if (!$elegidas) {
                throw new InvalidArgumentException('Marca al menos una tarea sugerida.');
            }
            $n = 0;
            foreach ($plan['sugeridas'] as $sugerida) {
                if (in_array(claveSugerida($sugerida), $elegidas, true)) {
                    crearTarea($cuenta, ['cuenta_id' => $plan['cuenta']['id'], 'responsable_id' => $plan['cuenta']['responsable_id']] + $sugerida, $autor);
                    $n++;
                }
            }
            flash('ok', $n === 1 ? 'Se agregó 1 tarea.' : "Se agregaron $n tareas.");
            break;
        case 'crear_senal':
            $s = crearSenal($cuenta, $campos(['contrato', 'organismo', 'titulo', 'fecha_estimada', 'monto', 'responsable_id', 'nota']), $usuario);
            flash('ok', 'Señal guardada en el plan de la cuenta: «' . $s['titulo'] . '». Te mostraremos la licitación cuando el organismo la publique.');
            break;
        case 'convertir_senal':
            $s = convertirSenal($cuenta, (int) $texto('senal_id'), $texto('licitacion'), $usuario);
            flash('ok', 'La señal se convirtió en oportunidad: la licitación quedó en Interesa.');
            break;
        case 'estado_senal':
            $s = cambiarEstadoSenal($cuenta, (int) $texto('senal_id'), $texto('estado'), $usuario);
            flash('ok', $s['estado'] === 'descartada' ? 'Señal descartada.' : 'Señal reabierta.');
            break;
        case 'guardar_contacto':
            $c = $cuentaDelForm();
            $contactoId = (int) $texto('contacto_id') ?: null;
            $k = guardarContacto($cuenta, $c['id'], $campos(['nombre', 'cargo', 'unidad', 'rol', 'email', 'telefono', 'nota']), $autor, $contactoId);
            flash('ok', $contactoId ? 'Contacto actualizado.' : 'Contacto agregado: ' . $k['nombre'] . '.');
            break;
        case 'desactivar_contacto':
            desactivarContacto($cuenta, (int) $texto('contacto_id'), $autor);
            flash('ok', 'Contacto desactivado: sigue en los registros donde aparece.');
            break;
        case 'crear_registro':
            $c = $cuentaDelForm();
            $r = crearRegistro($cuenta, $c['id'], $campos(['tipo', 'titulo', 'cuerpo', 'ocurrido_at', 'es_lobby', 'referencia_lobby', 'licitacion'])
                + ['asistentes' => array_merge(array_filter((array) ($_POST['asistentes'] ?? []), 'is_string'),
                    array_filter(array_map('trim', explode(',', $texto('otros_asistentes')))))], $autor);
            flash('ok', TIPOS_REGISTRO[$r['tipo']]['nombre'] . ' registrada en el expediente.' . $avisoContacto($r));
            break;
        case 'editar_registro':
            editarRegistro($cuenta, (int) $texto('registro_id'), $campos(['titulo', 'cuerpo', 'ocurrido_at']), $autor);
            flash('ok', 'Registro actualizado: la versión anterior quedó guardada.');
            break;
        case 'anular_registro':
            anularRegistro($cuenta, (int) $texto('registro_id'), $texto('motivo'), $autor);
            flash('ok', 'Registro anulado. Sigue visible, tachado, con el motivo.');
            break;
        case 'subir_documento':
            $c = $cuentaDelForm();
            $archivo = $_FILES['archivo'] ?? null;
            if (!is_array($archivo) || ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException(match ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) {
                    UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'El archivo supera el tamaño permitido (20 MB).',
                    UPLOAD_ERR_NO_FILE => 'Elige un archivo.',
                    default => 'No se pudo subir el archivo. Vuelve a intentarlo.',
                });
            }
            $doc = guardarDocumento($cuenta, $c['id'], (string) $archivo['tmp_name'], (string) $archivo['name'], $campos(['tipo', 'nombre', 'licitacion']), $autor);
            flash('ok', 'Documento guardado en el expediente: ' . $doc['nombre'] . '.');
            break;
        case 'retirar_documento':
            anularDocumento($cuenta, (int) $texto('documento_id'), $autor);
            flash('ok', 'Documento retirado del expediente (queda en la bitácora).');
            break;
        default:
            flash('error', 'Acción desconocida.');
    }
} catch (InvalidArgumentException $e) {
    if ($json) {
        responderJson(422, ['ok' => false, 'error' => $e->getMessage()]);
    }
    flash('error', $e->getMessage());
}
redirigir('panel/' . $volver);
