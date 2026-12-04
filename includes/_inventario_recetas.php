<?php
/**
 * Pestaña «Insumos por servicio» de admin/inventory.php: cuánto se lleva cada
 * servicio y el margen que deja con los costos de hoy.
 * Espera: $db.
 */
$servicios = serviciosConCostoDeReceta($db);
$recetas   = recetasPorServicio($db);
$insumos   = listarInsumos($db);
?>

<?php if (!$insumos): ?>
  <div class="flash flash-info">Primero crea tus insumos en la pestaña <a href="?tab=insumos"><strong>Insumos</strong></a>.</div>
<?php endif; ?>

<div class="card">
  <div class="card-body--flush">
    <?php if (!$servicios): ?>
      <div class="empty-state"><div class="empty-state-title">No hay servicios todavía</div></div>
    <?php else: ?>
      <div class="table-wrap">
        <table class="data-table inv-tabla">
          <thead><tr><th>Servicio</th><th>Precio</th><th>Insumos</th><th>Margen estimado</th><th>Acciones</th></tr></thead>
          <tbody>
          <?php foreach ($servicios as $s):
            $precio = (float)$s['price'];
            $costo  = (float)$s['costo'];
            $pct    = margenPorcentaje($precio, $precio - $costo);
            $info   = e(json_encode([
                'id' => (int)$s['id'], 'name' => $s['name'], 'price' => $precio, 'lines' => $recetas[(int)$s['id']] ?? [],
            ])); ?>
            <tr class="<?= (int)$s['active'] === 1 ? '' : 'inv-inactivo' ?>">
              <td>
                <div><!-- un solo bloque: en celular la celda es flex -->
                  <div class="client-name"><?= e($s['name']) ?></div>
                  <div class="client-phone"><?= e($s['category_name']) ?><?= (int)$s['active'] === 1 ? '' : ' · Inactivo' ?></div>
                </div>
              </td>
              <td><?= formatPrice($precio) ?></td>
              <td>
                <?php if ((int)$s['lineas'] === 0): ?>
                  <span class="pill pill-muted">Sin definir</span>
                <?php else: ?>
                  <span class="inv-fuerte"><?= formatPrice($costo) ?></span>
                  <div class="client-phone">
                    <?= (int)$s['lineas'] ?> insumo(s)<?= (int)$s['sin_costo'] > 0 ? ' · ' . (int)$s['sin_costo'] . ' sin precio' : '' ?>
                  </div>
                <?php endif; ?>
              </td>
              <td>
                <?php if ((int)$s['lineas'] === 0): ?>
                  <span class="client-phone">Define sus insumos</span>
                <?php else: ?>
                  <span class="inv-fuerte <?= $precio - $costo < 0 ? 'inv-negativo' : 'inv-positivo' ?>"><?= formatPrice($precio - $costo) ?></span>
                  <?php if ($pct !== null): ?><div class="client-phone"><?= e(formatearNumero($pct, 1)) ?>% del precio</div><?php endif; ?>
                <?php endif; ?>
              </td>
              <td>
                <button type="button" class="btn-action" data-abrir="receta" data-info="<?= $info ?>" <?= $insumos ? '' : 'disabled' ?>>
                  <?= (int)$s['lineas'] === 0 ? 'Definir insumos' : 'Editar insumos' ?>
                </button>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>
<p class="inv-nota">El margen estimado usa el costo promedio de hoy. El margen real, con lo que de verdad se gastó, está en
  <a href="?tab=rentabilidad">Rentabilidad</a>.</p>

<!-- ══════ Modal: insumos de un servicio ══════ -->
<div class="modal-overlay" id="recetaModal">
  <div class="modal inv-modal inv-modal--ancho">
    <form method="POST">
      <div class="modal-header">
        <span class="modal-title" id="recetaTitulo">Insumos del servicio</span>
        <button type="button" class="modal-close" data-cerrar="recetaModal" aria-label="Cerrar">&times;</button>
      </div>
      <div class="modal-body">
        <p class="inv-calculo">Indica cuánto se gasta en <strong>una sesión</strong> del servicio.</p>
        <div id="recetaFilas"></div>
        <button type="button" class="btn btn-ghost btn-sm" id="recetaAgregar">+ Agregar insumo</button>
        <p class="inv-resumen-receta" id="recetaResumen" role="status"></p>
      </div>
      <div class="modal-footer">
        <input type="hidden" name="action" value="recipe_save">
        <input type="hidden" name="service_id" id="receta_servicio" value="0">
        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
        <button type="button" class="btn btn-ghost" data-cerrar="recetaModal">Cancelar</button>
        <button type="submit" class="btn btn-primary">Guardar</button>
      </div>
    </form>
  </div>
</div>

<template id="recetaFila">
  <div class="inv-receta-fila">
    <select name="linea_insumo[]" class="form-control" aria-label="Insumo">
      <option value="0" data-unit="" data-cost="0">Elige un insumo…</option>
      <?php foreach ($insumos as $i): $activo = (int)$i['active'] === 1; ?>
        <option value="<?= (int)$i['id'] ?>" data-unit="<?= e($i['unit']) ?>"
                data-cost="<?= e($activo ? (float)$i['unit_cost'] : 0) ?>">
          <?= e($i['name']) ?><?= $activo ? '' : ' (inactivo)' ?>
        </option>
      <?php endforeach; ?>
    </select>
    <input type="number" name="linea_cantidad[]" class="form-control" min="0.01" step="0.01" placeholder="Cantidad" aria-label="Cantidad">
    <span class="inv-unidad"></span>
    <button type="button" class="inv-quitar" aria-label="Quitar insumo">&times;</button>
  </div>
</template>
