<?php
// ============================================================
// Blue Therapy — Pruebas de los paneles: periodos, listas y marca
// ------------------------------------------------------------
// Uso, desde la raíz del proyecto y con Apache + MySQL encendidos:
//
//     php tests/panel.php
//
// Crea sus propios datos, guarda y restaura los ajustes, y lo borra todo al terminar.
// ============================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/h-negocio.php';
require_once __DIR__ . '/../includes/h-ajustes.php';
require_once __DIR__ . '/../includes/h-graficas.php';
require_once __DIR__ . '/../includes/h-reservas.php';
require_once __DIR__ . '/../includes/h-correo.php';

$resultado = ['ok' => 0, 'falla' => 0, 'omitida' => 0];
$creado    = ['usuarios' => [], 'cliente' => 0, 'citas' => []];
$sello     = bin2hex(random_bytes(3));

function seccion(string $titulo): void {
    echo "\n\033[1m{$titulo}\033[0m\n" . str_repeat('─', 60) . "\n";
}
function comprobar(string $descripcion, bool $cumple, string $detalle = ''): void {
    global $resultado;
    $resultado[$cumple ? 'ok' : 'falla']++;
    $marca = $cumple ? "\033[32m[OK]\033[0m   " : "\033[31m[FALLA]\033[0m";
    echo "  {$marca} {$descripcion}" . ($detalle !== '' ? "  \033[90m({$detalle})\033[0m" : '') . "\n";
}

$db    = getDB();
$copia = $db->query('SELECT * FROM settings')->fetchAll();

register_shutdown_function(function () use ($copia) {
    global $creado;
    $db = getDB();
    $db->exec('DELETE FROM settings');
    $nueva = $db->prepare('INSERT INTO settings (clave, valor, updated_by, updated_at) VALUES (?, ?, ?, ?)');
    foreach ($copia as $f) $nueva->execute([$f['clave'], $f['valor'], $f['updated_by'], $f['updated_at']]);
    foreach ($creado['citas'] as $id) $db->prepare('DELETE FROM appointments WHERE id = ?')->execute([$id]);
    if ($creado['cliente']) $db->prepare('DELETE FROM clients WHERE id = ?')->execute([$creado['cliente']]);
    foreach ($creado['usuarios'] as $id) {
        $db->prepare('DELETE FROM login_throttle WHERE email IN (SELECT email FROM users WHERE id = ?)')->execute([$id]);
        $db->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    }
});

echo "\033[1mBlue Therapy — pruebas de los paneles\033[0m\n";

// ── 1. Contra qué se compara un periodo ───────────────────
seccion('1. Periodo anterior y piezas del tablero');
$p = fn(string $d, string $h) => implode(' ', periodoAnterior($d, $h));
comprobar('Lo que va del mes se compara con el mismo tramo del mes pasado', $p('2026-11-01', '2026-11-29') === '2026-10-01 2026-10-29', $p('2026-11-01', '2026-11-29'));
comprobar('Los primeros días no se comparan contra fin de mes', $p('2026-11-01', '2026-11-05') === '2026-10-01 2026-10-05');
comprobar('Un mes completo se compara con el mes completo anterior', $p('2026-10-01', '2026-10-31') === '2026-09-01 2026-09-30', $p('2026-10-01', '2026-10-31'));
comprobar('El fin de un mes corto toma el mes anterior entero', $p('2026-02-01', '2026-02-28') === '2026-01-01 2026-01-31');
comprobar('El 30 de marzo no se desborda en febrero', $p('2026-03-01', '2026-03-30') === '2026-02-01 2026-02-28');
comprobar('Un rango libre usa los mismos días justo antes', $p('2026-11-10', '2026-11-19') === '2026-10-31 2026-11-09', $p('2026-11-10', '2026-11-19'));
comprobar('Sin base de comparación no se inventa un porcentaje', textoVariacion(100, 0, 'octubre') === '');
comprobar('El balance negativo lleva el signo delante', dinero(-58000) === '−$58.000');
comprobar('La paginación larga se resume', substr_count(paginacionCorta(7, 20, fn($n) => "?p=$n"), 'class="salto"') === 2
    && paginacionCorta(1, 1, fn($n) => '') === '');

// ── 2. Marca configurable ─────────────────────────────────
seccion('2. Datos del negocio en todas partes');
$base = ['nombre' => "Spa Zz{$sello}", 'telefono' => '300 123 4567', 'correo' => 'hola@spa.test',
         'direccion' => 'Calle 1', 'horario' => 'Lun a Vie', 'instagram' => '', 'facebook' => '', 'tiktok' => ''];
comprobar('Se guarda un celular sin indicativo', guardarAjustes($db, 'negocio', $base, 1)['ok']);
comprobar('El enlace de WhatsApp agrega el indicativo', telefonoNegocioDigitos() === '573001234567', telefonoNegocioDigitos());
$correo = plantillaCorreo('Prueba', '<p>Hola</p>');
comprobar('Los correos usan el nombre configurado', str_contains($correo, "Spa Zz{$sello}") && !str_contains($correo, 'Therapy'));

// ── 3. Por HTTP ───────────────────────────────────────────
seccion('3. Por HTTP');
function http(string $url, string $cookies, ?array $post = null): array {
    $ch = curl_init($url);
    $o  = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_COOKIEJAR => $cookies, CURLOPT_COOKIEFILE => $cookies];
    if ($post !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($post); }
    curl_setopt_array($ch, $o);
    $cuerpo = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $cuerpo];
}
function sesion(PDO $db, string $base, string $rol): array {
    global $creado, $sello;
    $clave  = bin2hex(random_bytes(8));
    $correo = "panel.{$rol}.{$sello}@blue.test";
    $db->prepare('INSERT INTO users (name, email, password, role, active) VALUES (?, ?, ?, ?, 1)')
       ->execute(["Prueba Panel {$rol}", $correo, password_hash($clave, PASSWORD_DEFAULT), $rol]);
    $creado['usuarios'][] = $id = (int)$db->lastInsertId();
    $cookies = tempnam(sys_get_temp_dir(), 'blue');
    [, $html] = http("{$base}/login.php", $cookies);
    preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m);
    http("{$base}/login.php", $cookies, ['email' => $correo, 'password' => $clave, 'csrf_token' => $m[1] ?? '']);
    return [$id, $cookies];
}
function limpia(array $respuesta): bool {
    [$codigo, $html] = $respuesta;
    return $codigo === 200 && str_contains($html, '</html>') && !preg_match('/(Fatal error|Warning|Notice|Deprecated)<\/b>/', $html);
}

$url = urlPublicaBlue();
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--base=')) $url = rtrim(substr($arg, 7), '/');
}
if (http("{$url}/login.php", tempnam(sys_get_temp_dir(), 'blue'))[0] === 0) {
    $resultado['omitida']++;
    echo "  Apache no responde: se omiten las pruebas por HTTP\n";
} else {
    foreach (['booking.php', 'login.php', 'pedido.php'] as $pagina) {   // tienda.php ya solo redirige a la portada
        [, $html] = http("{$url}/{$pagina}", tempnam(sys_get_temp_dir(), 'blue'));
        comprobar("«{$pagina}» usa el nombre configurado", str_contains($html, "Spa Zz{$sello}") && !str_contains($html, 'Blue Therapy'));
    }

    [$staff, $cs] = sesion($db, $url, 'staff');
    [$admin, $ca] = sesion($db, $url, 'admin');
    $db->prepare('INSERT INTO clients (name, phone) VALUES (?, ?)')->execute(["Cliente Zz{$sello}", '300 999 8877']);
    $creado['cliente'] = (int)$db->lastInsertId();
    $cita = function (string $fecha, string $estado, string $hora) use ($db, $staff, &$creado): int {
        $db->prepare('INSERT INTO appointments (client_id, staff_id, date, time_start, time_end, status) VALUES (?, ?, ?, ?, ?, ?)')
           ->execute([$creado['cliente'], $staff, $fecha, "$hora:00:00", "$hora:30:00", $estado]);
        return $creado['citas'][] = (int)$db->lastInsertId();
    };
    $sinCerrar = $cita(date('Y-m-d', strtotime('-2 day')), 'confirmed', '08');
    $cerrada   = $cita(date('Y-m-d', strtotime('-3 day')), 'completed', '09');
    $futura    = $cita(date('Y-m-d', strtotime('+3 day')), 'confirmed', '10');
    $enlace    = fn(string $html, int $id) => str_contains($html, "/Blue/cita.php?id={$id}\"");

    $proximas = http("{$url}/staff/citas.php", $cs);
    comprobar('«Próximas» incluye las pasadas sin cerrar y las marca', limpia($proximas) && $enlace($proximas[1], $sinCerrar)
        && $enlace($proximas[1], $futura) && !$enlace($proximas[1], $cerrada) && str_contains($proximas[1], 'Sin cerrar'));
    $historial = http("{$url}/staff/citas.php?vista=historial", $cs);
    comprobar('«Historial» solo lo ya resuelto', $enlace($historial[1], $cerrada) && !$enlace($historial[1], $sinCerrar));
    $tablero = http("{$url}/staff/index.php", $cs);
    comprobar('El tablero avisa de las citas sin cerrar', limpia($tablero) && str_contains($tablero[1], 'sin cerrar'));
    comprobar('Parámetros raros no rompen la lista', limpia(http("{$url}/staff/citas.php?page=999&vista[]=x&status[]=y", $cs)));

    foreach (['date_from=2026-13-01', 'date_from=2026-02-30&date_to=abc', 'date_from[]=x'] as $malo) {
        $r = http("{$url}/admin/finances.php?{$malo}", $ca);
        comprobar("Finanzas aguanta una fecha imposible ({$malo})", limpia($r), "HTTP {$r[0]}");
    }
    comprobar('El tablero del administrador carga', limpia(http("{$url}/admin/index.php", $ca)));
}

seccion('Resumen');
printf("  %d correctas · %d fallas · %d omitidas\n", $resultado['ok'], $resultado['falla'], $resultado['omitida']);
exit($resultado['falla'] > 0 ? 1 : 0);
