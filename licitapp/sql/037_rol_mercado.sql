-- Rol de mercado (Fase 1): cada cuenta es ofertante o demandante (un solo tipo por cuenta, decisión del owner).
--   ofertante  = busca y oferta en licitaciones (el panel actual, por defecto).
--   demandante = publica licitaciones privadas (invita a ofertantes).
-- Aditiva y retrocompatible: las cuentas existentes quedan en 'ofertante' por el DEFAULT. accounts es una
-- tabla chica, así que un ADD COLUMN normal basta (sin los trucos INPLACE/LOCK de licitaciones en sql/035).
-- Idempotente: ADD COLUMN IF NOT EXISTS es no-op la segunda vez (MariaDB 10.4+).
ALTER TABLE accounts
    ADD COLUMN IF NOT EXISTS tipo ENUM('ofertante','demandante') NOT NULL DEFAULT 'ofertante';
