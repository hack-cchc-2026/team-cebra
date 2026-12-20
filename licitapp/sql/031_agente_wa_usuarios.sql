-- Agente de WhatsApp (Fase 1): el número se ata a un USUARIO del panel, no a la cuenta.
-- whatsapp_phone en E.164 solo dígitos (sin + ni espacios), único cuando no es null (MySQL permite
-- varios NULL en un índice único). whatsapp_activo enciende o apaga el agente para esa persona.
ALTER TABLE usuarios
    ADD COLUMN whatsapp_phone VARCHAR(20) NULL AFTER es_superadmin,
    ADD COLUMN whatsapp_activo TINYINT(1) NOT NULL DEFAULT 0 AFTER whatsapp_phone,
    ADD UNIQUE KEY uq_whatsapp_phone (whatsapp_phone);
