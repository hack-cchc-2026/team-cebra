<?php
/**
 * Auditoría final de inadmisibilidad de una oferta (journey del oferente, paso 17).
 *
 * Antes del cierre de la licitación, una REVISIÓN INTEGRAL verifica el cumplimiento de los requisitos OBLIGATORIOS y
 * ALERTA sobre las posibles causales de INADMISIBILIDAD de la carpeta de oferta:
 *   · Requisitos EXCLUYENTES pendientes (documentos/anexos/declaraciones juradas obligatorias faltantes).
 *   · Garantía de seriedad: exigida por las bases, registrada y VIGENTE al cierre (una garantía vencida es inadmisible).
 *   · Coherencia entre el monto a ofertar y la garantía / la propuesta económica.
 *   · Propuestas (técnica/económica/administrativa) existentes SIN aprobar.
 *   · Plazo de cierre (vencido = ya no se puede presentar) y checklist cargado desde las bases.
 *
 * DETERMINISTA: todo sale de oferta_items (el checklist con su cita de fuente), oferta_datos (monto y garantía) y
 * oferta_propuestas (estado de aprobación). NO inventa nada: cada causal cita QUÉ falta, DE DÓNDE sale y POR QUÉ. El
 * resultado trae un estado global (admisible / revisar / no_admisible), la lista de causales con su severidad
 * (bloquea = inadmisible; revisar = hay que verificar), un resumen y la foto de los insumos (trazabilidad: versión de
 * la regla + causales + fecha). Reutiliza el checklist y la garantía que ya evalúa la viabilidad (config/viabilidad.php);
 * es la consolidación previa al envío, no una decisión: una persona confirma antes de presentar.
 *
 * Se persiste en oferta_datos (columnas audit_*, migración 043), igual que la viabilidad. Se expone en el panel (carpeta
 * de oferta), por la API (auditoria.php, cuentas:leer) para el agente/MCP, y como ALERTA FINAL antes del cierre por el
 * agente de WhatsApp (revisarAlertasWa adjunta el resumen al aviso de cierre próximo).
 */

require_once __DIR__ . '/ofertas.php';
require_once __DIR__ . '/propuestas.php';
require_once __DIR__ . '/documentos_oferta.php';
require_once __DIR__ . '/presupuesto_oferta.php';

/** Versión de la regla de auditoría. Súbela si cambia la lógica, para poder comparar auditorías viejas. */
const AUDITORIA_REGLA_VERSION = 'v3'; // v2: integra la validación documental (paso 13); v3: presupuesto XLSX vs. monto a ofertar
const AUDITORIA_ESTADOS = ['admisible' => 'Admisible', 'revisar' => 'Revisar', 'no_admisible' => 'No admisible'];
/** bloquea = causal que haría inadmisible la oferta; revisar = punto a verificar antes de presentar. */
const AUDITORIA_SEVERIDAD = ['bloquea' => 'Bloquea', 'revisar' => 'Revisar'];
/** Días hasta el cierre bajo los cuales conviene exigir la garantía ya registrada (mismo criterio que la viabilidad). */
const AUDITORIA_DIAS_PLAZO_CORTO = 5;

/** Cita de la fuente de un ítem del checklist (archivo/página/cita de las bases) o la carpeta si no tiene. */
function auditoriaFuenteItem(array $i): string
{
    $partes = array_filter([$i['fuente_archivo'] ?? null, !empty($i['fuente_pagina']) ? 'p. ' . $i['fuente_pagina'] : null]);
    if ($partes) {
        return 'Bases · ' . implode(' · ', $partes) . (!empty($i['fuente_cita']) ? ' «' . mb_strimwidth((string) $i['fuente_cita'], 0, 120, '…') . '»' : '');
    }
    return 'Checklist de la carpeta de oferta';
}

/**
 * Calcula la auditoría de inadmisibilidad (sin persistir). Devuelve ['codigo','licitacion','estado','estado_nombre',
 * 'bloqueos','causales'=>[['clave','severidad','titulo','detalle','fuente','item_id']],'resumen','regla_version',
 * 'inputs','aviso'] o null si la licitación no está en el índice para la cuenta. Aísla por account_id: la carpeta
 * (items, datos, propuestas) siempre se lee de la cuenta, aunque el código sea de una licitación pública compartida.
 */
function auditarInadmisibilidad(int $accountId, string $codigo): ?array
{
    try {
        $l = licitacionDeOferta($accountId, $codigo);
    } catch (InvalidArgumentException) {
        return null;
    }
    $licId = (int) $l['id'];
    $items = itemsOferta($accountId, $licId);
    $oferta = ofertaDe($accountId, $licId);
    $resumen = resumenOferta($items);
    $propuestas = propuestasDeOferta($accountId, $licId);
    $cierre = $l['fecha_cierre'] ?? null;
    $dias = $cierre ? (int) floor((strtotime((string) $cierre) - strtotime('today')) / 86400) : null;

    $causales = [];
    $add = static function (string $clave, string $severidad, string $titulo, string $detalle, string $fuente, ?int $itemId = null) use (&$causales): void {
        $causales[] = ['clave' => $clave, 'severidad' => $severidad, 'titulo' => $titulo, 'detalle' => $detalle, 'fuente' => $fuente, 'item_id' => $itemId];
    };

    // 1) Requisitos EXCLUYENTES pendientes: cada uno es un documento/anexo/declaración jurada obligatoria sin acreditar.
    //    Un excluyente pendiente al cierre deja la oferta inadmisible -> bloquea.
    //    Con la validación documental (paso 13, migración 044): un requisito con documento VÁLIDO deja de ser causal
    //    aunque no se haya marcado a mano; un documento VENCIDO bloquea aunque el requisito esté marcado listo; un
    //    documento por verificar (sin texto legible, cobertura parcial, incoherencias) baja la causal a "revisar".
    $docs = estadoDocumentalCarpeta($accountId, $licId);
    $sitPorItem = [];
    if ($docs['disponible']) {
        foreach ($docs['requisitos'] as $r) {
            $sitPorItem[$r['item_id']] = $r;
        }
    }
    $motivoDoc = static function (?array $r): string {
        $m = array_values(array_filter($r['validacion']['motivos'] ?? [], static fn (array $x): bool => $x['severidad'] !== 'ok'));
        return $m ? ' ' . $m[0]['texto'] : '';
    };
    foreach (array_filter($items, static fn (array $i): bool => $i['clase'] === 'requisito') as $i) {
        $r = $sitPorItem[$i['id']] ?? null;
        $sit = $r['situacion'] ?? null;
        $doc = $r['documento']['nombre'] ?? null;
        $tit = mb_strimwidth((string) $i['titulo'], 0, 120, '…');
        $fuenteDoc = $doc !== null ? auditoriaFuenteItem($i) . ' · documento «' . $doc . '»' : auditoriaFuenteItem($i);
        if ($sit === 'vencido') {
            $add('documento_vencido', $i['excluyente'] ? 'bloquea' : 'revisar', 'Documento vencido: ' . $tit,
                sprintf('El documento «%s» que acredita «%s» no estará vigente al cierre.%s%s', $doc, $i['titulo'], $motivoDoc($r),
                    $i['excluyente'] ? ' El requisito es EXCLUYENTE: la oferta sería inadmisible.' : ''), $fuenteDoc, (int) $i['id']);
            continue;
        }
        if ($sit === 'por_vencer') {
            $add('documento_por_vencer', 'revisar', 'Documento por vencer: ' . $tit,
                sprintf('El documento «%s» cubre el requisito, pero vence poco después del cierre.%s', $doc, $motivoDoc($r)), $fuenteDoc, (int) $i['id']);
            continue;
        }
        if (in_array($sit, ['cubierto', 'no_aplica'], true)) {
            continue;
        }
        if ($i['estado'] === 'pendiente' && $i['excluyente'] && $sit === 'revisar') {
            $add('documento_por_verificar', 'revisar', 'Requisito excluyente con documento por verificar: ' . $tit,
                sprintf('Se cargó «%s» para el requisito EXCLUYENTE «%s», pero no se pudo confirmar que lo cubra.%s Verifícalo y márcalo listo.',
                    $doc, $i['titulo'], $motivoDoc($r)), $fuenteDoc, (int) $i['id']);
            continue;
        }
        if ($i['estado'] === 'pendiente' && $i['excluyente']) {
            $tipoTxt = TIPOS_ITEM_OFERTA['requisito'][$i['tipo']] ?? ($i['tipo'] ?: 'requisito');
            $add('requisito_excluyente_pendiente', 'bloquea',
                'Requisito excluyente pendiente: ' . $tit,
                sprintf('El requisito %s «%s» es EXCLUYENTE y sigue pendiente. Sin acreditarlo, la oferta sería declarada inadmisible.',
                    mb_strtolower((string) $tipoTxt), (string) $i['titulo'])
                    . ($sit === 'no_cubre' ? sprintf(' El documento cargado («%s») no lo cubre.%s', $doc, $motivoDoc($r)) : ''),
                $fuenteDoc, (int) $i['id']);
            continue;
        }
        if (in_array($sit, ['no_cubre', 'revisar'], true) && $i['estado'] === 'listo') {
            $add($sit === 'no_cubre' ? 'documento_no_cubre' : 'documento_por_verificar', 'revisar',
                ($sit === 'no_cubre' ? 'El documento no cubre el requisito: ' : 'Documento por verificar: ') . $tit,
                sprintf('«%s» está marcado listo, pero su documento («%s») %s.%s', $i['titulo'], $doc,
                    $sit === 'no_cubre' ? 'no parece cubrirlo' : 'no se pudo verificar', $motivoDoc($r)), $fuenteDoc, (int) $i['id']);
        }
    }

    // 2) Garantía de seriedad: exigida por las bases, registrada y vigente al cierre.
    $exigeGarantia = (bool) array_filter($items, static fn (array $i): bool =>
        ($i['clase'] === 'requisito' && $i['tipo'] === 'garantia') || ($i['clase'] === 'fecha' && $i['tipo'] === 'garantia'));
    $garVence = $oferta['garantia_seriedad_vence'] ?? null;
    $garMonto = $oferta['garantia_seriedad_monto'] ?? null;
    $tieneGarMonto = $garMonto !== null && $garMonto !== '';
    if ($exigeGarantia && $garVence === null && !$tieneGarMonto) {
        $add('garantia_no_registrada', 'revisar', 'Garantía de seriedad sin registrar',
            'Las bases piden garantía de seriedad y en la carpeta no hay monto ni vencimiento registrados. Verifica que esté tomada y vigente antes de presentar.',
            'Carpeta de oferta · datos de garantía');
    }
    if ($garVence !== null && $cierre) {
        if (strtotime((string) $garVence) < strtotime(substr((string) $cierre, 0, 10))) {
            $add('garantia_vencida', 'bloquea', 'La garantía de seriedad vence antes del cierre',
                sprintf('La garantía de seriedad vence el %s, antes del cierre (%s). Una garantía que no está vigente al cierre hace inadmisible la oferta.',
                    substr((string) $garVence, 0, 10), substr((string) $cierre, 0, 10)),
                'Carpeta de oferta · vencimiento de la garantía');
        }
    }

    // 3) Coherencia entre la propuesta económica, el monto a ofertar y la garantía (incoherencias entre anexos y oferta).
    $montoOferta = $oferta['monto_oferta'] ?? null;
    $tieneMontoOferta = $montoOferta !== null && $montoOferta !== '';
    $propEco = null;
    foreach ($propuestas as $p) {
        if ($p['tipo'] === 'economica') {
            $propEco = $p;
        }
    }
    if ($tieneMontoOferta && $exigeGarantia && !$tieneGarMonto) {
        $add('garantia_monto_faltante', 'revisar', 'Monto a ofertar sin monto de garantía',
            'Hay un monto a ofertar pero no se registró el monto de la garantía de seriedad, que suele calcularse sobre la oferta. Revisa la coherencia entre el anexo económico y la garantía.',
            'Carpeta de oferta · monto a ofertar vs. garantía');
    }
    if ($propEco !== null && $propEco['estado'] !== 'descartada' && !$tieneMontoOferta) {
        $add('economica_sin_monto', 'revisar', 'Propuesta económica sin monto en la carpeta',
            'Existe una propuesta económica pero la carpeta no tiene un monto a ofertar registrado. Verifica que el monto del anexo económico coincida con el de la carpeta.',
            'Propuestas (económica) vs. carpeta de oferta');
    }

    // 3b) Presupuesto XLSX de la carpeta (incremento 4): el anexo económico debe cuadrar con el monto a ofertar.
    $presu = presupuestoCarpeta($accountId, $licId);
    $vp = $presu['validacion'];
    if ($vp !== null) {
        $fuentePresu = 'Presupuesto «' . $presu['documento']['nombre'] . '» · reglas de presupuesto ' . $vp['regla_version'];
        foreach ($vp['hallazgos'] as $h) {
            if ($h['clave'] === 'monto_no_coincide') {
                $add('presupuesto_monto_no_coincide', 'bloquea', 'El presupuesto no coincide con el monto a ofertar', $h['texto'], $fuentePresu);
            }
        }
        $otrosBloq = array_values(array_filter($vp['hallazgos'], static fn (array $h): bool => $h['severidad'] === 'bloquea' && $h['clave'] !== 'monto_no_coincide'));
        if ($otrosBloq) {
            $add('presupuesto_incoherente', 'revisar', 'Presupuesto con incoherencias',
                sprintf('%d hallazgo(s) en el presupuesto (aritmética, unidades, moneda o datos). Primero: %s', count($otrosBloq), $otrosBloq[0]['texto']), $fuentePresu);
        }
    }

    // 4) Propuestas existentes SIN aprobar (las descartadas no cuentan). El oferente debe aprobarlas antes de presentar.
    foreach ($propuestas as $p) {
        if (in_array($p['estado'], ['aprobada', 'descartada'], true)) {
            continue;
        }
        $add('propuesta_sin_aprobar', 'revisar',
            (TIPOS_PROPUESTA[$p['tipo']] ?? 'Propuesta') . ' sin aprobar',
            sprintf('La %s está en «%s». El oferente debe revisarla y aprobarla antes de presentar la oferta.',
                mb_strtolower(TIPOS_PROPUESTA[$p['tipo']] ?? 'propuesta'), ESTADOS_PROPUESTA[$p['estado']] ?? $p['estado']),
            'Propuestas de la carpeta de oferta');
    }

    // 5) Plazo y checklist.
    if ($cierre === null) {
        $add('sin_fecha_cierre', 'revisar', 'Sin fecha de cierre',
            'No hay fecha de cierre registrada; no se puede verificar el plazo de presentación.', 'ChileCompra · ficha de la licitación');
    } elseif ($dias !== null && $dias < 0) {
        $add('cierre_vencido', 'bloquea', 'El plazo de cierre ya venció',
            sprintf('El cierre fue el %s: ya no es posible presentar la oferta.', substr((string) $cierre, 0, 10)),
            'ChileCompra · ficha de la licitación');
    }
    if ($resumen['requisitos'] === 0) {
        $add('checklist_vacio', 'revisar', 'Checklist sin requisitos',
            'La carpeta no tiene requisitos cargados desde las bases; no se puede certificar que la oferta sea admisible. Analiza las bases primero.',
            'Carpeta de oferta · requisitos');
    }

    $bloqueos = count(array_filter($causales, static fn (array $c): bool => $c['severidad'] === 'bloquea'));
    $estado = $bloqueos > 0 ? 'no_admisible' : ($causales ? 'revisar' : 'admisible');
    if ($estado === 'admisible') {
        $resumenTxt = 'Sin causales de inadmisibilidad detectadas: no hay excluyentes pendientes, la garantía está en orden y las propuestas están aprobadas. Lista para presentar.';
    } elseif ($estado === 'no_admisible') {
        $otras = count($causales) - $bloqueos;
        $resumenTxt = sprintf('%d causal(es) que bloquean la presentación%s. Subsánalas antes de ofertar.',
            $bloqueos, $otras > 0 ? sprintf(' y %d punto(s) por revisar', $otras) : '');
    } else {
        $resumenTxt = sprintf('%d punto(s) por revisar antes de presentar. No hay causales que bloqueen, pero conviene verificarlos.', count($causales));
    }

    $inputs = [
        'regla_version' => AUDITORIA_REGLA_VERSION,
        'generado_at' => date('Y-m-d H:i:s'),
        'dias_al_cierre' => $dias,
        'fecha_cierre' => $cierre,
        'requisitos' => $resumen['requisitos'],
        'excluyentes_pendientes' => $resumen['excluyentes_pendientes'],
        'exige_garantia' => $exigeGarantia,
        'garantia_vence' => $garVence,
        'garantia_monto' => $garMonto,
        'monto_oferta' => $montoOferta,
        'propuestas' => array_map(static fn (array $p): array => ['tipo' => $p['tipo'], 'estado' => $p['estado'],
            'version_actual' => $p['version_actual'], 'version_aprobada' => $p['version_aprobada']], $propuestas),
        'documental' => $docs['disponible'] ? $docs['resumen'] : null,
        'presupuesto' => $vp !== null ? ['documento_id' => $presu['documento']['id'], 'estado' => $vp['estado'], 'contraste' => $vp['contraste']['estado'],
            'huella' => $vp['huella'], 'regla_version' => $vp['regla_version']] : null,
        'causales' => $causales,
    ];

    return [
        'codigo' => $l['codigo_externo'],
        'licitacion' => ['codigo' => $l['codigo_externo'], 'nombre' => $l['nombre']],
        'estado' => $estado,
        'estado_nombre' => AUDITORIA_ESTADOS[$estado],
        'bloqueos' => $bloqueos,
        'documental' => $docs['disponible'] ? $docs['resumen'] : null,
        'causales' => $causales,
        'resumen' => $resumenTxt,
        'regla_version' => AUDITORIA_REGLA_VERSION,
        'inputs' => $inputs,
        'aviso' => 'Auditoría determinista previa al cierre: lista las posibles causales de inadmisibilidad. No reemplaza la revisión de las bases; una persona confirma antes de presentar.',
    ];
}

/**
 * Persiste una auditoría en oferta_datos (columnas audit_*), con la versión de la regla y la foto de causales e
 * insumos (trazabilidad). No registra bitácora ni toca el seguimiento: es un recálculo determinista de solo lectura
 * sobre lo que ya hay en la carpeta. Devuelve la auditoría guardada.
 */
function guardarAuditoria(int $accountId, int $licitacionId, array $audit, array $autor): array
{
    getDB()->prepare('INSERT INTO oferta_datos (account_id, licitacion_id, audit_estado, audit_bloqueos, audit_causales_total, audit_resumen,
            audit_regla_version, audit_inputs, audit_actualizado_por, audit_actualizado_at)
        VALUES (?,?,?,?,?,?,?,?,?,NOW())
        ON DUPLICATE KEY UPDATE audit_estado = VALUES(audit_estado), audit_bloqueos = VALUES(audit_bloqueos),
            audit_causales_total = VALUES(audit_causales_total), audit_resumen = VALUES(audit_resumen),
            audit_regla_version = VALUES(audit_regla_version), audit_inputs = VALUES(audit_inputs),
            audit_actualizado_por = VALUES(audit_actualizado_por), audit_actualizado_at = NOW()')
        ->execute([
            $accountId, $licitacionId, $audit['estado'], $audit['bloqueos'], count($audit['causales']),
            mb_substr($audit['resumen'], 0, 500), $audit['regla_version'], codificarJson($audit['inputs']),
            $autor['usuario_id'] ?? null,
        ]);
    return $audit;
}

/** Auditoría ya guardada (desde oferta_datos), o null si nunca se calculó. Forma espejo del cálculo (sin recomputar). */
function auditoriaGuardada(array $oferta): ?array
{
    if (empty($oferta['audit_estado'])) {
        return null;
    }
    return [
        'estado' => $oferta['audit_estado'],
        'estado_nombre' => AUDITORIA_ESTADOS[$oferta['audit_estado']] ?? $oferta['audit_estado'],
        'bloqueos' => (int) ($oferta['audit_bloqueos'] ?? 0),
        'causales_total' => (int) ($oferta['audit_causales_total'] ?? 0),
        'resumen' => $oferta['audit_resumen'] ?? null,
        'regla_version' => $oferta['audit_regla_version'] ?? null,
        'actualizado_at' => $oferta['audit_actualizado_at'] ?? null,
        'inputs' => isset($oferta['audit_inputs']) ? decodificarJson($oferta['audit_inputs']) : null,
    ];
}

/** Calcula y persiste de una vez (lo usa el panel al abrir la carpeta y el aviso final de WhatsApp). */
function auditarYGuardarInadmisibilidad(int $accountId, string $codigo, array $autor): ?array
{
    $audit = auditarInadmisibilidad($accountId, $codigo);
    if ($audit === null) {
        return null;
    }
    $licId = (int) licitacionDeOferta($accountId, $codigo)['id'];
    return guardarAuditoria($accountId, $licId, $audit, $autor);
}

/** Forma pública para la API/agente: estado, causales (sin item_id interno) y resumen. Sin los inputs crudos. */
function auditoriaParaApi(array $audit): array
{
    return [
        'codigo' => $audit['codigo'],
        'estado' => $audit['estado'],
        'estado_nombre' => $audit['estado_nombre'],
        'bloqueos' => $audit['bloqueos'],
        'causales' => array_map(static fn (array $c): array => [
            'clave' => $c['clave'], 'severidad' => $c['severidad'], 'titulo' => $c['titulo'],
            'detalle' => $c['detalle'], 'fuente' => $c['fuente'],
        ], $audit['causales']),
        'resumen' => $audit['resumen'],
        'regla_version' => $audit['regla_version'],
        'aviso' => $audit['aviso'],
    ];
}

/**
 * Resumen compacto para el aviso proactivo de WhatsApp (alerta final antes del cierre): estado, cuántas bloquean y las
 * causales principales (primero las que bloquean). Lo arma el poller en el texto del aviso de cierre próximo.
 */
function auditoriaResumenAlerta(array $audit): array
{
    $bloquean = array_values(array_filter($audit['causales'], static fn (array $c): bool => $c['severidad'] === 'bloquea'));
    $base = $bloquean ?: $audit['causales'];
    return [
        'estado' => $audit['estado'],
        'estado_nombre' => $audit['estado_nombre'],
        'bloqueos' => $audit['bloqueos'],
        'causales_total' => count($audit['causales']),
        'principales' => array_slice(array_map(static fn (array $c): string => $c['titulo'], $base), 0, 3),
    ];
}
