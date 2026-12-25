<?php
/**
 * Cálculos compartidos entre Resumen y Por pagar.
 * Un solo lugar para que las pantallas nunca muestren cifras distintas.
 */

/** ¿El período es el mes en curso (0), pasado (-1) o futuro (1)? */
function comparaPeriodo(int $anio, int $mes): int {
    return ($anio * 100 + $mes) <=> (int)date('Ym');
}

/**
 * Tarjetas activas con sus cargos fijos, cuotas y pagos del mes indicado.
 * Las cuotas se cuentan por mes calendario: la cuota N cae en el mes
 * (primer pago + N-1), sin importar el día en que se consulte.
 */
function tarjetasDelMes(PDO $db, int $uid, int $anio, int $mes): array {
    $st = $db->prepare("SELECT * FROM tarjetas WHERE usuario_id = ? AND activa = 1 ORDER BY nombre");
    $st->execute([$uid]);
    $tarjetas = $st->fetchAll();
    if (!$tarjetas) return [];

    $ym  = sprintf('%04d-%02d', $anio, $mes);
    $ids = array_column($tarjetas, 'id');
    $ph  = implode(',', array_fill(0, count($ids), '?'));

    $st = $db->prepare("SELECT * FROM tarjeta_gastos_fijos WHERE tarjeta_id IN ($ph) AND activo = 1 ORDER BY nombre");
    $st->execute($ids);
    $fijos = [];
    foreach ($st->fetchAll() as $f) $fijos[$f['tarjeta_id']][] = $f;

    $st = $db->prepare("SELECT *, DATE_ADD(fecha_primer_pago, INTERVAL (n_total_cuotas - 1) MONTH) AS fecha_termino
                        FROM tarjeta_cuotas WHERE tarjeta_id IN ($ph) ORDER BY fecha_compra DESC, id DESC");
    $st->execute($ids);
    $cuotas = [];
    foreach ($st->fetchAll() as $q) {
        [$pa, $pm] = array_map('intval', explode('-', $q['fecha_primer_pago']));
        $n     = ($anio * 12 + $mes) - ($pa * 12 + $pm) + 1;   // nº de cuota que toca este mes
        $total = (int)$q['n_total_cuotas'];
        if ($n > $total) continue;                             // ya terminó
        if (($q['saldada_hasta'] ?? null) && $ym > $q['saldada_hasta']) continue;   // se pagó completa antes
        $q['por_empezar']     = $n < 1;
        $q['cuota_calculada'] = max(1, $n);
        $q['cuotas_faltantes'] = $total - $q['cuota_calculada'] + 1;
        $q['total_faltante']  = (float)$q['monto_cuota'] * $q['cuotas_faltantes'];
        $cuotas[$q['tarjeta_id']][] = $q;
    }

    // Un pago cuyo gasto está en la papelera no cuenta como pagado
    $st = $db->prepare("SELECT p.* FROM tarjeta_pagos p
                        LEFT JOIN transacciones t ON t.id = p.transaccion_id
                        WHERE p.tarjeta_id IN ($ph) AND p.anio = ? AND p.mes = ? AND t.eliminada_at IS NULL
                        ORDER BY p.fecha DESC, p.id DESC");
    $st->execute([...$ids, $anio, $mes]);
    $pagos = [];
    foreach ($st->fetchAll() as $p) $pagos[$p['tarjeta_id']][] = $p;

    $esActual = comparaPeriodo($anio, $mes) === 0;
    foreach ($tarjetas as &$t) {
        $id = $t['id'];
        $t['fijos']  = $fijos[$id]  ?? [];
        $t['cuotas'] = $cuotas[$id] ?? [];
        $t['pagos']  = $pagos[$id]  ?? [];
        $t['total_fijos']  = (float)array_sum(array_column($t['fijos'], 'monto'));
        $t['total_cuotas'] = (float)array_sum(array_column(
            array_filter($t['cuotas'], fn($q) => !$q['por_empezar']), 'monto_cuota'));
        $t['total'] = $t['total_fijos'] + $t['total_cuotas'];

        $t['saldo_arrastrado'] = (float)$t['saldo_arrastrado'];
        // La deuda anterior es un dato de hoy: solo se suma en el mes en curso
        $t['deuda_anterior'] = $esActual ? $t['saldo_arrastrado'] : 0.0;
        $t['pagado_mes']     = (float)array_sum(array_column($t['pagos'], 'monto'));
        $t['total_a_pagar']  = $t['total'] + $t['deuda_anterior'];
        $t['pendiente_mes']  = max(0, $t['total_a_pagar'] - $t['pagado_mes']);

        // Mes cerrado con "Ya está pagada": solo queda lo que se agregó después de cerrarlo
        if (mesCerrado($t, $ym)) {
            $nuevo = fn(array $x): bool => $esActual && $x['created_at'] > $t['pagada_el'];
            $cobros = array_sum(array_column(array_filter($t['cuotas'], fn($q) => !$q['por_empezar'] && $nuevo($q)), 'monto_cuota'))
                    + array_sum(array_column(array_filter($t['fijos'], $nuevo), 'monto'));
            $pagado = array_sum(array_column(array_filter($t['pagos'], $nuevo), 'monto'));
            $t['pendiente_mes'] = max(0, (float)$cobros + $t['deuda_anterior'] - (float)$pagado);
        }
    }
    unset($t);
    return $tarjetas;
}

/** ¿Se marcó como pagado, sin anotarlo, hasta ese mes ('YYYY-MM') o uno posterior? */
function mesCerrado(array $x, string $ym): bool {
    return ($x['pagada_hasta'] ?? null) && $x['pagada_hasta'] >= $ym;
}

/** Cuentas fijas con su estado del mes. Pagada = su gasto existe (fuera de la papelera) o el mes se cerró sin anotarlo. */
function recurrentesDelMes(PDO $db, int $uid, int $anio, int $mes): array {
    $st = $db->prepare("
        SELECT r.*, c.nombre AS categoria, s.nombre AS subcategoria,
               t.id AS transaccion_id, t.monto AS monto_pagado, t.fecha AS fecha_pago
        FROM gastos_recurrentes r
        LEFT JOIN categorias c    ON c.id = r.categoria_id
        LEFT JOIN subcategorias s ON s.id = r.subcategoria_id
        LEFT JOIN recurrentes_aplicados ra ON ra.recurrente_id = r.id AND ra.anio = ? AND ra.mes = ?
        LEFT JOIN transacciones t ON t.id = ra.transaccion_id AND t.eliminada_at IS NULL
        WHERE r.usuario_id = ? AND r.activo = 1
        ORDER BY r.dia_mes IS NULL, r.dia_mes, r.descripcion
    ");
    $st->execute([$anio, $mes, $uid]);
    $items = $st->fetchAll();
    foreach ($items as &$r) $r['aplicado'] = $r['transaccion_id'] !== null || mesCerrado($r, sprintf('%04d-%02d', $anio, $mes));
    return $items;
}

/** Deudas con personas, con lo pagado y lo que falta. */
function deudas(PDO $db, int $uid): array {
    $st = $db->prepare("SELECT * FROM gastos_pendientes WHERE usuario_id = ? ORDER BY fecha_limite IS NULL, fecha_limite, persona, id");
    $st->execute([$uid]);
    $items = $st->fetchAll();

    $st = $db->prepare("SELECT pp.* FROM gastos_pendientes_pagos pp
                        JOIN gastos_pendientes p ON p.id = pp.pendiente_id
                        LEFT JOIN transacciones t ON t.id = pp.transaccion_id
                        WHERE p.usuario_id = ? AND t.eliminada_at IS NULL
                        ORDER BY pp.fecha, pp.id");
    $st->execute([$uid]);
    $pagos = [];
    foreach ($st->fetchAll() as $p) $pagos[$p['pendiente_id']][] = $p;

    foreach ($items as &$i) {
        $i['pagos']     = $pagos[$i['id']] ?? [];
        $i['pagado']    = (float)array_sum(array_column($i['pagos'], 'monto'));
        $i['pendiente'] = max(0, (float)$i['monto_total'] - $i['pagado']);
    }
    return $items;
}

/**
 * Todo lo que falta pagar en el mes: cuentas fijas, tarjetas y deudas que
 * vencen ese mes (o ya vencidas, si es el mes en curso).
 * Un mes pasado está cerrado: no queda nada por pagar en él.
 */
function porPagar(PDO $db, int $uid, int $anio, int $mes): array {
    $cmp   = comparaPeriodo($anio, $mes);
    $vacio  = ['count' => 0, 'total' => 0.0, 'vencidas' => 0, 'proximo' => null];
    $grupos = ['recurrentes' => $vacio, 'tarjeta' => $vacio, 'pendientes' => $vacio];
    if ($cmp >= 0) {
        $hoy  = date('Y-m-d');
        $fechaDia = fn($dia) => $dia ? sprintf('%04d-%02d-%02d', $anio, $mes, min((int)$dia, (int)date('t', mktime(0, 0, 0, $mes, 1, $anio)))) : null;
        $suma = function (string $g, float $monto, ?string $vence) use (&$grupos, $hoy) {
            if ($monto <= 0) return;
            $grupos[$g]['count']++; $grupos[$g]['total'] += $monto;
            if (!$vence) return;
            if ($vence < $hoy) $grupos[$g]['vencidas']++;
            elseif (!$grupos[$g]['proximo'] || $vence < $grupos[$g]['proximo']) $grupos[$g]['proximo'] = $vence;
        };
        foreach (recurrentesDelMes($db, $uid, $anio, $mes) as $r) if (!$r['aplicado']) $suma('recurrentes', (float)$r['monto'], $fechaDia($r['dia_mes']));
        foreach (tarjetasDelMes($db, $uid, $anio, $mes) as $t) $suma('tarjeta', $t['pendiente_mes'], $fechaDia($t['dia_pago']));
        $ym = sprintf('%04d-%02d', $anio, $mes);
        foreach (deudas($db, $uid) as $d) {
            if (!$d['fecha_limite']) continue;
            $dm = substr($d['fecha_limite'], 0, 7);
            if ($dm === $ym || ($cmp === 0 && $dm < $ym)) $suma('pendientes', $d['pendiente'], $d['fecha_limite']);
        }
    }
    return ['total' => array_sum(array_column($grupos, 'total'))] + $grupos;
}

/**
 * Lo del mes anterior que nunca se marcó como pagado. Solo se avisa (no se suma):
 * puede que se haya pagado sin anotarlo. Cuenta únicamente lo que ya existía en la app
 * ese mes, y solo cuando se mira el mes en curso.
 */
function quedoSinPagar(PDO $db, int $uid, int $anio, int $mes): array {
    $out = ['recurrentes' => 0.0, 'tarjeta' => 0.0];
    if (comparaPeriodo($anio, $mes) !== 0) return $out;
    $corte = sprintf('%04d-%02d-01', $anio, $mes);
    [$a, $m] = $mes === 1 ? [$anio - 1, 12] : [$anio, $mes - 1];
    $existia = fn(array $x): bool => ($x['created_at'] ?? '') < $corte;

    foreach (recurrentesDelMes($db, $uid, $a, $m) as $r)
        if (!$r['aplicado'] && $existia($r)) $out['recurrentes'] += (float)$r['monto'];
    foreach (tarjetasDelMes($db, $uid, $a, $m) as $t) {
        if (mesCerrado($t, sprintf('%04d-%02d', $a, $m))) continue;
        $cobros = array_merge(array_filter($t['fijos'], $existia),
                              array_map(fn($q) => ['monto' => $q['monto_cuota']],
                                        array_filter($t['cuotas'], fn($q) => !$q['por_empezar'] && $existia($q))));
        $out['tarjeta'] += max(0, (float)array_sum(array_column($cobros, 'monto')) - $t['pagado_mes']);
    }
    return $out;
}

/**
 * Gasto por categoría en un rango [desde, hasta): id de categoría (0 = sin categoría) => monto.
 * El pago de una tarjeta es un solo gasto, así que se reparte entre las categorías de las
 * compras y cargos de la cuenta que pagó. Un pago parcial se reparte en proporción; lo que
 * exceda a las compras (deuda anterior, intereses) queda sin categoría. La suma no cambia.
 */
function gastosPorCategoria(PDO $db, int $uid, string $desde, string $hasta): array {
    $rango = "t.usuario_id = ? AND t.tipo = 'gasto' AND t.eliminada_at IS NULL AND t.fecha >= ? AND t.fecha < ?";
    $st = $db->prepare("SELECT COALESCE(t.categoria_id, 0) AS cat, SUM(t.monto) AS total FROM transacciones t WHERE $rango GROUP BY cat");
    $st->execute([$uid, $desde, $hasta]);
    $out = array_map('floatval', $st->fetchAll(PDO::FETCH_KEY_PAIR));

    // Si a un pago se le puso categoría a mano en Gastos, se respeta
    $st = $db->prepare("SELECT p.tarjeta_id, p.anio, p.mes, SUM(t.monto) AS monto
                        FROM tarjeta_pagos p JOIN transacciones t ON t.id = p.transaccion_id
                        WHERE $rango AND t.categoria_id IS NULL GROUP BY p.tarjeta_id, p.anio, p.mes");
    $st->execute([$uid, $desde, $hasta]);
    $cuentas = [];
    foreach ($st->fetchAll() as $p) {
        $k = $p['anio'] . '-' . $p['mes'];
        $cuentas[$k] ??= array_column(tarjetasDelMes($db, $uid, (int)$p['anio'], (int)$p['mes']), null, 'id');
        $t = $cuentas[$k][$p['tarjeta_id']] ?? null;
        $base = $t ? max($t['total'], $t['pagado_mes']) : 0;
        if ($base <= 0) continue;
        $cobros = array_merge(
            array_map(fn($q) => [$q['categoria_id'] ?? null, $q['monto_cuota']], array_filter($t['cuotas'], fn($q) => !$q['por_empezar'])),
            array_map(fn($f) => [$f['categoria_id'] ?? null, $f['monto']], $t['fijos']));
        foreach ($cobros as [$cat, $monto]) {
            if (!$cat) continue;
            $parte = (float)$p['monto'] * (float)$monto / $base;
            $out[$cat] = ($out[$cat] ?? 0) + $parte;
            $out[0]    = ($out[0] ?? 0) - $parte;
        }
    }
    $out = array_filter(array_map(fn($v) => round($v, 2), $out), fn($v) => $v > 0);
    arsort($out);
    return $out;
}

/** Lo mismo, con nombre, tipo y color de cada categoría, de mayor a menor. */
function gastosPorCategoriaDetalle(PDO $db, int $uid, string $desde, string $hasta): array {
    $st = $db->prepare("SELECT id, nombre, tipo, color FROM categorias WHERE usuario_id = ?");
    $st->execute([$uid]);
    $cats = array_column($st->fetchAll(), null, 'id');
    $out = [];
    foreach (gastosPorCategoria($db, $uid, $desde, $hasta) as $id => $total) {
        $c = $cats[$id] ?? ['nombre' => 'Sin categoría', 'tipo' => null, 'color' => null];
        $out[] = ['nombre' => $c['nombre'], 'tipo' => $c['tipo'], 'color' => $c['color'], 'total' => $total];
    }
    return $out;
}
