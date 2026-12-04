<?php
/**
 * h-rentabilidad.php — Margen de ganancia real de los servicios.
 * Responsable: Felipe.
 *
 * Margen = precio del servicio al completar la cita − costo de los insumos gastados.
 * No resta comisiones, arriendo ni otros gastos, y no es lo mismo que el balance de
 * Finanzas (dinero que entró y salió).
 */

require_once __DIR__ . '/h-inventario.php';

/** Porcentaje de margen sobre el ingreso; null si no hubo ingreso. */
function margenPorcentaje(float $ingresos, float $margen): ?float {
    return $ingresos > 0 ? round($margen / $ingresos * 100, 1) : null;
}

/**
 * Una fila por servicio realizado en el periodo, de mayor a menor margen.
 * @return array [['service_key','service_name','veces','sin_insumos','ingresos','costo','margen','margen_pct'], …]
 */
function rentabilidadPorServicio(PDO $db, string $desde, string $hasta): array {
    if (!inventarioDisponible($db)) return [];

    $stmt = $db->prepare(
        'SELECT COALESCE(r.service_id, 0) AS service_key, r.service_name,
                COUNT(*)                    AS veces,
                SUM(c.costo IS NULL)        AS sin_insumos,
                SUM(r.price)                AS ingresos,
                SUM(COALESCE(c.costo, 0))   AS costo
           FROM service_records r
           LEFT JOIN (SELECT l.record_id, SUM(l.quantity * l.unit_cost) AS costo
                        FROM service_record_supplies l
                        JOIN service_records x ON x.id = l.record_id
                       WHERE x.performed_on BETWEEN ? AND ?
                       GROUP BY l.record_id) c ON c.record_id = r.id
          WHERE r.performed_on BETWEEN ? AND ?
          GROUP BY COALESCE(r.service_id, 0), r.service_name'
    );
    $stmt->execute([$desde, $hasta, $desde, $hasta]);

    $filas = array_map(function (array $f): array {
        $ingresos = (float)$f['ingresos'];
        $costo    = round((float)$f['costo'], 2);
        return [
            'service_key'  => (int)$f['service_key'],
            'service_name' => $f['service_name'],
            'veces'        => (int)$f['veces'],
            'sin_insumos'  => (int)$f['sin_insumos'],
            'ingresos'     => $ingresos,
            'costo'        => $costo,
            'margen'       => round($ingresos - $costo, 2),
            'margen_pct'   => margenPorcentaje($ingresos, $ingresos - $costo),
        ];
    }, $stmt->fetchAll());

    usort($filas, fn($a, $b) => $b['margen'] <=> $a['margen']);
    return $filas;
}

/**
 * Totales del periodo.
 *   ajustes   → valor de los conteos (negativo = mermas), aparte del margen
 *   sin_costo → líneas gastadas de insumos sin precio (el margen sale inflado)
 */
function resumenRentabilidad(PDO $db, string $desde, string $hasta): array {
    $filas    = rentabilidadPorServicio($db, $desde, $hasta);
    $ingresos = (float)array_sum(array_column($filas, 'ingresos'));
    $costo    = round((float)array_sum(array_column($filas, 'costo')), 2);

    $ajustes  = 0.0;
    $sinCosto = 0;
    if (inventarioDisponible($db)) {
        $stmt = $db->prepare("SELECT COALESCE(SUM(total_cost), 0) FROM supply_movements WHERE type = 'adjustment' AND moved_on BETWEEN ? AND ?");
        $stmt->execute([$desde, $hasta]);
        $ajustes = (float)$stmt->fetchColumn();

        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM service_record_supplies l JOIN service_records r ON r.id = l.record_id
              WHERE l.unit_cost = 0 AND r.performed_on BETWEEN ? AND ?'
        );
        $stmt->execute([$desde, $hasta]);
        $sinCosto = (int)$stmt->fetchColumn();
    }

    return [
        'ingresos'    => $ingresos,
        'costo'       => $costo,
        'margen'      => round($ingresos - $costo, 2),
        'margen_pct'  => margenPorcentaje($ingresos, $ingresos - $costo),
        'servicios'   => (int)array_sum(array_column($filas, 'veces')),
        'sin_insumos' => (int)array_sum(array_column($filas, 'sin_insumos')),
        'sin_costo'   => $sinCosto,
        'ajustes'     => $ajustes,
    ];
}
