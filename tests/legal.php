<?php
// ============================================================
// Blue Therapy — Pruebas de la página de información legal
// ------------------------------------------------------------
//     php tests/legal.php
// Guarda una copia de los ajustes y la restaura al terminar.
// ============================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/h-ajustes.php';
require_once __DIR__ . '/../includes/h-reservas.php';   // urlPublicaBlue()

$resultado = ['ok' => 0, 'falla' => 0];
function comprobar(string $descripcion, bool $cumple, string $detalle = ''): void {
    global $resultado;
    $resultado[$cumple ? 'ok' : 'falla']++;
    $marca = $cumple ? "\033[32m[OK]\033[0m   " : "\033[31m[FALLA]\033[0m";
    echo "  {$marca} {$descripcion}" . ($detalle !== '' ? "  \033[90m({$detalle})\033[0m" : '') . "\n";
}
function pagina(string $url): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
    $html = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), $html];
}

$db    = getDB();
$copia = $db->query('SELECT * FROM settings')->fetchAll();
register_shutdown_function(function () use ($copia) {
    $db = getDB();
    $db->exec('DELETE FROM settings');
    $nueva = $db->prepare('INSERT INTO settings (clave, valor, updated_by, updated_at) VALUES (?, ?, ?, ?)');
    foreach ($copia as $f) $nueva->execute([$f['clave'], $f['valor'], $f['updated_by'], $f['updated_at']]);
});

echo "\033[1mBlue Therapy — información legal\033[0m\n";
$sello = bin2hex(random_bytes(3));
$url   = urlPublicaBlue();

$db->exec('DELETE FROM settings');
[$codigo, $html] = pagina("{$url}/legal.php");
if ($codigo === 0) {
    echo "  Apache no responde: no se puede probar\n";
    exit(1);
}
comprobar('La página carga sin errores', $codigo === 200 && str_contains($html, '</html>')
    && !preg_match('/(Fatal error|Warning|Notice|Deprecated)<\/b>/', $html), "HTTP {$codigo}");
foreach (['privacidad', 'datos', 'terminos', 'cancelaciones', 'cookies', 'permisos', 'aviso'] as $ancla) {
    comprobar("Tiene la sección «{$ancla}» y su enlace en el índice", str_contains($html, "id=\"{$ancla}\"") && str_contains($html, "href=\"#{$ancla}\""));
}
comprobar('Sin NIT configurado no inventa uno', str_contains($html, 'pendiente de publicar'));
comprobar('Cita la ley de protección de datos', str_contains($html, '1581 de 2012'));
comprobar('Nombra la cookie de sesión real', str_contains($html, 'blue_session'));

$base = ['nombre' => "Spa <b>{$sello}</b>", 'telefono' => '+57 300 111 2233', 'correo' => 'hola@spa.test',
         'direccion' => 'Calle 1', 'horario' => 'Lun a Vie', 'instagram' => '', 'facebook' => '', 'tiktok' => '',
         'razon_social' => "Spa {$sello} S.A.S.", 'nit' => '900.123.456-7'];
$r = guardarAjustes($db, 'negocio', $base, 1);
comprobar('Razón social y NIT se guardan desde Configuración', $r['ok'], $r['msg']);
comprobar('Un NIT con letras se rechaza', isset(validarAjustes('negocio', ['nit' => 'abc'] + $base)['errores']['nit']));
guardarAjustes($db, 'reglas', ['horas_minimas_cancelacion' => '36', 'otro_servicio_minutos' => '30', 'horas_pedido_sin_pago' => '48'], 1);

[, $html] = pagina("{$url}/legal.php");
comprobar('Muestra la razón social y el NIT', str_contains($html, "Spa {$sello} S.A.S.") && str_contains($html, '900.123.456-7'));
comprobar('El nombre configurado sale escapado', str_contains($html, "Spa &lt;b&gt;{$sello}") && !str_contains($html, "<b>{$sello}"));
comprobar('La política de cancelación usa las horas configuradas', str_contains($html, '36 horas'));

comprobar('Sin permisos configurados dice «Próximamente»', str_contains($html, 'Próximamente'));
$permisos = "Registro sanitario 123-{$sello}\r\n\r\n\r\nLicencia <script>x</script>";
$r = guardarAjustes($db, 'negocio', ['permisos' => $permisos] + $base, 1);
comprobar('Los permisos se guardan desde Configuración', $r['ok'] && datoNegocio('permisos') === "Registro sanitario 123-{$sello}\n\nLicencia <script>x</script>", $r['msg']);
comprobar('Un texto de permisos demasiado largo se rechaza', isset(validarAjustes('negocio', ['permisos' => str_repeat('a', 1501)] + $base)['errores']['permisos']));
[, $html] = pagina("{$url}/legal.php");
comprobar('La página muestra los permisos escapados y con sus renglones', str_contains($html, "Registro sanitario 123-{$sello}")
    && str_contains($html, 'Licencia &lt;script&gt;') && !str_contains($html, '<script>x') && !str_contains($html, 'Próximamente'));
comprobar('El texto de una línea sigue en una línea', guardarAjustes($db, 'inicio', ['hero_titulo' => 'Título', 'hero_texto' => "Uno\n  dos"], 1)['ok']
    && datoNegocio('hero_texto') === "Uno\ndos");

[, $inicio] = pagina("{$url}/index.php");
comprobar('El pie de la portada enlaza los documentos', substr_count($inicio, 'href="/Blue/legal.php#') >= 6);

printf("\n  %d correctas · %d fallas\n", $resultado['ok'], $resultado['falla']);
exit($resultado['falla'] > 0 ? 1 : 0);
