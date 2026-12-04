/* ============================================================
   inventario.js — Ventanas de admin/inventory.php
   Los botones abren su modal con data-abrir="insumo|compra|ajuste|receta"
   y, si editan algo, los datos en data-info (JSON).
   ============================================================ */
(function () {
  'use strict';

  const $       = id => document.getElementById(id);
  const abrir   = id => $(id).classList.add('open');
  const cerrar  = id => $(id).classList.remove('open');
  const numero  = (n, decimales = 2) => n.toLocaleString('es-CO', { maximumFractionDigits: decimales });
  const pesos   = n => (n < 0 ? '−$' : '$') + numero(Math.abs(n), 0);
  const ponerUnidad = (modal, unidad) =>
    $(modal).querySelectorAll('[data-unidad]').forEach(el => { el.textContent = unidad; });

  // ── Insumo (crear / editar) ───────────────────────────────
  function abrirInsumo(insumo) {
    $('insumoTitulo').textContent = insumo ? 'Editar insumo' : 'Nuevo insumo';
    $('ins_id').value     = insumo ? insumo.id : 0;
    $('ins_nombre').value = insumo ? insumo.name : '';
    $('ins_unidad').value = insumo ? insumo.unit : 'und';
    $('ins_minimo').value = insumo ? insumo.min : 0;
    $('ins_costo').value  = insumo ? insumo.cost : '';
    $('ins_costo_campo').hidden = !insumo;
    abrir('insumoModal');
  }

  // ── Compra ────────────────────────────────────────────────
  let unidadCompra = 'und';

  function calcularCompra() {
    const envases   = parseFloat($('com_envases').value);
    const contenido = parseFloat($('com_contenido').value);
    const total     = parseFloat($('com_total').value);
    const cantidad  = envases * contenido;
    const salida    = $('com_calculo');

    if (!(cantidad > 0) || !(total > 0)) {
      salida.textContent = 'Completa los datos para ver cuánto entra y a cómo sale cada unidad.';
      return;
    }
    salida.textContent = `Entran ${numero(cantidad)} ${unidadCompra} · pagaste ${pesos(total)} · `
      + `cada ${unidadCompra} sale a $${numero(total / cantidad, 4)}.`;
  }

  function abrirCompra(insumo) {
    unidadCompra = insumo.unit;
    $('compraTitulo').textContent = 'Compra de ' + insumo.name;
    $('com_insumo').value    = insumo.id;
    $('com_envases').value   = 1;
    $('com_contenido').value = insumo.unit === 'und' ? 1 : '';
    $('com_total').value     = '';
    $('com_nota').value      = '';
    $('com_egreso').checked  = true;
    ponerUnidad('compraModal', insumo.unit);
    calcularCompra();
    abrir('compraModal');
  }

  // ── Ajuste por conteo ─────────────────────────────────────
  function abrirAjuste(insumo) {
    $('ajusteTitulo').textContent = 'Ajustar ' + insumo.name;
    $('aju_actual').textContent   = `Según el sistema hay ${numero(insumo.stock)} ${insumo.unit}.`;
    $('aju_id').value     = insumo.id;
    $('aju_real').value   = '';
    $('aju_motivo').value = '';
    ponerUnidad('ajusteModal', insumo.unit);
    abrir('ajusteModal');
  }

  // ── Insumos de un servicio ────────────────────────────────
  let precioServicio = 0;

  function calcularReceta() {
    let costo = 0;
    $('recetaFilas').querySelectorAll('.inv-receta-fila').forEach(fila => {
      const opcion = fila.querySelector('select').selectedOptions[0];
      fila.querySelector('.inv-unidad').textContent = opcion?.dataset.unit || '';
      costo += (parseFloat(fila.querySelector('input').value) || 0) * (parseFloat(opcion?.dataset.cost) || 0);
    });
    $('recetaResumen').textContent =
      `Insumos: ${pesos(costo)} · Precio: ${pesos(precioServicio)} · Margen estimado: ${pesos(precioServicio - costo)}`;
  }

  function agregarFila(linea) {
    const fila = $('recetaFila').content.firstElementChild.cloneNode(true);
    if (linea) {
      fila.querySelector('select').value = linea.supply_id;
      fila.querySelector('input').value  = linea.quantity;
    }
    $('recetaFilas').appendChild(fila);
    return fila;
  }

  function abrirReceta(servicio) {
    precioServicio = servicio.price;
    $('recetaTitulo').textContent = 'Insumos de ' + servicio.name;
    $('receta_servicio').value    = servicio.id;
    $('recetaFilas').replaceChildren();
    if (servicio.lines.length) servicio.lines.forEach(agregarFila);
    else agregarFila();
    calcularReceta();
    abrir('recetaModal');
  }

  // ── Eventos ───────────────────────────────────────────────
  const ventanas = { insumo: abrirInsumo, compra: abrirCompra, ajuste: abrirAjuste, receta: abrirReceta };

  document.addEventListener('click', e => {
    const abre = e.target.closest('[data-abrir]');
    if (abre) {
      ventanas[abre.dataset.abrir]?.(abre.dataset.info ? JSON.parse(abre.dataset.info) : null);
      return;
    }
    const quitar = e.target.closest('.inv-quitar');
    if (quitar) {
      quitar.closest('.inv-receta-fila').remove();
      calcularReceta();
      return;
    }
    const cierra = e.target.closest('[data-cerrar]');
    if (cierra) cerrar(cierra.dataset.cerrar);
    if (e.target.classList.contains('modal-overlay')) e.target.classList.remove('open');
  });

  document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
      document.querySelectorAll('.modal-overlay.open').forEach(m => m.classList.remove('open'));
    }
  });

  ['com_envases', 'com_contenido', 'com_total'].forEach(id => $(id)?.addEventListener('input', calcularCompra));
  $('recetaAgregar')?.addEventListener('click', () => { agregarFila().querySelector('select').focus(); calcularReceta(); });
  $('recetaFilas')?.addEventListener('input', calcularReceta);
  $('recetaFilas')?.addEventListener('change', calcularReceta);
})();
