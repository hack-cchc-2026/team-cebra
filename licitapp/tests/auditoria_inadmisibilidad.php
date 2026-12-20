<?php
/**
 * Auditoría final de inadmisibilidad (journey del oferente, paso 17): revisión integral determinista previa al cierre.
 * Verifica las causales (requisitos excluyentes pendientes, garantía exigida/registrada/vigente, coherencia del monto,
 * propuestas sin aprobar, plazo), el estado global (admisible / revisar / no_admisible), la trazabilidad (inputs +
 * versión de regla + causales citadas), la persistencia en oferta_datos (audit_*), el resumen para el aviso de WhatsApp
 * y el aislamiento entre empresas.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/auditoria_inadmisibilidad.php';

limpiarBase();
$db = getDB();

$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$otra = crearCuentaConPerfil('Otra agencia', perfilCebra());
$autor = ['usuario_id' => $ana['id'], 'api_key_id' => null, 'origen' => 'panel'];

$nueva = static function (string $codigo, string $nombre, string $cierre) use ($db): void {
    $db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, organismo_codigo, organismo_nombre, region, moneda, monto_estimado,
            fecha_publicacion, fecha_cierre, huella, fuente_ultima, ingested_at)
        VALUES (?, ?, 5, 'Publicada', '5001', 'I MUNICIPALIDAD DE ALFA', 'Región de Valparaíso', 'CLP', 30000000, NOW() - INTERVAL 3 DAY, ?, ?, 'api', NOW())")
        ->execute([$codigo, $nombre, $cierre, 'h-' . $codigo]);
};
$lejano = date('Y-m-d 15:00:00', strtotime('+30 days'));
$vencido = date('Y-m-d 15:00:00', strtotime('-2 days'));

$causalesDe = static fn (array $a): array => array_column($a['causales'], 'clave');
$tiene = static fn (array $a, string $clave): bool => in_array($clave, array_column($a['causales'], 'clave'), true);

seccion('Carpeta vacía: sin requisitos cargados es un punto por revisar, no bloquea');
$nueva('1234-56-LE26', 'Campaña de difusión 2027', $lejano);
$lid = licitacionDeOferta($cebra['id'], '1234-56-LE26')['id'];
$a0 = auditarInadmisibilidad($cebra['id'], '1234-56-LE26');
check($a0 !== null && $a0['estado'] === 'revisar' && $a0['bloqueos'] === 0, 'carpeta vacía → estado revisar sin bloqueos');
check($tiene($a0, 'checklist_vacio'), 'cita la causal de checklist sin requisitos');
check($a0['regla_version'] === AUDITORIA_REGLA_VERSION, 'la auditoría declara la versión de la regla');
check(isset($a0['inputs']['generado_at'], $a0['inputs']['causales']) && is_array($a0['inputs']['causales']),
    'los inputs guardan trazabilidad (fecha de cálculo y causales)');

seccion('Requisito EXCLUYENTE pendiente → no admisible (bloquea) y cita su fuente');
guardarItemOferta($cebra['id'], $lid, ['clase' => 'requisito', 'titulo' => 'Experiencia en 3 campañas', 'tipo' => 'tecnico', 'excluyente' => true,
    'fuente_archivo' => 'Bases administrativas.pdf', 'fuente_pagina' => '12', 'fuente_cita' => 'El oferente deberá acreditar 3 campañas similares.'], $autor);
$a1 = auditarInadmisibilidad($cebra['id'], '1234-56-LE26');
check($a1['estado'] === 'no_admisible' && $a1['bloqueos'] >= 1, 'un excluyente pendiente fuerza no_admisible');
check($tiene($a1, 'requisito_excluyente_pendiente'), 'lista la causal del excluyente pendiente');
$causalExcl = array_values(array_filter($a1['causales'], static fn (array $c): bool => $c['clave'] === 'requisito_excluyente_pendiente'))[0];
check($causalExcl['severidad'] === 'bloquea' && str_contains($causalExcl['fuente'], 'Bases administrativas.pdf') && str_contains($causalExcl['fuente'], 'p. 12'),
    'la causal del excluyente bloquea y cita archivo y página de las bases');

seccion('Sin excluyentes pendientes, sin garantía exigida ni propuestas → admisible');
$items = itemsOferta($cebra['id'], $lid);
$idExcl = $items[0]['id'];
guardarItemOferta($cebra['id'], $lid, ['estado' => 'listo'], $autor, $idExcl);
guardarItemOferta($cebra['id'], $lid, ['clase' => 'requisito', 'titulo' => 'Formulario de identificación', 'tipo' => 'administrativo', 'excluyente' => false], $autor);
$a2 = auditarInadmisibilidad($cebra['id'], '1234-56-LE26');
check($a2['estado'] === 'admisible' && $a2['bloqueos'] === 0 && $a2['causales'] === [],
    'con el excluyente listo, requisitos cargados y sin garantía ni propuestas, queda admisible');

seccion('Garantía: exigida sin registrar (revisar) y luego vencida antes del cierre (bloquea)');
$nueva('1234-57-LE26', 'Suministro con garantía', $lejano);
$lid2 = licitacionDeOferta($cebra['id'], '1234-57-LE26')['id'];
guardarItemOferta($cebra['id'], $lid2, ['clase' => 'requisito', 'titulo' => 'Garantía de seriedad de la oferta', 'tipo' => 'garantia', 'excluyente' => false], $autor);
$aG0 = auditarInadmisibilidad($cebra['id'], '1234-57-LE26');
check($aG0['estado'] === 'revisar' && $tiene($aG0, 'garantia_no_registrada'),
    'garantía exigida y no registrada → punto por revisar');
guardarDatosOferta($cebra['id'], $lid2, ['garantia_seriedad_vence' => date('Y-m-d', strtotime('+10 days'))], $autor);
$aG1 = auditarInadmisibilidad($cebra['id'], '1234-57-LE26');
check(!$tiene($aG1, 'garantia_no_registrada'), 'con el vencimiento registrado deja de faltar el dato');
guardarDatosOferta($cebra['id'], $lid2, ['garantia_seriedad_vence' => date('Y-m-d', strtotime('+1 day'))], $autor);
$aG2 = auditarInadmisibilidad($cebra['id'], '1234-57-LE26');
check($aG2['estado'] === 'no_admisible' && $tiene($aG2, 'garantia_vencida'),
    'garantía que vence antes del cierre → no admisible (bloquea)');

seccion('Coherencia: monto a ofertar sin monto de garantía (revisar)');
guardarDatosOferta($cebra['id'], $lid2, ['garantia_seriedad_vence' => date('Y-m-d', strtotime('+40 days')), 'monto_oferta' => 20000000], $autor);
$aC = auditarInadmisibilidad($cebra['id'], '1234-57-LE26');
check($tiene($aC, 'garantia_monto_faltante'), 'hay monto a ofertar pero no monto de garantía → punto por revisar');

seccion('Propuestas sin aprobar y su aprobación');
$nueva('1234-58-LE26', 'Servicio con propuesta', $lejano);
$lid3 = licitacionDeOferta($cebra['id'], '1234-58-LE26')['id'];
guardarItemOferta($cebra['id'], $lid3, ['clase' => 'requisito', 'titulo' => 'Anexo de identificación', 'tipo' => 'administrativo', 'excluyente' => false], $autor);
guardarVersionPropuesta($cebra['id'], $lid3, 'tecnica', ['contenido' => 'Enfoque y metodología de la propuesta técnica.'], $autor);
$aP0 = auditarInadmisibilidad($cebra['id'], '1234-58-LE26');
check($aP0['estado'] === 'revisar' && $tiene($aP0, 'propuesta_sin_aprobar'), 'una propuesta en borrador es un punto por revisar');
$prop = propuestaPorTipo($cebra['id'], $lid3, 'tecnica');
cambiarEstadoPropuesta($cebra['id'], $prop['id'], 'en_revision', $autor);
cambiarEstadoPropuesta($cebra['id'], $prop['id'], 'aprobada', $autor, true);
$aP1 = auditarInadmisibilidad($cebra['id'], '1234-58-LE26');
check(!$tiene($aP1, 'propuesta_sin_aprobar') && $aP1['estado'] === 'admisible',
    'al aprobar la propuesta desaparece la causal y la carpeta queda admisible');

seccion('Plazo de cierre vencido (bloquea)');
$nueva('1234-59-LE26', 'Licitación ya cerrada', $vencido);
$lid4 = licitacionDeOferta($cebra['id'], '1234-59-LE26')['id'];
guardarItemOferta($cebra['id'], $lid4, ['clase' => 'requisito', 'titulo' => 'Anexo 1', 'tipo' => 'administrativo', 'excluyente' => false], $autor);
$aV = auditarInadmisibilidad($cebra['id'], '1234-59-LE26');
check($aV['estado'] === 'no_admisible' && $tiene($aV, 'cierre_vencido'), 'con el cierre vencido ya no se puede presentar (bloquea)');

seccion('Persistencia con trazabilidad en oferta_datos (audit_*)');
$g = auditarYGuardarInadmisibilidad($cebra['id'], '1234-57-LE26', $autor);
$oferta2 = ofertaDe($cebra['id'], $lid2);
check($oferta2['audit_estado'] === $g['estado'] && (int) $oferta2['audit_causales_total'] === count($g['causales']),
    'persiste estado y total de causales en oferta_datos');
check(!empty($oferta2['audit_regla_version']) && !empty($oferta2['audit_actualizado_at']),
    'persiste la versión de la regla y la fecha de cálculo');
$rec = auditoriaGuardada($oferta2);
check($rec !== null && $rec['estado'] === $g['estado'] && is_array($rec['inputs']) && isset($rec['inputs']['causales']),
    'auditoriaGuardada reconstruye el resultado desde la base, con sus inputs');

seccion('Resumen para el aviso de WhatsApp: prioriza las causales que bloquean');
$resumenAlerta = auditoriaResumenAlerta($aG2);
check($resumenAlerta['estado'] === 'no_admisible' && $resumenAlerta['bloqueos'] >= 1
    && in_array('La garantía de seriedad vence antes del cierre', $resumenAlerta['principales'], true),
    'el resumen del aviso trae el estado, los bloqueos y las causales que bloquean primero');

seccion('Forma pública para la API (sin item_id interno, con fuente por causal)');
$api = auditoriaParaApi($aG2);
check(isset($api['estado'], $api['causales'], $api['resumen']) && !array_key_exists('item_id', $api['causales'][0] ?? ['x' => 1])
    && isset($api['causales'][0]['fuente'], $api['causales'][0]['severidad']),
    'la forma API expone estado, causales con severidad y fuente, sin el item_id interno');

seccion('Aislamiento entre empresas');
$aOtra = auditarInadmisibilidad($otra['id'], '1234-56-LE26');
check($aOtra !== null && $tiene($aOtra, 'checklist_vacio'),
    'otra empresa audita la misma licitación pública pero sobre SU carpeta (vacía), distinta de la de Cebra');
auditarYGuardarInadmisibilidad($otra['id'], '1234-56-LE26', ['usuario_id' => null, 'api_key_id' => null, 'origen' => 'panel']);
auditarYGuardarInadmisibilidad($cebra['id'], '1234-56-LE26', $autor);
$ofertaOtra = ofertaDe($otra['id'], $lid);
$ofertaCebra = ofertaDe($cebra['id'], $lid);
check($ofertaOtra['account_id'] === $otra['id'] && $ofertaCebra['account_id'] === $cebra['id']
    && $ofertaOtra['audit_estado'] === 'revisar' && $ofertaCebra['audit_estado'] === 'admisible',
    'cada empresa guarda su propia auditoría sin pisar la de la otra (otra: revisar; Cebra: admisible)');

terminar();
