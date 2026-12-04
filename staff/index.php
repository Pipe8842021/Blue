<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/h-agenda.php';
require_once __DIR__ . '/../includes/h-graficas.php';

requireLogin('/Blue/login.php');
$db   = getDB();
$me   = currentUser();
$myId = (int)$me['id'];

// ── Acción: marcar una cita como atendida ─────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        setFlash('error', 'Token de seguridad inválido.');
        header('Location: /Blue/staff/'); exit;
    }
    if (($_POST['action'] ?? '') === 'complete') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            $chk = $db->prepare("SELECT COUNT(*) FROM appointments WHERE id=? AND staff_id=? AND status='confirmed'");
            $chk->execute([$id, $myId]);
            if ($chk->fetchColumn()) {
                $r = completarCita($db, $id, $myId);   // ingreso + descuento de insumos
                setFlash($r['ok'] ? 'success' : 'error',
                    textoConAvisos($r['ok'] ? 'Cita marcada como atendida.' : $r['msg'], $r['avisos']));
            } else {
                setFlash('error', 'No puedes modificar esa cita.');
            }
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('error', 'No se pudo completar la acción.');
        }
    }
    header('Location: /Blue/staff/'); exit;
}

// ── Datos de la agenda ────────────────────────────────────
$today      = date('Y-m-d');
$monthStart = date('Y-m-01');
$monthEnd   = date('Y-m-t');
$mesActual  = MESES_LARGOS[(int)date('n')];

function citasDelStaff(PDO $db, int $staffId, string $cond, array $extra = []): array {
    $sql = "
        SELECT a.id, a.date, a.time_start, a.time_end, a.status,
               c.name AS client_name, c.phone AS client_phone,
               " . sqlServiciosDeCita() . " AS services,
               COALESCE(SUM(sv.price),0) AS total_price
        FROM appointments a
        JOIN clients c ON a.client_id = c.id
        LEFT JOIN appointment_services aps ON aps.appointment_id = a.id
        LEFT JOIN services sv ON sv.id = aps.service_id
        WHERE a.staff_id = ? AND $cond
        GROUP BY a.id
        ORDER BY a.date, a.time_start";
    $stmt = $db->prepare($sql);
    $stmt->execute(array_merge([$staffId], $extra));
    return $stmt->fetchAll();
}

$hoy      = citasDelStaff($db, $myId, "a.date = ? AND a.status <> 'cancelled'", [$today]);
$proximas = citasDelStaff($db, $myId, "a.date > ? AND a.status IN ('pending','confirmed')", [$today]);

$weekStart = date('Y-m-d', strtotime('monday this week'));
$weekEnd   = date('Y-m-d', strtotime('sunday this week'));
$st = $db->prepare("SELECT
    SUM(date BETWEEN ? AND ? AND status <> 'cancelled')   AS semana,
    SUM(status = 'completed' AND date BETWEEN ? AND ?)    AS completadas_mes,
    SUM(status = 'pending' AND date >= ?)                 AS por_confirmar
    FROM appointments WHERE staff_id = ?");
$st->execute([$weekStart, $weekEnd, $monthStart, $monthEnd, $today, $myId]);
$stats = $st->fetch();

// ── Datos para las gráficas (solo de este profesional) ────
$agenda = serieAgenda($db, $myId);

$estadoMap = ['pending' => 0, 'confirmed' => 0, 'completed' => 0, 'cancelled' => 0];
$est = $db->prepare('SELECT status, COUNT(*) c FROM appointments WHERE staff_id=? AND date BETWEEN ? AND ? GROUP BY status');
$est->execute([$myId, $monthStart, $monthEnd]);
foreach ($est as $r) $estadoMap[$r['status']] = (int)$r['c'];

$tp = $db->prepare("
    SELECT sv.name, COUNT(*) c
    FROM appointment_services aps
    JOIN appointments a ON a.id = aps.appointment_id
    JOIN services sv     ON sv.id = aps.service_id
    WHERE a.staff_id=? AND a.date BETWEEN ? AND ? AND a.status <> 'cancelled'
    GROUP BY sv.id, sv.name ORDER BY c DESC LIMIT 5");
$tp->execute([$myId, $monthStart, $monthEnd]);
$topServicios = $tp->fetchAll();

// Citas de días anteriores que nadie marcó como atendidas ni canceló.
$st = $db->prepare("SELECT COUNT(*) FROM appointments WHERE staff_id = ? AND date < ? AND status IN ('pending','confirmed')");
$st->execute([$myId, $today]);
$sinCerrar = (int)$st->fetchColumn();

$porAtender = count(array_filter($hoy, fn($a) => in_array($a['status'], ['pending', 'confirmed'], true)));
$siguiente  = null;
foreach ($hoy as $a) {
    if (in_array($a['status'], ['pending', 'confirmed'], true) && $a['time_end'] >= date('H:i:s')) { $siguiente = $a; break; }
}

function filaCitaStaff(array $a): string {
    $hora = formatTime($a['time_start']) . ' – ' . formatTime($a['time_end']);
    $html  = '<tr>';
    $html .= '<td><div class="client-cell"><div class="client-avatar">' . e(mb_substr($a['client_name'], 0, 1)) . '</div>';
    $html .= '<div><div class="client-name">' . e($a['client_name']) . '</div>';
    $html .= '<div class="client-phone">' . e($a['client_phone']) . '</div></div></div></td>';
    $html .= '<td style="max-width:240px">' . e($a['services'] ?? '—') . '</td>';
    $html .= '<td style="white-space:nowrap">' . e($hora) . '</td>';
    $html .= '<td>' . badgeEstadoCita($a['status']) . '</td><td>';
    if ($a['status'] === 'confirmed') {
        $html .= '<form method="POST" onsubmit="return confirm(\'¿Marcar esta cita como atendida?\')">';
        $html .= '<input type="hidden" name="action" value="complete">';
        $html .= '<input type="hidden" name="id" value="' . (int)$a['id'] . '">';
        $html .= '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">';
        $html .= '<button class="btn-action btn-action-confirm">Marcar atendida</button></form>';
    } else {
        $html .= '<a class="btn-action" href="/Blue/cita.php?id=' . (int)$a['id'] . '">Ver cita</a>';
    }
    return $html . '</td></tr>';
}

$pageTitle  = 'Dashboard';
$activePage = 'dashboard';
require_once __DIR__ . '/_layout.php';
?>

<div class="page-head">
  <div>
    <h2><?= e(saludoSegunHora()) ?>, <?= e(explode(' ', $me['name'])[0]) ?></h2>
    <p><?= e(fechaConDia($today)) ?><?= $siguiente ? ' · Sigue ' . e($siguiente['client_name']) . ' a las ' . e(formatTime($siguiente['time_start'])) : '' ?></p>
  </div>
  <a href="/Blue/staff/calendario.php" class="btn">Ver mi calendario</a>
</div>

<?php if ($sinCerrar): ?>
  <div class="flash flash-info">
    Tienes <?= $sinCerrar ?> <?= $sinCerrar === 1 ? 'cita pasada sin cerrar' : 'citas pasadas sin cerrar' ?>.
    <a href="/Blue/staff/citas.php" style="font-weight:700;text-decoration:underline">Revisarlas</a>
  </div>
<?php endif; ?>

<?= tiraIndicadores([
    ['etiqueta' => 'Citas hoy', 'valor' => count($hoy), 'detalle' => $porAtender ? $porAtender . ' por atender' : 'Nada pendiente hoy'],
    ['etiqueta' => 'Esta semana', 'valor' => (int)$stats['semana'], 'detalle' => fechaDiaMes($weekStart) . ' al ' . fechaDiaMes($weekEnd)],
    ['etiqueta' => 'Por confirmar', 'valor' => (int)$stats['por_confirmar'],
     'detalle' => (int)$stats['por_confirmar'] ? 'Revisarlas ahora' : 'Todo confirmado',
     'enlace' => (int)$stats['por_confirmar'] ? '/Blue/staff/citas.php?status=pending' : null],
    ['etiqueta' => 'Atendidas en ' . $mesActual, 'valor' => (int)$stats['completadas_mes']],
]) ?>

<section class="card" style="margin-bottom:16px">
  <div class="card-header"><span class="card-title">Mi agenda de hoy</span><a href="/Blue/staff/citas.php" class="card-enlace">Ver todas mis citas</a></div>
  <div class="card-body--flush">
    <?php if (empty($hoy)): ?>
      <div class="empty-state"><div class="empty-state-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8h1a4 4 0 010 8h-1"/><path d="M2 8h16v9a4 4 0 01-4 4H6a4 4 0 01-4-4V8z"/><line x1="6" y1="1" x2="6" y2="4"/><line x1="10" y1="1" x2="10" y2="4"/><line x1="14" y1="1" x2="14" y2="4"/></svg></div><div class="empty-state-title">Sin citas para hoy</div><div class="empty-state-desc">Disfruta tu día. Las citas que te asignen aparecerán aquí.</div></div>
    <?php else: ?>
      <div class="table-wrap"><table class="data-table">
        <thead><tr><th>Cliente</th><th>Servicio(s)</th><th>Hora</th><th>Estado</th><th>Acción</th></tr></thead>
        <tbody><?php foreach ($hoy as $a) echo filaCitaStaff($a); ?></tbody>
      </table></div>
    <?php endif; ?>
  </div>
</section>

<div class="tablero tablero--principal">
  <div class="tablero-columna">
    <section class="card">
      <div class="card-header"><span class="card-title">Mi agenda: semana pasada y siguiente</span></div>
      <div class="card-body">
        <ul class="graf-leyenda"><li><i class="serie-pasado"></i>Ya pasaron</li><li><i class="serie-hoy"></i>Hoy</li><li><i></i>Por venir</li></ul>
        <div class="graf"><canvas id="grafAgenda" role="img" aria-label="Mis citas por día, de hace siete días a dentro de siete días"></canvas></div>
        <?= tablaDeGrafica(['Día', 'Citas'], array_map(fn($e, $v) => [implode(' ', $e), $v], $agenda['etiquetas'], $agenda['valores'])) ?>
      </div>
    </section>

    <div class="tablero tablero--dos" style="margin:0">
      <section class="card">
        <div class="card-header"><span class="card-title">Mis citas de <?= e($mesActual) ?></span></div>
        <div class="card-body"><?= barrasEstados($estadoMap) ?></div>
      </section>
      <section class="card">
        <div class="card-header"><span class="card-title">Lo que más hago</span><span class="card-sub"><?= e($mesActual) ?></span></div>
        <div class="card-body"><?= barrasHorizontales(array_map(fn($s) => [
            'nombre' => $s['name'], 'valor' => (int)$s['c'], 'texto' => (int)$s['c'] . ((int)$s['c'] === 1 ? ' vez' : ' veces'),
        ], $topServicios), 'Aún sin servicios este mes.') ?></div>
      </section>
    </div>
  </div>

  <section class="card">
    <div class="card-header"><span class="card-title">Próximas citas</span><a href="/Blue/staff/citas.php" class="card-enlace">Ver todas</a></div>
    <div class="card-body--flush"><?= listaCitasCompacta(array_slice($proximas, 0, 8), [], 'No tienes citas próximas.') ?></div>
  </section>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script src="/Blue/assets/js/graficas.js?v=<?= @filemtime(__DIR__ . '/../assets/js/graficas.js') ?>"></script>
<script>
window.BlueGraficas?.agenda('grafAgenda', <?= jsonParaScript($agenda) ?>);
</script>

<?php require_once __DIR__ . '/_footer.php'; ?>
