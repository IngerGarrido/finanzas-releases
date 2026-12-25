<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/finanzas.php';
$user   = requireAuth();
$uid    = $user['id'];
$db     = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$uri    = $_SERVER['PATH_INFO'] ?? '/tarjeta';

// ── GET ───────────────────────────────────────────
if ($method === 'GET') {
    $anio = (int)($_GET['anio'] ?? date('Y'));
    $mes  = (int)($_GET['mes']  ?? date('n'));
    ok(['tarjetas' => tarjetasDelMes($db, (int)$uid, $anio, $mes),
        'anterior' => quedoSinPagar($db, (int)$uid, $anio, $mes)['tarjeta']]);
}

// ── POST ──────────────────────────────────────────
if ($method === 'POST') {
    $b    = body();
    $tipo = $b['tipo'] ?? 'tarjeta';

    // ── Registrar un pago (parcial o total) como transacción (gasto) ──
    if (($b['action'] ?? '') === 'registrar_pago') {
        $tid   = (int)($b['tarjeta_id'] ?? 0);
        $monto = (float)($b['monto'] ?? 0);
        $nota  = trim($b['nota'] ?? '');
        $fecha = fechaReq($b['fecha'] ?? date('Y-m-d'));
        if ($monto <= 0) err('Ingresa un monto válido.');

        // Verificar pertenencia + obtener nombre
        $chk = $db->prepare("SELECT nombre FROM tarjetas WHERE id = ? AND usuario_id = ?");
        $chk->execute([$tid, $uid]);
        $tarjeta = $chk->fetch();
        if (!$tarjeta) err('Tarjeta no encontrada.', 404);

        // Mes de la cuenta que se paga (el que se está mirando). Puede ser distinto al
        // de la fecha: la cuenta de enero se puede pagar el 28 de diciembre.
        $anio = (int)($b['anio'] ?? substr($fecha, 0, 4));
        $mes  = (int)($b['mes']  ?? substr($fecha, 5, 2));
        if ($mes < 1 || $mes > 12) err('Mes inválido.');
        $desc = 'Pago tarjeta ' . $tarjeta['nombre'] . ($nota ? ' — ' . $nota : '');

        $db->beginTransaction();
        try {
            $db->prepare("INSERT INTO transacciones (usuario_id, fecha, monto, tipo, descripcion)
                          VALUES (?,?,?, 'gasto', ?)")
               ->execute([$uid, $fecha, $monto, $desc]);
            $txId = (int)$db->lastInsertId();

            $db->prepare("INSERT INTO tarjeta_pagos (tarjeta_id, anio, mes, fecha, monto, nota, transaccion_id)
                          VALUES (?,?,?,?,?,?,?)")
               ->execute([$tid, $anio, $mes, $fecha, $monto, $nota ?: null, $txId]);

            $db->commit();
            ok(['id' => $txId, 'monto' => $monto]);
        } catch (\Throwable $e) {
            $db->rollBack();
            errSafe($e);
        }
    }

    // ── Ya está pagada, pero no se anotó: cierra los meses sin crear gastos ──
    if (($b['action'] ?? '') === 'al_dia') {
        $tid   = (int)($b['tarjeta_id'] ?? 0);
        $hasta = (string)($b['hasta'] ?? '');
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $hasta) || $hasta > date('Y-m')) err('Mes inválido.');
        $chk = $db->prepare("SELECT id FROM tarjetas WHERE id = ? AND usuario_id = ?");
        $chk->execute([$tid, $uid]);
        if (!$chk->fetch()) err('Tarjeta no encontrada.', 404);

        $db->beginTransaction();
        try {
            $db->prepare("UPDATE tarjetas SET pagada_hasta = ?, pagada_el = NOW(), saldo_arrastrado = 0 WHERE id = ?")->execute([$hasta, $tid]);
            // Pagada completa: las cuotas que quedaban de esas compras ya no se cobran
            if (!empty($b['completa'])) {
                $db->prepare("UPDATE tarjeta_cuotas SET saldada_hasta = ?
                              WHERE tarjeta_id = ? AND saldada_hasta IS NULL AND DATE_FORMAT(fecha_primer_pago, '%Y-%m') <= ?")
                   ->execute([$hasta, $tid, $hasta]);
            }
            $db->commit();
        } catch (\Throwable $e) { $db->rollBack(); errSafe($e); }
        ok();
    }
    if (($b['action'] ?? '') === 'reabrir') {
        $tid = (int)($b['tarjeta_id'] ?? 0);
        $db->prepare("UPDATE tarjeta_cuotas c JOIN tarjetas t ON t.id = c.tarjeta_id SET c.saldada_hasta = NULL WHERE t.id = ? AND t.usuario_id = ?")->execute([$tid, $uid]);
        $db->prepare("UPDATE tarjetas SET pagada_hasta = NULL, pagada_el = NULL WHERE id = ? AND usuario_id = ?")->execute([$tid, $uid]);
        ok();
    }
    // El aviso "del mes anterior quedaron…": todo eso ya se pagó
    if (($b['action'] ?? '') === 'anterior_pagado') {
        $prev = date('Y-m', strtotime('first day of last month'));
        $db->prepare("UPDATE tarjetas SET pagada_hasta = ?, pagada_el = NOW() WHERE usuario_id = ? AND COALESCE(pagada_hasta, '') < ?")
           ->execute([$prev, $uid, $prev]);
        ok();
    }

    if ($tipo === 'tarjeta') {
        if (!trim($b['nombre'] ?? '')) err('Nombre requerido.');
        $db->prepare("
            INSERT INTO tarjetas (usuario_id, nombre, banco, ultimos_4, fecha_emision, fecha_facturacion, dia_pago, limite_credito, saldo_arrastrado)
            VALUES (?,?,?,?,?,?,?,?,?)
        ")->execute([
            $uid, trim($b['nombre']), trim($b['banco'] ?? ''),
            trim($b['ultimos_4'] ?? ''),
            ($b['fecha_emision'] ?? '') ?: null, diaReq($b['fecha_facturacion'] ?? null),
            diaReq($b['dia_pago'] ?? null), ($b['limite_credito'] ?? '') ?: null,
            (float)($b['saldo_arrastrado'] ?? 0),
        ]);
        ok(['id' => (int)$db->lastInsertId()], 201);
    }

    $tarjetaId = (int)($b['tarjeta_id'] ?? 0);
    // Verificar pertenencia
    $chk = $db->prepare("SELECT id FROM tarjetas WHERE id = ? AND usuario_id = ?");
    $chk->execute([$tarjetaId, $uid]);
    if (!$chk->fetch()) err('Tarjeta no encontrada.', 404);

    if ($tipo === 'fijo') {
        if (!trim($b['nombre'] ?? '') || !($b['monto'] ?? 0)) err('Nombre y monto requeridos.');
        $db->prepare("INSERT INTO tarjeta_gastos_fijos (tarjeta_id, nombre, monto, dia_cobro, categoria_id) VALUES (?,?,?,?,?)")
           ->execute([$tarjetaId, trim($b['nombre']), (float)$b['monto'], diaReq($b['dia_cobro'] ?? null), categoriaPropia($db, (int)$uid, $b['categoria_id'] ?? null)]);
        ok(['id' => (int)$db->lastInsertId()], 201);
    }

    if ($tipo === 'cuota') {
        $req = ['descripcion','fecha_compra','monto_cuota','n_total_cuotas','fecha_primer_pago'];
        foreach ($req as $k) if (empty($b[$k])) err('Completa todos los campos de la compra en cuotas.');
        fechaReq($b['fecha_compra']); fechaReq($b['fecha_primer_pago']);
        $db->prepare("
            INSERT INTO tarjeta_cuotas (tarjeta_id, descripcion, fecha_compra, monto_total, monto_cuota, n_total_cuotas, cuota_actual, fecha_primer_pago, categoria_id)
            VALUES (?,?,?,?,?,?,?,?,?)
        ")->execute([
            $tarjetaId, trim($b['descripcion']), $b['fecha_compra'],
            (float)($b['monto_total'] ?? ($b['monto_cuota'] * $b['n_total_cuotas'])),
            (float)$b['monto_cuota'], (int)$b['n_total_cuotas'],
            (int)($b['cuota_actual'] ?? 1), $b['fecha_primer_pago'], categoriaPropia($db, (int)$uid, $b['categoria_id'] ?? null),
        ]);
        ok(['id' => (int)$db->lastInsertId()], 201);
    }

    err('Tipo inválido.');
}

// ── PUT ───────────────────────────────────────────
if ($method === 'PUT') {
    $b    = body();
    $id   = (int)($b['id'] ?? 0);
    $tipo = $b['tipo'] ?? 'tarjeta';

    if ($tipo === 'tarjeta') {
        $db->prepare("
            UPDATE tarjetas SET nombre=?, banco=?, ultimos_4=?, fecha_emision=?, fecha_facturacion=?, dia_pago=?, limite_credito=?, saldo_arrastrado=?, activa=?
            WHERE id=? AND usuario_id=?
        ")->execute([
            trim($b['nombre']), trim($b['banco'] ?? ''), trim($b['ultimos_4'] ?? ''),
            ($b['fecha_emision'] ?? '') ?: null, diaReq($b['fecha_facturacion'] ?? null),
            diaReq($b['dia_pago'] ?? null), ($b['limite_credito'] ?? '') ?: null,
            (float)($b['saldo_arrastrado'] ?? 0),
            (int)($b['activa'] ?? 1), $id, $uid,
        ]);
        ok();
    }

    if ($tipo === 'fijo') {
        $db->prepare("UPDATE tarjeta_gastos_fijos f
                      JOIN tarjetas t ON f.tarjeta_id = t.id
                      SET f.nombre=?, f.monto=?, f.dia_cobro=?, f.activo=?, f.categoria_id=?
                      WHERE f.id=? AND t.usuario_id=?")
           ->execute([trim($b['nombre']), (float)$b['monto'], diaReq($b['dia_cobro'] ?? null), (int)($b['activo'] ?? 1), categoriaPropia($db, (int)$uid, $b['categoria_id'] ?? null), $id, $uid]);
        ok();
    }

    if ($tipo === 'cuota') {
        $db->prepare("UPDATE tarjeta_cuotas c
                      JOIN tarjetas t ON c.tarjeta_id = t.id
                      SET c.descripcion=?, c.fecha_compra=?, c.fecha_primer_pago=?,
                          c.monto_cuota=?, c.monto_total=?, c.n_total_cuotas=?, c.categoria_id=?
                      WHERE c.id=? AND t.usuario_id=?")
           ->execute([trim($b['descripcion']), fechaReq($b['fecha_compra'] ?? ''), fechaReq($b['fecha_primer_pago'] ?? ''),
                      montoReq($b['monto_cuota'] ?? 0), (float)$b['monto_cuota'] * max(1, (int)$b['n_total_cuotas']),
                      max(1, (int)$b['n_total_cuotas']), categoriaPropia($db, (int)$uid, $b['categoria_id'] ?? null), $id, $uid]);
        ok();
    }

    err('Tipo inválido.');
}

// ── DELETE ────────────────────────────────────────
if ($method === 'DELETE') {
    $id   = (int)($_GET['id'] ?? 0);
    $tipo = $_GET['tipo'] ?? 'tarjeta';

    if ($tipo === 'tarjeta') {
        $db->prepare("DELETE FROM tarjetas WHERE id = ? AND usuario_id = ?")->execute([$id, $uid]);
        ok();
    }
    if ($tipo === 'fijo') {
        $db->prepare("DELETE f FROM tarjeta_gastos_fijos f
                      JOIN tarjetas t ON f.tarjeta_id = t.id
                      WHERE f.id = ? AND t.usuario_id = ?")
           ->execute([$id, $uid]);
        ok();
    }
    if ($tipo === 'cuota') {
        $db->prepare("DELETE c FROM tarjeta_cuotas c
                      JOIN tarjetas t ON c.tarjeta_id = t.id
                      WHERE c.id = ? AND t.usuario_id = ?")
           ->execute([$id, $uid]);
        ok();
    }
    if ($tipo === 'pago') {
        // Borra el pago y su transacción asociada
        $row = $db->prepare("SELECT p.transaccion_id FROM tarjeta_pagos p
                             JOIN tarjetas t ON p.tarjeta_id = t.id
                             WHERE p.id = ? AND t.usuario_id = ?");
        $row->execute([$id, $uid]);
        $pago = $row->fetch();
        if (!$pago) err('Pago no encontrado.', 404);

        $db->prepare("DELETE FROM tarjeta_pagos WHERE id = ?")->execute([$id]);
        if ($pago['transaccion_id']) {
            $db->prepare("DELETE FROM transacciones WHERE id = ? AND usuario_id = ?")
               ->execute([(int)$pago['transaccion_id'], $uid]);
        }
        ok();
    }
    err('Tipo inválido.');
}

err('Método no permitido.', 405);
