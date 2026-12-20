<?php
/**
 * Piezas visuales del espacio ABM (cuentas objetivo y plan de cuenta). Se cargan después de vistas.php,
 * vistas_mercado.php y cuentas.php.
 */

const FACTORES_CUENTA = ['billetera' => 'Billetera', 'frecuencia' => 'Frecuencia', 'intencion' => 'Intención', 'competencia' => 'Competencia',
    'calidad' => 'Calidad del comprador', 'relacion' => 'Tu relación'];

/** Marca de cuenta objetivo junto a un comprador (el nivel ya no se muestra: es solo un dato interno del puntaje). */
function pillNivel(int $nivel): string
{
    return '<span class="pill nivel cuenta-objetivo" title="Es una de tus cuentas objetivo">Cuenta objetivo</span>';
}

/** Etapa de relación de la cuenta, con el color de su columna en el tablero. */
function pillEtapaCuenta(string $etapa): string
{
    return '<span class="pill etapa-cuenta" data-etapa-cuenta="' . e($etapa) . '" title="' . e(ETAPAS_CUENTA[$etapa]['ayuda']) . '">'
        . e(ETAPAS_CUENTA[$etapa]['nombre']) . '</span>';
}

/** Explicación de un factor del puntaje de cuenta. */
function textoFactorCuenta(string $factor, array $d): string
{
    $n = static fn (int|float $x): string => number_format($x, 0, ',', '.');
    switch ($factor) {
        case 'billetera':
            return $d['monto'] > 0 ? 'Adjudicó ' . montoCorto($d['monto']) . ' en tu rubro: más que el ' . $d['percentil'] . ' % de tus compradores.'
                : 'Sin montos adjudicados en tu rubro.';
        case 'frecuencia':
            return $n($d['licitaciones']) . ' ' . ($d['licitaciones'] === 1 ? 'licitación' : 'licitaciones') . ' de tu rubro en ' . MESES_MERCADO . ' meses.';
        case 'intencion':
            $partes = array_filter([
                $d['por_vencer'] ? $d['por_vencer'] . ' ' . ($d['por_vencer'] === 1 ? 'contrato vence' : 'contratos vencen') . ' en 12 meses' : null,
                $d['abiertas'] ? $d['abiertas'] . ' ' . ($d['abiertas'] === 1 ? 'licitación abierta' : 'licitaciones abiertas') : null,
            ]);
            return $partes ? ucfirst(implode(' y ', $partes)) . '.' : ($d['reciente'] ? 'Compró tu rubro en los últimos 6 meses.' : 'Sin señales de compra próxima.');
        case 'competencia':
            return $d['oferentes'] !== null ? number_format($d['oferentes'], 1, ',', '.') . ' oferentes por licitación en promedio.' : 'Sin datos de oferentes.';
        case 'calidad':
            return $d['desiertas_pct'] . ' % de sus licitaciones del rubro quedaron desiertas o revocadas.';
        case 'relacion':
            $r = $d['relacion'];
            if ($r === null) {
                return 'Agrega el RUT de tu empresa en el perfil para medirla.';
            }
            return $r['ofertas'] ? 'Le ofertaste ' . $n($r['ofertas']) . ' ' . ($r['ofertas'] === 1 ? 'vez' : 'veces') . ' y ganaste ' . $n($r['ganadas']) . '.'
                : 'Aún no le has ofertado.';
    }
    return '';
}

/** Desglose del puntaje de cuenta con la misma forma que el de afinidad. */
function desglosePuntajeCuenta(array $p): string
{
    $html = '<div class="factores">';
    foreach (FACTORES_CUENTA as $clave => $rotulo) {
        $d = $p['desglose'][$clave];
        $clase = $d['puntos'] >= $d['max'] * .66 ? 'lleno' : ($d['puntos'] > 0 ? 'parcial' : 'sin-puntos');
        $html .= '<div class="factor"><span class="factor-ico ' . $clase . '">' . ($clase === 'lleno' ? '✓' : ($clase === 'parcial' ? '~' : '–')) . '</span>'
            . '<div><strong style="font-weight:500">' . e($rotulo) . '</strong><p>' . e(textoFactorCuenta($clave, $d)) . '</p></div>'
            . '<span class="pts">' . $d['puntos'] . '/' . $d['max'] . '</span></div>';
    }
    return $html . '</div>';
}

/** "hoy", "mañana", "en 5 días", "hace 2 días" o la fecha. */
function textoFechaJugada(?string $fecha): string
{
    if ($fecha === null) {
        return 'Sin fecha';
    }
    $dias = (int) round((strtotime($fecha) - strtotime(date('Y-m-d'))) / 86400);
    return match (true) {
        $dias === 0 => 'Hoy',
        $dias === 1 => 'Mañana',
        $dias === -1 => 'Ayer',
        $dias > 1 && $dias <= 14 => "En $dias días",
        $dias < -1 && $dias >= -30 => 'Hace ' . -$dias . ' días',
        default => fechaCorta($fecha, false),
    };
}

/** Aviso de ventana de silencio con las licitaciones que la causan. */
function avisoSilencio(array $silencio, bool $detalle = true): string
{
    if (!$silencio) {
        return '';
    }
    $items = '';
    foreach ($silencio as $l) {
        $estado = $l['abierta'] ? 'abierta, cierra ' . fechaCorta($l['fecha_cierre']) : 'en evaluación desde el ' . fechaCorta($l['fecha_cierre'], false);
        $esCa = ($l['tipo'] ?? '') === 'compra_agil';
        $items .= '<li><a href="' . ($esCa ? 'compra_agil_ficha.php' : 'licitacion.php') . '?codigo=' . e(rawurlencode($l['codigo_externo'])) . '">'
            . e(mb_strimwidth(tituloLegible($l['nombre']), 0, 90, '…')) . '</a> <small>' . e(($esCa ? 'Compra Ágil ' : '') . $l['codigo_externo'] . ' · ' . $estado) . '</small></li>';
    }
    return '<div class="aviso silencio" role="note">' . icono('candado', 18) . '<div><strong>Ventana de silencio hasta la adjudicación.</strong> '
        . 'Solo se consulta por el foro de Mercado Público y no se contacta a funcionarios ni a la comisión evaluadora (art. 35 ter de la Ley de Compras). '
        . 'Las jugadas de contacto quedan en pausa.' . ($detalle ? '<ul class="silencio-lista">' . $items . '</ul>' : '') . '</div></div>';
}

/** Select de responsable (usuarios activos del equipo). */
function selectorResponsable(array $usuarios, ?int $elegido, string $nombre = 'responsable_id', string $vacio = 'Sin responsable'): string
{
    $html = '<select name="' . e($nombre) . '"><option value="">' . e($vacio) . '</option>';
    foreach ($usuarios as $id => $u) {
        $html .= '<option value="' . (int) $id . '"' . ((int) $id === $elegido ? ' selected' : '') . '>' . e($u) . '</option>';
    }
    return $html . '</select>';
}

/** Página actual (archivo y consulta) para volver a ella después de una acción. */
function volverAqui(): string
{
    $consulta = $_SERVER['QUERY_STRING'] ?? '';
    return basename($_SERVER['SCRIPT_NAME'] ?? '') . ($consulta !== '' ? '?' . $consulta : '');
}

/** Formulario mínimo (POST a cuentas_accion.php) con un botón; $campos van como inputs ocultos. */
function formAccionCuenta(string $accion, array $campos, string $boton, string $clases = 'btn chico', string $titulo = ''): string
{
    $html = '<form method="post" action="cuentas_accion.php" class="form-en-linea">' . campoCsrf()
        . '<input type="hidden" name="accion" value="' . e($accion) . '"><input type="hidden" name="volver" value="' . e(volverAqui()) . '">';
    foreach ($campos as $k => $v) {
        $html .= '<input type="hidden" name="' . e($k) . '" value="' . e((string) $v) . '">';
    }
    return $html . '<button class="' . e($clases) . '" type="submit"' . ($titulo !== '' ? ' title="' . e($titulo) . '"' : '') . '>' . $boton . '</button></form>';
}

/* ------------------------------------------------------------------ expediente de cuenta */

/** Pestañas del expediente: clave => [rótulo, ícono]. */
const PESTANAS_EXPEDIENTE = ['resumen' => ['Resumen', 'objetivo'], 'bitacora' => ['Bitácora', 'historial'], 'contactos' => ['Contactos', 'usuarios'],
    'documentos' => ['Documentos', 'nota'], 'licitaciones' => ['Licitaciones', 'tablero']];

/** Pestañas del expediente con su contador ($conteos: clave => n). */
function pestanasExpediente(string $codigo, string $actual, array $conteos): string
{
    $html = '<nav class="pestanas pestanas-expediente" aria-label="Expediente de la cuenta">';
    foreach (PESTANAS_EXPEDIENTE as $clave => [$rotulo, $ico]) {
        $url = 'plan_cuenta.php?' . http_build_query(['codigo' => $codigo] + ($clave === 'resumen' ? [] : ['vista' => $clave]));
        $n = $conteos[$clave] ?? null;
        $html .= '<a href="' . e($url) . '"' . ($clave === $actual ? ' class="activa" aria-current="page"' : '') . '>' . icono($ico, 17) . e($rotulo)
            . ($n ? ' <span>' . number_format($n, 0, ',', '.') . '</span>' : '') . '</a>';
    }
    return $html . '</nav>';
}

function pillTipoRegistro(string $tipo): string
{
    return '<span class="pill registro-' . e($tipo) . '">' . e(TIPOS_REGISTRO[$tipo]['nombre'] ?? $tipo) . '</span>';
}

/** Tamaño legible: 2,4 MB · 380 KB. */
function tamanoArchivo(int $bytes): string
{
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 1, ',', '.') . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB';
}

/** Una fila de la bitácora en palabras: "Cambió la etapa: Identificada → Primer contacto". */
function textoActividadFila(array $a): string
{
    $campo = ['nivel' => 'el nivel', 'etapa' => 'la etapa', 'responsable_id' => 'el responsable', 'objetivo' => 'el objetivo', 'meta_monto' => 'la meta',
        'fecha' => 'la fecha', 'resultado' => 'el resultado', 'titulo' => 'el título', 'detalle' => 'el detalle', 'tipo' => 'el tipo', 'estado' => 'el estado',
        'cargo' => 'el cargo', 'unidad' => 'la unidad', 'rol' => 'el rol', 'email' => 'el correo', 'telefono' => 'el teléfono', 'nota' => 'la nota', 'nombre' => 'el nombre',
        'resumen' => 'el resumen de las bases', 'recomendacion' => 'la recomendación', 'recomendacion_motivo' => 'el motivo de la recomendación',
        'monto_oferta' => 'el monto a ofertar', 'garantia_seriedad_monto' => 'el monto de la garantía', 'garantia_seriedad_vence' => 'el vencimiento de la garantía',
        'ponderacion' => 'la ponderación', 'autoevaluacion' => 'la autoevaluación', 'excluyente' => 'si es excluyente', 'seguimiento' => 'el estado',
        'fuente_archivo' => 'el archivo de origen', 'fuente_pagina' => 'la página', 'fuente_cita' => 'la cita', 'documento_id' => 'el documento que lo acredita',
        'version' => 'la versión'];
    $valor = static function (?string $v) use ($a): string {
        if ($v === null || $v === '') {
            return '—';
        }
        return match ($a['campo']) {
            'etapa' => ETAPAS_CUENTA[$v]['nombre'] ?? $v,
            'nivel' => NIVELES_CUENTA[(int) $v]['nombre'] ?? $v,
            'meta_monto', 'monto_oferta', 'garantia_seriedad_monto' => '$ ' . number_format((float) $v, 0, ',', '.'),
            'responsable_id', 'documento_id' => 'otro',
            'seguimiento' => SEGUIMIENTO[$v] ?? $v,
            'recomendacion' => defined('RECOMENDACIONES_OFERTA') ? (RECOMENDACIONES_OFERTA[$v] ?? $v) : $v,
            'estado' => ['pendiente' => 'Pendiente', 'hecha' => 'Hecha', 'cancelada' => 'Cancelada', 'listo' => 'Listo', 'no_aplica' => 'No aplica',
                'borrador' => 'Borrador', 'en_revision' => 'En revisión', 'aprobada' => 'Aprobada', 'descartada' => 'Descartada'][$v] ?? $v,
            'excluyente' => $v === '1' ? 'sí' : 'no',
            default => mb_strimwidth($v, 0, 80, '…'),
        };
    };
    $cambio = $a['campo'] ? ucfirst($campo[$a['campo']] ?? $a['campo']) . ': ' . $valor($a['antes']) . ' → ' . $valor($a['despues']) : '';
    $texto = match ($a['entidad'] . '.' . $a['accion']) {
        'cuenta.alta' => 'Agregó la cuenta',
        'cuenta.reactivada' => 'Volvió a agregar la cuenta',
        'cuenta.archivada' => 'Quitó la cuenta de las cuentas objetivo',
        'cuenta.cambio' => 'Cambió ' . ($campo[$a['campo']] ?? $a['campo']) . ': ' . $valor($a['antes']) . ' → ' . $valor($a['despues']),
        'tarea.creada' => 'Creó la tarea «' . $a['despues'] . '»',
        'tarea.registrada_hecha' => 'Registró como hecha «' . $a['despues'] . '»',
        'tarea.hecha' => 'Marcó una tarea como hecha',
        'tarea.cancelada' => 'Canceló una tarea',
        'tarea.pendiente' => 'Reabrió una tarea',
        'tarea.cambio' => 'Editó una tarea · ' . $cambio,
        'contacto.creado' => 'Agregó el contacto ' . $a['despues'],
        'contacto.cambio' => 'Editó un contacto · ' . $cambio,
        'contacto.desactivado' => 'Desactivó el contacto ' . $a['antes'],
        'registro.creado' => 'Registró ' . mb_strimwidth((string) $a['despues'], 0, 100, '…'),
        'registro.editado' => 'Editó el registro «' . $a['despues'] . '» (la versión anterior quedó guardada)',
        'registro.anulado' => 'Anuló el registro «' . $a['antes'] . '»: ' . $a['despues'],
        'documento.subido' => 'Subió el documento ' . $a['despues'],
        'documento.retirado' => 'Retiró el documento ' . $a['antes'],
        'senal.creada' => 'Agregó la señal «' . $a['despues'] . '»',
        'senal.convertida' => 'Convirtió en oportunidad la señal «' . $a['despues'] . '»',
        'senal.descartada' => 'Descartó la señal «' . $a['despues'] . '»',
        'senal.reabierta' => 'Reabrió la señal «' . $a['despues'] . '»',
        'oferta.cambio' => 'Cambió ' . ($campo[$a['campo']] ?? $a['campo']) . ($a['campo'] === 'resumen' ? '' : ': ' . $valor($a['antes']) . ' → ' . $valor($a['despues'])),
        'oferta_item.creado' => 'Agregó a la carpeta ' . preg_replace('/^(requisito|criterio|fecha|riesgo): /', '$1 «', (string) $a['despues']) . '»',
        'oferta_item.cambio' => 'Editó un ítem de la carpeta · ' . $cambio,
        'oferta_item.anulado' => 'Quitó de la carpeta «' . $a['antes'] . '»',
        'licitacion.cambio' => 'Cambió el estado: ' . $valor($a['antes']) . ' → ' . $valor($a['despues']),
        'propuesta.creado' => 'Empezó la ' . mb_strtolower((string) $a['despues']),
        'propuesta.version' => 'Guardó la versión ' . $a['despues'] . ' de una propuesta (el historial se conserva)',
        'enlace.creado' => 'Creó un enlace en vivo de la propuesta comercial (' . $a['despues'] . ')',
        'enlace.revocado' => 'Revocó un enlace en vivo de la propuesta comercial (' . $a['antes'] . ')',
        'propuesta.fase' => 'Propuesta comercial: ' . $a['antes'] . ' → ' . $a['despues'],
        'enlace.enviado_wa' => 'Envió por WhatsApp el enlace del borrador comercial (' . $a['despues'] . ')',
        'licitacion.responsable' => 'Asignó responsable: ' . $valor($a['antes']) . ' → ' . $valor($a['despues']),
        'licitacion.aviso_wa' => 'Avisó por WhatsApp al responsable (' . $a['despues'] . ')',
        'propuesta.cambio' => ($a['despues'] === 'aprobada' ? 'Aprobó una propuesta' : 'Cambió el estado de una propuesta') . ': ' . $valor($a['antes']) . ' → ' . $valor($a['despues']),
        default => ucfirst($a['entidad']) . ' · ' . $a['accion'] . ($cambio !== '' ? ' · ' . $cambio : ''),
    };
    return $a['accion'] === 'deshecho' ? 'Deshizo un cambio' . ($a['campo'] ? ' (' . ($campo[$a['campo']] ?? $a['campo']) . ')' : '') : $texto;
}
/** "Cómo evalúa este comprador": en qué % de sus licitaciones aparece cada familia de criterios (perfilEvaluacionComprador). */
function panelPerfilEvaluacion(array $perfil): string
{
    $html = '<section class="panel perfil-evaluacion"><h2 class="comprador-titulo-icono"><span>' . icono('checklist', 20) . '</span>Cómo evalúa este comprador</h2>';
    if (!$perfil['familias']) {
        return $html . '<p class="suave" style="margin-top:8px">Sus licitaciones no publican criterios de evaluación en los datos abiertos. Léelos en las bases.</p></section>';
    }
    $html .= '<p class="ayuda" style="margin-top:4px">En cuántas de sus ' . number_format($perfil['licitaciones'], 0, ',', '.') . ' licitaciones'
        . ($perfil['alcance'] === 'rubro' ? ' de tu rubro' : '') . ' aparece cada criterio. Los pesos están en las bases.</p><ol class="ranking panorama-ranking">';
    foreach ($perfil['familias'] as $fam) {
        $html .= '<li><div><span>' . e($fam['nombre']) . '</span><small>' . number_format($fam['veces'], 0, ',', '.') . ' licitaciones</small></div>'
            . barraRelativa((float) $fam['pct'], 100, $fam['pct'] . ' %') . '</li>';
    }
    $html .= '</ol>';
    if (($perfil['familias']['integridad']['pct'] ?? 0) >= 30) {
        $html .= '<p class="ayuda" style="margin-top:10px">Pide con frecuencia un <strong>programa de integridad</strong>: tenlo listo como documento acreditable.</p>';
    }
    return $html . '</section>';
}