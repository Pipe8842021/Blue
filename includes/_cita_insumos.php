<?php
/**
 * Bloque «Insumos utilizados» de cita.php (solo personal, citas completadas).
 * El administrador ve además los costos y el margen de la cita.
 * Espera: $db, $citaId, $esAdmin.
 */
require_once __DIR__ . '/h-rentabilidad.php';   // margenPorcentaje(), formatearNumero()

$consumos    = consumosDeCita($db, $citaId);
$insumosCita = listarInsumos($db, true);
$costoCita   = 0.0;
foreach ($consumos as $registro) {
    foreach ($registro['lineas'] as $l) $costoCita += (float)$l['quantity'] * (float)$l['unit_cost'];
}
$precioCita = (float)array_sum(array_column($consumos, 'price'));
?>
<div class="cita-bloque cita-bloque--staff" id="insumos">
  <h2 class="cita-bloque-titulo">Insumos utilizados</h2>

  <?php if (!$consumos): ?>
    <p class="cita-vacio">Esta cita no descontó insumos: se completó antes de activar el inventario o no tiene servicios.</p>

  <?php else: ?>
    <form method="POST">
      <?php foreach ($consumos as $registro): ?>
        <fieldset class="inv-servicio">
          <legend><?= e($registro['service_name']) ?></legend>
          <?php if (!$registro['lineas']): ?>
            <p class="cita-vacio">Sin insumos anotados.</p>
          <?php endif; ?>
          <?php foreach ($registro['lineas'] as $l): $campo = 'insumo_' . (int)$l['id']; ?>
            <div class="inv-linea">
              <label for="<?= $campo ?>"><?= e($l['name']) ?>
                <?php if ($esAdmin): ?><small><?= e(formatPrice((float)$l['quantity'] * (float)$l['unit_cost'])) ?></small><?php endif; ?>
              </label>
              <input type="number" id="<?= $campo ?>" name="cantidad[<?= (int)$l['id'] ?>]" min="0" step="0.01"
                     value="<?= e((string)(float)$l['quantity']) ?>" required>
              <span><?= e($l['unit']) ?></span>
            </div>
          <?php endforeach; ?>
        </fieldset>
      <?php endforeach; ?>

      <?php if ($insumosCita): ?>
        <div class="inv-agregar cf-grid">
          <?php if (count($consumos) > 1): ?>
            <div class="cf-campo cf-campo--ancho">
              <label for="nuevo_registro">Agregar al servicio</label>
              <select id="nuevo_registro" name="nuevo_registro">
                <?php foreach ($consumos as $registro): ?>
                  <option value="<?= (int)$registro['id'] ?>"><?= e($registro['service_name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          <?php else: ?>
            <input type="hidden" name="nuevo_registro" value="<?= (int)$consumos[0]['id'] ?>">
          <?php endif; ?>
          <div class="cf-campo">
            <label for="nuevo_insumo">Otro insumo que se usó</label>
            <select id="nuevo_insumo" name="nuevo_insumo">
              <option value="0">Ninguno</option>
              <?php foreach ($insumosCita as $i): ?>
                <option value="<?= (int)$i['id'] ?>"><?= e($i['name']) ?> (<?= e($i['unit']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="cf-campo">
            <label for="nueva_cantidad">Cantidad</label>
            <input type="number" id="nueva_cantidad" name="nueva_cantidad" min="0.01" step="0.01">
          </div>
        </div>
      <?php endif; ?>

      <?php if ($esAdmin): $pct = margenPorcentaje($precioCita, $precioCita - $costoCita); ?>
        <dl class="inv-cifras inv-cifras--cita">
          <div><dt>Servicios</dt><dd><?= e(formatPrice($precioCita)) ?></dd></div>
          <div><dt>Costo de insumos</dt><dd class="inv-negativo">− <?= e(formatPrice($costoCita)) ?></dd></div>
          <div><dt>Margen<?= $pct !== null ? ' · ' . e(formatearNumero($pct, 1)) . '%' : '' ?></dt>
               <dd class="<?= $precioCita - $costoCita < 0 ? 'inv-negativo' : 'inv-positivo' ?>"><?= e(formatPrice($precioCita - $costoCita)) ?></dd></div>
        </dl>
      <?php endif; ?>

      <input type="hidden" name="action" value="guardar_insumos">
      <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
      <button type="submit" class="cita-btn-primario">Guardar cantidades</button>
      <p class="cf-pie">Ya vienen descontadas las cantidades habituales: cambia solo lo que fue distinto. Pon <em>0</em> para quitar un insumo.</p>
    </form>
  <?php endif; ?>
</div>
