


/* ============================================================
   BLUE THERAPY — Booking Wizard
   ============================================================ */

'use strict';

// ── Íconos (reemplazan emojis; mismo trazo que los del resto del aplicativo) ──
const svgIcono = (trazos, px) =>
  `<svg width="${px}" height="${px}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" ` +
  `stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${trazos}</svg>`;
const ICO_CALENDARIO = svgIcono('<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>', 18);
const ICO_RELOJ_CHICO = svgIcono('<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>', 14);
const ICO_CHECK_CHICO = svgIcono('<circle cx="12" cy="12" r="10"/><path d="M8 12l3 3 5-6"/>', 14);

// ── Constants ──────────────────────────────────────────────
// Los horarios (grilla, días abiertos y cupos) los calcula el servidor según
// la agenda de cada profesional: ver api/availability.php e includes/h-agendas.php.
const DAY_NAMES  = ['Dom','Lun','Mar','Mié','Jue','Vie','Sáb'];
const MONTH_NAMES = ['enero','febrero','marzo','abril','mayo','junio',
                     'julio','agosto','septiembre','octubre','noviembre','diciembre'];
const MONTH_SHORT = ['Ene','Feb','Mar','Abr','May','Jun','Jul','Ago','Sep','Oct','Nov','Dic'];

// ── Pasarela de pago ───────────────────────────────────────
// Lo inyecta booking.php desde config/wompi.php. Si no hay llaves
// configuradas, `activo` llega en false y el wizard funciona como antes.
const PAGOS = Object.assign(
  { activo: false, obligatorio: false, porcentaje: 30, minimo: 0, maximo: 0, redondearA: 0, minutos: 20, demo: false },
  window.BLUE_PAGOS || {}
);

// ── Otro servicio ──────────────────────────────────────────
// Servicio fuera del catálogo: el cliente lo describe y el equipo lo cotiza.
// Lo inyecta booking.php desde config/negocio.php (minutos que ocupa en la agenda).
const OTRO = Object.assign({ minutos: 30 }, window.BLUE_OTRO || {});

// ── Booking state ──────────────────────────────────────────
const booking = {
  step: 1,
  services: [],          // [{id, name, duration, price}]
  otroActivo: false,     // marcó «Otro servicio» (excluye a los del catálogo)
  otroTexto: '',         // lo que escribió el cliente
  totalDuration: 0,
  date: null,            // "YYYY-MM-DD"
  timeStart: null,       // "HH:MM"
  timeEnd: null,         // "HH:MM"
  staffId: 0,            // profesional elegida; 0 = «cualquiera disponible»
  name: '', phone: '', email: '', note: '', emailReminder: false,
  documentoVip: '',      // documento VIP escrito en el paso 3 (normalizado)
};

let disponibilidad      = null; // última respuesta de api/availability.php
let cacheDisponibilidad = '';   // semana|servicios|profesional de esa respuesta
let currentWeekStart = getMonday(new Date());

// ── Date helpers ───────────────────────────────────────────
function getMonday(d) {
  const r = new Date(d);
  const day = r.getDay();
  r.setDate(r.getDate() - day + (day === 0 ? -6 : 1));
  r.setHours(0, 0, 0, 0);
  return r;
}

function addDays(d, n) {
  const r = new Date(d);
  r.setDate(r.getDate() + n);
  return r;
}

function toISO(d) {
  return d.toISOString().split('T')[0];
}

function toMin(t) {
  const [h, m] = t.split(':').map(Number);
  return h * 60 + m;
}

function fromMin(m) {
  return `${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`;
}

function fmtTime(t) {
  const [h, m] = t.split(':').map(Number);
  const ap = h >= 12 ? 'PM' : 'AM';
  const h12 = h > 12 ? h - 12 : h || 12;
  return `${h12}:${String(m).padStart(2,'0')} ${ap}`;
}

function fmtDate(iso) {
  const d = new Date(iso + 'T12:00:00');
  return `${DAY_NAMES[d.getDay()]} ${d.getDate()} de ${MONTH_NAMES[d.getMonth()]}`;
}

function fmtPrice(n) {
  return '$' + parseInt(n).toLocaleString('es-CO');
}

// Todo lo que se arme con innerHTML pasa por aquí: los nombres de servicio
// y los datos que escribe el cliente no deben poder inyectar etiquetas.
function escHtml(v) {
  return String(v ?? '').replace(/[&<>"']/g, c => (
    { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
  ));
}

// ── Abono ──────────────────────────────────────────────────
// Misma regla que calcularAbonoReserva() en includes/h-pagos.php.
// Aquí es solo para mostrar: el monto que se cobra lo calcula el servidor.
function calcularAbono(total) {
  let abono = total * PAGOS.porcentaje / 100;
  if (PAGOS.redondearA > 0) abono = Math.ceil(abono / PAGOS.redondearA) * PAGOS.redondearA;
  if (PAGOS.minimo > 0 && abono < PAGOS.minimo) abono = PAGOS.minimo;
  if (PAGOS.maximo > 0 && abono > PAGOS.maximo) abono = PAGOS.maximo;
  if (total > 0 && abono > total) abono = total;
  return Math.round(abono);
}

function totalServicios() {
  return booking.services.reduce((suma, s) => suma + s.price, 0);
}

// ── Time slot list ─────────────────────────────────────────
// Filas de la grilla: de la primera a la última hora de trabajo que envía el servidor.
function timeSlots() {
  const g = disponibilidad?.grilla || { desde: '08:00', hasta: '19:00', paso: 60 };
  const slots = [];
  for (let m = toMin(g.desde); m < toMin(g.hasta); m += g.paso) {
    slots.push(fromMin(m));
  }
  return slots;
}

// ── Availability helpers ───────────────────────────────────

// Estado de un horario según el servidor: libre · ocupado · no_cabe · fuera · pasado.
function estadoHorario(date, time) {
  return disponibilidad?.dias?.[date]?.horas?.[time] || { estado: 'fuera', profesionales: [] };
}

function nombreDeProfesional(id) {
  return (disponibilidad?.profesionales || []).find(p => p.id === id)?.nombre || '';
}

// "con Laura Gómez" o, si eligió «cualquiera», "con quien esté disponible".
function textoProfesional() {
  if (disponibilidad?.modo !== 'agendas') return '';
  return booking.staffId ? `con ${nombreDeProfesional(booking.staffId)}` : 'con quien esté disponible';
}

function inSelectedBlock(time) {
  if (!booking.date || !booking.timeStart || !booking.timeEnd) return false;
  const t = toMin(time);
  return t >= toMin(booking.timeStart) && t < toMin(booking.timeEnd);
}

// ── Calendar render ────────────────────────────────────────
function renderCalendar() {
  const slots = timeSlots();
  // Mon(0) → Sun(6): 7 days
  const days  = Array.from({length: 7}, (_, i) => addDays(currentWeekStart, i));
  const today = toISO(new Date());

  // Week label
  const fl = days[0], ll = days[days.length - 1];
  const sameMonth = fl.getMonth() === ll.getMonth();
  document.getElementById('cal-week-label').textContent =
    sameMonth
      ? `${fl.getDate()} - ${ll.getDate()} de ${MONTH_NAMES[fl.getMonth()]} ${fl.getFullYear()}`
      : `${fl.getDate()} ${MONTH_SHORT[fl.getMonth()]} – ${ll.getDate()} ${MONTH_SHORT[ll.getMonth()]} ${ll.getFullYear()}`;

  // Prev button: disable if already at current week
  const thisMonday = toISO(getMonday(new Date()));
  document.getElementById('btn-prev-week').disabled = toISO(currentWeekStart) <= thisMonday;

  // Build table
  let html = '<div class="cal-scroll"><table class="cal-table"><thead><tr>';
  html += '<th class="th-time">Hora</th>';
  days.forEach(d => {
    const iso  = toISO(d);
    const isTd = iso === today;
    const label = DAY_NAMES[d.getDay()].toLowerCase() + ' ' + d.getDate();
    html += `<th class="th-day${isTd ? ' today' : ''}">
      <div class="th-day-label">${label}</div>
    </th>`;
  });
  html += '</tr></thead><tbody>';

  slots.forEach(time => {
    html += `<tr><td class="td-time">${fmtTime(time)}</td>`;

    days.forEach(d => {
      const iso = toISO(d);

      // Día en que nadie (o la profesional elegida) atiende
      if (!disponibilidad?.dias?.[iso]?.abierto) {
        html += `<td class="td-cell"><div class="cell-box closed">Cerrado</div></td>`;
        return;
      }

      const estado = estadoHorario(iso, time).estado;
      const inSel  = inSelectedBlock(time) && booking.date === iso;

      if (inSel) {
        const isFirst = toMin(time) === toMin(booking.timeStart);
        html += `<td class="td-cell">
          <div class="cell-box selected" data-date="${iso}" data-time="${time}">
            ${isFirst ? fmtTime(time) : ''}
          </div></td>`;

      } else if (estado === 'ocupado') {
        html += `<td class="td-cell"><div class="cell-box busy">Ocupado</div></td>`;

      } else {
        const dt = new Date(iso + 'T' + time + ':00');
        if (estado === 'pasado' || dt <= new Date()) {
          html += `<td class="td-cell"><div class="cell-box past"></div></td>`;
        } else if (estado === 'fuera') {
          // Hora en que nadie atiende (antes de abrir, almuerzo o después de cerrar).
          html += `<td class="td-cell"><div class="cell-box closed"></div></td>`;
        } else if (estado !== 'libre') {
          html += `<td class="td-cell"><div class="cell-box no-fit"></div></td>`;
        } else {
          html += `<td class="td-cell">
            <div class="cell-box available"
                 data-date="${iso}" data-time="${time}"
                 onclick="selectSlot('${iso}','${time}')"
                 onmouseenter="previewSlot('${iso}','${time}')"
                 onmouseleave="clearPreview()">
            </div></td>`;
        }
      }
    });
    html += '</tr>';
  });

  html += '</tbody></table></div>';
  document.getElementById('cal-container').innerHTML = html;
}

function selectSlot(date, time) {
  booking.date      = date;
  booking.timeStart = time;
  booking.timeEnd   = fromMin(toMin(time) + (booking.totalDuration || 60));
  renderCalendar();
  updateSlotBanner();
  updateNextBtn();
  updateSidebar();
}

function previewSlot(date, time) {
  if (estadoHorario(date, time).estado !== 'libre') return;
  const dur    = booking.totalDuration || 60;
  const tStart = toMin(time);
  document.querySelectorAll('.cell-box.available[data-date]').forEach(cell => {
    if (cell.dataset.date !== date) return;
    const ct = toMin(cell.dataset.time);
    if (ct >= tStart && ct < tStart + dur) cell.classList.add('hover-preview');
  });
}

function clearPreview() {
  document.querySelectorAll('.cell-box.hover-preview').forEach(c => c.classList.remove('hover-preview'));
}

function updateSlotBanner() {
  const banner = document.getElementById('slot-banner');
  const text   = document.getElementById('slot-banner-text');
  if (booking.date && booking.timeStart) {
    const quien = textoProfesional();
    text.textContent = `${fmtDate(booking.date)} · ${fmtTime(booking.timeStart)} – ${fmtTime(booking.timeEnd)}`
      + (quien ? ` · ${quien}` : '');
    banner.classList.add('visible');
  } else {
    banner.classList.remove('visible');
  }
}

// Pide la disponibilidad de la semana para los servicios y la profesional elegidos
// (en cache mientras no cambie nada, para no repetir la consulta al ir y volver).
async function loadAvailability() {
  const semana    = toISO(currentWeekStart);
  const servicios = booking.services.map(s => s.id).join(',');
  const otro      = esOtroServicio() ? 1 : 0;
  const clave     = `${semana}|${servicios}|${booking.staffId}|${otro}`;

  if (clave === cacheDisponibilidad && disponibilidad) {
    renderStaffPicker();
    renderCalendar();
    return;
  }

  document.getElementById('cal-container').innerHTML =
    '<div class="cal-loading"><div class="spinner"></div>Cargando disponibilidad…</div>';
  try {
    const res  = await fetch(`/Blue/api/availability.php?week_start=${semana}&services=${servicios}&staff_id=${booking.staffId}&otro=${otro}`);
    const data = await res.json();
    if (!res.ok || !data.dias) throw new Error(data.error || 'Respuesta inválida');

    disponibilidad = data;
    // Si la profesional elegida no realiza estos servicios, el servidor vuelve a «cualquiera».
    booking.staffId     = data.staff_id || 0;
    cacheDisponibilidad = `${semana}|${servicios}|${booking.staffId}|${otro}`;
    renderStaffPicker();
    renderCalendar();
    updateSidebar();
  } catch (e) {
    document.getElementById('cal-container').innerHTML =
      '<div class="cal-loading" style="color:#ef4444">Error al cargar disponibilidad. Recarga la página.</div>';
  }
}

// ── Elegir profesional ─────────────────────────────────────
// Solo con agendas por profesional: «Cualquiera disponible» + cada una que
// realiza los servicios elegidos. En modo general no se muestra.
const ICONO_CUALQUIERA = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/></svg>';

// `color`/`texto`: el color de la profesional y el de las iniciales encima (del servidor, validados como #rrggbb).
function opcionProfesional(id, nombre, avatar, color = '', texto = '') {
  const activa = booking.staffId === id;
  const estilo = /^#[0-9a-f]{6}$/i.test(color) && /^#[0-9a-f]{6}$/i.test(texto)
    ? ` style="background:${color};color:${texto}"` : '';
  return `<button type="button" class="staff-chip${activa ? ' active' : ''}" aria-pressed="${activa}" onclick="elegirProfesional(${id})">`
    + `<span class="staff-chip-avatar"${estilo}>${avatar}</span><span class="staff-chip-nombre">${escHtml(nombre)}</span></button>`;
}

function renderStaffPicker() {
  const cont = document.getElementById('staff-picker');
  if (!cont) return;

  if (disponibilidad?.modo !== 'agendas') {
    cont.hidden = true;
    return;
  }
  cont.hidden = false;

  const lista = disponibilidad.profesionales || [];
  if (!lista.length) {
    cont.innerHTML = '<p class="staff-picker-vacio">Por ahora nadie tiene agenda para este servicio. Escríbenos por WhatsApp y te ayudamos a agendar.</p>';
    return;
  }

  cont.innerHTML = '<div class="staff-picker-label">¿Con quién quieres tu cita?</div>'
    + '<div class="staff-picker-opciones">'
    + opcionProfesional(0, 'Cualquiera disponible', ICONO_CUALQUIERA)
    + lista.map(p => opcionProfesional(p.id, p.nombre, escHtml(p.iniciales), p.color, p.texto)).join('')
    + '</div>';
}

function elegirProfesional(id) {
  if (booking.staffId === id) return;
  booking.staffId = id;
  // Cada profesional tiene su propia agenda: el horario elegido deja de valer.
  booking.date = booking.timeStart = booking.timeEnd = null;
  updateSlotBanner();
  updateNextBtn();
  updateSidebar();
  loadAvailability();
}

// ── Step 1 helpers ─────────────────────────────────────────
function initServiceCards() {
  document.querySelectorAll('.service-option input[type="checkbox"]').forEach(chk => {
    chk.addEventListener('change', function () {
      toggleService(this.closest('.service-option'), this.checked);
    });
  });
}

function toggleService(card, checked) {
  const id         = parseInt(card.dataset.id);
  const duration   = parseInt(card.dataset.duration);
  const price      = parseFloat(card.dataset.price);
  const name       = card.dataset.name;
  const valoracion = card.dataset.valoracion === '1';

  if (checked) {
    if (!booking.services.find(s => s.id === id)) {
      booking.services.push({id, name, duration, price, valoracion});
    }
    card.classList.add('selected');
  } else {
    booking.services = booking.services.filter(s => s.id !== id);
    card.classList.remove('selected');
  }
  aplicarReglaValoracion(card, checked);

  booking.totalDuration = booking.services.reduce((s, x) => s + x.duration, 0);
  updateSelectionBar();
  updateNextBtn();
  updateSidebar();

  // Reset slot selection when services change (duration may have changed)
  booking.date = booking.timeStart = booking.timeEnd = null;
  updateSlotBanner();
}

// ── Cita de valoración ─────────────────────────────────────
// La valoración no tiene costo y se agenda sola: primero se valora al cliente
// y después pide otra cita para su procedimiento. El servidor valida lo mismo.

function esSoloValoracion() {
  return booking.services.length === 1 && booking.services[0].valoracion === true;
}

// «Otro servicio» con texto escrito: sin precio, lo cotiza el equipo.
function esOtroServicio() {
  return booking.otroActivo && booking.otroTexto !== '';
}

// Con la pasarela activa se paga el abono, salvo en la valoración (no se cobra)
// y en «Otro servicio» (lo cotiza el equipo antes de cobrar).
function requierePago() {
  return PAGOS.activo && !esSoloValoracion() && !esOtroServicio() && !esVip();
}

// Escribió su documento de VIP: no paga abono y la cita entra confirmada.
// El servidor verifica que sea de un cliente VIP con ese teléfono.
function esVip() {
  return booking.documentoVip !== '';
}

const DOCUMENTO_MIN = 5, DOCUMENTO_MAX = 15;

// «1.023.456-78» → «102345678» (igual que normalizarDocumento() en PHP).
function normalizarDocumentoVip(texto) {
  return String(texto || '').toUpperCase().replace(/[^A-Z0-9]/g, '');
}

// Texto del botón del paso 3 y nombre del paso 4 según haya o no algo que pagar.
function actualizarTextosDePago() {
  const etiqueta = document.querySelector('#ps-4 .progress-label');
  if (etiqueta && PAGOS.activo) etiqueta.textContent = requierePago() ? 'Pago' : 'Confirmación';
  if (booking.step === 3) {
    document.getElementById('btn-next-label').textContent = esVip()
      ? 'Confirmar reserva VIP'
      : (requierePago() ? 'Continuar al pago' : 'Confirmar reserva');
  }
}

// Nombres para los resúmenes: los del catálogo, o el texto del cliente.
function nombresServicios() {
  return esOtroServicio()
    ? ['Otro servicio: ' + booking.otroTexto]
    : booking.services.map(s => s.name);
}

// Marca/desmarca «Otro servicio»: sustituye a los del catálogo (y viceversa).
function toggleOtroServicio(activo) {
  booking.otroActivo = activo;
  if (activo) {
    booking.services = [];
    document.querySelectorAll('.service-option.selected').forEach(op => op.classList.remove('selected'));
  }
  booking.totalDuration = activo ? OTRO.minutos : 0;
  // La duración cambió: el horario elegido ya no vale.
  booking.date = booking.timeStart = booking.timeEnd = null;

  document.getElementById('otro-servicio').classList.toggle('selected', activo);
  document.getElementById('otro-detalle').hidden = !activo;
  if (activo) document.getElementById('otro-texto').focus();

  aplicarReglaValoracion(null, false);
  refrescarSeleccion();
}

// Lo que escribe el cliente en el campo de «Otro servicio».
function actualizarTextoOtro(campo) {
  booking.otroTexto = campo.value.replace(/\s+/g, ' ').trim();
  document.getElementById('otro-contador').textContent = `${campo.value.length}/${campo.maxLength}`;
  aplicarReglaValoracion(null, false); // ajusta el rótulo del último paso
  refrescarSeleccion();
}

// Lo que cambia en pantalla cuando cambia la selección del paso 1.
function refrescarSeleccion() {
  updateSelectionBar();
  updateNextBtn();
  updateSidebar();
  updateSlotBanner();
}

// Precio para mostrar: la valoración (y cualquier total de $0) dice "Sin costo".
function fmtPrecioOGratis(n) {
  return n > 0 ? fmtPrice(n) : 'Sin costo';
}

// Al elegir la valoración se quitan los demás servicios y quedan bloqueados
// hasta que el cliente la desmarque.
function aplicarReglaValoracion(card, checked) {
  if (checked && card?.dataset.valoracion === '1') {
    const id = parseInt(card.dataset.id);
    booking.services = booking.services.filter(s => s.id === id);
  }

  const bloquear  = esSoloValoracion();
  const elegidaId = bloquear ? booking.services[0].id : null;
  document.querySelectorAll('.service-option').forEach(op => {
    // «Otro servicio» también va solo: mientras esté marcado, todo el catálogo queda bloqueado.
    const bloqueada = booking.otroActivo || (bloquear && parseInt(op.dataset.id) !== elegidaId);
    const input     = op.querySelector('input[type="checkbox"]');
    if (bloqueada) {
      input.checked = false;
      op.classList.remove('selected');
    }
    input.disabled = bloqueada;
    op.classList.toggle('is-locked', bloqueada);
  });

  // Y a la inversa: con una valoración elegida no se puede marcar «Otro servicio».
  const otro = document.getElementById('otro-servicio');
  if (otro) {
    otro.classList.toggle('is-locked', bloquear);
    document.getElementById('otro-chk').disabled = bloquear;
  }

  const aviso = document.getElementById('valoracion-aviso');
  if (aviso) aviso.hidden = !bloquear;

  // El último paso se llama "Pago" solo si de verdad hay algo que pagar.
  actualizarTextosDePago();
}

function updateSelectionBar() {
  const bar   = document.getElementById('sel-bar');
  const label = document.getElementById('sel-bar-label');
  const dur   = document.getElementById('sel-bar-dur');
  const val   = document.getElementById('sel-bar-value');
  const cnt   = booking.services.length;

  if (esOtroServicio()) {
    bar.classList.add('has-items');
    label.textContent = 'Otro servicio';
    dur.textContent   = `${booking.totalDuration} min`;
    val.textContent   = 'Por cotizar';
    return;
  }

  if (cnt === 0) {
    bar.classList.remove('has-items');
    label.textContent = 'Selecciona al menos un servicio para continuar';
    dur.textContent   = '';
    val.textContent   = '';
  } else {
    bar.classList.add('has-items');
    const total = booking.services.reduce((s, x) => s + x.price, 0);
    label.textContent = `${cnt} servicio${cnt > 1 ? 's' : ''} seleccionado${cnt > 1 ? 's' : ''}`;
    dur.textContent   = `${booking.totalDuration} min`;
    val.textContent   = fmtPrecioOGratis(total);
  }
}

// ── Validación inline ─────────────────────────────────────
function showFieldError(inputId, msg) {
  const input = document.getElementById(inputId);
  if (!input) return;
  input.classList.add('error');
  let err = input.parentNode.querySelector('.field-error-msg');
  if (!err) {
    err = document.createElement('span');
    err.className = 'field-error-msg';
    input.parentNode.appendChild(err);
  }
  err.textContent = msg;
  err.style.display = 'block';
}

function clearFieldError(inputId) {
  const input = document.getElementById(inputId);
  if (!input) return;
  input.classList.remove('error');
  const err = input.parentNode.querySelector('.field-error-msg');
  if (err) err.style.display = 'none';
}

// ── Step 3 helpers ─────────────────────────────────────────
function buildBookingSummaryBar() {
  const bsb = document.getElementById('bsb');
  const svcNames = nombresServicios().map(escHtml).join(', ');
  const filaProfesional = disponibilidad?.modo === 'agendas'
    ? '<div class="bsb-item"><span class="bsb-label">Profesional</span><span class="bsb-value">'
      + escHtml(booking.staffId ? nombreDeProfesional(booking.staffId) : 'Cualquiera disponible') + '</span></div>'
    : '';
  bsb.innerHTML = `
    <div class="bsb-item">
      <span class="bsb-label">Servicio${booking.services.length > 1 ? 's' : ''}</span>
      <span class="bsb-value">${svcNames}</span>
    </div>
    <div class="bsb-item">
      <span class="bsb-label">Fecha</span>
      <span class="bsb-value">${fmtDate(booking.date)}</span>
    </div>
    <div class="bsb-item">
      <span class="bsb-label">Hora</span>
      <span class="bsb-value">${fmtTime(booking.timeStart)} – ${fmtTime(booking.timeEnd)}</span>
    </div>
    <div class="bsb-item">
      <span class="bsb-label">Duración</span>
      <span class="bsb-value">${booking.totalDuration} min</span>
    </div>
    ${filaProfesional}`;
}

function validateStep3() {
  const name  = document.getElementById('f-name').value.trim();
  const phone = document.getElementById('f-phone').value.trim();
  let ok = true;

  if (!name) {
    showFieldError('f-name', 'El nombre completo es obligatorio');
    ok = false;
  } else {
    clearFieldError('f-name');
  }

  if (!phone) {
    showFieldError('f-phone', 'El teléfono es obligatorio');
    ok = false;
  } else if (!/^[+\d][\d\s\-\(\)]{5,}$/.test(phone)) {
    showFieldError('f-phone', 'Formato inválido — incluye código de país (ej: +57 300…)');
    ok = false;
  } else {
    clearFieldError('f-phone');
  }

  const documentoVip = normalizarDocumentoVip(document.getElementById('f-vip')?.value);
  if (documentoVip && (documentoVip.length < DOCUMENTO_MIN || documentoVip.length > DOCUMENTO_MAX)) {
    showFieldError('f-vip', `Revisa tu documento: entre ${DOCUMENTO_MIN} y ${DOCUMENTO_MAX} números o letras`);
    ok = false;
  } else {
    clearFieldError('f-vip');
  }

  return ok;
}

// Pasa el formulario del paso 3 al estado de la reserva.
function guardarDatosContacto() {
  booking.name     = document.getElementById('f-name').value.trim();
  booking.phone    = document.getElementById('f-phone').value.trim();
  booking.email    = document.getElementById('f-email').value.trim();
  booking.note     = document.getElementById('f-note').value.trim();
  // Sin correo escrito el checkbox queda oculto (o no existe si la pasarela
  // de correo no está activa): en ambos casos no hay a dónde avisar.
  const chkCorreo = document.getElementById('f-email-reminder');
  booking.emailReminder = !!(booking.email && chkCorreo && chkCorreo.checked);
  booking.documentoVip = normalizarDocumentoVip(document.getElementById('f-vip')?.value);
}

// Cuerpo que esperan api/book.php y api/pago_iniciar.php.
function datosReserva() {
  return {
    services:       booking.services.map(s => s.id),
    otro_servicio:  esOtroServicio() ? booking.otroTexto : '',
    staff_id:       booking.staffId,
    date:           booking.date,
    time_start:     booking.timeStart,
    time_end:       booking.timeEnd,
    name:           booking.name,
    phone:          booking.phone,
    email:          booking.email,
    note:           booking.note,
    email_reminder: booking.emailReminder,
    documento_vip:  booking.documentoVip,
  };
}

// Muestra u oculta el checkbox de avisos por correo según si hay un correo escrito.
function actualizarToggleCorreo() {
  const etiqueta = document.getElementById('email-reminder-label');
  if (!etiqueta) return; // la pasarela de correo no está activa: ni siquiera se imprimió
  const hayCorreo = document.getElementById('f-email').value.trim() !== '';
  etiqueta.style.display = hayCorreo ? '' : 'none';
}

function tokenCsrf() {
  return document.querySelector('meta[name="csrf-token"]')?.content ?? '';
}

// ══════════════════════════════════════════════════════════
//   PASO 4 · CON PASARELA — abono en línea (Wompi)
// ══════════════════════════════════════════════════════════

// Arma el resumen del abono y deja listo el botón de pago.
function mostrarPanelPago() {
  const panel = document.getElementById('s4-pago');
  if (!panel) return;

  document.getElementById('s4-sending').style.display = 'none';
  document.getElementById('s4-success').style.display = 'none';
  document.getElementById('s4-error').style.display   = 'none';
  panel.style.display = 'block';

  const total = totalServicios();
  const abono = calcularAbono(total);
  const saldo = Math.max(0, total - abono);

  document.getElementById('pago-resumen').innerHTML = `
    <div class="pr-cita">
      <div class="pr-cita-titulo">${booking.services.length > 1 ? 'Tus servicios' : 'Tu servicio'}</div>
      ${booking.services.map(s => `
        <div class="pr-linea">
          <span class="pr-linea-nombre">${escHtml(s.name)}<em>${s.duration} min</em></span>
          <span class="pr-linea-precio">${fmtPrice(s.price)}</span>
        </div>`).join('')}
      <div class="pr-slot">
        <span class="pr-slot-icon">${ICO_CALENDARIO}</span>
        <div>
          <strong>${escHtml(fmtDate(booking.date))}</strong>
          <span>${fmtTime(booking.timeStart)} – ${fmtTime(booking.timeEnd)}${textoProfesional() ? ' · ' + escHtml(textoProfesional()) : ''}</span>
        </div>
      </div>
    </div>
    <div class="pr-montos">
      <div class="pr-monto">
        <span>Total de los servicios</span><span>${fmtPrice(total)}</span>
      </div>
      <div class="pr-monto pr-monto--abono">
        <span>Abono para reservar <em>${PAGOS.porcentaje}%</em></span><span>${fmtPrice(abono)}</span>
      </div>
      <div class="pr-monto pr-monto--saldo">
        <span>Saldo el día de la cita</span><span>${fmtPrice(saldo)}</span>
      </div>
    </div>`;

  document.getElementById('btn-pagar-label').textContent = `Pagar ${fmtPrice(abono)} con Wompi`;
  // En modo demostración el botón queda visible pero inactivo: no hay cuenta con qué cobrar.
  document.getElementById('btn-pagar').disabled = PAGOS.demo === true;
}

// Aparta el horario en el servidor y manda al checkout de Wompi.
async function iniciarPago() {
  const btn   = document.getElementById('btn-pagar');
  const label = document.getElementById('btn-pagar-label');
  btn.disabled      = true;
  label.textContent = 'Abriendo la pasarela…';

  guardarDatosContacto();

  try {
    const res = await fetch('/Blue/api/pago_iniciar.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': tokenCsrf() },
      body:    JSON.stringify(datosReserva()),
    });
    const data = await res.json();

    if (data.success && data.checkout_url) {
      // El cupo ya quedó apartado: la disponibilidad en cache queda vieja.
      cacheDisponibilidad = '';
      window.location.href = data.checkout_url;
      return;
    }
    mostrarErrorPago(data.error || 'No pudimos abrir la pasarela de pago.');

  } catch (e) {
    mostrarErrorPago('Error de conexión. Por favor intenta de nuevo.');
  }
}

function mostrarErrorPago(mensaje) {
  const panel = document.getElementById('s4-pago');
  if (panel) panel.style.display = 'none';
  document.getElementById('step-actions').style.display = 'none';
  document.getElementById('s4-error-msg').textContent   = mensaje;
  document.getElementById('s4-error').style.display     = 'block';

  const btn = document.getElementById('btn-pagar');
  if (btn) {
    btn.disabled = false;
    document.getElementById('btn-pagar-label').textContent = 'Pagar abono';
  }
}

// ══════════════════════════════════════════════════════════
//   PASO 4 · SIN PASARELA — solicitud que confirma el equipo
// ══════════════════════════════════════════════════════════
async function submitBooking() {
  guardarDatosContacto();

  // Show sending state
  const panelPago = document.getElementById('s4-pago');
  if (panelPago) panelPago.style.display = 'none';
  document.getElementById('s4-sending').style.display = 'block';
  document.getElementById('s4-success').style.display = 'none';
  document.getElementById('s4-error').style.display   = 'none';
  document.getElementById('step-actions').style.display = 'none';

  try {
    const res  = await fetch('/Blue/api/book.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': tokenCsrf() },
      body:    JSON.stringify(datosReserva()),
    });
    const data = await res.json();

    document.getElementById('s4-sending').style.display = 'none';

    if (data.success) {
      cacheDisponibilidad = ''; // el horario ya quedó tomado
      buildConfirmDetails(data.staff_nombre || '', data.vip === true);
      mostrarResultadoVip(data.vip === true);

      // Enlace privado con el que el cliente consulta su cita cuando quiera.
      const enlace = document.getElementById('s4-status-link');
      if (enlace && data.status_url) {
        enlace.href = data.status_url;
        enlace.style.display = '';
      }
      document.getElementById('s4-success').style.display = 'block';
    } else {
      document.getElementById('s4-error-msg').textContent = data.error || 'Error al procesar tu solicitud.';
      document.getElementById('s4-error').style.display   = 'block';
      document.getElementById('step-actions').style.display = 'flex';
    }
  } catch (e) {
    document.getElementById('s4-sending').style.display   = 'none';
    document.getElementById('s4-error-msg').textContent   = 'Error de conexión. Por favor intenta de nuevo.';
    document.getElementById('s4-error').style.display     = 'block';
    document.getElementById('step-actions').style.display = 'flex';
  }
}

// VIP: la cita ya quedó confirmada; si no, es una solicitud que confirma el equipo.
function mostrarResultadoVip(esCitaVip) {
  document.getElementById('s4-success-title').textContent = esCitaVip ? '¡Cita confirmada!' : '¡Solicitud enviada!';
  document.getElementById('s4-success-sub').textContent   = esCitaVip
    ? 'Tu cita VIP quedó confirmada. A continuación el resumen:'
    : 'Hemos recibido tu solicitud de cita. A continuación el resumen:';
  document.getElementById('s4-aviso-vip').hidden       = !esCitaVip;
  document.getElementById('s4-aviso-pendiente').hidden = esCitaVip;
}

// staffNombre: quién atiende, según el servidor (vacío en modo general).
// esCitaVip: la cita ya quedó confirmada (cliente VIP, sin abono).
function buildConfirmDetails(staffNombre = '', esCitaVip = false) {
  const d = document.getElementById('s4-details');
  const svcNames = nombresServicios().map(escHtml).join(', ');
  const filaProfesional = staffNombre
    ? '<div class="cd-item"><span class="cd-label">Te atiende</span><span class="cd-value">' + escHtml(staffNombre) + '</span></div>'
    : '';
  d.innerHTML = `
    <div class="cd-item">
      <span class="cd-label">Nombre</span>
      <span class="cd-value">${escHtml(booking.name)}</span>
    </div>
    <div class="cd-item">
      <span class="cd-label">WhatsApp</span>
      <span class="cd-value">${escHtml(booking.phone)}</span>
    </div>
    <div class="cd-item">
      <span class="cd-label">Servicio${booking.services.length > 1 ? 's' : ''}</span>
      <span class="cd-value">${svcNames}</span>
    </div>
    ${filaProfesional}
    <div class="cd-item">
      <span class="cd-label">Fecha</span>
      <span class="cd-value">${fmtDate(booking.date)}</span>
    </div>
    <div class="cd-item">
      <span class="cd-label">Hora</span>
      <span class="cd-value">${fmtTime(booking.timeStart)} – ${fmtTime(booking.timeEnd)}</span>
    </div>
    <div class="cd-item">
      <span class="cd-label">Estado</span>
      ${esCitaVip
        ? '<span class="cd-value" style="color:#059669;display:inline-flex;align-items:center;gap:6px">' + ICO_CHECK_CHICO + ' Confirmada</span>'
        : '<span class="cd-value" style="color:#d97706;display:inline-flex;align-items:center;gap:6px">' + ICO_RELOJ_CHICO + ' Pendiente de confirmación</span>'}
    </div>`;
}

// ── Sidebar ────────────────────────────────────────────────
function updateSidebar() {
  const body = document.getElementById('sidebar-body');
  if (!body) return;

  if (booking.services.length === 0 && !esOtroServicio()) {
    body.innerHTML = `
      <div class="sidebar-empty">
        <div class="sidebar-empty-icon">✦</div>
        <p>Selecciona un servicio para ver el resumen aquí</p>
      </div>`;
    return;
  }

  const total = booking.services.reduce((s, x) => s + x.price, 0);

  let html = '<div>';
  if (esOtroServicio()) {
    html += `
      <div class="sidebar-service-item">
        <div>
          <div class="ssi-name">Otro servicio</div>
          <div class="ssi-meta">${escHtml(booking.otroTexto)}</div>
        </div>
        <div class="ssi-price">Por cotizar</div>
      </div>`;
  }
  booking.services.forEach(s => {
    html += `
      <div class="sidebar-service-item">
        <div>
          <div class="ssi-name">${escHtml(s.name)}</div>
          <div class="ssi-meta">${s.duration} min</div>
        </div>
        <div class="ssi-price">${fmtPrecioOGratis(s.price)}</div>
      </div>`;
  });
  html += '</div>';

  if (booking.date && booking.timeStart) {
    html += `
      <div class="sidebar-slot">
        <span class="ss-icon">${ICO_CALENDARIO}</span>
        <div>
          <div class="ss-date">${fmtDate(booking.date)}</div>
          <div class="ss-time">${fmtTime(booking.timeStart)} – ${fmtTime(booking.timeEnd)}</div>
        </div>
      </div>`;
  }

  if (disponibilidad?.modo === 'agendas') {
    html += '<div class="sidebar-service-item"><div><div class="ssi-name">Profesional</div>'
      + '<div class="ssi-meta">' + escHtml(booking.staffId ? nombreDeProfesional(booking.staffId) : 'Cualquiera disponible')
      + '</div></div></div>';
  }

  html += `
    <div class="sidebar-total">
      <span>Total estimado</span>
      <span class="st-price">${esOtroServicio() ? 'Por cotizar' : fmtPrecioOGratis(total)}</span>
    </div>`;

  // Con pasarela activa se muestra qué se paga ahora y qué queda pendiente.
  if (requierePago() && total > 0) {
    const abono = calcularAbono(total);
    html += `
      <div class="sidebar-abono">
        <div class="sab-fila sab-fila--destacada">
          <span>Abono para reservar</span>
          <span>${fmtPrice(abono)}</span>
        </div>
        <div class="sab-fila">
          <span>Saldo el día de la cita</span>
          <span>${fmtPrice(Math.max(0, total - abono))}</span>
        </div>
      </div>`;
  }

  body.innerHTML = html;
}

// ── Step navigation ────────────────────────────────────────
function goToStep(n) {
  // Hide current
  document.querySelector('.step-panel.active')?.classList.remove('active');
  document.getElementById(`step-${n}`).classList.add('active');

  // Update progress
  for (let i = 1; i <= 4; i++) {
    const ps = document.getElementById(`ps-${i}`);
    ps.classList.toggle('active',    i === n);
    ps.classList.toggle('done',      i < n);
    if (i < 4) {
      document.getElementById(`pl-${i}`).classList.toggle('done', i < n);
    }
  }

  booking.step = n;

  // Back button — en el paso de pago todavía se puede volver a corregir datos.
  const btnBack = document.getElementById('btn-back');
  btnBack.style.visibility = n > 1 && (n < 4 || requierePago()) ? 'visible' : 'hidden';

  // Next button
  const btnNext  = document.getElementById('btn-next');
  const btnLabel = document.getElementById('btn-next-label');
  const acciones = document.getElementById('step-actions');

  if (n === 4) {
    if (requierePago()) {
      // El botón de pagar vive dentro del panel; aquí solo queda "Atrás".
      btnNext.style.display  = 'none';
      acciones.style.display = 'flex';
      mostrarPanelPago();
    } else {
      acciones.style.display = 'none';
    }
    window.scrollTo({top: 0, behavior: 'smooth'});
    return;
  }

  btnNext.style.display = '';
  btnLabel.textContent  = 'Continuar';
  actualizarTextosDePago(); // en el paso 3: «Continuar al pago», «Confirmar reserva» o la VIP
  acciones.style.display = 'flex';
  updateNextBtn();

  // Step-specific side effects
  if (n === 2) {
    loadAvailability();
  } else if (n === 3) {
    buildBookingSummaryBar();
    actualizarToggleCorreo(); // por si el navegador autocompletó el correo sin disparar 'input'
  }

  window.scrollTo({top: 0, behavior: 'smooth'});
}

function updateNextBtn() {
  const btn = document.getElementById('btn-next');
  const n   = booking.step;
  let ok = false;
  if (n === 1) ok = booking.services.length > 0 || esOtroServicio();
  if (n === 2) ok = !!(booking.date && booking.timeStart);
  if (n === 3) ok = true; // validated on click
  btn.disabled = !ok;
}

// ── Week navigation ────────────────────────────────────────
document.getElementById('btn-prev-week').addEventListener('click', () => {
  const prev = addDays(currentWeekStart, -7);
  if (toISO(prev) >= toISO(getMonday(new Date()))) {
    currentWeekStart = prev;
    booking.date = booking.timeStart = booking.timeEnd = null;
    updateSlotBanner();
    loadAvailability();
  }
});

document.getElementById('btn-next-week').addEventListener('click', () => {
  currentWeekStart = addDays(currentWeekStart, 7);
  booking.date = booking.timeStart = booking.timeEnd = null;
  updateSlotBanner();
  loadAvailability();
});

// ── Main button handlers ───────────────────────────────────
document.getElementById('btn-next').addEventListener('click', () => {
  const n = booking.step;
  if (n === 3) {
    if (!validateStep3()) return;
    guardarDatosContacto();
    goToStep(4);
    if (!requierePago()) submitBooking();
  } else if (n < 4) {
    goToStep(n + 1);
  }
});

document.getElementById('btn-back').addEventListener('click', () => {
  if (booking.step > 1) goToStep(booking.step - 1);
});

// ── Listeners para validación en vivo (paso 3) ────────────
document.getElementById('f-name')?.addEventListener('blur', function () {
  if (!this.value.trim()) showFieldError('f-name', 'El nombre completo es obligatorio');
  else clearFieldError('f-name');
  updateNextBtn();
});

document.getElementById('f-phone')?.addEventListener('blur', function () {
  const v = this.value.trim();
  if (!v) {
    showFieldError('f-phone', 'El teléfono es obligatorio');
  } else if (!/^[+\d][\d\s\-\(\)]{5,}$/.test(v)) {
    showFieldError('f-phone', 'Formato inválido — incluye código de país (ej: +57 300…)');
  } else {
    clearFieldError('f-phone');
  }
  updateNextBtn();
});

['f-name', 'f-phone'].forEach(id => {
  document.getElementById(id)?.addEventListener('input', function () {
    if (this.value.trim()) clearFieldError(id);
    updateNextBtn();
  });
});

// Aparece/desaparece junto con lo que escriba en el correo (incluye el
// autocompletado del navegador, que dispara 'input' igual que si tecleara).
document.getElementById('f-email')?.addEventListener('input', actualizarToggleCorreo);

// Documento VIP: se despliega a pedido y cambia el botón a «Confirmar reserva VIP».
document.getElementById('vip-abrir')?.addEventListener('click', function () {
  const campo   = document.getElementById('vip-campo');
  const abierto = campo.hidden;
  campo.hidden = !abierto;
  this.setAttribute('aria-expanded', String(abierto));
  if (abierto) {
    document.getElementById('f-vip').focus();
  } else {
    document.getElementById('f-vip').value = '';
    booking.documentoVip = '';
    clearFieldError('f-vip');
    actualizarTextosDePago();
  }
});

document.getElementById('f-vip')?.addEventListener('input', function () {
  booking.documentoVip = normalizarDocumentoVip(this.value);
  clearFieldError('f-vip');
  actualizarTextosDePago();
});

// ── Category filter tabs ───────────────────────────────────
function initServiceFilters() {
  document.querySelectorAll('.sf-tab').forEach(tab => {
    tab.addEventListener('click', function () {
      document.querySelectorAll('.sf-tab').forEach(t => t.classList.remove('active'));
      this.classList.add('active');
      const cat = this.dataset.cat;
      document.querySelectorAll('.category-group').forEach(group => {
        group.classList.toggle('hidden', cat !== 'all' && group.dataset.catGroup !== cat);
      });
    });
  });
}

// ── Init ──────────────────────────────────────────────────
document.getElementById('btn-pagar')?.addEventListener('click', iniciarPago);

// Solo existe cuando el abono está configurado como opcional.
document.getElementById('btn-sin-pago')?.addEventListener('click', submitBooking);

// «Otro servicio»: el checkbox lo activa y el campo de texto describe lo que necesita.
document.getElementById('otro-chk')?.addEventListener('change', function () {
  toggleOtroServicio(this.checked);
});
document.getElementById('otro-texto')?.addEventListener('input', function () {
  actualizarTextoOtro(this);
});

initServiceCards();
initServiceFilters();
updateNextBtn();
