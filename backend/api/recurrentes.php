<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/finanzas.php';
$user   = requireAuth();
$uid    = $user['id'];
$db     = getDB();
$method = $_SERVER['REQUEST_METHOD'];

// ── GET: lista + estado aplicado este mes ─────────
if ($method === 'GET') {
    $anio = (int)($_GET['anio'] ?? date('Y'));
    $mes  = (int)($_GET['mes']  ?? date('n'));

    $items = recurrentesDelMes($db, (int)$uid, $anio, $mes);
    $total = array_reduce($items, fn($s, $r) => $s + (float)$r['monto'], 0);
    ok(['items' => $items, 'total' => $total, 'anterior' => quedoSinPagar($db, (int)$uid, $anio, $mes)['recurrentes']]);
}

// ── POST: crear recurrente O aplicar al mes ───────
if ($method === 'POST') {
    $b      = body();
    $action = $b['action'] ?? '';

    // ── Aplicar: crear transacción + marcar como aplicado
    if ($action === 'aplicar') {
        $rid  = (int)($b['id']   ?? 0);
        $anio = (int)($b['anio'] ?? date('Y'));
        $mes  = (int)($b['mes']  ?? date('n'));
        if (!$rid) err('ID requerido.');

        // Calcular días del mes correctamente
        $diasMes = (int)date('t', mktime(0,0,0, $mes, 1, $anio));

        $db->beginTransaction();
        try {
            // FOR UPDATE: dos clics seguidos se procesan de a uno, no en paralelo
            $r = $db->prepare("SELECT * FROM gastos_recurrentes WHERE id=? AND usuario_id=? FOR UPDATE");
            $r->execute([$rid, $uid]);
            $rec = $r->fetch();
            if (!$rec) { $db->rollBack(); err('No encontrado.', 404); }

            // Ya pagada este mes (y su gasto sigue vigente) → no duplicar
            $ya = $db->prepare("SELECT t.id FROM recurrentes_aplicados ra
                                JOIN transacciones t ON t.id = ra.transaccion_id AND t.eliminada_at IS NULL
                                WHERE ra.recurrente_id=? AND ra.anio=? AND ra.mes=?");
            $ya->execute([$rid, $anio, $mes]);
            if ($ya->fetch()) { $db->rollBack(); err('Esta cuenta ya está pagada este mes.', 409); }

            // Monto y fecha reales (la luz o el agua cambian mes a mes)
            $monto = montoReq($b['monto'] ?? $rec['monto']);
            $dia   = $rec['dia_mes'] ? min((int)$rec['dia_mes'], $diasMes) : 1;
            $fecha = fechaReq($b['fecha'] ?? sprintf('%04d-%02d-%02d', $anio, $mes, $dia));

            $db->prepare("INSERT INTO transacciones
                          (usuario_id, fecha, monto, tipo, categoria_id, subcategoria_id, descripcion)
                          VALUES (?,?,?,'gasto',?,?,?)")
               ->execute([$uid, $fecha, $monto,
                          $rec['categoria_id'], $rec['subcategoria_id'], $rec['descripcion']]);
            $txId = (int)$db->lastInsertId();

            $db->prepare("INSERT INTO recurrentes_aplicados (recurrente_id, anio, mes, transaccion_id) VALUES (?,?,?,?)
                          ON DUPLICATE KEY UPDATE transaccion_id = VALUES(transaccion_id)")
               ->execute([$rid, $anio, $mes, $txId]);

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            errSafe($e);
        }
        ok(['id' => $txId]);
    }

    // ── Lo de meses anteriores ya se pagó, aunque no se anotó
    if ($action === 'anterior_pagado') {
        $prev = date('Y-m', strtotime('first day of last month'));
        $db->prepare("UPDATE gastos_recurrentes SET pagada_hasta = ? WHERE usuario_id = ? AND COALESCE(pagada_hasta, '') < ?")
           ->execute([$prev, $uid, $prev]);
        ok();
    }
    if ($action === 'reabrir') {
        $db->prepare("UPDATE gastos_recurrentes SET pagada_hasta = NULL WHERE id = ? AND usuario_id = ?")->execute([(int)($b['id'] ?? 0), $uid]);
        ok();
    }

    // ── Crear nuevo recurrente
    $desc = trim($b['descripcion'] ?? '');
    if (!$desc) err('Descripción requerida.');

    $db->prepare("INSERT INTO gastos_recurrentes
                  (usuario_id, descripcion, monto, categoria_id, subcategoria_id, dia_mes)
                  VALUES (?,?,?,?,?,?)")
       ->execute([
           $uid,
           $desc,
           montoReq($b['monto'] ?? 0),
           $cat = categoriaPropia($db, (int)$uid, $b['categoria_id'] ?? null),
           subcategoriaDe($db, $cat, $b['subcategoria_id'] ?? null),
           diaReq($b['dia_mes'] ?? null),
       ]);
    ok(['id' => (int)$db->lastInsertId()], 201);
}

// ── PUT: editar recurrente ────────────────────────
if ($method === 'PUT') {
    $b  = body();
    $id = (int)($b['id'] ?? 0);
    if (!$id) err('ID requerido.');

    $db->prepare("UPDATE gastos_recurrentes
                  SET descripcion=?, monto=?, categoria_id=?, subcategoria_id=?, dia_mes=?
                  WHERE id=? AND usuario_id=?")
       ->execute([
           trim($b['descripcion']),
           montoReq($b['monto'] ?? 0),
           $cat = categoriaPropia($db, (int)$uid, $b['categoria_id'] ?? null),
           subcategoriaDe($db, $cat, $b['subcategoria_id'] ?? null),
           diaReq($b['dia_mes'] ?? null),
           $id, $uid,
       ]);
    ok();
}

// ── DELETE ────────────────────────────────────────
if ($method === 'DELETE') {
    $id = (int)($_GET['id'] ?? 0);
    if (!$id) err('ID requerido.');
    $db->prepare("DELETE FROM gastos_recurrentes WHERE id=? AND usuario_id=?")->execute([$id, $uid]);
    ok();
}

err('Método no permitido.', 405);
