<?php
/**
 * h-consumo-insumos.php — Lo que se gasta en cada cita.
 * Responsable: Felipe.
 *
 * Al completar una cita se crea un registro por servicio realizado
 * (`service_records`) y se descuentan los insumos de su receta. Después se puede
 * corregir la cantidad real. Si la cita deja de estar completada, todo vuelve.
 *
 * Cualquier cambio de estado o de servicios de una cita debe terminar en
 * sincronizarInsumosDeCita(): es idempotente, así que llamarla de más no daña nada.
 */

require_once __DIR__ . '/h-inventario.php';
require_once __DIR__ . '/h-notificaciones.php';

/** Registros ya creados de una cita: [servicioId (0 = «Otro servicio») => registroId]. */
function registrosDeCitaPorServicio(PDO $db, int $citaId): array {
    $stmt = $db->prepare('SELECT id, COALESCE(service_id, 0) AS clave FROM service_records WHERE appointment_id = ?');
    $stmt->execute([$citaId]);
    $registros = [];
    foreach ($stmt->fetchAll() as $f) $registros[(int)$f['clave']] = (int)$f['id'];
    return $registros;
}

/** Servicios que tiene hoy la cita, con la misma clave que registrosDeCitaPorServicio(). */
function serviciosRealizadosEnCita(PDO $db, array $cita): array {
    $stmt = $db->prepare(
        'SELECT s.id, s.name, s.price FROM appointment_services aps
           JOIN services s ON s.id = aps.service_id
          WHERE aps.appointment_id = ?'
    );
    $stmt->execute([(int)$cita['id']]);

    $servicios = [];
    foreach ($stmt->fetchAll() as $s) $servicios[(int)$s['id']] = $s;
    if (!$servicios && !empty($cita['other_service'])) {
        $servicios[0] = ['id' => null, 'name' => 'Otro servicio', 'price' => 0];
    }
    return $servicios;
}

/**
 * Anota un servicio realizado y descuenta su receta (solo insumos activos).
 * @return array [insumoId => existencias que había antes]
 */
function registrarServicioRealizado(PDO $db, array $cita, array $servicio, ?int $actorId): array {
    $db->prepare(
        'INSERT INTO service_records (appointment_id, service_id, service_name, price, performed_on) VALUES (?, ?, ?, ?, ?)'
    )->execute([$cita['id'], $servicio['id'], $servicio['name'], $servicio['price'], $cita['date']]);
    $registroId = (int)$db->lastInsertId();
    if ($servicio['id'] === null) return [];

    $receta = $db->prepare(
        'SELECT ss.supply_id, ss.quantity, s.unit_cost, s.stock
           FROM service_supplies ss JOIN supplies s ON s.id = ss.supply_id
          WHERE ss.service_id = ? AND s.active = 1
          ORDER BY ss.supply_id
            FOR UPDATE'
    );
    $receta->execute([$servicio['id']]);

    $linea = $db->prepare('INSERT INTO service_record_supplies (record_id, supply_id, quantity, unit_cost) VALUES (?, ?, ?, ?)');
    $antes = [];
    foreach ($receta->fetchAll() as $r) {
        $linea->execute([$registroId, $r['supply_id'], $r['quantity'], $r['unit_cost']]);
        $antes[(int)$r['supply_id']] = (float)$r['stock'];
        moverInsumo($db, (int)$r['supply_id'], 'consumption', -(float)$r['quantity'], (float)$r['unit_cost'], [
            'appointment_id' => (int)$cita['id'], 'created_by' => $actorId,
            'moved_on' => $cita['date'], 'note' => $servicio['name'],
        ]);
    }
    return $antes;
}

/** Deshace un servicio registrado: devuelve sus insumos y borra el registro. */
function revertirServicioRealizado(PDO $db, int $registroId, int $citaId, ?int $actorId): void {
    $stmt = $db->prepare('SELECT supply_id, quantity, unit_cost FROM service_record_supplies WHERE record_id = ?');
    $stmt->execute([$registroId]);
    foreach ($stmt->fetchAll() as $l) {
        moverInsumo($db, (int)$l['supply_id'], 'return', (float)$l['quantity'], (float)$l['unit_cost'],
            ['appointment_id' => $citaId, 'created_by' => $actorId, 'note' => 'La cita dejó de incluir este servicio']);
    }
    $db->prepare('DELETE FROM service_records WHERE id = ?')->execute([$registroId]);
}

/**
 * Textos de los insumos que quedaron en su mínimo o por debajo. A los
 * administradores se les avisa en la campana solo cuando acaba de cruzarlo.
 *
 * @param array $existenciasAntes [insumoId => existencias antes del gasto]
 * @return string[]
 */
function avisarInsumosPorAcabarse(PDO $db, array $existenciasAntes): array {
    $avisos = [];
    $admins = null;
    foreach ($existenciasAntes as $insumoId => $antes) {
        $insumo = insumoPorId($db, (int)$insumoId);
        if (!$insumo || !insumoConPocoStock($insumo)) continue;

        $quedan = (float)$insumo['stock'];
        $texto  = $quedan < 0
            ? '«' . $insumo['name'] . '» quedó en ' . formatearCantidadInsumo($quedan, $insumo['unit'])
              . ': registra la compra o haz un conteo.'
            : '«' . $insumo['name'] . '» se está acabando: quedan ' . formatearCantidadInsumo($quedan, $insumo['unit']) . '.';
        $avisos[] = $texto;

        if ($antes <= (float)$insumo['min_stock']) continue;   // ya se había avisado
        $admins ??= $db->query("SELECT id FROM users WHERE active = 1 AND role = 'admin'")->fetchAll(PDO::FETCH_COLUMN);
        notificar($db, $admins, 'stock_bajo', 'Insumo por acabarse', $texto, '/Blue/admin/inventory.php');
    }
    return $avisos;
}

/**
 * Pone el consumo de la cita de acuerdo con su estado y sus servicios:
 *   · completada → registra los servicios que falten y deshace los que ya no estén
 *     (los que siguen conservan las correcciones hechas a mano)
 *   · cualquier otro estado → devuelve todo
 *
 * @param ?string $estadoAnterior estado antes del cambio; 'completed' sin registros
 *        significa una cita completada antes de existir el inventario: no se toca.
 * @return string[] avisos de insumos por acabarse
 */
function sincronizarInsumosDeCita(PDO $db, int $citaId, ?int $actorId, ?string $estadoAnterior = null): array {
    if (!inventarioDisponible($db)) return [];

    return enTransaccion($db, function () use ($db, $citaId, $actorId, $estadoAnterior) {
        $stmt = $db->prepare('SELECT id, status, date, other_service FROM appointments WHERE id = ? FOR UPDATE');
        $stmt->execute([$citaId]);
        $cita = $stmt->fetch();
        if (!$cita) return [];

        $registros  = registrosDeCitaPorServicio($db, $citaId);
        $completada = $cita['status'] === 'completed';
        if ($completada && !$registros && $estadoAnterior === 'completed') return [];

        $realizados = $completada ? serviciosRealizadosEnCita($db, $cita) : [];
        foreach (array_diff_key($registros, $realizados) as $registroId) {
            revertirServicioRealizado($db, $registroId, $citaId, $actorId);
        }

        $antes = [];
        foreach (array_diff_key($realizados, $registros) as $servicio) {
            $antes += registrarServicioRealizado($db, $cita, $servicio, $actorId);   // += conserva el primer «antes»
        }
        // Registros, consumos y devoluciones van con la fecha de la cita: así cada periodo cuadra.
        $db->prepare('UPDATE service_records SET performed_on = ? WHERE appointment_id = ?')->execute([$cita['date'], $citaId]);
        $db->prepare("UPDATE supply_movements SET moved_on = ? WHERE appointment_id = ? AND type IN ('consumption','return')")
           ->execute([$cita['date'], $citaId]);

        return avisarInsumosPorAcabarse($db, $antes);
    });
}

/** Servicios registrados de una cita, cada uno con sus 'lineas' de insumos. */
function consumosDeCita(PDO $db, int $citaId): array {
    if (!inventarioDisponible($db)) return [];

    $stmt = $db->prepare('SELECT * FROM service_records WHERE appointment_id = ? ORDER BY id');
    $stmt->execute([$citaId]);
    $registros = $stmt->fetchAll();

    $stmt = $db->prepare(
        'SELECT l.*, s.name, s.unit
           FROM service_record_supplies l
           JOIN service_records r ON r.id = l.record_id
           JOIN supplies s ON s.id = l.supply_id
          WHERE r.appointment_id = ? ORDER BY s.name'
    );
    $stmt->execute([$citaId]);
    $lineas = [];
    foreach ($stmt->fetchAll() as $l) $lineas[(int)$l['record_id']][] = $l;

    return array_map(fn($r) => $r + ['lineas' => $lineas[(int)$r['id']] ?? []], $registros);
}

/**
 * Valida el formulario de correcciones antes de tocar nada.
 * @return array ['error' => ?string, 'cantidades' => [lineaId => float], 'nuevo' => ?array]
 */
function validarCorreccionInsumos(array $in): array {
    $falla = fn(string $msg) => ['error' => $msg, 'cantidades' => [], 'nuevo' => null];

    $cantidades = [];
    foreach ((array)($in['cantidad'] ?? []) as $lineaId => $texto) {
        $cantidad = leerCantidad($texto);
        if ($cantidad === null || $cantidad < 0 || $cantidad > CANTIDAD_INSUMO_MAX) {
            return $falla('Las cantidades deben ser números de cero en adelante.');
        }
        $cantidades[(int)$lineaId] = round($cantidad, 2);
    }

    $insumoId = (int)($in['nuevo_insumo'] ?? 0);
    $texto    = trim((string)($in['nueva_cantidad'] ?? ''));
    if ($insumoId <= 0 && $texto === '') return ['error' => null, 'cantidades' => $cantidades, 'nuevo' => null];

    $cantidad = leerCantidad($texto);
    if ($insumoId <= 0) return $falla('Elige el insumo que quieres agregar.');
    if ($cantidad === null || round($cantidad, 2) <= 0 || $cantidad > CANTIDAD_INSUMO_MAX) {
        return $falla('Escribe cuánto se usó del insumo que agregas.');
    }
    return ['error' => null, 'cantidades' => $cantidades, 'nuevo' => [
        'registro' => (int)($in['nuevo_registro'] ?? 0), 'insumo' => $insumoId, 'cantidad' => round($cantidad, 2),
    ]];
}

/**
 * Cambia la cantidad de una línea y mueve solo la diferencia. Cero la elimina.
 * @param array $linea fila de service_record_supplies (id, supply_id, quantity, unit_cost)
 */
function cambiarLineaDeConsumo(PDO $db, array $linea, float $cantidad, array $movimiento): float {
    $diferencia = round($cantidad - (float)$linea['quantity'], 2);   // positivo = se gastó más
    if ($diferencia == 0.0) return 0.0;

    moverInsumo($db, (int)$linea['supply_id'], $diferencia > 0 ? 'consumption' : 'return',
        -$diferencia, (float)$linea['unit_cost'], $movimiento);

    if ($cantidad <= 0) {
        $db->prepare('DELETE FROM service_record_supplies WHERE id = ?')->execute([$linea['id']]);
    } else {
        $db->prepare('UPDATE service_record_supplies SET quantity = ? WHERE id = ?')->execute([$cantidad, $linea['id']]);
    }
    return $diferencia;
}

/**
 * Agrega un insumo que no estaba en la receta (o suma a la línea si ya estaba).
 * @throws RuntimeException si el servicio o el insumo no corresponden
 */
function agregarLineaDeConsumo(PDO $db, int $citaId, array $nuevo, array $movimiento): void {
    $stmt = $db->prepare('SELECT id FROM service_records WHERE id = ? AND appointment_id = ?');
    $stmt->execute([$nuevo['registro'], $citaId]);
    if (!$stmt->fetchColumn()) throw new RuntimeException('Elige el servicio al que corresponde el insumo.');

    $insumo = insumoPorId($db, $nuevo['insumo']);
    if (!$insumo || (int)$insumo['active'] !== 1) throw new RuntimeException('Ese insumo no está disponible.');

    $stmt = $db->prepare('SELECT * FROM service_record_supplies WHERE record_id = ? AND supply_id = ? FOR UPDATE');
    $stmt->execute([$nuevo['registro'], $nuevo['insumo']]);
    $linea = $stmt->fetch();
    if ($linea) {
        cambiarLineaDeConsumo($db, $linea, round((float)$linea['quantity'] + $nuevo['cantidad'], 2), $movimiento);
        return;
    }
    $db->prepare('INSERT INTO service_record_supplies (record_id, supply_id, quantity, unit_cost) VALUES (?, ?, ?, ?)')
       ->execute([$nuevo['registro'], $nuevo['insumo'], $nuevo['cantidad'], $insumo['unit_cost']]);
    moverInsumo($db, $nuevo['insumo'], 'consumption', -$nuevo['cantidad'], (float)$insumo['unit_cost'], $movimiento);
}

/**
 * Corrige lo que realmente se gastó en una cita completada.
 *
 * @param array $in cantidad[lineaId] · nuevo_registro · nuevo_insumo · nueva_cantidad
 * @return array ['ok' => bool, 'msg' => string, 'avisos' => string[]]
 */
function ajustarConsumoDeCita(PDO $db, int $citaId, array $in, int $actorId): array {
    $error = fn(string $msg) => ['ok' => false, 'msg' => $msg, 'avisos' => []];
    if (!inventarioDisponible($db)) return $error('El inventario todavía no está activado.');

    ['error' => $problema, 'cantidades' => $cantidades, 'nuevo' => $nuevo] = validarCorreccionInsumos($in);
    if ($problema !== null) return $error($problema);

    try {
        return enTransaccion($db, function () use ($db, $citaId, $cantidades, $nuevo, $actorId, $error) {
            $stmt = $db->prepare('SELECT status, date FROM appointments WHERE id = ? FOR UPDATE');
            $stmt->execute([$citaId]);
            $cita = $stmt->fetch();
            if (!$cita || $cita['status'] !== 'completed') return $error('Solo se corrigen los insumos de citas completadas.');

            // Solo las líneas de ESTA cita: los ids que llegan del formulario no son de fiar.
            $stmt = $db->prepare(
                'SELECT l.* FROM service_record_supplies l
                   JOIN service_records r ON r.id = l.record_id
                  WHERE r.appointment_id = ? FOR UPDATE'
            );
            $stmt->execute([$citaId]);

            $movimiento = ['appointment_id' => $citaId, 'created_by' => $actorId,
                           'moved_on' => $cita['date'], 'note' => 'Corrección de la cita'];
            $antes   = [];
            $cambios = 0;
            foreach ($stmt->fetchAll() as $linea) {
                if (!array_key_exists((int)$linea['id'], $cantidades)) continue;
                $existencias = (float)(insumoPorId($db, (int)$linea['supply_id'])['stock'] ?? 0);
                if (cambiarLineaDeConsumo($db, $linea, $cantidades[(int)$linea['id']], $movimiento) != 0.0) {
                    $antes += [(int)$linea['supply_id'] => $existencias];
                    $cambios++;
                }
            }
            if ($nuevo !== null) {
                $antes += [$nuevo['insumo'] => (float)(insumoPorId($db, $nuevo['insumo'])['stock'] ?? 0)];
                agregarLineaDeConsumo($db, $citaId, $nuevo, $movimiento);
                $cambios++;
            }

            return ['ok' => true, 'msg' => $cambios ? 'Insumos de la cita actualizados.' : 'No había cambios por guardar.',
                    'avisos' => avisarInsumosPorAcabarse($db, $antes)];
        });
    } catch (PDOException $e) {
        error_log('[Blue/Inventario] No se pudo corregir la cita ' . $citaId . ': ' . $e->getMessage());
        return $error('No se pudo guardar. Intenta de nuevo.');
    } catch (RuntimeException $e) {
        return $error($e->getMessage());
    }
}
