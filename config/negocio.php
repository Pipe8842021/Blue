<?php
// ============================================================
// Blue Therapy — Datos de contacto del negocio
// ------------------------------------------------------------
// Un solo lugar para lo que se muestra en el sitio público, el wizard
// de reservas, la vista de estado de la cita y los correos al cliente.
//
// Wompi compara estos datos con los documentos del
// negocio: nombre, dirección y teléfono deben quedar EXACTAMENTE igual
// que en la Cámara de Comercio.
//
// PENDIENTE: los valores actuales son de relleno. Reemplazarlos por los
// datos reales que envíe el cliente.
// ============================================================

return [
    'nombre'    => 'Blue Therapy',
    'telefono'  => '+57 300 123 4567',
    'correo'    => 'info@bluetherapy.com',
    'direccion' => 'Calle Principal #123, Centro Comercial Blue',
    'horario'   => 'Lun – Sáb · 8:00 am – 7:00 pm',

    // ── Redes (enlace completo; vacío = no se muestra) ────────
    'instagram' => '',
    'facebook'  => '',
    'tiktok'    => '',

    // ── Datos legales (página legal.php); vacíos = «pendiente de publicar» ──
    'razon_social' => '',
    'nit'          => '',
    'permisos'     => '',   // texto libre, un permiso por renglón

    // ── Marca y portada ──────────────────────────────────────
    // Todo esto se edita desde el panel (Configuración); aquí solo quedan
    // los valores de fábrica. `logo` es el archivo subido (vacío = por defecto).
    'logo'               => '',
    'hero_etiqueta'      => 'Tu momento de bienestar te espera',
    'hero_titulo'        => 'Reserva tu momento de',
    'hero_destacado'     => 'bienestar',
    'hero_texto'         => 'Descubre una experiencia única de relajación y belleza. Tratamientos personalizados con la más alta tecnología para realzar tu belleza natural.',
    'lema'               => 'Centro especializado en tratamientos estéticos y bienestar. Tu transformación empieza aquí.',

    // ── Política de cancelación ──────────────────────────────
    // El cliente puede cancelar desde su enlace hasta estas horas antes de la
    // cita. Cancelar a tiempo deja el abono "por devolver"; después, solo el
    // equipo cancela y el centro conserva el abono.
    'horas_minimas_cancelacion' => 24,

    // ── «Otro servicio» ──────────────────────────────────────
    // Minutos que ocupa en la agenda una cita de un servicio fuera del
    // catálogo (el cliente lo describe y el equipo lo cotiza después).
    'otro_servicio_minutos' => 30,

    // ── Tienda ───────────────────────────────────────────────
    // Un pedido que nadie pagó se anula solo pasadas estas horas y su stock vuelve al
    // inventario (evita que pedidos abandonados dejen un producto «agotado» para siempre).
    // Aplica a los pedidos que el equipo cobra a mano; los de la pasarela vencen según
    // `minutos_reserva` de config/wompi.php. 0 = nunca se anulan solos.
    'horas_pedido_sin_pago' => 48,

    // ── Dominios del sitio ───────────────────────────────────
    // Los enlaces de los correos (estado de la cita o del pedido) usan el dominio por el
    // que entró la visita SOLO si está en esta lista. Si llega con otro (encabezado Host
    // falsificado), se usa el primero: así nadie hace que un correo real apunte a otro sitio.
    'dominios_sitio' => ['bluetherapy.com.co', 'www.bluetherapy.com.co', 'localhost', '127.0.0.1'],
];
