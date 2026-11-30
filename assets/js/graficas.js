/* ============================================================
   graficas.js — Gráficas de lienzo del panel (Chart.js por CDN).
   Un solo estilo para tablero y finanzas: barras delgadas con punta
   redondeada, rejilla discreta, cifras en pesos y detalle al pasar.
   Los colores salen de las variables de m-panel.css.
   ============================================================ */
(function () {
  'use strict';
  if (typeof Chart === 'undefined') return;

  const css    = nombre => getComputedStyle(document.documentElement).getPropertyValue(nombre).trim();
  const pesos  = n => (n < 0 ? '−$' : '$') + Math.abs(n).toLocaleString('es-CO', { maximumFractionDigits: 0 });
  // 2.305.000 → "$2,3 M" · 81.000 → "$81 mil" (para el eje)
  const cortos = n => {
    const a = Math.abs(n), s = n < 0 ? '−$' : '$';
    if (a >= 1e6) return s + (a / 1e6).toLocaleString('es-CO', { maximumFractionDigits: 1 }) + ' M';
    if (a >= 1e3) return s + Math.round(a / 1e3) + ' mil';
    return s + a;
  };

  Chart.defaults.font.family = "'DM Sans', system-ui, sans-serif";
  Chart.defaults.font.size   = 12;
  Chart.defaults.color       = css('--texto-2') || '#5f6b76';
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) Chart.defaults.animation = false;
  else Chart.defaults.animation.duration = 250;

  const comun = () => ({
    responsive: true,
    maintainAspectRatio: false,
    interaction: { mode: 'index', intersect: false },   // todo el ancho de la columna responde
    plugins: {
      legend: { display: false },                        // la leyenda va en el HTML
      tooltip: {
        backgroundColor: '#0d1117', padding: 12, cornerRadius: 8, boxPadding: 6,
        titleFont: { weight: '700' }, usePointStyle: true,
      },
    },
    scales: {
      x: { grid: { display: false }, border: { color: '#d9dee3' }, ticks: { maxRotation: 0, autoSkipPadding: 6 } },
      y: { beginAtZero: true, border: { display: false }, grid: { color: '#eef1f3' } },
    },
  });
  const barra = { borderRadius: { topLeft: 4, topRight: 4 }, borderSkipped: 'bottom', maxBarThickness: 26, categoryPercentage: .72, barPercentage: .88 };

  /** Citas por día: pasadas en tono suave, hoy resaltado, próximas en turquesa. */
  function agenda(id, datos) {
    const lienzo = document.getElementById(id);
    if (!lienzo) return;
    const colores = datos.valores.map((_, i) => i < datos.hoy ? css('--viz-1-suave') : i === datos.hoy ? css('--viz-hoy') : css('--viz-1'));
    const opciones = comun();
    opciones.scales.y.ticks = { precision: 0 };
    opciones.scales.x.ticks.color = ctx => ctx.index === datos.hoy ? css('--viz-hoy') : css('--texto-2');
    opciones.scales.x.ticks.font = ctx => ({ weight: ctx.index === datos.hoy ? '700' : '400' });
    opciones.plugins.tooltip.callbacks = {
      title: items => {
        const i = items[0].dataIndex;
        return (i === datos.hoy ? 'Hoy, ' : '') + datos.etiquetas[i].join(' ');
      },
      label: c => ' ' + c.parsed.y + (c.parsed.y === 1 ? ' cita' : ' citas'),
    };
    new Chart(lienzo, { type: 'bar', data: { labels: datos.etiquetas, datasets: [{ data: datos.valores, backgroundColor: colores, ...barra }] }, options: opciones });
  }

  /** Ingresos y egresos por mes, lado a lado y en el mismo eje. */
  function finanzas(id, datos) {
    const lienzo = document.getElementById(id);
    if (!lienzo) return;
    const opciones = comun();
    opciones.scales.y.ticks = { callback: v => cortos(v), maxTicksLimit: 6 };
    opciones.plugins.tooltip.callbacks = {
      label: c => ' ' + c.dataset.label + ': ' + pesos(c.parsed.y),
      footer: items => 'Balance: ' + pesos(datos.ingresos[items[0].dataIndex] - datos.egresos[items[0].dataIndex]),
    };
    new Chart(lienzo, {
      type: 'bar',
      data: {
        labels: datos.etiquetas,
        datasets: [
          { label: 'Ingresos', data: datos.ingresos, backgroundColor: css('--viz-1'), ...barra },
          { label: 'Egresos',  data: datos.egresos,  backgroundColor: css('--viz-2'), ...barra },
        ],
      },
      options: opciones,
    });
  }

  window.BlueGraficas = { agenda, finanzas };
})();
