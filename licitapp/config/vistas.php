<?php
/**
 * Armazón y piezas visuales del panel: barra superior con buscador, menú lateral
 * que se contrae e íconos new-icos. Base en panel.css; diseño compartido en modulos.css.
 * Añadir una sección es añadir una entrada a NAV_PANEL.
 *
 *   shellInicio('oportunidades', 'Oportunidades', $usuario);
 *   ... contenido ...
 *   shellFin();
 */

require_once __DIR__ . '/compra_agil.php';
require_once __DIR__ . '/actualizaciones.php';
require_once __DIR__ . '/plataforma.php';

const NAV_PANEL = [
    'oportunidades' => ['Oportunidades', 'panel/oportunidades.php', 'radar', false],
    'buscar' => ['Buscar', 'panel/buscar.php', 'lupa', false],
    'licitaciones_privadas' => ['Licitaciones privadas', 'panel/licitaciones_privadas.php', 'candado', true],
    'invitaciones' => ['Invitaciones privadas', 'panel/invitaciones_privadas.php', 'candado', false],
    'seguimiento' => ['Seguimiento', 'panel/seguimiento.php', 'tablero', false],
    'tareas' => ['Tareas', 'panel/tareas.php', 'checklist', false],
    'cuentas' => ['Cuentas objetivo', 'panel/cuentas_objetivo.php', 'objetivo', false],
    // Tu mercado reúne Panorama (Resumen), Dónde competir y Precios para ganar como pestañas de una sola página.
    'mercado' => ['Tu mercado', 'panel/mercado.php', 'porcentaje', false],
    'compradores' => ['Compradores', 'panel/compradores.php', 'edificio', false],
    'competidores' => ['Competidores', 'panel/competidores.php', 'barras', false],
    'vencimientos' => ['Contratos por vencer', 'panel/vencimientos.php', 'calendario', false],
    'perfil' => ['Perfil de empresa', 'panel/perfil.php', 'perfil', false],
    'contexto' => ['Contexto de la empresa', 'panel/contexto_empresa.php', 'empresa', false],
    'alertas' => ['Alertas', 'panel/alertas.php', 'campana', false],
    'conexion' => ['Integración con Claude', 'panel/conexion.php', 'enchufe', false],
    'agente_wa' => ['Agente de WhatsApp', 'panel/agente_wa.php', 'rayo', true],
    'usuarios' => ['Usuarios', 'panel/usuarios.php', 'usuarios', true],
    'cuenta' => ['Mi cuenta', 'panel/cuenta.php', 'cuenta', false],
    // Entrada del menú a las pestañas de PESTANAS_CONFIGURACION (abre la primera).
    'configuracion' => ['Configuración', 'panel/perfil.php', 'perfil', false],
    // 'plataforma': solo el administrador de la plataforma (usuarios.es_superadmin), en su espacio aparte.
    'plataforma' => ['Resumen', 'panel/plataforma.php', 'panel', 'plataforma'],
    'empresas' => ['Empresas', 'panel/empresas.php', 'empresa', 'plataforma'],
    'sistema' => ['Datos y actualización', 'panel/sistema.php', 'historial', 'plataforma'],
    'ajustes_plataforma' => ['Registro y ajustes', 'panel/ajustes_plataforma.php', 'perfil', 'plataforma'],
];

/** Agrupación por tarea; las rutas y permisos siguen definidos en NAV_PANEL. */
const GRUPOS_NAV_PANEL = [
    'descubrir' => ['Descubrir', ['oportunidades', 'buscar', 'invitaciones']],
    'gestionar' => ['Gestionar', ['seguimiento']],
    // Sin título: Configuración va sola al pie del menú; sus secciones son pestañas de una misma página.
    'configurar' => ['', ['configuracion']],
];

/**
 * Navegación de una cuenta demandante (accounts.tipo = 'demandante'): publica licitaciones privadas, no busca ni
 * oferta en las públicas. Fase 1 es un enrutado mínimo, no el panel demandante completo (eso es Fase 2): prioriza
 * "Mis licitaciones privadas" y deja fuera las secciones de búsqueda/oferta/mercado de públicas, que no le sirven.
 * La configuración (perfil, agente de WhatsApp, usuarios, mi cuenta) sigue disponible.
 */
const GRUPOS_NAV_DEMANDANTE = [
    'publicar' => ['Mis licitaciones', ['licitaciones_privadas']],
    'configurar' => ['', ['configuracion']],
];

/** Pestañas de Configuración: las de la empresa y, aparte, Mi cuenta (lo personal). Rutas y permisos en NAV_PANEL. */
const PESTANAS_CONFIGURACION = ['perfil', 'contexto', 'alertas', 'conexion', 'agente_wa', 'usuarios', 'cuenta'];

/**
 * Menú de la administración de la plataforma: un espacio aparte del panel de la empresa, con su barra y su resumen.
 * El superadministrador entra con el botón "Administración" de la barra superior y vuelve con "Volver al panel".
 */
const GRUPOS_NAV_PLATAFORMA = [
    'plataforma_inicio' => ['Administración', ['plataforma']],
    'plataforma_clientes' => ['Clientes', ['empresas']],
    'plataforma_operacion' => ['Operación', ['sistema', 'ajustes_plataforma']],
];

/** Códigos de new-icos (Streamline/IcoMoon), la misma fuente de la referencia visual suministrada. */
const ICONOS = [
    'menu' => 'bcbf', // menu-hamburguesa
    'panel' => 'bbf2', // brouser
    'abajo' => 'bc91', // down-line
    'radar' => 'e902', // Graph-Stats-Circle
    'tablero' => 'b923', // Workflow-Data-Table-Edit
    'lupa' => 'b911', // search
    'perfil' => 'bba3', // ajustes
    'campana' => 'b93b', // alarm-bell-ring-1
    'enchufe' => 'bbf0', // cable-link
    'usuarios' => 'badb', // clientes
    'salir' => 'b943', // logout-1-1
    'externo' => 'b926', // Share-External-Link-1
    'si' => 'bc70', // check
    'no' => 'bc6b', // no-sign-light
    'reloj' => 'b944', // time-clock-circle
    'edificio' => 'b95d', // saving-bank-1
    'mapa' => 'b9a8', // Maps-Pin-1
    'nuevo' => 'b99b', // rating-star-1
    'objetivo' => 'bb08', // objetivo
    'pendiente' => 'b913', // Task-List-Star
    'flecha' => 'bc93', // right-line
    'atras' => 'bc92', // left-line
    'info' => 'b931', // Information-Circle
    'cuenta' => 'b908', // Single-Neutral-Circle
    'descargar' => 'b92b', // Download-Bottom
    'nota' => 'b92a', // File-Paper-Document
    'trofeo' => 'bbcf', // medalla
    'calendario' => 'b937', // Calendar-3
    'arrastrar' => 'bcbd', // puntos-vertical
    'checklist' => 'b93a', // task-checklist-check-1
    'candado' => 'b934', // lock-1
    'mas' => 'bc6d', // plus-sign-light
    'rayo' => 'b93f', // flash-1
    'dinero' => 'b947', // Accounting-Bills-1
    'porcentaje' => 'bb26', // porciento
    'escudo' => 'b9cf', // Protection-Shield-5
    'historial' => 'bb36', // historial
    'error' => 'b93e', // alert-circle-1
    'ok' => 'bc6a', // ok-sign-light
    'alerta' => 'b924', // Road-Sign-Warning
    'empresa' => 'bac3', // edificio
    'seguir' => 'bacf', // add-user
    'opciones' => 'bcbd', // puntos-vertical
    'copiar' => 'b9db', // Copy-2
    'web' => 'bb2c', // web
    'barras' => 'bb48', // grafico-barras
    'tabla' => 'e901', // Data-File-Graph
    'check' => 'bc70', // check
];

/** Un glifo real evita depender de ligaduras y de la capitalización del texto. */
function icono(string $nombre, int $tam = 20): string
{
    return '<span class="ico" style="font-size:' . $tam . 'px" aria-hidden="true">&#x' . (ICONOS[$nombre] ?? ICONOS['info']) . ';</span>';
}

/**
 * Logotipos aprobados, sin alterar el arte original: blanco transparente para las cabeceras azules;
 * $color = true usa la versión oscura sobre el fondo claro del login y del registro.
 */
function logoLicitador(bool $color = false): string
{
    $archivo = $color ? 'licitadorapp-logo-aprobado.png' : 'licitadorapp-logo-blanco-aprobado-v2.png';
    return '<span class="marca-logo"><img src="' . e(versionAsset($archivo))
        . '" alt="Licitadorapp" width="2172" height="724" fetchpriority="high"></span>';
}

function versionAsset(string $archivo): string
{
    $ruta = dirname(__DIR__) . '/public/assets/' . $archivo;
    return url('assets/' . $archivo) . '?v=' . (is_file($ruta) ? filemtime($ruta) : '1');
}

/** Estado de los datos para la tarjeta del riel: frescura y carga pendiente, en palabras simples. */
function estadoDatos(): array
{
    $db = getDB();
    // Dos consultas con índice (estado y cierre; fecha de refresco): con el histórico, recorrer la tabla tarda segundos.
    // "Datos al día" habla del índice público de ChileCompra: las privadas de cada cuenta no entran aquí.
    $abiertas = (int) $db->query('SELECT COUNT(*) FROM licitaciones l WHERE ' . SQL_ACTIVA . ' AND ' . SQL_LICITACIONES_PUBLICAS)->fetchColumn();
    $fila = ['refresco' => $db->query("SELECT MAX(refreshed_at) FROM licitaciones WHERE origen = 'chilecompra'")->fetchColumn() ?: null];
    $cola = (int) $db->query("SELECT COUNT(*) FROM trabajos WHERE tipo = 'detalle' AND estado = 'pendiente'")->fetchColumn();
    $horas = $fila['refresco'] ? (time() - strtotime($fila['refresco'])) / 3600 : null;
    if ($horas === null) {
        return ['clase' => 'mal', 'titulo' => 'Sin datos de la API', 'detalle' => 'Aún no hay licitaciones abiertas cargadas.', 'refresco' => null];
    }
    if ($cola > 0) {
        return ['clase' => 'alerta', 'titulo' => 'Cargando licitaciones', 'detalle' => number_format($abiertas, 0, ',', '.') . ' abiertas listas · '
            . number_format($cola, 0, ',', '.') . ' por cargar (se completa de noche)', 'refresco' => $fila['refresco'], 'abiertas' => $abiertas, 'cola' => $cola];
    }
    return ['clase' => $horas > 30 ? 'mal' : '', 'titulo' => $horas > 30 ? 'Datos desactualizados' : 'Datos al día',
        'detalle' => number_format($abiertas, 0, ',', '.') . ' abiertas · actualizado ' . fechaCorta($fila['refresco']), 'refresco' => $fila['refresco']];
}

function porRevisar(int $accountId): int
{
    $perfil = cargarPerfil($accountId);
    $stmt = getDB()->prepare("SELECT COUNT(*) FROM oportunidades o JOIN licitaciones l ON l.id = o.licitacion_id
        LEFT JOIN decisiones d ON d.account_id = o.account_id AND d.licitacion_id = o.licitacion_id
        WHERE o.account_id = ? AND o.descartada = 0 AND o.score >= ? AND " . SQL_ACTIVA . "
          AND d.relevancia IS NULL AND COALESCE(d.seguimiento, 'nueva') <> 'descartada'");
    $stmt->execute([$accountId, (int) ($perfil['umbral'] ?? 50)]);
    return (int) $stmt->fetchColumn();
}

/** Compras Ágiles abiertas sobre el umbral que nadie ha decidido todavía (contador del menú). */
function porRevisarCompraAgil(int $accountId): int
{
    $perfil = cargarPerfil($accountId);
    $stmt = getDB()->prepare('SELECT COUNT(*) FROM oportunidades_ca o JOIN compras_agiles c ON c.id = o.compra_agil_id
        LEFT JOIN decisiones_ca d ON d.account_id = o.account_id AND d.compra_agil_id = o.compra_agil_id
        WHERE o.account_id = ? AND o.descartada = 0 AND o.score >= ? AND d.estado IS NULL AND ' . SQL_CA_ABIERTA);
    $stmt->execute([$accountId, (int) ($perfil['umbral'] ?? 50)]);
    return (int) $stmt->fetchColumn();
}

/**
 * Tipografía: Nunito Sans (Google Fonts, licencia SIL OFL), la misma de la referencia bancaria, en su versión variable de 300 a 800
 * (WOFF2), y Google Sans Code para código. La fuente de iconos new-icos se sirve localmente desde panel.css.
 */
function enlacesFuentes(): string
{
    return '<link rel="preconnect" href="https://fonts.googleapis.com">' . "\n"
        . '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n"
        . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Nunito+Sans:opsz,wght@6..12,300..800&family=Google+Sans+Code:wght@400..500&display=swap">' . "\n"
        . '<link rel="icon" href="' . e(versionAsset('favicon.svg')) . '" type="image/svg+xml">' . "\n";
}

/**
 * Ventana que muestra UNA vez una contraseña generada (usuario nuevo, empresa nueva o restablecida), con "Copiar".
 * $c = ['titulo', 'email', 'clave', 'texto'] guardado en la sesión antes de redirigir; null no dibuja nada.
 */
function modalClaveUnica(?array $c): string
{
    if ($c === null) {
        return '';
    }
    return '<dialog class="modal" id="modal-clave" aria-labelledby="clave-titulo" data-abrir-al-cargar><div class="modal-form">'
        . '<header class="modal-cab"><h2 id="clave-titulo">' . icono('ok', 20) . e($c['titulo']) . '</h2>'
        . '<button type="button" class="btn-icono" data-cerrar-modal aria-label="Cerrar">' . icono('no', 18) . '</button></header>'
        . '<p class="modal-ayuda"><strong>' . e($c['email']) . '</strong> · ' . e($c['texto']) . '</p>'
        . '<div class="clave-unica"><code id="clave-unica">' . e($c['clave']) . '</code><button type="button" class="btn chico" data-copiar="#clave-unica">'
        . icono('copiar', 15) . 'Copiar</button></div>'
        . '<footer class="modal-pie"><button type="button" class="btn primario" data-cerrar-modal>Listo, ya la copié</button></footer></div></dialog>';
}

/** Permiso de una sección de NAV_PANEL: false = todos, true = administradores de la empresa, 'plataforma' = superadmin. */
function puedeVerSeccion(array $usuario, bool|string $permiso): bool
{
    return match ($permiso) {
        'plataforma' => !empty($usuario['es_superadmin']),
        true => $usuario['rol'] === 'admin',
        default => true,
    };
}

/**
 * Cabecera común de las pestañas de Configuración: título de la pestaña ($titulo admite <b>), su descripción (texto),
 * acciones opcionales (HTML) y las pestañas visibles para el usuario; Mi cuenta va separada de las de la empresa.
 */
function cabeceraConfiguracion(string $seccion, array $usuario, string $titulo, string $descripcion, string $acciones = ''): string
{
    $html = '<div class="cabecera"><div><span class="eyebrow">CONFIGURACIÓN</span><h1>' . $titulo . '</h1><p>' . e($descripcion) . '</p></div>'
        . ($acciones !== '' ? '<div class="acciones">' . $acciones . '</div>' : '') . '</div>'
        . '<nav class="pestanas pestanas-config" aria-label="Configuración">';
    foreach (PESTANAS_CONFIGURACION as $clave) {
        [$rotulo, $ruta, $ico, $permiso] = NAV_PANEL[$clave];
        if (!puedeVerSeccion($usuario, $permiso)) {
            continue;
        }
        $html .= ($clave === 'cuenta' ? '<span class="pestanas-separador" aria-hidden="true"></span>' : '')
            . '<a href="' . e(url($ruta)) . '"' . ($clave === $seccion ? ' class="activa" aria-current="page"' : '') . '>' . icono($ico, 17) . e($rotulo) . '</a>';
    }
    return $html . '</nav>';
}

/** Tareas de la persona atrasadas o para hoy (contador de Tareas en el menú). 0 si la tabla aún no existe. */
function tareasVencidasUsuario(int $accountId, int $usuarioId): int
{
    try {
        $stmt = getDB()->prepare("SELECT COUNT(*) FROM tareas t LEFT JOIN cuentas_objetivo c ON c.id = t.cuenta_id
            WHERE t.account_id = ? AND t.responsable_id = ? AND t.estado = 'pendiente' AND t.fecha <= CURDATE() AND (t.cuenta_id IS NULL OR c.archivada_at IS NULL)");
        $stmt->execute([$accountId, $usuarioId]);
        return (int) $stmt->fetchColumn();
    } catch (PDOException) {
        return 0;
    }
}

/** Si la sección pertenece a la administración de la plataforma (se dibuja con su propio armazón). */
function esSeccionPlataforma(string $seccion): bool
{
    return (NAV_PANEL[$seccion][3] ?? false) === 'plataforma';
}

/*
 * Filtros de las listas (Buscar, Buscar Compras Ágiles y Oportunidades), con la misma estructura en todas:
 * una tarjeta con título y "Limpiar filtros", campos con el rótulo arriba en una fila, y debajo los estados como
 * pastillas con su contador. Los campos fuera del <form> se asocian con form="…" y data-enviar (panel.js envía el
 * formulario al cambiar una lista; un texto se envía con Enter).
 */

/** Tarjeta de filtros. $campos: HTML de cada campo; $limpiar: URL para quitar todos los filtros (null = sin enlace). */
function panelFiltros(array $campos, ?string $limpiar, string $titulo = 'Filtros de búsqueda', string $extra = ''): string
{
    return '<section class="panel-filtros" aria-label="' . e($titulo) . '"><div class="panel-filtros-cab"><h2>' . e($titulo) . '</h2>'
        . ($limpiar !== null ? '<a href="' . e($limpiar) . '">Limpiar filtros</a>' : '') . '</div>'
        . '<div class="panel-filtros-campos">' . implode('', $campos) . '</div>' . $extra . '</section>';
}

/** Lista rotulada. Marca el campo como activo si no está en su primera opción. $atributos: form, data-defecto, etc. */
function campoFiltro(string $nombre, string $rotulo, array $opciones, string $elegido, array $atributos = []): string
{
    $activo = $elegido !== '' && $elegido !== (string) array_key_first($opciones);
    $html = '<label class="filtro-campo' . ($activo ? ' activo' : '') . '"><span>' . e($rotulo) . '</span><select name="' . e($nombre) . '" data-enviar';
    foreach ($atributos as $k => $v) {
        $html .= ' ' . e($k) . '="' . e((string) $v) . '"';
    }
    $html .= '>';
    foreach ($opciones as $valor => $texto) {
        // Un arreglo es un grupo (<optgroup>): [rótulo del grupo => [valor => texto]], p. ej. comunas por provincia.
        if (is_array($texto)) {
            $html .= '<optgroup label="' . e((string) $valor) . '">';
            foreach ($texto as $v => $t) {
                $html .= '<option value="' . e((string) $v) . '"' . ((string) $v === $elegido ? ' selected' : '') . '>' . e($t) . '</option>';
            }
            $html .= '</optgroup>';
            continue;
        }
        $html .= '<option value="' . e((string) $valor) . '"' . ((string) $valor === $elegido ? ' selected' : '') . '>' . e($texto) . '</option>';
    }
    return $html . '</select></label>';
}

/** Texto rotulado con lupa (se envía con Enter). $tipo: search o date. */
function campoFiltroTexto(string $nombre, string $rotulo, string $valor, string $placeholder = '', array $atributos = [], string $tipo = 'search'): string
{
    $html = '<label class="filtro-campo filtro-texto' . ($valor !== '' ? ' activo' : '') . '"><span>' . e($rotulo) . '</span><span class="filtro-input">'
        . ($tipo === 'search' ? icono('lupa', 17) : '') . '<input type="' . e($tipo) . '" name="' . e($nombre) . '" value="' . e($valor) . '"'
        . ($placeholder !== '' ? ' placeholder="' . e($placeholder) . '"' : '') . ' enterkeyhint="search"';
    foreach ($atributos as $k => $v) {
        $html .= ' ' . e($k) . '="' . e((string) $v) . '"';
    }
    return $html . '></span></label>';
}

/**
 * Estados de una lista como pastillas con contador. $items: [clave => [rótulo, url, conteo|null]]; un conteo null
 * se muestra "…" (lo completa panel.js si la lista lo carga después). $extra: atributos del <nav>.
 */
function pestanasEstado(array $items, string $actual, string $aria, string $extra = '', string $claseExtra = ''): string
{
    $html = '<nav class="pestanas-estado' . ($claseExtra !== '' ? ' ' . e($claseExtra) : '') . '" aria-label="' . e($aria) . '"' . $extra . '>';
    foreach ($items as $clave => [$rotulo, $url, $conteo]) {
        $html .= '<a href="' . e($url) . '"' . ($clave === $actual ? ' class="activa" aria-current="true"' : '') . '>' . e($rotulo)
            . ' <span data-conteo="' . e($clave) . '">' . ($conteo === null ? '…' : number_format((int) $conteo, 0, ',', '.')) . '</span></a>';
    }
    return $html . '</nav>';
}

/** Iniciales para avatares: "Ana Pérez" → "AP". */
function inicialesNombre(string $nombre): string
{
    $partes = preg_split('/\s+/u', trim($nombre));
    return mb_strtoupper(mb_substr($partes[0] ?? '', 0, 1) . mb_substr($partes[1] ?? '', 0, 1));
}

/** Abre el armazón del panel. Las páginas de búsqueda pasan $buscadorGlobal = false: ya tienen el buscador grande. */
function shellInicio(string $seccion, string $titulo, array $usuario, bool $buscadorGlobal = true): void
{
    $iniciales = inicialesNombre($usuario['nombre']);
    $superadmin = !empty($usuario['es_superadmin']);
    // Administración de la plataforma: otro espacio, con su menú, su barra y sus pendientes; el panel de la empresa
    // ya no lleva esas secciones.
    $enPlataforma = $superadmin && esSeccionPlataforma($seccion);
    // Enrutado por tipo de cuenta (sql/037): la demandante publica licitaciones privadas y no ve las públicas.
    $esDemandante = ($usuario['tipo'] ?? 'ofertante') === 'demandante' && !$enPlataforma;
    // El buscador global de la barra consulta Mercado Público (licitaciones públicas): no le sirve a la demandante.
    if ($esDemandante) {
        $buscadorGlobal = false;
    }
    $grupos = $enPlataforma ? GRUPOS_NAV_PLATAFORMA : ($esDemandante ? GRUPOS_NAV_DEMANDANTE : GRUPOS_NAV_PANEL);
    // Oportunidades reúne licitaciones y Compras Ágiles: un solo contador de lo que falta revisar.
    $contadores = $enPlataforma ? pendientesPlataforma()
        : ['oportunidades' => porRevisar((int) $usuario['account_id']) + porRevisarCompraAgil((int) $usuario['account_id']),
        ];
    $inicio = url($enPlataforma ? 'panel/plataforma.php' : ($esDemandante ? 'panel/licitaciones_privadas.php' : 'panel/oportunidades.php'));
    $GLOBALS['en_plataforma'] = $enPlataforma;
    ?><!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(tokenCsrf()) ?>">
<meta name="theme-color" content="<?= $enPlataforma ? '#0b1a4d' : '#0067d8' ?>">
<title><?= e($titulo) ?> · <?= $enPlataforma ? 'Administración · ' : '' ?>Licitadorapp</title>
<?= enlacesFuentes() ?>
<link rel="stylesheet" href="<?= e(versionAsset('panel.css')) ?>">
<link rel="stylesheet" href="<?= e(versionAsset('estilos-referencias.css')) ?>">
<link rel="stylesheet" href="<?= e(versionAsset('logos-compradores.css')) ?>">
<link rel="stylesheet" href="<?= e(versionAsset('sidebar.css')) ?>">
<link rel="stylesheet" href="<?= e(versionAsset('header.css')) ?>">
<link rel="stylesheet" href="<?= e(versionAsset('modulos.css')) ?>">
<?php if (in_array($seccion, ['seguimiento', 'cuentas'], true)): ?><link rel="stylesheet" href="<?= e(versionAsset('pipeline.css')) ?>"><?php endif; ?>
<?php if ($seccion === 'seguimiento'): ?><link rel="stylesheet" href="<?= e(versionAsset('seguimiento.css')) ?>"><?php endif; ?>
<?php if (in_array($seccion, ['cuentas', 'conexion'], true)): ?><link rel="stylesheet" href="<?= e(versionAsset('cuentas.css')) ?>"><?php endif; ?>
<?php if (in_array($seccion, ['seguimiento', 'tareas', 'cuentas', 'conexion', 'contexto'], true)): ?><link rel="stylesheet" href="<?= e(versionAsset('ofertas.css')) ?>"><?php endif; ?>
<?php if ($superadmin): ?><link rel="stylesheet" href="<?= e(versionAsset('plataforma.css')) ?>"><?php endif; ?>
<script>document.documentElement.classList.add("con-js");try{if(localStorage.getItem("licitapp:riel")==="compacto")document.documentElement.classList.add("riel-compacto")}catch(e){}</script>
</head>
<body data-base="<?= e(url('panel/')) ?>" data-seccion="<?= e($seccion) ?>"<?= $enPlataforma ? ' class="modo-plataforma"' : '' ?>>
<a class="saltar" href="#contenido">Saltar al contenido</a>
<header class="barra">
  <div class="barra-izq">
    <button class="abrir-nav btn-icono" type="button" aria-label="Menú principal" aria-controls="navegacion" aria-expanded="true"><?= icono('menu', 24) ?></button>
    <a class="marca" href="<?= e($inicio) ?>" aria-label="Licitadorapp, <?= $enPlataforma ? 'resumen de la administración' : 'oportunidades' ?>"><?= logoLicitador() ?></a>
    <?php if ($enPlataforma): ?><span class="marca-modo"><?= icono('escudo', 15) ?>Administración</span><?php endif; ?>
  </div>
  <?php if ($enPlataforma): ?>
  <form class="busca-global busca-plataforma" action="<?= e(url('panel/empresas.php')) ?>" method="get" role="search" aria-label="Buscar empresas de la plataforma">
    <button class="busca-global-enviar btn-icono" type="submit" aria-label="Buscar"><?= icono('lupa', 22) ?></button>
    <input type="search" name="q" value="<?= e($seccion === 'empresas' ? (string) ($_GET['q'] ?? '') : '') ?>" placeholder="Buscar empresa o correo de un usuario"
      aria-label="Buscar empresa o correo de un usuario" autocomplete="off" enterkeyhint="search">
  </form>
  <?php elseif ($buscadorGlobal): ?>
  <form class="busca-global" action="<?= e(url('panel/buscar.php')) ?>" method="get" role="search" aria-label="Buscar en Mercado Público">
    <button class="busca-global-enviar btn-icono" type="submit" aria-label="Buscar"><?= icono('lupa', 22) ?></button>
    <input type="search" name="q" placeholder="Buscar licitaciones en Mercado Público" aria-label="Buscar licitaciones (atajo: tecla /)" aria-keyshortcuts="/ Control+K Meta+K"
      autocomplete="off" enterkeyhint="search" role="combobox" aria-expanded="false" aria-controls="busca-global-lista" aria-autocomplete="list" data-busqueda-global><kbd aria-hidden="true">/</kbd>
    <div class="busca-global-lista" id="busca-global-lista" role="listbox" aria-label="Sugerencias de búsqueda" hidden></div>
  </form>
  <?php endif; ?>
  <div class="barra-der">
    <?php if ($enPlataforma): ?>
    <a class="btn-plataforma volver" href="<?= e(url('panel/oportunidades.php')) ?>" data-tooltip="Volver al panel de <?= e($usuario['cuenta']) ?>"><?= icono('atras', 18) ?><span>Volver al panel</span></a>
    <?php else: ?>
    <?php if ($buscadorGlobal): ?><a class="btn-icono busca-global-movil" href="<?= e(url('panel/buscar.php')) ?>" aria-label="Buscar licitaciones"><?= icono('lupa', 24) ?></a><?php endif; ?>
    <?php if ($superadmin): ?><a class="btn-plataforma" href="<?= e(url('panel/plataforma.php')) ?>" data-tooltip="Empresas, registro y datos compartidos"><?= icono('escudo', 18) ?><span>Administración</span></a><?php endif; ?>
    <?php endif; ?>
    <details class="menu-usuario">
      <summary aria-label="Cuenta de <?= e($usuario['nombre']) ?>"><span class="avatar"><?= e($iniciales) ?></span></summary>
      <div class="menu">
        <div class="menu-cabecera">
          <div class="menu-identidad">
            <span class="avatar menu-avatar" aria-hidden="true"><?= e($iniciales) ?></span>
            <div class="menu-datos">
              <p class="menu-nombre"><?= e($usuario['nombre']) ?></p>
              <p class="menu-correo" title="<?= e($usuario['email']) ?>"><?= e($usuario['email']) ?></p>
            </div>
          </div>
          <div class="menu-organizacion">
            <?= icono('empresa', 18) ?>
            <span class="menu-empresa"><?= e($usuario['cuenta']) ?></span>
            <span class="menu-rol<?= $usuario['rol'] === 'admin' ? ' es-admin' : '' ?>"><?= $usuario['rol'] === 'admin' ? 'Administrador' : 'Miembro' ?></span>
          </div>
          <a class="menu-boton" href="<?= e(url('panel/cuenta.php')) ?>"><?= icono('cuenta', 18) ?><span>Administrar mi cuenta</span></a>
        </div>
        <form class="menu-salida" method="post" action="<?= e(url('logout.php')) ?>"><?= campoCsrf() ?><button class="menu-enlace" type="submit"><?= icono('salir', 20) ?><span>Cerrar sesión</span></button></form>
      </div>
    </details>
  </div>
</header>
<aside class="riel sidebar<?= $enPlataforma ? ' sidebar-plataforma' : '' ?>" id="navegacion" aria-label="<?= $enPlataforma ? 'Navegación de la administración' : 'Navegación principal' ?>" data-preferencia-nav="<?= (int) $usuario['account_id'] ?>:<?= (int) $usuario['id'] ?>">
  <div class="riel-cab">
    <button class="cerrar-nav btn-icono" type="button" aria-label="Cerrar menú"><?= icono('no', 24) ?></button>
  </div>
  <nav aria-label="<?= $enPlataforma ? 'Secciones de la administración' : 'Secciones' ?>">
    <?php foreach ($grupos as $grupo => [$nombreGrupo, $claves]):
        // Un grupo sin secciones visibles para este usuario (p. ej. Usuarios para un miembro) no se muestra.
        if (!array_filter($claves, static fn (string $c): bool => puedeVerSeccion($usuario, NAV_PANEL[$c][3]))) continue; ?>
    <?php if ($nombreGrupo === ''): // Sin título (Configuración): un ítem fijo al pie del menú, sin plegar. ?>
    <div class="sidebar-grupo sidebar-fijo" data-grupo-fijo="<?= e($grupo) ?>">
      <div class="nav-grupo-enlaces">
    <?php else: ?>
    <section class="sidebar-grupo" aria-labelledby="nav-<?= e($grupo) ?>" data-grupo-nav="<?= e($grupo) ?>">
      <h2 class="nav-grupo" id="nav-<?= e($grupo) ?>"><span class="nav-grupo-titulo"><?= e($nombreGrupo) ?></span><button class="nav-grupo-boton" type="button" aria-expanded="true" aria-controls="nav-enlaces-<?= e($grupo) ?>" hidden><span><?= e($nombreGrupo) ?></span><?= icono('abajo', 18) ?></button></h2>
      <div class="nav-grupo-enlaces" id="nav-enlaces-<?= e($grupo) ?>">
    <?php endif; ?>
      <?php foreach ($claves as $clave):
        [$rotulo, $ruta, $ico, $soloAdmin] = NAV_PANEL[$clave];
        if (!puedeVerSeccion($usuario, $soloAdmin)) continue;
        $contador = $contadores[$clave] ?? 0;
        $queFalta = number_format($contador, 0, ',', '.') . ($enPlataforma ? ' pendientes' : ($clave === 'tareas' ? ' atrasadas o para hoy' : ' por revisar'));
        $etiqueta = $rotulo . ($contador > 0 ? ', ' . $queFalta : '');
        // Configuración queda marcada en cualquiera de sus pestañas.
        $activo = $clave === $seccion || ($clave === 'configuracion' && in_array($seccion, PESTANAS_CONFIGURACION, true)); ?>
      <a href="<?= e(url($ruta)) ?>" aria-label="<?= e($etiqueta) ?>"<?= $activo ? ' class="activo" aria-current="page"' : '' ?>><?= icono($ico, 20) ?><span class="sidebar-rotulo"><?= e($rotulo) ?></span>
        <?php if ($contador > 0): ?><span class="contador" aria-hidden="true" data-compacto="<?= $contador > 9 ? '9+' : $contador ?>" title="<?= e($queFalta) ?>"><?= $contador > 99 ? '99+' : $contador ?></span><?php endif; ?></a>
      <?php endforeach; ?>
      </div>
    <?= $nombreGrupo === '' ? '</div>' : '</section>' ?>
    <?php endforeach; ?>
  </nav>
</aside>
<button class="nav-fondo" type="button" aria-label="Cerrar menú" tabindex="-1" hidden></button>
<div class="espacio">
  <main id="contenido" class="modulos" tabindex="-1">
  <?php foreach (tomarFlashes() as $f): ?>
    <div class="aviso <?= e($f['tipo']) ?>" role="status"><?= icono($f['tipo'] === 'error' ? 'error' : ($f['tipo'] === 'ok' ? 'ok' : 'info'), 20) ?><div><?= e($f['mensaje']) ?></div></div>
  <?php endforeach;
}

function shellFin(array $scripts = ['panel.js']): void
{
    if (!empty($GLOBALS['hay_logos_compradores'])) $scripts[] = 'logos-compradores.js';
    ?>
  </main>
  <footer class="pie"><?= empty($GLOBALS['en_plataforma']) ? 'Datos oficiales de la Dirección ChileCompra – Mercado Público. El puntaje mide afinidad con tu perfil, no probabilidad de adjudicación: revisa siempre las bases antes de ofertar.'
    : 'Administración de la plataforma: lo que cambies aquí afecta a todas las empresas. Datos oficiales de la Dirección ChileCompra – Mercado Público.' ?></footer>
</div>
<div id="toast" role="status" aria-live="polite"></div>
<?php foreach ($scripts as $s): ?>
<script src="<?= e(versionAsset($s)) ?>" defer></script>
<?php endforeach; ?>
</body>
</html>
<?php
}

/* ------------------------------------------------------------------ textos legibles */

/** No consulta red ni base de datos al renderizar. La imagen se resuelve después de cargar la página. */
function emblemaComprador(string $codigo, string $nombre, bool $grande = false): string
{
    $GLOBALS['hay_logos_compradores'] = true;
    return '<span class="logo-comprador ' . ($grande ? 'comprador-emblema' : 'logo-comprador-mini')
        . '" data-logo-comprador="' . e($codigo) . '" data-logo-nombre="' . e(nombrePropio($nombre)) . '" aria-hidden="true">'
        . '<span data-logo-respaldo>' . ($grande ? icono('edificio', 44) : e(mb_strtoupper(mb_substr(nombrePropio($nombre), 0, 1)))) . '</span></span>';
}

const SIGLAS_CONSERVAR = ['CRM', 'SEO', 'SEM', 'TI', 'TIC', 'TICS', 'RRSS', 'ONG', 'SLEP', 'APS', 'CESFAM', 'DAEM', 'DAS', 'UF', 'UTM',
    'LED', 'GPS', 'IVA', 'PDF', 'BTL', 'IMA', 'JUNJI', 'JUNAEB', 'SENCE', 'SERNATUR', 'CORFO', 'SII', 'MOP', 'MINSAL', 'FOSIS', 'INDAP',
    'SAG', 'PDI', 'FONASA', 'UNAP', 'UTA', 'USACH', 'DIDECO', 'OMIL', 'SAPU', 'SAR', 'HUB', 'QR', 'VIH', 'II', 'III', 'IV', 'VI', 'VII',
    'VIII', 'IX', 'XI', 'XII', 'XIV', 'XV', 'XVI', 'ERP', 'RRHH', 'SSMS', 'SSMO', 'SSMSO', 'MINEDUC', 'SEREMI', 'INE', 'CMF'];

/** True si el texto viene casi todo en mayúsculas (típico de ChileCompra). */
function esMayusculas(string $t): bool
{
    $letras = preg_replace('/[^\p{L}]/u', '', $t);
    return $letras !== '' && mb_strlen(preg_replace('/[^\p{Lu}]/u', '', $letras)) / mb_strlen($letras) > 0.7;
}

/** Títulos en MAYÚSCULAS → oración, conservando siglas conocidas y códigos con números. */
function tituloLegible(?string $t): string
{
    $t = trim((string) $t);
    if ($t === '' || !esMayusculas($t)) {
        return $t;
    }
    $salida = '';
    foreach (preg_split('/(\s+|\/)/u', $t, -1, PREG_SPLIT_DELIM_CAPTURE) as $p) {
        $limpia = preg_replace('/[^\p{L}\d.]/u', '', $p);
        $salida .= (in_array($limpia, SIGLAS_CONSERVAR, true) || preg_match('/\d/', $p)) ? $p : mb_strtolower($p);
    }
    return mb_strtoupper(mb_substr($salida, 0, 1)) . mb_substr($salida, 1);
}

/** Nombres de organismos en MAYÚSCULAS → Tipo Título ("I Municipalidad de Temuco"). */
function nombrePropio(?string $t): string
{
    $t = trim((string) $t);
    if ($t === '' || !esMayusculas($t)) {
        return $t;
    }
    $menores = ['de', 'del', 'la', 'las', 'los', 'el', 'y', 'e', 'en', 'para', 'por', 'a', 'al', 'con'];
    $palabras = preg_split('/\s+/u', mb_strtolower($t));
    foreach ($palabras as $i => $p) {
        $original = mb_strtoupper($p);
        if (in_array($original, SIGLAS_CONSERVAR, true) || preg_match('/^[ivx]+$/', $p)) {
            $palabras[$i] = $original;
        } elseif ($i === 0 || !in_array($p, $menores, true)) {
            $palabras[$i] = mb_strtoupper(mb_substr($p, 0, 1)) . mb_substr($p, 1);
        }
    }
    return sufijosSocietarios(implode(' ', $palabras));
}

/** Tipos de sociedad con su forma habitual: "S a" → "S.A.", "Spa"/"SPA" → "SpA", "Ltda" → "Ltda.", "Eirl" → "E.I.R.L.". */
function sufijosSocietarios(string $t): string
{
    $formas = [
        '/\bS\.?\s?A\.?$/iu' => 'S.A.',
        '/\bS\.?p\.?a\.?$/iu' => 'SpA',
        '/\bLtda\b\.?/iu' => 'Ltda.',
        '/\bE\.?\s?I\.?\s?R\.?\s?L\.?$/iu' => 'E.I.R.L.',
        '/\bCia\b\.?/iu' => 'Cía.',
    ];
    return preg_replace(array_keys($formas), array_values($formas), $t);
}

/** Palabras de una búsqueda que vale la pena resaltar (3 letras o más, sin palabras vacías). */
function palabrasBusqueda(string $q): array
{
    $palabras = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($q), -1, PREG_SPLIT_NO_EMPTY);
    return array_values(array_unique(array_filter(
        $palabras,
        static fn (string $p): bool => mb_strlen($p) >= 3 && !in_array($p, PALABRAS_VACIAS, true)
    )));
}

/** Expresión que encuentra las palabras como prefijo, sin distinguir tildes (igual que la búsqueda). */
function patronPalabras(array $palabras): ?string
{
    $variantes = ['a' => '[aáàä]', 'e' => '[eéèë]', 'i' => '[iíìï]', 'o' => '[oóòö]', 'u' => '[uúùü]', 'n' => '[nñ]'];
    $partes = [];
    foreach ($palabras as $p) {
        $base = str_replace(' ', '', normalizarTexto($p));
        if ($base !== '') {
            $partes[] = implode('', array_map(static fn (string $ch): string => $variantes[$ch] ?? preg_quote($ch, '/'), str_split($base)));
        }
    }
    return $partes ? '/(?<![\p{L}\p{N}])(?:' . implode('|', $partes) . ')[\p{L}\p{N}]*/iu' : null;
}

/** Texto escapado con las palabras buscadas marcadas con <mark>. */
function resaltar(string $texto, array $palabras): string
{
    $patron = patronPalabras($palabras);
    if ($patron === null) {
        return e($texto);
    }
    $salida = '';
    $cursor = 0;
    preg_match_all($patron, $texto, $encontradas, PREG_OFFSET_CAPTURE);
    foreach ($encontradas[0] as [$palabra, $pos]) {
        $salida .= e(substr($texto, $cursor, $pos - $cursor)) . '<mark>' . e($palabra) . '</mark>';
        $cursor = $pos + strlen($palabra);
    }
    return $salida . e(substr($texto, $cursor));
}

/** Fragmento de un texto largo, centrado en la primera palabra buscada si está más adelante. */
function fragmento(string $texto, array $palabras, int $largo = 230): string
{
    $texto = trim(preg_replace('/\s+/u', ' ', $texto));
    if (mb_strlen($texto) <= $largo) {
        return $texto;
    }
    $inicio = 0;
    $patron = patronPalabras($palabras);
    if ($patron !== null && preg_match($patron, $texto, $m, PREG_OFFSET_CAPTURE)) {
        $pos = mb_strlen(substr($texto, 0, $m[0][1]));
        $inicio = $pos > 90 ? $pos - 70 : 0;
    }
    $trozo = mb_substr($texto, $inicio, $largo);
    if ($inicio > 0) {
        $trozo = '…' . preg_replace('/^\S*\s/u', '', $trozo);
    }
    if ($inicio + $largo < mb_strlen($texto)) {
        $trozo = preg_replace('/\s\S*$/u', '', $trozo) . '…';
    }
    return $trozo;
}

function regionCorta(?string $r): string
{
    return trim(preg_replace('/^Regi[oó]n (de la |del |de |)/u', '', trim((string) $r)));
}

/** "hace 5 min", "hace 3 h", "hace 2 días" o la fecha (más de una semana). */
function haceCuanto(?string $fecha): string
{
    if (!$fecha) {
        return 'nunca';
    }
    $s = max(0, time() - strtotime($fecha));
    return match (true) {
        $s < 90 => 'recién',
        $s < 3600 => 'hace ' . (int) round($s / 60) . ' min',
        $s < 86400 => 'hace ' . (int) round($s / 3600) . ' h',
        $s < 7 * 86400 => 'hace ' . (int) floor($s / 86400) . ($s < 2 * 86400 ? ' día' : ' días'),
        default => 'el ' . fechaCorta($fecha, false),
    };
}

/** Estado de la actualización de datos en una línea: el paso en curso, lo que espera o cómo terminó la última. */
function textoActualizacion(array $e): string
{
    if ($e['abierta'] !== null) {
        $pasos = $e['abierta']['pasos'];
        if ($e['abierta']['estado'] === 'pendiente' || !$pasos) {
            return 'Actualización pedida: empieza en unos minutos.';
        }
        $claves = array_keys($pasos);
        $actual = array_search('en_curso', array_column($pasos, 'estado'), true);
        return $actual === false ? 'Actualizando…' : 'Actualizando (' . ($actual + 1) . ' de ' . count($claves) . '): ' . mb_strtolower($pasos[$claves[$actual]]['rotulo']) . '…';
    }
    $u = $e['ultima'];
    if ($u === null) {
        return 'Aún no hay actualizaciones registradas.';
    }
    return 'Última actualización ' . haceCuanto($u['fin_at'] ?? $u['solicitada_at']) . ($u['estado'] === 'con_errores' ? ' (con errores: revisa storage/logs)' : '') . '.';
}

/** Días completos que lleva algo en su etapa actual (null si no se sabe desde cuándo). */
function diasEnEtapa(?string $desde, ?int $ahora = null): ?int
{
    if (!$desde) {
        return null;
    }
    $ahora ??= time();
    // round y no floor: entre dos medianoches con cambio de horario de por medio no hay 24 h exactas por día.
    return max(0, (int) round((strtotime(date('Y-m-d', $ahora)) - strtotime(date('Y-m-d', strtotime($desde)))) / 86400));
}

/**
 * Indicador "días en la etapa" de los pipelines: "hoy", "1 día", "23 días". Con $limite, pasado ese plazo queda
 * marcado como sin avanzar (data-estancada). pipeline.js lo reinicia al mover y cuenta los marcados por columna.
 */
function diasEtapaHtml(?int $dias, ?int $limite = null): string
{
    if ($dias === null) {
        return '';
    }
    $estancada = $limite !== null && $dias > $limite;
    $texto = $dias === 0 ? 'hoy' : ($dias === 1 ? '1 día' : "$dias días");
    $titulo = ($dias === 0 ? 'Llegó hoy a esta etapa' : "$texto en esta etapa") . ($estancada ? " (más de $limite: revisa si avanza)" : '');
    return '<span class="dias-etapa" data-dias-etapa="' . $dias . '"' . ($limite !== null ? ' data-limite="' . $limite . '"' : '')
        . ($estancada ? ' data-estancada' : '') . ' title="' . e($titulo) . '">' . icono('historial', 13) . '<span>' . e($texto) . '</span></span>';
}

function fechaCorta(?string $fecha, bool $conHora = true): string
{
    if (!$fecha) {
        return 's/i';
    }
    $meses = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    $ts = strtotime($fecha);
    $txt = (int) date('j', $ts) . ' ' . $meses[(int) date('n', $ts) - 1] . ' ' . date('Y', $ts);
    return $conHora && date('H:i', $ts) !== '00:00' ? $txt . ' ' . date('H:i', $ts) : $txt;
}

function diasParaCierre(?string $fecha): ?int
{
    if (!$fecha) {
        return null;
    }
    return (int) round((strtotime(date('Y-m-d', strtotime($fecha))) - strtotime('today')) / 86400);
}

/** "cierra en 2 días", "cierra hoy 15:00", "cerró". */
function textoCierre(?string $fecha): string
{
    if (!$fecha) {
        return 'Cierre no informado';
    }
    $ts = strtotime($fecha);
    $sinHora = date('H:i:s', $ts) === '00:00:00';
    $dias = diasParaCierre($fecha);
    if ($dias < 0 || (!$sinHora && $ts < time())) {
        return 'Cerró el ' . fechaCorta($fecha);
    }
    $hora = $sinHora ? '' : ' a las ' . date('H:i', $ts);
    return match (true) {
        $dias === 0 => 'Cierra hoy' . $hora,
        $dias === 1 => 'Cierra mañana' . $hora,
        default => "Cierra en $dias días",
    };
}

/** Pastilla de cierre con color por urgencia: rojo ≤ 1 día, ámbar ≤ 3, neutra después. */
function pillCierre(?string $fecha): string
{
    $dias = diasParaCierre($fecha);
    $clase = $dias === null ? '' : ($dias <= 1 ? 'rojo' : ($dias <= 3 ? 'ambar' : ''));
    return '<span class="pill punto ' . $clase . '" title="' . e(fechaCorta($fecha)) . '">' . e(textoCierre($fecha)) . '</span>';
}

/** Monto compacto ("$15 M", "$850 mil") con el detalle completo aparte. */
function montoPartes(array $l): array
{
    $monto = $l['monto_estimado'] !== null ? (float) $l['monto_estimado'] : null;
    if ($monto === null) {
        $tramo = TRAMOS_UTM_POR_TIPO[$l['tipo'] ?? ''] ?? null;
        return ['corto' => 'Sin monto', 'detalle' => $tramo ? "Tipo {$l['tipo']}: {$tramo[0]}–" . ($tramo[1] ?? '∞') . ' UTM' : 'Monto no publicado'];
    }
    $clp = ($l['moneda'] ?? 'CLP') === 'CLP' ? $monto : montoEnClp($monto, $l['moneda']);
    if ($clp === null) {
        return ['corto' => number_format($monto, 0, ',', '.') . ' ' . $l['moneda'], 'detalle' => ''];
    }
    $corto = montoCorto($clp);
    $detalle = ($l['moneda'] ?? 'CLP') === 'CLP' ? '$' . number_format($monto, 0, ',', '.')
        : number_format($monto, 0, ',', '.') . ' ' . $l['moneda'] . ' ≈ $' . number_format($clp, 0, ',', '.');
    return ['corto' => $corto, 'detalle' => $detalle];
}

/** "$15 M", "$2,7 M", "$850 mil". */
function montoCorto(float $clp): string
{
    if ($clp < 1000) {
        return '$' . number_format(round($clp), 0, ',', '.');
    }
    return $clp >= 1_000_000
        ? '$' . ($clp >= 10_000_000 ? number_format($clp / 1_000_000, 0, ',', '.') : rtrim(rtrim(number_format($clp / 1_000_000, 1, ',', '.'), '0'), ',')) . ' M'
        : '$' . number_format(round($clp / 1000), 0, ',', '.') . ' mil';
}

function montoTexto(array $l): string
{
    $m = montoPartes($l);
    return $m['detalle'] ?: $m['corto'];
}

/* ------------------------------------------------------------------ afinidad */

function nivelAfinidad(int $score): string
{
    return $score >= 70 ? 'alta' : ($score >= 50 ? 'media' : 'baja');
}

function anillo(int $score): string
{
    return '<div class="anillo ' . nivelAfinidad($score) . '" style="--p:' . max(0, min(100, $score)) . '" role="img" aria-label="Afinidad ' . $score . ' de 100"><strong>' . $score . '</strong></div>';
}

/** Etiquetas de coincidencia a partir del desglose guardado ("✓ campaña comunicacional"). */
function chipsCoincidencias(array $servicios, int $max = 6): string
{
    $c = $servicios['coincidencias'] ?? null;
    if (!$c) {
        return '';
    }
    $chips = [];
    foreach (array_merge($c['nombre'] ?? [], $c['lineas'] ?? []) as $t) {
        $chips[] = '<span class="chip">' . icono('si', 13) . e($t) . '</span>';
    }
    foreach ($c['descripcion'] ?? [] as $t) {
        $chips[] = '<span class="chip debil" title="Solo aparece en la descripción: coincidencia débil">' . e($t) . '</span>';
    }
    foreach ($c['rubros'] ?? [] as $r) {
        $chips[] = '<span class="chip rubro" title="Rubro ' . e($r['codigo']) . '">' . e(tituloLegible((string) $r['nombre'])) . '</span>';
    }
    $extra = count($chips) - $max;
    return '<div class="chips">' . implode('', array_slice($chips, 0, $max)) . ($extra > 0 ? '<span class="chip debil">+' . $extra . '</span>' : '') . '</div>';
}

/** Explicación en lenguaje simple de por qué una licitación tiene su puntaje. */
function resumenAfinidad(array $a): string
{
    $s = $a['desglose']['servicios'];
    $c = $s['coincidencias'] ?? [];
    $fuerza = (int) round(100 * $s['puntos'] / max(1, $s['max']));
    if (!$a['coincide_servicios']) {
        return 'Ninguno de tus servicios ni rubros aparece en esta licitación.';
    }
    $donde = match (true) {
        !empty($c['nombre']) => 'en el título (' . implode(', ', $c['nombre']) . ')',
        !empty($c['lineas']) => 'en lo que piden comprar (' . implode(', ', $c['lineas']) . ')',
        !empty($c['descripcion']) => 'solo en la descripción (' . implode(', ', $c['descripcion']) . '), una coincidencia débil',
        default => 'solo por el rubro de lo que compran',
    };
    return "Tus servicios aparecen $donde. La coincidencia es del $fuerza %, así que región, sector, presupuesto y capacidades suman en esa misma proporción.";
}

/* ------------------------------------------------------------------ decisiones */

/** Controles de decisión (los maneja panel.js con fetch a accion.php). */
function controlesDecision(string $codigo, ?array $d): string
{
    $relevancia = $d['relevancia'] ?? null;
    $seguimiento = $d['seguimiento'] ?? 'nueva';
    ob_start(); ?>
    <div class="decision" data-codigo="<?= e($codigo) ?>">
      <button type="button" class="btn chico si" data-relevancia="relevante" aria-pressed="<?= $relevancia === 'relevante' ? 'true' : 'false' ?>" title="Es el tipo de licitación que nos interesa"><?= icono('si', 16) ?>Me sirve</button>
      <button type="button" class="btn chico no" data-relevancia="no_relevante" aria-pressed="<?= $relevancia === 'no_relevante' ? 'true' : 'false' ?>" title="No es para nosotros (se oculta y ayuda a calibrar)"><?= icono('no', 16) ?>No aplica</button>
      <span class="decision-motivo"<?= $relevancia === 'no_relevante' ? '' : ' hidden' ?>>
        <select data-campo="motivo" aria-label="¿Por qué no aplica?">
          <option value="">¿Por qué no aplica?</option>
          <?php foreach (MOTIVOS_NO_RELEVANTE as $clave => $rotulo): ?>
            <option value="<?= e($clave) ?>"<?= ($d['motivo'] ?? '') === $clave ? ' selected' : '' ?>><?= e($rotulo) ?></option>
          <?php endforeach; ?>
        </select>
      </span>
      <label>Estado
        <select data-campo="seguimiento">
          <?php foreach (SEGUIMIENTO as $clave => $rotulo): ?>
            <option value="<?= e($clave) ?>"<?= $seguimiento === $clave ? ' selected' : '' ?>><?= e($rotulo) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    </div>
    <?php
    return (string) ob_get_clean();
}

/* ------------------------------------------------------------------ guía de primeros pasos */

function pasosIniciales(array $u): array
{
    $db = getDB();
    $cuenta = (int) $u['account_id'];
    $consulta = static function (string $sql) use ($db, $cuenta): int {
        $stmt = $db->prepare($sql);
        $stmt->execute([$cuenta]);
        return (int) $stmt->fetchColumn();
    };
    $revisadas = $consulta("SELECT COUNT(*) FROM decisiones WHERE account_id = ? AND relevancia IS NOT NULL");
    return [
        ['hecho' => $consulta('SELECT COALESCE(MAX(version), 0) FROM perfiles WHERE account_id = ?') > 1, 'titulo' => 'Revisa tu perfil',
            'detalle' => 'Qué vendes, dónde y por cuánto.', 'url' => 'perfil.php'],
        ['hecho' => $revisadas >= 10, 'titulo' => 'Revisa 10 oportunidades', 'detalle' => "Marca Me sirve o No aplica ($revisadas de 10).", 'url' => 'oportunidades.php'],
        ['hecho' => $consulta('SELECT COUNT(*) FROM alertas_config WHERE account_id = ? AND (email_activo = 1 OR chat_activo = 1)') > 0,
            'titulo' => 'Activa alertas', 'detalle' => 'Correo diario o Google Chat.', 'url' => 'alertas.php'],
        ['hecho' => $consulta('SELECT COUNT(*) FROM api_keys WHERE account_id = ? AND last_used_at IS NOT NULL') > 0,
            'titulo' => 'Conecta Claude', 'detalle' => 'Pregúntale por tus oportunidades.', 'url' => 'conexion.php'],
        ['hecho' => $consulta('SELECT COUNT(*) FROM usuarios WHERE account_id = ? AND activo = 1') > 1,
            'titulo' => 'Suma a tu equipo', 'detalle' => 'Cada persona con su usuario.', 'url' => $u['rol'] === 'admin' ? 'usuarios.php' : null],
    ];
}

function guiaPrimerosPasos(array $u): string
{
    $guia = getDB()->prepare('SELECT guia_oculta FROM usuarios WHERE id = ?');
    $guia->execute([$u['id']]);
    if ((int) $guia->fetchColumn() === 1) {
        return '';
    }
    $pasos = pasosIniciales($u);
    $hechos = count(array_filter($pasos, static fn ($p) => $p['hecho']));
    if ($hechos === count($pasos)) {
        return '';
    }
    ob_start(); ?>
    <details class="guia"<?= $hechos === 0 ? ' open' : '' ?>>
      <summary class="guia-cab">
        <span class="guia-icono"><?= icono('nuevo', 20) ?></span><span class="guia-titulo"><strong>Prepara tu espacio</strong><small>Completa estos pasos para recibir mejores oportunidades.</small></span>
        <div class="barra-avance" title="<?= $hechos ?> de <?= count($pasos) ?>"><div style="width:<?= (int) round(100 * $hechos / count($pasos)) ?>%"></div></div>
        <span class="suave" style="font-size:13px"><?= $hechos ?> de <?= count($pasos) ?></span>
        <span class="guia-chevron"><?= icono('abajo', 18) ?></span>
      </summary>
      <div class="pasos">
        <?php foreach ($pasos as $p):
            $etiqueta = $p['url'] ? 'a href="' . e($p['url']) . '"' : 'div'; ?>
          <<?= $etiqueta ?> class="paso<?= $p['hecho'] ? ' hecho' : '' ?>">
            <span class="paso-marca"><?= icono('si', 14) ?></span>
            <strong><?= e($p['titulo']) ?></strong><small><?= e($p['detalle']) ?></small>
          </<?= $p['url'] ? 'a' : 'div' ?>>
        <?php endforeach; ?>
      </div>
      <form class="guia-ocultar" method="post" action="<?= e(url('panel/cuenta.php')) ?>"><?= campoCsrf() ?><input type="hidden" name="accion" value="ocultar_guia"><button class="btn chico texto" type="submit">No volver a mostrar esta guía</button></form>
    </details>
    <?php
    return (string) ob_get_clean();
}
