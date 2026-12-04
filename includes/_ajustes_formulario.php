<?php
/**
 * Formularios de Configuración que salen de camposAjustes(): datos del negocio,
 * página de inicio y reglas. Lo incluye admin/settings.php.
 * Espera: $tab (grupo) y $borrador (lo escrito en un envío rechazado, o null).
 */
$cabeceras = [
    'negocio' => ['Datos del negocio', 'Es lo que ven tus clientes en el sitio, en la reserva y en los correos.'],
    'inicio'  => ['Página de inicio', 'Los textos de la portada y del pie de tu sitio. La franja de datos se arma sola con tu catálogo y tus reglas.'],
    'reglas'  => ['Reservas y tienda', 'Los tiempos con los que se comportan la agenda y los pedidos.'],
];
$bloques = [
    'negocio' => ['Contacto'       => ['nombre', 'telefono', 'correo', 'direccion', 'horario'],
                  'Redes sociales' => ['instagram', 'facebook', 'tiktok'],
                  'Datos legales'  => ['razon_social', 'nit', 'permisos']],
    'inicio'  => ['Portada'        => ['hero_etiqueta', 'hero_titulo', 'hero_destacado', 'hero_texto'],
                  'Pie de página'  => ['lema']],
    'reglas'  => ['Reservas'       => ['horas_minimas_cancelacion', 'otro_servicio_minutos'],
                  'Tienda'         => ['horas_pedido_sin_pago']],
];
$campos       = camposAjustes()[$tab];
$conBorrador  = is_array($borrador) && ($borrador['grupo'] ?? '') === $tab;
$anchos       = ['nombre', 'direccion', 'horario', 'razon_social', 'permisos', 'hero_titulo', 'hero_texto', 'lema', 'horas_pedido_sin_pago'];
$tiposDeInput = ['correo' => 'email', 'telefono' => 'tel', 'enlace' => 'url', 'entero' => 'number'];
?>
<div class="settings-panel-head">
  <div>
    <h3><?= e($cabeceras[$tab][0]) ?></h3>
    <p><?= e($cabeceras[$tab][1]) ?></p>
  </div>
  <span class="settings-unsaved-pill" id="unsaved-<?= e($tab) ?>">Cambios sin guardar</span>
</div>

<form method="POST" class="js-settings-form aj-form" data-pill="unsaved-<?= e($tab) ?>" novalidate>
  <?php foreach ($bloques[$tab] as $titulo => $claves): ?>
    <section class="card aj-bloque">
      <div class="card-header"><span class="card-title"><?= e($titulo) ?></span></div>
      <div class="card-body">
        <div class="form-grid">
          <?php foreach ($claves as $clave):
            $c     = $campos[$clave];
            $id    = 'aj_' . $clave;
            $valor = $conBorrador ? (string)($borrador['datos'][$clave] ?? '') : datoNegocio($clave);
            $error = $conBorrador ? ($borrador['errores'][$clave] ?? null) : null;
            $describe = trim((isset($c['ayuda']) ? $id . '_ayuda ' : '') . ($error ? $id . '_error' : '')); ?>
            <div class="form-field <?= in_array($clave, $anchos, true) ? 'full' : '' ?>">
              <label for="<?= $id ?>"><?= e($c['etiqueta']) ?><?= empty($c['requerido']) ? ' <small>(opcional)</small>' : '' ?></label>
              <?php if ($c['tipo'] === 'parrafo'): ?>
                <textarea id="<?= $id ?>" name="<?= e($clave) ?>" class="form-control <?= $error ? 'is-invalid' : '' ?>" rows="<?= $c['max'] > 500 ? 6 : 3 ?>"
                          maxlength="<?= (int)$c['max'] ?>" <?= $describe ? 'aria-describedby="' . $describe . '"' : '' ?>><?= e($valor) ?></textarea>
              <?php else: ?>
                <input id="<?= $id ?>" name="<?= e($clave) ?>" type="<?= $tiposDeInput[$c['tipo']] ?? 'text' ?>"
                       class="form-control <?= $error ? 'is-invalid' : '' ?>" value="<?= e($valor) ?>"
                       <?php if ($c['tipo'] === 'entero'): ?>min="<?= (int)$c['min'] ?>" max="<?= (int)$c['max'] ?>" step="1" inputmode="numeric"<?php else: ?>maxlength="<?= (int)$c['max'] ?>"<?php endif; ?>
                       <?= $c['tipo'] === 'enlace' ? 'placeholder="https://www.' . e($c['dominio']) . '/tu-cuenta"' : '' ?>
                       <?= $error ? 'aria-invalid="true"' : '' ?>
                       <?= $describe ? 'aria-describedby="' . $describe . '"' : '' ?>>
              <?php endif; ?>
              <?php if (isset($c['ayuda'])): ?><span class="form-hint" id="<?= $id ?>_ayuda"><?= e($c['ayuda']) ?></span><?php endif; ?>
              <?php if ($error): ?><span class="field-feedback error" id="<?= $id ?>_error"><?= e($error) ?></span><?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </section>
  <?php endforeach; ?>

  <div class="aj-guardar">
    <input type="hidden" name="action" value="ajustes">
    <input type="hidden" name="grupo" value="<?= e($tab) ?>">
    <input type="hidden" name="tab" value="<?= e($tab) ?>">
    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
    <button type="submit" class="btn btn-primary">Guardar cambios</button>
  </div>
</form>
