-- "Ya está pagada, aunque no lo anoté": cierra los meses hasta 'YYYY-MM' sin crear gastos.
ALTER TABLE tarjetas
  ADD COLUMN IF NOT EXISTS pagada_hasta CHAR(7) DEFAULT NULL;

ALTER TABLE tarjetas
  ADD COLUMN IF NOT EXISTS pagada_el DATETIME DEFAULT NULL;

-- Compra en cuotas que se terminó de pagar antes de tiempo: no se cobra después de este mes.
ALTER TABLE tarjeta_cuotas
  ADD COLUMN IF NOT EXISTS saldada_hasta CHAR(7) DEFAULT NULL;

ALTER TABLE gastos_recurrentes
  ADD COLUMN IF NOT EXISTS pagada_hasta CHAR(7) DEFAULT NULL;
