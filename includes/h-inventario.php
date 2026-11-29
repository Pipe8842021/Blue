<?php
/**
 * h-inventario.php — Insumos: existencias, compras, ajustes y recetas por servicio.
 * Responsable: Felipe.
 *
 * Insumo = lo que se GASTA al hacer un servicio. No confundir con `products`,
 * que es lo que la tienda le vende al cliente.
 *
 * Las existencias van en la unidad base (und, ml, g) y `unit_cost` es el costo
 * promedio ponderado de una unidad. Toda entrada o salida pasa por moverInsumo(),
 * que deja rastro en `supply_movements`.
 */

const UNIDADES_INSUMO          = ['und' => 'Unidades', 'ml' => 'Mililitros (ml)', 'g' => 'Gramos (g)'];
const TIPOS_MOVIMIENTO         = ['purchase' => 'Compra', 'consumption' => 'Consumo', 'return' => 'Devolución', 'adjustment' => 'Ajuste'];
const INSUMO_NOMBRE_MAX        = 150;
const CANTIDAD_INSUMO_MAX      = 10000000;
const VALOR_COMPRA_MAX         = 99999999;   // lo que admite finances.amount
const CATEGORIA_EGRESO_INSUMOS = 'Insumos';

/** ¿Ya se corrió la migración del inventario? Sin ella el resto del panel sigue igual. */
function inventarioDisponible(PDO $db): bool {
    static $disponible = null;
    if ($disponible === null) {
        $disponible = (int)$db->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME IN ('supplies','service_supplies','supply_movements','service_records','service_record_supplies')"
        )->fetchColumn() === 5;
    }
    return $disponible;
}

/** Ejecuta $tarea dentro de una transacción; si ya hay una abierta, se une a ella. */
function enTransaccion(PDO $db, callable $tarea): mixed {
    if ($db->inTransaction()) return $tarea();

    $db->beginTransaction();
    try {
        $resultado = $tarea();
        $db->commit();
        return $resultado;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

// ══════════════════════════════════════════════════════════
//   NÚMEROS Y FORMATOS
// ══════════════════════════════════════════════════════════

/** Número escrito en un formulario (acepta coma o punto decimal); null si no es válido. */
function leerCantidad(mixed $valor): ?float {
    if (!is_scalar($valor)) return null;
    $texto = str_replace(',', '.', trim((string)$valor));
    if (preg_match('/^-?\d+(\.\d+)?$/', $texto) !== 1) return null;

    $numero = (float)$texto;
    return abs($numero) <= VALOR_COMPRA_MAX ? $numero : null;
}

/** 1500.5 → "1.500,5" (sin ceros sobrantes). */
function formatearNumero(float $numero, int $decimales = 2): string {
    $texto = number_format($numero, $decimales, ',', '.');
    return str_contains($texto, ',') ? rtrim(rtrim($texto, '0'), ',') : $texto;
}

/** "12,5 ml" · "3 und". */
function formatearCantidadInsumo(float $cantidad, string $unidad): string {
    return formatearNumero($cantidad) . ' ' . $unidad;
}

/** Costo de una unidad, con los decimales que hagan falta: "$80" · "$0,0375". */
function formatearCostoUnitario(float $costo): string {
    return '$' . formatearNumero($costo, 4);
}

/** Fecha "AAAA-MM-DD" válida; si no lo es, $porDefecto. */
function leerFecha(mixed $valor, string $porDefecto): string {
    $texto = is_string($valor) ? trim($valor) : '';
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $texto, $p) !== 1) return $porDefecto;
    return checkdate((int)$p[2], (int)$p[3], (int)$p[1]) ? $texto : $porDefecto;
}

// ══════════════════════════════════════════════════════════
//   INSUMOS
// ══════════════════════════════════════════════════════════

function insumoPorId(PDO $db, int $id): ?array {
    $stmt = $db->prepare('SELECT * FROM supplies WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** Insumos con cuántas recetas los usan; los activos primero. */
function listarInsumos(PDO $db, bool $soloActivos = false): array {
    $donde = $soloActivos ? 'WHERE s.active = 1' : '';
    return $db->query(
        "SELECT s.*, (SELECT COUNT(*) FROM service_supplies ss WHERE ss.supply_id = s.id) AS recetas
           FROM supplies s $donde
          ORDER BY s.active DESC, s.name"
    )->fetchAll();
}

/** ¿Está activo y en su mínimo o por debajo? */
function insumoConPocoStock(array $insumo): bool {
    return (int)$insumo['active'] === 1 && (float)$insumo['stock'] <= (float)$insumo['min_stock'];
}

function insumosConPocoStock(PDO $db): int {
    return (int)$db->query('SELECT COUNT(*) FROM supplies WHERE active = 1 AND stock <= min_stock')->fetchColumn();
}

/** Lo que vale lo que hay guardado, a costo. Las existencias negativas no restan. */
function valorInventario(array $insumos): float {
    return array_sum(array_map(fn($i) => max(0, (float)$i['stock']) * (float)$i['unit_cost'], $insumos));
}

/** ¿Tiene compras, consumos o recetas? Entonces no se borra ni cambia de unidad. */
function insumoEnUso(PDO $db, int $id): bool {
    $stmt = $db->prepare(
        'SELECT EXISTS(SELECT 1 FROM supply_movements        WHERE supply_id = ?)
             OR EXISTS(SELECT 1 FROM service_supplies        WHERE supply_id = ?)
             OR EXISTS(SELECT 1 FROM service_record_supplies WHERE supply_id = ?)'
    );
    $stmt->execute([$id, $id, $id]);
    return (bool)$stmt->fetchColumn();
}

/**
 * Revisa el formulario de un insumo.
 * @return array ['error' => ?string, 'name', 'unit', 'min_stock', 'unit_cost' (?float)]
 */
function validarDatosInsumo(array $in): array {
    $nombre     = trim((string)preg_replace('/\s+/u', ' ', (string)($in['name'] ?? '')));
    $unidad     = (string)($in['unit'] ?? '');
    $minimo     = trim((string)($in['min_stock'] ?? '')) === '' ? 0.0 : leerCantidad($in['min_stock']);
    $hayCosto   = trim((string)($in['unit_cost'] ?? '')) !== '';
    $costo      = $hayCosto ? leerCantidad($in['unit_cost']) : null;

    $error = match (true) {
        $nombre === ''                        => 'Escribe el nombre del insumo.',
        mb_strlen($nombre) > INSUMO_NOMBRE_MAX => 'El nombre es muy largo (máximo ' . INSUMO_NOMBRE_MAX . ' caracteres).',
        !isset(UNIDADES_INSUMO[$unidad])      => 'Elige la unidad de medida.',
        $minimo === null || $minimo < 0 || $minimo > CANTIDAD_INSUMO_MAX => 'El mínimo debe ser un número igual o mayor que cero.',
        $hayCosto && ($costo === null || $costo < 0) => 'El costo por unidad debe ser un número igual o mayor que cero.',
        default                               => null,
    };
    return ['error' => $error, 'name' => $nombre, 'unit' => $unidad, 'min_stock' => $minimo, 'unit_cost' => $costo];
}

/**
 * Crea o edita un insumo. Las existencias no se tocan aquí (compras y ajustes);
 * `unit_cost` solo se puede corregir al editar.
 * @return array ['ok' => bool, 'msg' => string, 'id' => int]
 */
function guardarInsumo(PDO $db, array $in): array {
    $id    = (int)($in['id'] ?? 0);
    $d     = validarDatosInsumo($in);
    $error = fn(string $msg) => ['ok' => false, 'msg' => $msg, 'id' => $id];
    if ($d['error'] !== null) return $error($d['error']);

    $repetido = $db->prepare('SELECT COUNT(*) FROM supplies WHERE name = ? AND id <> ?');
    $repetido->execute([$d['name'], $id]);
    if ((int)$repetido->fetchColumn() > 0) return $error('Ya existe un insumo con ese nombre.');

    if ($id === 0) {
        $db->prepare('INSERT INTO supplies (name, unit, min_stock) VALUES (?, ?, ?)')
           ->execute([$d['name'], $d['unit'], $d['min_stock']]);
        return ['ok' => true, 'msg' => 'Insumo creado. Registra su compra para cargar las existencias.', 'id' => (int)$db->lastInsertId()];
    }

    $actual = insumoPorId($db, $id);
    if (!$actual) return $error('El insumo no existe.');
    if ($actual['unit'] !== $d['unit'] && insumoEnUso($db, $id)) {
        return $error('No se puede cambiar la unidad: el insumo ya tiene historial o está en recetas.');
    }
    $db->prepare('UPDATE supplies SET name = ?, unit = ?, min_stock = ?, unit_cost = ? WHERE id = ?')
       ->execute([$d['name'], $d['unit'], $d['min_stock'], $d['unit_cost'] ?? $actual['unit_cost'], $id]);
    return ['ok' => true, 'msg' => 'Insumo actualizado.', 'id' => $id];
}

/** Activa o desactiva. Inactivo = no se descuenta ni suma al costo de las recetas. */
function alternarInsumo(PDO $db, int $id): array {
    $insumo = insumoPorId($db, $id);
    if (!$insumo) return ['ok' => false, 'msg' => 'El insumo no existe.'];

    $db->prepare('UPDATE supplies SET active = 1 - active WHERE id = ?')->execute([$id]);
    if ((int)$insumo['active'] !== 1) return ['ok' => true, 'msg' => 'Insumo activado.'];

    $recetas = $db->prepare('SELECT COUNT(*) FROM service_supplies WHERE supply_id = ?');
    $recetas->execute([$id]);
    $n = (int)$recetas->fetchColumn();
    return ['ok' => true, 'msg' => 'Insumo desactivado.'
        . ($n > 0 ? " Está en {$n} servicio(s): mientras siga inactivo no se descuenta." : '')];
}

function eliminarInsumo(PDO $db, int $id): array {
    if (insumoEnUso($db, $id)) {
        return ['ok' => false, 'msg' => 'No se puede eliminar: tiene historial o está en recetas. Desactívalo.'];
    }
    $db->prepare('DELETE FROM supplies WHERE id = ?')->execute([$id]);
    return ['ok' => true, 'msg' => 'Insumo eliminado.'];
}

// ══════════════════════════════════════════════════════════
//   ENTRADAS Y SALIDAS
// ══════════════════════════════════════════════════════════

/**
 * Único punto que cambia las existencias: actualiza `supplies` y anota el movimiento.
 *
 * @param float $cantidad con signo (positivo entra, negativo sale)
 * @param array $extra appointment_id · finance_id · note · created_by · moved_on · total_cost
 */
function moverInsumo(PDO $db, int $insumoId, string $tipo, float $cantidad, float $costoUnitario, array $extra = []): void {
    $db->prepare('UPDATE supplies SET stock = stock + ? WHERE id = ?')->execute([$cantidad, $insumoId]);
    $db->prepare(
        'INSERT INTO supply_movements
            (supply_id, type, quantity, unit_cost, total_cost, appointment_id, finance_id, note, created_by, moved_on)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $insumoId, $tipo, $cantidad, $costoUnitario,
        $extra['total_cost'] ?? round($cantidad * $costoUnitario, 2),
        $extra['appointment_id'] ?? null,
        $extra['finance_id'] ?? null,
        isset($extra['note']) ? mb_substr((string)$extra['note'], 0, 255) : null,
        $extra['created_by'] ?? null,
        $extra['moved_on'] ?? date('Y-m-d'),
    ]);
}

/**
 * Revisa el formulario de una compra.
 * @return array ['error' => ?string, 'supply_id', 'packages', 'content', 'quantity', 'total', 'date', 'note', 'expense']
 */
function validarDatosCompra(array $in): array {
    $envases   = leerCantidad($in['packages'] ?? '');
    $contenido = leerCantidad($in['content'] ?? '');
    $total     = leerCantidad($in['total'] ?? '');
    $cantidad  = round((float)$envases * (float)$contenido, 2);

    $error = match (true) {
        $envases === null || $envases <= 0     => 'Indica cuántos envases o paquetes compraste.',
        $contenido === null || $contenido <= 0 => 'Indica cuánto trae cada envase.',
        $total === null || $total <= 0         => 'Indica cuánto pagaste en total.',
        $cantidad <= 0 || $cantidad > CANTIDAD_INSUMO_MAX => 'La cantidad comprada no es válida.',
        default                                => null,
    };
    return [
        'error'     => $error,
        'supply_id' => (int)($in['supply_id'] ?? 0),
        'packages'  => (float)$envases,
        'content'   => (float)$contenido,
        'quantity'  => $cantidad,
        'total'     => (float)$total,
        'date'      => leerFecha($in['date'] ?? '', date('Y-m-d')),
        'note'      => trim((string)($in['note'] ?? '')),
        'expense'   => !empty($in['register_expense']),
    ];
}

/** Crea en Finanzas el egreso de una compra y devuelve su id. */
function registrarEgresoCompra(PDO $db, array $insumo, array $compra, int $actorId): int {
    $descripcion = 'Compra de insumos · ' . $insumo['name'] . ' (' . formatearNumero($compra['packages']) . ' × '
                 . formatearCantidadInsumo($compra['content'], $insumo['unit']) . ')';
    $db->prepare("INSERT INTO finances (type, category, description, amount, date, registered_by)
                  VALUES ('expense', ?, ?, ?, ?, ?)")
       ->execute([CATEGORIA_EGRESO_INSUMOS, mb_substr($descripcion, 0, 255), $compra['total'], $compra['date'], $actorId]);
    return (int)$db->lastInsertId();
}

/**
 * Entrada por compra: suma existencias, recalcula el costo promedio y, si se pide,
 * crea el egreso en Finanzas.
 *
 * @param array $in supply_id · packages (envases) · content (contenido de cada uno) ·
 *                  total (lo pagado) · date · note · register_expense
 * @return array ['ok' => bool, 'msg' => string]
 */
function registrarCompraInsumo(PDO $db, array $in, int $actorId): array {
    $compra = validarDatosCompra($in);
    if ($compra['error'] !== null) return ['ok' => false, 'msg' => $compra['error']];

    try {
        return enTransaccion($db, function () use ($db, $compra, $actorId) {
            $stmt = $db->prepare('SELECT * FROM supplies WHERE id = ? FOR UPDATE');
            $stmt->execute([$compra['supply_id']]);
            $insumo = $stmt->fetch();
            if (!$insumo) return ['ok' => false, 'msg' => 'Elige un insumo válido.'];

            // Costo promedio ponderado. Un saldo negativo no cuenta: manda el precio nuevo.
            $base  = max(0.0, (float)$insumo['stock']);
            $costo = ($base * (float)$insumo['unit_cost'] + $compra['total']) / ($base + $compra['quantity']);

            $egresoId = $compra['expense'] ? registrarEgresoCompra($db, $insumo, $compra, $actorId) : null;
            moverInsumo($db, (int)$insumo['id'], 'purchase', $compra['quantity'], round($compra['total'] / $compra['quantity'], 4), [
                'total_cost' => $compra['total'], 'finance_id' => $egresoId, 'note' => $compra['note'] ?: null,
                'created_by' => $actorId, 'moved_on' => $compra['date'],
            ]);
            $db->prepare('UPDATE supplies SET unit_cost = ? WHERE id = ?')->execute([round($costo, 4), $insumo['id']]);

            return ['ok' => true, 'msg' => 'Compra registrada: +' . formatearCantidadInsumo($compra['quantity'], $insumo['unit'])
                . ' de ' . $insumo['name'] . ($egresoId ? '. Se creó el egreso en Finanzas.' : '.')];
        });
    } catch (Throwable $e) {
        error_log('[Blue/Inventario] No se pudo registrar la compra: ' . $e->getMessage());
        return ['ok' => false, 'msg' => 'No se pudo registrar la compra. Intenta de nuevo.'];
    }
}

/**
 * Conteo físico: deja las existencias en lo que realmente hay (mermas, derrames, errores).
 * @return array ['ok' => bool, 'msg' => string]
 */
function ajustarExistenciasInsumo(PDO $db, int $insumoId, mixed $contado, string $motivo, int $actorId): array {
    $real   = leerCantidad($contado);
    $motivo = trim($motivo);
    $error  = fn(string $msg) => ['ok' => false, 'msg' => $msg];

    if ($real === null || $real < 0 || $real > CANTIDAD_INSUMO_MAX) return $error('Escribe cuánto hay realmente (cero o más).');
    if ($motivo === '') return $error('Escribe el motivo del ajuste.');

    try {
        return enTransaccion($db, function () use ($db, $insumoId, $real, $motivo, $actorId, $error) {
            $stmt = $db->prepare('SELECT * FROM supplies WHERE id = ? FOR UPDATE');
            $stmt->execute([$insumoId]);
            $insumo = $stmt->fetch();
            if (!$insumo) return $error('El insumo no existe.');

            $diferencia = round($real - (float)$insumo['stock'], 2);
            if ($diferencia == 0.0) return $error('El conteo coincide con lo registrado: no hay nada que ajustar.');

            moverInsumo($db, $insumoId, 'adjustment', $diferencia, (float)$insumo['unit_cost'],
                ['note' => $motivo, 'created_by' => $actorId]);
            return ['ok' => true, 'msg' => 'Existencias de ' . $insumo['name'] . ' ajustadas a '
                . formatearCantidadInsumo($real, $insumo['unit']) . '.'];
        });
    } catch (Throwable $e) {
        error_log('[Blue/Inventario] No se pudo ajustar el insumo ' . $insumoId . ': ' . $e->getMessage());
        return $error('No se pudo ajustar. Intenta de nuevo.');
    }
}

/** Historial de un periodo (de un insumo o de todos), del más reciente al más antiguo. */
function listarMovimientos(PDO $db, int $insumoId, string $desde, string $hasta, int $limite = 300): array {
    $donde = ['m.moved_on BETWEEN ? AND ?'];
    $args  = [$desde, $hasta];
    if ($insumoId > 0) { $donde[] = 'm.supply_id = ?'; $args[] = $insumoId; }

    $stmt = $db->prepare(
        'SELECT m.*, s.name AS insumo, s.unit, u.name AS persona
           FROM supply_movements m
           JOIN supplies s ON s.id = m.supply_id
           LEFT JOIN users u ON u.id = m.created_by
          WHERE ' . implode(' AND ', $donde) . '
          ORDER BY m.moved_on DESC, m.id DESC
          LIMIT ' . max(1, min(1000, $limite))
    );
    $stmt->execute($args);
    return $stmt->fetchAll();
}

// ══════════════════════════════════════════════════════════
//   RECETAS: QUÉ SE LLEVA CADA SERVICIO
// ══════════════════════════════════════════════════════════

function recetaDeServicio(PDO $db, int $servicioId): array {
    $stmt = $db->prepare(
        'SELECT ss.supply_id, ss.quantity, s.name, s.unit, s.unit_cost, s.active
           FROM service_supplies ss JOIN supplies s ON s.id = ss.supply_id
          WHERE ss.service_id = ? ORDER BY s.name'
    );
    $stmt->execute([$servicioId]);
    return $stmt->fetchAll();
}

/** Todas las recetas de una vez: [servicioId => [['supply_id','quantity'], …]]. */
function recetasPorServicio(PDO $db): array {
    $recetas = [];
    foreach ($db->query('SELECT service_id, supply_id, quantity FROM service_supplies ORDER BY service_id, supply_id') as $f) {
        $recetas[(int)$f['service_id']][] = ['supply_id' => (int)$f['supply_id'], 'quantity' => (float)$f['quantity']];
    }
    return $recetas;
}

/** Servicios con lo que cuestan sus insumos hoy: costo · lineas · sin_costo (insumos sin precio). */
function serviciosConCostoDeReceta(PDO $db): array {
    return $db->query(
        'SELECT sv.id, sv.name, sv.price, sv.active, c.name AS category_name,
                COALESCE(SUM(CASE WHEN s.active = 1 THEN ss.quantity * s.unit_cost ELSE 0 END), 0) AS costo,
                COUNT(s.id) AS lineas,
                COALESCE(SUM(s.active = 1 AND s.unit_cost = 0), 0) AS sin_costo
           FROM services sv
           JOIN categories c ON c.id = sv.category_id
           LEFT JOIN service_supplies ss ON ss.service_id = sv.id
           LEFT JOIN supplies s ON s.id = ss.supply_id
          GROUP BY sv.id, sv.name, sv.price, sv.active, c.name
          ORDER BY sv.active DESC, c.name, sv.name'
    )->fetchAll();
}

/**
 * Revisa las filas del formulario de la receta.
 * @return array ['error' => ?string, 'insumos' => [insumoId => cantidad]]
 */
function validarLineasReceta(array $lineas): array {
    $falla   = fn(string $msg) => ['error' => $msg, 'insumos' => []];
    $insumos = [];
    foreach ($lineas as $linea) {
        $insumoId = (int)($linea['supply_id'] ?? 0);
        $texto    = trim((string)($linea['quantity'] ?? ''));
        if ($insumoId <= 0 && $texto === '') continue;   // fila sin usar

        $cantidad = leerCantidad($texto);
        if ($insumoId <= 0) return $falla('Elige el insumo en cada fila.');
        if ($cantidad === null || round($cantidad, 2) <= 0 || $cantidad > CANTIDAD_INSUMO_MAX) {
            return $falla('Cada insumo necesita una cantidad mayor que cero.');
        }
        if (isset($insumos[$insumoId])) return $falla('Hay un insumo repetido.');
        $insumos[$insumoId] = round($cantidad, 2);
    }
    return ['error' => null, 'insumos' => $insumos];
}

/**
 * Reemplaza la receta de un servicio. Sin filas = el servicio no gasta insumos.
 * @param array $lineas [['supply_id' => int, 'quantity' => mixed], …]
 * @return array ['ok' => bool, 'msg' => string]
 */
function guardarRecetaServicio(PDO $db, int $servicioId, array $lineas): array {
    $error = fn(string $msg) => ['ok' => false, 'msg' => $msg];

    $existe = $db->prepare('SELECT name FROM services WHERE id = ?');
    $existe->execute([$servicioId]);
    $servicio = $existe->fetchColumn();
    if ($servicio === false) return $error('El servicio no existe.');

    ['error' => $problema, 'insumos' => $insumos] = validarLineasReceta($lineas);
    if ($problema !== null) return $error($problema);
    foreach (array_keys($insumos) as $insumoId) {
        if (!insumoPorId($db, $insumoId)) return $error('Uno de los insumos ya no existe.');
    }

    try {
        enTransaccion($db, function () use ($db, $servicioId, $insumos) {
            $db->prepare('DELETE FROM service_supplies WHERE service_id = ?')->execute([$servicioId]);
            $nueva = $db->prepare('INSERT INTO service_supplies (service_id, supply_id, quantity) VALUES (?, ?, ?)');
            foreach ($insumos as $insumoId => $cantidad) $nueva->execute([$servicioId, $insumoId, $cantidad]);
        });
    } catch (Throwable $e) {
        error_log('[Blue/Inventario] No se pudo guardar la receta del servicio ' . $servicioId . ': ' . $e->getMessage());
        return $error('No se pudo guardar. Intenta de nuevo.');
    }
    return ['ok' => true, 'msg' => 'Insumos de «' . $servicio . '» guardados.'];
}
