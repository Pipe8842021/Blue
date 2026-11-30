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

/** <img> del logo subido, o '' si no hay (entonces cada página dibuja su marca por defecto). */
function imagenLogoNegocio(int $alto, string $clase = ''): string {
    $url = urlLogoNegocio();
    if ($url === null) return '';
    return '<img class="marca-logo' . ($clase !== '' ? ' ' . htmlspecialchars($clase, ENT_QUOTES) : '') . '" src="'
         . htmlspecialchars($url, ENT_QUOTES) . '" alt="' . htmlspecialchars(datoNegocio('nombre'), ENT_QUOTES)
         . '" style="display:block;height:' . $alto . 'px;width:auto;max-width:190px;object-fit:contain">';
}

/** <link rel="icon"> con el logo subido (vacío si no hay). */
function enlaceIconoNegocio(): string {
    $url = urlLogoNegocio();
    return $url === null ? '' : '<link rel="icon" href="' . htmlspecialchars($url, ENT_QUOTES) . '">';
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
