<?php
/**
 * Datos para la prueba de extremo a extremo del agente (agente-wa/test/comercial_e2e.test.mjs). Solo base de TESTS
 * (licitapp_mcp_test, la que fija _base.php): la vacía y deja empresas, personas y licitaciones ficticias.
 * Imprime un JSON con ids, números y códigos.
 */

ob_start();
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/comercial_wa.php';

limpiarBase();
$db = getDB();
$q = crearCuentaConPerfil('Constructora Quillay Andino SpA (ficticia)', perfilCebra());
$o = crearCuentaConPerfil('Otra constructora (ficticia)', perfilCebra());
$u = [
    'jon' => crearUsuario($q['id'], 'jon@quillay.test', 'Julián Contreras', 'admin'),
    'anaP' => crearUsuario($q['id'], 'ana.perez@quillay.test', 'Ana Pérez', 'admin'),
    'anaR' => crearUsuario($q['id'], 'ana.rojas@quillay.test', 'Ana Rojas', 'miembro'),
    'beto' => crearUsuario($q['id'], 'beto@quillay.test', 'Beto Lagos', 'miembro'),
    'zoe' => crearUsuario($o['id'], 'zoe@otra.test', 'Zoe Otra', 'admin'),
    'jairo' => crearUsuario($q['id'], 'jairo@quillay.test', 'Jairo Muñoz', 'miembro'),
    'cata' => crearUsuario($q['id'], 'catalina@quillay.test', 'Catalina Soto', 'miembro'),
];
$nums = ['jon' => '56900000001', 'anaP' => '56900000002', 'beto' => '56900000004', 'zoe' => '56900000005', 'jairo' => '56900000006'];
foreach ($nums as $k => $n) {
    $db->prepare('UPDATE usuarios SET whatsapp_phone = ?, whatsapp_activo = 1 WHERE id = ?')->execute([$n, $u[$k]['id']]);
    registrarConsentimientoWa($k === 'zoe' ? $o['id'] : $q['id'], $u[$k]['id'], $n, 'opt_in', 'test');
}
$autor = ['usuario_id' => $u['jon']['id'], 'api_key_id' => null, 'origen' => 'panel'];
$lic = [];
foreach ([['A', '2001-1-LE26', 'Construcción de empalmes Penco', '+10 days'], ['B', '2002-2-LP26', 'Mantención de luminarias Tomé', '+30 hours'],
          ['C', '2003-3-LR26', 'Reposición de veredas Lota', '+8 days'], ['D', '2004-4-LE26', 'Mejoramiento de plaza Lirquén', '+12 days'],
          ['E', '2005-5-LE26', 'Habilitación de sede vecinal Florida', '+14 days'], ['X', '2009-9-LE26', 'Obra ya cerrada', '-2 days']] as [$k, $cod, $nom, $cierre]) {
    $db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, descripcion, codigo_estado, estado, organismo_codigo, organismo_nombre, region, moneda, monto_estimado,
            fecha_publicacion, fecha_cierre, huella, fuente_ultima, ingested_at)
        VALUES (?, ?, 'Obras civiles y eléctricas menores.', 5, 'Publicada', '4494', 'I MUNICIPALIDAD DE PENCO', 'Región del Biobío', 'CLP', 20000000, NOW() - INTERVAL 3 DAY, ?, ?, 'api', NOW())")
        ->execute([$cod, $nom, date('Y-m-d H:i:s', strtotime($cierre)), 'h' . $k]);
    $lic[$k] = ['id' => (int) $db->lastInsertId(), 'codigo' => $cod];
}
ob_end_clean();
echo json_encode(['cuenta' => $q['id'], 'otra' => $o['id'], 'usuarios' => array_map(static fn ($x) => $x['id'], $u), 'numeros' => $nums, 'lic' => $lic]);
