<?php
/** Pruebas sin red ni BD: destinos permitidos y cambios/indisponibilidad del portal externo. */
require __DIR__ . '/../config/fuentes_oficiales.php';
$checks = 0;
function comprobar(bool $ok, string $mensaje): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        fwrite(STDERR, "FALLO: $mensaje\n");
        exit(1);
    }
}
$codigo = '9993-8-LE26';
$base = '<span id="lblNumLicitacion">9993-8-LE26</span>';
$historial = '<input id="imgHistorial" href="/procurement/modules/rfb/showhistory.aspx?rbhcode=9714407&amp;rstType=-1&amp;qs=prueba+%2F==">';
$adjuntos = '<input id="imgAdjuntos" onclick="open(&#39;../Attachment/ViewAttachment.aspx?enc=prueba%2b%2f%3d&#39;,&#39;MercadoPublico&#39;);window.event.returnValue=false;">';
comprobar(str_ends_with(urlFichaOficial($codigo), 'idlicitacion=9993-8-LE26'), 'ficha estable por código');
foreach (['', '//malicioso', "AAA\r\n", 'AAA?url=https://evil.test', 'aaa', str_repeat('A', 41)] as $invalido) {
    try { urlFichaOficial($invalido); comprobar(false, 'código inválido aceptado'); }
    catch (InvalidArgumentException) { comprobar(true, 'código rechazado'); }
}
comprobar(extraerRecursoOficial($base . $adjuntos, $codigo, 'adjuntos') === 'https://www.mercadopublico.cl/Procurement/Modules/Attachment/ViewAttachment.aspx?enc=prueba%2b%2f%3d', 'adjuntos: conserva parámetro cifrado');
comprobar(extraerRecursoOficial($base . $historial, $codigo, 'historial') === 'https://www.mercadopublico.cl/procurement/modules/rfb/showhistory.aspx?rbhcode=9714407&rstType=-1&qs=prueba+%2F==', 'historial: decodifica HTML sin alterar query');
$preguntas = '<input id="imgPreguntasLicitacion" href="/Foros/Modules/FNormal/PopUps/PublicView.aspx?qs=prueba">';
comprobar(extraerRecursoOficial($base . $preguntas, $codigo, 'preguntas') !== null, 'foro habilitado');
foreach (['disabled="disabled"', 'disabled', 'hidden', 'aria-disabled="true"', 'style="display: none;"', 'style="visibility: hidden"'] as $atributo) {
    comprobar(extraerRecursoOficial($base . str_replace('<input', '<input ' . $atributo, $preguntas), $codigo, 'preguntas') === null, 'control deshabilitado/oculto');
    comprobar(extraerRecursoOficial($base . '<div ' . $atributo . '>' . $historial . '</div>', $codigo, 'historial') === null, 'contenedor deshabilitado/oculto');
}
comprobar(extraerRecursoOficial($base . $historial, 'OTRA-123', 'historial') === null, 'no abre información de otra licitación');
comprobar(extraerRecursoOficial('<h1>Inicia sesión</h1>' . $historial, $codigo, 'historial') === null, 'rechaza login, errores y respuestas sin identidad');
comprobar(extraerRecursoOficial($base, $codigo, 'adjuntos') === null, 'portal sin acceso');
comprobar(extraerRecursoOficial('', $codigo, 'adjuntos') === null, 'respuesta vacía');
comprobar(extraerRecursoOficial(str_repeat('x', 2 * 1024 * 1024 + 1), $codigo, 'adjuntos') === null, 'respuesta demasiado grande');
comprobar(extraerRecursoOficial($base . $historial, $codigo, 'inventado') === null, 'recurso desconocido');
$permitida = 'https://www.mercadopublico.cl/procurement/modules/rfb/showhistory.aspx?qs=ok';
comprobar(validarUrlRecursoOficial($permitida, 'historial') === $permitida, 'ruta absoluta conocida');
foreach ([
    'https://evil.test/procurement/modules/rfb/showhistory.aspx?qs=ok',
    'https://www.mercadopublico.cl.evil.test/procurement/modules/rfb/showhistory.aspx?qs=ok',
    '//evil.test/procurement/modules/rfb/showhistory.aspx?qs=ok',
    str_replace('https:', 'http:', $permitida),
    str_replace('https:', 'javascript:', $permitida),
    str_replace('https://', 'https://user@', $permitida),
    str_replace('.cl/', '.cl:443/', $permitida),
    str_replace('showhistory.aspx', 'otro.aspx', $permitida),
    str_replace('showhistory.aspx', '../rfb/showhistory.aspx', $permitida),
    str_replace('/procurement', '\\procurement', $permitida),
    $permitida . "\r\nLocation: https://evil.test", $permitida . '%0d%0aLocation:evil',
    $permitida . '#fragmento', $permitida . str_repeat('x', 4096),
    'file:///etc/passwd', '/procurement/modules/rfb/showhistory.aspx',
] as $url) {
    comprobar(validarUrlRecursoOficial($url, 'historial') === null, 'rechaza destino no permitido');
    $html = $base . '<input id="imgHistorial" href="' . htmlspecialchars($url, ENT_QUOTES) . '">';
    comprobar(extraerRecursoOficial($html, $codigo, 'historial') === null, 'parser no acepta destino no permitido');
}
comprobar(validarUrlRecursoOficial($permitida, 'adjuntos') === null, 'destino debe corresponder al recurso');
$rutaFicha = '/Procurement/Modules/RFB/DetailsAcquisition.aspx';
comprobar(validarUrlOficialEnRuta('https://www.mercadopublico.cl' . $rutaFicha . '?qs=prueba==', $rutaFicha) !== null, 'redirección al identificador oficial');
comprobar(validarUrlOficialEnRuta('https://evil.test' . $rutaFicha . '?qs=prueba==', $rutaFicha) === null, 'no sigue redirecciones externas');
comprobar(validarUrlOficialEnRuta('https://www.mercadopublico.cl/login.aspx?qs=prueba==', $rutaFicha) === null, 'no sigue redirecciones al login');
echo "OK ($checks verificaciones de enlaces oficiales)\n";
