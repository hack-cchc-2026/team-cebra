-- Montos en CLP absurdos frente al estimado de su licitación (más de 20 veces, con estimado de al menos $100.000):
-- errores de digitación del ZIP (p. ej. $774.000 millones adjudicados sobre $12,5 millones estimados) que inflaban el
-- mercado, la cuota y los competidores. Quedan nulos; los montos originales siguen en total_ofertado / total_adjudicado.
-- La ingesta aplica la misma regla desde ahora (montoPlausibleSegun en config/normalizar.php).
UPDATE ofertas o JOIN licitaciones l ON l.id = o.licitacion_id
SET o.total_adjudicado_clp = NULL
WHERE l.moneda = 'CLP' AND l.monto_estimado >= 100000 AND o.total_adjudicado_clp > 20 * l.monto_estimado;

UPDATE ofertas o JOIN licitaciones l ON l.id = o.licitacion_id
SET o.total_ofertado_clp = NULL
WHERE l.moneda = 'CLP' AND l.monto_estimado >= 100000 AND o.total_ofertado_clp > 20 * l.monto_estimado;

UPDATE licitaciones
SET monto_adjudicado_clp = NULL
WHERE moneda = 'CLP' AND monto_estimado >= 100000 AND monto_adjudicado_clp > 20 * monto_estimado;
