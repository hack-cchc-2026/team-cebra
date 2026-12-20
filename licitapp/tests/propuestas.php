<?php
/**
 * Propuestas de oferta versionadas y aprobadas (journey del oferente, paso 15): versiones sucesivas que NO se
 * sobrescriben, estados (borrador/en_revision/aprobada/descartada), aprobación explícita del oferente, trazabilidad
 * (autor, fecha, versión, insumos), deshacer de los cambios de estado y aislamiento entre empresas.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/propuestas.php';

limpiarBase();
$db = getDB();

$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$beto = crearUsuario($cebra['id'], 'beto@cebra.test', 'Beto Rojas', 'admin');
$otra = crearCuentaConPerfil('Otra agencia', perfilCebra());
$zoe = crearUsuario($otra['id'], 'zoe@otra.test', 'Zoe', 'admin');
$autor = ['usuario_id' => $ana['id'], 'api_key_id' => null, 'origen' => 'panel'];
$autorBeto = ['usuario_id' => $beto['id'], 'api_key_id' => null, 'origen' => 'panel'];
$autorClaude = ['usuario_id' => $ana['id'], 'api_key_id' => null, 'origen' => 'claude'];

$nueva = static function (string $codigo, string $nombre) use ($db): void {
    $db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, organismo_codigo, organismo_nombre, region, moneda, monto_estimado,
            fecha_publicacion, fecha_cierre, huella, fuente_ultima, ingested_at)
        VALUES (?, ?, 5, 'Publicada', '5001', 'I MUNICIPALIDAD DE ALFA', 'Región de Valparaíso', 'CLP', 30000000, NOW() - INTERVAL 3 DAY, NOW() + INTERVAL 20 DAY, ?, 'api', NOW())")
        ->execute([$codigo, $nombre, 'h-' . $codigo]);
};
$nueva('1234-56-LE26', 'Campaña de difusión 2027');
$lid = licitacionDeOferta($cebra['id'], '1234-56-LE26')['id'];

seccion('Primera versión crea la propuesta en borrador y la deja en Seguimiento');
$p = guardarVersionPropuesta($cebra['id'], $lid, 'tecnica', ['titulo' => 'Enfoque metodológico', 'contenido' => 'Primera redacción.',
    'insumos' => ['requisitos' => [1, 2], 'nota' => 'de las bases']], $autor);
check($p['tipo'] === 'tecnica' && $p['estado'] === 'borrador' && $p['version_actual'] === 1, 'la primera versión queda en borrador como v1');
check(decisionDe($cebra['id'], $lid)['seguimiento'] === 'interesa', 'trabajar una propuesta deja la licitación en Seguimiento');
$v1 = versionPropuesta($cebra['id'], $p['id'], 1);
check($v1['contenido'] === 'Primera redacción.' && is_array($v1['insumos']) && $v1['insumos']['nota'] === 'de las bases',
    'la versión guarda contenido e insumos (trazabilidad de dónde sale el borrador)');
check((int) $v1['autor_usuario_id'] === $ana['id'] && $v1['origen'] === 'panel', 'la versión guarda autor y origen');

seccion('Cada guardado agrega una versión: el historial NO se sobrescribe');
$p = guardarVersionPropuesta($cebra['id'], $lid, 'tecnica', ['titulo' => 'Enfoque metodológico v2', 'contenido' => 'Segunda redacción, más detalle.'], $autorBeto);
check($p['version_actual'] === 2, 'guardar otra vez sube a v2');
$hist = versionesPropuesta($cebra['id'], $p['id']);
check(count($hist) === 2, 'quedan las 2 versiones en el historial');
check(versionPropuesta($cebra['id'], $p['id'], 1)['contenido'] === 'Primera redacción.', 'la v1 original sigue intacta');
check((int) valor('SELECT COUNT(*) FROM oferta_propuesta_versiones WHERE propuesta_id = ?', [$p['id']]) === 2, 'hay 2 filas de versión en la base');

seccion('Flujo de estados y aprobación explícita del oferente');
check(!transicionPropuestaValida('borrador', 'aprobada'), 'no se puede aprobar directo desde borrador (hay que revisar antes)');
$ex = null;
try { cambiarEstadoPropuesta($cebra['id'], $p['id'], 'aprobada', $autor); } catch (InvalidArgumentException $e) { $ex = $e->getMessage(); }
check($ex !== null, 'aprobar desde borrador se rechaza');
$p = cambiarEstadoPropuesta($cebra['id'], $p['id'], 'en_revision', $autor);
check($p['estado'] === 'en_revision', 'borrador → en_revision');
$ex = null;
try { cambiarEstadoPropuesta($cebra['id'], $p['id'], 'aprobada', $autor, false); } catch (InvalidArgumentException $e) { $ex = $e->getMessage(); }
check($ex !== null && str_contains($ex, 'confirmación'), 'aprobar sin confirmación se rechaza y pide confirmar');
$p = cambiarEstadoPropuesta($cebra['id'], $p['id'], 'aprobada', $autorBeto, true);
check($p['estado'] === 'aprobada' && $p['version_aprobada'] === 2 && (int) $p['aprobada_por'] === $beto['id'] && $p['aprobada_at'] !== null,
    'con confirmación se aprueba, fijando la versión aprobada, quién aprobó y cuándo');

seccion('Editar tras aprobar crea versión nueva y REABRE a borrador (la aprobación era de un contenido concreto)');
$p = guardarVersionPropuesta($cebra['id'], $lid, 'tecnica', ['contenido' => 'Tercera redacción tras feedback.'], $autor);
check($p['version_actual'] === 3 && $p['estado'] === 'borrador' && $p['version_aprobada'] === null && $p['aprobada_por'] === null,
    'una versión nueva reabre la propuesta y limpia la aprobación');
check(versionPropuesta($cebra['id'], $p['id'], 2)['contenido'] === 'Segunda redacción, más detalle.', 'la versión que estaba aprobada sigue en el historial');

seccion('Descartar y reabrir');
$pEco = guardarVersionPropuesta($cebra['id'], $lid, 'economica', ['contenido' => 'Oferta económica inicial.'], $autor);
$pEco = cambiarEstadoPropuesta($cebra['id'], $pEco['id'], 'descartada', $autor);
check($pEco['estado'] === 'descartada', 'una propuesta se puede descartar');
$pEco = cambiarEstadoPropuesta($cebra['id'], $pEco['id'], 'borrador', $autor);
check($pEco['estado'] === 'borrador', 'una descartada se puede reabrir a borrador');

seccion('Bitácora y deshacer del cambio de estado');
$p = cambiarEstadoPropuesta($cebra['id'], $p['id'], 'en_revision', $autor);
$fila = $db->prepare("SELECT * FROM actividad WHERE account_id = ? AND entidad = 'propuesta' AND campo = 'estado' ORDER BY id DESC LIMIT 1");
$fila->execute([$cebra['id']]);
$act = $fila->fetch();
check($act !== false && sePuedeDeshacer($act), 'el cambio de estado de la propuesta se puede deshacer');
$texto = deshacerActividad($cebra['id'], (int) $act['id'], ['id' => $ana['id']]);
check(propuestaPorId($cebra['id'], $p['id'])['estado'] === 'borrador', 'deshacer devuelve la propuesta al estado anterior');
$versionAccion = $db->prepare("SELECT * FROM actividad WHERE account_id = ? AND entidad = 'propuesta' AND accion = 'version' ORDER BY id DESC LIMIT 1");
$versionAccion->execute([$cebra['id']]);
check(!sePuedeDeshacer($versionAccion->fetch()), 'la creación de una versión NO se puede deshacer (el historial es permanente)');

seccion('Vista para el agente/API con contenido e historial');
$api = propuestasParaApi($cebra['id'], $lid, true);
$tec = array_values(array_filter($api, static fn (array $x): bool => $x['tipo'] === 'tecnica'))[0];
check($tec['version_actual'] === 3 && isset($tec['contenido']) && is_array($tec['historial']) && count($tec['historial']) === 3,
    'propuestasParaApi expone estado, versión, contenido actual e historial');
check(count($api) === 2, 'devuelve solo las propuestas que existen (técnica y económica)');

seccion('Aislamiento entre empresas');
$pOtra = guardarVersionPropuesta($otra['id'], $lid, 'tecnica', ['contenido' => 'Propuesta de otra agencia.'], ['usuario_id' => $zoe['id'], 'api_key_id' => null, 'origen' => 'panel']);
check(count(propuestasDeOferta($otra['id'], $lid)) === 1, 'la otra empresa solo ve su propia propuesta');
check(propuestaPorId($cebra['id'], $pOtra['id']) === null, 'una empresa no puede leer la propuesta de otra por id');
check(propuestaPorTipo($cebra['id'], $lid, 'tecnica')['version_actual'] === 3, 'cada empresa conserva su propia versión de la misma licitación');

seccion('Validaciones');
$ex = null;
try { guardarVersionPropuesta($cebra['id'], $lid, 'inexistente', ['contenido' => 'x'], $autor); } catch (InvalidArgumentException $e) { $ex = $e->getMessage(); }
check($ex !== null, 'un tipo de propuesta desconocido se rechaza');
$ex = null;
try { guardarVersionPropuesta($cebra['id'], $lid, 'administrativa', ['contenido' => '', 'titulo' => ''], $autor); } catch (InvalidArgumentException $e) { $ex = $e->getMessage(); }
check($ex !== null, 'una propuesta sin título ni contenido se rechaza');

terminar();
