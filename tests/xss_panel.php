<?php
// ============================================================
// Blue Therapy — Datos del cliente en los botones del panel
// ------------------------------------------------------------
// Uso, desde la raíz del proyecto y con Apache + MySQL encendidos:
//
//     php tests/xss_panel.php
//
// El nombre lo escribe cualquiera en la reserva en línea: en Citas (admin y
// profesional) debe llegar como dato, nunca como HTML ni como JavaScript.
// Crea sus propios datos y los borra al terminar.
// ============================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/h-reservas.php';

$resultado = ['ok' => 0, 'falla' => 0];
$creado    = ['usuarios' => [], 'cita' => 0, 'cliente' => 0];
$sello     = bin2hex(random_bytes(3));
$nombre    = "Zz{$sello} x' onmouseover=alert(1) y=' &quot;+alert(2)+&quot; <b>";

function comprobar(string $descripcion, bool $cumple, string $detalle = ''): void {
    global $resultado;
    $resultado[$cumple ? 'ok' : 'falla']++;
    $marca = $cumple ? "\033[32m[OK]\033[0m   " : "\033[31m[FALLA]\033[0m";
    echo "  {$marca} {$descripcion}" . ($detalle !== '' ? "  \033[90m({$detalle})\033[0m" : '') . "\n";
}

function http(string $url, string $cookies, ?array $post = null): string {
    $ch = curl_init($url);
    $o  = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_COOKIEJAR => $cookies, CURLOPT_COOKIEFILE => $cookies];
    if ($post !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($post); }
    curl_setopt_array($ch, $o);
    $cuerpo = (string)curl_exec($ch);
    curl_close($ch);
    return $cuerpo;
}

function sesion(PDO $db, string $base, string $rol): array {
    global $creado, $sello;
    $clave  = bin2hex(random_bytes(8));
    $correo = "xss.{$rol}.{$sello}@blue.test";
    $db->prepare('INSERT INTO users (name, email, password, role, active) VALUES (?, ?, ?, ?, 1)')
       ->execute(["Prueba XSS {$rol}", $correo, password_hash($clave, PASSWORD_DEFAULT), $rol]);
    $creado['usuarios'][] = $id = (int)$db->lastInsertId();

    $cookies = tempnam(sys_get_temp_dir(), 'blue');
    preg_match('/name="csrf_token"\s+value="([^"]+)"/', http("{$base}/login.php", $cookies), $m);
    http("{$base}/login.php", $cookies, ['email' => $correo, 'password' => $clave, 'csrf_token' => $m[1] ?? '']);
    return [$id, $cookies];
}

/** El objeto que recibe un botón onclick="funcion({...})", ya decodificado como lo haría el navegador. */
function datosDeBoton(string $html, string $funcion, string $buscado): ?array {
    preg_match_all('/onclick="' . $funcion . '\(([^"]*)\)"/', $html, $m);
    foreach ($m[1] as $crudo) {
        $datos = json_decode(html_entity_decode($crudo, ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
        if (is_array($datos) && str_contains((string)json_encode($datos), $buscado)) return $datos;
    }
    return null;
}

register_shutdown_function(function () {
    global $creado;
    $db = getDB();
    if ($creado['cita'])    $db->prepare('DELETE FROM appointments WHERE id = ?')->execute([$creado['cita']]);
    if ($creado['cliente']) $db->prepare('DELETE FROM clients WHERE id = ?')->execute([$creado['cliente']]);
    foreach ($creado['usuarios'] as $id) {
        $db->prepare('DELETE FROM login_throttle WHERE email IN (SELECT email FROM users WHERE id = ?)')->execute([$id]);
        $db->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    }
});

echo "\033[1mBlue Therapy — datos del cliente en los botones del panel\033[0m\n";
$db   = getDB();
$base = urlPublicaBlue();
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--base=')) $base = rtrim(substr($arg, 7), '/');
}

[$admin, $cookiesAdmin] = sesion($db, $base, 'admin');
[$staff, $cookiesStaff] = sesion($db, $base, 'staff');

$db->prepare('INSERT INTO clients (name, phone) VALUES (?, ?)')->execute([$nombre, '+57 397 ' . random_int(1000000, 9999999)]);
$creado['cliente'] = (int)$db->lastInsertId();
$db->prepare("INSERT INTO appointments (client_id, staff_id, date, time_start, time_end, status, notes)
              VALUES (?, ?, '2031-04-01', '09:00:00', '10:00:00', 'pending', ?)")
   ->execute([$creado['cliente'], $staff, $nombre]);
$creado['cita'] = (int)$db->lastInsertId();

$panel = http("{$base}/admin/appointments.php?q=Zz{$sello}", $cookiesAdmin);
comprobar('La cita de prueba aparece en Citas', str_contains($panel, "Zz{$sello}"));
comprobar('El nombre no abre atributos HTML nuevos', !str_contains($panel, "x' onmouseover"));
foreach (['openConfirm' => 'client', 'openDetail' => 'client', 'openEditarCita' => 'notes'] as $funcion => $campo) {
    $datos = datosDeBoton($panel, $funcion, $sello);
    comprobar("Admin: «{$funcion}» recibe el texto tal cual, como dato", ($datos[$campo] ?? null) === $nombre);
}

$clientes = http("{$base}/admin/clients.php?q=Zz{$sello}", $cookiesAdmin);
comprobar('Clientes: el nombre no abre atributos HTML nuevos', str_contains($clientes, "Zz{$sello}") && !str_contains($clientes, "x' onmouseover"));
foreach (['openFicha', 'editClient'] as $funcion) {
    $datos = datosDeBoton($clientes, $funcion, $sello);
    comprobar("Clientes: «{$funcion}» recibe el nombre como dato", ($datos['name'] ?? null) === $nombre);
}

$mis = http("{$base}/staff/citas.php", $cookiesStaff);
comprobar('Profesional: el nombre no abre atributos HTML nuevos', str_contains($mis, "Zz{$sello}") && !str_contains($mis, "x' onmouseover"));
$datos = datosDeBoton($mis, 'openEditarCita', $sello);
comprobar('Profesional: «openEditarCita» recibe el texto como dato', ($datos['notes'] ?? null) === $nombre);

printf("\n  %d correctas · %d fallas\n", $resultado['ok'], $resultado['falla']);
exit($resultado['falla'] > 0 ? 1 : 0);
