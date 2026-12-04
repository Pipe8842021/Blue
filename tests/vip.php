<?php
// ============================================================
// Blue Therapy — Pruebas de clientes VIP
// ------------------------------------------------------------
// Uso, desde la raíz del proyecto y con Apache + MySQL encendidos:
//
//     php tests/vip.php
//
//   1. Documento: formato, normalización y teléfonos equivalentes
//   2. Marcar / desmarcar VIP: requiere documento (único) que solo llena el admin
//   3. Reserva VIP: entra confirmada y con el cliente correcto
//   4. Por HTTP: sin abono y confirmada; documento errado o ajeno = rechazo
//
// Crea clientes y citas de prueba y los borra al terminar.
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
require_once __DIR__ . '/../includes/h-vip.php';

$resultado = ['ok' => 0, 'falla' => 0, 'omitida' => 0];
$creado    = ['telefonos' => [], 'citas' => []];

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

/** Celular de prueba sin indicativo: «396 1234567». */
function telefonoDePrueba(): string {
    global $creado;
    $tel = '396 ' . random_int(1000000, 9999999);
    $creado['telefonos'][] = $tel;
    return $tel;
}

function clienteDePrueba(PDO $db, string $telefono): int {
    $db->prepare('INSERT INTO clients (name, phone) VALUES (?, ?)')->execute(['Prueba VIP', $telefono]);
    return (int)$db->lastInsertId();
}

function horarioLibre(PDO $db, int $duracion, int $desdeDias, array $servicios = []): array {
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

function http(string $url, array $opciones = []): array {
    $ch = curl_init($url);
    $o  = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $opciones['cabeceras'] ?? []];
    if (!empty($opciones['cookies'])) { $o[CURLOPT_COOKIEJAR] = $opciones['cookies']; $o[CURLOPT_COOKIEFILE] = $opciones['cookies']; }
    if (array_key_exists('cuerpo', $opciones)) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = $opciones['cuerpo']; }
    curl_setopt_array($ch, $o);
    $cuerpo = curl_exec($ch);
    $codigo = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$codigo, (string)$cuerpo];
}

/** Sesión nueva del wizard: cookies + token CSRF + HTML de booking.php. */
function sesionDeReserva(string $base): array {
    $cookies = tempnam(sys_get_temp_dir(), 'blue');
    [, $html] = http("{$base}/booking.php", ['cookies' => $cookies]);
    preg_match('/name="csrf-token" content="([^"]+)"/', $html, $m);
    return [$cookies, $m[1] ?? '', $html];
}

function reservarPorHttp(string $base, array $cuerpo): array {
    global $creado;
    [$cookies, $csrf] = sesionDeReserva($base);
    [$codigo, $resp] = http("{$base}/api/book.php", ['cookies' => $cookies,
        'cabeceras' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf], 'cuerpo' => json_encode($cuerpo)]);
    $datos = json_decode($resp, true) ?: [];
    if (!empty($datos['appointment_id'])) $creado['citas'][] = (int)$datos['appointment_id'];
    return [$codigo, $datos];
}

function limpiar(): void {
    global $creado;
    try {
        $db = getDB();
        foreach (array_unique($creado['telefonos']) as $tel) {
            $ids = $db->prepare('SELECT a.id FROM appointments a JOIN clients c ON c.id = a.client_id WHERE c.phone = ?');
            $ids->execute([$tel]);
            $creado['citas'] = array_merge($creado['citas'], $ids->fetchAll(PDO::FETCH_COLUMN));
        }
        foreach (array_unique($creado['citas']) as $id) {
            $db->prepare('DELETE FROM notifications WHERE appointment_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM finances WHERE appointment_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM appointments WHERE id = ?')->execute([$id]);
        }
        foreach (array_unique($creado['telefonos']) as $tel) {
            $db->prepare('DELETE FROM clients WHERE phone = ?')->execute([$tel]);
        }
    } catch (Throwable $e) {
        echo "\n\033[31mNo se pudieron borrar todos los datos de prueba: " . $e->getMessage() . "\033[0m\n";
    }
}
register_shutdown_function('limpiar');

$db = getDB();

// ════════════════════════════════════════════════════════════
seccion('1. Documento');
// ════════════════════════════════════════════════════════════
comprobar('Se normaliza: puntos, espacios, guiones y minúsculas', normalizarDocumento(' 1.023.456-78 ') === '102345678');
comprobar('Admite cédula de extranjería o pasaporte con letras', normalizarDocumento('pe 12345') === 'PE12345');
comprobar('Formato válido: cédula', documentoTieneFormato('1023456789'));
comprobar('Formato inválido: muy corto', !documentoTieneFormato('1234'));
comprobar('Formato inválido: muy largo', !documentoTieneFormato(str_repeat('9', DOCUMENTO_MAX_CARACTERES + 1)));
comprobar('Formato inválido: vacío', !documentoTieneFormato(''));
comprobar('El mismo celular con o sin +57 es el mismo teléfono',
    telefonoComparable('+57 300 123 4567') === telefonoComparable('3001234567'));
comprobar('Celulares distintos no se confunden',
    telefonoComparable('300 123 4567') !== telefonoComparable('300 123 4568'));

// ════════════════════════════════════════════════════════════
seccion('2. Marcar y desmarcar VIP (solo el administrador)');
// ════════════════════════════════════════════════════════════
$telVip = telefonoDePrueba();
$idVip  = clienteDePrueba($db, $telVip);
$docVip = '9' . random_int(100000000, 999999999);

comprobar('Sin documento no puede ser VIP', errorDatosVip($db, $idVip, '', true) !== null);
comprobar('Con un documento mal escrito no se guarda', errorDatosVip($db, $idVip, '12', false) !== null);
comprobar('Sin VIP el documento es opcional', errorDatosVip($db, $idVip, '', false) === null);

guardarDatosVip($db, $idVip, '9.' . substr($docVip, 1), true);   // con puntos, como lo escribe el admin
$fila = $db->query("SELECT is_vip, document FROM clients WHERE id = {$idVip}")->fetch();
comprobar('Queda VIP con su documento guardado sin puntos', (int)$fila['is_vip'] === 1 && $fila['document'] === $docVip, (string)$fila['document']);

$telOtro = telefonoDePrueba();
$idOtro  = clienteDePrueba($db, $telOtro);
comprobar('Dos clientes no pueden tener el mismo documento', errorDatosVip($db, $idOtro, $docVip, true) !== null);
comprobar('Editar al mismo cliente con su propio documento sí se puede', errorDatosVip($db, $idVip, $docVip, true) === null);

$docOtro = '8' . random_int(100000000, 999999999);
guardarDatosVip($db, $idOtro, $docOtro, true);
guardarDatosVip($db, $idOtro, $docOtro, false);
$filaOtro = $db->query("SELECT is_vip, document FROM clients WHERE id = {$idOtro}")->fetch();
comprobar('Al quitarle el VIP conserva su documento', (int)$filaOtro['is_vip'] === 0 && $filaOtro['document'] === $docOtro);

$fallo = false;
try { guardarDatosVip($db, $idOtro, '', true); } catch (RuntimeException $e) { $fallo = true; }
comprobar('guardarDatosVip se niega a marcar VIP sin documento', $fallo);

// ════════════════════════════════════════════════════════════
seccion('3. Reconocer al VIP en la reserva');
// ════════════════════════════════════════════════════════════
comprobar('Teléfono + documento correctos → es el VIP', clienteVipDeReserva($db, $telVip, $docVip) === $idVip);
comprobar('Con +57 delante y el documento con puntos también lo reconoce',
    clienteVipDeReserva($db, '+57 ' . $telVip, number_format((int)$docVip, 0, ',', '.')) === $idVip);
comprobar('Documento correcto con otro teléfono → no', clienteVipDeReserva($db, '300 000 0000', $docVip) === null);
comprobar('Documento errado → no', clienteVipDeReserva($db, $telVip, '1111111111') === null);
comprobar('Cliente con documento pero sin VIP → no', clienteVipDeReserva($db, $telOtro, $docOtro) === null);

$v = validarDatosReserva(['otro_servicio' => 'Prueba', 'date' => date('Y-m-d', strtotime('+3 days')),
    'time_start' => '10:00', 'time_end' => '10:30', 'name' => 'X', 'phone' => $telVip, 'documento_vip' => '12']);
comprobar('Un documento mal escrito se rechaza al validar', (bool)$v['errores']);
$v = validarDatosReserva(['otro_servicio' => 'Prueba', 'date' => date('Y-m-d', strtotime('+3 days')),
    'time_start' => '10:00', 'time_end' => '10:30', 'name' => 'X', 'phone' => $telVip, 'documento_vip' => ' ' . $docVip . ' ',
    'cliente_vip_id' => 999, 'estado' => 'confirmed']);
comprobar('validarDatosReserva normaliza el documento', !$v['errores'] && $v['datos']['documento_vip'] === $docVip);
comprobar('El navegador no puede mandar el cliente VIP ni el estado',
    !array_key_exists('cliente_vip_id', $v['datos']) && !array_key_exists('estado', $v['datos']));

// Reserva VIP directa (sin HTTP): confirmada y a nombre del VIP aunque el teléfono venga con otro formato.
$servicio = $db->query('SELECT id, duration_min, price FROM services WHERE active = 1 AND is_assessment = 0 AND price > 0 ORDER BY id LIMIT 1')->fetch();
if (!$servicio) {
    omitir('Reserva VIP en la base', 'no hay servicios activos con precio');
} else {
    [$fecha, $ini, $fin] = horarioLibre($db, max(30, (int)$servicio['duration_min']), 40, [(int)$servicio['id']]);
    $v = validarDatosReserva(['services' => [(int)$servicio['id']], 'date' => $fecha, 'time_start' => $ini, 'time_end' => $fin,
        'name' => 'Prueba VIP', 'phone' => '+57 ' . $telVip, 'documento_vip' => $docVip]);
    $r = crearReservaPendiente($db, $v['datos'] + ['cliente_vip_id' => $idVip]);
    $creado['citas'][] = $r['appointment_id'];
    $cita = $db->query("SELECT status, client_id FROM appointments WHERE id = {$r['appointment_id']}")->fetch();
    comprobar('La cita VIP nace confirmada', $cita['status'] === 'confirmed');
    comprobar('Queda a nombre del cliente VIP (no crea un cliente nuevo)', (int)$cita['client_id'] === $idVip);
    comprobar('crearReservaPendiente informa el estado', ($r['status'] ?? '') === 'confirmed');
    comprobar('El teléfono guardado del VIP no cambia',
        $db->query("SELECT phone FROM clients WHERE id = {$idVip}")->fetchColumn() === $telVip);

    // Si otra persona usa sus datos, la ficha del VIP no se reescribe con sus datos.
    $db->prepare('UPDATE clients SET email = ? WHERE id = ?')->execute(['vip@blue.test', $idVip]);
    [$fechaX, $iniX, $finX] = horarioLibre($db, max(30, (int)$servicio['duration_min']), 42, [(int)$servicio['id']]);
    $vX = validarDatosReserva(['services' => [(int)$servicio['id']], 'date' => $fechaX, 'time_start' => $iniX, 'time_end' => $finX,
        'name' => 'Otra Persona', 'email' => 'otra@blue.test', 'phone' => $telVip, 'documento_vip' => $docVip]);
    $rX = crearReservaPendiente($db, $vX['datos'] + ['cliente_vip_id' => $idVip]);
    $creado['citas'][] = $rX['appointment_id'];
    $fichaVip = $db->query("SELECT name, email FROM clients WHERE id = {$idVip}")->fetch();
    comprobar('Una reserva VIP no cambia el nombre ni el correo de la ficha',
        $fichaVip['name'] === 'Prueba VIP' && $fichaVip['email'] === 'vip@blue.test',
        $fichaVip['name'] . ' · ' . $fichaVip['email']);

    comprobar('Cuenta las citas VIP próximas del cliente', citasProximasDeCliente($db, $idVip) === 2);

    [$fecha2, $ini2, $fin2] = horarioLibre($db, max(30, (int)$servicio['duration_min']), 45, [(int)$servicio['id']]);
    $v2 = validarDatosReserva(['services' => [(int)$servicio['id']], 'date' => $fecha2, 'time_start' => $ini2, 'time_end' => $fin2,
        'name' => 'Prueba normal', 'phone' => telefonoDePrueba()]);
    $r2 = crearReservaPendiente($db, $v2['datos']);
    $creado['citas'][] = $r2['appointment_id'];
    comprobar('Una reserva normal sigue naciendo pendiente',
        $db->query("SELECT status FROM appointments WHERE id = {$r2['appointment_id']}")->fetchColumn() === 'pending');
}

// ════════════════════════════════════════════════════════════
seccion('4. Por HTTP (api/book.php)');
// ════════════════════════════════════════════════════════════
$base = urlPublicaBlue();
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--base=')) $base = rtrim(substr($arg, 7), '/');
}
[$codigoHttp] = http("{$base}/booking.php");

if ($codigoHttp === 0) {
    omitir("Pruebas por HTTP contra {$base}", 'Apache no responde');
} elseif (!$servicio) {
    omitir('Pruebas por HTTP', 'no hay servicios activos con precio');
} else {
    [, , $html] = sesionDeReserva($base);
    comprobar('El paso de datos tiene el campo del documento VIP', str_contains($html, 'id="f-vip"'));

    $cuerpoBase = function (int $desde) use ($db, $servicio): array {
        [$f, $i, $t] = horarioLibre($db, max(30, (int)$servicio['duration_min']), $desde, [(int)$servicio['id']]);
        return ['services' => [(int)$servicio['id']], 'date' => $f, 'time_start' => $i, 'time_end' => $t,
                'name' => 'Prueba VIP HTTP', 'email' => '', 'note' => ''];
    };

    [$c, $d] = reservarPorHttp($base, $cuerpoBase(50) + ['phone' => $telVip, 'documento_vip' => $docVip]);
    $estado = !empty($d['appointment_id'])
        ? $db->query('SELECT status FROM appointments WHERE id = ' . (int)$d['appointment_id'])->fetchColumn() : '';
    comprobar('El VIP reserva sin abono y la cita queda confirmada', $c === 200 && $estado === 'confirmed', "HTTP {$c}");
    comprobar('La respuesta avisa que es VIP', ($d['vip'] ?? false) === true);
    if (!empty($d['appointment_id'])) {
        $aviso = $db->prepare("SELECT title FROM notifications WHERE appointment_id = ? AND type = 'reserva_vip' LIMIT 1");
        $aviso->execute([(int)$d['appointment_id']]);
        comprobar('El equipo recibe el aviso de reserva VIP', (bool)$aviso->fetchColumn());
    }

    [$c, $d] = reservarPorHttp($base, $cuerpoBase(52) + ['phone' => $telVip, 'documento_vip' => '1111111111']);
    comprobar('Documento errado: se rechaza y no crea cita', $c === 422 && empty($d['appointment_id']), "HTTP {$c}");

    [$c, $d] = reservarPorHttp($base, $cuerpoBase(52) + ['phone' => telefonoDePrueba(), 'documento_vip' => $docVip]);
    comprobar('Documento del VIP con otro teléfono: se rechaza', $c === 422 && empty($d['appointment_id']), "HTTP {$c}");

    [$c, $d] = reservarPorHttp($base, $cuerpoBase(54) + ['phone' => $telVip, 'cliente_vip_id' => $idVip, 'estado' => 'confirmed']);
    if (abonoEsObligatorio()) {
        comprobar('Sin documento, mandar el id del VIP no salta el abono', $c === 409 && empty($d['appointment_id']), "HTTP {$c}");
    } else {
        $estado = !empty($d['appointment_id'])
            ? $db->query('SELECT status FROM appointments WHERE id = ' . (int)$d['appointment_id'])->fetchColumn() : '';
        comprobar('Sin documento, mandar el id del VIP no confirma la cita', $estado === 'pending', "HTTP {$c} · {$estado}");
    }

    // Tope de citas próximas: si alguien conoce sus datos, no puede llenar la agenda.
    // (Ya tiene varias: las de arriba y la «sin documento», que entra pendiente a su nombre por el teléfono.)
    $ultimoTope = 0;
    $dTope      = [];
    for ($i = 0; $i <= VIP_CITAS_PROXIMAS_MAXIMAS && $ultimoTope !== 409; $i++) {
        $antes = citasProximasDeCliente($db, $idVip);
        [$ultimoTope, $dTope] = reservarPorHttp($base, $cuerpoBase(60 + $i * 3) + ['phone' => $telVip, 'documento_vip' => $docVip]);
    }
    comprobar('Con ' . VIP_CITAS_PROXIMAS_MAXIMAS . ' o más citas próximas no deja apartar otra',
        $ultimoTope === 409 && empty($dTope['appointment_id']) && $antes >= VIP_CITAS_PROXIMAS_MAXIMAS,
        "HTTP {$ultimoTope} · tenía {$antes}");

    // Límite de intentos: la misma sesión no puede probar documentos sin fin.
    [$cookies, $csrf] = sesionDeReserva($base);
    $ultimo = 0;
    for ($i = 0; $i <= VIP_INTENTOS_MAXIMOS; $i++) {
        [$ultimo] = http("{$base}/api/book.php", ['cookies' => $cookies,
            'cabeceras' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf],
            'cuerpo' => json_encode($cuerpoBase(56) + ['phone' => $telVip, 'documento_vip' => '11111111' . ($i + 10)])]);
    }
    comprobar('Tras ' . VIP_INTENTOS_MAXIMOS . ' documentos errados la sesión queda bloqueada un rato', $ultimo === 429, "HTTP {$ultimo}");
}

echo "\n" . str_repeat('═', 60) . "\n";
printf("Resultado: \033[32m%d correctas\033[0m · \033[31m%d fallas\033[0m · \033[33m%d omitidas\033[0m\n",
    $resultado['ok'], $resultado['falla'], $resultado['omitida']);
exit($resultado['falla'] > 0 ? 1 : 0);
