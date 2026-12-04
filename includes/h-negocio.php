<?php
/**
 * h-negocio.php — Datos, marca y políticas del negocio.
 * Se usan en el sitio público, el wizard, la vista de la cita, los correos y el panel.
 *
 * Los valores de fábrica están en config/negocio.php; lo que se cambie en
 * Configuración (tabla `settings`, h-ajustes.php) manda sobre ellos.
 */

require_once __DIR__ . '/../config/db.php';

/** Toda la configuración del negocio, leída una sola vez por petición. */
function configNegocio(bool $recargar = false): array {
    static $datos = null;
    if ($datos === null || $recargar) {
        $datos = array_merge(require __DIR__ . '/../config/negocio.php', ajustesGuardados());
    }
    return $datos;
}

/** Lo guardado desde el panel. Sin base o sin migración, el sitio sigue con los de fábrica. */
function ajustesGuardados(): array {
    try {
        return getDB()->query('SELECT clave, valor FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Throwable $e) {
        return [];
    }
}

// ── Marca ─────────────────────────────────────────────────

/** Carpeta física del logo subido. */
function carpetaMarca(): string {
    $dir = __DIR__ . '/../assets/img/marca';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    return $dir;
}

/** URL del logo subido; null = se dibuja la marca por defecto. */
function urlLogoNegocio(): ?string {
    $archivo = basename(datoNegocio('logo'));
    if ($archivo === '' || !is_file(carpetaMarca() . '/' . $archivo)) return null;
    return '/Blue/assets/img/marca/' . rawurlencode($archivo);
}

/** Nombre en dos partes para el logotipo de texto: ['Blue', 'Therapy']. */
function partesNombreNegocio(): array {
    $partes = explode(' ', trim(datoNegocio('nombre')), 2);
    return [$partes[0], $partes[1] ?? ''];
}

/**
 * El logo subido para ir DENTRO del círculo de la marca: lo llena y lo recorta en
 * redondo. '' si no hay logo (cada página dibuja entonces su ícono de siempre).
 * El nombre del negocio va siempre al lado del círculo; por eso el alt queda vacío.
 */
function selloLogoNegocio(): string {
    $url = urlLogoNegocio();
    if ($url === null) return '';
    return '<img class="marca-sello" src="' . htmlspecialchars($url, ENT_QUOTES) . '" alt=""'
         . ' style="display:block;width:100%;height:100%;object-fit:cover;border-radius:50%">';
}

/** Ícono por defecto del círculo (el pin turquesa del logo). */
function iconoMarcaPorDefecto(int $lado): string {
    return '<svg width="' . $lado . '" height="' . $lado . '" viewBox="0 0 24 24" fill="#5bc4b8" aria-hidden="true">'
         . '<path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5c-1.38 0-2.5-1.12-2.5-2.5S10.62 6.5 12 6.5s2.5 1.12 2.5 2.5S13.38 11.5 12 11.5z"/></svg>';
}

/** Marca completa (círculo + nombre) con estilos propios, para informes y comprobantes impresos. */
function marcaEnLinea(int $lado = 40): string {
    [$parte1, $parte2] = partesNombreNegocio();
    $sello = selloLogoNegocio() ?: iconoMarcaPorDefecto((int)round($lado / 2));
    return '<span style="display:inline-flex;align-items:center;gap:10px">'
         . '<span style="display:flex;align-items:center;justify-content:center;flex-shrink:0;width:' . $lado . 'px;height:' . $lado
         . 'px;border-radius:50%;background:#1a1a1a;overflow:hidden">' . $sello . '</span>'
         . '<span style="display:flex;flex-direction:column;line-height:1.1">'
         . '<span style="font-family:\'Playfair Display\',serif;font-style:italic;font-size:19px;color:#1c7068">' . htmlspecialchars($parte1, ENT_QUOTES) . '</span>'
         . '<span style="font-size:9px;letter-spacing:3px;text-transform:uppercase;color:#1a1a1a">' . htmlspecialchars($parte2, ENT_QUOTES) . '</span>'
         . '</span></span>';
}

/** <link rel="icon"> con el logo subido (vacío si no hay). */
function enlaceIconoNegocio(): string {
    $url = urlIconoRedondoNegocio() ?? urlLogoNegocio();
    return $url === null ? '' : '<link rel="icon" href="' . htmlspecialchars($url, ENT_QUOTES) . '">';
}

/** Nombre del ícono redondo que corresponde a un logo: logo_x.jpg → icono_logo_x.png. */
function nombreIconoRedondo(string $logo): string {
    return 'icono_' . pathinfo(basename($logo), PATHINFO_FILENAME) . '.png';
}

/**
 * URL del ícono de la pestaña: una copia del logo recortada en círculo, con las
 * esquinas transparentes (el navegador no deja redondear el favicon con estilos).
 * Se crea la primera vez que se pide. null si no hay logo o no se pudo crear.
 */
function urlIconoRedondoNegocio(): ?string {
    if (urlLogoNegocio() === null) return null;
    $logo   = carpetaMarca() . '/' . basename(datoNegocio('logo'));
    $nombre = nombreIconoRedondo($logo);
    $icono  = carpetaMarca() . '/' . $nombre;
    if (!is_file($icono) && !crearIconoRedondo($logo, $icono)) return null;
    return '/Blue/assets/img/marca/' . rawurlencode($nombre);
}

/** Recorta la imagen al centro, la pasa a $lado × $lado y la deja redonda (borde suavizado). */
function crearIconoRedondo(string $origen, string $destino, int $lado = 128): bool {
    if (!function_exists('imagecreatetruecolor')) return false;
    $tipo = @getimagesize($origen)[2] ?? 0;
    $src  = match ($tipo) {
        IMAGETYPE_PNG  => @imagecreatefrompng($origen),
        IMAGETYPE_JPEG => @imagecreatefromjpeg($origen),
        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($origen) : false,
        default        => false,
    };
    if (!$src) return false;

    $corte = min(imagesx($src), imagesy($src));
    $dst   = imagecreatetruecolor($lado, $lado);
    imagealphablending($dst, false);
    imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    imagecopyresampled($dst, $src, 0, 0, (int)((imagesx($src) - $corte) / 2), (int)((imagesy($src) - $corte) / 2),
                       $lado, $lado, $corte, $corte);

    // Fuera del círculo, transparente; en el borde, un pixel de transición.
    $centro = ($lado - 1) / 2;
    $radio  = $lado / 2;
    for ($y = 0; $y < $lado; $y++) {
        for ($x = 0; $x < $lado; $x++) {
            $cobertura = max(0.0, min(1.0, $radio - hypot($x - $centro, $y - $centro)));
            if ($cobertura >= 1.0) continue;
            $c     = imagecolorat($dst, $x, $y);
            $alpha = (int)round(127 - (127 - (($c >> 24) & 0x7F)) * $cobertura);
            imagesetpixel($dst, $x, $y, ($alpha << 24) | ($c & 0xFFFFFF));
        }
    }
    return imagepng($dst, $destino);
}

/**
 * Franja oscura de la portada: datos que salen del propio sistema, nunca
 * cifras escritas a mano (clientes, calificación… serían inventadas).
 * @return array [['valor' => '24/7', 'etiqueta' => 'Reserva en línea', 'icono' => '<path…>'], …]
 */
function datosDePortada(): array {
    $datos = [[
        'valor' => '24/7', 'etiqueta' => 'Reserva en línea',
        'icono' => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
    ]];

    try {
        $db = getDB();
        $servicios = (int)$db->query('SELECT COUNT(*) FROM services WHERE active = 1 AND is_assessment = 0')->fetchColumn();
        if ($servicios > 0) {
            $datos[] = ['valor' => (string)$servicios, 'etiqueta' => $servicios === 1 ? 'Servicio para elegir' : 'Servicios para elegir',
                        'icono' => '<path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"/>'];
        }
        $valoracionGratis = (int)$db->query('SELECT COUNT(*) FROM services WHERE active = 1 AND is_assessment = 1 AND price = 0')->fetchColumn();
        if ($valoracionGratis > 0) {
            $datos[] = ['valor' => 'Gratis', 'etiqueta' => 'Cita de valoración',
                        'icono' => '<path d="M20 12v10H4V12"/><path d="M2 7h20v5H2z"/><path d="M12 22V7"/><path d="M12 7H7.5a2.5 2.5 0 010-5C11 2 12 7 12 7zM12 7h4.5a2.5 2.5 0 000-5C13 2 12 7 12 7z"/>'];
        }
    } catch (Throwable $e) {
        // Sin base, la portada sigue con lo que no depende de ella.
    }

    if (horasMinimasCancelacion() > 0) {
        $datos[] = ['valor' => horasMinimasCancelacion() . ' h', 'etiqueta' => 'De aviso para cancelar sin costo',
                    'icono' => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>'];
    }
    return $datos;
}

/** Redes configuradas: ['Instagram' => url, …]. */
function redesDelNegocio(): array {
    return array_filter([
        'Instagram' => datoNegocio('instagram'),
        'Facebook'  => datoNegocio('facebook'),
        'TikTok'    => datoNegocio('tiktok'),
    ]);
}

/** Un dato de contacto del negocio: 'nombre' · 'telefono' · 'correo' · 'direccion' · 'horario'. */
function datoNegocio(string $clave): string {
    return (string)(configNegocio()[$clave] ?? '');
}

/** Teléfono del negocio solo con dígitos y con indicativo, para enlaces wa.me y tel:. */
function telefonoNegocioDigitos(): string {
    $telefono = datoNegocio('telefono');
    return formatearTelefonoWhatsapp($telefono) ?? preg_replace('/\D+/', '', $telefono);
}

/** Indicativo que se antepone a los celulares locales de 10 dígitos (Colombia). */
const PREFIJO_PAIS_TELEFONO = '57';

/**
 * Teléfono de un cliente en el formato de los enlaces wa.me: solo dígitos y con
 * código de país. "300 123 4567" → "573001234567". null si no parece un número.
 *
 * Solo arma el enlace que abre WhatsApp en el dispositivo del equipo: el sistema
 * no envía mensajes por su cuenta.
 */
function formatearTelefonoWhatsapp(string $telefono): ?string {
    $digitos = preg_replace('/\D+/', '', $telefono);

    // Celular colombiano sin indicativo: 10 dígitos que empiezan por 3.
    if (strlen($digitos) === 10 && $digitos[0] === '3') {
        return PREFIJO_PAIS_TELEFONO . $digitos;
    }
    return strlen($digitos) >= 11 && strlen($digitos) <= 15 ? $digitos : null;
}

/** Minutos que ocupa en la agenda una cita de «Otro servicio» (mínimo 15). */
function duracionOtroServicio(): int {
    return max(15, (int)(configNegocio()['otro_servicio_minutos'] ?? 30));
}

/** Horas tras las que un pedido de la tienda sin pagar se anula solo (0 = nunca). */
function horasPedidoSinPago(): int {
    return max(0, (int)(configNegocio()['horas_pedido_sin_pago'] ?? 48));
}

/** Horas mínimas de anticipación para que el cliente cancele su cita (política del negocio). */
function horasMinimasCancelacion(): int {
    return max(0, (int)(configNegocio()['horas_minimas_cancelacion'] ?? 24));
}
