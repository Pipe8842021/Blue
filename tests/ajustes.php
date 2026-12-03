<?php
// ============================================================
// Blue Therapy — Pruebas de Configuración: datos del negocio y logo
// ------------------------------------------------------------
// Uso, desde la raíz del proyecto y con Apache + MySQL encendidos:
//
//     php tests/ajustes.php
//
// Guarda una copia de los ajustes actuales y la restaura al terminar.
// ============================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/h-negocio.php';
require_once __DIR__ . '/../includes/h-ajustes.php';
require_once __DIR__ . '/../includes/h-reservas.php';   // urlPublicaBlue()

$resultado = ['ok' => 0, 'falla' => 0, 'omitida' => 0];
$usuarios  = [];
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

$db = getDB();
try {
    $copia = $db->query('SELECT * FROM settings')->fetchAll();
} catch (Throwable $e) {
    echo "Falta la tabla settings: corre database/migrations/03_agenda.sql\n";
    exit(1);
}
$logosAntes = glob(carpetaMarca() . '/logo_*') ?: [];

register_shutdown_function(function () use ($copia, $logosAntes) {
    global $usuarios;
    $db = getDB();
    $db->exec('DELETE FROM settings');
    $nueva = $db->prepare('INSERT INTO settings (clave, valor, updated_by, updated_at) VALUES (?, ?, ?, ?)');
    foreach ($copia as $f) $nueva->execute([$f['clave'], $f['valor'], $f['updated_by'], $f['updated_at']]);
    foreach (array_diff(glob(carpetaMarca() . '/logo_*') ?: [], $logosAntes) as $archivo) @unlink($archivo);
    foreach ($usuarios as $id) {
        $db->prepare('DELETE FROM login_throttle WHERE email IN (SELECT email FROM users WHERE id = ?)')->execute([$id]);
        $db->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    }
});
$db->exec('DELETE FROM settings');
configNegocio(true);

/** Archivo temporal con el contenido dado. */
function temporal(string $contenido): string {
    $ruta = tempnam(sys_get_temp_dir(), 'blue');
    file_put_contents($ruta, $contenido);
    return $ruta;
}
/** PNG gris liso de $lado × $lado, sin depender de GD. */
function pngDePrueba(int $lado): string {
    $trozo = fn(string $tipo, string $datos) => pack('N', strlen($datos)) . $tipo . $datos . pack('N', crc32($tipo . $datos));
    return "\x89PNG\r\n\x1a\n" . $trozo('IHDR', pack('NNCCCCC', $lado, $lado, 8, 0, 0, 0, 0))
        . $trozo('IDAT', gzcompress(str_repeat("\0" . str_repeat("\x80", $lado), $lado))) . $trozo('IEND', '');
}

echo "\033[1mBlue Therapy — pruebas de Configuración\033[0m\n";

// ── 1. Validación ─────────────────────────────────────────
seccion('1. Validación');
$base = ['nombre' => 'Spa Prueba', 'telefono' => '+57 300 111 2233', 'correo' => 'hola@spa.test',
         'direccion' => 'Calle 1 # 2-3', 'horario' => 'Lun a Vie', 'instagram' => '', 'facebook' => '', 'tiktok' => ''];
$errores = fn(string $grupo, array $post) => validarAjustes($grupo, $post)['errores'];

comprobar('Los datos correctos pasan', $errores('negocio', $base) === []);
comprobar('Sin configurar nada se usan los datos del archivo', datoNegocio('nombre') === (require __DIR__ . '/../config/negocio.php')['nombre']);
comprobar('El nombre es obligatorio', isset($errores('negocio', ['nombre' => '  '] + $base)['nombre']));
comprobar('El correo debe ser válido', isset($errores('negocio', ['correo' => 'no-es'] + $base)['correo']));
comprobar('El teléfono debe parecer un teléfono', isset($errores('negocio', ['telefono' => 'llámame'] + $base)['telefono']));
comprobar('Un texto demasiado largo se rechaza', isset($errores('negocio', ['nombre' => str_repeat('a', 200)] + $base)['nombre']));
comprobar('Un valor que no es texto se rechaza', isset($errores('negocio', ['nombre' => ['x']] + $base)['nombre']));
comprobar('Un enlace «javascript:» se rechaza', isset($errores('negocio', ['instagram' => 'javascript:alert(1)'] + $base)['instagram']));
comprobar('Un enlace de otro sitio no pasa como Instagram', isset($errores('negocio', ['instagram' => 'https://instagram.com.malo.test/x'] + $base)['instagram']));
comprobar('Un enlace real de Instagram pasa', $errores('negocio', ['instagram' => 'https://www.instagram.com/bluetherapy'] + $base) === []);
$reglas = ['horas_minimas_cancelacion' => '12', 'otro_servicio_minutos' => '45', 'horas_pedido_sin_pago' => '0'];
comprobar('Las reglas aceptan números dentro del rango', $errores('reglas', $reglas) === []);
comprobar('Y rechazan negativos, decimales o fuera de rango', isset($errores('reglas', ['horas_minimas_cancelacion' => '-1'] + $reglas)['horas_minimas_cancelacion'])
    && isset($errores('reglas', ['otro_servicio_minutos' => '5'] + $reglas)['otro_servicio_minutos'])
    && isset($errores('reglas', ['horas_pedido_sin_pago' => '1.5'] + $reglas)['horas_pedido_sin_pago']));
comprobar('Un grupo que no existe se rechaza', !guardarAjustes($db, 'inventado', ['x' => 1], 1)['ok']);

// ── 2. Guardar ────────────────────────────────────────────
seccion('2. Guardar');
$r = guardarAjustes($db, 'negocio', $base + ['logo' => 'hack.php', 'otra_cosa' => 'x'], 1);
comprobar('Guarda los datos del negocio', $r['ok'] && datoNegocio('nombre') === 'Spa Prueba' && datoNegocio('telefono') === '+57 300 111 2233', $r['msg']);
comprobar('Solo guarda los campos del grupo', (int)$db->query("SELECT COUNT(*) FROM settings WHERE clave IN ('logo','otra_cosa')")->fetchColumn() === 0);
$r = guardarAjustes($db, 'negocio', ['correo' => 'mal'] + $base, 1);
comprobar('Si algo está mal no guarda nada', !$r['ok'] && datoNegocio('correo') === 'hola@spa.test', $r['msg']);
guardarAjustes($db, 'reglas', $reglas, 1);
comprobar('Las reglas cambian el comportamiento', horasMinimasCancelacion() === 12 && duracionOtroServicio() === 45 && horasPedidoSinPago() === 0);
comprobar('El nombre se parte para el logotipo de texto', partesNombreNegocio() === ['Spa', 'Prueba']);

// ── 3. Logo ───────────────────────────────────────────────
seccion('3. Logo');
comprobar('Sin logo se usa la marca por defecto', urlLogoNegocio() === null);
$subida = fn(string $nombre, string $ruta) => ['name' => $nombre, 'tmp_name' => $ruta, 'size' => filesize($ruta), 'error' => UPLOAD_ERR_OK];
comprobar('Rechaza código disfrazado de imagen', validarArchivoLogo($subida('logo.png', temporal('<?php echo 1;'))) !== null);
comprobar('Rechaza SVG (puede llevar scripts)', validarArchivoLogo($subida('logo.svg', temporal('<svg xmlns="http://www.w3.org/2000/svg"/>'))) !== null);
comprobar('Rechaza una imagen demasiado pequeña', validarArchivoLogo($subida('logo.png', temporal(pngDePrueba(20)))) !== null);
comprobar('Rechaza cuando no se eligió archivo', validarArchivoLogo(['error' => UPLOAD_ERR_NO_FILE]) !== null);
comprobar('Acepta un PNG de buen tamaño', validarArchivoLogo($subida('logo.png', temporal(pngDePrueba(120)))) === null);

// ── 4. Por HTTP ───────────────────────────────────────────
seccion('4. Por HTTP');
function http(string $url, string $cookies, $post = null): array {
    $ch = curl_init($url);
    $o  = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_COOKIEJAR => $cookies, CURLOPT_COOKIEFILE => $cookies];
    if ($post !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = $post; }
    curl_setopt_array($ch, $o);
    $cuerpo = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $cuerpo];
}
function tokenDe(string $html): string {
    return preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m) ? $m[1] : '';
}
function sesion(PDO $db, string $base, string $rol): string {
    global $usuarios, $sello;
    $clave  = bin2hex(random_bytes(8));
    $correo = "ajustes.{$rol}.{$sello}@blue.test";
    $db->prepare('INSERT INTO users (name, email, password, role, active) VALUES (?, ?, ?, ?, 1)')
       ->execute(["Prueba Ajustes {$rol}", $correo, password_hash($clave, PASSWORD_DEFAULT), $rol]);
    $usuarios[] = (int)$db->lastInsertId();
    $cookies = tempnam(sys_get_temp_dir(), 'blue');
    [, $html] = http("{$base}/login.php", $cookies);
    http("{$base}/login.php", $cookies, http_build_query(['email' => $correo, 'password' => $clave, 'csrf_token' => tokenDe($html)]));
    return $cookies;
}
function sinErroresPhp(string $html): bool {
    return !preg_match('/(Fatal error|Warning|Notice|Deprecated|Parse error)<\/b>/', $html) && str_contains($html, '</html>');
}

$url = urlPublicaBlue();
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--base=')) $url = rtrim(substr($arg, 7), '/');
}
$anonimo = tempnam(sys_get_temp_dir(), 'blue');
[$codigo] = http("{$url}/index.php", $anonimo);
if ($codigo === 0) {
    $resultado['omitida']++;
    echo "  Apache no responde: se omiten las pruebas por HTTP\n";
} else {
    guardarAjustes($db, 'inicio', ['hero_etiqueta' => 'Etiqueta de prueba', 'hero_titulo' => "Título <b>{$sello}</b>", 'hero_destacado' => 'calma',
        'hero_texto' => 'Texto de prueba', 'lema' => 'Lema de prueba'], 1);
    [, $inicio] = http("{$url}/index.php", $anonimo);
    comprobar('El sitio muestra el teléfono y el nombre configurados', str_contains($inicio, '+57 300 111 2233') && str_contains($inicio, 'Spa Prueba'));
    comprobar('Los textos de la portada salen escapados', str_contains($inicio, "Título &lt;b&gt;{$sello}") && !str_contains($inicio, "<b>{$sello}"));
    // La franja oscura muestra datos que salen del sistema, no cifras escritas a mano.
    comprobar('La franja de la portada no tiene cifras inventadas',
        !str_contains($inicio, 'Clientes Felices') && !str_contains($inicio, 'Años de Experiencia') && !str_contains($inicio, 'Calificación'));
    $servicios = (int)$db->query('SELECT COUNT(*) FROM services WHERE active = 1 AND is_assessment = 0')->fetchColumn();
    comprobar('Muestra los servicios reales del catálogo y la regla de cancelación',
        str_contains($inicio, 'Reserva en línea')
        && ($servicios === 0 || preg_match('#stat-num">' . $servicios . '</div>#', $inicio))
        && str_contains($inicio, horasMinimasCancelacion() . ' h'), "{$servicios} servicios");

    $admin = sesion($db, $url, 'admin');
    foreach (['negocio', 'marca', 'inicio', 'reglas', 'team', 'payments', 'mail', 'profile', 'security'] as $tab) {
        [$codigo, $html] = http("{$url}/admin/settings.php?tab={$tab}", $admin);
        comprobar("La sección «{$tab}» carga sin errores", $codigo === 200 && sinErroresPhp($html), "HTTP {$codigo}");
    }
    [, $html] = http("{$url}/admin/settings.php?tab=negocio", $admin);
    $token  = tokenDe($html);
    $cambio = ['action' => 'ajustes', 'grupo' => 'negocio', 'csrf_token' => $token];
    http("{$url}/admin/settings.php", $admin, http_build_query(['csrf_token' => str_repeat('0', 64), 'nombre' => 'Con token falso'] + $cambio + $base));
    configNegocio(true);
    comprobar('Con un token CSRF falso no cambia nada', datoNegocio('nombre') === 'Spa Prueba');
    http("{$url}/admin/settings.php", $admin, http_build_query(['nombre' => 'Desde la web'] + $cambio + $base));
    configNegocio(true);
    comprobar('Desde el formulario se guarda', datoNegocio('nombre') === 'Desde la web');

    http("{$url}/admin/settings.php", $admin, http_build_query(['correo' => 'mal', 'nombre' => 'Borrador que no se pierde'] + $cambio + $base));
    [, $html] = http("{$url}/admin/settings.php?tab=negocio", $admin);
    comprobar('Si hay un error, lo escrito no se pierde', str_contains($html, 'Borrador que no se pierde') && str_contains($html, 'flash-error'));

    // Logo real por HTTP
    http("{$url}/admin/settings.php", $admin, ['action' => 'logo_subir', 'csrf_token' => $token,
        'logo' => new CURLFile(temporal(pngDePrueba(120)), 'image/png', 'mi-logo.png')]);
    configNegocio(true);
    $logo = urlLogoNegocio();
    comprobar('Se puede subir un logo', $logo !== null && str_contains($logo, '/assets/img/marca/logo_'), (string)$logo);
    // El logo reemplaza solo el círculo: el nombre del negocio sigue a su lado.
    $selloYNombre = fn(string $html, string $claseTexto) => substr_count($html, 'class="marca-sello"') >= 1
        && preg_match('/class="' . $claseTexto . '[^"]*"/', $html) === 1 && str_contains($html, 'Desde la web');
    [, $inicio] = http("{$url}/index.php", $anonimo);
    comprobar('El sitio pone el logo en el círculo y conserva el nombre', $selloYNombre($inicio, 'nav-logo-text')
        && substr_count($inicio, 'class="marca-sello"') === 2, substr_count($inicio, 'class="marca-sello"') . ' círculos');
    [, $panel] = http("{$url}/admin/settings.php?tab=marca", $admin);
    comprobar('El panel también', $selloYNombre($panel, 'sidebar-logo-text'));
    [$codigo] = http("{$url}" . substr((string)$logo, strlen('/Blue')), $anonimo);
    comprobar('La imagen del logo se puede ver', $codigo === 200, "HTTP {$codigo}");
    [, $login] = http("{$url}/login.php", $anonimo);
    comprobar('Y el inicio de sesión', $selloYNombre($login, 'auth-left__logo-text'));
    // El ícono de la pestaña es una copia redonda: esquinas transparentes, centro opaco.
    preg_match('/<link rel="icon" href="([^"]+)"/', $inicio, $icono);
    $rutaIcono = isset($icono[1]) ? __DIR__ . '/..' . substr(rawurldecode($icono[1]), strlen('/Blue')) : '';
    $imagen    = is_file($rutaIcono) ? @imagecreatefrompng($rutaIcono) : false;
    comprobar('El ícono de la pestaña es una copia redonda del logo', $imagen
        && str_contains($icono[1], '/marca/icono_') && imagesx($imagen) === 128
        && (imagecolorat($imagen, 0, 0) >> 24 & 0x7F) === 127 && (imagecolorat($imagen, 64, 64) >> 24 & 0x7F) === 0, $icono[1] ?? 'sin ícono');
    foreach (['booking.php', 'legal.php', 'pedido.php'] as $pagina) {   // tienda.php ya solo redirige a la portada
        [, $html] = http("{$url}/{$pagina}", $anonimo);
        comprobar("«{$pagina}» pone el logo en el círculo y conserva el nombre",
            str_contains($html, 'class="marca-sello"') && str_contains($html, '>Desde<'));
    }
    http("{$url}/admin/settings.php", $admin, http_build_query(['action' => 'logo_quitar', 'csrf_token' => $token]));
    configNegocio(true);
    comprobar('Quitar el logo vuelve a la marca por defecto', urlLogoNegocio() === null);
    clearstatcache();   // is_file() recuerda el resultado anterior
    comprobar('Y borra también su ícono redondo', $rutaIcono !== '' && !is_file($rutaIcono));

    $staff = sesion($db, $url, 'staff');
    [$codigo] = http("{$url}/admin/settings.php?tab=negocio", $staff);
    comprobar('Una profesional no entra a Configuración del negocio', $codigo === 302, "HTTP {$codigo}");
}

seccion('Resumen');
printf("  %d correctas · %d fallas · %d omitidas\n", $resultado['ok'], $resultado['falla'], $resultado['omitida']);
exit($resultado['falla'] > 0 ? 1 : 0);
