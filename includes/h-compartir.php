<?php
/**
 * h-compartir.php — Vista previa al compartir el enlace (WhatsApp, Facebook, Instagram…).
 *
 * Esas apps leen las etiquetas Open Graph de la página: título, descripción e imagen.
 * La imagen es una tarjeta de 1200×630 que se dibuja sola con el logo, el nombre y
 * la frase de la portada (Configuración). Se guarda en assets/img/marca y se vuelve
 * a dibujar cuando alguno de esos datos cambia.
 *
 * Lo usan index.php, booking.php y legal.php.
 */

require_once __DIR__ . '/h-negocio.php';    // marca, carpetaMarca(), crearIconoRedondo()
require_once __DIR__ . '/h-reservas.php';   // urlPublicaBlue(): dominio por el que entró la visita

const COMPARTIR_ANCHO   = 1200;
const COMPARTIR_ALTO    = 630;
const COMPARTIR_VERSION = 2;   // subirla si cambia el diseño: obliga a dibujar de nuevo
const COMPARTIR_CALIDAD = 86;  // JPEG: liviana para WhatsApp y sin bordes sucios en el texto

/** Archivos de las fuentes de la marca (includes/fuentes, licencia OFL). */
function fuenteCompartir(string $cual): string {
    $archivos = [
        'titulo'  => 'playfair-display-latin-400-italic.ttf',
        'negrita' => 'playfair-display-latin-700-normal.ttf',
        'texto'   => 'dm-sans-latin-400-normal.ttf',
        'fuerte'  => 'dm-sans-latin-600-normal.ttf',
    ];
    return __DIR__ . '/fuentes/' . $archivos[$cual];
}

/** ¿El servidor puede dibujar la tarjeta? (GD con FreeType + JPEG y las fuentes en su lugar) */
function compartirPuedeDibujar(): bool {
    if (!function_exists('imagettftext') || !function_exists('imagejpeg')) return false;
    foreach (['titulo', 'texto', 'fuerte'] as $cual) {
        if (!is_file(fuenteCompartir($cual))) return false;
    }
    return true;
}

/**
 * URL de la tarjeta para compartir (/Blue/assets/img/marca/compartir_xxxx.jpg).
 * Se dibuja la primera vez y cada vez que cambian logo, nombre o frase.
 * null si el servidor no puede dibujarla.
 */
function urlImagenCompartir(): ?string {
    if (!compartirPuedeDibujar()) return null;

    $clave  = substr(sha1(json_encode([COMPARTIR_VERSION, datoNegocio('logo'), datoNegocio('nombre'), datoNegocio('hero_etiqueta')])), 0, 12);
    $nombre = 'compartir_' . $clave . '.jpg';
    $ruta   = carpetaMarca() . '/' . $nombre;

    if (!is_file($ruta)) {
        if (!crearImagenCompartir($ruta)) return null;
        // Solo queda la vigente: las de nombres o logos anteriores ya no sirven.
        foreach (glob(carpetaMarca() . '/compartir_*.jpg') ?: [] as $vieja) {
            if (basename($vieja) !== $nombre) @unlink($vieja);
        }
    }
    return '/Blue/assets/img/marca/' . rawurlencode($nombre);
}

/**
 * Etiquetas <meta> para la vista previa. $ruta es la página dentro del sitio ('/' = inicio).
 * Todo va escapado y con URL absoluta (las apps no entienden rutas relativas).
 */
function etiquetasCompartir(string $titulo, string $descripcion, string $ruta = '/'): string {
    $base    = urlPublicaBlue();                       // https://dominio/Blue
    $esHttps = str_starts_with($base, 'https://');
    $metas   = [
        ['property', 'og:type', 'website'],
        ['property', 'og:locale', 'es_CO'],
        ['property', 'og:site_name', datoNegocio('nombre')],
        ['property', 'og:title', $titulo],
        ['property', 'og:description', $descripcion],
        ['property', 'og:url', $base . $ruta],
    ];

    $tarjeta = urlImagenCompartir();
    if ($tarjeta !== null) {
        $imagen  = $base . substr($tarjeta, strlen('/Blue'));
        $metas[] = ['property', 'og:image', $imagen];
        if ($esHttps) $metas[] = ['property', 'og:image:secure_url', $imagen];
        $metas[] = ['property', 'og:image:type', 'image/jpeg'];
        $metas[] = ['property', 'og:image:width', (string)COMPARTIR_ANCHO];
        $metas[] = ['property', 'og:image:height', (string)COMPARTIR_ALTO];
        $metas[] = ['property', 'og:image:alt', datoNegocio('nombre') . ' — ' . datoNegocio('hero_etiqueta')];
        $metas[] = ['name', 'twitter:card', 'summary_large_image'];
    } elseif (($logo = urlLogoNegocio()) !== null) {
        // Sin GD: al menos el logo (sale como miniatura pequeña).
        $metas[] = ['property', 'og:image', $base . substr($logo, strlen('/Blue'))];
        $metas[] = ['name', 'twitter:card', 'summary'];
    }

    $html = '';
    foreach ($metas as [$atributo, $nombre, $valor]) {
        $html .= '<meta ' . $atributo . '="' . $nombre . '" content="' . htmlspecialchars($valor, ENT_QUOTES, 'UTF-8') . "\">\n";
    }
    return $html;
}

// ── Dibujo de la tarjeta ──────────────────────────────────

/** Dibuja la tarjeta: degradado de la portada, logo en su círculo, nombre y frase. */
function crearImagenCompartir(string $destino): bool {
    $img = imagecreatetruecolor(COMPARTIR_ANCHO, COMPARTIR_ALTO);
    imagealphablending($img, true);

    // Fondo: el mismo degradado del encabezado de la portada (turquesa claro → rosa).
    fondoDegradadoCompartir($img, [[0.0, [212, 240, 236]], [0.6, [245, 232, 240]], [1.0, [252, 228, 228]]]);
    // Dos aros suaves de adorno, como en el sitio.
    circuloSuave($img, 1150, 40, 230, [255, 255, 255], 0.35);
    circuloSuave($img, 60, 640, 180, [255, 255, 255], 0.30);

    // Logo dentro del círculo oscuro, con un aro blanco alrededor.
    [$cx, $cy, $radio] = [280, 315, 165];
    circuloSuave($img, $cx, $cy, $radio + 10, [255, 255, 255], 1.0);
    circuloSuave($img, $cx, $cy, $radio, [26, 26, 26], 1.0);
    if (!pegarLogoCompartir($img, $cx, $cy, $radio)) {
        // Sin logo subido: la inicial del nombre en el turquesa de la marca.
        $inicial = mb_strtoupper(mb_substr(partesNombreNegocio()[0], 0, 1));
        textoCentrado($img, $inicial, fuenteCompartir('titulo'), 170, [91, 196, 184], $cx, $cy);
    }

    // Columna de texto.
    [$parte1, $parte2] = partesNombreNegocio();
    $x      = 520;
    $ancho  = COMPARTIR_ANCHO - $x - 70;
    $titulo = tamanoQueCabe($parte1, fuenteCompartir('titulo'), 124, $ancho);
    $frase  = lineasQueCaben(datoNegocio('hero_etiqueta'), fuenteCompartir('texto'), 32, $ancho, 2);

    // Alto del bloque para centrarlo en vertical.
    $alto = $titulo + ($parte2 !== '' ? 58 : 0) + 44 + count($frase) * 46 + 40 + 30;
    $y    = (int)((COMPARTIR_ALTO - $alto) / 2) + $titulo;

    imagettftext($img, $titulo, 0, $x - 4, $y, colorCompartir($img, [28, 112, 104]), fuenteCompartir('titulo'), $parte1);
    if ($parte2 !== '') {
        $y += 58;
        textoEspaciado($img, mb_strtoupper($parte2), fuenteCompartir('fuerte'), 28, [26, 26, 26], $x, $y, 11);
    }
    $y += 30;
    imagefilledrectangle($img, $x, $y, $x + 70, $y + 3, colorCompartir($img, [201, 168, 76]));   // filete dorado
    $y += 14;
    foreach ($frase as $linea) {
        $y += 46;
        imagettftext($img, 32, 0, $x, $y, colorCompartir($img, [58, 63, 69]), fuenteCompartir('texto'), $linea);
    }
    $y += 58;
    imagettftext($img, 21, 0, $x, $y, colorCompartir($img, [34, 126, 117]), fuenteCompartir('fuerte'), 'Reserva tu cita en línea');

    $ok = imagejpeg($img, $destino, COMPARTIR_CALIDAD);
    return $ok;
}

/** Degradado horizontal con varias paradas: [[posición 0–1, [r,g,b]], …]. */
function fondoDegradadoCompartir(GdImage $img, array $paradas): void {
    for ($x = 0; $x < COMPARTIR_ANCHO; $x++) {
        $t = $x / (COMPARTIR_ANCHO - 1);
        for ($i = 0; $i < count($paradas) - 1 && $t > $paradas[$i + 1][0]; $i++);
        [$p0, $c0] = $paradas[$i];
        [$p1, $c1] = $paradas[min($i + 1, count($paradas) - 1)];
        $f = $p1 > $p0 ? ($t - $p0) / ($p1 - $p0) : 0;
        $rgb = array_map(fn($a, $b) => (int)round($a + ($b - $a) * $f), $c0, $c1);
        imageline($img, $x, 0, $x, COMPARTIR_ALTO - 1, colorCompartir($img, $rgb));
    }
}

/** Círculo con borde suavizado (GD no suaviza los círculos rellenos por sí solo). */
function circuloSuave(GdImage $img, int $cx, int $cy, int $radio, array $rgb, float $opacidad): void {
    $x0 = max(0, $cx - $radio - 1); $x1 = min(COMPARTIR_ANCHO - 1, $cx + $radio + 1);
    $y0 = max(0, $cy - $radio - 1); $y1 = min(COMPARTIR_ALTO - 1, $cy + $radio + 1);
    for ($y = $y0; $y <= $y1; $y++) {
        for ($x = $x0; $x <= $x1; $x++) {
            $cobertura = max(0.0, min(1.0, $radio + 0.5 - hypot($x - $cx, $y - $cy))) * $opacidad;
            if ($cobertura <= 0) continue;
            $fondo = imagecolorat($img, $x, $y);
            $mezcla = [
                (int)round((($fondo >> 16) & 0xFF) * (1 - $cobertura) + $rgb[0] * $cobertura),
                (int)round((($fondo >> 8) & 0xFF) * (1 - $cobertura) + $rgb[1] * $cobertura),
                (int)round(($fondo & 0xFF) * (1 - $cobertura) + $rgb[2] * $cobertura),
            ];
            imagesetpixel($img, $x, $y, ($mezcla[0] << 16) | ($mezcla[1] << 8) | $mezcla[2]);
        }
    }
}

/** Pone el logo subido, recortado en redondo, dentro del círculo. false si no hay logo. */
function pegarLogoCompartir(GdImage $img, int $cx, int $cy, int $radio): bool {
    if (urlLogoNegocio() === null) return false;
    $temporal = tempnam(sys_get_temp_dir(), 'blue_logo');
    $lado     = $radio * 2;
    $ok       = crearIconoRedondo(carpetaMarca() . '/' . basename(datoNegocio('logo')), $temporal, $lado);
    $logo     = $ok ? @imagecreatefrompng($temporal) : false;
    @unlink($temporal);
    if (!$logo) return false;
    imagecopy($img, $logo, $cx - $radio, $cy - $radio, 0, 0, $lado, $lado);
    return true;
}

function colorCompartir(GdImage $img, array $rgb): int {
    return imagecolorallocate($img, $rgb[0], $rgb[1], $rgb[2]);
}

/** Ancho en píxeles de un texto. */
function anchoTexto(string $texto, string $fuente, float $tamano): int {
    $caja = imagettfbbox($tamano, 0, $fuente, $texto);
    return (int)abs($caja[2] - $caja[0]);
}

/** El tamaño más grande (desde $maximo) con el que el texto cabe en $ancho. */
function tamanoQueCabe(string $texto, string $fuente, int $maximo, int $ancho): int {
    for ($tamano = $maximo; $tamano > 40 && anchoTexto($texto, $fuente, $tamano) > $ancho; $tamano -= 4);
    return $tamano;
}

/** Parte el texto en líneas que caben en $ancho (máximo $lineas; la última se corta con «…»). */
function lineasQueCaben(string $texto, string $fuente, float $tamano, int $ancho, int $lineas): array {
    $resultado = [];
    $actual    = '';
    foreach (preg_split('/\s+/u', trim($texto)) ?: [] as $palabra) {
        $prueba = $actual === '' ? $palabra : "{$actual} {$palabra}";
        if ($actual !== '' && anchoTexto($prueba, $fuente, $tamano) > $ancho) {
            $resultado[] = $actual;
            $actual      = $palabra;
        } else {
            $actual = $prueba;
        }
    }
    if ($actual !== '') $resultado[] = $actual;
    if (count($resultado) === 2) {
        $resultado = repartirEnDosLineas(implode(' ', $resultado), $fuente, $tamano, $ancho) ?? $resultado;
    }
    if (count($resultado) > $lineas) {
        $resultado = array_slice($resultado, 0, $lineas);
        $resultado[$lineas - 1] = rtrim($resultado[$lineas - 1], ' .,;') . '…';
    }
    return $resultado;
}

/**
 * Dos líneas de largo parecido, para que no quede una palabra sola abajo
 * («Tu momento de bienestar / te espera» en vez de «… bienestar te / espera»).
 * null si ningún corte cabe en el ancho.
 */
function repartirEnDosLineas(string $texto, string $fuente, float $tamano, int $ancho): ?array {
    $palabras = preg_split('/\s+/u', trim($texto)) ?: [];
    $mejor = null;
    $mejorAncho = PHP_INT_MAX;
    for ($corte = 1; $corte < count($palabras); $corte++) {
        $lineas = [implode(' ', array_slice($palabras, 0, $corte)), implode(' ', array_slice($palabras, $corte))];
        $mayor  = max(anchoTexto($lineas[0], $fuente, $tamano), anchoTexto($lineas[1], $fuente, $tamano));
        if ($mayor <= $ancho && $mayor < $mejorAncho) {
            $mejor = $lineas;
            $mejorAncho = $mayor;
        }
    }
    return $mejor;
}

/** Texto centrado en un punto (para la inicial dentro del círculo). */
function textoCentrado(GdImage $img, string $texto, string $fuente, float $tamano, array $rgb, int $cx, int $cy): void {
    $caja = imagettfbbox($tamano, 0, $fuente, $texto);
    $x = $cx - (int)(($caja[2] + $caja[0]) / 2);
    $y = $cy - (int)(($caja[7] + $caja[1]) / 2);
    imagettftext($img, $tamano, 0, $x, $y, colorCompartir($img, $rgb), $fuente, $texto);
}

/** Texto con espacio entre letras (GD no tiene letter-spacing): «T H E R A P Y». */
function textoEspaciado(GdImage $img, string $texto, string $fuente, float $tamano, array $rgb, int $x, int $y, int $espacio): void {
    $color = colorCompartir($img, $rgb);
    foreach (mb_str_split($texto) as $letra) {
        $caja = imagettftext($img, $tamano, 0, $x, $y, $color, $fuente, $letra);
        $x    = $caja[2] + $espacio;
    }
}
