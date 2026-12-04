<?php
// ============================================================
// Blue Therapy — Pruebas de la vista previa al compartir (WhatsApp, Facebook…)
// ------------------------------------------------------------
// Uso, desde la raíz del proyecto y con Apache + MySQL encendidos:
//
//     php tests/compartir.php
//
//   1. Tarjeta 1200×630: se genera sola, pesa poco y se reusa
//   2. Se regenera cuando cambian el nombre o la frase (y borra la vieja)
//   3. Etiquetas Open Graph: completas, absolutas y escapadas
//   4. Por HTTP: la portada y la reserva las tienen y la imagen se sirve
//
// Respeta la configuración guardada: la copia y la deja como estaba.
// Solo corre por consola: la carpeta tests/ está bloqueada en .htaccess.
// ============================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/h-ajustes.php';
require_once __DIR__ . '/../includes/h-compartir.php';

$resultado = ['ok' => 0, 'falla' => 0, 'omitida' => 0];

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

/** Ruta física de una URL /Blue/assets/img/marca/… */
function rutaDe(string $url): string {
    return carpetaMarca() . '/' . rawurldecode(basename($url));
}

$db = getDB();

// La configuración del negocio se respeta: se copia y se deja como estaba.
$copia = $db->query("SELECT clave, valor FROM settings WHERE clave IN ('nombre', 'hero_etiqueta')")->fetchAll(PDO::FETCH_KEY_PAIR);
register_shutdown_function(function () use ($db, $copia) {
    $db->exec("DELETE FROM settings WHERE clave IN ('nombre', 'hero_etiqueta')");
    $guardar = $db->prepare('INSERT INTO settings (clave, valor) VALUES (?, ?)');
    foreach ($copia as $clave => $valor) $guardar->execute([$clave, $valor]);
    configNegocio(true);
    urlImagenCompartir();   // deja lista la tarjeta de la configuración real
});

/** Fija nombre y frase solo para la prueba. */
function fijarMarca(PDO $db, string $nombre, string $frase): void {
    $guardar = $db->prepare('INSERT INTO settings (clave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)');
    $guardar->execute(['nombre', $nombre]);
    $guardar->execute(['hero_etiqueta', $frase]);
    configNegocio(true);
}

// ════════════════════════════════════════════════════════════
seccion('1. Tarjeta para compartir');
// ════════════════════════════════════════════════════════════
if (!compartirPuedeDibujar()) {
    omitir('Tarjeta para compartir', 'el servidor no tiene GD con FreeType o faltan las fuentes');
} else {
    fijarMarca($db, 'Blue Therapy', 'Tu momento de bienestar te espera');
    $url = urlImagenCompartir();
    comprobar('Devuelve la URL de la tarjeta', is_string($url) && str_starts_with($url, '/Blue/assets/img/marca/compartir_'), (string)$url);
    $ruta = $url ? rutaDe($url) : '';
    clearstatcache();
    comprobar('El archivo existe', $ruta !== '' && is_file($ruta));
    $info = $ruta ? @getimagesize($ruta) : false;
    comprobar('Mide 1200 × 630 (lo que usan WhatsApp y Facebook)', $info && $info[0] === 1200 && $info[1] === 630,
        $info ? "{$info[0]}×{$info[1]}" : 'sin imagen');
    comprobar('Es JPEG', $info && $info[2] === IMAGETYPE_JPEG);
    comprobar('Pesa menos de 300 KB (WhatsApp descarta las pesadas)', $ruta && filesize($ruta) < 300 * 1024,
        $ruta ? round(filesize($ruta) / 1024) . ' KB' : '');

    $antes = $ruta ? filemtime($ruta) : 0;
    comprobar('La segunda vez reusa la misma tarjeta', urlImagenCompartir() === $url && filemtime($ruta) === $antes);

    // ════════════════════════════════════════════════════════════
    seccion('2. Se actualiza sola');
    // ════════════════════════════════════════════════════════════
    fijarMarca($db, 'Spa Prueba Ñandú', 'Relájate con nosotras');
    $nueva = urlImagenCompartir();
    clearstatcache();
    comprobar('Con otro nombre o frase sale otra tarjeta', is_string($nueva) && $nueva !== $url && is_file(rutaDe($nueva)));
    comprobar('La tarjeta vieja se borra', !is_file($ruta));
    comprobar('Solo queda una tarjeta en la carpeta', count(glob(carpetaMarca() . '/compartir_*.jpg')) === 1);
}

// ════════════════════════════════════════════════════════════
seccion('3. Etiquetas Open Graph');
// ════════════════════════════════════════════════════════════
fijarMarca($db, 'Blue "Therapy" <b>', 'Frase de prueba');
$_SERVER['HTTP_HOST'] = 'bluetherapy.com.co';
$_SERVER['HTTPS']     = 'on';
$html = etiquetasCompartir('Reserva tu cita', 'Descripción con "comillas" & <etiquetas>', '/booking.php');

comprobar('Tiene título, descripción, tipo, sitio y URL', str_contains($html, 'property="og:title"')
    && str_contains($html, 'property="og:description"') && str_contains($html, 'property="og:type" content="website"')
    && str_contains($html, 'property="og:site_name"') && str_contains($html, 'property="og:url"'));
comprobar('La URL es absoluta y de la página compartida', str_contains($html, 'content="https://bluetherapy.com.co/Blue/booking.php"'));
comprobar('Pide la imagen grande (summary_large_image)', str_contains($html, 'name="twitter:card" content="summary_large_image"'));
comprobar('Escapa comillas y etiquetas', str_contains($html, '&quot;comillas&quot; &amp; &lt;etiquetas&gt;')
    && str_contains($html, 'Blue &quot;Therapy&quot; &lt;b&gt;') && !str_contains($html, '<b>'));
if (compartirPuedeDibujar()) {
    comprobar('La imagen va con URL absoluta y su tamaño',
        (bool)preg_match('#property="og:image" content="https://bluetherapy\.com\.co/Blue/assets/img/marca/compartir_[a-f0-9]+\.jpg"#', $html)
        && str_contains($html, 'property="og:image:width" content="1200"') && str_contains($html, 'property="og:image:height" content="630"'));
}
unset($_SERVER['HTTP_HOST'], $_SERVER['HTTPS']);

// ════════════════════════════════════════════════════════════
seccion('4. Por HTTP');
// ════════════════════════════════════════════════════════════
fijarMarca($db, $copia['nombre'] ?? 'Blue Therapy', $copia['hero_etiqueta'] ?? 'Tu momento de bienestar te espera');
$inicio = @file_get_contents('http://localhost/Blue/index.php');
if ($inicio === false) {
    omitir('Pruebas por HTTP', 'Apache no responde en http://localhost/Blue');
} else {
    foreach (['index.php' => $inicio, 'booking.php' => (string)@file_get_contents('http://localhost/Blue/booking.php')] as $pagina => $cuerpo) {
        comprobar("«{$pagina}» tiene la vista previa para compartir",
            str_contains($cuerpo, 'property="og:title"') && str_contains($cuerpo, 'property="og:description"'));
    }
    if (preg_match('#property="og:image" content="([^"]+)"#', $inicio, $m)) {
        $cabeceras = @get_headers($m[1], true) ?: [];
        $tipo = is_array($cabeceras['Content-Type'] ?? null) ? end($cabeceras['Content-Type']) : ($cabeceras['Content-Type'] ?? '');
        comprobar('La imagen de la portada se sirve como JPEG', str_contains((string)($cabeceras[0] ?? ''), '200') && $tipo === 'image/jpeg', $m[1]);
    } elseif (compartirPuedeDibujar()) {
        comprobar('La portada tiene og:image', false);
    }
}

echo "\n" . str_repeat('═', 60) . "\n";
printf("Resultado: \033[32m%d correctas\033[0m · \033[31m%d fallas\033[0m · \033[33m%d omitidas\033[0m\n",
    $resultado['ok'], $resultado['falla'], $resultado['omitida']);
exit($resultado['falla'] > 0 ? 1 : 0);
