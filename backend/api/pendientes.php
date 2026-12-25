<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/finanzas.php';
$user   = requireAuth();
$uid    = $user['id'];
$db     = getDB();
$method = $_SERVER['REQUEST_METHOD'];

// Edita un pago propio y, si está anotado como gasto, también ese gasto
function editarPagoDeuda(PDO $db, int $uid, array $b): never {
    $id    = (int)($b['id'] ?? 0);
    $fecha = fechaReq($b['fecha'] ?? '');
    $monto = montoReq($b['monto'] ?? 0);
    $db->prepare("UPDATE gastos_pendientes_pagos pp
                  JOIN gastos_pendientes p ON pp.pendiente_id = p.id
                  LEFT JOIN transacciones t ON t.id = pp.transaccion_id
                  SET pp.fecha = ?, pp.monto = ?, t.fecha = ?, t.monto = ?
                  WHERE pp.id = ? AND p.usuario_id = ?")
       ->execute([$fecha, $monto, $fecha, $monto, $id, $uid]);
    ok();
}

if ($method === 'GET') {
    ok(deudas($db, (int)$uid));
}

if ($method === 'POST') {
    $b      = body();
    $action = $b['action'] ?? '';

    // Editar pago individual (PUT bloqueado en algunos hostings → usamos POST)
    if ($action === 'edit_pago') {
        editarPagoDeuda($db, (int)$uid, $b);
    }

    // Agregar pago a pendiente existente
    if (isset($b['pendiente_id'])) {
        $pid = (int)$b['pendiente_id'];
        $chk = $db->prepare("SELECT persona, descripcion FROM gastos_pendientes WHERE id = ? AND usuario_id = ?");
        $chk->execute([$pid, $uid]);
        $deuda = $chk->fetch();
        if (!$deuda) err('Deuda no encontrada.', 404);
        $fecha = fechaReq($b['fecha'] ?? '');
        $monto = montoReq($b['monto'] ?? 0);

        $db->beginTransaction();
        try {
            $txId = null;
            if (!empty($b['como_gasto'])) {
                $desc = mb_substr('Pago a ' . $deuda['persona'] . ($deuda['descripcion'] ? ' — ' . $deuda['descripcion'] : ''), 0, 255);
                $db->prepare("INSERT INTO transacciones (usuario_id, fecha, monto, tipo, descripcion) VALUES (?,?,?,'gasto',?)")
                   ->execute([$uid, $fecha, $monto, $desc]);
                $txId = (int)$db->lastInsertId();
            }
            $db->prepare("INSERT INTO gastos_pendientes_pagos (pendiente_id, fecha, monto, transaccion_id) VALUES (?,?,?,?)")
               ->execute([$pid, $fecha, $monto, $txId]);
            $nuevo = (int)$db->lastInsertId();
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            errSafe($e);
        }
        ok(['id' => $nuevo], 201);
    }

    // Nuevo pendiente
    if (!trim($b['persona'] ?? '') || !($b['monto_total'] ?? 0)) err('Escribe a quién le debes y el monto.');
    $db->prepare("INSERT INTO gastos_pendientes (usuario_id, persona, descripcion, monto_total, fecha_limite) VALUES (?,?,?,?,?)")
       ->execute([$uid, trim($b['persona']), trim($b['descripcion'] ?? ''), montoReq($b['monto_total'] ?? 0), !empty($b['fecha_limite']) ? fechaReq($b['fecha_limite']) : null]);
    ok(['id' => (int)$db->lastInsertId()], 201);
}

if ($method === 'PUT') {
    $b    = body();
    $id   = (int)($b['id'] ?? 0);
    $tipo = $b['tipo'] ?? 'pendiente';
    if (!$id) err('ID requerido.');

    if ($tipo === 'pago') {
        editarPagoDeuda($db, (int)$uid, $b);
    } else {
        // Editar el pendiente principal
        $db->prepare("UPDATE gastos_pendientes SET persona=?, descripcion=?, monto_total=?, fecha_limite=?
                      WHERE id=? AND usuario_id=?")
           ->execute([trim($b['persona']), trim($b['descripcion'] ?? ''), montoReq($b['monto_total'] ?? 0), !empty($b['fecha_limite']) ? fechaReq($b['fecha_limite']) : null, $id, $uid]);
    }
    ok();
}

if ($method === 'DELETE') {
    $id   = (int)($_GET['id'] ?? 0);
    $tipo = $_GET['tipo'] ?? 'pendiente';

    if ($tipo === 'pago') {
        // Si el pago estaba anotado como gasto, ese gasto va a la papelera
        $db->prepare("UPDATE transacciones t
                      JOIN gastos_pendientes_pagos pp ON pp.transaccion_id = t.id
                      JOIN gastos_pendientes p ON pp.pendiente_id = p.id
                      SET t.eliminada_at = NOW()
                      WHERE pp.id = ? AND p.usuario_id = ?")
           ->execute([$id, $uid]);
        $db->prepare("DELETE pp FROM gastos_pendientes_pagos pp
                      JOIN gastos_pendientes p ON pp.pendiente_id = p.id
                      WHERE pp.id = ? AND p.usuario_id = ?")
           ->execute([$id, $uid]);
    } else {
        $db->prepare("DELETE FROM gastos_pendientes WHERE id = ? AND usuario_id = ?")
           ->execute([$id, $uid]);
    }
    ok();
}

err('Método no permitido.', 405);
