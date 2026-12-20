<?php
/**
 * Envío de correo sin dependencias (adaptado de config/mailer.php de la referencia).
 *
 *   MAIL_TRANSPORT      log | smtp | sendmail | mail   (log = escribe .eml en MAIL_LOG_DIR, por defecto)
 *   MAIL_SMTP_HOST / MAIL_SMTP_PORT / MAIL_SMTP_SECURITY (tls|ssl|none) / MAIL_SMTP_USER / MAIL_SMTP_PASS
 *   MAIL_FROM / MAIL_FROM_NAME
 *   MAIL_LOG_DIR        carpeta del transporte log (por defecto storage/correos)
 *
 * Todos estos parámetros (salvo MAIL_LOG_DIR y MAIL_SENDMAIL_PATH) se pueden configurar también desde
 * Plataforma > Registro y ajustes (tabla ajustes_plataforma). Lo configurado ahí tiene prioridad; si está
 * vacío, se cae al .env. Ver ajusteCorreo().
 */

require_once __DIR__ . '/plataforma.php';
require_once __DIR__ . '/crypto.php';

/**
 * Resuelve un parámetro de correo: primero lo configurado en el panel (ajustes_plataforma), y si está
 * vacío, el .env. Tolera que no haya base de datos (CLI/tests): en ese caso usa solo el .env.
 */
function ajusteCorreo(string $claveAjuste, string $claveEnv, string $default = ''): string
{
    if (function_exists('ajustePlataforma') && function_exists('getDB')) {
        try {
            $v = ajustePlataforma($claveAjuste);
            if ($v !== '') {
                return $v;
            }
        } catch (Throwable $e) {
            // sin base de datos disponible: se usa el .env
        }
    }
    return (string) env($claveEnv, $default);
}

function correoLimpio(string $v): string
{
    return trim(str_replace(["\r", "\n", "\0"], '', $v));
}

function correoCodificado(string $v): string
{
    $v = correoLimpio($v);
    return preg_match('/[^\x20-\x7E]/', $v) ? '=?UTF-8?B?' . base64_encode($v) . '?=' : $v;
}

function correoMensaje(string $para, string $asunto, string $html, ?string $texto): array
{
    $limite = '=_' . bin2hex(random_bytes(12));
    $texto ??= trim(html_entity_decode(strip_tags(preg_replace('#<br\s*/?>|</p>|</tr>|</h\d>#i', "\n", $html)), ENT_QUOTES, 'UTF-8'));
    $de = ajusteCorreo('mail_from', 'MAIL_FROM', 'no-reply@' . (parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST) ?: 'localhost'));
    $cabeceras = [
        'Date' => date('r'),
        'Message-ID' => '<' . bin2hex(random_bytes(12)) . '@licitapp>',
        'From' => correoCodificado(ajusteCorreo('mail_from_name', 'MAIL_FROM_NAME', 'Licitador.app')) . ' <' . correoLimpio((string) $de) . '>',
        'To' => correoLimpio($para),
        'Subject' => correoCodificado($asunto),
        'MIME-Version' => '1.0',
        'Content-Type' => 'multipart/alternative; boundary="' . $limite . '"',
    ];
    $cuerpo = "--$limite\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($texto), 76, "\r\n") . "\r\n--$limite\r\nContent-Type: text/html; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html), 76, "\r\n") . "\r\n--$limite--\r\n";
    return ['de' => (string) $de, 'cabeceras' => $cabeceras, 'cuerpo' => $cuerpo];
}

function correoCabecerasTexto(array $cabeceras, array $omitir = []): string
{
    $out = '';
    foreach ($cabeceras as $k => $v) {
        if (!in_array($k, $omitir, true)) {
            $out .= "$k: $v\r\n";
        }
    }
    return $out;
}

/** Devuelve ['ok' => bool, 'error' => string]. Aceptado por el servidor no es lo mismo que entregado. */
function enviarCorreo(string $para, string $asunto, string $html, ?string $texto = null): array
{
    if (!filter_var($para, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Destinatario inválido'];
    }
    $m = correoMensaje($para, $asunto, $html, $texto);
    return match (ajusteCorreo('mail_transport', 'MAIL_TRANSPORT', 'log')) {
        'smtp' => correoPorSmtp($para, $m),
        'sendmail' => correoPorSendmail($m),
        'mail' => @mail($para, $m['cabeceras']['Subject'], $m['cuerpo'], correoCabecerasTexto($m['cabeceras'], ['To', 'Subject']))
            ? ['ok' => true, 'error' => ''] : ['ok' => false, 'error' => 'mail() rechazó el envío'],
        default => correoADisco($para, $m),
    };
}

function correoADisco(string $para, array $m): array
{
    $dir = env('MAIL_LOG_DIR') ?? dirname(__DIR__) . '/storage/correos';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        return ['ok' => false, 'error' => "No se pudo crear $dir"];
    }
    $archivo = $dir . '/' . date('Ymd-His') . '-' . substr(preg_replace('/[^a-z0-9]+/i', '-', $para), 0, 40) . '-' . bin2hex(random_bytes(3)) . '.eml';
    $ok = @file_put_contents($archivo, correoCabecerasTexto($m['cabeceras']) . "\r\n" . $m['cuerpo']) !== false;
    return ['ok' => $ok, 'error' => $ok ? '' : 'No se pudo escribir el .eml', 'archivo' => $archivo];
}

function correoPorSendmail(array $m): array
{
    $ruta = env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail');
    if (!is_executable($ruta)) {
        return ['ok' => false, 'error' => "No se encuentra sendmail en $ruta"];
    }
    $p = @popen(escapeshellarg($ruta) . ' -t -i -f ' . escapeshellarg($m['de']), 'w');
    if (!$p) {
        return ['ok' => false, 'error' => 'No se pudo abrir sendmail'];
    }
    fwrite($p, correoCabecerasTexto($m['cabeceras']) . "\r\n" . $m['cuerpo']);
    return pclose($p) === 0 ? ['ok' => true, 'error' => ''] : ['ok' => false, 'error' => 'sendmail devolvió error'];
}

function correoPorSmtp(string $para, array $m): array
{
    $host = ajusteCorreo('smtp_host', 'MAIL_SMTP_HOST', 'localhost');
    $puerto = (int) ajusteCorreo('smtp_port', 'MAIL_SMTP_PORT', '587');
    $seguridad = strtolower(ajusteCorreo('smtp_security', 'MAIL_SMTP_SECURITY', 'tls'));
    $usuario = ajusteCorreo('smtp_user', 'MAIL_SMTP_USER', '');
    $ctx = stream_context_create(['ssl' => ['SNI_enabled' => true, 'peer_name' => $host]]);
    $s = @stream_socket_client(($seguridad === 'ssl' ? 'ssl://' : '') . "$host:$puerto", $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$s) {
        return ['ok' => false, 'error' => "No se pudo conectar a $host:$puerto ($errstr)"];
    }
    stream_set_timeout($s, 20);
    $leer = static function () use ($s): array {
        $texto = '';
        do {
            $linea = fgets($s, 1024);
            if ($linea === false) {
                return [0, $texto];
            }
            $texto .= $linea;
        } while (strlen($linea) >= 4 && $linea[3] === '-');
        return [(int) substr($texto, 0, 3), trim($texto)];
    };
    $decir = static function (string $orden) use ($s, $leer): array {
        fwrite($s, $orden . "\r\n");
        return $leer();
    };
    $fallar = static function (string $motivo) use ($s): array {
        @fwrite($s, "QUIT\r\n");
        @fclose($s);
        return ['ok' => false, 'error' => $motivo];
    };
    $yo = parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST) ?: 'localhost';
    if ($leer()[0] !== 220) {
        return $fallar('El servidor SMTP no saludó');
    }
    if ($decir("EHLO $yo")[0] !== 250) {
        return $fallar('EHLO rechazado');
    }
    if ($seguridad === 'tls') {
        if ($decir('STARTTLS')[0] !== 220 || !@stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            return $fallar('No se pudo negociar TLS');
        }
        if ($decir("EHLO $yo")[0] !== 250) {
            return $fallar('EHLO tras TLS rechazado');
        }
    }
    if ($usuario !== '') {
        // La contraseña nunca se registra, ni siquiera en un fallo.
        if ($decir('AUTH LOGIN')[0] !== 334 || $decir(base64_encode($usuario))[0] !== 334
            || $decir(base64_encode((string) descifrarSecreto(ajusteCorreo('smtp_pass', 'MAIL_SMTP_PASS', ''))))[0] !== 235) {
            return $fallar('Autenticación SMTP rechazada');
        }
    }
    [$c, $t] = $decir('MAIL FROM:<' . correoLimpio($m['de']) . '>');
    if ($c !== 250) {
        return $fallar("MAIL FROM rechazado: $t");
    }
    [$c, $t] = $decir('RCPT TO:<' . correoLimpio($para) . '>');
    if ($c !== 250 && $c !== 251) {
        return $fallar("RCPT TO rechazado: $t");
    }
    if ($decir('DATA')[0] !== 354) {
        return $fallar('DATA rechazado');
    }
    fwrite($s, preg_replace('/^\./m', '..', correoCabecerasTexto($m['cabeceras']) . "\r\n" . $m['cuerpo']) . "\r\n.\r\n");
    [$c, $t] = $leer();
    if ($c !== 250) {
        return $fallar("Mensaje no aceptado: $t");
    }
    @fwrite($s, "QUIT\r\n");
    @fclose($s);
    return ['ok' => true, 'error' => ''];
}
