<?php
/**
 * Corre todos los tests: php tests/run.php
 */

$tests = ['ingesta_zip.php', 'afinidad.php', 'cuota_cola.php', 'refresco_api.php', 'endpoints.php', 'permisos_api.php', 'panel.php', 'usuarios.php', 'agente_wa.php', 'agente_wa_intake.php', 'agente_wa_mercado.php', 'busqueda.php', 'seguimiento.php', 'inteligencia.php', 'competidores.php', 'logos_compradores.php', 'cuentas.php', 'expediente.php', 'ofertas.php', 'agente_api.php', 'pipelines.php', 'compra_agil.php', 'bandeja.php', 'fuentes_oficiales.php', 'alertas.php', 'actualizaciones.php', 'plataforma.php', 'panorama.php', 'precios.php', 'calibracion.php', 'contacto.php', 'boletin.php', 'proveedores.php', 'licitaciones_privadas.php', 'rol_mercado.php', 'licitaciones_privadas_fase2.php', 'licitaciones_privadas_fase3.php', 'consentimiento_wa.php', 'viabilidad.php', 'propuestas.php', 'auditoria_inadmisibilidad.php', 'documentos_oferta.php', 'presupuesto_oferta.php', 'propuesta_comercial.php', 'propuesta_fases.php', 'comercial_wa.php', 'documentos_wa.php', 'filtro_ubicacion.php', 'zonas_santiago.php', 'geo_chile.php', 'filtro_monto.php'];
$fallidos = [];
$tests[] = 'navegacion_minimalista.php';
foreach ($tests as $test) {
    echo "\n===== $test =====\n";
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . "/$test"), $codigo);
    if ($codigo !== 0) {
        $fallidos[] = $test;
    }
}
echo "\n" . ($fallidos ? 'FALLARON: ' . implode(', ', $fallidos) : 'TODOS LOS TESTS OK') . "\n";
exit($fallidos ? 1 : 0);
