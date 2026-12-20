<?php
/**
 * Acciones de la carpeta de oferta (formularios POST que vuelven a la carpeta con un mensaje):
 * guardar_datos · agregar_item · editar_item · estado_item · quitar_item · crear_tareas · cambiar_estado ·
 * subir_documento (valida y alimenta el checklist) · revalidar_documento · retirar_documento · deshacer. La empresa sale de la sesión; la licitación, del código.
 * En el panel quien actúa es la persona: cambiar a postulada, ganada o perdida no necesita otra confirmación.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require __DIR__ . '/../../config/http.php';
require_once __DIR__ . '/../../config/ofertas.php';
require_once __DIR__ . '/../../config/propuestas.php';
require_once __DIR__ . '/../../config/documentos_oferta.php';
require_once __DIR__ . '/../../config/presupuesto_oferta.php';

soloPost();
$u = requerirLogin();
$cuenta = (int) $u['account_id'];
$autor = autorPanel($u);
$texto = static fn (string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
$campos = static fn (array $claves): array => array_map(static fn ($v): string => is_string($v) ? $v : '', array_intersect_key($_POST, array_flip($claves)));
$codigo = mb_substr(trim($texto('codigo')), 0, 40);
$volver = ($texto('volver_a') === 'comercial' ? 'panel/propuesta_comercial.php?codigo=' : 'panel/oferta.php?codigo=') . rawurlencode($codigo)
    . (preg_match('/^#[a-z-]+$/', $texto('ancla')) ? $texto('ancla') : '');

try {
    $l = licitacionDeOferta($cuenta, $codigo);
    $item = static fn (): array => ($i = itemOfertaPorId($cuenta, (int) $texto('item_id'))) && $i['licitacion_id'] === $l['id'] ? $i
        : throw new InvalidArgumentException('El ítem no existe en esta carpeta.');
    switch ($texto('accion')) {
        case 'guardar_datos':
            guardarDatosOferta($cuenta, $l['id'], $campos(['resumen', 'recomendacion', 'recomendacion_motivo', 'monto_oferta', 'garantia_seriedad_monto', 'garantia_seriedad_vence']), $autor);
            flash('ok', 'Datos de la oferta guardados.');
            break;
        case 'agregar_item':
            $i = guardarItemOferta($cuenta, $l['id'], $campos(['clase', 'titulo', 'detalle', 'tipo', 'ponderacion', 'autoevaluacion', 'fecha', 'fuente_archivo',
                'fuente_pagina', 'fuente_cita', 'responsable_id']) + ['excluyente' => isset($_POST['excluyente']) ? '1' : ''], $autor);
            flash('ok', 'Agregado: «' . $i['titulo'] . '».');
            break;
        case 'editar_item':
            $i = $item();
            guardarItemOferta($cuenta, $l['id'], $campos(['titulo', 'detalle', 'tipo', 'ponderacion', 'autoevaluacion', 'fecha', 'fuente_archivo', 'fuente_pagina', 'fuente_cita',
                'responsable_id', 'documento_id']) + ($i['clase'] === 'requisito' ? ['excluyente' => isset($_POST['excluyente']) ? '1' : ''] : []), $autor, $i['id']);
            flash('ok', 'Ítem actualizado.');
            break;
        case 'estado_item':
            $i = $item();
            guardarItemOferta($cuenta, $l['id'], ['estado' => $texto('estado')], $autor, $i['id']);
            if ($texto('estado') === 'listo' && $i['tarea_id'] !== null && ($i['tarea_estado'] ?? '') === 'pendiente') {
                actualizarTarea($cuenta, $i['tarea_id'], ['estado' => 'hecha'], $autor);
            }
            flash('ok', '«' . $i['titulo'] . '»: ' . mb_strtolower(ESTADOS_ITEM_OFERTA[$texto('estado')] ?? $texto('estado')) . '.');
            break;
        case 'quitar_item':
            anularItemOferta($cuenta, $item()['id'], $autor);
            flash('ok', 'Ítem quitado de la carpeta. Puedes deshacerlo desde la bitácora.');
            break;
        case 'crear_tareas':
            $n = crearTareasRequisitos($cuenta, $l['id'], $autor);
            flash('ok', $n ? ($n === 1 ? 'Se creó 1 tarea' : "Se crearon $n tareas") . ' para los requisitos pendientes.' : 'Todos los requisitos pendientes ya tienen su tarea.');
            break;
        case 'cambiar_estado':
            cambiarEstadoLicitacion($cuenta, $l['id'], $texto('seguimiento'), $autor, true);
            flash('ok', 'Estado: ' . (SEGUIMIENTO[$texto('seguimiento')] ?? $texto('seguimiento')) . '.');
            break;
        case 'subir_documento':
            $archivo = $_FILES['archivo'] ?? null;
            if (!is_array($archivo) || ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException(match ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) {
                    UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'El archivo supera el tamaño permitido (20 MB).',
                    UPLOAD_ERR_NO_FILE => 'Elige un archivo.',
                    default => 'No se pudo subir el archivo. Vuelve a intentarlo.',
                });
            }
            asegurarSeguimiento($cuenta, $l['id'], $autor);
            // Paso 13 del journey: valida el archivo (seguridad + negocio) y, si acredita un requisito, alimenta el checklist.
            $r = subirDocumentoOferta($cuenta, $l, (string) $archivo['tmp_name'], (string) $archivo['name'], $campos(['tipo', 'nombre', 'item_id', 'vence', 'emitido']), $autor);
            $msg = 'Documento guardado en la carpeta: ' . $r['documento']['nombre'] . '.';
            if ($r['validacion'] !== null) {
                $primero = array_values(array_filter($r['validacion']['motivos'], static fn (array $m): bool => $m['severidad'] !== 'ok'))[0]['texto'] ?? null;
                $msg .= ' Validación: ' . mb_strtolower($r['validacion']['estado_nombre']) . ($primero ? ' — ' . $primero : '.');
            }
            if ($r['requisito_marcado']) {
                $msg .= ' El requisito «' . $r['requisito']['titulo'] . '» quedó listo (puedes deshacerlo en la bitácora).';
            }
            if (!empty($r['presupuesto'])) {
                $bq = array_values(array_filter($r['presupuesto']['hallazgos'], static fn (array $h): bool => $h['severidad'] === 'bloquea'));
                $msg .= ' Presupuesto: ' . mb_strtolower($r['presupuesto']['estado_nombre']) . ($bq ? ' — ' . $bq[0]['texto'] : '.') . ' Detalle en «Validación del presupuesto».';
            }
            if ($r['avisos']) {
                $msg .= ' Aviso: ' . implode(' ', $r['avisos']);
            }
            flash('ok', $msg);
            break;
        case 'revalidar_documento':
            $doc = documentoPorId($cuenta, (int) $texto('documento_id'));
            if ($doc === null || $doc['licitacion_id'] !== $l['id'] || $doc['anulado']) {
                throw new InvalidArgumentException('El documento no es de esta carpeta.');
            }
            if (!validacionDocumentalDisponible()) {
                throw new InvalidArgumentException('La validación documental aún no está activada (falta aplicar la migración 044).');
            }
            extraerYGuardarTexto($cuenta, $doc);
            $itemId = (int) $texto('item_id') ?: null;
            $v = validarYGuardarDocumento($cuenta, $doc['id'], $itemId, $autor);
            $extraPresu = '';
            if (esDocumentoXlsx($doc) && validarPresupuestoDocumento($cuenta, $doc)['estado'] !== 'no_legible') {
                $vpr = validarYGuardarPresupuesto($cuenta, $doc['id'], $autor);
                $extraPresu = ' Presupuesto: ' . mb_strtolower($vpr['estado_nombre']) . ($vpr['guardada'] ? ' (nuevo resultado guardado).' : ' (sin cambios).');
            }
            flash('ok', '«' . $doc['nombre'] . '»: ' . mb_strtolower($v['estado_nombre']) . ($v['guardada'] ? ' (nuevo resultado guardado).' : ' (sin cambios).') . $extraPresu);
            break;
        case 'retirar_documento':
            $doc = documentoPorId($cuenta, (int) $texto('documento_id'));
            if ($doc === null || $doc['licitacion_id'] !== $l['id']) {
                throw new InvalidArgumentException('El documento no es de esta carpeta.');
            }
            anularDocumento($cuenta, $doc['id'], $autor);
            flash('ok', 'Documento retirado de la carpeta (queda en la bitácora).');
            break;
        case 'guardar_propuesta':
            $p = guardarVersionPropuesta($cuenta, $l['id'], $texto('tipo'), $campos(['titulo', 'contenido', 'insumos']), $autor);
            flash('ok', TIPOS_PROPUESTA[$p['tipo']] . ': guardada la versión ' . $p['version_actual'] . '.');
            break;
        case 'estado_propuesta':
            $prop = propuestaPorTipo($cuenta, $l['id'], tipoPropuestaValido($texto('tipo')))
                ?? throw new InvalidArgumentException('Aún no hay esa propuesta. Guarda primero su contenido.');
            // En el panel actúa la persona: aprobar no necesita otra confirmación.
            $p = cambiarEstadoPropuesta($cuenta, $prop['id'], $texto('estado'), $autor, true);
            flash('ok', TIPOS_PROPUESTA[$p['tipo']] . ': ' . mb_strtolower(ESTADOS_PROPUESTA[$p['estado']]) . '.');
            break;
        // Incremento 8: borrador comercial y enlaces en vivo (la persona actúa: aprobar no pide otra confirmación).
        case 'generar_comercial':
            require_once __DIR__ . '/../../config/propuesta_comercial.php';
            $g = generarBorradorComercial($cuenta, $l['id'], $autor, 'manual');
            flash('ok', 'Borrador de propuesta comercial: versión ' . $g['propuesta']['version_actual'] . ' generada. Revísala antes de compartirla.');
            break;
        case 'estado_comercial':
            require_once __DIR__ . '/../../config/propuesta_fases.php';
            // Con la 052 el ciclo de estados se traduce a fases (revisión = Fase 2, aprobar = validación interna).
            $p = cambiarEstadoComercial($cuenta, $l['id'], $texto('estado'), $autor);
            flash('ok', 'Propuesta comercial: ' . mb_strtolower(ESTADOS_PROPUESTA[$p['estado']]) . '.');
            break;
        // Incremento 10: la propuesta comercial en 3 fases.
        case 'iterar_ia':
            require_once __DIR__ . '/../../config/propuesta_fases.php';
            $r = iterarPropuestaConIA($cuenta, $l['id'], $texto('instruccion'), $autor);
            flash('ok', 'Ronda ' . $r['ronda']['version'] . ' guardada: ' . $r['ronda']['nota']);
            break;
        case 'restaurar_ronda':
            require_once __DIR__ . '/../../config/propuesta_fases.php';
            $r = restaurarRondaPropuesta($cuenta, $l['id'], (int) $texto('version'), $autor);
            flash('ok', $r['ronda']['nota'] . ' Quedó como ronda ' . $r['ronda']['version'] . '.');
            break;
        case 'a_validacion':
            require_once __DIR__ . '/../../config/propuesta_fases.php';
            $dias = $texto('enlace_cliente') === '1' ? ((int) $texto('dias') ?: ENLACE_DIAS_DEFECTO) : null;
            $r = enviarAValidacion($cuenta, $l['id'], $autor, $dias);
            if (isset($r['enlace'])) {
                $_SESSION['enlace_nuevo'] = ['id' => $r['enlace']['enlace']['id'], 'url' => $r['enlace']['url'], 'validacion' => true];
            }
            flash('ok', 'La propuesta pasó a la Fase 2: maqueta de la versión ' . $r['flujo']['version_en_validacion'] . ' lista para validar' . (isset($r['enlace']) ? ' (copia el enlace de validación para el cliente).' : '.'));
            break;
        case 'enlace_validacion':
            require_once __DIR__ . '/../../config/propuesta_fases.php';
            $prop = propuestaComercialOError($cuenta, $l['id']);
            $r = crearEnlaceValidacion($cuenta, $prop, (int) ($texto('dias') ?: ENLACE_DIAS_DEFECTO), $autor);
            $_SESSION['enlace_nuevo'] = ['id' => $r['enlace']['id'], 'url' => $r['url'], 'validacion' => true];
            flash('ok', 'Enlace de validación creado para la versión ' . $r['enlace']['version'] . '. Cópialo ahora: no se vuelve a mostrar.');
            break;
        case 'validar':
            require_once __DIR__ . '/../../config/propuesta_fases.php';
            $prop = propuestaComercialOError($cuenta, $l['id']);
            $r = registrarValidacion($cuenta, $prop['id'], $texto('decision'), ['tipo' => 'interno', 'observaciones' => $texto('observaciones')], $autor);
            flash('ok', $r['validacion']['decision'] === 'aprobada' ? 'Maqueta validada (v' . $r['validacion']['version'] . '). Ya puedes producir la pieza final con el KV oficial.'
                : 'Observaciones registradas: la propuesta volvió a la Fase 1 para corregirla.');
            break;
        case 'producir_final':
            require_once __DIR__ . '/../../config/propuesta_fases.php';
            $r = producirPiezaFinal($cuenta, $l['id'], $autor);
            flash('ok', 'Pieza final lista (Fase 3, versión ' . $r['final']['version'] . ', KV oficial). Verificado: el texto es idéntico al aprobado.');
            break;
        case 'volver_fase':
            require_once __DIR__ . '/../../config/propuesta_fases.php';
            $r = volverAFase($cuenta, $l['id'], (int) $texto('hacia'), $texto('motivo'), $autor);
            flash('ok', 'La propuesta volvió a la ' . nombreFase($r['flujo']['fase']) . ' (quedó registrado). Habrá que validar de nuevo.');
            break;
        case 'crear_enlace':
            require_once __DIR__ . '/../../config/propuesta_comercial.php';
            require_once __DIR__ . '/../../config/propuesta_enlaces.php';
            $prop = propuestaComercial($cuenta, $l['id']) ?? throw new InvalidArgumentException('Aún no hay borrador comercial.');
            $ver = (int) $texto('version') ?: null;
            $r = crearEnlacePropuesta($cuenta, $prop['id'], $ver, (int) ($texto('dias') ?: ENLACE_DIAS_DEFECTO), $autor);
            // La URL con el token se muestra UNA vez (en la base solo queda su hash).
            $_SESSION['enlace_nuevo'] = ['id' => $r['enlace']['id'], 'url' => $r['url']];
            flash('ok', 'Enlace en vivo creado para la versión ' . $r['enlace']['version'] . ' (caduca ' . fechaCorta((string) $r['enlace']['expira_at']) . '). Cópialo ahora: no se vuelve a mostrar.');
            break;
        case 'revocar_enlace':
            require_once __DIR__ . '/../../config/propuesta_comercial.php';
            require_once __DIR__ . '/../../config/propuesta_enlaces.php';
            $prop = propuestaComercial($cuenta, $l['id']) ?? throw new InvalidArgumentException('Aún no hay borrador comercial.');
            $x = enlacePorId($cuenta, (int) $texto('enlace_id'));
            if ($x === null || $x['propuesta_id'] !== $prop['id']) {
                throw new InvalidArgumentException('El enlace no es de esta propuesta.');
            }
            revocarEnlacePropuesta($cuenta, $x['id'], $autor);
            flash('ok', 'Enlace …' . $x['token_pista'] . ' revocado: ya no abre la propuesta.');
            break;
        case 'deshacer':
            flash('ok', deshacerActividad($cuenta, (int) $texto('actividad_id'), $u));
            break;
        default:
            flash('error', 'Acción desconocida.');
    }
} catch (InvalidArgumentException $e) {
    flash('error', $e->getMessage());
}
redirigir($volver);
