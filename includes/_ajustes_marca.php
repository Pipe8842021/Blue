<?php
/**
 * Sección «Logo» de Configuración: vista previa, subir y quitar.
 * Lo incluye admin/settings.php.
 */
$logoActual = urlLogoNegocio();
[$marca1, $marca2] = partesNombreNegocio();
?>
<div class="settings-panel-head">
  <div>
    <h3>Logo</h3>
    <p>Va dentro del círculo de la marca; el nombre del negocio se queda al lado. Aparece en el sitio, la reserva,
       la tienda, el inicio de sesión, el panel y los informes impresos.</p>
  </div>
</div>

<section class="card aj-bloque">
  <div class="card-header"><span class="card-title" id="ajVistaTitulo"><?= $logoActual ? 'Tu logo actual' : 'Marca por defecto' ?></span></div>
  <div class="card-body">
    <div class="aj-vistas">
      <?php foreach (['claro' => 'En el sitio', 'oscuro' => 'En el menú del panel'] as $fondo => $donde): ?>
        <figure class="aj-vista aj-vista--<?= $fondo ?>">
          <div class="aj-vista-lienzo">
            <span class="aj-vista-marca">
              <span class="aj-vista-circulo">
                <img class="aj-vista-logo" src="<?= e($logoActual ?? '') ?>" alt="Vista previa del logo" <?= $logoActual ? '' : 'hidden' ?>>
                <span class="aj-vista-icono" <?= $logoActual ? 'hidden' : '' ?>><?= iconoMarcaPorDefecto(22) ?></span>
              </span>
              <span class="aj-vista-nombre"><span><?= e($marca1) ?></span><span><?= e($marca2) ?></span></span>
            </span>
          </div>
          <figcaption><?= e($donde) ?></figcaption>
        </figure>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="card aj-bloque">
  <div class="card-header"><span class="card-title">Cambiar el logo</span></div>
  <div class="card-body">
    <form method="POST" enctype="multipart/form-data" class="aj-subir">
      <label class="aj-zona" for="ajLogo">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
        <span><strong id="ajNombreArchivo">Elegir una imagen</strong><small>PNG, JPG o WEBP · máximo 1 MB · al menos 64 píxeles. Usa una imagen cuadrada: se recorta en círculo.</small></span>
      </label>
      <input type="file" name="logo" id="ajLogo" accept=".png,.jpg,.jpeg,.webp" required class="aj-archivo">
      <input type="hidden" name="action" value="logo_subir">
      <input type="hidden" name="tab" value="marca">
      <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
      <div class="aj-guardar">
        <button type="submit" class="btn btn-primary">Guardar logo</button>
      </div>
    </form>

    <?php if ($logoActual): ?>
      <form method="POST" onsubmit="return confirm('¿Quitar el logo y volver a la marca por defecto?')" class="aj-quitar">
        <input type="hidden" name="action" value="logo_quitar">
        <input type="hidden" name="tab" value="marca">
        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
        <button type="submit" class="btn btn-ghost">Quitar el logo</button>
      </form>
    <?php endif; ?>
  </div>
</section>

<script>
// Muestra el logo elegido antes de guardarlo.
document.getElementById('ajLogo')?.addEventListener('change', e => {
  const archivo = e.target.files[0];
  if (!archivo) return;
  const url = URL.createObjectURL(archivo);
  document.querySelectorAll('.aj-vista-logo').forEach(img => { img.src = url; img.hidden = false; });
  document.querySelectorAll('.aj-vista-icono').forEach(el => { el.hidden = true; });
  document.getElementById('ajNombreArchivo').textContent = archivo.name;
  document.getElementById('ajVistaTitulo').textContent = 'Vista previa (todavía sin guardar)';
});
</script>
