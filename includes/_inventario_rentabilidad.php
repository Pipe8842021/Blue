<?php
/**
 * Pestaña «Rentabilidad» de admin/inventory.php: margen real de los servicios
 * realizados en el periodo.
 * Espera: $db, $desde, $hasta.
 */
require_once __DIR__ . '/h-graficas.php';
require_once __DIR__ . '/h-negocio.php';

$filas   = rentabilidadPorServicio($db, $desde, $hasta);
$resumen = resumenRentabilidad($db, $desde, $hasta);
$maximoBarras = 8;
?>

<div class="solo-impresion">
  <div><?= imagenLogoNegocio(48) ?: '<strong style="font-size:20px">' . e(datoNegocio('nombre')) . '</strong>' ?></div>
  <div style="text-align:right"><strong>Informe de rentabilidad por servicio</strong><br>
    Del <?= e(fechaCorta($desde)) ?> al <?= e(fechaCorta($hasta)) ?></div>
</div>

<form method="GET" class="filters-bar">
  <input type="hidden" name="tab" value="rentabilidad">
  <div class="inv-rango">
    <input type="date" name="date_from" class="filter-input" value="<?= e($desde) ?>" onchange="this.form.submit()" aria-label="Desde">
    <span>al</span>
    <input type="date" name="date_to" class="filter-input" value="<?= e($hasta) ?>" onchange="this.form.submit()" aria-label="Hasta">
  </div>
  <button type="button" class="btn no-imprimir" onclick="window.print()">Imprimir informe</button>
</form>

<div class="summary-grid">
  <div class="summary-card income">
    <div class="label">Servicios realizados (<?= $resumen['servicios'] ?>)</div>
    <div class="value"><?= formatPrice($resumen['ingresos']) ?></div>
  </div>
  <div class="summary-card expense">
    <div class="label">Insumos gastados</div>
    <div class="value"><?= formatPrice($resumen['costo']) ?></div>
  </div>
  <div class="summary-card balance">
    <div class="label">Margen<?= $resumen['margen_pct'] !== null ? ' · ' . e(formatearNumero($resumen['margen_pct'], 1)) . '%' : '' ?></div>
    <div class="value <?= $resumen['margen'] < 0 ? 'inv-negativo' : '' ?>"><?= formatPrice($resumen['margen']) ?></div>
  </div>
</div>

<?php if ($resumen['sin_insumos'] > 0): ?>
  <div class="flash flash-info">
    <?= $resumen['sin_insumos'] ?> servicio(s) se completaron sin insumos anotados, así que su margen aparece completo.
    Define sus insumos en <a href="?tab=recetas"><strong>Insumos por servicio</strong></a> o anótalos en la cita.
  </div>
<?php endif; ?>
<?php if ($resumen['sin_costo'] > 0): ?>
  <div class="flash flash-info">
    Hay insumos gastados que no tenían precio: el margen sale más alto de lo real. Registra sus compras.
  </div>
<?php endif; ?>

<?php if ($filas): ?>
  <section class="card" style="margin-bottom:16px">
    <div class="card-header">
      <span class="card-title">Dónde está el margen</span>
      <?php if (count($filas) > $maximoBarras): ?><span class="card-sub">Los <?= $maximoBarras ?> que más dejan</span><?php endif; ?>
    </div>
    <div class="card-body">
      <ul class="graf-leyenda"><li><i></i>Margen</li><li><i class="serie-2"></i>Insumos gastados</li></ul>
      <?= barrasIngresoDividido(array_map(fn($f) => [
          'nombre'  => $f['service_name'], 'ingresos' => $f['ingresos'], 'costo' => $f['costo'],
          'texto'   => dinero($f['margen']),
          'detalle' => $f['veces'] . ($f['veces'] === 1 ? ' vez' : ' veces') . ' · insumos ' . formatPrice($f['costo']),
      ], array_slice($filas, 0, $maximoBarras))) ?>
    </div>
  </section>
<?php endif; ?>

<div class="card">
  <div class="card-body--flush">
    <?php if (!$filas): ?>
      <div class="empty-state">
        <div class="empty-state-title">Sin servicios en este periodo</div>
        <div class="empty-state-desc">El margen se calcula con las citas que se completen desde que el inventario está activo.</div>
      </div>
    <?php else: ?>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Servicio</th><th>Veces</th><th>Ingresos</th><th>Insumos</th><th>Margen</th><th>% del ingreso</th></tr></thead>
          <tbody>
          <?php foreach ($filas as $f): $ancho = max(0, min(100, (float)$f['margen_pct'])); ?>
            <tr>
              <td><span class="client-name"><?= e($f['service_name']) ?></span></td>
              <td><?= $f['veces'] ?></td>
              <td><?= formatPrice($f['ingresos']) ?></td>
              <td><?= formatPrice($f['costo']) ?></td>
              <td class="inv-fuerte <?= $f['margen'] < 0 ? 'inv-negativo' : 'inv-positivo' ?>"><?= formatPrice($f['margen']) ?></td>
              <td>
                <?php if ($f['margen_pct'] === null): ?>
                  —
                <?php else: ?>
                  <span class="inv-pct">
                    <span class="inv-barra" aria-hidden="true"><span style="width:<?= $ancho ?>%"></span></span>
                    <?= e(formatearNumero($f['margen_pct'], 1)) ?>%
                  </span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<p class="inv-nota">
  <strong>Margen = precio del servicio al completar la cita − costo de los insumos que gastó.</strong>
  No resta comisiones, arriendo ni otros gastos.
  <?php if (abs($resumen['ajustes']) >= 1): ?>
    Aparte, los ajustes por conteo del periodo
    <?= $resumen['ajustes'] < 0 ? 'restaron' : 'sumaron' ?> <strong><?= formatPrice(abs($resumen['ajustes'])) ?></strong> en insumos.
  <?php endif; ?>
</p>
