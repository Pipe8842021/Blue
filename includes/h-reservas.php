<?php
// ============================================================
// Blue Therapy — Reservas del sitio público (módulo Reservas)
// ------------------------------------------------------------
// Lógica compartida por los dos caminos de agendamiento:
//   · api/book.php        → solicitud sin pago (el equipo confirma)
//   · api/pago_iniciar.php → reserva con abono en línea (Wompi)
// Así la validación y el bloqueo del horario viven en un solo sitio.
// ============================================================

// Disponibilidad y asignación de profesional (agendas por profesional).
require_once __DIR__ . '/h-agendas.php';
// Duración de «Otro servicio» (config/negocio.php).
require_once __DIR__ . '/h-negocio.php';
// Clientes VIP: teléfono + documento (reservan sin abono y entran confirmados).
require_once __DIR__ . '/h-vip.php';

// Largo máximo de la descripción de «Otro servicio» (= appointments.other_service).
const OTRO_SERVICIO_MAX_CARACTERES = 300;

// Topes contra quien llena la agenda con solicitudes que nunca se pagan (auditoría 2026-12):
// el límite por sesión se saltaba pidiendo otra sesión, así que se cuenta en la base.
const RESERVA_MAX_DIAS_ADELANTE          = 120; // no se reserva más lejos que esto
const RESERVA_MAX_PENDIENTES_POR_TELEFONO = 2;   // solicitudes sin confirmar por cliente
const RESERVA_MAX_PENDIENTES_POR_IP       = 4;   // solicitudes sin confirmar por IP

/**
 * Normaliza y valida lo que llega del navegador.
 *
 * @return array ['errores' => string[], 'datos' => array]
 */
function validarDatosReserva(array $in): array {
    $d = [
        // Una lista de ids; cualquier otra cosa (texto, objeto) se toma como vacía y se rechaza abajo.
        'services'   => is_array($in['services'] ?? []) ? array_values(array_unique(array_map('intval', $in['services'] ?? []))) : [],
        'date'       => trim((string)($in['date']       ?? '')),
        'time_start' => trim((string)($in['time_start'] ?? '')),
        'time_end'   => trim((string)($in['time_end']   ?? '')),
        'name'       => trim((string)($in['name']       ?? '')),
        'phone'      => trim((string)($in['phone']      ?? '')),
        'email'      => trim((string)($in['email']      ?? '')),
        'note'       => trim((string)($in['note']       ?? '')),
        // Servicio fuera del catálogo, con las palabras del cliente (espacios y saltos de línea colapsados).
        'otro_servicio' => trim((string)preg_replace('/\s+/u', ' ', (string)($in['otro_servicio'] ?? ''))),
        'email_reminder' => !empty($in['email_reminder']),
        // Profesional elegida en el wizard; 0 = «cualquiera disponible».
        'staff_id'   => max(0, (int)($in['staff_id'] ?? 0)),
        // Documento VIP opcional; api/book.php verifica que sea del dueño del teléfono.
        'documento_vip' => normalizarDocumento((string)($in['documento_vip'] ?? '')),
    ];

    // Se valida el formato y se sale ANTES de tocar DateTime: un valor que no
    // matchee el patrón hace que `new DateTime()` lance una excepción no
    // controlada (crash 500).
    $errores = [];
    if (empty($d['services']) && $d['otro_servicio'] === '')                  $errores[] = 'Debes seleccionar al menos un servicio o describir el que necesitas.';
    // «Otro servicio» se agenda solo: el equipo primero lo cotiza, no se mezcla con servicios con precio.
    if (!empty($d['services']) && $d['otro_servicio'] !== '')                 $errores[] = 'El «Otro servicio» se agenda solo, sin servicios del catálogo.';
    if (mb_strlen($d['otro_servicio']) > OTRO_SERVICIO_MAX_CARACTERES)        $errores[] = 'Describe el servicio en máximo ' . OTRO_SERVICIO_MAX_CARACTERES . ' caracteres.';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d['date']))                      $errores[] = 'Fecha inválida.';
    if (!preg_match('/^\d{2}:\d{2}$/', $d['time_start']))                      $errores[] = 'Hora de inicio inválida.';
    if (!preg_match('/^\d{2}:\d{2}$/', $d['time_end']))                        $errores[] = 'Hora de fin inválida.';
    if ($d['name'] === '')                                                     $errores[] = 'El nombre es requerido.';
    if ($d['phone'] === '')                                                    $errores[] = 'El teléfono es requerido.';
    if ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) $errores[] = 'El correo no es válido.';
    if ($d['documento_vip'] !== '' && !documentoTieneFormato($d['documento_vip'])) $errores[] = 'El número de documento no es válido.';
    if (!is_array($in['services'] ?? []))                                  $errores[] = 'Los servicios no son válidos.';
    // El patrón no basta: 2027-02-30 o 99:99 lo cumplen y luego rompen DateTime.
    if (!$errores && !fechaYHoraValidas($d['date'], $d['time_start'], $d['time_end'])) $errores[] = 'La fecha o la hora no existen.';

    // Sin correo no hay a dónde avisar, sin importar lo que haya marcado el checkbox.
    if ($d['email'] === '') $d['email_reminder'] = false;

    if (!$errores && new DateTime($d['date'] . ' ' . $d['time_start']) <= new DateTime()) {
        $errores[] = 'No puedes reservar en una fecha u hora pasada.';
    }
    if (!$errores && new DateTime($d['date']) > new DateTime('+' . RESERVA_MAX_DIAS_ADELANTE . ' days')) {
        $errores[] = 'Por ahora solo se reserva con hasta ' . RESERVA_MAX_DIAS_ADELANTE . ' días de anticipación.';
    }

    return ['errores' => $errores, 'datos' => $d];
}

/** ¿La fecha existe (no 2027-02-30) y las horas están entre 00:00 y 23:59? */
function fechaYHoraValidas(string $fecha, string $horaInicio, string $horaFin): bool {
    [$anio, $mes, $dia] = array_map('intval', explode('-', $fecha));
    if (!checkdate($mes, $dia, $anio)) return false;
    foreach ([$horaInicio, $horaFin] as $hora) {
        [$h, $m] = array_map('intval', explode(':', $hora));
        if ($h > 23 || $m > 59) return false;
    }
    return true;
}

/**
 * ¿La reserva es solo una cita de valoración?
 *
 * La valoración no tiene costo y se agenda sola, así que nunca pasa por la
 * pasarela: api/book.php la deja entrar aunque el abono sea obligatorio y
 * api/pago_iniciar.php no le abre checkout. Una valoración mezclada con otros
 * servicios NO cuenta como valoración (esa reserva la rechaza crearReservaPendiente()).
 */
function reservaEsValoracion(PDO $db, array $serviceIds): bool {
    $ids = array_values(array_unique(array_filter(array_map('intval', $serviceIds))));
    if (count($ids) !== 1) return false;

    $stmt = $db->prepare('SELECT is_assessment FROM services WHERE id = ? AND active = 1 LIMIT 1');
    $stmt->execute([$ids[0]]);
    return (int)$stmt->fetchColumn() === 1;
}

/**
 * ¿La reserva no tiene nada que cobrar en línea?
 *
 * Es el caso de la valoración (sin costo) y de «Otro servicio» (el equipo lo
 * cotiza): ninguna de las dos pasa por la pasarela, entran por api/book.php.
 *
 * @param array $datos resultado de validarDatosReserva()['datos']
 */
function reservaEsSinCosto(PDO $db, array $datos): bool {
    if (($datos['otro_servicio'] ?? '') !== '') return true;
    return reservaEsValoracion($db, $datos['services'] ?? []);
}

/**
 * Crea la cita en estado 'pending' junto con su cliente y sus servicios.
 * Con $d['cliente_vip_id'] (lo pone api/book.php tras verificar teléfono + documento,
 * nunca llega del navegador) la cita es de ese cliente y entra 'confirmed'.
 *
 * El horario queda bloqueado apenas termina la transacción, así que este es
 * también el mecanismo que "aparta" el cupo mientras el cliente paga.
 *
 * @throws RuntimeException  errores que sí se le muestran al cliente (409/422)
 * @return array ['appointment_id','client_id','total_min','total_price','es_valoracion','staff_id','time_end']
 */
function crearReservaPendiente(PDO $db, array $d): array {
    // ── Mutex por fecha ────────────────────────────────────────
    // Evita que dos reservas simultáneas para el mismo día pasen ambas la
    // verificación de disponibilidad antes de que la primera haga su INSERT
    // (condición de carrera → doble-reserva del mismo horario).
    $lockName = 'blue_booking_' . $d['date'];
    $lockStmt = $db->prepare('SELECT GET_LOCK(?, 10)');
    $lockStmt->execute([$lockName]);
    if ((int)$lockStmt->fetchColumn() !== 1) {
        throw new RuntimeException('El sistema está ocupado procesando otra reserva para esa fecha. Intenta de nuevo en unos segundos.');
    }

    try {
        $db->beginTransaction();

        // ── Verificar servicios y derivar duración/precio desde la BD ──
        // Ninguno de los dos se acepta del cliente: se calculan aquí para
        // que nadie pueda manipular ni la agenda ni el monto a pagar.
        $otroServicio = (string)($d['otro_servicio'] ?? '');
        if ($otroServicio !== '') {
            // «Otro servicio»: sin precio ni servicios del catálogo; ocupa el
            // tiempo fijo de config/negocio.php hasta que el equipo lo cotice.
            if (!empty($d['services'])) {
                throw new RuntimeException('El «Otro servicio» se agenda solo, sin servicios del catálogo.');
            }
            $svcRow = ['cnt' => 0, 'total_min' => duracionOtroServicio(), 'total_price' => 0, 'valoraciones' => 0];
        } else {
            $marcadores = implode(',', array_fill(0, count($d['services']), '?'));
            $svcCheck = $db->prepare(
                "SELECT COUNT(*) AS cnt,
                        COALESCE(SUM(duration_min), 60) AS total_min,
                        COALESCE(SUM(price), 0)         AS total_price,
                        COALESCE(SUM(is_assessment), 0) AS valoraciones
                   FROM services WHERE id IN ($marcadores) AND active = 1"
            );
            $svcCheck->execute($d['services']);
            $svcRow = $svcCheck->fetch();

            if ((int)$svcRow['cnt'] !== count($d['services'])) {
                throw new RuntimeException('Uno o más servicios no son válidos.');
            }
        }

        // La valoración va sola: primero se valora al cliente y después pide
        // otra cita para su procedimiento. El wizard ya lo bloquea; esto es
        // lo que impide saltárselo llamando a la API directamente.
        $esValoracion = (int)$svcRow['valoraciones'] > 0;
        if ($esValoracion && count($d['services']) > 1) {
            throw new RuntimeException('La cita de valoración se agenda sola, sin otros servicios. Después de tu valoración podrás reservar el procedimiento.');
        }
        // Mínimo 30 min para los servicios del catálogo; «Otro servicio» usa el tiempo configurado.
        $totalMin   = $otroServicio !== '' ? (int)$svcRow['total_min'] : max(30, (int)$svcRow['total_min']);
        $totalPrice = (float)$svcRow['total_price'];

        // La hora de fin sale de la duración real de los servicios, no del navegador.
        $horaFin = date('H:i', strtotime($d['time_start']) + $totalMin * 60);

        // ── Asignar profesional y verificar que el horario sigue libre ──
        // Con agendas, cada profesional tiene su propio cupo y se respeta la
        // elegida (o se asigna una si pidió «cualquiera»). Sin agendas (modo
        // general) el centro tiene un solo cupo por horario, como antes.
        $staffId = asignarProfesionalReserva($db, $d['services'], $d['date'], $d['time_start'], $totalMin, $d['staff_id']);
        // Sin servicios, `$d['services']` va vacío y puede atender cualquier profesional con horario.

        // ── Crear o encontrar cliente (por teléfono) ─────────────
        // Un VIP ya viene identificado por api/book.php (teléfono + documento):
        // se usa su ficha aunque haya escrito el teléfono en otro formato.
        $clienteVipId = (int)($d['cliente_vip_id'] ?? 0);
        if ($clienteVipId > 0) {
            $clientId = $clienteVipId;
        } else {
            $buscarCliente = $db->prepare('SELECT id FROM clients WHERE phone = ? LIMIT 1');
            $buscarCliente->execute([$d['phone']]);
            $clientId = $buscarCliente->fetchColumn();
        }
        // El VIP no paga abono: su cita entra confirmada. Las demás esperan pago o al equipo.
        $estado = $clienteVipId > 0 ? 'confirmed' : 'pending';

        if (!$clientId) {
            $db->prepare('INSERT INTO clients (name, email, phone) VALUES (?, ?, ?)')
               ->execute([$d['name'], $d['email'] ?: null, $d['phone']]);
            $clientId = (int)$db->lastInsertId();
            verificarTopesReservaSinConfirmar($db, (int)$clientId);   // el tope por IP también rige para clientes nuevos
        } elseif ($clienteVipId > 0) {
            // La ficha del VIP la lleva el equipo: si otra persona usa sus datos,
            // no se le cambia el nombre ni el correo. Solo se completa el correo si faltaba.
            $db->prepare('UPDATE clients SET email = COALESCE(email, ?) WHERE id = ?')
               ->execute([$d['email'] ?: null, $clientId]);
        } else {
            // Quien reserva por la página no está autenticado: conocer un teléfono no le da
            // derecho a cambiar la ficha (nombre, correo) de quien ya es cliente. Solo se
            // completa el correo si faltaba, y nunca en fichas VIP (las lleva el equipo).
            if ($d['email'] !== '') {
                $db->prepare("UPDATE clients SET email = ? WHERE id = ? AND (email IS NULL OR email = '') AND is_vip = 0")
                   ->execute([$d['email'], $clientId]);
            }
            verificarTopesReservaSinConfirmar($db, (int)$clientId);
        }

        // ── Crear la cita ─────────────────────────────────────────
        $db->prepare(
            "INSERT INTO appointments
                (client_id, staff_id, date, time_start, time_end, total_duration, status, email_reminder, notes, other_service, ip_origen)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $clientId,
            $staffId,
            $d['date'],
            $d['time_start'] . ':00',
            $horaFin . ':00',
            $totalMin,
            $estado,
            $d['email_reminder'] ? 1 : 0,
            $d['note'] ?: null,
            $otroServicio !== '' ? $otroServicio : null,
            ipDeLaPeticion() ?: null,
        ]);
        $apptId = (int)$db->lastInsertId();

        // ── Registrar servicios de la cita ────────────────────────
        $insertarSvc = $db->prepare(
            'INSERT INTO appointment_services (appointment_id, service_id) VALUES (?, ?)'
        );
        foreach ($d['services'] as $svcId) {
            $insertarSvc->execute([$apptId, $svcId]);
        }

        $db->commit();

        return [
            'appointment_id' => $apptId,
            'client_id'      => (int)$clientId,
            'total_min'      => $totalMin,
            'total_price'    => $totalPrice,
            'es_valoracion'  => $esValoracion,
            'staff_id'       => $staffId,
            'time_end'       => $horaFin,
            'status'         => $estado,
        ];

    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    } finally {
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
    }
}

/**
 * IP de quien hace la petición (la que ve el servidor). '' en consola o desde el propio
 * equipo (127.0.0.1 / ::1): ahí no se aplican los topes por IP.
 */
function ipDeLaPeticion(): string {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if ($ip === '' || $ip === '127.0.0.1' || $ip === '::1') return '';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
}

/**
 * Topes de solicitudes sin confirmar (citas «pendiente» de hoy en adelante), contados en la
 * base y no en la sesión: por cliente y por IP. Las VIP no pasan por aquí (tienen su tope).
 * @throws RuntimeException con el mensaje para el cliente
 */
function verificarTopesReservaSinConfirmar(PDO $db, int $clienteId): void {
    $porCliente = $db->prepare("SELECT COUNT(*) FROM appointments WHERE client_id = ? AND status = 'pending' AND date >= CURDATE()");
    $porCliente->execute([$clienteId]);
    if ((int)$porCliente->fetchColumn() >= RESERVA_MAX_PENDIENTES_POR_TELEFONO) {
        throw new RuntimeException('Ya tienes ' . RESERVA_MAX_PENDIENTES_POR_TELEFONO . ' solicitudes de cita por confirmar. Espera a que el equipo las confirme o escríbenos.');
    }
    $ip = ipDeLaPeticion();
    if ($ip === '') return;
    $porIp = $db->prepare("SELECT COUNT(*) FROM appointments WHERE ip_origen = ? AND status = 'pending' AND date >= CURDATE()");
    $porIp->execute([$ip]);
    if ((int)$porIp->fetchColumn() >= RESERVA_MAX_PENDIENTES_POR_IP) {
        throw new RuntimeException('Hay demasiadas solicitudes de cita por confirmar desde tu conexión. Escríbenos y te ayudamos a agendar.');
    }
}

/**
 * Cancela una cita recién creada cuando el paso siguiente falla
 * (por ejemplo si no se pudo abrir el pago). Libera el cupo enseguida.
 */
function anularReservaPendiente(PDO $db, int $apptId): void {
    try {
        $db->prepare("UPDATE appointments SET status = 'cancelled' WHERE id = ? AND status = 'pending'")
           ->execute([$apptId]);
    } catch (Exception $e) {
        error_log('[Blue] No se pudo anular la reserva ' . $apptId . ': ' . $e->getMessage());
    }
}

// ══════════════════════════════════════════════════════════
//   ESTADO DE LA CITA — enlace privado y datos completos
// ══════════════════════════════════════════════════════════

/**
 * URL pública del sitio, sin barra final (la de los enlaces de los correos).
 * Se arma con el dominio por el que entró la petición SOLO si es uno de los del sitio
 * (config/negocio.php 'dominios_sitio'): el encabezado Host lo escribe quien hace la
 * petición, y sin esta lista podía hacer que un correo real apuntara a otro sitio.
 * Con otro dominio se usa el principal; sin petición (consola), la url_base.
 */
function urlPublicaBlue(): string {
    $host      = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $dominios  = array_map('strtolower', (array)(configNegocio()['dominios_sitio'] ?? []));
    $sinPuerto = (string)preg_replace('/:\d{1,5}$/', '', $host);

    if ($host !== '' && preg_match('/^[a-z0-9.\-]+(:\d{1,5})?$/', $host) && in_array($sinPuerto, $dominios, true)) {
        $esHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        return ($esHttps ? 'https://' : 'http://') . $host . '/Blue';
    }
    if ($host !== '' && $dominios) {
        // Llegó con un dominio ajeno: el principal, nunca el que mandó la petición.
        return 'https://' . $dominios[0] . '/Blue';
    }

    if (function_exists('urlBaseSitio')) {
        $configurada = urlBaseSitio();
        if ($configurada !== '') return $configurada;
    }
    return 'http://localhost/Blue';
}

/**
 * Token del enlace con el que el cliente consulta su cita.
 * Se crea la primera vez que se pide y queda guardado en `appointment_links`.
 */
function tokenEnlaceCita(PDO $db, int $citaId): string {
    $stmt = $db->prepare('SELECT token FROM appointment_links WHERE appointment_id = ? LIMIT 1');
    $stmt->execute([$citaId]);
    $token = $stmt->fetchColumn();
    if ($token) return (string)$token;

    $token = bin2hex(random_bytes(16));
    $db->prepare('INSERT INTO appointment_links (appointment_id, token) VALUES (?, ?)')
       ->execute([$citaId, $token]);
    return $token;
}

/** Enlace completo que se le comparte al cliente (WhatsApp, correo…). */
function urlEstadoCita(PDO $db, int $citaId): string {
    return urlPublicaBlue() . '/cita.php?id=' . $citaId . '&t=' . tokenEnlaceCita($db, $citaId);
}

/** ¿El token de la URL corresponde a esta cita? Comparación en tiempo constante. */
function tokenCitaEsValido(PDO $db, int $citaId, string $token): bool {
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) return false;
    $stmt = $db->prepare('SELECT token FROM appointment_links WHERE appointment_id = ? LIMIT 1');
    $stmt->execute([$citaId]);
    $guardado = $stmt->fetchColumn();
    return $guardado !== false && hash_equals((string)$guardado, $token);
}

/** Cita con su cliente y su profesional asignado. */
function citaConDetalle(PDO $db, int $citaId): ?array {
    $stmt = $db->prepare(
        'SELECT a.*,
                c.name  AS cliente_nombre, c.phone AS cliente_telefono, c.email AS cliente_correo,
                u.name  AS staff_nombre,   u.phone AS staff_telefono
           FROM appointments a
           JOIN clients c ON c.id = a.client_id
           LEFT JOIN users u ON u.id = a.staff_id
          WHERE a.id = ? LIMIT 1'
    );
    $stmt->execute([$citaId]);
    return $stmt->fetch() ?: null;
}

/** Servicios de la cita, con su precio y duración. */
function serviciosDeCita(PDO $db, int $citaId): array {
    $stmt = $db->prepare(
        'SELECT s.id, s.name, s.price, s.duration_min
           FROM appointment_services aps
           JOIN services s ON s.id = aps.service_id
          WHERE aps.appointment_id = ?
          ORDER BY s.name'
    );
    $stmt->execute([$citaId]);
    $servicios = $stmt->fetchAll();

    // «Otro servicio»: no está en el catálogo, así que se agrega como una fila
    // más (marcada con `otro`, sin precio) para que cada vista lo muestre igual.
    $otro = $db->prepare('SELECT other_service, total_duration FROM appointments WHERE id = ? LIMIT 1');
    $otro->execute([$citaId]);
    $fila = $otro->fetch();
    if ($fila && (string)$fila['other_service'] !== '') {
        $servicios[] = [
            'id'           => 0,
            'name'         => 'Otro servicio: ' . $fila['other_service'],
            'price'        => 0,
            'duration_min' => (int)$fila['total_duration'],
            'otro'         => true,
        ];
    }
    return $servicios;
}

/**
 * Pasos por los que avanza una cita, para dibujar la línea de tiempo.
 * Una cita cancelada no tiene línea: se muestra aparte.
 */
function pasosEstadoCita(string $estado): array {
    $orden = ['pending' => 0, 'confirmed' => 1, 'completed' => 2];
    $actual = $orden[$estado] ?? 0;
    $pasos  = [
        ['clave' => 'pending',   'label' => 'Solicitada', 'desc' => 'Recibimos tu reserva'],
        ['clave' => 'confirmed', 'label' => 'Confirmada', 'desc' => 'Tu horario está separado'],
        ['clave' => 'completed', 'label' => 'Completada', 'desc' => 'Servicio realizado'],
    ];
    foreach (array_keys($pasos) as $i) {
        $pasos[$i]['hecho']  = $i <  $actual;
        $pasos[$i]['activo'] = $i === $actual;
    }
    return $pasos;
}
