<?php
/**
 * Pestaña «Insumos» de admin/inventory.php: existencias, compras y ajustes.
 * Espera: $db.
 */
$insumos    = listarInsumos($db);
$activos    = array_filter($insumos, fn($i) => (int)$i['active'] === 1);
$porAcabar  = count(array_filter($insumos, 'insumoConPocoStock'));
$jsonDeFila = fn(array $i) => e(json_encode([
    'id' => (int)$i['id'], 'name' => $i['name'], 'unit' => $i['unit'], 'stock' => (float)$i['stock'],
    'min' => (float)$i['min_stock'], 'cost' => (float)$i['unit_cost'],
]));
?>

<div class="summary-grid">
  <div class="summary-card balance">
    <div class="label">Valor del inventario (a costo)</div>
    <div class="value"><?= formatPrice(valorInventario($insumos)) ?></div>
  </div>
  <div class="summary-card">
    <div class="label">Insumos activos</div>
    <div class="value"><?= count($activos) ?></div>
  </div>
  <div class="summary-card <?= $porAcabar ? 'expense' : '' ?>">
    <div class="label">Por acabarse</div>
    <div class="value"><?= $porAcabar ?></div>
  </div>
</div>

<div class="card">
  <div class="card-body--flush">
    <?php if (!$insumos): ?>
      <div class="empty-state">
        <div class="empty-state-title">Todavía no hay insumos</div>
        <div class="empty-state-desc">Crea el primero y registra su compra. Después indica cuánto se lleva cada servicio.</div>
      </div>
    <?php else: ?>
      <div class="table-wrap">
        <table class="data-table inv-tabla">
          <thead><tr><th>Insumo</th><th>Existencias</th><th>Mínimo</th><th>Costo por unidad</th><th>Valor</th><th>Acciones</th></tr></thead>
          <tbody>
          <?php foreach ($insumos as $i):
            $activo = (int)$i['active'] === 1;
            $stock  = (float)$i['stock'];
            $texto  = formatearCantidadInsumo($stock, $i['unit']); ?>
            <tr class="<?= $activo ? '' : 'inv-inactivo' ?>">
              <td>
                <div><!-- un solo bloque: en celular la celda es flex -->
                  <div class="client-name"><?= e($i['name']) ?></div>
                  <div class="client-phone">
                    <?= (int)$i['recetas'] > 0 ? 'En ' . (int)$i['recetas'] . ' servicio(s)' : 'Aún no está en ningún servicio' ?>
                    <?= $activo ? '' : ' · Inactivo' ?>
                  </div>
                </div>
              </td>
              <td>
                <?php if ($stock < 0): ?>
                  <span class="badge badge-cancelled"><?= e($texto) ?> · revisar</span>
                <?php elseif (insumoConPocoStock($i)): ?>
                  <span class="badge badge-pending"><?= e($texto) ?> · <?= $stock == 0.0 ? 'agotado' : 'poco' ?></span>
                <?php else: ?>
                  <span class="pill"><?= e($texto) ?></span>
                <?php endif; ?>
              </td>
              <td><?= e(formatearCantidadInsumo((float)$i['min_stock'], $i['unit'])) ?></td>
              <td><?= (float)$i['unit_cost'] > 0 ? e(formatearCostoUnitario((float)$i['unit_cost'])) . ' / ' . e($i['unit']) : '<span class="pill pill-muted">Sin precio</span>' ?></td>
              <td class="inv-fuerte"><?= formatPrice(max(0, $stock) * (float)$i['unit_cost']) ?></td>
              <td>
                <div class="inv-acciones">
                  <button type="button" class="btn-action btn-action-confirm" data-abrir="compra" data-info="<?= $jsonDeFila($i) ?>">Comprar</button>
                  <div class="rowmenu">
                    <button type="button" class="rowmenu-trigger" aria-label="Más acciones de <?= e($i['name']) ?>">
                      <svg viewBox="0 0 24 24" fill="currentColor"><circle cx="12" cy="5" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="12" cy="19" r="1.6"/></svg>
                    </button>
                    <div class="rowmenu-panel">
                      <button type="button" class="rowmenu-item" data-abrir="ajuste" data-info="<?= $jsonDeFila($i) ?>">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3 8-8"/><path d="M20 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h9"/></svg>Ajustar por conteo</button>
                      <button type="button" class="rowmenu-item" data-abrir="insumo" data-info="<?= $jsonDeFila($i) ?>">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/><path d="M18.5 2.5a2.12 2.12 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>Editar</button>
                      <form method="POST">
                        <input type="hidden" name="action" value="supply_toggle">
                        <input type="hidden" name="id" value="<?= (int)$i['id'] ?>">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <button type="submit" class="rowmenu-item">
                          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18.36 6.64a9 9 0 11-12.73 0"/><line x1="12" y1="2" x2="12" y2="12"/></svg><?= $activo ? 'Desactivar' : 'Activar' ?></button>
                      </form>
                      <div class="rowmenu-sep"></div>
                      <form method="POST" onsubmit="return confirm('¿Eliminar este insumo?')">
                        <input type="hidden" name="action" value="supply_delete">
                        <input type="hidden" name="id" value="<?= (int)$i['id'] ?>">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <button type="submit" class="rowmenu-item danger">
                          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/></svg>Eliminar</button>
                      </form>
                    </div>
                  </div>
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

<!-- ══════ Modal: crear / editar insumo ══════ -->
<div class="modal-overlay" id="insumoModal">
  <div class="modal inv-modal">
    <form method="POST">
      <div class="modal-header">
        <span class="modal-title" id="insumoTitulo">Nuevo insumo</span>
        <button type="button" class="modal-close" data-cerrar="insumoModal" aria-label="Cerrar">&times;</button>
      </div>
      <div class="modal-body">
        <div class="form-grid">
          <div class="form-field full">
            <label for="ins_nombre">Nombre</label>
            <input type="text" name="name" id="ins_nombre" class="form-control" maxlength="<?= INSUMO_NOMBRE_MAX ?>" placeholder="Ej: Gel conductor" required>
          </div>
          <div class="form-field">
            <label for="ins_unidad">Se mide en</label>
            <select name="unit" id="ins_unidad" class="form-control" required>
              <?php foreach (UNIDADES_INSUMO as $clave => $nombre): ?>
                <option value="<?= e($clave) ?>"><?= e($nombre) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-field">
            <label for="ins_minimo">Avisar cuando queden</label>
            <input type="number" name="min_stock" id="ins_minimo" class="form-control" min="0" step="0.01" value="0">
          </div>
          <div class="form-field full" id="ins_costo_campo" hidden>
            <label for="ins_costo">Costo por unidad (COP)</label>
            <input type="number" name="unit_cost" id="ins_costo" class="form-control" min="0" step="0.0001">
            <div class="form-hint">Se calcula solo con cada compra. Cámbialo únicamente para corregir un error.</div>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <input type="hidden" name="action" value="supply_save">
        <input type="hidden" name="id" id="ins_id" value="0">
        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
        <button type="button" class="btn btn-ghost" data-cerrar="insumoModal">Cancelar</button>
        <button type="submit" class="btn btn-primary">Guardar</button>
      </div>
    </form>
  </div>
</div>

<!-- ══════ Modal: registrar compra ══════ -->
<div class="modal-overlay" id="compraModal">
  <div class="modal inv-modal">
    <form method="POST">
      <div class="modal-header">
        <span class="modal-title" id="compraTitulo">Registrar compra</span>
        <button type="button" class="modal-close" data-cerrar="compraModal" aria-label="Cerrar">&times;</button>
      </div>
      <div class="modal-body">
        <div class="form-grid">
          <div class="form-field">
            <label for="com_envases">Envases o paquetes</label>
            <input type="number" name="packages" id="com_envases" class="form-control" min="0.01" step="0.01" value="1" required>
          </div>
          <div class="form-field">
            <label for="com_contenido">Cada uno trae (<span data-unidad>und</span>)</label>
            <input type="number" name="content" id="com_contenido" class="form-control" min="0.01" step="0.01" placeholder="Ej: 500" required>
          </div>
          <div class="form-field">
            <label for="com_total">Total pagado (COP)</label>
            <input type="number" name="total" id="com_total" class="form-control" min="1" step="1" placeholder="Ej: 40000" required>
          </div>
          <div class="form-field">
            <label for="com_fecha">Fecha</label>
            <input type="date" name="date" id="com_fecha" class="form-control" value="<?= date('Y-m-d') ?>" required>
          </div>
          <div class="form-field full">
            <p class="inv-calculo" id="com_calculo" role="status">Completa los datos para ver cuánto entra y a cómo sale cada unidad.</p>
          </div>
          <div class="form-field full">
            <label for="com_nota">Nota (opcional)</label>
            <input type="text" name="note" id="com_nota" class="form-control" maxlength="255" placeholder="Proveedor, factura…">
          </div>
          <div class="form-field full">
            <label class="inv-check">
              <input type="checkbox" name="register_expense" id="com_egreso" value="1" checked>
              Registrar como egreso en Finanzas
            </label>
            <div class="form-hint">Desmárcalo si estás cargando lo que ya tenías o si ese gasto ya está anotado.</div>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <input type="hidden" name="action" value="supply_purchase">
        <input type="hidden" name="supply_id" id="com_insumo" value="0">
        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
        <button type="button" class="btn btn-ghost" data-cerrar="compraModal">Cancelar</button>
        <button type="submit" class="btn btn-primary">Registrar compra</button>
      </div>
    </form>
  </div>
</div>

<!-- ══════ Modal: ajuste por conteo ══════ -->
<div class="modal-overlay" id="ajusteModal">
  <div class="modal inv-modal">
    <form method="POST">
      <div class="modal-header">
        <span class="modal-title" id="ajusteTitulo">Ajustar existencias</span>
        <button type="button" class="modal-close" data-cerrar="ajusteModal" aria-label="Cerrar">&times;</button>
      </div>
      <div class="modal-body">
        <p class="inv-calculo" id="aju_actual"></p>
        <div class="form-grid">
          <div class="form-field full">
            <label for="aju_real">¿Cuánto hay realmente? (<span data-unidad>und</span>)</label>
            <input type="number" name="real_quantity" id="aju_real" class="form-control" min="0" step="0.01" required>
          </div>
          <div class="form-field full">
            <label for="aju_motivo">Motivo</label>
            <input type="text" name="reason" id="aju_motivo" class="form-control" maxlength="255" placeholder="Ej: se derramó, producto vencido, conteo del mes" required>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <input type="hidden" name="action" value="supply_adjust">
        <input type="hidden" name="id" id="aju_id" value="0">
        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
        <button type="button" class="btn btn-ghost" data-cerrar="ajusteModal">Cancelar</button>
        <button type="submit" class="btn btn-primary">Guardar ajuste</button>
      </div>
    </form>
  </div>
</div>
