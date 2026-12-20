<?php
/**
 * Recepción de documentos de la carpeta de oferta por WhatsApp (journey del oferente, incremento 5).
 *
 * El agente (agente-wa) recibe el adjunto del puente qr-worker, lo descarga autenticado y lo manda aquí por el servicio
 * del agente (token AGENTE_WA_TOKEN). Este módulo NO tiene un pipeline propio: usa EXACTAMENTE el de la carpeta de oferta
 * (044 + 045):
 *   · validarArchivoEntrante (tamaño, nombre saneado, tipo real, contenido peligroso) — el mismo control que el panel;
 *   · subirDocumentoOferta (almacenamiento privado por sha256, extracción de texto, validación de negocio contra el
 *     requisito del checklist, checklist, presupuesto XLSX).
 *
 * Reglas de acceso (todas server-side; el agente también las aplica, pero aquí son las que cuentan):
 *   · el número debe resolver a un usuario activo con el agente encendido y de la cuenta indicada (aislamiento);
 *   · consentimiento de WhatsApp VIGENTE (opt-in, Ley 21.719) del número en esa cuenta;
 *   · subir es una acción que escribe: solo admin o superadmin (mismo criterio que las acciones del agente);
 *   · solo cuentas OFERTANTES (las demandantes usan el intake de licitaciones privadas).
 * El agente pregunta a qué requisito corresponde y pide confirmación ANTES de llamar a guardar; inspeccionar no guarda.
 */

require_once __DIR__ . '/agente_wa.php';
require_once __DIR__ . '/documentos_oferta.php';
require_once __DIR__ . '/presupuesto_oferta.php';

/** Carpetas que se ofrecen para elegir (las con cierre más próximo). */
const DOCUMENTOS_WA_MAX_CARPETAS = 8;
/** Una misma subida repetida (mismo archivo, carpeta y requisito) dentro de esta ventana se trata como reintento. */
const DOCUMENTOS_WA_VENTANA_REINTENTO_MIN = 15;

/**
 * Autoriza un número para subir documentos de oferta. Lanza DomainException con código (404 usuario_no_coincide,
 * 403 tipo_incorrecto, 403 sin_consentimiento, 403 permiso_insuficiente). Devuelve el usuario resuelto.
 */
function autorizarDocumentoWa(int $accountId, string $numero): array
{
    $r = resolverUsuarioPorWhatsapp($numero);
    if ($accountId <= 0 || $r === null || (int) $r['account_id'] !== $accountId) {
        throw new DomainException('usuario_no_coincide|404|No hay un usuario activo con ese número en esta cuenta.');
    }
    if (($r['tipo'] ?? 'ofertante') === 'demandante') {
        throw new DomainException('tipo_incorrecto|403|Las cuentas demandantes suben archivos en el intake de licitaciones privadas, no en una carpeta de oferta.');
    }
    if (!tieneConsentimientoWaVigente($accountId, $numero)) {
        throw new DomainException('sin_consentimiento|403|Este número no tiene el consentimiento de WhatsApp vigente: actívalo en el panel (Configuración → Agente de WhatsApp) para recibir documentos por aquí.');
    }
    $esAdmin = ($r['usuario']['rol'] ?? '') === 'admin' || !empty($r['usuario']['es_superadmin']);
    if (!$esAdmin) {
        throw new DomainException('permiso_insuficiente|403|Subir documentos a la carpeta de oferta es una acción que escribe: la hace un administrador de la cuenta. Puedes subirlos en el panel.');
    }
    return $r;
}

/**
 * Carpetas de oferta abiertas de la cuenta (licitaciones con requisitos en el checklist y sin cierre vencido), con sus
 * requisitos y la situación documental de cada uno. Aísla por account_id.
 */
function carpetasParaDocumentoWa(int $accountId): array
{
    $stmt = getDB()->prepare("SELECT l.id, l.codigo_externo, l.nombre, l.fecha_cierre FROM licitaciones l
        WHERE l.id IN (SELECT DISTINCT i.licitacion_id FROM oferta_items i WHERE i.account_id = ? AND i.clase = 'requisito' AND i.anulado_at IS NULL)
          AND (l.fecha_cierre IS NULL OR l.fecha_cierre >= NOW())
        ORDER BY l.fecha_cierre IS NULL, l.fecha_cierre LIMIT " . DOCUMENTOS_WA_MAX_CARPETAS);
    $stmt->execute([$accountId]);
    $r = [];
    foreach ($stmt->fetchAll() as $l) {
        $estado = estadoDocumentalCarpeta($accountId, (int) $l['id']);
        $req = array_map(static fn (array $q): array => ['id' => $q['item_id'], 'titulo' => $q['titulo'], 'excluyente' => (bool) $q['excluyente'],
            'tipo' => $q['tipo'], 'situacion' => $q['situacion'], 'situacion_nombre' => $q['situacion_nombre'], 'cubre' => $q['cubre']], $estado['requisitos']);
        // Primero lo que falta (sin cubrir), luego el resto, conservando el orden del checklist.
        usort($req, static fn (array $a, array $b): int => [(int) $a['cubre'], 0] <=> [(int) $b['cubre'], 0]);
        $r[] = ['codigo' => $l['codigo_externo'], 'nombre' => $l['nombre'], 'cierre' => $l['fecha_cierre'], 'requisitos' => $req];
    }
    return $r;
}

/** Código de licitación mencionado en un texto (caption), si está entre las carpetas. */
function carpetaMencionadaWa(?string $texto, array $carpetas): ?string
{
    if ($texto === null || trim($texto) === '') {
        return null;
    }
    $t = strtoupper($texto);
    foreach ($carpetas as $c) {
        if (str_contains($t, strtoupper($c['codigo']))) {
            return $c['codigo'];
        }
    }
    return null;
}

/**
 * Inspecciona un archivo recibido por WhatsApp SIN guardarlo: mismos controles que la subida del panel. Devuelve
 * ['archivo' => [...], 'carpetas' => [...], 'sugerida' => ?codigo]. Lanza InvalidArgumentException si se rechaza.
 */
function inspeccionarDocumentoWa(int $accountId, string $ruta, string $nombreOriginal, ?string $caption = null): array
{
    $a = validarArchivoEntrante($ruta, $nombreOriginal);
    $carpetas = carpetasParaDocumentoWa($accountId);
    return [
        'archivo' => ['nombre' => $a['original'], 'extension' => $a['extension'], 'mime' => $a['mime'], 'bytes' => $a['bytes'], 'sha256' => $a['sha256'], 'avisos' => $a['avisos']],
        'carpetas' => $carpetas,
        'sugerida' => carpetaMencionadaWa($caption, $carpetas) ?? (count($carpetas) === 1 ? $carpetas[0]['codigo'] : null),
    ];
}

/**
 * Guarda el documento en la carpeta de oferta por el pipeline documental (subirDocumentoOferta) y devuelve el resultado
 * de la validación en forma corta para responder por WhatsApp. Idempotente ante reintentos: el mismo archivo para la
 * misma carpeta y requisito subido por la misma persona en los últimos minutos no se duplica.
 * $d: codigo, item_id (null = sin requisito), vence, emitido, media_id.
 */
function guardarDocumentoWa(int $accountId, array $usuario, string $ruta, string $nombreOriginal, array $d, bool $esSubida = true): array
{
    $l = licitacionDeOferta($accountId, (string) ($d['codigo'] ?? ''));
    $itemId = (int) ($d['item_id'] ?? 0) ?: null;
    $autor = ['usuario_id' => (int) $usuario['id'], 'api_key_id' => null, 'origen' => 'claude'];
    $sha = is_file($ruta) ? hash_file('sha256', $ruta) : null;
    if ($sha !== null) {
        $stmt = getDB()->prepare('SELECT d.id FROM cuenta_documentos d LEFT JOIN oferta_items i ON i.account_id = d.account_id AND i.documento_id = d.id
            WHERE d.account_id = ? AND d.licitacion_id = ? AND d.sha256 = ? AND d.subido_por = ? AND d.anulado_at IS NULL
              AND d.created_at >= NOW() - INTERVAL ' . DOCUMENTOS_WA_VENTANA_REINTENTO_MIN . ' MINUTE AND ' . ($itemId === null ? 'i.id IS NULL' : 'i.id = ?') . ' ORDER BY d.id DESC LIMIT 1');
        $stmt->execute(array_merge([$accountId, $l['id'], $sha, (int) $usuario['id']], $itemId === null ? [] : [$itemId]));
        if ($previo = $stmt->fetchColumn()) {
            $doc = documentoPorId($accountId, (int) $previo);
            $item = $itemId !== null ? itemOfertaPorId($accountId, $itemId) : null;
            $val = validacionDocumentalDisponible() ? validarYGuardarDocumento($accountId, (int) $previo, $itemId, $autor) : null;
            $presu = esDocumentoXlsx($doc) ? (ultimaValidacionPresupuesto($accountId, (int) $previo) ? validarPresupuestoDocumento($accountId, $doc) : null) : null;
            return resultadoDocumentoWa($l, ['documento' => $doc, 'validacion' => $val, 'requisito' => $item, 'requisito_marcado' => false, 'avisos' => [], 'presupuesto' => $presu], true);
        }
    }
    asegurarSeguimiento($accountId, $l['id'], $autor);
    $r = subirDocumentoOferta($accountId, $l, $ruta, $nombreOriginal, [
        'tipo' => $itemId !== null ? 'anexo' : 'otro', 'item_id' => $itemId !== null ? (string) $itemId : '',
        'vence' => $d['vence'] ?? '', 'emitido' => $d['emitido'] ?? '',
    ], $autor, $esSubida);
    return resultadoDocumentoWa($l, $r, false);
}

/** Forma corta del resultado (para el agente): documento, validación con motivos citados, requisito y presupuesto. */
function resultadoDocumentoWa(array $l, array $r, bool $repetido): array
{
    $v = $r['validacion'];
    $p = $r['presupuesto'] ?? null;
    $motivos = $v ? array_values(array_map(static fn (array $m): array => array_filter(['severidad' => $m['severidad'], 'texto' => $m['texto'],
        'cita' => isset($m['cita']) ? mb_strimwidth((string) $m['cita'], 0, 160, '…') : null], static fn ($x): bool => $x !== null),
        array_slice(array_values(array_filter($v['motivos'], static fn (array $m): bool => $m['severidad'] !== 'ok')) ?: $v['motivos'], 0, 3))) : [];
    return [
        'repetido' => $repetido,
        'licitacion' => ['codigo' => $l['codigo_externo'], 'nombre' => $l['nombre']],
        'documento' => ['id' => (int) $r['documento']['id'], 'nombre' => $r['documento']['nombre'], 'bytes' => (int) $r['documento']['bytes'], 'sha256' => $r['documento']['sha256']],
        'validacion' => $v ? ['estado' => $v['estado'], 'estado_nombre' => $v['estado_nombre'], 'vence' => $v['vence'], 'cobertura' => $v['cobertura'],
            'motivos' => $motivos, 'regla_version' => $v['regla_version']] : null,
        'validacion_disponible' => validacionDocumentalDisponible(),
        'requisito' => $r['requisito'] ? ['id' => $r['requisito']['id'], 'titulo' => $r['requisito']['titulo'], 'estado' => $r['requisito']['estado']] : null,
        'requisito_marcado' => (bool) $r['requisito_marcado'],
        'presupuesto' => $p ? ['estado' => $p['estado'], 'estado_nombre' => $p['estado_nombre'], 'contraste' => $p['contraste']['estado'],
            'bloquean' => array_values(array_map(static fn (array $h): string => $h['texto'], array_slice(array_filter($p['hallazgos'], static fn (array $h): bool => $h['severidad'] === 'bloquea'), 0, 3)))] : null,
        'avisos' => $r['avisos'] ?? [],
    ];
}
