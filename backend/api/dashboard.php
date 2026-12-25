<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/finanzas.php';
$user = requireAuth();
$uid  = (int)$user['id'];
$db   = getDB();

$anio = (int)($_GET['anio'] ?? date('Y'));
$mes  = (int)($_GET['mes']  ?? date('n'));
if ($mes < 1 || $mes > 12) err('Mes inválido.');

// Totales de un mes: ingresos recibidos/esperados y gastos (rango por índice)
function totalesMes(PDO $db, int $uid, int $anio, int $mes): array {
    $st = $db->prepare("SELECT COALESCE(SUM(actual),0) AS recibido,
                               COALESCE(SUM(GREATEST(planificado - actual, 0)),0) AS por_recibir
                        FROM ingresos WHERE usuario_id = ? AND anio = ? AND mes = ?");
    $st->execute([$uid, $anio, $mes]);
    $ing = $st->fetch();

    $st = $db->prepare("SELECT COALESCE(SUM(monto),0) FROM transacciones
                        WHERE usuario_id = ? AND tipo = 'gasto' AND eliminada_at IS NULL AND fecha >= ? AND fecha < ?");
    $st->execute([$uid, sprintf('%04d-%02d-01', $anio, $mes), date('Y-m-d', mktime(0, 0, 0, $mes + 1, 1, $anio))]);
    return ['ingresos' => (float)$ing['recibido'], 'por_recibir' => (float)$ing['por_recibir'], 'gastos' => (float)$st->fetchColumn()];
}

$tot  = totalesMes($db, $uid, $anio, $mes);
$prev = totalesMes($db, $uid, $mes === 1 ? $anio - 1 : $anio, $mes === 1 ? 12 : $mes - 1);

$desde = sprintf('%04d-%02d-01', $anio, $mes);
$hasta = date('Y-m-d', mktime(0, 0, 0, $mes + 1, 1, $anio));

// Gastos por categoría (los sin categoría también, para que la suma calce)
$porCategoria = gastosPorCategoriaDetalle($db, $uid, $desde, $hasta);

// Metas 50/30/20
$st = $db->prepare("SELECT * FROM presupuesto_metas WHERE usuario_id = ? AND anio = ? AND mes = ? LIMIT 1");
$st->execute([$uid, $anio, $mes]);
$meta = $st->fetch() ?: ['necesidades_pct' => 50, 'discrecionales_pct' => 30, 'ahorro_pct' => 20];

// Últimos gastos del mes que se está mirando
$st = $db->prepare("
    SELECT t.id, t.fecha, t.monto, t.descripcion, c.nombre AS categoria, c.icono
    FROM transacciones t
    LEFT JOIN categorias c ON t.categoria_id = c.id
    WHERE t.usuario_id = ? AND t.tipo = 'gasto' AND t.eliminada_at IS NULL AND t.fecha >= ? AND t.fecha < ?
    ORDER BY t.fecha DESC, t.id DESC LIMIT 5
");
$st->execute([$uid, $desde, $hasta]);
$recientes = $st->fetchAll();

// Ahorro: inicial + aportes (monto_actual guardado no se actualiza con los aportes)
$st = $db->prepare("
    SELECT COALESCE(SUM(m.monto_inicial + COALESCE(a.suma,0)),0) AS total, COALESCE(SUM(m.monto_meta),0) AS meta
    FROM metas_ahorro m
    LEFT JOIN (SELECT meta_id, SUM(monto) AS suma FROM metas_ahorro_aportes GROUP BY meta_id) a ON a.meta_id = m.id
    WHERE m.usuario_id = ? AND m.activa = 1
");
$st->execute([$uid]);
$ahorro = $st->fetch();

// Lo guardado este mes en metas (aportes menos retiros): ya no está disponible para gastar
$st = $db->prepare("SELECT COALESCE(SUM(a.monto),0) FROM metas_ahorro_aportes a JOIN metas_ahorro m ON m.id = a.meta_id
                    WHERE m.usuario_id = ? AND a.fecha >= ? AND a.fecha < ?");
$st->execute([$uid, $desde, $hasta]);
$guardado = (float)$st->fetchColumn();

$porPagar = porPagar($db, $uid, $anio, $mes);

ok([
    'mes'           => $mes,
    'anio'          => $anio,
    'periodo'       => comparaPeriodo($anio, $mes),   // -1 pasado · 0 en curso · 1 futuro
    'ingresos'      => $tot['ingresos'],
    'por_recibir'   => $tot['por_recibir'],
    'gastos'        => $tot['gastos'],
    'por_pagar'     => $porPagar,
    // En un mes futuro aún no hay nada recibido: se proyecta con lo esperado
    'disponible'    => $tot['ingresos'] + (comparaPeriodo($anio, $mes) > 0 ? $tot['por_recibir'] : 0) - $tot['gastos'] - $guardado - $porPagar['total'],
    'guardado'      => $guardado,
    'anterior'      => quedoSinPagar($db, $uid, $anio, $mes),
    'prev_mes'      => ['gastos' => $prev['gastos'], 'ingresos' => $prev['ingresos']],
    'por_categoria' => $porCategoria,
    'meta'          => $meta,
    'recientes'     => $recientes,
    'ahorro'        => ['total' => (float)$ahorro['total'], 'meta' => (float)$ahorro['meta']],
]);
