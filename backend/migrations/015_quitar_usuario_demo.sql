-- El instalador antiguo dejaba activo un usuario demo con clave pública.
-- Se desactiva solo si conserva esa clave, no tiene datos propios y hay otra cuenta activa.
UPDATE usuarios u
JOIN (SELECT COUNT(*) AS n FROM usuarios WHERE activo = 1 AND email <> 'inger@pagos.local') otros
SET u.activo = 0, u.is_admin = 0
WHERE u.email = 'inger@pagos.local'
  AND u.password_hash = '$2y$12$XfScaJ0a605Q7MmAI1V2puE.30aZy2utEsfD.KcaTGDjR9D0ewoLS'
  AND otros.n > 0
  AND NOT EXISTS (SELECT 1 FROM transacciones t WHERE t.usuario_id = u.id)
  AND NOT EXISTS (SELECT 1 FROM ingresos i WHERE i.usuario_id = u.id)
  AND NOT EXISTS (SELECT 1 FROM tarjetas c WHERE c.usuario_id = u.id);

-- Si nadie activo quedó como administrador, lo es la primera cuenta activa
UPDATE usuarios u
JOIN (SELECT MIN(id) AS id FROM usuarios WHERE activo = 1) p ON p.id = u.id
JOIN (SELECT COUNT(*) AS n FROM usuarios WHERE activo = 1 AND is_admin = 1) a
SET u.is_admin = 1
WHERE a.n = 0;
