<?php
/**
 * Seguridad de los archivos subidos (journey del oferente, paso 13) y extracción de texto.
 *
 *   sanearNombreArchivo   · nombre sin rutas, controles ni caracteres reservados (sin traversal)
 *   inspeccionarArchivo   · rechaza ejecutables y contenido activo/peligroso según el formato declarado
 *   extraerTextoDocumento · texto de PDF (flujos FlateDecode/sin comprimir), DOCX y XLSX, en PHP puro
 *
 * Nada de esto ejecuta el archivo: se lee como bytes. Límites explícitos contra bombas de descompresión. Las imágenes y
 * los PDF escaneados no tienen texto extraíble sin OCR (tesseract NO está instalado): se marcan "no_soportado"/"vacio"
 * y la validación de negocio los deja en "revisar" en vez de inventar un resultado.
 */

/** Máximo de bytes descomprimidos que se aceptan de un archivo (suma de entradas ZIP o flujos PDF). */
const MAX_BYTES_DESCOMPRIMIDOS = 120 * 1024 * 1024;
/** Razón de compresión sospechosa por entrada (bomba ZIP), para entradas de más de 5 MB. */
const MAX_RAZON_COMPRESION = 150;
const MAX_ENTRADAS_ZIP = 3000;
/** Máximo de caracteres de texto extraído que se guardan por documento. */
const MAX_TEXTO_EXTRAIDO = 400000;

/** Nombre de archivo seguro para mostrar y descargar: sin directorios, controles, reservados ni "..". */
function sanearNombreArchivo(string $nombre, int $max = 200): string
{
    $nombre = str_replace('\\', '/', $nombre);
    $nombre = basename($nombre);
    if (!mb_check_encoding($nombre, 'UTF-8')) {
        $nombre = mb_convert_encoding($nombre, 'UTF-8', 'Windows-1252');
    }
    // Controles (incluye bidi/zero-width que disfrazan extensiones) y reservados de Windows.
    $nombre = preg_replace('/[\x00-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}<>:"\/\\\\|?*]+/u', ' ', $nombre);
    $nombre = preg_replace('/\.{2,}/', '.', $nombre);
    $nombre = trim(preg_replace('/\s+/u', ' ', $nombre), " .\t");
    if ($nombre === '') {
        return 'documento';
    }
    if (mb_strlen($nombre) > $max) {
        $ext = pathinfo($nombre, PATHINFO_EXTENSION);
        $ext = $ext !== '' && mb_strlen($ext) <= 5 ? '.' . $ext : '';
        $nombre = rtrim(mb_substr($nombre, 0, $max - mb_strlen($ext)), ' .') . $ext;
    }
    return $nombre;
}

/** Firmas de ejecutables y scripts (primeros bytes). */
function firmaEjecutable(string $cabecera): ?string
{
    $firmas = [
        "MZ" => 'ejecutable de Windows', "\x7FELF" => 'ejecutable ELF', "\xCA\xFE\xBA\xBE" => 'ejecutable Mach-O/Java',
        "\xFE\xED\xFA\xCE" => 'ejecutable Mach-O', "\xFE\xED\xFA\xCF" => 'ejecutable Mach-O', "\xCE\xFA\xED\xFE" => 'ejecutable Mach-O',
        "\xCF\xFA\xED\xFE" => 'ejecutable Mach-O', "#!" => 'script', "\xD0\xCF\x11\xE0" => 'documento OLE antiguo (puede traer macros)',
    ];
    foreach ($firmas as $f => $nombre) {
        if (str_starts_with($cabecera, $f)) {
            return $nombre;
        }
    }
    return null;
}

/**
 * Revisa que el archivo sea lo que dice su extensión y no traiga contenido activo. Lanza InvalidArgumentException con
 * el motivo si se rechaza; si pasa, devuelve ['avisos' => [...]] (cosas no peligrosas pero relevantes, p. ej. cifrado).
 */
function inspeccionarArchivo(string $ruta, string $extension): array
{
    $fh = @fopen($ruta, 'rb');
    if ($fh === false) {
        throw new InvalidArgumentException('No se pudo leer el archivo.');
    }
    $cabecera = (string) fread($fh, 1024);
    fclose($fh);
    if (($ej = firmaEjecutable($cabecera)) !== null) {
        throw new InvalidArgumentException("Archivo rechazado: es un $ej, no un documento.");
    }
    return match ($extension) {
        'pdf' => inspeccionarPdf($ruta, $cabecera),
        'docx', 'xlsx' => inspeccionarOoxml($ruta, $extension),
        'png', 'jpg', 'jpeg' => inspeccionarImagen($ruta, $extension),
        default => throw new InvalidArgumentException('Formato no permitido.'),
    };
}

function inspeccionarImagen(string $ruta, string $extension): array
{
    $info = @getimagesize($ruta);
    $esperado = $extension === 'png' ? IMAGETYPE_PNG : IMAGETYPE_JPEG;
    if (!$info || $info[2] !== $esperado) {
        throw new InvalidArgumentException('Archivo rechazado: no es una imagen ' . strtoupper($extension) . ' válida.');
    }
    if ($info[0] > 20000 || $info[1] > 20000) {
        throw new InvalidArgumentException('Archivo rechazado: la imagen es demasiado grande (más de 20.000 px por lado).');
    }
    $contenido = (string) file_get_contents($ruta);
    if (preg_match('/<\?php|<script\b|<%@?/i', $contenido)) {
        throw new InvalidArgumentException('Archivo rechazado: la imagen contiene código incrustado.');
    }
    return ['avisos' => []];
}

/** Flujos de un PDF: lista de [diccionario, datos crudos]. */
function flujosPdf(string $pdf): array
{
    $flujos = [];
    $desde = 0;
    while (preg_match('/>>\s*stream\r?\n/', $pdf, $m, PREG_OFFSET_CAPTURE, $desde)) {
        [$todo, $pos] = $m[0];
        $inicio = $pos + strlen($todo);
        // El diccionario: desde el último "obj" antes del flujo (a lo más 4 KB atrás).
        $atras = max(0, $pos - 4096);
        $tramo = substr($pdf, $atras, $pos - $atras + 2);
        $o = strrpos($tramo, 'obj');
        $dic = $o === false ? $tramo : substr($tramo, $o);
        $fin = strpos($pdf, 'endstream', $inicio);
        if ($fin === false) {
            break;
        }
        $flujos[] = [$dic, rtrim(substr($pdf, $inicio, $fin - $inicio), "\r\n")];
        $desde = $fin + 9;
    }
    return $flujos;
}

/** Descomprime un flujo FlateDecode con tope de tamaño. Null si no se pudo. */
function inflarPdf(string $datos, int $max): ?string
{
    if ($max <= 0) {
        return null;
    }
    $r = @gzuncompress($datos, $max);
    if ($r === false) {
        $r = @gzinflate(substr($datos, 2), $max);
    }
    return $r === false ? null : $r;
}

/** Nombres de PDF con escapes #xx decodificados (/J#61vaScript → /JavaScript). */
function nombresPdfDecodificados(string $texto): string
{
    return preg_replace_callback('~/[A-Za-z0-9#]*#[0-9A-Fa-f]{2}[A-Za-z0-9#]*~', static fn (array $m): string =>
        preg_replace_callback('/#([0-9A-Fa-f]{2})/', static fn (array $h): string => chr(hexdec($h[1])), $m[0]), $texto);
}

function inspeccionarPdf(string $ruta, string $cabecera): array
{
    if (!str_contains($cabecera, '%PDF-')) {
        throw new InvalidArgumentException('Archivo rechazado: no es un PDF válido (falta la cabecera %PDF).');
    }
    $pdf = (string) file_get_contents($ruta);
    // Diccionarios visibles + los que van dentro de flujos comprimidos (object streams).
    $revisar = [$pdf];
    $total = 0;
    foreach (flujosPdf($pdf) as [$dic, $datos]) {
        if (str_contains($dic, '/FlateDecode') && !preg_match('~/Subtype\s*/Image~', $dic)) {
            $inflado = inflarPdf($datos, MAX_BYTES_DESCOMPRIMIDOS - $total);
            if ($inflado !== null) {
                $total += strlen($inflado);
                if (str_contains($dic, '/ObjStm')) {
                    $revisar[] = $inflado;
                }
            }
            if ($total >= MAX_BYTES_DESCOMPRIMIDOS) {
                throw new InvalidArgumentException('Archivo rechazado: el PDF se descomprime a un tamaño excesivo.');
            }
        }
    }
    $peligros = ['/JavaScript' => 'JavaScript', '/JS' => 'JavaScript', '/Launch' => 'acción de abrir programas', '/EmbeddedFile' => 'archivos incrustados', '/EmbeddedFiles' => 'archivos incrustados',
        '/RichMedia' => 'contenido multimedia activo', '/XFA' => 'formulario XFA', '/SubmitForm' => 'envío de formularios', '/ImportData' => 'importación de datos',
        '/GoToE' => 'acción hacia archivos incrustados'];
    foreach ($revisar as $bloque) {
        $bloque = nombresPdfDecodificados($bloque);
        foreach ($peligros as $nombre => $desc) {
            if (preg_match('~' . preg_quote($nombre, '~') . '(?![A-Za-z])~', $bloque)) {
                throw new InvalidArgumentException("Archivo rechazado: el PDF contiene $desc ($nombre). Imprímelo a un PDF nuevo y vuelve a subirlo.");
            }
        }
        if (preg_match('/<\?php/i', $bloque)) {
            throw new InvalidArgumentException('Archivo rechazado: el PDF contiene código incrustado.');
        }
    }
    $avisos = [];
    if (preg_match('~/Encrypt(?![A-Za-z])~', $pdf)) {
        $avisos[] = 'El PDF está cifrado o protegido: puede que no se pueda leer su texto.';
    }
    return ['avisos' => $avisos];
}

function inspeccionarOoxml(string $ruta, string $extension): array
{
    $zip = new ZipArchive();
    if ($zip->open($ruta, ZipArchive::RDONLY) !== true) {
        throw new InvalidArgumentException('Archivo rechazado: no es un ' . strtoupper($extension) . ' válido (no se pudo abrir).');
    }
    try {
        if ($zip->numFiles > MAX_ENTRADAS_ZIP) {
            throw new InvalidArgumentException('Archivo rechazado: contiene demasiadas partes internas.');
        }
        $total = 0;
        $nombres = [];
        $avisos = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $st = $zip->statIndex($i);
            $n = (string) $st['name'];
            $nombres[] = $n;
            if (str_contains($n, '..') || str_starts_with($n, '/') || str_contains($n, '\\') || preg_match('/^[A-Za-z]:/', $n)) {
                throw new InvalidArgumentException('Archivo rechazado: contiene rutas internas no válidas.');
            }
            if (($st['encryption_method'] ?? 0) !== 0) {
                throw new InvalidArgumentException('Archivo rechazado: tiene partes cifradas. Guárdalo sin contraseña y vuelve a subirlo.');
            }
            $total += (int) $st['size'];
            if ($total > MAX_BYTES_DESCOMPRIMIDOS || ((int) $st['size'] > 5 * 1024 * 1024 && (int) $st['size'] > MAX_RAZON_COMPRESION * max(1, (int) $st['comp_size']))) {
                throw new InvalidArgumentException('Archivo rechazado: se descomprime a un tamaño excesivo (posible bomba ZIP).');
            }
            $bajo = strtolower($n);
            if (preg_match('~vbaproject\.bin$|vbadata\.xml$|/activex/|/embeddings/.*\.(bin|exe|docm|xlsm)$|\.(exe|dll|js|jse|vbs|vbe|bat|cmd|ps1|scr|jar|sh|com|msi|hta|wsf|lnk)$~', $bajo)) {
                throw new InvalidArgumentException('Archivo rechazado: contiene macros, controles ActiveX u objetos ejecutables.');
            }
            if (str_contains($bajo, '/embeddings/')) {
                $avisos[] = 'Contiene objetos incrustados (' . basename($n) . ').';
            }
        }
        $tipos = (string) $zip->getFromName('[Content_Types].xml');
        if ($tipos === '') {
            throw new InvalidArgumentException('Archivo rechazado: no es un ' . strtoupper($extension) . ' válido.');
        }
        if (stripos($tipos, 'macroEnabled') !== false || stripos($tipos, 'vbaProject') !== false) {
            throw new InvalidArgumentException('Archivo rechazado: es un documento con macros.');
        }
        $principal = $extension === 'docx' ? 'word/document.xml' : 'xl/workbook.xml';
        if (!in_array($principal, $nombres, true)) {
            throw new InvalidArgumentException('Archivo rechazado: el contenido no corresponde a un ' . strtoupper($extension) . '.');
        }
        foreach ($nombres as $n) {
            if (!str_ends_with($n, '.rels')) {
                continue;
            }
            $rels = (string) $zip->getFromName($n);
            if (preg_match_all('/<Relationship\b[^>]*>/i', $rels, $mm)) {
                foreach ($mm[0] as $rel) {
                    if (!preg_match('/TargetMode\s*=\s*"External"/i', $rel)) {
                        continue;
                    }
                    preg_match('/Target\s*=\s*"([^"]*)"/i', $rel, $t);
                    preg_match('/Type\s*=\s*"([^"]*)"/i', $rel, $ty);
                    $destino = strtolower(html_entity_decode($t[1] ?? ''));
                    $tipo = strtolower($ty[1] ?? '');
                    if (preg_match('~attachedtemplate|oleobject|/frame$|subdocument~', $tipo) || preg_match('~^(file:|\\\\\\\\|smb:|mhtml:|ms-)~', $destino)) {
                        throw new InvalidArgumentException('Archivo rechazado: carga plantillas u objetos externos (posible inyección remota).');
                    }
                    if (str_contains($tipo, 'hyperlink')) {
                        continue;
                    }
                    $avisos[] = 'Tiene referencias externas: ' . mb_strimwidth($destino, 0, 80, '…');
                }
            }
        }
        // Campos DDE (ejecutan comandos al abrir en Word/Excel).
        foreach ($nombres as $n) {
            if (!preg_match('~^(word/(document|header\d*|footer\d*)\.xml|xl/worksheets/sheet\d+\.xml|xl/externalLinks/.*\.xml)$~', $n)) {
                continue;
            }
            $xml = (string) $zip->getFromName($n);
            if (preg_match('/\bDDE(AUTO)?\b|<ddeLink\b|\bcmd\s*\|/i', $xml)) {
                throw new InvalidArgumentException('Archivo rechazado: contiene campos DDE que pueden ejecutar comandos.');
            }
        }
        return ['avisos' => array_values(array_unique($avisos))];
    } finally {
        $zip->close();
    }
}

/* ------------------------------------------------------------------ extracción de texto */

/**
 * Texto del documento para revisar su contenido. Devuelve ['estado' => ok|vacio|no_soportado|error, 'metodo', 'texto',
 * 'paginas', 'detalle']. Determinista y sin dependencias externas (PHP: zip, zlib).
 */
function extraerTextoDocumento(string $ruta, string $extension): array
{
    try {
        $r = match ($extension) {
            'pdf' => extraerTextoPdf($ruta),
            'docx' => ['metodo' => 'docx-xml', 'texto' => extraerTextoDocx($ruta), 'paginas' => null],
            'xlsx' => ['metodo' => 'xlsx-xml', 'texto' => extraerTextoXlsx($ruta), 'paginas' => null],
            default => null,
        };
    } catch (Throwable $e) {
        return ['estado' => 'error', 'metodo' => $extension, 'texto' => null, 'paginas' => null, 'detalle' => mb_substr('No se pudo leer: ' . $e->getMessage(), 0, 300)];
    }
    if ($r === null) {
        return ['estado' => 'no_soportado', 'metodo' => 'ninguno', 'texto' => null, 'paginas' => null,
            'detalle' => 'Imagen: leer su texto requiere OCR, que no está instalado. Revisa el contenido a mano.'];
    }
    $texto = trim(preg_replace("/[ \t]+/u", ' ', preg_replace("/\n{3,}/", "\n\n", (string) $r['texto'])));
    $texto = mb_substr($texto, 0, MAX_TEXTO_EXTRAIDO);
    $letras = preg_match_all('/\pL/u', $texto);
    // Calidad: parte del texto que forma palabras (3+ letras). Una fuente sin mapa da símbolos sueltos, no palabras.
    $visibles = max(1, preg_match_all('/\S/u', $texto));
    $enPalabras = array_sum(array_map('mb_strlen', preg_match_all('/\p{L}{3,}/u', $texto, $pp) ? $pp[0] : []));
    if ($letras < 20 || $enPalabras / $visibles < 0.35) {
        return ['estado' => 'vacio', 'metodo' => $r['metodo'], 'texto' => $texto !== '' ? $texto : null, 'paginas' => $r['paginas'],
            'detalle' => $extension === 'pdf' ? 'El PDF no tiene texto legible (probablemente escaneado o con fuentes sin mapa): requiere OCR, que no está instalado.'
                : 'El documento no tiene texto.'];
    }
    return ['estado' => 'ok', 'metodo' => $r['metodo'], 'texto' => $texto, 'paginas' => $r['paginas'], 'detalle' => null];
}

function xmlATexto(string $xml, array $saltos): string
{
    $xml = preg_replace('~<w:tab/>|</c>~', "\t", $xml);
    foreach ($saltos as $s) {
        $xml = str_replace($s, "\n", $xml);
    }
    return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function extraerTextoDocx(string $ruta): string
{
    $zip = new ZipArchive();
    if ($zip->open($ruta, ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('DOCX ilegible');
    }
    $partes = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $n = (string) $zip->getNameIndex($i);
        if (preg_match('~^word/(header\d*|document|footer\d*|footnotes)\.xml$~', $n)) {
            $partes[$n === 'word/document.xml' ? 0 : $i + 1] = xmlATexto((string) $zip->getFromName($n), ['</w:p>', '<w:br/>', '<w:cr/>']);
        }
    }
    $zip->close();
    ksort($partes);
    return implode("\n", $partes);
}

function extraerTextoXlsx(string $ruta): string
{
    $zip = new ZipArchive();
    if ($zip->open($ruta, ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('XLSX ilegible');
    }
    $compartidos = [];
    $ss = $zip->getFromName('xl/sharedStrings.xml');
    if ($ss !== false && preg_match_all('~<si>(.*?)</si>~s', $ss, $m)) {
        foreach ($m[1] as $si) {
            $compartidos[] = html_entity_decode(strip_tags(preg_replace('~<rPh\b.*?</rPh>~s', '', $si)), ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
    }
    // Nombres de las hojas en orden.
    $hojas = [];
    $wb = (string) $zip->getFromName('xl/workbook.xml');
    $rels = (string) $zip->getFromName('xl/_rels/workbook.xml.rels');
    preg_match_all('~<sheet\b[^>]*name="([^"]*)"[^>]*r:id="([^"]*)"~', $wb, $sh, PREG_SET_ORDER);
    foreach ($sh as [, $nombre, $rid]) {
        if (preg_match('~<Relationship\b[^>]*Id="' . preg_quote($rid, '~') . '"[^>]*Target="([^"]*)"~', $rels, $t)
            || preg_match('~<Relationship\b[^>]*Target="([^"]*)"[^>]*Id="' . preg_quote($rid, '~') . '"~', $rels, $t)) {
            $hojas[html_entity_decode($nombre, ENT_QUOTES | ENT_XML1, 'UTF-8')] = 'xl/' . ltrim(preg_replace('~^/?xl/~', '', $t[1]), '/');
        }
    }
    $salida = [];
    $largo = 0;
    foreach ($hojas as $nombre => $parte) {
        $xml = $zip->getFromName($parte);
        if ($xml === false) {
            continue;
        }
        $salida[] = "== Hoja: $nombre ==";
        preg_match_all('~<row\b[^>]*>(.*?)</row>~s', $xml, $filas);
        foreach ($filas[1] as $fila) {
            preg_match_all('~<c\b([^>]*?)(?:/>|>(.*?)</c>)~s', $fila, $celdas, PREG_SET_ORDER);
            $valores = [];
            foreach ($celdas as $c) {
                $attrs = $c[1];
                $interior = $c[2] ?? '';
                preg_match('~\bt="([^"]*)"~', $attrs, $t);
                $tipo = $t[1] ?? 'n';
                if ($tipo === 'inlineStr') {
                    $v = html_entity_decode(strip_tags($interior), ENT_QUOTES | ENT_XML1, 'UTF-8');
                } elseif (preg_match('~<v>(.*?)</v>~s', $interior, $vv)) {
                    $v = $tipo === 's' ? ($compartidos[(int) $vv[1]] ?? '') : html_entity_decode($vv[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                } else {
                    continue;
                }
                if (trim($v) !== '') {
                    $valores[] = trim($v);
                }
            }
            if ($valores) {
                $linea = implode(' | ', $valores);
                $salida[] = $linea;
                $largo += strlen($linea);
                if ($largo > MAX_TEXTO_EXTRAIDO) {
                    break 2;
                }
            }
        }
    }
    $zip->close();
    return implode("\n", $salida);
}

/** Decodifica una cadena literal de PDF "(...)" (sin los paréntesis externos). */
function cadenaLiteralPdf(string $s): string
{
    $out = '';
    $n = strlen($s);
    for ($i = 0; $i < $n; $i++) {
        $c = $s[$i];
        if ($c !== '\\') {
            $out .= $c;
            continue;
        }
        $i++;
        if ($i >= $n) {
            break;
        }
        $e = $s[$i];
        $map = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f", '(' => '(', ')' => ')', '\\' => '\\'];
        if (isset($map[$e])) {
            $out .= $map[$e];
        } elseif (ctype_digit($e) && $e < '8') {
            $oct = $e;
            while (strlen($oct) < 3 && $i + 1 < $n && ctype_digit($s[$i + 1]) && $s[$i + 1] < '8') {
                $oct .= $s[++$i];
            }
            $out .= chr(octdec($oct) & 0xFF);
        } elseif ($e === "\r" || $e === "\n") {
            if ($e === "\r" && $i + 1 < $n && $s[$i + 1] === "\n") {
                $i++;
            }
        } else {
            $out .= $e;
        }
    }
    return $out;
}

/** Bytes de una cadena PDF → UTF-8 (UTF-16BE con BOM, o PDFDoc/WinAnsi). */
function bytesPdfAUtf8(string $b): string
{
    if (str_starts_with($b, "\xFE\xFF")) {
        return (string) mb_convert_encoding(substr($b, 2), 'UTF-8', 'UTF-16BE');
    }
    if (mb_check_encoding($b, 'UTF-8') && preg_match('/[\x80-\xFF]/', $b)) {
        return $b;
    }
    return (string) mb_convert_encoding($b, 'UTF-8', 'Windows-1252');
}

/** ¿Bytes en UTF-16BE? (al menos 60% de los pares con el byte alto en cero). */
function esUtf16Probable(string $b): bool
{
    $n = strlen($b);
    if ($n < 2 || $n % 2) {
        return false;
    }
    $ceros = 0;
    for ($i = 0; $i < $n; $i += 2) {
        $ceros += $b[$i] === "\x00" ? 1 : 0;
    }
    return $ceros / ($n / 2) >= 0.6;
}

/**
 * Texto de un flujo de contenido (operadores Tj, TJ, ', " entre BT/ET). $fuentes: nombre de recurso (/F1) =>
 * ['cmap' => [código => utf8], 'bytes' => 1|2, 'identity' => bool] sacado de los /ToUnicode de la página.
 */
function textoDeContenidoPdf(string $c, array $fuentes = []): string
{
    $out = '';
    $len = strlen($c);
    $pendiente = [];
    $fuente = null;
    $ultimoNombre = null;
    $decodificar = static function (string $bytes) use (&$fuente, $fuentes): string {
        $f = $fuente !== null ? ($fuentes[$fuente] ?? null) : null;
        if ($f && $f['cmap']) {
            $paso = $f['bytes'];
            $r = '';
            for ($k = 0, $n = strlen($bytes); $k + $paso <= $n; $k += $paso) {
                $codigo = $paso === 2 ? (ord($bytes[$k]) << 8) | ord($bytes[$k + 1]) : ord($bytes[$k]);
                $r .= $f['cmap'][$codigo] ?? '';
            }
            return $r;
        }
        if (($f && $f['identity']) || esUtf16Probable($bytes)) {
            return (string) mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
        }
        return bytesPdfAUtf8($bytes);
    };
    for ($i = 0; $i < $len; $i++) {
        $ch = $c[$i];
        if ($ch === '(') {
            $prof = 1;
            $j = $i + 1;
            $buf = '';
            while ($j < $len && $prof > 0) {
                $x = $c[$j];
                if ($x === '\\') {
                    $buf .= $x . ($c[$j + 1] ?? '');
                    $j += 2;
                    continue;
                }
                if ($x === '(') {
                    $prof++;
                } elseif ($x === ')') {
                    $prof--;
                    if ($prof === 0) {
                        break;
                    }
                }
                $buf .= $x;
                $j++;
            }
            $pendiente[] = $decodificar(cadenaLiteralPdf($buf));
            $i = $j;
        } elseif ($ch === '<' && ($c[$i + 1] ?? '') !== '<') {
            $j = strpos($c, '>', $i);
            if ($j === false) {
                break;
            }
            $hex = preg_replace('/[^0-9A-Fa-f]/', '', substr($c, $i + 1, $j - $i - 1));
            if (strlen($hex) % 2) {
                $hex .= '0';
            }
            $pendiente[] = $decodificar((string) hex2bin($hex));
            $i = $j;
        } elseif ($ch === '/') {
            preg_match('~\G/([^\s/\[\]()<>{}%]*)~', $c, $m, 0, $i);
            $ultimoNombre = $m[1] ?? '';
            $i += strlen($m[0] ?? '/') - 1;
        } elseif ($ch === '-' || $ch === '.' || ctype_digit($ch)) {
            // Kerning dentro de un arreglo TJ: un desplazamiento grande es un espacio.
            if (preg_match('/\G-?\d*\.?\d+/', $c, $m, 0, $i)) {
                if ((float) $m[0] < -180 && $pendiente) {
                    $pendiente[] = ' ';
                }
                $i += strlen($m[0]) - 1;
            }
        } elseif (ctype_alpha($ch) || $ch === "'" || $ch === '"' || $ch === '*') {
            if (!preg_match('/\G([A-Za-z\'"*]+)/', $c, $m, 0, $i)) {
                continue;
            }
            $op = $m[1];
            $i += strlen($op) - 1;
            if ($op === 'Tf') {
                $fuente = $ultimoNombre;
            } elseif (in_array($op, ['Tj', 'TJ'], true)) {
                $out .= implode('', $pendiente);
            } elseif ($op === "'" || $op === '"') {
                $out .= "\n" . implode('', $pendiente);
            } elseif (in_array($op, ['Td', 'TD', 'T*', 'ET'], true)) {
                $out .= "\n";
            } elseif ($op === 'Tm') {
                $out .= ' ';
            }
            $pendiente = [];
        }
    }
    return $out;
}

/** Índice de objetos de un PDF: número => contenido (incluye los objetos dentro de flujos /ObjStm). */
function objetosPdf(string $pdf, int &$total): array
{
    $objs = [];
    if (preg_match_all('/(?<![0-9])(\d+)\s+\d+\s+obj\b/', $pdf, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as $k => [$todo, $pos]) {
            $inicio = $pos + strlen($todo);
            $fin = strpos($pdf, 'endobj', $inicio);
            $objs[(int) $m[1][$k][0]] = substr($pdf, $inicio, ($fin === false ? strlen($pdf) : $fin) - $inicio);
        }
    }
    foreach ($objs as $contenido) {
        if (!preg_match('~/Type\s*/ObjStm~', $contenido) || !preg_match('~/First\s+(\d+)~', $contenido, $f)) {
            continue;
        }
        $datos = datosFlujoPdf($contenido, $total);
        if ($datos === null) {
            continue;
        }
        $cab = substr($datos, 0, (int) $f[1]);
        preg_match_all('/(\d+)\s+(\d+)/', $cab, $pares, PREG_SET_ORDER);
        foreach ($pares as $k => [, $num, $off]) {
            $desde = (int) $f[1] + (int) $off;
            $hasta = isset($pares[$k + 1]) ? (int) $f[1] + (int) $pares[$k + 1][2] : strlen($datos);
            $objs[(int) $num] ??= substr($datos, $desde, $hasta - $desde);
        }
    }
    return $objs;
}

/** Datos (descomprimidos si es FlateDecode) del flujo de un objeto, o null. */
function datosFlujoPdf(string $obj, int &$total): ?string
{
    if (!preg_match('/stream\r?\n/', $obj, $m, PREG_OFFSET_CAPTURE)) {
        return null;
    }
    $dic = substr($obj, 0, $m[0][1]);
    $datos = rtrim(substr($obj, $m[0][1] + strlen($m[0][0])), "\r\n");
    $datos = preg_replace('/endstream\s*$/', '', $datos);
    if (preg_match('~/Filter\s*(\[\s*)?/(DCTDecode|JPXDecode|CCITTFaxDecode|JBIG2Decode|LZWDecode|ASCII85Decode|RunLengthDecode)~', $dic)) {
        return null;
    }
    if (str_contains($dic, '/FlateDecode')) {
        $datos = inflarPdf(rtrim($datos, "\r\n"), MAX_BYTES_DESCOMPRIMIDOS - $total);
        if ($datos === null) {
            return null;
        }
        $total += strlen($datos);
    }
    return $datos;
}

/** Valor crudo de una clave en un diccionario PDF: "<<…>>", "[…]", "N 0 R", nombre o número. */
function valorDicPdf(string $dic, string $clave): ?string
{
    if (!preg_match('~/' . preg_quote($clave, '~') . '(?![A-Za-z0-9])\s*~', $dic, $m, PREG_OFFSET_CAPTURE)) {
        return null;
    }
    $i = $m[0][1] + strlen($m[0][0]);
    if (substr($dic, $i, 2) === '<<' || ($dic[$i] ?? '') === '[') {
        $abre = $dic[$i] === '[' ? '[' : '<<';
        $cierra = $abre === '[' ? ']' : '>>';
        $prof = 0;
        for ($j = $i, $n = strlen($dic); $j < $n; $j++) {
            if (substr($dic, $j, strlen($abre)) === $abre) {
                $prof++;
                $j += strlen($abre) - 1;
            } elseif (substr($dic, $j, strlen($cierra)) === $cierra) {
                $prof--;
                $j += strlen($cierra) - 1;
                if ($prof === 0) {
                    return substr($dic, $i, $j - $i + 1);
                }
            }
        }
        return null;
    }
    return preg_match('~\G(\d+\s+\d+\s+R|/[^\s/\[\]<>()]+|[-\d.]+)~', $dic, $v, 0, $i) ? $v[1] : null;
}

/** Resuelve una referencia "N 0 R" al contenido del objeto (o devuelve el valor tal cual). */
function resolverPdf(?string $valor, array $objs): ?string
{
    if ($valor !== null && preg_match('/^(\d+)\s+\d+\s+R$/', trim($valor), $r)) {
        return $objs[(int) $r[1]] ?? null;
    }
    return $valor;
}

/** CMap ToUnicode → [código => utf8] y largo del código en bytes. */
function cmapToUnicode(string $cmap): array
{
    $mapa = [];
    $bytes = 1;
    $utf = static fn (string $hex): string => (string) mb_convert_encoding((string) hex2bin(strlen($hex) % 2 ? "0$hex" : $hex), 'UTF-8', 'UTF-16BE');
    if (preg_match('/begincodespacerange\s*<([0-9A-Fa-f]+)>/', $cmap, $cs)) {
        $bytes = max(1, intdiv(strlen($cs[1]), 2));
    }
    if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $cmap, $bloques)) {
        foreach ($bloques[1] as $b) {
            preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]*)>/', $b, $pares, PREG_SET_ORDER);
            foreach ($pares as [, $src, $dst]) {
                $mapa[hexdec($src)] = $utf($dst);
                $bytes = max($bytes, intdiv(strlen($src), 2));
            }
        }
    }
    if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $cmap, $bloques)) {
        foreach ($bloques[1] as $b) {
            preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(<[0-9A-Fa-f]+>|\[[^\]]*\])/', $b, $rangos, PREG_SET_ORDER);
            foreach ($rangos as [, $lo, $hi, $dst]) {
                $a = hexdec($lo);
                $z = min(hexdec($hi), $a + 65535);
                if ($dst[0] === '[') {
                    preg_match_all('/<([0-9A-Fa-f]+)>/', $dst, $lista);
                    foreach ($lista[1] as $k => $h) {
                        if ($a + $k <= $z) {
                            $mapa[$a + $k] = $utf($h);
                        }
                    }
                } else {
                    $base = hexdec(substr($dst, 1, -1));
                    $ancho = strlen(substr($dst, 1, -1));
                    for ($k = $a; $k <= $z; $k++) {
                        $mapa[$k] = $utf(str_pad(dechex($base + $k - $a), $ancho, '0', STR_PAD_LEFT));
                    }
                }
            }
        }
    }
    return ['cmap' => $mapa, 'bytes' => $bytes];
}

/** Fuentes de unos recursos: nombre => ['cmap','bytes','identity']. */
function fuentesPdf(?string $recursos, array $objs, int &$total): array
{
    $dicFuentes = resolverPdf(valorDicPdf((string) $recursos, 'Font'), $objs);
    if ($dicFuentes === null || !preg_match_all('~/([^\s/\[\]<>()]+)\s+(\d+\s+\d+\s+R)~', $dicFuentes, $m, PREG_SET_ORDER)) {
        return [];
    }
    $r = [];
    foreach ($m as [, $nombre, $ref]) {
        $font = resolverPdf($ref, $objs) ?? '';
        $info = ['cmap' => [], 'bytes' => 1, 'identity' => (bool) preg_match('~/Encoding\s*/Identity-H~', $font)];
        $tu = valorDicPdf($font, 'ToUnicode');
        if ($tu !== null && ($obj = resolverPdf($tu, $objs)) !== null && ($cm = datosFlujoPdf($obj, $total)) !== null) {
            $info = cmapToUnicode($cm) + $info;
        }
        $r[$nombre] = $info;
    }
    return $r;
}

/** Texto de un PDF: recorre las páginas en orden con sus fuentes (ToUnicode); si no hay árbol de páginas, todos los flujos. */
function extraerTextoPdf(string $ruta): array
{
    $pdf = (string) file_get_contents($ruta);
    $total = 0;
    $objs = objetosPdf($pdf, $total);
    // Páginas en orden: recorre el árbol /Pages desde la raíz (con recursos heredados).
    $paginas = [];
    $raiz = null;
    foreach ($objs as $num => $o) {
        if (preg_match('~/Type\s*/Catalog~', $o) && ($p = valorDicPdf($o, 'Pages')) !== null && preg_match('/^(\d+)/', $p, $mm)) {
            $raiz = (int) $mm[1];
            break;
        }
    }
    $recorrer = static function (int $num, ?string $recursos, int $prof) use (&$recorrer, &$paginas, $objs): void {
        $o = $objs[$num] ?? null;
        if ($o === null || $prof > 30 || count($paginas) > 5000) {
            return;
        }
        $rec = valorDicPdf($o, 'Resources');
        $rec = $rec !== null ? resolverPdf($rec, $objs) : $recursos;
        if (preg_match('~/Type\s*/Pages~', $o)) {
            preg_match_all('/(\d+)\s+\d+\s+R/', (string) valorDicPdf($o, 'Kids'), $kids);
            foreach ($kids[1] as $k) {
                $recorrer((int) $k, $rec, $prof + 1);
            }
        } elseif (preg_match('~/Type\s*/Page(?![A-Za-z])~', $o)) {
            $paginas[] = ['obj' => $o, 'recursos' => $rec];
        }
    };
    if ($raiz !== null) {
        $recorrer($raiz, null, 0);
    }
    $texto = '';
    foreach ($paginas as $pag) {
        $fuentes = fuentesPdf($pag['recursos'], $objs, $total);
        $contenidos = valorDicPdf($pag['obj'], 'Contents');
        preg_match_all('/(\d+)\s+\d+\s+R/', (string) $contenidos, $refs);
        $flujo = '';
        foreach ($refs[1] as $ref) {
            $flujo .= (datosFlujoPdf($objs[(int) $ref] ?? '', $total) ?? '') . "\n";
        }
        $texto .= textoDeContenidoPdf($flujo, $fuentes) . "\n\f";
        if (strlen($texto) > MAX_TEXTO_EXTRAIDO || $total >= MAX_BYTES_DESCOMPRIMIDOS) {
            break;
        }
    }
    if (!$paginas) {
        foreach (flujosPdf($pdf) as [$dic, $datos]) {
            if (preg_match('~/Subtype\s*/Image|/Type\s*/(XRef|ObjStm|Metadata)|/Length1|/FontFile~', $dic)) {
                continue;
            }
            $d = datosFlujoPdf($dic . "stream\n" . $datos, $total);
            if ($d !== null && preg_match('/\b(Tj|TJ)\b/', $d)) {
                $texto .= textoDeContenidoPdf($d) . "\n";
            }
        }
    }
    // Quita controles que no son salto/tab/página (bytes de fuentes sin mapa).
    $texto = preg_replace('/[\x00-\x08\x0B\x0E-\x1F\x7F]/', '', $texto);
    return ['metodo' => 'pdf-php', 'texto' => $texto, 'paginas' => $paginas ? count($paginas) : null];
}
