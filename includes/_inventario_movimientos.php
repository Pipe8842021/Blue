<?php
/**
 * Pestaña «Movimientos» de admin/inventory.php: historial de entradas y salidas.
 * Espera: $db, $desde, $hasta.
 */
$insumoSel   = max(0, (int)($_GET['supply'] ?? 0));
$maximo      = 300;
$movimientos = listarMovimientos($db, $insumoSel, $desde, $hasta, $maximo + 1);   // uno de más: saber si hay más
$hayMas      = count($movimientos) > $maximo;
$movimientos = array_slice($movimientos, 0, $maximo);
$insumos     = listarInsumos($db);
?>

<form method="GET" class="filters-bar">
  <input type="hidden" name="tab" value="movimientos">
  <select name="supply" class="filter-input" onchange="this.form.submit()" aria-label="Insumo">
    <option value="0">Todos los insumos</option>
    <?php foreach ($insumos as $i): ?>
      <option value="<?= (int)$i['id'] ?>" <?= $insumoSel === (int)$i['id'] ? 'selected' : '' ?>><?= e($i['name']) ?></option>
    <?php endforeach; ?>
  </select>
  <div class="inv-rango">
    <input type="date" name="date_from" class="filter-input" value="<?= e($desde) ?>" onchange="this.form.submit()" aria-label="Desde">
    <span>al</span>
    <input type="date" name="date_to" class="filter-input" value="<?= e($hasta) ?>" onchange="this.form.submit()" aria-label="Hasta">
  </div>
</form>

<?php if ($hayMas): ?>
  <div class="flash flash-info">Se muestran los <?= $maximo ?> movimientos más recientes. Acorta el periodo o elige un insumo para ver el resto.</div>
<?php endif; ?>

<div class="card">
  <div class="card-body--flush">
    <?php if (!$movimientos): ?>
      <div class="empty-state">
        <div class="empty-state-title">Sin movimientos</div>
        <div class="empty-state-desc">No hay entradas ni salidas en este periodo.</div>
      </div>
    <?php else: ?>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Insumo</th><th>Fecha</th><th>Movimiento</th><th>Cantidad</th><th>Valor</th><th>Detalle</th><th>Registró</th></tr></thead>
          <tbody>
          <?php foreach ($movimientos as $m): $entra = (float)$m['quantity'] > 0; ?>
            <tr>
              <td><span class="client-name"><?= e($m['insumo']) ?></span></td>
              <td><?= e(date('d/m/Y', strtotime($m['moved_on']))) ?></td>
              <td><span class="pill"><?= e(TIPOS_MOVIMIENTO[$m['type']] ?? $m['type']) ?></span></td>
              <td class="inv-fuerte <?= $entra ? 'inv-positivo' : 'inv-negativo' ?>">
                <?= ($entra ? '+' : '−') . ' ' . e(formatearCantidadInsumo(abs((float)$m['quantity']), $m['unit'])) ?>
              </td>
              <td><?= formatPrice(abs((float)$m['total_cost'])) ?></td>
              <td class="inv-detalle">
                <?= e($m['note'] ?? '—') ?>
                <?php if ($m['appointment_id']): ?>
                  <a class="inv-enlace-cita" href="/Blue/cita.php?id=<?= (int)$m['appointment_id'] ?>">ver cita #<?= (int)$m['appointment_id'] ?></a>
                <?php endif; ?>
              </td>
              <td><?= e($m['persona'] ?? '—') ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>
