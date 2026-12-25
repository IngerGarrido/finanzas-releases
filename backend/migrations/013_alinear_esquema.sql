-- Alinea todas las instalaciones al mismo esquema. Según cómo se instaló
-- (schema.sql antiguo o migraciones) faltaban columnas o tablas distintas.
CREATE TABLE IF NOT EXISTS presupuesto_metas (
  id                  INT AUTO_INCREMENT PRIMARY KEY,
  usuario_id          INT NOT NULL,
  anio                SMALLINT NOT NULL,
  mes                 TINYINT NOT NULL,
  ingreso_planificado DECIMAL(12,2) NOT NULL DEFAULT 0,
  necesidades_pct     DECIMAL(5,2) DEFAULT 50.00,
  discrecionales_pct  DECIMAL(5,2) DEFAULT 30.00,
  ahorro_pct          DECIMAL(5,2) DEFAULT 20.00,
  UNIQUE KEY uk_meta (usuario_id, anio, mes),
  FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE presupuesto_metas
  ADD COLUMN IF NOT EXISTS ingreso_planificado DECIMAL(12,2) NOT NULL DEFAULT 0;

ALTER TABLE usuarios
  ADD COLUMN IF NOT EXISTS created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP;

ALTER TABLE sesiones
  ADD COLUMN IF NOT EXISTS creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP;

ALTER TABLE tarjetas
  ADD COLUMN IF NOT EXISTS fecha_emision TINYINT DEFAULT NULL;

ALTER TABLE tarjeta_gastos_fijos
  ADD COLUMN IF NOT EXISTS dia_cobro TINYINT DEFAULT NULL;
