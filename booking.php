<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/h-negocio.php';
require_once __DIR__ . '/includes/h-pagos.php';
require_once __DIR__ . '/includes/h-correo.php';
require_once __DIR__ . '/includes/h-iconos.php';
require_once __DIR__ . '/includes/h-compartir.php'; // vista previa al compartir el enlace de reservas

// Cabeceras de seguridad
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

// Cargar servicios agrupados por categoría
try {
    $db = getDB();
    $rows = $db->query(
        'SELECT s.id, s.name, s.description, s.duration_min, s.price, s.image, s.featured, s.is_assessment,
                c.id AS cat_id, c.name AS cat_name, c.icon AS cat_icon
         FROM services s
         JOIN categories c ON s.category_id = c.id
         WHERE s.active = 1 AND c.active = 1
         ORDER BY c.id, s.featured DESC, s.id'
    )->fetchAll();

    $categories = [];
    foreach ($rows as $r) {
        $categories[$r['cat_id']] ??= ['name' => $r['cat_name'], 'icon' => $r['cat_icon'], 'services' => []];
        $categories[$r['cat_id']]['services'][] = $r;
    }
} catch (Exception $e) {
    $categories = [];
}

$catIcons = [
  'body'    => iconoSvg('corazon', 15),
  'face'    => iconoSvg('brillo', 15),
  'laser'   => iconoSvg('rayo', 15),
  'spa'     => iconoSvg('hoja', 15),
  'therapy' => iconoSvg('pulso', 15),
];

// ── Pago del abono ────────────────────────────────────────
// Si la pasarela no tiene llaves configuradas, el wizard sigue
// funcionando como siempre: envía la solicitud y el equipo confirma.
$pagoActivo = pagosEnLineaActivos();
$cfgAbono   = configPagos()['abono'] ?? [];
$pagoJs     = [
    'activo'      => $pagoActivo,
    'obligatorio' => abonoEsObligatorio(),
    'porcentaje'  => (float)($cfgAbono['porcentaje']  ?? 30),
    'minimo'      => (float)($cfgAbono['minimo']      ?? 0),
    'maximo'      => (float)($cfgAbono['maximo']      ?? 0),
    'redondearA'  => (float)($cfgAbono['redondear_a'] ?? 0),
    'minutos'     => (int)(configPagos()['minutos_reserva'] ?? 20),
    'demo'        => $pagoActivo && pagosEnModoDemo(),
];

// ── Aviso por correo ───────────────────────────────────────
// El checkbox solo se muestra si de verdad hay cómo enviar el correo
// (SMTP real o mail() de PHP). En modo de prueba (sin cuenta configurada
// todavía) se oculta, igual que el pago cuando no hay llaves de Wompi.
$correoActivo = correoActivo();
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Reservar cita — <?= e(datoNegocio('nombre')) ?></title>
  <?php $descripcionReserva = 'Elige tu servicio, el día y la hora, y agenda tu cita en línea en pocos minutos.'; ?>
  <meta name="description" content="<?= e($descripcionReserva) ?>">
  <?= etiquetasCompartir('Reserva tu cita — ' . datoNegocio('nombre'), $descripcionReserva, '/booking.php') ?>
  <?= enlaceIconoNegocio() ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,700;1,400&family=DM+Sans:wght@300;400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="/Blue/assets/css/booking.css?v=<?= @filemtime(__DIR__ . '/assets/css/booking.css') ?>">
  <meta name="csrf-token" content="<?= e(csrfToken()) ?>">
</head>
<body class="booking-page">

<!-- ── Navbar ── -->
<nav style="position:fixed;top:0;left:0;right:0;z-index:100;background:rgba(255,255,255,.95);backdrop-filter:blur(12px);border-bottom:1px solid rgba(0,0,0,.06);display:flex;align-items:center;justify-content:space-between;padding:0 32px;height:68px;font-family:'DM Sans',sans-serif">
  <a href="/Blue/" style="display:flex;align-items:center;gap:10px;text-decoration:none">
    <?php [$marca1, $marca2] = partesNombreNegocio(); ?>
    <div style="width:38px;height:38px;border-radius:50%;background:#1a1a1a;display:flex;align-items:center;justify-content:center">
      <?php if ($sello = selloLogoNegocio()): echo $sello; else: ?><svg width="20" height="20" viewBox="0 0 24 24" fill="#5bc4b8"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5c-1.38 0-2.5-1.12-2.5-2.5S10.62 6.5 12 6.5s2.5 1.12 2.5 2.5S13.38 11.5 12 11.5z"/></svg><?php endif; ?>
    </div>
    <div style="line-height:1.1">
      <div style="font-family:'Playfair Display',serif;font-style:italic;font-size:17px;color:#5bc4b8"><?= e($marca1) ?></div>
      <div style="font-size:8px;letter-spacing:3px;text-transform:uppercase;color:#1a1a1a"><?= e($marca2) ?></div>
    </div>
    
  </a>
  <a href="/Blue/" style="font-size:13px;font-weight:500;color:#777;display:flex;align-items:center;gap:6px">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"/></svg>
    Volver al inicio
  </a>
</nav>

<!-- ── Hero ── -->
<div class="booking-hero">
  <div class="booking-hero-eyebrow">Reserva en línea</div>
  <h1>Agenda tu <span class="accent">cita</span></h1>
  <p>Elige tu servicio, escoge tu horario y listo — sin llamadas, sin esperas</p>
  <?php if ($pagoActivo): ?>
    <div class="booking-hero-badge">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
      Separa tu cita pagando solo el <?= e(rtrim(rtrim(number_format($pagoJs['porcentaje'], 1, ',', '.'), '0'), ',')) ?>% — confirmación inmediata
    </div>
  <?php endif; ?>
</div>

<!-- ── Booking wizard ── -->
<div class="booking-wrapper">
<div class="booking-layout">

<!-- Columna principal -->
<div class="booking-main-col">
<div class="booking-card">

  <!-- Progress -->
  <div class="progress-nav" id="progress-nav">

    <?php
    $stepLabels = [1 => 'Servicio', 2 => 'Horario', 3 => 'Datos', 4 => $pagoActivo ? 'Pago' : 'Confirmación'];
    $checkSvg   = '<svg class="p-check" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>';
    foreach ($stepLabels as $n => $label):
    ?>
      <div class="progress-step <?= $n === 1 ? 'active' : '' ?>" id="ps-<?= $n ?>">
        <div class="progress-icon">
          <span class="p-num"><?= $n ?></span>
          <?= $checkSvg ?>
        </div>
        <div class="progress-label"><?= $label ?></div>
      </div>
      <?php if ($n < 4): ?>
        <div class="progress-line" id="pl-<?= $n ?>"></div>
      <?php endif; ?>
    <?php endforeach; ?>

  </div>

  <!-- ═══ STEP 1: Servicios ═══ -->
  <div class="step-body">
  <div class="step-panel active" id="step-1">
    <div class="service-filter-row">
      <div class="step-heading">
        <div class="step-eyebrow">Paso 1 de 4</div>
        <div class="step-title">Selecciona tu servicio</div>
        <div class="step-subtitle">Elige uno o varios tratamientos para la misma cita. El tiempo total se calcula automáticamente.</div>
      </div>
      <?php if (!empty($categories)): ?>
      <div class="service-filters">
        <button class="sf-tab active" data-cat="all">Todos</button>
        <?php foreach ($categories as $catId => $cat): ?>
          <button class="sf-tab" data-cat="<?= $catId ?>"><?= htmlspecialchars($cat['name']) ?></button>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>

    <?php if (empty($categories)): ?>
      <p style="color:#999;font-size:14px;padding:20px 0">No hay servicios disponibles en este momento.</p>
    <?php else: ?>
      <div id="service-categories">
        <?php foreach ($categories as $catId => $cat): ?>
          <div class="category-group" data-cat-group="<?= $catId ?>">
            <div class="category-label">
              <?= $catIcons[$cat['icon']] ?? '✦' ?> &nbsp;<?= htmlspecialchars($cat['name']) ?>
            </div>
            <div class="services-list">
              <?php foreach ($cat['services'] as $svc):
                $d      = $svc['duration_min'];
                $durStr = $d >= 60
                  ? intdiv($d, 60).'h'.($d % 60 ? ' '.($d % 60).'min' : '')
                  : $d.' min';
              ?>
                <label class="service-option"
                       data-id="<?= $svc['id'] ?>"
                       data-duration="<?= $svc['duration_min'] ?>"
                       data-price="<?= $svc['price'] ?>"
                       data-valoracion="<?= (int)$svc['is_assessment'] ?>"
                       data-name="<?= htmlspecialchars($svc['name']) ?>"
                       data-cat-id="<?= $catId ?>"
                       data-cat-icon="<?= htmlspecialchars($cat['icon']) ?>">
                  <input type="checkbox" name="services[]" value="<?= $svc['id'] ?>">
                  <div class="service-card-visual">
                    <?php if (!empty($svc['image'])): ?>
                      <img class="service-card-photo"
                           src="/Blue/assets/img/servicios/<?= rawurlencode(basename($svc['image'])) ?>"
                           alt="<?= htmlspecialchars($svc['name']) ?>" loading="lazy">
                    <?php endif; ?>
                    <?php if ((int)$svc['is_assessment'] === 1): ?>
                      <span class="service-card-featured service-card-valoracion">Valoración · sin costo</span>
                    <?php elseif ((int)$svc['featured'] === 1): ?>
                      <span class="service-card-featured">
                        <svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2l2.9 6.1 6.6.9-4.8 4.7 1.2 6.7L12 17.2 6.1 20.4l1.2-6.7L2.5 9l6.6-.9z"/></svg>
                        Destacado
                      </span>
                    <?php endif; ?>
                    <span class="service-card-duration"><?= $durStr ?></span>
                    <div class="service-card-checkmark">✓</div>
                    <?php if (empty($svc['image'])): ?>
                      <div class="service-card-photo-label">foto · <?= htmlspecialchars(strtolower($cat['name'])) ?></div>
                    <?php endif; ?>
                  </div>
                  <div class="service-card-info">
                    <div class="service-card-name"><?= htmlspecialchars($svc['name']) ?></div>
                    <div class="service-card-bottom">
                      <?php if ((int)$svc['is_assessment'] === 1): ?>
                        <span class="service-card-price service-card-price--gratis">Sin costo</span>
                      <?php else: ?>
                        <span class="service-card-price"><?= formatPrice($svc['price']) ?></span>
                      <?php endif; ?>
                      <span class="service-card-add"></span>
                    </div>
                  </div>
                </label>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <!-- Servicio fuera del catálogo: el cliente lo describe y el equipo lo cotiza.
         Se agenda solo y no se paga en línea (ver reservaEsSinCosto en h-reservas.php). -->
    <div class="otro-servicio" id="otro-servicio">
      <label class="otro-servicio-cabecera" for="otro-chk">
        <input type="checkbox" id="otro-chk">
        <span class="otro-servicio-icono">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="16"/><line x1="8" y1="12" x2="16" y2="12"/></svg>
        </span>
        <span class="otro-servicio-titulo">
          <strong>Otro servicio</strong>
          <em>¿No ves lo que buscas? Cuéntanos qué necesitas</em>
        </span>
        <span class="otro-servicio-marca">✓</span>
      </label>
      <div class="otro-servicio-detalle" id="otro-detalle" hidden>
        <label for="otro-texto">¿Qué servicio necesitas?</label>
        <textarea id="otro-texto" rows="3" maxlength="<?= OTRO_SERVICIO_MAX_CARACTERES ?>"
                  placeholder="Descríbelo con tus palabras: qué zona, qué tratamiento o qué resultado buscas."></textarea>
        <div class="otro-servicio-pie">
          <span>El equipo revisará tu solicitud, te dirá el valor y confirmará la cita.</span>
          <span id="otro-contador">0/<?= OTRO_SERVICIO_MAX_CARACTERES ?></span>
        </div>
      </div>
    </div>

    <!-- La cita de valoración se agenda sola: booking.js muestra esto al elegirla -->
    <div class="valoracion-aviso" id="valoracion-aviso" hidden>
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
      <div>
        <strong>La cita de valoración se agenda sola.</strong>
        Primero te valoramos y, después de tu cita, podrás reservar el tratamiento que te recomienden.
      </div>
    </div>

    <div class="selection-bar" id="sel-bar">
      <span class="selection-bar-label" id="sel-bar-label">Selecciona al menos un servicio para continuar</span>
      <div class="selection-bar-right">
        <span class="selection-bar-duration" id="sel-bar-dur"></span>
        <span class="selection-bar-total"    id="sel-bar-value"></span>
      </div>
    </div>
  </div>

  <!-- ═══ STEP 2: Calendario ═══ -->
  <div class="step-panel" id="step-2">
    <div class="step-heading">
      <div class="step-eyebrow">Paso 2 de 4</div>
      <div class="step-title">Elige tu horario</div>
      <div class="step-subtitle">Los cajones en rojo ya están ocupados. Haz clic en uno disponible para seleccionarlo.</div>
    </div>

    <!-- Profesionales que atienden estos servicios; lo arma booking.js.
         Con horario general (sin agendas cargadas) queda oculto. -->
    <div class="staff-picker" id="staff-picker" hidden></div>

    <div class="cal-header">
      <button class="cal-nav-btn" id="btn-prev-week">&#8592; Anterior</button>
      <span class="cal-week-label" id="cal-week-label"></span>
      <button class="cal-nav-btn" id="btn-next-week">Siguiente &#8594;</button>
    </div>

    <div id="cal-container">
      <div class="cal-loading"><div class="spinner"></div>Cargando disponibilidad…</div>
    </div>

    <div class="cal-legend" style="margin-top:14px">
      <div class="legend-item">
        <span class="legend-dot" style="background:#fff;border:1.5px solid #e0e0e0"></span>
        Disponible
      </div>
      <div class="legend-item">
        <span class="legend-dot" style="background:#fff0f0;border:1.5px solid rgba(224,85,85,.25)"></span>
        Ocupado
      </div>
      <div class="legend-item">
        <span class="legend-dot" style="background:#f5f5f5"></span>
        Cerrado
      </div>
      <div class="legend-item">
        <span class="legend-dot" style="background:#5bc4b8"></span>
        Seleccionado
      </div>
    </div>

    <div class="slot-banner" id="slot-banner">
      <span><?= iconoSvg('calendario') ?></span>
      <span>Seleccionaste: <strong id="slot-banner-text"></strong></span>
    </div>
  </div>

  <!-- ═══ STEP 3: Datos personales ═══ -->
  <div class="step-panel" id="step-3">
    <div class="step-heading">
      <div class="step-eyebrow">Paso 3 de 4</div>
      <div class="step-title">Tus datos de contacto</div>
      <div class="step-subtitle">Solo usamos esta información para confirmar y recordarte tu cita.</div>
    </div>

    <div class="booking-summary-bar" id="bsb"></div>

    <form id="contact-form" novalidate>
      <div class="form-row">
        <div class="form-group">
          <label for="f-name">Nombre completo *</label>
          <input type="text" id="f-name" placeholder="Tu nombre completo" autocomplete="name">
        </div>
      </div>
      <div class="form-row two-col">
        <div class="form-group">
          <label for="f-phone">Teléfono / WhatsApp *</label>
          <input type="tel" id="f-phone" placeholder="+57 300 000 0000" autocomplete="tel">
        </div>
        <div class="form-group">
          <label for="f-email">Correo electrónico</label>
          <input type="email" id="f-email" placeholder="opcional" autocomplete="email">
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label for="f-note">Nota adicional</label>
          <textarea id="f-note" rows="3" placeholder="¿Algo que debamos saber antes de tu cita?"></textarea>
        </div>
      </div>
      <!-- Clientes VIP: con su documento (registrado por el equipo) reservan sin abono y la cita entra confirmada. -->
      <div class="vip-bloque">
        <button type="button" class="vip-abrir" id="vip-abrir" aria-expanded="false" aria-controls="vip-campo">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
          ¿Eres cliente VIP? Confirma con tu documento
        </button>
        <div class="form-group vip-campo" id="vip-campo" hidden>
          <label for="f-vip">Número de documento</label>
          <input type="text" id="f-vip" maxlength="20" placeholder="El que registraste con nosotros" autocomplete="off" autocapitalize="characters" spellcheck="false" aria-describedby="vip-ayuda">
          <span class="vip-ayuda" id="vip-ayuda">Escribe el documento y el teléfono que tienes registrados en <?= e(datoNegocio('nombre')) ?>: tu cita queda confirmada al instante y sin abono.</span>
        </div>
      </div>
      <?php if ($correoActivo): ?>
      <!-- Solo tiene sentido con un correo escrito: booking.js la muestra/oculta según ese campo. -->
      <label class="whatsapp-label" id="email-reminder-label" style="display:none;margin-top:12px">
        <input type="checkbox" id="f-email-reminder" checked>
        <div class="whatsapp-toggle"></div>
        <div class="whatsapp-text">
          <strong>Avisos por correo</strong>
          <span>Te escribiremos cuando cambie el estado de tu cita o de tu pago.</span>
        </div>
      </label>
      <?php endif; ?>
    </form>
  </div>

  <!-- ═══ STEP 4: Pago del abono / Confirmación ═══ -->
  <div class="step-panel" id="step-4">

    <?php if ($pagoActivo): ?>
    <!-- Pago del abono (el resumen lo arma booking.js) -->
    <div id="s4-pago">
      <div class="step-heading">
        <div class="step-eyebrow">Paso 4 de 4</div>
        <div class="step-title">Separa tu cita con un abono</div>
        <div class="step-subtitle">Pagas solo una parte ahora para reservar tu horario; el saldo lo cancelas en el centro el día de tu cita.</div>
      </div>

      <div class="pago-resumen" id="pago-resumen"></div>

      <div class="pago-aviso">
        <span class="pago-aviso-icon"><?= iconoSvg('reloj', 20) ?></span>
        <div>
          <strong>Te guardamos el horario <?= (int)$pagoJs['minutos'] ?> minutos</strong>
          Si el pago no se completa en ese tiempo, el cupo vuelve a quedar disponible para otras personas.
        </div>
      </div>

      <?php if ($pagoJs['demo']): ?>
        <div class="pago-demo" role="note">
          <span class="pago-demo-tag">Modo demostración</span>
          Así verán el pago tus clientes. Para cobrar de verdad falta conectar la cuenta de Wompi.
        </div>
      <?php endif; ?>

      <button class="btn-pagar" id="btn-pagar" <?= $pagoJs['demo'] ? 'disabled' : '' ?>>
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
        <span id="btn-pagar-label">Pagar abono</span>
      </button>

      <?php if (!$pagoJs['obligatorio']): ?>
        <button type="button" class="pago-alterno" id="btn-sin-pago">
          Prefiero que me contacten para coordinar el pago
        </button>
      <?php endif; ?>

      <p class="pago-legal">
        Te llevaremos al checkout seguro de <strong>Wompi</strong>. Aceptamos tarjetas débito y crédito, PSE, Nequi y Bancolombia.
        <?= e(datoNegocio('nombre')) ?> no almacena los datos de tu medio de pago.
      </p>
    </div>
    <?php endif; ?>

    <!-- Enviando -->
    <div id="s4-sending" style="display:none;text-align:center;padding:40px 0">
      <div class="spinner" style="margin:0 auto 16px;width:40px;height:40px;border-width:4px"></div>
      <p style="color:#999;font-size:14px">Enviando tu solicitud…</p>
    </div>

    <!-- Éxito -->
    <div id="s4-success" class="confirm-wrap" style="display:none">
      <div class="confirm-icon">✓</div>
      <div class="confirm-title" id="s4-success-title">¡Solicitud enviada!</div>
      <p class="confirm-subtitle" id="s4-success-sub">
        Hemos recibido tu solicitud de cita. A continuación el resumen:
      </p>
      <div class="confirm-details"><div class="confirm-details-grid" id="s4-details"></div></div>
      <!-- Cliente VIP: la cita ya quedó confirmada (booking.js elige cuál aviso mostrar). -->
      <div class="confirm-notice confirm-notice--vip" id="s4-aviso-vip" hidden>
        <span class="confirm-notice-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg></span>
        <div>
          <strong>Tu cita está confirmada</strong>
          Como cliente VIP no necesitas abono: te esperamos en la fecha y hora indicadas. Si no puedes asistir, avísanos con
          al menos <?= horasMinimasCancelacion() ?> horas de anticipación.
        </div>
      </div>
      <div class="confirm-notice" id="s4-aviso-pendiente">
        <span class="confirm-notice-icon"><?= iconoSvg('mensaje', 22) ?></span>
        <div>
          <strong style="display:block;margin-bottom:4px;color:#92580a">Tu cita está pendiente de confirmación</strong>
          El equipo de <?= e(datoNegocio('nombre')) ?> revisará tu solicitud y se pondrá en contacto contigo por WhatsApp al número que indicaste para confirmar la cita, coordinar el anticipo si aplica y cualquier detalle adicional.
        </div>
      </div>
      <div class="pago-acciones">
        <a href="#" id="s4-status-link" class="btn-home btn-home--primary" style="display:none">
          Ver el estado de mi cita
        </a>
        <a href="/Blue/" class="btn-home">← Volver al inicio</a>
      </div>
    </div>

    <!-- Error -->
    <div id="s4-error" class="error-wrap" style="display:none">
      <div class="error-icon"><?= iconoSvg('alerta', 44) ?></div>
      <div class="confirm-title" style="font-size:20px">Algo salió mal</div>
      <p class="error-msg" id="s4-error-msg">Por favor intenta de nuevo.</p>
      <button class="btn-back-step" onclick="goToStep(3)">← Volver a mis datos</button>
    </div>

  </div>
  </div><!-- /step-body -->

  <!-- ── Navigation buttons ── -->
  <div class="step-actions" id="step-actions">
    <button class="btn-back-step" id="btn-back" style="visibility:hidden">← Atrás</button>
    <button class="btn-next-step" id="btn-next" disabled>
      <span id="btn-next-label">Continuar</span>
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
    </button>
  </div>

</div><!-- /booking-card -->
</div><!-- /booking-main-col -->

<!-- Sidebar -->
<div class="booking-sidebar-col">
  <div class="booking-sidebar">

    <div class="sidebar-top">
      <div class="sidebar-top-title">Tu reserva</div>
      <div class="sidebar-top-sub">Resumen de tu selección</div>
    </div>

    <div class="sidebar-body" id="sidebar-body">
      <div class="sidebar-empty">
        <div class="sidebar-empty-icon">✦</div>
        <p>Selecciona un servicio para ver el resumen aquí</p>
      </div>
    </div>

    <div class="sidebar-info">
      <div class="sidebar-info-item">
        <div class="sii-icon"><?= iconoSvg('pin', 15) ?></div>
        <div>
          <div class="sii-label">Dirección</div>
          <div class="sii-value"><?= e(datoNegocio('direccion')) ?></div>
        </div>
      </div>
      <div class="sidebar-info-item">
        <div class="sii-icon"><?= iconoSvg('reloj', 15) ?></div>
        <div>
          <div class="sii-label">Horario</div>
          <div class="sii-value"><?= e(datoNegocio('horario')) ?></div>
        </div>
      </div>
      <div class="sidebar-info-item">
        <div class="sii-icon"><?= iconoSvg('telefono', 15) ?></div>
        <div>
          <div class="sii-label">Teléfono</div>
          <div class="sii-value"><?= e(datoNegocio('telefono')) ?></div>
        </div>
      </div>
    </div>

  </div>
</div><!-- /booking-sidebar-col -->

</div><!-- /booking-layout -->
</div><!-- /booking-wrapper -->

<script>
// Reglas del abono que usa booking.js (las mismas de config/wompi.php).
window.BLUE_PAGOS = <?= json_encode($pagoJs, JSON_UNESCAPED_UNICODE) ?>;
// Tiempo que ocupa en la agenda «Otro servicio» (config/negocio.php).
window.BLUE_OTRO = <?= json_encode(['minutos' => duracionOtroServicio()]) ?>;
</script>
<script src="/Blue/assets/js/booking.js?v=<?= @filemtime(__DIR__ . '/assets/js/booking.js') ?>"></script>
</body>
</html>
