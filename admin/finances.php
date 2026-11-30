<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/h-rentabilidad.php';
require_once __DIR__ . '/../includes/h-graficas.php';
require_once __DIR__ . '/../includes/h-negocio.php';

// Cabeceras de seguridad — panel con datos financieros sensibles.
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

requireRole('admin', '/Blue/login.php');
$db = getDB();

// ── Acciones (POST) ───────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        setFlash('error', 'Token de seguridad inválido.');
        header('Location: /Blue/admin/finances.php'); exit;
    }
    $action = $_POST['action'] ?? '';
    $returnParams = http_build_query(array_filter([
        'date_from' => $_POST['return_from'] ?? '',
        'date_to'   => $_POST['return_to']   ?? '',
        'type'      => $_POST['return_type'] ?? '',
    ]));
    try {
        switch ($action) {
            case 'save':
                $id     = (int)($_POST['id'] ?? 0);
                $type   = in_array($_POST['type'] ?? '', ['income','expense'], true) ? $_POST['type'] : 'income';
                $cat    = trim($_POST['category'] ?? '');
                $desc   = trim($_POST['description'] ?? '');
                $amount = max(0, (float)($_POST['amount'] ?? 0));
                $date   = $_POST['date'] ?? date('Y-m-d');
                if ($cat === '' || $amount <= 0) { setFlash('error', 'Categoría y monto son obligatorios.'); break; }
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');

                if ($id > 0) {
                    $db->prepare("UPDATE finances SET type=?, category=?, description=?, amount=?, date=? WHERE id=?")
                       ->execute([$type, $cat, $desc ?: null, $amount, $date, $id]);
                    setFlash('success', 'Movimiento actualizado.');
                } else {
                    $db->prepare("INSERT INTO finances (type, category, description, amount, date, registered_by) VALUES (?,?,?,?,?,?)")
                       ->execute([$type, $cat, $desc ?: null, $amount, $date, currentUser()['id']]);
                    setFlash('success', 'Movimiento registrado.');
                }
                break;

            case 'delete':
                $db->prepare("DELETE FROM finances WHERE id=?")->execute([(int)$_POST['id']]);
                setFlash('info', 'Movimiento eliminado.');
                break;
        }
    } catch (Exception $e) {
        setFlash('error', 'Ocurrió un error al guardar.');
    }
    header('Location: /Blue/admin/finances.php?' . $returnParams); exit;
}

// ── Filtros por rango de fechas ───────────────────────────
$fFrom = leerFecha($_GET['date_from'] ?? '', date('Y-m-01'));   // descarta fechas imposibles
$fTo   = leerFecha($_GET['date_to']   ?? '', date('Y-m-d'));
if ($fTo < $fFrom) $fTo = $fFrom;
$fType = in_array($_GET['type'] ?? '', ['income','expense'], true) ? $_GET['type'] : '';

$where = ['date BETWEEN ? AND ?'];
$args  = [$fFrom, $fTo];
if ($fType) { $where[] = 'type = ?'; $args[] = $fType; }
$whereSql = 'WHERE ' . implode(' AND ', $where);

// Resumen del periodo seleccionado (sin filtro de tipo)
$sum = $db->prepare("SELECT
    COALESCE(SUM(CASE WHEN type='income'  THEN amount END),0) AS income,
    COALESCE(SUM(CASE WHEN type='expense' THEN amount END),0) AS expense
    FROM finances WHERE date BETWEEN ? AND ?");
$sum->execute([$fFrom, $fTo]);
$totals  = $sum->fetch();
$balance = (float)$totals['income'] - (float)$totals['expense'];

// Movimientos filtrados
$stmt = $db->prepare("
    SELECT f.*, u.name AS registered_name
    FROM finances f LEFT JOIN users u ON f.registered_by = u.id
    $whereSql ORDER BY f.date DESC, f.id DESC");
$stmt->execute($args);
$movements = $stmt->fetchAll();

// ── Datos del informe ─────────────────────────────────────
$serie = serieMensualFinanzas($db);

// El periodo anterior comparable, para saber si se va mejor o peor.
$sum->execute(periodoAnterior($fFrom, $fTo));
$anterior = $sum->fetch();

// Reparto por categoría, de mayor a menor.
$porCategoria = ['income' => [], 'expense' => []];
$cat = $db->prepare('SELECT type, category, SUM(amount) AS total, COUNT(*) AS n
                       FROM finances WHERE date BETWEEN ? AND ? GROUP BY type, category ORDER BY total DESC');
$cat->execute([$fFrom, $fTo]);
foreach ($cat->fetchAll() as $f) $porCategoria[$f['type']][] = $f;

/** Filas para barrasHorizontales(): cada categoría con su parte del total. */
function filasDeCategorias(array $filas, float $total, int $serie): array {
    return array_map(fn($f) => [
        'nombre'  => $f['category'], 'valor' => (float)$f['total'], 'texto' => formatPrice((float)$f['total']),
        'detalle' => ($total > 0 ? round((float)$f['total'] / $total * 100) : 0) . ' %', 'serie' => $serie,
    ], $filas);
}

// Periodos de un toque.
$periodos = [
    'Este mes'        => [date('Y-m-01'), date('Y-m-d')],
    'Mes pasado'      => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('first day of last month'))],
    'Últimos 90 días' => [date('Y-m-d', strtotime('-89 days')), date('Y-m-d')],
    'Este año'        => [date('Y-01-01'), date('Y-m-d')],
];

// ── Exportar CSV ──────────────────────────────────────────
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="finanzas-' . $fFrom . '-al-' . $fTo . '.csv"');
    header('Cache-Control: no-cache, no-store');
    $out = fopen('php://output', 'w');
    fputs($out, "\xEF\xBB\xBF"); // BOM para compatibilidad con Excel

    // Evita CSV/Formula Injection: si un valor empieza con =, +, -, @ o tab,
    // Excel/Sheets puede interpretarlo como fórmula al abrir el archivo.
    $csvSafe = function ($v) {
        $v = (string)$v;
        return $v !== '' && preg_match('/^[=+\-@\t]/', $v) ? "'" . $v : $v;
    };

    fputcsv($out, ['Fecha', 'Categoría', 'Descripción', 'Tipo', 'Monto (COP)']);
    foreach ($movements as $m) {
        fputcsv($out, [
            $m['date'],
            $csvSafe($m['category']),
            $csvSafe($m['description'] ?? ''),
            $m['type'] === 'income' ? 'Ingreso' : 'Egreso',
            number_format((float)$m['amount'], 2, '.', ''),
        ]);
    }
    fclose($out);
    exit;
}

// Margen de los servicios realizados en el periodo (precio − insumos gastados).
$margen = inventarioDisponible($db) ? resumenRentabilidad($db, $fFrom, $fTo) : null;

$pageTitle  = 'Finanzas';
$activePage = 'finances';
$extraCss   = ['/Blue/assets/css/m-finanzas.css',
               '/Blue/assets/css/m-inventario.css?v=' . @filemtime(__DIR__ . '/../assets/css/m-inventario.css')];
require_once __DIR__ . '/../includes/admin_layout.php';
?>

<!-- Encabezado del informe impreso -->
<div class="solo-impresion">
  <div><?= imagenLogoNegocio(48) ?: '<strong style="font-size:20px">' . e(datoNegocio('nombre')) . '</strong>' ?></div>
  <div style="text-align:right">
    <strong>Informe financiero</strong><br>
    Del <?= e(fechaCorta($fFrom)) ?> al <?= e(fechaCorta($fTo)) ?> · generado el <?= e(fechaCorta(date('Y-m-d'))) ?>
  </div>
</div>

<div class="page-head">
  <div>
    <h2>Finanzas</h2>
    <p>Del <?= e(fechaCorta($fFrom)) ?> al <?= e(fechaCorta($fTo)) ?></p>
  </div>
  <div class="page-head-acciones">
    <button type="button" class="btn" onclick="window.print()">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
      Imprimir informe
    </button>
    <button class="btn btn-primary" onclick="newMovement()">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
      Nuevo movimiento
    </button>
  </div>
</div>

<!-- Periodo: manda sobre todo lo que sigue -->
<form method="GET" class="filters-bar">
  <nav class="segmentos" aria-label="Periodos">
    <?php foreach ($periodos as $nombre => [$desde, $hasta]): $activo = $fFrom === $desde && $fTo === $hasta; ?>
      <a href="?date_from=<?= $desde ?>&amp;date_to=<?= $hasta ?>&amp;type=<?= e($fType) ?>" class="<?= $activo ? 'activo' : '' ?>" <?= $activo ? 'aria-current="true"' : '' ?>><?= e($nombre) ?></a>
    <?php endforeach; ?>
  </nav>
  <div class="fin-date-range">
    <input type="date" name="date_from" class="filter-input" value="<?= e($fFrom) ?>" onchange="this.form.submit()" aria-label="Desde">
    <span class="filter-sep">al</span>
    <input type="date" name="date_to" class="filter-input" value="<?= e($fTo) ?>" onchange="this.form.submit()" aria-label="Hasta">
  </div>
  <input type="hidden" name="type" value="<?= e($fType) ?>">
</form>

<!-- Resumen del periodo -->
<div class="summary-grid">
  <div class="summary-card income">
    <div class="label">Ingresos del periodo</div>
    <div class="value"><?= formatPrice((float)$totals['income']) ?></div>
    <div class="fin-variacion"><?= e(textoVariacion((float)$totals['income'], (float)$anterior['income'], 'el periodo anterior')) ?></div>
  </div>
  <div class="summary-card expense">
    <div class="label">Egresos del periodo</div>
    <div class="value"><?= formatPrice((float)$totals['expense']) ?></div>
    <div class="fin-variacion"><?= e(textoVariacion((float)$totals['expense'], (float)$anterior['expense'], 'el periodo anterior')) ?></div>
  </div>
  <div class="summary-card balance">
    <div class="label">Balance</div>
    <div class="value <?= $balance < 0 ? 'inv-negativo' : '' ?>"><?= e(dinero($balance)) ?></div>
    <div class="fin-variacion"><?= $balance < 0 ? 'Salió más de lo que entró' : 'Entró más de lo que salió' ?></div>
  </div>
</div>

<div class="tablero tablero--principal">
<section class="card">
  <div class="card-header"><span class="card-title">Ingresos y egresos, últimos 6 meses</span></div>
  <div class="card-body">
    <ul class="graf-leyenda"><li><i></i>Ingresos</li><li><i class="serie-2"></i>Egresos</li></ul>
    <div class="graf"><canvas id="grafFinanzas" role="img" aria-label="Ingresos y egresos por mes de los últimos seis meses"></canvas></div>
    <?= tablaDeGrafica(['Mes', 'Ingresos', 'Egresos'], array_map(
        fn($m, $i, $g) => [$m, formatPrice($i), formatPrice($g)], $serie['etiquetas'], $serie['ingresos'], $serie['egresos'])) ?>
  </div>
</section>

<?php if ($margen !== null): ?>
<!-- Margen real: lo que dejan los servicios después de sus insumos -->
<div class="card inv-margen">
  <div class="card-header">
    <span class="card-title">Margen de los servicios</span>
    <a class="inv-enlace" href="/Blue/admin/inventory.php?tab=rentabilidad&amp;date_from=<?= urlencode($fFrom) ?>&amp;date_to=<?= urlencode($fTo) ?>">Ver detalle por servicio</a>
  </div>
  <div class="card-body">
    <dl class="inv-cifras">
      <div><dt>Servicios realizados (<?= (int)$margen['servicios'] ?>)</dt><dd><?= formatPrice($margen['ingresos']) ?></dd></div>
      <div><dt>Insumos gastados</dt><dd class="inv-negativo">− <?= formatPrice($margen['costo']) ?></dd></div>
      <div><dt>Margen<?= $margen['margen_pct'] !== null ? ' · ' . e(formatearNumero($margen['margen_pct'], 1)) . '%' : '' ?></dt>
           <dd class="<?= $margen['margen'] < 0 ? 'inv-negativo' : 'inv-positivo' ?>"><?= formatPrice($margen['margen']) ?></dd></div>
    </dl>
    <p class="inv-nota">No es el balance de arriba: el balance cuenta el dinero que entró y salió (las compras de insumos son egresos);
      el margen cuenta solo lo que gastó cada servicio realizado.</p>
  </div>
</div>
<?php endif; ?>
</div>

<div class="tablero tablero--dos">
  <section class="card">
    <div class="card-header"><span class="card-title">De dónde entra el dinero</span></div>
    <div class="card-body"><?= barrasHorizontales(filasDeCategorias($porCategoria['income'], (float)$totals['income'], 1), 'Sin ingresos en este periodo.') ?></div>
  </section>
  <section class="card">
    <div class="card-header"><span class="card-title">En qué se va</span></div>
    <div class="card-body"><?= barrasHorizontales(filasDeCategorias($porCategoria['expense'], (float)$totals['expense'], 2), 'Sin egresos en este periodo.') ?></div>
  </section>
</div>

<!-- Movimientos -->
<form method="GET" class="filters-bar">
  <input type="hidden" name="date_from" value="<?= e($fFrom) ?>">
  <input type="hidden" name="date_to" value="<?= e($fTo) ?>">
  <select name="type" class="filter-select" onchange="this.form.submit()" aria-label="Tipo de movimiento">
    <option value="">Todos los movimientos</option>
    <option value="income"  <?= $fType==='income'  ?'selected':'' ?>>Solo ingresos</option>
    <option value="expense" <?= $fType==='expense' ?'selected':'' ?>>Solo egresos</option>
  </select>
  <a href="?date_from=<?= urlencode($fFrom) ?>&date_to=<?= urlencode($fTo) ?>&type=<?= urlencode($fType) ?>&export=csv"
     class="btn-export">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
    Exportar CSV
  </a>
</form>

<div class="card">
  <div class="card-body--flush">
    <?php if (empty($movements)): ?>
      <div class="empty-state">
        <div class="empty-state-icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/></svg>
        </div>
        <div class="empty-state-title">Sin movimientos</div>
        <div class="empty-state-desc">No hay registros en este periodo.</div>
      </div>
    <?php else: ?>
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr><th>Fecha</th><th>Categoría</th><th>Descripción</th><th>Tipo</th><th>Monto</th><th>Registró</th><th></th></tr>
          </thead>
          <tbody>
          <?php foreach ($movements as $m): ?>
            <tr>
              <td><?= e(fechaCorta($m['date'])) ?></td>
              <td><span class="pill"><?= e($m['category']) ?></span></td>
              <td style="color:var(--muted);max-width:240px">
                <?= e($m['description'] ?? '—') ?>
                <?php if (!empty($m['appointment_id'])): ?>
                  <a class="fin-cita-link" href="/Blue/cita.php?id=<?= (int)$m['appointment_id'] ?>">
                    ver cita #<?= (int)$m['appointment_id'] ?>
                  </a>
                <?php endif; ?>
              </td>
              <td><?= $m['type']==='income' ? '<span class="type-income">Ingreso</span>' : '<span class="type-expense">Egreso</span>' ?></td>
              <td class="<?= $m['type']==='income' ? 'type-income' : 'type-expense' ?>">
                <?= $m['type']==='income' ? '+' : '−' ?> <?= formatPrice((float)$m['amount']) ?>
              </td>
              <td style="color:var(--muted);font-size:12px">
                <?php // Sin usuario = lo registró solo la pasarela al aprobarse un abono. ?>
                <?= $m['registered_by'] === null
                      ? '<span class="pill pill-auto">Pago en línea</span>'
                      : e($m['registered_name'] ?? '—') ?>
              </td>
              <td>
                <div class="action-btns">
                  <button class="btn-action" onclick="editMovement(<?= e(json_encode($m)) ?>)">Editar</button>
                  <form method="POST" style="display:inline">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= $m['id'] ?>">
                    <input type="hidden" name="return_from" value="<?= e($fFrom) ?>">
                    <input type="hidden" name="return_to"   value="<?= e($fTo) ?>">
                    <input type="hidden" name="return_type" value="<?= e($fType) ?>">
                    <input type="hidden" name="csrf_token"  value="<?= e(csrfToken()) ?>">
                    <button class="btn-action btn-action-cancel" onclick="return confirm('¿Eliminar movimiento?')">Eliminar</button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<!-- Modal movimiento -->
<div class="modal-overlay" id="movModal">
  <div class="modal" style="max-width:480px">
    <form method="POST">
      <div class="modal-header">
        <span class="modal-title" id="movTitle">Nuevo movimiento</span>
        <button type="button" class="modal-close" onclick="closeModal('movModal')">&times;</button>
      </div>
      <div class="modal-body">
        <div class="form-grid">
          <div class="form-field">
            <label>Tipo</label>
            <select name="type" id="mv_type" class="form-control">
              <option value="income">Ingreso</option>
              <option value="expense">Egreso</option>
            </select>
          </div>
          <div class="form-field">
            <label>Fecha</label>
            <input type="date" name="date" id="mv_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
          </div>
          <div class="form-field full">
            <label>Categoría</label>
            <input type="text" name="category" id="mv_cat" class="form-control" list="catList" placeholder="Ej: Servicios, Insumos, Arriendo…" required>
            <datalist id="catList">
              <option value="Servicios"><option value="Productos"><option value="Insumos">
              <option value="Arriendo"><option value="Servicios públicos"><option value="Nómina">
              <option value="Marketing"><option value="Otros">
            </datalist>
          </div>
          <div class="form-field full">
            <label>Monto (COP)</label>
            <input type="number" name="amount" id="mv_amount" class="form-control" min="0" step="1000" required>
          </div>
          <div class="form-field full">
            <label>Descripción (opcional)</label>
            <textarea name="description" id="mv_desc" class="form-control"></textarea>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" id="mv_id" value="0">
        <input type="hidden" name="return_from" value="<?= e($fFrom) ?>">
        <input type="hidden" name="return_to"   value="<?= e($fTo) ?>">
        <input type="hidden" name="return_type" value="<?= e($fType) ?>">
        <input type="hidden" name="csrf_token"  value="<?= e(csrfToken()) ?>">
        <button type="button" class="btn btn-ghost" onclick="closeModal('movModal')">Cancelar</button>
        <button type="submit" class="btn btn-primary">Guardar</button>
      </div>
    </form>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script>
function openModal(id)  { document.getElementById(id).classList.add('open'); }
function closeModal(id) { document.getElementById(id).classList.remove('open'); }

function newMovement() {
  document.getElementById('movTitle').textContent  = 'Nuevo movimiento';
  document.getElementById('mv_id').value           = 0;
  document.getElementById('mv_type').value         = 'income';
  document.getElementById('mv_cat').value          = '';
  document.getElementById('mv_amount').value       = '';
  document.getElementById('mv_desc').value         = '';
  document.getElementById('mv_date').value         = '<?= date('Y-m-d') ?>';
  openModal('movModal');
}

function editMovement(m) {
  document.getElementById('movTitle').textContent  = 'Editar movimiento';
  document.getElementById('mv_id').value           = m.id;
  document.getElementById('mv_type').value         = m.type;
  document.getElementById('mv_cat').value          = m.category;
  document.getElementById('mv_amount').value       = parseFloat(m.amount);
  document.getElementById('mv_desc').value         = m.description || '';
  document.getElementById('mv_date').value         = m.date;
  openModal('movModal');
}

document.querySelectorAll('.modal-overlay').forEach(o => {
  o.addEventListener('click', e => { if (e.target === o) o.classList.remove('open'); });
});

</script>
<script src="/Blue/assets/js/graficas.js?v=<?= @filemtime(__DIR__ . '/../assets/js/graficas.js') ?>"></script>
<script>
window.BlueGraficas?.finanzas('grafFinanzas', <?= jsonParaScript($serie) ?>);
</script>

<?php require_once __DIR__ . '/../includes/admin_footer.php'; ?>
