<?php
/**
 * Cifrado de secretos en reposo (webhook de Google Chat), igual que config/crypto.php de la referencia:
 * AES-256-GCM con APP_ENCRYPTION_KEY (base64 de 32 bytes) en .env, nunca en la base de datos.
 * Sin clave configurada, el valor se guarda tal cual (la instalación no se rompe, pero conviene configurarla).
 */

const SECRETO_PREFIJO = 'enc:v1:';

function claveCifrado(): ?string
{
    $bin = base64_decode((string) env('APP_ENCRYPTION_KEY', ''), true);
    return ($bin !== false && strlen($bin) === 32) ? $bin : null;
}

function cifrarSecreto(?string $valor): ?string
{
    if ($valor === null || $valor === '' || str_starts_with($valor, SECRETO_PREFIJO)) {
        return $valor;
    }
    $clave = claveCifrado();
    if ($clave === null) {
        logMsg('warning', 'APP_ENCRYPTION_KEY no configurada: el secreto se guarda sin cifrar');
        return $valor;
    }
    $iv = random_bytes(12);
    $tag = '';
    $cifrado = openssl_encrypt($valor, 'aes-256-gcm', $clave, OPENSSL_RAW_DATA, $iv, $tag);
    return SECRETO_PREFIJO . base64_encode($iv . $tag . $cifrado);
}

function descifrarSecreto(?string $valor): ?string
{
    if ($valor === null || $valor === '' || !str_starts_with($valor, SECRETO_PREFIJO)) {
        return $valor;
    }
    $clave = claveCifrado();
    $bin = base64_decode(substr($valor, strlen(SECRETO_PREFIJO)), true);
    if ($clave === null || $bin === false || strlen($bin) < 29) {
        logMsg('error', 'No se pudo descifrar un secreto (falta APP_ENCRYPTION_KEY o el dato está dañado)');
        return null;
    }
    $plano = openssl_decrypt(substr($bin, 28), 'aes-256-gcm', $clave, OPENSSL_RAW_DATA, substr($bin, 0, 12), substr($bin, 12, 16));
    return $plano === false ? null : $plano;
}
