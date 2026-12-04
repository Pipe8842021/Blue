<?php
/**
 * h-vip.php — Clientes VIP.
 *
 * El administrador registra el documento del cliente (admin/clients.php; nadie
 * más lo llena) y lo marca como VIP. Sin documento no puede ser VIP.
 * En la reserva en línea, el VIP escribe su teléfono + su número de documento:
 * no paga abono y la cita entra confirmada.
 *
 * Se piden los dos datos porque la página de reservas no tiene inicio de
 * sesión: con solo el teléfono, cualquiera que lo conozca reservaría gratis a
 * nombre del VIP.
 */

require_once __DIR__ . '/h-negocio.php';   // formatearTelefonoWhatsapp()

// Cédula, cédula de extranjería o pasaporte, ya sin puntos ni guiones (= clients.document).
const DOCUMENTO_MIN_CARACTERES = 5;
const DOCUMENTO_MAX_CARACTERES = 15;

// Intentos con documento errado que admite una misma sesión antes de pausarla.
const VIP_INTENTOS_MAXIMOS = 5;
const VIP_BLOQUEO_SEGUNDOS = 900;

// Citas por venir que un VIP puede tener apartadas a la vez por la página:
// si alguien más conoce sus datos, no puede llenar la agenda.
const VIP_CITAS_PROXIMAS_MAXIMAS = 3;

// ── Documento ─────────────────────────────────────────────

/** «1.023.456-78» → «102345678»; «pe 12345» → «PE12345». */
function normalizarDocumento(string $crudo): string {
    return preg_replace('/[^A-Z0-9]/', '', strtoupper($crudo));
}

function documentoTieneFormato(string $documento): bool {
    return (bool)preg_match(
        '/^[A-Z0-9]{' . DOCUMENTO_MIN_CARACTERES . ',' . DOCUMENTO_MAX_CARACTERES . '}$/',
        $documento
    );
}

/** Para mostrar: «1023456789» → «1.023.456.789»; con letras se deja igual. */
function documentoLegible(?string $documento): string {
    $documento = (string)$documento;
    return ctype_digit($documento) ? number_format((float)$documento, 0, ',', '.') : $documento;
}

/** Teléfono para comparar: «+57 300 123 4567» y «3001234567» dan lo mismo. */
function telefonoComparable(string $telefono): string {
    return formatearTelefonoWhatsapp($telefono) ?? preg_replace('/\D+/', '', $telefono);
}

// ── Panel: documento y marca VIP ──────────────────────────

/**
 * ¿Se pueden guardar este documento y esta marca VIP? null si todo está bien,
 * o el mensaje para el administrador. $documento ya normalizado.
 * $clienteId = 0 para un cliente nuevo.
 */
function errorDatosVip(PDO $db, int $clienteId, string $documento, bool $esVip): ?string {
    if ($documento === '') {
        return $esVip ? 'Para marcarlo como VIP registra su documento: con él y su teléfono reserva sin abono.' : null;
    }
    if (!documentoTieneFormato($documento)) {
        return 'El documento debe tener entre ' . DOCUMENTO_MIN_CARACTERES . ' y ' . DOCUMENTO_MAX_CARACTERES . ' letras o números.';
    }
    $repetido = $db->prepare('SELECT name FROM clients WHERE document = ? AND id <> ? LIMIT 1');
    $repetido->execute([$documento, $clienteId]);
    $otro = $repetido->fetchColumn();
    return $otro === false ? null : "Ese documento ya está registrado para {$otro}.";
}

/**
 * Guarda el documento y la marca VIP de un cliente.
 * Quitarle el VIP no borra su documento.
 * @throws RuntimeException con el mensaje para el administrador si algo no cuadra
 */
function guardarDatosVip(PDO $db, int $clienteId, string $documento, bool $esVip): void {
    $documento = normalizarDocumento($documento);
    $error = errorDatosVip($db, $clienteId, $documento, $esVip);
    if ($error !== null) throw new RuntimeException($error);

    $db->prepare('UPDATE clients SET document = ?, is_vip = ? WHERE id = ?')
       ->execute([$documento !== '' ? $documento : null, $esVip ? 1 : 0, $clienteId]);
}

// ── Reserva en línea ──────────────────────────────────────

/**
 * ¿Teléfono + documento corresponden a un cliente VIP? Devuelve su id o null.
 * Ambos se comparan normalizados: el formato con que los escriba no importa.
 */
function clienteVipDeReserva(PDO $db, string $telefono, string $documento): ?int {
    $documento = normalizarDocumento($documento);
    if (!documentoTieneFormato($documento)) return null;

    $buscar = $db->prepare('SELECT id, phone FROM clients WHERE document = ? AND is_vip = 1 LIMIT 1');
    $buscar->execute([$documento]);
    $cliente = $buscar->fetch();
    if (!$cliente) return null;

    $esSuTelefono = telefonoComparable($telefono) !== ''
        && hash_equals(telefonoComparable((string)$cliente['phone']), telefonoComparable($telefono));
    return $esSuTelefono ? (int)$cliente['id'] : null;
}

/** Citas del cliente de hoy en adelante que siguen activas. */
function citasProximasDeCliente(PDO $db, int $clienteId): int {
    $contar = $db->prepare(
        "SELECT COUNT(*) FROM appointments
          WHERE client_id = ? AND date >= CURDATE() AND status IN ('pending', 'confirmed')"
    );
    $contar->execute([$clienteId]);
    return (int)$contar->fetchColumn();
}

// ── Límite de intentos por sesión ─────────────────────────

/** ¿La sesión agotó sus intentos con documento errado? Pasado el bloqueo, se reinicia. */
function intentosVipAgotados(): bool {
    $registro = $_SESSION['vip_fallidos'] ?? null;
    if (!$registro) return false;
    if (time() - (int)$registro['desde'] > VIP_BLOQUEO_SEGUNDOS) {
        unset($_SESSION['vip_fallidos']);
        return false;
    }
    return (int)$registro['veces'] >= VIP_INTENTOS_MAXIMOS;
}

function registrarIntentoVipFallido(): void {
    $registro = $_SESSION['vip_fallidos'] ?? ['veces' => 0, 'desde' => time()];
    $_SESSION['vip_fallidos'] = ['veces' => (int)$registro['veces'] + 1, 'desde' => (int)$registro['desde']];
}
