<?php
/**
 * Piezas visuales de Compra Ágil para el panel: cierre en horas, llamado, estado, botones de decisión y región.
 */

require_once __DIR__ . '/compra_agil.php';

/** Regiones de la API de Compra Ágil (códigos 1–16), de norte a sur. */
const REGIONES_CA = [15 => 'Arica y Parinacota', 1 => 'Tarapacá', 2 => 'Antofagasta', 3 => 'Atacama', 4 => 'Coquimbo', 5 => 'Valparaíso',
    13 => 'Metropolitana', 6 => "O'Higgins", 7 => 'Maule', 16 => 'Ñuble', 8 => 'Biobío', 9 => 'Araucanía', 14 => 'Los Ríos', 10 => 'Los Lagos',
    11 => 'Aysén', 12 => 'Magallanes'];

/**
 * "Cierra en 3 h", "Cierra hoy 15:00", "Cierra mañana 15:00". Rojo con menos de 4 horas, ámbar dentro de 24. Una fecha
 * sin hora (las del ZIP mensual aún no confirmadas en la API) se muestra solo con el día.
 */
function pillCierreCa(?string $fecha): string
{
    if (!$fecha) {
        return '<span class="pill">Cierre no informado</span>';
    }
    if (str_ends_with($fecha, ' 00:00:00')) {
        $dias = (int) round((strtotime(substr($fecha, 0, 10)) - strtotime('today')) / 86400);
        if ($dias < 0) {
            return '<span class="pill punto">Cerró el ' . e(fechaCorta($fecha, false)) . '</span>';
        }
        $texto = match ($dias) { 0 => 'Cierra hoy', 1 => 'Cierra mañana', default => 'Cierra el ' . fechaCorta($fecha, false) };
        return '<span class="pill punto ' . ($dias <= 1 ? 'ambar' : '') . '" title="Hora de cierre por confirmar en la ficha oficial">' . e($texto) . '</span>';
    }
    $ts = strtotime($fecha);
    $horas = ($ts - time()) / 3600;
    if ($horas < 0) {
        return '<span class="pill punto">Cerró el ' . e(fechaCorta($fecha)) . '</span>';
    }
    $texto = match (true) {
        $horas < 1 => 'Cierra en ' . max(1, (int) round($horas * 60)) . ' min',
        $horas < 6 => 'Cierra en ' . (int) floor($horas) . ' h',
        date('Y-m-d', $ts) === date('Y-m-d') => 'Cierra hoy ' . date('H:i', $ts),
        date('Y-m-d', $ts) === date('Y-m-d', strtotime('+1 day')) => 'Cierra mañana ' . date('H:i', $ts),
        default => 'Cierra el ' . fechaCorta($fecha),
    };
    $clase = $horas < CA_HORAS_AVISO_CIERRE ? 'rojo' : ($horas < 24 ? 'ambar' : '');
    return '<span class="pill punto ' . $clase . '" title="' . e(fechaCorta($fecha)) . '">' . e($texto) . '</span>';
}

/** Quién puede cotizar según el llamado; $corto omite el número del llamado (para las listas). */
function pillLlamado(int $convocatoria, bool $corto = false): string
{
    return $convocatoria === 2
        ? '<span class="pill agua" title="Segundo llamado: se abrió a todas las empresas porque el primero no tuvo ofertas convenientes">'
            . ($corto ? 'Abierta a todas' : '2.º llamado · todas las empresas') . '</span>'
        : '<span class="pill violeta" title="Primer llamado: solo cotizan empresas de menor tamaño (ventas anuales hasta 100.000 UF)">'
            . ($corto ? 'Solo empresas de menor tamaño' : '1.er llamado · solo empresas de menor tamaño') . '</span>';
}

function compraAgilAbierta(array $ca): bool
{
    return $ca['estado'] === 'publicada' && $ca['fecha_cierre'] !== null && strtotime($ca['fecha_cierre']) >= time();
}

function pillEstadoCa(array $ca): string
{
    if (compraAgilAbierta($ca)) {
        return '<span class="pill punto verde">Abierta</span>';
    }
    return '<span class="pill punto">' . e($ca['estado'] === 'publicada' ? 'Cerrada' : (ESTADOS_COMPRA_AGIL[$ca['estado']] ?? $ca['estado'])) . '</span>';
}

function pillDecisionCa(?string $decision): string
{
    if ($decision === null) {
        return '';
    }
    $clase = ['interesa' => 'ambar', 'cotizada' => 'agua', 'ganada' => 'verde', 'perdida' => 'rojo', 'descartada' => ''][$decision] ?? '';
    return '<span class="pill ' . $clase . '">' . e(DECISIONES_CA[$decision] ?? $decision) . '</span>';
}

/** Botones de decisión (formularios POST a compra_agil_accion.php), según lo que ya se decidió. */
function botonesDecisionCa(string $codigo, ?string $decision, string $volver): string
{
    $boton = static function (string $estado, string $texto, string $clase = '', string $titulo = '') use ($codigo, $volver): string {
        return '<form method="post" action="compra_agil_accion.php">' . campoCsrf()
            . '<input type="hidden" name="codigo" value="' . e($codigo) . '"><input type="hidden" name="estado" value="' . e($estado) . '">'
            . '<input type="hidden" name="volver" value="' . e($volver) . '">'
            . '<button class="btn chico ' . e($clase) . '"' . ($titulo !== '' ? ' title="' . e($titulo) . '"' : '') . '>' . e($texto) . '</button></form>';
    };
    $botones = match ($decision) {
        null => $boton('interesa', 'Cotizar', 'primario', 'Queda en «Cotizando» y te avisamos ' . CA_HORAS_AVISO_CIERRE . ' horas antes del cierre')
            . $boton('descartada', 'Descartar', '', 'No es para nosotros: no vuelve a aparecer en las abiertas'),
        'interesa' => $boton('cotizada', 'Ya cotizamos', 'primario', 'Ingresaste la cotización en Mercado Público')
            . $boton('', 'Quitar marca', 'texto'),
        'cotizada' => $boton('ganada', 'Ganamos', 'primario', 'El comprador te seleccionó o emitió la orden de compra')
            . $boton('perdida', 'No ganamos') . $boton('interesa', 'Aún no cotizamos', 'texto'),
        'ganada', 'perdida' => $boton('cotizada', 'Corregir resultado', 'texto'),
        default => $boton('', 'Volver a mostrar', 'texto'),
    };
    return '<div class="decision-ca">' . pillDecisionCa($decision) . $botones . '</div>';
}

/**
 * Tarjeta de una Compra Ágil para las listas (requiere vistas.php y vistas_mercado.php). Sin puntaje (no calza con el
 * perfil, p. ej. en la búsqueda) muestra un anillo vacío. $resaltar marca las palabras buscadas en el nombre. Con
 * $umbral (en la búsqueda), las abiertas sin decidir que superan el umbral llevan la marca «Para ti»: son las mismas
 * de la bandeja. $conTipo antepone la etiqueta "Compra Ágil" (en la bandeja que mezcla tipos).
 */
function tarjetaCompraAgil(array $ca, string $volver, array $resaltar = [], ?int $umbral = null, bool $conTipo = false): string
{
    $desglose = decodificarJson($ca['desglose'] ?? null);
    $score = $ca['score'] !== null ? (int) $ca['score'] : null;
    $abierta = compraAgilAbierta($ca);
    $ficha = 'compra_agil_ficha.php?codigo=' . rawurlencode($ca['codigo']);
    $atenuada = $ca['decision'] === 'descartada' || (int) ($ca['op_descartada'] ?? 0) === 1;
    $puntaje = $score === null
        ? '<div class="anillo sin-puntaje" role="img" aria-label="No calza con tu perfil"><strong>–</strong></div><small>Fuera de tu perfil</small>'
        : anillo($score) . '<small>' . ((int) $ca['solo_nombre'] === 1 ? 'Solo por el nombre' : 'Afinidad ' . nivelAfinidad($score)) . '</small>';
    $ofertas = (int) ($ca['total_ofertas'] ?? 0);
    $paraTi = $umbral !== null && $score !== null && $score >= $umbral && !$atenuada && $abierta && $ca['decision'] === null;
    ob_start(); ?>
    <article class="op<?= $atenuada ? ' atenuada' : '' ?>">
      <div class="op-puntaje"><?= $puntaje ?></div>
      <div class="op-cuerpo">
        <div class="op-identidad"><?php if ($conTipo): ?><span class="pill tipo-oportunidad tipo-ca"><?= icono('rayo', 12) ?>Compra Ágil</span><?php endif; ?><span><?= e($ca['codigo']) ?></span><?= $abierta ? '<span class="op-abierta">Abierta</span>' : pillEstadoCa($ca) ?>
          <?php if ($paraTi): ?><a class="pill verde para-ti" href="oportunidades.php?tipo=compra_agil" title="Está en tus oportunidades: calza con tu perfil"><?= icono('rayo', 12) ?>Para ti</a><?php endif; ?></div>
        <h3><a href="<?= e($ficha) ?>"><?= $resaltar ? resaltar(tituloLegible($ca['nombre']), $resaltar) : e(tituloLegible($ca['nombre'])) ?></a></h3>
        <div class="op-meta">
          <span><?= icono('edificio', 15) ?><?= enlaceComprador($ca['organismo_codigo'], $ca['organismo_nombre']) ?></span>
          <?php if ($ca['region']): ?><span><?= icono('mapa', 15) ?><?= e(regionCorta($ca['region'])) ?></span><?php endif; ?>
          <?php if (!$abierta && $ca['fecha_publicacion']): ?><span><?= icono('calendario', 15) ?><?= e(fechaCorta($ca['fecha_publicacion'], false)) ?></span><?php endif; ?>
          <?php if ($ca['cuenta_nivel'] !== null): ?><span><?= icono('objetivo', 15) ?>Cuenta objetivo</span><?php endif; ?>
        </div>
        <?= chipsCoincidencias($desglose['factores']['servicios'] ?? [], 4) ?>
      </div>
      <div class="op-lado">
        <?= $abierta ? pillCierreCa($ca['fecha_cierre']) : '' ?>
        <div class="monto"><?= $ca['monto_clp'] !== null ? e(montoCorto((float) $ca['monto_clp'])) : 'Sin monto' ?><small>disponible</small></div>
        <?= pillLlamado((int) $ca['convocatoria'], true) ?>
        <?php if ($ofertas > 0): ?><small class="suave"><?= $ofertas ?> <?= $ofertas === 1 ? 'cotización recibida' : 'cotizaciones recibidas' ?></small><?php endif; ?>
      </div>
      <div class="op-pie">
        <?= botonesDecisionCa($ca['codigo'], $ca['decision'], $volver) ?>
        <div class="op-enlaces">
          <a class="btn chico texto" href="<?= e($ficha) ?>">Ver detalle <?= icono('flecha', 15) ?></a>
          <a class="btn chico texto" href="<?= e(enlaceFichaCompraAgil($ca['codigo'])) ?>" target="_blank" rel="noopener noreferrer" title="Cotizar en Mercado Público">Mercado Público <?= icono('externo', 15) ?></a>
        </div>
      </div>
    </article>
    <?php
    return (string) ob_get_clean();
}

/** Select de región de la Compra Ágil (códigos de la API), de norte a sur. */
function selectorRegionCa(int $elegida): string
{
    $html = '<select name="region" aria-label="Región"><option value="">Todas las regiones</option>';
    foreach (REGIONES_CA as $codigo => $nombre) {
        $html .= '<option value="' . $codigo . '"' . ($codigo === $elegida ? ' selected' : '') . '>' . e($nombre) . '</option>';
    }
    return $html . '</select>';
}
