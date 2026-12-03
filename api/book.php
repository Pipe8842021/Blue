<?php
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/h-reservas.php';
require_once __DIR__ . '/../includes/h-pagos.php';
require_once __DIR__ . '/../includes/h-correo.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Método no permitido.']);
    exit;
}

// ── CSRF verification ─────────────────────────────────────
$csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (!verifyCsrf($csrfToken)) {
    http_response_code(403);
    echo json_encode(['error' => 'Sesión inválida. Recarga la página e intenta de nuevo.']);
    exit;
}

// ── Límite de frecuencia ──────────────────────────────────
// Evita que una misma sesión haga spam de reservas (bots, doble envío, etc.).
$now = time();
if (!empty($_SESSION['last_booking_at']) && ($now - $_SESSION['last_booking_at']) < 10) {
    http_response_code(429);
    echo json_encode(['error' => 'Ya enviaste una solicitud hace un momento. Espera unos segundos e intenta de nuevo.']);
    exit;
}

// ── Leer y validar input ──────────────────────────────────
$in = json_decode(file_get_contents('php://input'), true);

if (!$in) {
    http_response_code(400);
    echo json_encode(['error' => 'Datos inválidos.']);
    exit;
}

['errores' => $errores, 'datos' => $datos] = validarDatosReserva($in);

if ($errores) {
    http_response_code(422);
    echo json_encode(['error' => implode(' ', $errores)]);
    exit;
}

// La conexión se abre aparte: si falla, el cliente recibe un 500 genérico
// y no el detalle de la infraestructura.
try {
    $db = getDB();
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Error interno al guardar la cita. Intenta de nuevo.']);
    exit;
}

// ── Cliente VIP: teléfono + documento registrado ─────────
// Si el documento no es de un VIP con ese teléfono se rechaza (no se agenda como reserva
// normal: el cliente creyó que era VIP y debe saber que no funcionó).
$esVip = false;
if ($datos['documento_vip'] !== '') {
    if (intentosVipAgotados()) {
        http_response_code(429);
        echo json_encode(['error' => 'Demasiados intentos con el documento. Espera unos minutos o reserva sin él.']);
        exit;
    }
    $clienteVipId = clienteVipDeReserva($db, $datos['phone'], $datos['documento_vip']);
    if ($clienteVipId === null) {
        registrarIntentoVipFallido();
        http_response_code(422);
        echo json_encode(['error' => 'No encontramos un cliente VIP con ese teléfono y ese documento. Revisa los dos datos o borra el documento para reservar normalmente.']);
        exit;
    }
    if (citasProximasDeCliente($db, $clienteVipId) >= VIP_CITAS_PROXIMAS_MAXIMAS) {
        http_response_code(409);
        echo json_encode(['error' => 'Ya tienes ' . VIP_CITAS_PROXIMAS_MAXIMAS . ' citas próximas. Para apartar otra, escríbenos y te ayudamos.']);
        exit;
    }
    $datos['cliente_vip_id'] = $clienteVipId;
    $esVip = true;
}

// ── Con abono obligatorio, este camino solo acepta la valoración ──
// Cualquier otra reserva nace desde api/pago_iniciar.php, que aparta el cupo
// contra un pago. La valoración (sin costo) y «Otro servicio» (el equipo lo
// cotiza) entran directo por aquí.
// Se valida en el servidor y no solo en el wizard, para que no se pueda
// saltar el pago llamando a esta URL. El VIP (ya verificado arriba) no paga abono.
if (abonoEsObligatorio() && !$esVip && !reservaEsSinCosto($db, $datos)) {
    http_response_code(409);
    echo json_encode(['error' => 'Para agendar debes pagar el abono. Recarga la página e intenta de nuevo.']);
    exit;
}

try {
    // Devuelve a la agenda los cupos de abonos que nunca se pagaron.
    liberarReservasVencidas($db);

    $reserva = crearReservaPendiente($db, $datos);

    // La cita ya quedó guardada: un problema al avisar por correo no debe
    // convertirse en un 500 para el cliente ni ocultar que sí se reservó.
    // El VIP recibe de una vez el correo de cita confirmada.
    avisarPorCorreoSiCorresponde($db, $reserva['appointment_id'], $esVip ? 'confirmada' : 'solicitud');
    // Aviso al equipo (campana del panel): administradores y la profesional asignada.
    avisarReservaAlEquipo($db, $reserva['appointment_id'], $esVip ? 'reserva_vip' : 'reserva_nueva');

    $_SESSION['last_booking_at'] = $now;
    echo json_encode([
        'success'        => true,
        'appointment_id' => $reserva['appointment_id'],
        // true = cliente VIP: la cita ya quedó confirmada, sin abono.
        'vip'            => $esVip,
        // Quién atiende (vacío en modo general, sin agendas por profesional).
        'staff_nombre'   => nombreProfesional($db, $reserva['staff_id']),
        // Enlace privado para que el cliente siga el estado de su cita.
        'status_url'     => urlEstadoCita($db, $reserva['appointment_id']),
    ]);

} catch (RuntimeException $e) {
    http_response_code(409);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Exception $e) {
    error_log('[Blue] Error al guardar la cita: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Error interno al guardar la cita. Intenta de nuevo.']);
}
