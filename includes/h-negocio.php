<?php
/**
 * h-negocio.php — Datos y políticas del negocio (config/negocio.php).
 * Se usan en el sitio público, el wizard, la vista de la cita y los correos.
 */

/** Toda la configuración del negocio, leída una sola vez por petición. */
function configNegocio(): array {
    static $datos = null;
    $datos ??= require __DIR__ . '/../config/negocio.php';
    return $datos;
}

/** Un dato de contacto del negocio: 'nombre' · 'telefono' · 'correo' · 'direccion' · 'horario'. */
function datoNegocio(string $clave): string {
    return (string)(configNegocio()[$clave] ?? '');
}

/** Teléfono del negocio solo con dígitos, para enlaces wa.me y tel:. */
function telefonoNegocioDigitos(): string {
    return preg_replace('/\D+/', '', datoNegocio('telefono'));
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
