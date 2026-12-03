<?php
/**
 * Sección «Tienda» de la portada: catálogo completo, carrito y envío del pedido,
 * sin salir de la página de inicio. La incluye index.php.
 * Espera: $tienda = datosTiendaPublica() (includes/h-pedidos.php).
 *
 * El carrito (botón flotante y panel) es el mismo de siempre: assets/js/tienda.js
 * y assets/css/tienda.css. La clase .tienda-page activa sus estilos aquí dentro.
 */
$productos   = $tienda['productos'];
$pagoEnLinea = $tienda['pagoEnLinea'];
$icoBolsa    = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 2L3 6v14a2 2 0 002 2h14a2 2 0 002-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 01-8 0"/></svg>';
?>
<section class="productos tienda-page tienda-inicio" id="tienda" aria-labelledby="tienda-titulo">
  <div class="section-badge">Tienda</div>
  <h2 class="section-title" id="tienda-titulo">Cuida tu piel <span class="accent">en casa</span></h2>
  <p class="section-sub">Productos elegidos por nuestro equipo. Arma tu pedido aquí mismo y recógelo en el centro cuando esté listo.</p>
  <?php if (datoNegocio('direccion') !== ''): ?>
    <div class="t-hero-pickup">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0118 0z"/><circle cx="12" cy="10" r="3"/></svg>
      Recoge en <?= e(datoNegocio('direccion')) ?>
    </div>
  <?php endif; ?>

  <div class="t-grid">
    <?php foreach ($productos as $p):
      $img   = urlImagenProducto($p['image'] ?? null);
      $pocas = productoConPocoStock($p); ?>
      <article class="prd-card" id="producto-<?= (int)$p['id'] ?>" data-id="<?= (int)$p['id'] ?>">
        <div class="prd-img">
          <?php if ($img): ?>
            <img src="<?= e($img) ?>" alt="<?= e($p['name']) ?>" loading="lazy">
          <?php else: ?>
            <div class="prd-img-vacia"><?= $icoBolsa ?></div>
          <?php endif; ?>
          <?php if ($p['agotado']): ?>
            <span class="prd-etiqueta prd-etiqueta--agotado">Agotado</span>
          <?php elseif ($pocas): ?>
            <span class="prd-etiqueta prd-etiqueta--poco">Últimas <?= (int)$p['stock'] ?></span>
          <?php endif; ?>
        </div>
        <div class="prd-body">
          <h3><?= e($p['name']) ?></h3>
          <?php if (!empty($p['description'])): ?><p><?= e($p['description']) ?></p><?php endif; ?>
          <div class="prd-foot">
            <span class="prd-price"><?= e(formatPrice($p['price'])) ?></span>
            <div class="prd-actions"></div>
          </div>
        </div>
      </article>
    <?php endforeach; ?>
  </div>

  <!-- ── Botón flotante del pedido (aparece al agregar el primer producto) ── -->
  <button type="button" class="cart-fab is-empty" id="cart-fab" aria-label="Ver mi pedido" aria-controls="cart-panel">
    <?= $icoBolsa ?>
    <span id="cart-fab-total">Mi pedido</span>
    <span class="cart-fab-n" id="cart-fab-n">0</span>
  </button>

  <!-- ── Panel del pedido ── -->
  <div class="cart-overlay" id="cart-overlay"></div>
  <aside class="cart-panel" id="cart-panel" role="dialog" aria-modal="true" aria-labelledby="cart-titulo" aria-hidden="true">
    <div class="cart-head">
      <h2 id="cart-titulo">Tu pedido</h2>
      <button type="button" class="cart-close" id="cart-close" aria-label="Cerrar">&times;</button>
    </div>

    <div class="cart-scroll">
      <div class="cart-vacio" id="cart-vacio">
        Todavía no has agregado productos.<br>
        <button type="button" class="btn-sec" id="cart-seguir" style="margin-top:16px">Ver productos</button>
      </div>

      <div id="cart-resumen">
        <div id="cart-items"></div>
        <div class="cart-totales"><span>Total</span><strong id="cart-total">$0</strong></div>
        <div class="cart-entrega">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0118 0z"/><circle cx="12" cy="10" r="3"/></svg>
          <div>
            <strong>Recoges en el centro</strong><br>
            <?= e(datoNegocio('direccion')) ?> · <?= e(datoNegocio('horario')) ?>
            <small>Envío a domicilio: próximamente.</small>
          </div>
        </div>
      </div>

      <form id="cart-form" novalidate hidden>
        <div class="cart-mensaje" id="cart-mensaje" role="alert" hidden></div>

        <div class="t-campo">
          <label for="f-nombre">Nombre completo *</label>
          <input type="text" id="f-nombre" autocomplete="name" placeholder="Tu nombre completo">
          <span class="t-error">Escribe tu nombre.</span>
        </div>
        <div class="t-campo">
          <label for="f-telefono">Teléfono / WhatsApp *</label>
          <input type="tel" id="f-telefono" autocomplete="tel" placeholder="+57 300 000 0000">
          <span class="t-error">Escribe un teléfono válido (con código de país si no es de Colombia).</span>
        </div>
        <div class="t-campo">
          <label for="f-correo">Correo electrónico</label>
          <input type="email" id="f-correo" autocomplete="email" placeholder="opcional">
          <span class="t-error">El correo no parece válido.</span>
        </div>
        <div class="t-campo">
          <label for="f-nota">Nota para el pedido</label>
          <textarea id="f-nota" rows="2" maxlength="<?= PEDIDO_NOTA_MAX ?>" placeholder="¿Algo que debamos saber?"></textarea>
        </div>

        <?php if ($tienda['correoActivo']): ?>
        <label class="t-aviso" id="aviso-correo" hidden>
          <input type="checkbox" id="f-correo-aviso" checked>
          <span><strong>Avisarme por correo</strong><small>Te enviamos la confirmación y el aviso de que está listo.</small></span>
        </label>
        <?php endif; ?>
      </form>

      <!-- Pedido enviado (sin pasarela): el equipo coordina el pago -->
      <div class="cart-exito" id="cart-exito" hidden>
        <div class="cart-exito-icono">✓</div>
        <h3>¡Pedido recibido! <span id="exito-numero"></span></h3>
        <p>Te contactaremos por WhatsApp para coordinar el pago. Cuando lo recibamos empezamos a prepararlo y te avisamos apenas esté listo.</p>
        <a href="#" id="exito-enlace" class="btn-sec btn-sec--primario">Ver el estado de mi pedido</a>
      </div>
    </div>

    <div class="cart-foot" id="cart-foot" hidden>
      <button type="submit" form="cart-form" class="btn-pedido" id="btn-pedido">
        <?= $icoBolsa ?><span id="btn-pedido-label"><?= $pagoEnLinea ? 'Pagar' : 'Enviar pedido' ?></span>
      </button>
      <p class="cart-legal">
        <?php if ($pagoEnLinea): ?>
          Te llevaremos al checkout seguro de <strong>Wompi</strong> (tarjetas, PSE, Nequi y Bancolombia). Guardamos tus productos unos minutos mientras pagas.
        <?php else: ?>
          Sin pagar ahora: el equipo te contacta para coordinar el pago y la entrega.
        <?php endif; ?>
      </p>
    </div>
  </aside>
</section>

<script>
// Catálogo y reglas que usa tienda.js (el servidor vuelve a validar todo al crear el pedido).
window.BLUE_TIENDA = <?= json_encode($tienda['js'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<script src="/Blue/assets/js/tienda.js?v=<?= @filemtime(__DIR__ . '/../assets/js/tienda.js') ?>"></script>
