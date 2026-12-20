<?php
/**
 * Viabilidad en 4 ejes (journey del oferente, paso 9): diagnóstico determinista técnica/económica/operativa/documental
 * con semáforo y Go/No-Go, su persistencia en oferta_datos con trazabilidad (inputs + versión de regla), el bloqueo por
 * excluyentes/plazo, el descarte por exclusión del perfil y el aislamiento entre empresas.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/viabilidad.php';

limpiarBase();
$db = getDB();

$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$otra = crearCuentaConPerfil('Otra agencia', perfilCebra());
$autor = ['usuario_id' => $ana['id'], 'api_key_id' => null, 'origen' => 'panel'];

$nueva = static function (string $codigo, string $nombre, float $monto, string $cierre, string $region = 'Región de Valparaíso') use ($db): void {
    $db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, organismo_codigo, organismo_nombre, region, moneda, monto_estimado,
            fecha_publicacion, fecha_cierre, huella, fuente_ultima, ingested_at)
        VALUES (?, ?, 5, 'Publicada', '5001', 'I MUNICIPALIDAD DE ALFA', ?, 'CLP', ?, NOW() - INTERVAL 3 DAY, ?, ?, 'api', NOW())")
        ->execute([$codigo, $nombre, $region, $monto, $cierre, 'h-' . $codigo]);
};
$lejano = date('Y-m-d 15:00:00', strtotime('+30 days'));
$inminente = date('Y-m-d 15:00:00', strtotime('+2 days'));

seccion('Diagnóstico base: una licitación afín, en rango y con holgura');
$nueva('1234-56-LE26', 'Campaña de difusión 2027', 30000000, $lejano);
$lid = licitacionDeOferta($cebra['id'], '1234-56-LE26')['id'];
$diag = diagnosticarViabilidad($cebra['id'], '1234-56-LE26');
check($diag !== null && $diag['ejes']['tecnica']['estado'] === 'verde', 'eje técnico favorable cuando el perfil coincide con fuerza');
check($diag['ejes']['economica']['estado'] === 'verde', 'eje económico favorable cuando el monto está en el tramo del perfil');
check($diag['ejes']['operativa']['estado'] === 'verde', 'eje operativo favorable sin restricción de región y con plazo holgado');
check($diag['ejes']['documental']['estado'] === 'amarillo', 'eje documental con reservas mientras no se cargan las bases');
check($diag['go'] === 'revisar', 'con un eje con reservas el Go/No-Go global es revisar');
check($diag['regla_version'] === VIABILIDAD_REGLA_VERSION, 'el diagnóstico declara la versión de la regla');
check(isset($diag['inputs']['afinidad_score'], $diag['inputs']['dias_al_cierre']) && is_array($diag['inputs']['ejes']),
    'los inputs guardan trazabilidad (score, días al cierre y señales por eje)');

seccion('Persistencia con trazabilidad en oferta_datos');
$g = guardarViabilidad($cebra['id'], $lid, $diag, $autor);
$oferta = ofertaDe($cebra['id'], $lid);
check($oferta['viab_go'] === 'revisar' && $oferta['viab_tecnica'] === 'verde' && $oferta['viab_documental'] === 'amarillo',
    'persiste el semáforo por eje y el Go/No-Go en oferta_datos');
check($oferta['viab_regla_version'] === VIABILIDAD_REGLA_VERSION && !empty($oferta['viab_actualizado_at']),
    'persiste la versión de la regla y la fecha de cálculo');
$rec = viabilidadGuardada($oferta);
check($rec !== null && $rec['go'] === 'revisar' && $rec['ejes']['tecnica']['estado'] === 'verde' && is_array($rec['inputs']),
    'viabilidadGuardada reconstruye el diagnóstico desde la base, con sus inputs');
check(decisionDe($cebra['id'], $lid)['seguimiento'] === 'interesa', 'guardar el diagnóstico deja la licitación en Seguimiento');
$fila = valor('SELECT COUNT(*) FROM actividad WHERE account_id = ? AND campo = ?', [$cebra['id'], 'viab_go']);
check((int) $fila === 1, 'el Go/No-Go queda en la bitácora cuando cambia');

seccion('Documental sube a favorable sin excluyentes pendientes; baja a crítico con excluyente y plazo corto');
guardarItemOferta($cebra['id'], $lid, ['clase' => 'requisito', 'titulo' => 'Formulario de identificación', 'tipo' => 'administrativo', 'excluyente' => false], $autor);
$diag2 = diagnosticarViabilidad($cebra['id'], '1234-56-LE26');
check($diag2['ejes']['documental']['estado'] === 'verde' && $diag2['go'] === 'go',
    'con requisitos cargados y sin excluyentes pendientes, documental favorable y Go global');
guardarItemOferta($cebra['id'], $lid, ['clase' => 'requisito', 'titulo' => 'Experiencia en 3 campañas', 'tipo' => 'tecnico', 'excluyente' => true], $autor);
$diag3 = diagnosticarViabilidad($cebra['id'], '1234-56-LE26');
check($diag3['ejes']['documental']['estado'] === 'amarillo' && $diag3['go'] === 'revisar',
    'un excluyente pendiente con plazo holgado deja documental con reservas');

$nueva('1234-57-LE26', 'Campaña de difusión urgente', 30000000, $inminente);
$lid2 = licitacionDeOferta($cebra['id'], '1234-57-LE26')['id'];
guardarItemOferta($cebra['id'], $lid2, ['clase' => 'requisito', 'titulo' => 'Garantía de seriedad', 'tipo' => 'garantia', 'excluyente' => true], $autor);
$diag4 = diagnosticarViabilidad($cebra['id'], '1234-57-LE26');
check($diag4['ejes']['documental']['estado'] === 'rojo' && $diag4['ejes']['operativa']['estado'] === 'amarillo' && $diag4['go'] === 'no_go',
    'un excluyente pendiente con el cierre cerca es crítico y fuerza No-Go');

seccion('Exclusión del perfil y monto fuera de rango');
$nueva('9000-1-LE26', 'Servicio de aseo de oficinas', 5000000, $lejano);
$diagExcl = diagnosticarViabilidad($cebra['id'], '9000-1-LE26');
check($diagExcl['ejes']['tecnica']['estado'] === 'rojo' && $diagExcl['go'] === 'no_go',
    'una licitación que cae en las exclusiones del perfil es técnicamente crítica (No-Go)');

$nueva('9000-2-LE26', 'Campaña de difusión nacional', 200000000, $lejano);
$diagMonto = diagnosticarViabilidad($cebra['id'], '9000-2-LE26');
check($diagMonto['ejes']['economica']['estado'] === 'rojo', 'un monto muy por encima del tramo del perfil es económicamente crítico');

seccion('Aislamiento entre empresas');
$g2 = diagnosticarYGuardarViabilidad($otra['id'], '1234-56-LE26', ['usuario_id' => null, 'api_key_id' => null, 'origen' => 'panel']);
check($g2 !== null, 'otra empresa puede diagnosticar la misma licitación pública');
$ofertaOtra = ofertaDe($otra['id'], $lid);
$ofertaCebra = ofertaDe($cebra['id'], $lid);
check(!empty($ofertaOtra['viab_go']) && $ofertaOtra['account_id'] === $otra['id'] && $ofertaCebra['account_id'] === $cebra['id'],
    'cada empresa guarda su propio diagnóstico sin pisar el de la otra');

terminar();
