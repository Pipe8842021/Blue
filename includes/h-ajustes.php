<?php
/**
 * h-ajustes.php — Lo que se edita en Configuración: campos, validación, guardado y logo.
 * Responsable: Felipe.
 *
 * La lectura vive en h-negocio.php (datoNegocio()); aquí solo se escribe. Para sumar un
 * dato editable basta agregarlo a camposAjustes() y su valor de fábrica en config/negocio.php.
 */

require_once __DIR__ . '/h-negocio.php';
require_once __DIR__ . '/h-catalogo.php';   // guardarImagenSubida(), eliminarImagenDe()

const LOGO_TAMANO_MAX = 1048576;   // 1 MB
const LOGO_LADO_MIN   = 64;        // px

/** Grupos y campos editables. tipo: texto · parrafo · telefono · correo · enlace · entero */
function camposAjustes(): array {
    return [
        'negocio' => [
            'nombre'    => ['etiqueta' => 'Nombre del negocio', 'tipo' => 'texto', 'max' => 60, 'requerido' => true, 'ayuda' => 'Aparece en el sitio, los correos y el panel.'],
            'telefono'  => ['etiqueta' => 'Teléfono / WhatsApp', 'tipo' => 'telefono', 'max' => 30, 'requerido' => true, 'ayuda' => 'A este número escriben los clientes desde los botones de WhatsApp.'],
            'correo'    => ['etiqueta' => 'Correo de contacto', 'tipo' => 'correo', 'max' => 150, 'requerido' => true],
            'direccion' => ['etiqueta' => 'Dirección', 'tipo' => 'texto', 'max' => 200, 'requerido' => true],
            'horario'   => ['etiqueta' => 'Horario de atención', 'tipo' => 'texto', 'max' => 120, 'requerido' => true, 'ayuda' => 'Es el texto que se muestra. Los cupos de la agenda salen del horario de cada profesional.'],
            'instagram' => ['etiqueta' => 'Instagram', 'tipo' => 'enlace', 'max' => 200, 'dominio' => 'instagram.com', 'ayuda' => 'Enlace completo. Vacío = no se muestra.'],
            'facebook'  => ['etiqueta' => 'Facebook', 'tipo' => 'enlace', 'max' => 200, 'dominio' => 'facebook.com'],
            'tiktok'    => ['etiqueta' => 'TikTok', 'tipo' => 'enlace', 'max' => 200, 'dominio' => 'tiktok.com'],
            'razon_social' => ['etiqueta' => 'Razón social o titular', 'tipo' => 'texto', 'max' => 120, 'ayuda' => 'Tal como figura en el RUT o en la Cámara de Comercio. Aparece en la información legal del sitio.'],
            'nit'          => ['etiqueta' => 'NIT o cédula', 'tipo' => 'nit', 'max' => 20, 'ayuda' => 'Ejemplo: 900.123.456-7. Vacío = se muestra «pendiente de publicar».'],
            'permisos'     => ['etiqueta' => 'Permisos y licencias', 'tipo' => 'parrafo', 'max' => 1500, 'ayuda' => 'Registros sanitarios, licencias y datos de las profesionales. Un permiso por renglón. Vacío = «Próximamente».'],
        ],
        'inicio' => [
            'hero_etiqueta'      => ['etiqueta' => 'Frase corta de arriba', 'tipo' => 'texto', 'max' => 60],
            'hero_titulo'        => ['etiqueta' => 'Título de la portada', 'tipo' => 'texto', 'max' => 80, 'requerido' => true],
            'hero_destacado'     => ['etiqueta' => 'Palabra resaltada al final', 'tipo' => 'texto', 'max' => 30, 'ayuda' => 'Se muestra en color al final del título.'],
            'hero_texto'         => ['etiqueta' => 'Texto de la portada', 'tipo' => 'parrafo', 'max' => 300, 'requerido' => true],
            'lema'               => ['etiqueta' => 'Texto del pie de página', 'tipo' => 'parrafo', 'max' => 200],
        ],
        'reglas' => [
            'horas_minimas_cancelacion' => ['etiqueta' => 'Horas mínimas para que el cliente cancele', 'tipo' => 'entero', 'min' => 0, 'max' => 168, 'requerido' => true, 'ayuda' => 'Cancelar a tiempo deja el abono por devolver; después solo cancela el equipo.'],
            'otro_servicio_minutos'     => ['etiqueta' => 'Minutos que ocupa «Otro servicio»', 'tipo' => 'entero', 'min' => 15, 'max' => 240, 'requerido' => true, 'ayuda' => 'Tiempo que se aparta en la agenda para un servicio fuera del catálogo.'],
            'horas_pedido_sin_pago'     => ['etiqueta' => 'Horas para anular un pedido sin pagar', 'tipo' => 'entero', 'min' => 0, 'max' => 720, 'requerido' => true, 'ayuda' => '0 = nunca se anulan solos.'],
        ],
    ];
}

/** ¿El enlace es https y del dominio esperado (o un subdominio)? */
function enlaceDeRedValido(string $url, string $dominio): bool {
    if (!filter_var($url, FILTER_VALIDATE_URL)) return false;
    $partes = parse_url($url);
    $host   = strtolower($partes['host'] ?? '');
    return strtolower($partes['scheme'] ?? '') === 'https' && ($host === $dominio || str_ends_with($host, '.' . $dominio));
}

/** Mensaje de error de un valor ya recortado, o null si es válido. */
function errorDeCampo(array $campo, string $valor): ?string {
    if ($valor === '') return empty($campo['requerido']) ? null : 'Este dato es obligatorio.';
    if ($campo['tipo'] === 'entero') {
        $dentro = ctype_digit($valor) && (int)$valor >= $campo['min'] && (int)$valor <= $campo['max'];
        return $dentro ? null : "Escribe un número entero entre {$campo['min']} y {$campo['max']}.";
    }
    if (mb_strlen($valor) > $campo['max']) return "Máximo {$campo['max']} caracteres.";

    return match ($campo['tipo']) {
        'correo'   => filter_var($valor, FILTER_VALIDATE_EMAIL) ? null : 'El correo no es válido.',
        'telefono' => preg_match('/^\+?[0-9 ()\-]{7,}$/', $valor) && strlen(preg_replace('/\D+/', '', $valor)) >= 7
                      ? null : 'Escribe un teléfono válido, por ejemplo +57 300 123 4567.',
        'enlace'   => enlaceDeRedValido($valor, $campo['dominio']) ? null : "Pega el enlace completo de {$campo['dominio']} (empieza por https://).",
        'nit'      => preg_match('/^\d[\d.]{4,16}(-\d)?$/', $valor) ? null : 'Escribe solo números, puntos y el dígito de verificación, por ejemplo 900.123.456-7.',
        default    => null,
    };
}

/**
 * Limpia espacios. Los párrafos conservan sus renglones (máximo una línea en blanco
 * seguida); el resto de campos queda en una sola línea.
 */
function normalizarValorAjuste(string $crudo, string $tipo): string {
    $texto = str_replace(["\r\n", "\r"], "\n", $crudo);
    if ($tipo !== 'parrafo') return trim((string)preg_replace('/\s+/u', ' ', $texto));

    $texto = (string)preg_replace(['/[^\S\n]+/u', '/ ?\n ?/', '/\n{3,}/'], [' ', "\n", "\n\n"], $texto);
    return trim($texto);
}

/**
 * Revisa lo que llega de un formulario. Solo considera los campos del grupo.
 * @return array ['errores' => [clave => mensaje], 'valores' => [clave => texto]]
 */
function validarAjustes(string $grupo, array $post): array {
    $errores = [];
    $valores = [];
    foreach (camposAjustes()[$grupo] ?? [] as $clave => $campo) {
        $crudo = $post[$clave] ?? '';
        if (!is_scalar($crudo)) {
            $errores[$clave] = 'El valor no es válido.';
            continue;
        }
        $valor = normalizarValorAjuste((string)$crudo, $campo['tipo']);
        $error = errorDeCampo($campo, $valor);
        if ($error !== null) $errores[$clave] = $error;
        $valores[$clave] = $valor;
    }
    return ['errores' => $errores, 'valores' => $valores];
}

/** Escribe un ajuste (crea o reemplaza). */
function escribirAjuste(PDO $db, string $clave, string $valor, ?int $usuarioId): void {
    $db->prepare(
        'INSERT INTO settings (clave, valor, updated_by) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE valor = VALUES(valor), updated_by = VALUES(updated_by)'
    )->execute([$clave, $valor, $usuarioId]);
}

/**
 * Guarda un grupo completo. Si algún campo está mal no se guarda ninguno.
 * @return array ['ok' => bool, 'msg' => string, 'errores' => array]
 */
function guardarAjustes(PDO $db, string $grupo, array $post, int $usuarioId): array {
    $campos = camposAjustes()[$grupo] ?? null;
    if ($campos === null) return ['ok' => false, 'msg' => 'Sección desconocida.', 'errores' => []];

    ['errores' => $errores, 'valores' => $valores] = validarAjustes($grupo, $post);
    if ($errores) {
        $primero = array_key_first($errores);
        return ['ok' => false, 'msg' => $campos[$primero]['etiqueta'] . ': ' . $errores[$primero], 'errores' => $errores];
    }

    try {
        $db->beginTransaction();
        foreach ($valores as $clave => $valor) escribirAjuste($db, $clave, $valor, $usuarioId);
        $db->commit();
    } catch (PDOException $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('[Blue/Ajustes] ' . $e->getMessage());
        return ['ok' => false, 'msg' => 'No se pudo guardar. ¿Ya corriste la migración 03_agenda.sql?', 'errores' => []];
    }
    configNegocio(true);
    return ['ok' => true, 'msg' => 'Cambios guardados. Ya se ven en el sitio.', 'errores' => []];
}

// ── Logo ──────────────────────────────────────────────────

/** Motivo por el que un archivo no sirve como logo, o null si sirve. */
function validarArchivoLogo(array $archivo): ?string {
    $estado = $archivo['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($estado === UPLOAD_ERR_NO_FILE) return 'Elige una imagen para el logo.';
    if ($estado !== UPLOAD_ERR_OK)      return 'No se pudo subir la imagen. Prueba con una más liviana.';
    if (($archivo['size'] ?? 0) > LOGO_TAMANO_MAX) return 'El logo supera el máximo de 1 MB.';

    $extension = strtolower(pathinfo((string)($archivo['name'] ?? ''), PATHINFO_EXTENSION));
    if (!isset(extensionesImagenPermitidas()[$extension])) return 'Usa una imagen PNG, JPG o WEBP.';

    $medidas = @getimagesize((string)$archivo['tmp_name']);
    if (!$medidas || !in_array($medidas['mime'], extensionesImagenPermitidas(), true)) return 'El archivo no es una imagen válida.';
    if (min($medidas[0], $medidas[1]) < LOGO_LADO_MIN) return 'La imagen es muy pequeña: mínimo ' . LOGO_LADO_MIN . ' píxeles por lado.';
    return null;
}

/** Sube el logo nuevo, lo deja activo y borra el anterior. */
function guardarLogoNegocio(PDO $db, array $archivo, int $usuarioId): array {
    $error = validarArchivoLogo($archivo);
    if ($error !== null) return ['ok' => false, 'msg' => $error];

    $anterior = datoNegocio('logo');
    $subida   = guardarImagenSubida($archivo, carpetaMarca(), 'logo', LOGO_TAMANO_MAX);
    if (!$subida['ok'] || $subida['file'] === null) return ['ok' => false, 'msg' => $subida['error'] ?? 'No se pudo guardar el logo.'];

    try {
        escribirAjuste($db, 'logo', $subida['file'], $usuarioId);
    } catch (PDOException $e) {
        eliminarImagenDe(carpetaMarca(), $subida['file']);
        error_log('[Blue/Ajustes] ' . $e->getMessage());
        return ['ok' => false, 'msg' => 'No se pudo guardar el logo.'];
    }
    eliminarImagenDe(carpetaMarca(), $anterior);
    if ($anterior !== '') eliminarImagenDe(carpetaMarca(), nombreIconoRedondo($anterior));   // su ícono de la pestaña
    configNegocio(true);
    return ['ok' => true, 'msg' => 'Logo actualizado.'];
}

function quitarLogoNegocio(PDO $db, int $usuarioId): array {
    $anterior = datoNegocio('logo');
    escribirAjuste($db, 'logo', '', $usuarioId);
    eliminarImagenDe(carpetaMarca(), $anterior);
    if ($anterior !== '') eliminarImagenDe(carpetaMarca(), nombreIconoRedondo($anterior));   // su ícono de la pestaña
    configNegocio(true);
    return ['ok' => true, 'msg' => 'Logo quitado: se usa la marca por defecto.'];
}
