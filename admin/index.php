<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/h-agenda.php';
require_once __DIR__ . '/../includes/h-graficas.php';

$pageTitle  = 'Dashboard';
$activePage = 'dashboard';
$extraCss   = ['/Blue/assets/css/m-agenda.css?v=' . @filemtime(__DIR__ . '/../assets/css/m-agenda.css')];

require_once __DIR__ . '/../includes/admin_layout.php';

// ── Fechas base ───────────────────────────────────────────
$today      = date('Y-m-d');
$weekStart  = date('Y-m-d', strtotime('monday this week'));
$weekEnd    = date('Y-m-d', strtotime('sunday this week'));
$monthStart = date('Y-m-01');
$monthEnd   = date('Y-m-t');
$mesActual  = MESES_LARGOS[(int)date('n')];

// El mismo tramo del mes pasado (la regla de Finanzas): comparar contra el mes completo engañaría.
[$mesPasadoInicio, $mesPasadoCorte] = periodoAnterior($monthStart, $today);
$nombreMesPasado = MESES_LARGOS[(int)date('n', strtotime($mesPasadoInicio))];

$stats = ['today' => 0, 'porAtender' => 0, 'pending' => 0, 'week' => 0, 'income' => 0.0, 'incomePrev' => 0.0];
$agenda = ['etiquetas' => [], 'valores' => [], 'hoy' => 0];
$finanzas = ['etiquetas' => [], 'ingresos' => [], 'egresos' => []];
$estadoMap = ['pending' => 0, 'confirmed' => 0, 'completed' => 0, 'cancelled' => 0];
$topServicios = $proximas = $recent = [];
$colores = [];

try {
    $s = $db->prepare("SELECT COUNT(*) AS total, COALESCE(SUM(status IN ('pending','confirmed')), 0) AS por_atender
                         FROM appointments WHERE date = ? AND status <> 'cancelled'");
    $s->execute([$today]);
    $hoy = $s->fetch();
    $stats['today'] = (int)$hoy['total'];
    $stats['porAtender'] = (int)$hoy['por_atender'];

    $stats['pending'] = (int)$db->query("SELECT COUNT(*) FROM appointments WHERE status = 'pending'")->fetchColumn();

    $s = $db->prepare("SELECT COUNT(*) FROM appointments WHERE date BETWEEN ? AND ? AND status <> 'cancelled'");
    $s->execute([$weekStart, $weekEnd]);
    $stats['week'] = (int)$s->fetchColumn();

    $ingresos = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM finances WHERE type = 'income' AND date BETWEEN ? AND ?");
    $ingresos->execute([$monthStart, $today]);
    $stats['income'] = (float)$ingresos->fetchColumn();
    $ingresos->execute([$mesPasadoInicio, $mesPasadoCorte]);
    $stats['incomePrev'] = (float)$ingresos->fetchColumn();

    $agenda   = serieAgenda($db, null);
    $finanzas = serieMensualFinanzas($db);

    $est = $db->prepare('SELECT status, COUNT(*) c FROM appointments WHERE date BETWEEN ? AND ? GROUP BY status');
    $est->execute([$monthStart, $monthEnd]);
    foreach ($est as $r) $estadoMap[$r['status']] = (int)$r['c'];

    $tp = $db->prepare("
        SELECT sv.name, COUNT(*) c, SUM(sv.price) valor
        FROM appointment_services aps
        JOIN appointments a ON a.id = aps.appointment_id
        JOIN services sv     ON sv.id = aps.service_id
        WHERE a.date BETWEEN ? AND ? AND a.status <> 'cancelled'
        GROUP BY sv.id, sv.name ORDER BY c DESC, valor DESC LIMIT 5");
    $tp->execute([$monthStart, $monthEnd]);
    $topServicios = $tp->fetchAll();

    $base = "SELECT a.id, a.date, a.time_start, a.status, a.staff_id, c.name AS client_name, u.name AS staff_name,
                    " . sqlServiciosDeCita() . " AS services
               FROM appointments a
               JOIN clients c ON a.client_id = c.id
               LEFT JOIN users u ON u.id = a.staff_id
               LEFT JOIN appointment_services aps ON aps.appointment_id = a.id
               LEFT JOIN services sv ON sv.id = aps.service_id";
    $up = $db->prepare("$base WHERE a.date >= ? AND a.status IN ('pending','confirmed') GROUP BY a.id ORDER BY a.date, a.time_start LIMIT 8");
    $up->execute([$today]);
    $proximas = $up->fetchAll();

    $recent = $db->query("$base GROUP BY a.id ORDER BY a.created_at DESC, a.id DESC LIMIT 5")->fetchAll();
    $colores = coloresProfesionales($db);   // color de cada profesional en las listas de citas
} catch (Exception $e) {
    error_log('[Blue/Tablero] ' . $e->getMessage());
    echo '<div class="flash flash-error">No pudimos cargar parte del tablero. Recarga la página.</div>';
}

$nombrePila = explode(' ', (string)(currentUser()['name'] ?? ''))[0];
?>

<div class="page-head">
  <div>
    <h2><?= e(saludoSegunHora()) ?><?= $nombrePila !== '' ? ', ' . e($nombrePila) : '' ?></h2>
    <p><?= e(fechaConDia($today)) ?></p>
  </div>
  <a href="/Blue/admin/calendario.php" class="btn">Ver el calendario</a>
</div>

<?= tiraIndicadores([
    ['etiqueta' => 'Citas hoy', 'valor' => $stats['today'],
     'detalle' => $stats['porAtender'] ? $stats['porAtender'] . ' por atender' : 'Nada pendiente hoy'],
    ['etiqueta' => 'Por confirmar', 'valor' => $stats['pending'],
     'detalle' => $stats['pending'] ? 'Revisarlas ahora' : 'Todo al día',
     'enlace' => $stats['pending'] ? '/Blue/admin/appointments.php?status=pending' : null],
    ['etiqueta' => 'Citas esta semana', 'valor' => $stats['week'],
     'detalle' => fechaDiaMes($weekStart) . ' al ' . fechaDiaMes($weekEnd)],
    ['etiqueta' => 'Ingresos de ' . $mesActual, 'valor' => formatPrice($stats['income']),
     'detalle' => textoVariacion($stats['income'], $stats['incomePrev'], $nombreMesPasado . ' a esta fecha')],
]) ?>

<div class="tablero tablero--principal">
  <div class="tablero-columna">
    <section class="card">
      <div class="card-header"><span class="card-title">Agenda: semana pasada y siguiente</span></div>
      <div class="card-body">
        <ul class="graf-leyenda"><li><i class="serie-pasado"></i>Ya pasaron</li><li><i class="serie-hoy"></i>Hoy</li><li><i></i>Por venir</li></ul>
        <div class="graf"><canvas id="grafAgenda" role="img" aria-label="Citas por día, de hace siete días a dentro de siete días"></canvas></div>
        <?= tablaDeGrafica(['Día', 'Citas'], array_map(fn($e, $v) => [implode(' ', $e), $v], $agenda['etiquetas'], $agenda['valores'])) ?>
      </div>
    </section>

    <section class="card">
      <div class="card-header">
        <span class="card-title">Ingresos y egresos, 6 meses</span>
        <a class="card-enlace" href="/Blue/admin/finances.php">Ir a Finanzas</a>
      </div>
      <div class="card-body">
        <ul class="graf-leyenda"><li><i></i>Ingresos</li><li><i class="serie-2"></i>Egresos</li></ul>
        <div class="graf"><canvas id="grafFinanzas" role="img" aria-label="Ingresos y egresos por mes de los últimos seis meses"></canvas></div>
        <?= tablaDeGrafica(['Mes', 'Ingresos', 'Egresos'], array_map(
            fn($m, $i, $g) => [$m, formatPrice($i), formatPrice($g)], $finanzas['etiquetas'], $finanzas['ingresos'], $finanzas['egresos'])) ?>
      </div>
    </section>
  </div>

  <section class="card">
    <div class="card-header"><span class="card-title">Próximas citas</span><a href="/Blue/admin/appointments.php" class="card-enlace">Ver todas</a></div>
    <div class="card-body--flush"><?= listaCitasCompacta($proximas, $colores, 'No hay citas por venir.') ?></div>
  </section>
</div>

<div class="tablero tablero--tres">
  <section class="card">
    <div class="card-header"><span class="card-title">Citas de <?= e($mesActual) ?></span><span class="card-sub"><?= array_sum($estadoMap) ?> en total</span></div>
    <div class="card-body"><?= barrasEstados($estadoMap) ?></div>
  </section>

  <section class="card">
    <div class="card-header"><span class="card-title">Servicios más pedidos</span><span class="card-sub"><?= e($mesActual) ?></span></div>
    <div class="card-body"><?= barrasHorizontales(array_map(fn($s) => [
        'nombre' => $s['name'], 'valor' => (int)$s['c'], 'texto' => (int)$s['c'] . ((int)$s['c'] === 1 ? ' vez' : ' veces'),
        'detalle' => formatPrice((float)$s['valor']),
    ], $topServicios), 'Aún no hay servicios agendados este mes.') ?></div>
  </section>

  <section class="card">
    <div class="card-header"><span class="card-title">Últimas solicitudes</span></div>
    <div class="card-body--flush"><?= listaCitasCompacta($recent, $colores, 'Todavía no han llegado solicitudes.') ?></div>
  </section>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script src="/Blue/assets/js/graficas.js?v=<?= @filemtime(__DIR__ . '/../assets/js/graficas.js') ?>"></script>
<script>
window.BlueGraficas?.agenda('grafAgenda', <?= jsonParaScript($agenda) ?>);
window.BlueGraficas?.finanzas('grafFinanzas', <?= jsonParaScript($finanzas) ?>);
</script>

<?php require_once __DIR__ . '/../includes/admin_footer.php'; ?>
