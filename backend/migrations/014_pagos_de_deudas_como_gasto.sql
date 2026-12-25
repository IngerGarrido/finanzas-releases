-- El pago de una deuda puede anotarse también como gasto (igual que la tarjeta).
ALTER TABLE gastos_pendientes_pagos
  ADD COLUMN IF NOT EXISTS transaccion_id INT DEFAULT NULL;

ALTER TABLE gastos_pendientes_pagos
  ADD INDEX IF NOT EXISTS idx_pago_tx (transaccion_id);
