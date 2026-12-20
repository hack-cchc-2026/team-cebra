<?php
// Condiciones compartidas por el registro. Independientes del antiguo sitio comercial.
require_once __DIR__ . '/web.php';
require_once __DIR__ . '/vistas.php';

function datoLegal(string $clave): string
{
    $marcadores = ['SITIO_RAZON_SOCIAL' => '[Razón social]', 'SITIO_RUT' => '[RUT]', 'SITIO_DOMICILIO' => '[Domicilio]'];
    return (string) env($clave, $marcadores[$clave] ?? '[' . $clave . ']');
}

function paginaLegal(string $ruta, string $titulo, string $descripcion, string $vigencia, array $secciones): void
{
    header('X-Frame-Options: DENY');
    ?><!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($titulo) ?> · Licitadorapp</title><?= enlacesFuentes() ?>
<link rel="stylesheet" href="<?= e(versionAsset('panel.css')) ?>">
<link rel="stylesheet" href="<?= e(versionAsset('login.css')) ?>"></head>
<body class="acceso-pagina"><main class="texto-legal">
<a href="<?= e(url('registro.php')) ?>">Volver al registro</a>
<h1><?= e($titulo) ?></h1><p>Vigente desde el <?= e($vigencia) ?>.</p>
<?php foreach ($secciones as $subtitulo => $parrafos): ?>
<h2><?= e($subtitulo) ?></h2><?php foreach ((array) $parrafos as $p): ?><p><?= $p ?></p><?php endforeach; ?>
<?php endforeach; ?>
</main></body></html><?php
}
