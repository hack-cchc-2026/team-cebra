-- Superadministrador: dueño u operador de la plataforma (no de una empresa). Ve el estado del sistema y actualiza
-- los datos de Mercado Público, que son comunes a todas las empresas. Se asigna solo por línea de comandos:
--   php bin/crear_cuenta.php --superadmin=correo@dominio.test
ALTER TABLE usuarios ADD COLUMN es_superadmin TINYINT(1) NOT NULL DEFAULT 0 AFTER rol;
