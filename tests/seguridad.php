<?php
// ============================================================
// Blue Therapy — Pruebas de las correcciones de la auditoría de seguridad
// ------------------------------------------------------------
// Uso, desde la raíz del proyecto y con Apache + MySQL encendidos:
//
//     php tests/seguridad.php
//
// Auditoría: ~/security-audit-skill/Blue/run-1 (skill security-audit de Cloudflare).
//   1. Sesiones: desactivar o degradar a un usuario corta su sesión abierta
//   2. Reservas: una reserva anónima no reescribe la ficha de un cliente
//   3. Tienda: un pedido anónimo no se apropia del correo de un cliente
//   4. Topes por teléfono e IP (stock y agenda) y horizonte de reserva
//   5. Wompi: un pago aprobado con otro monto o moneda no se aplica
//   6. Enlaces de correos: el Host de la petición no decide el dominio
//   7. Validación: fechas y horas imposibles se rechazan sin romper
//
// Crea datos ficticios y los borra al terminar.
// Solo corre por consola: la carpeta tests/ está bloqueada en .htaccess.
// ============================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/h-reservas.php';
require_once __DIR__ . '/../includes/h-agendas.php';
require_once __DIR__ . '/../includes/h-pagos.php';
require_once __DIR__ . '/../includes/h-pedidos.php';

$resultado = ['ok' => 0, 'falla' => 0, 'omitida' => 0];
$creado    = ['usuarios' => [], 'clientes' => [], 'citas' => [], 'pedidos' => [], 'productos' => []];
$BASE      = 'http://localhost/Blue';

function seccion(string $titulo): void {
    echo "\n\033[1m{$titulo}\033[0m\n" . str_repeat('─', 60) . "\n";
}

function comprobar(string $descripcion, bool $cumple, string $detalle = ''): bool {
    global $resultado;
    $resultado[$cumple ? 'ok' : 'falla']++;
    $marca = $cumple ? "\033[32m[OK]\033[0m   " : "\033[31m[FALLA]\033[0m";
    echo "  {$marca} {$descripcion}" . ($detalle !== '' ? "  \033[90m({$detalle})\033[0m" : '') . "\n";
    return $cumple;
}

function omitir(string $descripcion, string $motivo): void {
    global $resultado;
    $resultado['omitida']++;
    echo "  \033[33m[--]\033[0m    {$descripcion}  \033[90m({$motivo})\033[0m\n";
}

/** GET/POST con cookies, sin seguir redirecciones: [código, cuerpo, Location]. */
function pedir(string $url, string $cookies, ?string $cuerpo = null, array $cabeceras = []): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_COOKIEJAR => $cookies, CURLOPT_COOKIEFILE => $cookies,
        CURLOPT_HTTPHEADER => $cabeceras]);
    if ($cuerpo !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $cuerpo); }
    $todo   = (string)curl_exec($ch);
    $codigo = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $corte  = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(\S+)/mi', substr($todo, 0, $corte), $m);
    return [$codigo, substr($todo, $corte), $m[1] ?? ''];
}

function tokenDe(string $html, string $patron): string {
    return preg_match($patron, $html, $m) ? $m[1] : '';
}

function usuarioDePrueba(PDO $db, string $rol): array {
    global $creado;
    $correo = 'audit-seg-' . $rol . '-' . bin2hex(random_bytes(3)) . '@example.invalid';
    $db->prepare('INSERT INTO users (name, email, password, role, active) VALUES (?, ?, ?, ?, 1)')
       ->execute(['AUDIT seguridad ' . $rol, $correo, password_hash('Audit-1234', PASSWORD_DEFAULT), $rol]);
    $id = (int)$db->lastInsertId();
    $creado['usuarios'][] = $id;
    return ['id' => $id, 'email' => $correo];
}

function iniciarSesion(string $base, array $usuario): string {
    $cookies = tempnam(sys_get_temp_dir(), 'blue');
    [, $html] = pedir("{$base}/login.php", $cookies);
    $csrf = tokenDe($html, '/name="csrf_token" value="([^"]+)"/');
    pedir("{$base}/login.php", $cookies, http_build_query(['email' => $usuario['email'], 'password' => 'Audit-1234', 'csrf_token' => $csrf]));
    return $cookies;
}

function clienteDePrueba(PDO $db, array $campos): int {
    global $creado;
    $db->prepare('INSERT INTO clients (name, email, phone, document, is_vip) VALUES (?, ?, ?, ?, ?)')
       ->execute([$campos['name'], $campos['email'] ?? null, $campos['phone'], $campos['document'] ?? null, $campos['is_vip'] ?? 0]);
    $id = (int)$db->lastInsertId();
    $creado['clientes'][] = $id;
    return $id;
}

function telefonoDePrueba(): string {
    return '+57 390 ' . random_int(1000000, 9999999);
}

/** Una fecha lejana (lunes, dentro del horizonte de reserva) para no chocar con citas reales. */
function fechaLejana(int $semanas): string {
    return date('Y-m-d', strtotime('next monday +' . $semanas . ' weeks'));
}

/** Primer horario libre (fecha, inicio, fin) desde $desdeDias para esos servicios. */
function horarioLibre(PDO $db, int $duracion, int $desdeDias, array $servicios): array {
    for ($d = $desdeDias; $d < $desdeDias + 60; $d++) {
        $fecha = date('Y-m-d', strtotime("+{$d} days"));
        $ctx   = contextoAgenda($db, $fecha, $fecha, $servicios);
        for ($h = 6; ($h * 60 + $duracion) <= 22 * 60; $h++) {
            if (evaluarHorario($ctx, $fecha, $h * 60, $duracion)['estado'] === 'libre') {
                $ini = sprintf('%02d:00', $h);
                return [$fecha, $ini, date('H:i', strtotime($ini) + $duracion * 60)];
            }
        }
    }
    throw new RuntimeException('No se encontró un horario libre para las pruebas.');
}

function reservaOtroServicio(string $telefono, string $fecha, string $hora, array $extra = []): array {
    return validarDatosReserva(array_merge([
        'services' => [], 'otro_servicio' => 'AUDIT seguridad', 'date' => $fecha, 'time_start' => $hora,
        'time_end' => preg_match('/^\d{2}:\d{2}$/', $hora) && strtotime($hora) ? date('H:i', strtotime($hora) + 1800) : $hora,
        'name' => 'AUDIT seguridad reserva', 'phone' => $telefono, 'email' => '', 'note' => '', 'staff_id' => 0,
    ], $extra));
}

function limpiar(): void {
    global $creado;
    try {
        $db = getDB();
        $buscar   = $db->query("SELECT id FROM clients WHERE name LIKE 'AUDIT seguridad%' OR phone LIKE '+57 390 %'");
        $clientes = array_unique(array_merge($creado['clientes'], $buscar->fetchAll(PDO::FETCH_COLUMN)));
        foreach ($clientes as $cid) {
            foreach ($db->query('SELECT id FROM appointments WHERE client_id = ' . (int)$cid)->fetchAll(PDO::FETCH_COLUMN) as $aid) $creado['citas'][] = (int)$aid;
            foreach ($db->query('SELECT id FROM orders WHERE client_id = ' . (int)$cid)->fetchAll(PDO::FETCH_COLUMN) as $oid) $creado['pedidos'][] = (int)$oid;
        }
        foreach (array_unique($creado['citas']) as $id) {
            $db->prepare('DELETE FROM notifications WHERE appointment_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM finances WHERE appointment_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM appointments WHERE id = ?')->execute([$id]);
        }
        foreach (array_unique($creado['pedidos']) as $id) {
            $db->prepare('DELETE FROM finances WHERE description LIKE ?')->execute(["%pedido #{$id} %"]);
            $db->prepare('DELETE FROM notifications WHERE order_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM orders WHERE id = ?')->execute([$id]);
        }
        foreach ($clientes as $id) $db->prepare('DELETE FROM clients WHERE id = ?')->execute([$id]);
        foreach ($creado['productos'] as $id) $db->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
        foreach ($creado['usuarios'] as $id) {
            $db->prepare('DELETE FROM notifications WHERE user_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        }
        $db->exec("DELETE FROM login_throttle WHERE email LIKE 'audit-seg-%'");
    } catch (Throwable $e) {
        echo "\n\033[31mNo se pudieron borrar todos los datos de prueba: " . $e->getMessage() . "\033[0m\n";
    }
}
register_shutdown_function('limpiar');

$db = getDB();
$apache = @file_get_contents("{$BASE}/api/availability.php") !== false;

// ════════════════════════════════════════════════════════════
seccion('1. Sesiones: revocar el acceso corta la sesión abierta');
// ════════════════════════════════════════════════════════════
if (!$apache) {
    omitir('Sesiones por HTTP', 'Apache no responde');
} else {
    $staff  = usuarioDePrueba($db, 'staff');
    $cStaff = iniciarSesion($BASE, $staff);
    [$c] = pedir("{$BASE}/staff/index.php", $cStaff);
    comprobar('Un staff activo entra a su panel', $c === 200, "HTTP {$c}");
    $db->prepare('UPDATE users SET active = 1 - active WHERE id = ?')->execute([$staff['id']]);   // como staff_toggle
    [$c, , $a] = pedir("{$BASE}/staff/index.php", $cStaff);
    comprobar('Al desactivarlo, su sesión abierta ya no entra', $c === 302 && str_contains($a, 'login.php'), "HTTP {$c} → {$a}");
    $db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$staff['id']]);
    [$c] = pedir("{$BASE}/staff/index.php", $cStaff);
    comprobar('Y esa sesión quedó destruida (reactivarlo no la revive)', $c === 302, "HTTP {$c}");

    $admin  = usuarioDePrueba($db, 'admin');
    $cAdmin = iniciarSesion($BASE, $admin);
    [$c] = pedir("{$BASE}/admin/clients.php", $cAdmin);
    comprobar('Un admin activo entra al panel de admin', $c === 200, "HTTP {$c}");
    $db->prepare("UPDATE users SET role = 'staff' WHERE id = ?")->execute([$admin['id']]);       // como staff_save
    [$c, , $a] = pedir("{$BASE}/admin/clients.php", $cAdmin);
    comprobar('Al degradarlo a staff, su sesión pierde el panel de admin', $c === 302 && !str_contains($a, '/admin/'), "HTTP {$c} → {$a}");
    [$c] = pedir("{$BASE}/staff/index.php", $cAdmin);
    comprobar('Pero conserva lo que su nuevo rol permite (panel de staff)', $c === 200, "HTTP {$c}");
}

// ════════════════════════════════════════════════════════════
seccion('2. Reservas: no se reescribe la ficha de un cliente');
// ════════════════════════════════════════════════════════════
$telVip = telefonoDePrueba();
$idVip  = clienteDePrueba($db, ['name' => 'AUDIT seguridad VIP', 'email' => 'vip@example.invalid', 'phone' => $telVip, 'document' => '9' . random_int(100000000, 999999999), 'is_vip' => 1]);
$r = crearReservaPendiente($db, reservaOtroServicio($telVip, fechaLejana(10), '10:00', ['name' => 'Atacante', 'email' => 'atacante@example.invalid'])['datos']);
$creado['citas'][] = $r['appointment_id'];
$ficha = $db->query("SELECT name, email FROM clients WHERE id = {$idVip}")->fetch();
comprobar('Una reserva anónima con el teléfono de un VIP no le cambia el nombre ni el correo',
    $ficha['name'] === 'AUDIT seguridad VIP' && $ficha['email'] === 'vip@example.invalid', $ficha['name'] . ' · ' . $ficha['email']);

$telNormal = telefonoDePrueba();
$idNormal  = clienteDePrueba($db, ['name' => 'AUDIT seguridad normal', 'email' => 'normal@example.invalid', 'phone' => $telNormal]);
$r = crearReservaPendiente($db, reservaOtroServicio($telNormal, fechaLejana(10), '11:00', ['name' => 'Otro nombre', 'email' => 'otro@example.invalid'])['datos']);
$creado['citas'][] = $r['appointment_id'];
$ficha = $db->query("SELECT name, email FROM clients WHERE id = {$idNormal}")->fetch();
comprobar('Tampoco a un cliente normal', $ficha['name'] === 'AUDIT seguridad normal' && $ficha['email'] === 'normal@example.invalid');

$telSinCorreo = telefonoDePrueba();
$idSinCorreo  = clienteDePrueba($db, ['name' => 'AUDIT seguridad sin correo', 'phone' => $telSinCorreo]);
$r = crearReservaPendiente($db, reservaOtroServicio($telSinCorreo, fechaLejana(10), '12:00', ['email' => 'nuevo@example.invalid'])['datos']);
$creado['citas'][] = $r['appointment_id'];
comprobar('A un cliente sin correo (no VIP) sí se le completa el correo',
    $db->query("SELECT email FROM clients WHERE id = {$idSinCorreo}")->fetchColumn() === 'nuevo@example.invalid');

// ════════════════════════════════════════════════════════════
seccion('3. Tienda: el correo de cada pedido va en el pedido');
// ════════════════════════════════════════════════════════════
$db->prepare('INSERT INTO products (name, price, stock, active) VALUES (?, ?, ?, 1)')->execute(['AUDIT seguridad producto', 10000, 50]);
$producto = (int)$db->lastInsertId();
$creado['productos'][] = $producto;
$pedidoDe = function (string $telefono, string $correo) use ($db, $producto, &$creado): int {
    $v = validarDatosPedido(['items' => [['id' => $producto, 'qty' => 1]], 'name' => 'AUDIT seguridad pedido', 'phone' => $telefono,
        'email' => $correo, 'note' => '', 'email_reminder' => $correo !== '']);
    $id = crearPedido($db, $v['datos'])['order_id'];
    $creado['pedidos'][] = $id;
    return $id;
};
$telVictima = telefonoDePrueba();
$idVictima  = clienteDePrueba($db, ['name' => 'AUDIT seguridad víctima', 'phone' => $telVictima]);
$pedidoDe($telVictima, 'atacante@example.invalid');
comprobar('Un pedido anónimo no escribe su correo en la ficha de un cliente existente',
    $db->query("SELECT email FROM clients WHERE id = {$idVictima}")->fetchColumn() === null);
$suyo   = $pedidoDe($telVictima, 'victima@example.invalid');
$pedido = pedidoPorId($db, $suyo);
comprobar('El pedido guarda el correo que se escribió en él', ($pedido['contact_email'] ?? null) === 'victima@example.invalid');
comprobar('Los avisos de ese pedido van a ese correo, no a otro', correoAvisoPedido($pedido) === 'victima@example.invalid', (string)correoAvisoPedido($pedido));

// ════════════════════════════════════════════════════════════
seccion('4. Topes por teléfono e IP');
// ════════════════════════════════════════════════════════════
$telTope = telefonoDePrueba();
for ($i = 0; $i < PEDIDO_MAX_ABIERTOS_POR_TELEFONO; $i++) $pedidoDe($telTope, '');
$rechazado = false;
try { $pedidoDe($telTope, ''); } catch (RuntimeException $e) { $rechazado = true; }
comprobar('Con ' . PEDIDO_MAX_ABIERTOS_POR_TELEFONO . ' pedidos por pagar, el mismo teléfono no puede abrir otro', $rechazado);

$_SERVER['REMOTE_ADDR'] = '203.0.113.' . random_int(10, 250);
for ($i = 0; $i < PEDIDO_MAX_ABIERTOS_POR_IP; $i++) $pedidoDe(telefonoDePrueba(), '');
$rechazado = false;
try { $pedidoDe(telefonoDePrueba(), ''); } catch (RuntimeException $e) { $rechazado = true; }
comprobar('Con ' . PEDIDO_MAX_ABIERTOS_POR_IP . ' pedidos por pagar desde una IP, esa IP no abre otro', $rechazado);

$telAgenda = telefonoDePrueba();
for ($i = 0; $i < RESERVA_MAX_PENDIENTES_POR_TELEFONO; $i++) {
    $r = crearReservaPendiente($db, reservaOtroServicio($telAgenda, fechaLejana(11), sprintf('%02d:00', 9 + $i))['datos']);
    $creado['citas'][] = $r['appointment_id'];
}
$rechazado = false;
try { crearReservaPendiente($db, reservaOtroServicio($telAgenda, fechaLejana(11), '15:00')['datos']); } catch (RuntimeException $e) { $rechazado = true; }
comprobar('Con ' . RESERVA_MAX_PENDIENTES_POR_TELEFONO . ' solicitudes pendientes, el mismo teléfono no aparta otro horario', $rechazado);

$_SERVER['REMOTE_ADDR'] = '198.51.100.' . random_int(10, 250);
for ($i = 0; $i < RESERVA_MAX_PENDIENTES_POR_IP; $i++) {
    $r = crearReservaPendiente($db, reservaOtroServicio(telefonoDePrueba(), fechaLejana(12), sprintf('%02d:00', 9 + $i))['datos']);
    $creado['citas'][] = $r['appointment_id'];
}
$rechazado = false;
try { crearReservaPendiente($db, reservaOtroServicio(telefonoDePrueba(), fechaLejana(12), '16:00')['datos']); } catch (RuntimeException $e) { $rechazado = true; }
comprobar('Con ' . RESERVA_MAX_PENDIENTES_POR_IP . ' solicitudes pendientes desde una IP, esa IP no aparta otro horario', $rechazado);
unset($_SERVER['REMOTE_ADDR']);

$lejos = reservaOtroServicio(telefonoDePrueba(), date('Y-m-d', strtotime('+' . (RESERVA_MAX_DIAS_ADELANTE + 5) . ' days')), '10:00');
comprobar('No se puede reservar a más de ' . RESERVA_MAX_DIAS_ADELANTE . ' días', (bool)$lejos['errores']);

// ════════════════════════════════════════════════════════════
seccion('5. Wompi: monto y moneda deben coincidir');
// ════════════════════════════════════════════════════════════
$servicio = $db->query('SELECT id, duration_min FROM services WHERE active = 1 AND is_assessment = 0 AND price > 0 ORDER BY id LIMIT 1')->fetch();
if (!$servicio) {
    omitir('Pagos de abono', 'no hay servicios activos con precio');
} else {
    $citaPagada = function (float $abono) use ($db, $servicio, &$creado): array {
        [$fecha, $ini, $fin] = horarioLibre($db, max(30, (int)$servicio['duration_min']), 70, [(int)$servicio['id']]);
        $v = validarDatosReserva(['services' => [(int)$servicio['id']], 'date' => $fecha, 'time_start' => $ini,
            'time_end' => $fin, 'name' => 'AUDIT seguridad pago', 'phone' => telefonoDePrueba(), 'email' => '', 'note' => '', 'staff_id' => 0]);
        $r = crearReservaPendiente($db, $v['datos']);
        $creado['citas'][] = $r['appointment_id'];
        $ref = 'AUDITSEG-' . bin2hex(random_bytes(4));
        $db->prepare("INSERT INTO payments (appointment_id, kind, environment, reference, amount, currency, status, expires_at)
                      VALUES (?, 'deposit', 'test', ?, ?, 'COP', 'pending', DATE_ADD(NOW(), INTERVAL 20 MINUTE))")
           ->execute([$r['appointment_id'], $ref, $abono]);
        return buscarPagoPorReferencia($db, $ref);
    };
    $pago = $citaPagada(50000);
    $res  = aplicarResultadoPago($db, $pago, ['id' => 'AUDIT-tx1', 'status' => 'APPROVED', 'reference' => $pago['reference'], 'amount_in_cents' => 150000, 'currency' => 'USD']);
    $cita = $db->query('SELECT status FROM appointments WHERE id = ' . (int)$pago['appointment_id'])->fetchColumn();
    comprobar('Un APPROVED con otro monto y otra moneda no confirma la cita', $res['aplicado'] === false && $cita === 'pending', 'aplicado=' . var_export($res['aplicado'], true) . " cita={$cita}");
    comprobar('Y no registra ningún ingreso', (int)$db->query('SELECT COUNT(*) FROM finances WHERE appointment_id = ' . (int)$pago['appointment_id'])->fetchColumn() === 0);

    $pago = $citaPagada(50000);
    $res  = aplicarResultadoPago($db, $pago, ['id' => 'AUDIT-tx2', 'status' => 'APPROVED', 'reference' => $pago['reference'], 'amount_in_cents' => 5000000, 'currency' => 'USD']);
    comprobar('El monto exacto pero en otra moneda tampoco se aplica', $res['aplicado'] === false);

    $pago = $citaPagada(50000);
    $res  = aplicarResultadoPago($db, $pago, ['id' => 'AUDIT-tx3', 'status' => 'APPROVED', 'reference' => $pago['reference'], 'amount_in_cents' => 5000000, 'currency' => 'COP']);
    comprobar('Con el monto y la moneda correctos sí se confirma', $res['aplicado'] === true
        && $db->query('SELECT status FROM appointments WHERE id = ' . (int)$pago['appointment_id'])->fetchColumn() === 'confirmed');
}

$idPago = $pedidoDe(telefonoDePrueba(), '');
$total  = (float)pedidoPorId($db, $idPago)['total'];
$refP   = 'PED-AUDITSEG-' . bin2hex(random_bytes(4));
$db->prepare("INSERT INTO order_payments (order_id, environment, reference, amount, currency, status, expires_at)
              VALUES (?, 'test', ?, ?, 'COP', 'pending', DATE_ADD(NOW(), INTERVAL 20 MINUTE))")->execute([$idPago, $refP, $total]);
$res = aplicarResultadoPedido($db, buscarPagoPedidoPorReferencia($db, $refP), ['id' => 'AUDIT-tx4', 'status' => 'APPROVED', 'reference' => $refP, 'amount_in_cents' => 100, 'currency' => 'COP']);
comprobar('Un pedido no queda pagado con un monto menor', $res['aplicado'] === false && pedidoPorId($db, $idPago)['status'] === 'pending_payment');

// ════════════════════════════════════════════════════════════
seccion('6. Enlaces de los correos');
// ════════════════════════════════════════════════════════════
$_SERVER['HTTP_HOST'] = 'evil.test';
comprobar('Un Host ajeno no decide el dominio de los enlaces', !str_contains(urlPublicaBlue(), 'evil.test'), urlPublicaBlue());
$_SERVER['HTTP_HOST'] = 'bluetherapy.com.co';
$_SERVER['HTTPS']     = 'on';
comprobar('El dominio propio sí se usa', urlPublicaBlue() === 'https://bluetherapy.com.co/Blue', urlPublicaBlue());
$_SERVER['HTTP_HOST'] = 'localhost';
unset($_SERVER['HTTPS']);
comprobar('En el equipo local se sigue usando localhost', urlPublicaBlue() === 'http://localhost/Blue', urlPublicaBlue());
unset($_SERVER['HTTP_HOST']);

// ════════════════════════════════════════════════════════════
seccion('7. Validación de fechas y servicios');
// ════════════════════════════════════════════════════════════
foreach ([['2027-13-45', '10:00'], ['2027-02-30', '10:00'], [fechaLejana(10), '99:99'], [fechaLejana(10), '24:30']] as [$f, $h]) {
    try {
        $v = reservaOtroServicio(telefonoDePrueba(), $f, $h);
        comprobar("«{$f} {$h}» se rechaza sin romper", (bool)$v['errores']);
    } catch (Throwable $e) {
        comprobar("«{$f} {$h}» se rechaza sin romper", false, get_class($e));
    }
}
try {
    $v = validarDatosReserva(['services' => 'texto', 'otro_servicio' => '', 'date' => fechaLejana(10), 'time_start' => '10:00', 'time_end' => '10:30', 'name' => 'X', 'phone' => '300']);
    comprobar('«services» que no es una lista se rechaza sin romper', (bool)$v['errores']);
} catch (Throwable $e) {
    comprobar('«services» que no es una lista se rechaza sin romper', false, get_class($e));
}

echo "\n" . str_repeat('═', 60) . "\n";
printf("Resultado: \033[32m%d correctas\033[0m · \033[31m%d fallas\033[0m · \033[33m%d omitidas\033[0m\n",
    $resultado['ok'], $resultado['falla'], $resultado['omitida']);
exit($resultado['falla'] > 0 ? 1 : 0);
