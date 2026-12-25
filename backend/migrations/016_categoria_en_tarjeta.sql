-- Categoría de cada compra y cargo fijo de tarjeta: al pagar la tarjeta, el pago
-- se reparte entre estas categorías en Resumen, Presupuesto y Análisis.
ALTER TABLE tarjeta_cuotas
  ADD COLUMN IF NOT EXISTS categoria_id INT DEFAULT NULL;

ALTER TABLE tarjeta_gastos_fijos
  ADD COLUMN IF NOT EXISTS categoria_id INT DEFAULT NULL;
