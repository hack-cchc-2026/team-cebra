<?php
/** Accesos públicos de Mercado Público. Nunca usa tickets, cookies ni datos de una empresa. */

const RECURSOS_MERCADO_PUBLICO = [
    'adjuntos' => ['id' => 'imgAdjuntos', 'ruta' => '/Procurement/Modules/Attachment/ViewAttachment.aspx', 'titulo' => 'Bases y adjuntos'],
    'preguntas' => ['id' => 'imgPreguntasLicitacion', 'ruta' => '/Foros/Modules/FNormal/PopUps/PublicView.aspx', 'titulo' => 'Preguntas y respuestas'],
    'historial' => ['id' => 'imgHistorial', 'ruta' => '/procurement/modules/rfb/showhistory.aspx', 'titulo' => 'Historial oficial'],
];

function urlFichaOficial(string $codigo): string
{
    if (!preg_match('/^[A-Z0-9][A-Z0-9\-]{2,39}$/D', $codigo)) {
        throw new InvalidArgumentException('Código inválido');
    }
    return 'https://www.mercadopublico.cl/Procurement/Modules/RFB/DetailsAcquisition.aspx?idlicitacion=' . rawurlencode($codigo);
}

/** Solo acepta el destino público conocido de cada recurso, sin redirecciones arbitrarias. */
function validarUrlRecursoOficial(string $url, string $recurso): ?string
{
    $ruta = RECURSOS_MERCADO_PUBLICO[$recurso]['ruta'] ?? null;
    return $ruta ? validarUrlOficialEnRuta($url, $ruta) : null;
}

function validarUrlOficialEnRuta(string $url, string $ruta): ?string
{
    if (strlen($url) > 4096 || preg_match('/[\x00-\x20\x7f\\\\]|%0[ad]/i', $url)) {
        return null;
    }
    if (str_starts_with($url, '../Attachment/')) {
        $url = 'https://www.mercadopublico.cl/Procurement/Modules/' . substr($url, 3);
    } elseif (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
        $url = 'https://www.mercadopublico.cl' . $url;
    }
    $p = parse_url($url);
    if (!$p || ($p['scheme'] ?? '') !== 'https' || ($p['host'] ?? '') !== 'www.mercadopublico.cl'
        || isset($p['user']) || isset($p['pass']) || isset($p['port']) || isset($p['fragment'])
        || strcasecmp($p['path'] ?? '', $ruta) !== 0 || empty($p['query'])) {
        return null;
    }
    return $url;
}

/** Lee únicamente enlaces habilitados de la ficha correspondiente; nunca ejecuta su JavaScript. */
function extraerRecursoOficial(string $html, string $codigo, string $recurso): ?string
{
    $config = RECURSOS_MERCADO_PUBLICO[$recurso] ?? null;
    if (!$config || $html === '' || strlen($html) > 2 * 1024 * 1024) {
        return null;
    }
    $previo = libxml_use_internal_errors(true);
    try {
        $doc = new DOMDocument();
        if (!$doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET)) {
            return null;
        }
        if (trim($doc->getElementById('lblNumLicitacion')?->textContent ?? '') !== $codigo) {
            return null;
        }
        $nodo = $doc->getElementById($config['id']);
        if (!$nodo) {
            return null;
        }
        for ($padre = $nodo; $padre instanceof DOMElement; $padre = $padre->parentNode) {
            if ($padre->hasAttribute('disabled') || $padre->hasAttribute('hidden')
                || $padre->getAttribute('aria-disabled') === 'true'
                || preg_match('/(?:display\s*:\s*none|visibility\s*:\s*hidden)/i', $padre->getAttribute('style'))) {
                return null;
            }
        }
        $url = $nodo->getAttribute('href');
        if ($url === '' && preg_match('/(?:^|\s)(?:window\.)?open\(\s*([\'"])([^\'"]+)\1\s*,/', $nodo->getAttribute('onclick'), $m)) {
            $url = $m[2];
        }
        return validarUrlRecursoOficial($url, $recurso);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previo);
    }
}

/** Consulta solo al pulsar un acceso. Admite un salto a la misma ficha (código → qs cifrado). */
function consultarRecursoOficial(string $codigo, string $recurso): ?string
{
    $url = urlFichaOficial($codigo);
    if (!isset(RECURSOS_MERCADO_PUBLICO[$recurso])) {
        return null;
    }
    $limite = microtime(true) + 7;
    for ($intento = 0; $intento < 2; $intento++) {
        $restante = (int) floor(($limite - microtime(true)) * 1000);
        if ($restante <= 0) {
            return null;
        }
        $html = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT_MS => min(3000, $restante),
            CURLOPT_TIMEOUT_MS => $restante,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'Licitapp/1.0 (enlaces publicos)',
            CURLOPT_WRITEFUNCTION => static function ($ch, string $parte) use (&$html): int {
                if (strlen($html) + strlen($parte) > 2 * 1024 * 1024) {
                    return 0;
                }
                $html .= $parte;
                return strlen($parte);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $redireccion = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        curl_close($ch);
        if ($ok === false) {
            return null;
        }
        if ($status === 200) {
            return extraerRecursoOficial($html, $codigo, $recurso);
        }
        $url = validarUrlOficialEnRuta($redireccion, '/Procurement/Modules/RFB/DetailsAcquisition.aspx');
        if (!in_array($status, [301, 302, 303, 307, 308], true) || $url === null) {
            return null;
        }
    }
    return null;
}
