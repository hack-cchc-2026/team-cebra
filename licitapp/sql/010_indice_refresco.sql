-- Con el histórico (cientos de miles de licitaciones), la tarjeta de estado del panel no puede recorrer la tabla
-- para saber cuándo se refrescó por última vez desde la API: índice para MAX(refreshed_at). Se crea en línea.
ALTER TABLE licitaciones ADD KEY idx_refrescada (refreshed_at), ALGORITHM=INPLACE, LOCK=NONE;
