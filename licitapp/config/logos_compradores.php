<?php
/** Identificación automática y caché de enlaces. Las imágenes viajan de Wikimedia al navegador. */
require_once __DIR__ . '/inteligencia.php';
require_once __DIR__ . '/api_auth.php';

class WikimediaNoDisponible extends RuntimeException
{
    public function __construct(public int $espera = 60) { parent::__construct('Wikimedia no disponible temporalmente'); }
}

function normalizarNombreLogo(string $nombre): string
{
    $nombre = normalizarTexto($nombre);
    // No eliminar "municipalidad": distingue una institución de una comuna.
    $nombre = preg_replace('/^(?:i|ilustre) (?=municipalidad\b)/u', '', $nombre) ?? $nombre;
    return trim($nombre);
}

/** Solo valores actuales; no usar afirmaciones obsoletas ni con fecha de término. */
function valoresWikidata(array $entidad, string $propiedad): array
{
    $normales = $preferidos = [];
    foreach ($entidad['claims'][$propiedad] ?? [] as $afirmacion) {
        if (($afirmacion['rank'] ?? '') === 'deprecated' || isset($afirmacion['qualifiers']['P582'])) continue;
        $v = $afirmacion['mainsnak']['datavalue']['value'] ?? null;
        if ($v === null) continue;
        $v = is_array($v) ? ($v['id'] ?? null) : $v;
        if ($v === null) continue;
        if (($afirmacion['rank'] ?? '') === 'preferred') $preferidos[] = $v;
        else $normales[] = $v;
    }
    return array_values(array_unique($preferidos ?: $normales));
}

/** Coincidencia exacta normalizada, país y descripción institucional. Nunca elegir por popularidad. */
function elegirEntidadLogo(string $nombre, array $entidades): ?array
{
    $buscado = normalizarNombreLogo($nombre);
    if (mb_strlen($buscado) < 5) return null;
    $tipo = tipoComprador($nombre);
    $reglas = [
        'universidad' => '/\b(universidad|universit\w*|centro de formacion tecnica|technical training)\b/',
        'municipio' => '/\b(municipalidad|municipality government|municipal government|city council|ayuntamiento)\b/',
        'salud' => '/\b(hospital\w*|salud|health|medical|medic\w*)\b/',
        'ministerio' => '/\b(ministerio|subsecretaria|ministry|government|gobierno)\b/',
        'educacion' => '/\b(educacion|education|escolar|infantil|kindergarten)\b/',
    ];
    $institucion = '/\b(universidad|universit\w*|municipalidad|hospital\w*|ministerio|ministry|subsecretaria|servicio|service|agencia|agency|institucion|institution|organismo|organizacion|organization|organisation|gobierno|government|empresa|company|corporacion|corporation|fundacion|foundation|banco|bank|consejo|council|instituto|institute|tribunal|court|ejercito|army|armada|navy|policia|police|military|militar|fuerza aerea)\b/';
    $coinciden = [];
    foreach ($entidades as $entidad) {
        if (!preg_match('/^Q[1-9][0-9]*$/', $entidad['id'] ?? '')) continue;
        $nombres = [];
        foreach ($entidad['labels'] ?? [] as $etiqueta) $nombres[] = $etiqueta['value'] ?? '';
        foreach ($entidad['aliases'] ?? [] as $alias) foreach ($alias as $etiqueta) $nombres[] = $etiqueta['value'] ?? '';
        if (!in_array($buscado, array_map('normalizarNombreLogo', $nombres), true)) continue;
        if (!in_array('Q298', array_merge(valoresWikidata($entidad, 'P17'), valoresWikidata($entidad, 'P1001')), true)) continue;
        if (array_intersect(['Q5', 'Q4167410', 'Q4167836'], valoresWikidata($entidad, 'P31'))) continue;
        $descripcion = normalizarTexto(implode(' ', array_column($entidad['descriptions'] ?? [], 'value')));
        if (preg_match('/\b(estacion|station|football|futbol|album|pelicula|film|disambiguation|desambiguacion)\b/', $descripcion)) continue;
        if (!preg_match($reglas[$tipo] ?? $institucion, $descripcion)) continue;
        $coinciden[$entidad['id']] = $entidad;
    }
    return count($coinciden) === 1 ? reset($coinciden) : null;
}

function urlImagenWikimedia(string $url): bool
{
    $p = parse_url($url);
    return is_array($p) && ($p['scheme'] ?? '') === 'https'
        && in_array($p['host'] ?? '', ['upload.wikimedia.org', 'thumb.wikimedia.org'], true)
        && !isset($p['user']) && !isset($p['pass']) && !isset($p['port'])
        && str_starts_with($p['path'] ?? '', '/wikipedia/commons/');
}

function textoCreditoWikimedia(string $texto): string
{
    return mb_substr(trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($texto), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? ''), 0, 2000);
}

/** Consulta JSON únicamente a dos hosts fijos; no sigue redirecciones ni descarga imágenes. */
function wikimediaJson(string $sitio, array $parametros): array
{
    $hosts = ['datos' => 'www.wikidata.org', 'imagenes' => 'commons.wikimedia.org'];
    if (!isset($hosts[$sitio])) throw new InvalidArgumentException('Sitio no permitido');
    $url = 'https://' . $hosts[$sitio] . '/w/api.php?' . http_build_query($parametros + ['format' => 'json', 'maxlag' => 5]);
    $ch = curl_init($url);
    $cuerpo = ''; $espera = 60;
    $contacto = preg_replace('/[\r\n()]/', '', (string) env('APP_URL', ''));
    curl_setopt_array($ch, [
        CURLOPT_USERAGENT => 'Licitador.app/1.0 (buyer logos; ' . $contacto . ')',
        CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_ENCODING => '',
        CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 7, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_WRITEFUNCTION => static function ($ch, string $parte) use (&$cuerpo): int {
            if (strlen($cuerpo) + strlen($parte) > 2000000) return 0;
            $cuerpo .= $parte; return strlen($parte);
        },
        CURLOPT_HEADERFUNCTION => static function ($ch, string $linea) use (&$espera): int {
            if (stripos($linea, 'Retry-After:') === 0) {
                $v = trim(substr($linea, 12));
                $espera = max(60, ctype_digit($v) ? (int) $v : (int) strtotime($v) - time());
            }
            return strlen($linea);
        },
    ]);
    $ok = curl_exec($ch); $codigo = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $json = json_decode($cuerpo, true);
    if (!$ok || $codigo !== 200 || !is_array($json) || isset($json['error'])) throw new WikimediaNoDisponible($espera);
    return $json;
}

function buscarLogoWikimedia(string $nombre, ?callable $pedir = null): ?array
{
    $pedir ??= 'wikimediaJson';
    $busqueda = $pedir('datos', ['action' => 'wbsearchentities', 'search' => normalizarNombreLogo($nombre),
        'language' => 'es', 'uselang' => 'es', 'type' => 'item', 'limit' => 8]);
    if (!isset($busqueda['search']) || !is_array($busqueda['search'])) throw new WikimediaNoDisponible();
    $ids = array_values(array_filter(array_column($busqueda['search'] ?? [], 'id'), static fn ($id) => is_string($id) && preg_match('/^Q[1-9][0-9]*$/', $id)));
    if (!$ids) return null;
    $datos = $pedir('datos', ['action' => 'wbgetentities', 'ids' => implode('|', array_slice($ids, 0, 8)),
        'props' => 'labels|aliases|descriptions|claims', 'languages' => 'es|en']);
    if (!isset($datos['entities']) || !is_array($datos['entities'])) throw new WikimediaNoDisponible();
    $entidad = elegirEntidadLogo($nombre, $datos['entities'] ?? []);
    if (!$entidad) return null;
    $archivos = array_values(array_filter(valoresWikidata($entidad, 'P154'), static fn ($v) => is_string($v)
        && strlen($v) <= 500 && preg_match('/\.(svg|png|jpe?g|webp)$/i', $v) && !str_contains($v, '|')));
    if (!$archivos) return null;
    $info = $pedir('imagenes', ['action' => 'query', 'formatversion' => 2, 'prop' => 'imageinfo',
        'titles' => implode('|', array_map(static fn ($f) => 'File:' . $f, array_slice($archivos, 0, 3))),
        'iiprop' => 'url|mime|extmetadata', 'iiurlwidth' => 160, 'iiextmetadatalanguage' => 'es',
        'iiextmetadatafilter' => 'Artist|Credit|LicenseShortName|LicenseUrl|AttributionRequired|UsageTerms']);
    if (!isset($info['query']['pages']) || !is_array($info['query']['pages'])) throw new WikimediaNoDisponible();
    foreach ($info['query']['pages'] ?? [] as $pagina) {
        if (($pagina['imagerepository'] ?? '') !== 'local' || isset($pagina['missing'])) continue;
        $imagen = $pagina['imageinfo'][0] ?? [];
        $url = $imagen['thumburl'] ?? $imagen['url'] ?? '';
        if (!is_string($url) || !urlImagenWikimedia($url)) continue;
        $meta = $imagen['extmetadata'] ?? [];
        $licencia = textoCreditoWikimedia($meta['LicenseShortName']['value'] ?? '');
        $autor = textoCreditoWikimedia($meta['Artist']['value'] ?? '');
        if ($licencia === '' || (($meta['AttributionRequired']['value'] ?? 'true') !== 'false' && $autor === '')) continue;
        $fuente = $imagen['descriptionurl'] ?? '';
        if (!str_starts_with($fuente, 'https://commons.wikimedia.org/wiki/File:')) continue;
        $licenciaUrl = $meta['LicenseUrl']['value'] ?? '';
        if (str_starts_with($licenciaUrl, '//')) $licenciaUrl = 'https:' . $licenciaUrl;
        if (str_starts_with($licenciaUrl, 'http://creativecommons.org/')) $licenciaUrl = 'https://' . substr($licenciaUrl, 7);
        if (!preg_match('#^https://(?:creativecommons\.org|www\.gnu\.org)/#', $licenciaUrl)) $licenciaUrl = $fuente;
        return ['url' => $url, 'entidad' => $entidad['id'], 'fuente' => $fuente, 'autor' => $autor,
            'credito' => textoCreditoWikimedia($meta['Credit']['value'] ?? ''), 'licencia' => $licencia, 'licencia_url' => $licenciaUrl,
            'nota' => preg_match('/previous|former|old version|versi[oó]n anterior|antigu[oa]/i', $pagina['title'] ?? '')
                ? 'Wikimedia identifica este archivo como una versión anterior.' : ''];
    }
    return null;
}

/** Obtiene el nombre exclusivamente del índice público local; nunca acepta nombres o URLs del cliente. */
function nombreCompradorLogo(string $codigo): ?string
{
    if (!preg_match('/^[A-Za-z0-9_-]{1,20}$/', $codigo)) return null;
    $db = getDB();
    foreach (['licitaciones', 'compras_agiles'] as $tabla) {
        $s = $db->prepare("SELECT MAX(organismo_nombre) FROM $tabla WHERE organismo_codigo = ?");
        $s->execute([$codigo]);
        $nombre = $s->fetchColumn();
        if (is_string($nombre) && trim($nombre) !== '') return $nombre;
    }
    return null;
}

/** Caché compartida de información pública: 30 días con logo, 7 sin resultado, 15 min ante fallos. */
function logoComprador(string $codigo, string $nombre, ?callable $pedir = null): ?array
{
    if (env('LOGOS_WIKIMEDIA', '1') === '0') return null;
    $db = getDB();
    $hash = hash('sha256', normalizarNombreLogo($nombre));
    $leer = static function () use ($db, $codigo, $hash): ?array {
        $s = $db->prepare('SELECT * FROM logos_compradores WHERE organismo_codigo = ? AND nombre_hash = ?');
        $s->execute([$codigo, $hash]); return $s->fetch() ?: null;
    };
    $cache = $leer();
    $previo = $cache && strtotime($cache['consultado_at']) > time() - 90 * 86400 ? (json_decode($cache['datos_json'] ?? 'null', true) ?: null) : null;
    if ($cache && strtotime($cache['reintentar_at']) > time()) return $previo;
    // Una búsqueda a la vez en toda la instalación; no bloquea otras páginas ni sesiones.
    $lock = 'logos-wikimedia:' . substr(hash('sha256', env('DB_NAME', 'licitapp_mcp')), 0, 20);
    if (!(int) $db->query('SELECT GET_LOCK(' . $db->quote($lock) . ', 0)')->fetchColumn()) return $previo;
    try {
        $cache = $leer();
        if ($cache && strtotime($cache['reintentar_at']) > time()) return json_decode($cache['datos_json'] ?? 'null', true) ?: null;
        $db->exec('INSERT IGNORE INTO wikimedia_control (id) VALUES (1)');
        if ($db->query('SELECT pausa_hasta > NOW() FROM wikimedia_control WHERE id = 1')->fetchColumn()) return $previo;
        if (!rateLimit('logos-wikimedia-busquedas', 20, 60)) return $previo;
        try {
            $logo = buscarLogoWikimedia($nombre, $pedir);
            $estado = $logo ? 'encontrado' : 'sin_logo'; $ttl = ($logo ? 30 : 7) * 86400;
        } catch (WikimediaNoDisponible $e) {
            $logo = $previo; $estado = 'temporal'; $ttl = max(900, $e->espera);
            $db->prepare('UPDATE wikimedia_control SET pausa_hasta = ? WHERE id = 1')->execute([date('Y-m-d H:i:s', time() + $e->espera)]);
        }
        $db->prepare('INSERT INTO logos_compradores (organismo_codigo, nombre_hash, estado, datos_json, consultado_at, reintentar_at)
            VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE nombre_hash=VALUES(nombre_hash), estado=VALUES(estado),
            datos_json=VALUES(datos_json), consultado_at=VALUES(consultado_at), reintentar_at=VALUES(reintentar_at)')
            ->execute([$codigo, $hash, $estado, $logo ? codificarJson($logo) : null,
                $estado === 'temporal' && $cache ? $cache['consultado_at'] : date('Y-m-d H:i:s'), date('Y-m-d H:i:s', time() + $ttl)]);
        return $logo;
    } finally { $db->query('SELECT RELEASE_LOCK(' . $db->quote($lock) . ')'); }
}
