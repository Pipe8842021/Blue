<?php
/**
 * h-graficas.php — Indicadores, barras, listas y series de los tableros e informes.
 * Responsable: Felipe.
 *
 * Los estilos están en assets/css/m-panel.css y las gráficas de lienzo en
 * assets/js/graficas.js. Colores de series: --viz-1 (turquesa) y --viz-2 (dorado),
 * validados para daltonismo. Los colores de estado solo se usan para estados.
 */

require_once __DIR__ . '/h-fechas.php';

/** 2305000 → "$2.305.000" · -58000 → "−$58.000". */
function dinero(float $monto): string {
    return ($monto < 0 ? '−' : '') . formatPrice(abs($monto));
}

/** "12 % más que en octubre". Sin base con qué comparar, cadena vacía. */
function textoVariacion(float $actual, float $anterior, string $referencia): string {
    if ($anterior <= 0) return '';
    $pct = (int)round(($actual - $anterior) / $anterior * 100);
    if ($pct === 0) return 'Igual que en ' . $referencia;
    return abs($pct) . ' % ' . ($pct > 0 ? 'más' : 'menos') . ' que en ' . $referencia;
}

/**
 * El periodo contra el que se compara otro.
 *  · Del día 1 hasta un día del mismo mes → ese mismo tramo del mes anterior
 *    (el mes anterior completo si llega hasta fin de mes).
 *  · Cualquier otro rango → la misma cantidad de días justo antes.
 *
 * @return array [desde, hasta] en "AAAA-MM-DD"
 */
function periodoAnterior(string $desde, string $hasta): array {
    $inicio = new DateTimeImmutable($desde);
    $fin    = new DateTimeImmutable($hasta);

    if ($inicio->format('j') === '1' && $inicio->format('Y-m') === $fin->format('Y-m')) {
        $mes   = $inicio->modify('-1 month');
        $esFin = $fin->format('j') === $fin->format('t');
        $dia   = $esFin ? (int)$mes->format('t') : min((int)$fin->format('j'), (int)$mes->format('t'));
        return [$mes->format('Y-m-d'), $mes->format('Y-m-') . str_pad((string)$dia, 2, '0', STR_PAD_LEFT)];
    }
    $dias  = (int)$inicio->diff($fin)->days + 1;
    $corte = $inicio->modify('-1 day');
    return [$corte->modify('-' . ($dias - 1) . ' days')->format('Y-m-d'), $corte->format('Y-m-d')];
}

/**
 * Tira de indicadores: un solo panel dividido, no tarjetas sueltas.
 * @param array $items [['etiqueta', 'valor', 'detalle' => ?, 'enlace' => ?], …]
 */
function tiraIndicadores(array $items): string {
    $html = '<dl class="kpi" style="--kpi-columnas:' . count($items) . '">';
    foreach ($items as $i) {
        $detalle = (string)($i['detalle'] ?? '');
        if (!empty($i['enlace'])) {
            $detalle = '<a href="' . e($i['enlace']) . '">' . e($detalle) . '</a>';
        } else {
            $detalle = e($detalle);
        }
        $html .= '<div class="kpi-celda"><dt>' . e($i['etiqueta']) . '</dt><dd class="kpi-valor">' . e((string)$i['valor']) . '</dd>'
               . ($detalle !== '' ? '<dd class="kpi-detalle">' . $detalle . '</dd>' : '') . '</div>';
    }
    return $html . '</dl>';
}

/**
 * Barras horizontales con su cifra escrita (una sola serie: no necesita leyenda).
 * @param array $filas [['nombre', 'valor' => float, 'texto', 'detalle' => ?, 'serie' => 1|2], …]
 */
function barrasHorizontales(array $filas, string $vacio = 'Sin datos en este periodo.'): string {
    if (!$filas) return '<p class="graf-vacio">' . e($vacio) . '</p>';

    $maximo = max(array_map(fn($f) => abs((float)$f['valor']), $filas)) ?: 1;
    $html = '<ul class="hbarras">';
    foreach ($filas as $f) {
        $ancho = round(abs((float)$f['valor']) / $maximo * 100, 1);
        $html .= '<li><span class="hbarra-nombre">' . e($f['nombre'])
               . (!empty($f['detalle']) ? ' <small>' . e($f['detalle']) . '</small>' : '') . '</span>'
               . '<span class="hbarra-cifra">' . e($f['texto']) . '</span>'
               . '<span class="hbarra-pista" aria-hidden="true"><span class="serie-' . (int)($f['serie'] ?? 1) . '" style="width:' . $ancho . '%"></span></span></li>';
    }
    return $html . '</ul>';
}

/**
 * Una barra por servicio, partida en lo que se fue en insumos y lo que quedó de margen.
 * El largo total es lo que ingresó, así se comparan los servicios entre sí.
 * @param array $filas [['nombre', 'ingresos' => float, 'costo' => float, 'texto', 'detalle' => ?], …]
 */
function barrasIngresoDividido(array $filas, string $vacio = 'Sin datos en este periodo.'): string {
    if (!$filas) return '<p class="graf-vacio">' . e($vacio) . '</p>';

    $maximo = max(array_map(fn($f) => max((float)$f['ingresos'], (float)$f['costo']), $filas)) ?: 1;
    $html = '<ul class="hbarras">';
    foreach ($filas as $f) {
        $costo  = round((float)$f['costo'] / $maximo * 100, 1);
        $margen = round(max(0, (float)$f['ingresos'] - (float)$f['costo']) / $maximo * 100, 1);
        $html .= '<li><span class="hbarra-nombre">' . e($f['nombre'])
               . (!empty($f['detalle']) ? ' <small>' . e($f['detalle']) . '</small>' : '') . '</span>'
               . '<span class="hbarra-cifra">' . e($f['texto']) . '</span>'
               . '<span class="hbarra-pista hbarra-pista--apilada" aria-hidden="true">'
               . '<span class="serie-2" style="width:' . $costo . '%"></span><span class="serie-1" style="width:' . $margen . '%"></span></span></li>';
    }
    return $html . '</ul>';
}

/** Citas del periodo por estado: ícono, nombre, cantidad y barra con el color del estado. */
function barrasEstados(array $porEstado): string {
    $total = array_sum($porEstado);
    if (!$total) return '<p class="graf-vacio">No hay citas en este periodo.</p>';

    $estados = [
        'completed' => ['Completadas', '<polyline points="20 6 9 17 4 12"/>'],
        'confirmed' => ['Confirmadas', '<rect x="3" y="4" width="18" height="18" rx="2"/><polyline points="8 14 11 17 16 11"/>'],
        'pending'   => ['Pendientes',  '<circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15 14"/>'],
        'cancelled' => ['Canceladas',  '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>'],
    ];
    $html = '<ul class="hbarras hbarras--estados">';
    foreach ($estados as $clave => [$nombre, $icono]) {
        $n   = (int)($porEstado[$clave] ?? 0);
        $pct = round($n / $total * 100);
        $html .= '<li><span class="hbarra-nombre"><svg class="estado-' . $clave . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $icono . '</svg>'
               . $nombre . '</span><span class="hbarra-cifra">' . $n . ' <small>' . $pct . ' %</small></span>'
               . '<span class="hbarra-pista" aria-hidden="true"><span class="fondo-' . $clave . '" style="width:' . $pct . '%"></span></span></li>';
    }
    return $html . '</ul>';
}

/** Tabla plegable con los mismos datos de una gráfica de lienzo (accesible e imprimible). */
function tablaDeGrafica(array $encabezados, array $filas): string {
    $html = '<details class="graf-datos"><summary>Ver los datos en tabla</summary><table><thead><tr>';
    foreach ($encabezados as $h) $html .= '<th scope="col">' . e($h) . '</th>';
    $html .= '</tr></thead><tbody>';
    foreach ($filas as $fila) {
        $html .= '<tr>';
        foreach (array_values($fila) as $i => $celda) {
            $html .= $i === 0 ? '<th scope="row">' . e((string)$celda) . '</th>' : '<td>' . e((string)$celda) . '</td>';
        }
        $html .= '</tr>';
    }
    return $html . '</tbody></table></details>';
}

/**
 * Citas por día (sin las canceladas), desde $atras días antes de hoy hasta $adelante después.
 * @return array ['etiquetas' => string[], 'valores' => int[], 'hoy' => índice de hoy]
 */
function serieAgenda(PDO $db, ?int $staffId, int $atras = 7, int $adelante = 7): array {
    $desde = date('Y-m-d', strtotime("-$atras day"));
    $hasta = date('Y-m-d', strtotime("+$adelante day"));
    $sql   = "SELECT date, COUNT(*) FROM appointments WHERE date BETWEEN ? AND ? AND status <> 'cancelled'"
           . ($staffId !== null ? ' AND staff_id = ?' : '') . ' GROUP BY date';
    $stmt  = $db->prepare($sql);
    $stmt->execute($staffId !== null ? [$desde, $hasta, $staffId] : [$desde, $hasta]);
    $porDia = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

    $etiquetas = $valores = [];
    for ($i = -$atras; $i <= $adelante; $i++) {
        $t = strtotime(($i >= 0 ? '+' : '') . "$i day");
        $etiquetas[] = [DIAS_CORTOS[(int)date('w', $t)], date('j', $t)];   // dos líneas en el eje
        $valores[]   = (int)($porDia[date('Y-m-d', $t)] ?? 0);
    }
    return ['etiquetas' => $etiquetas, 'valores' => $valores, 'hoy' => $atras];
}

/**
 * Ingresos y egresos de los últimos $meses meses (incluye el actual y los meses en cero).
 * @return array ['etiquetas' => string[], 'ingresos' => float[], 'egresos' => float[]]
 */
function serieMensualFinanzas(PDO $db, int $meses = 6): array {
    $primero = new DateTime('first day of this month');
    $primero->modify('-' . ($meses - 1) . ' months');

    $stmt = $db->prepare(
        "SELECT DATE_FORMAT(date, '%Y-%m') AS ym,
                SUM(CASE WHEN type = 'income'  THEN amount ELSE 0 END) AS ingresos,
                SUM(CASE WHEN type = 'expense' THEN amount ELSE 0 END) AS egresos
           FROM finances WHERE date >= ? GROUP BY ym"
    );
    $stmt->execute([$primero->format('Y-m-d')]);
    $porMes = [];
    foreach ($stmt->fetchAll() as $f) $porMes[$f['ym']] = $f;

    $serie = ['etiquetas' => [], 'ingresos' => [], 'egresos' => []];
    for ($i = 0; $i < $meses; $i++) {
        $m   = (clone $primero)->modify("+$i months");
        $fila = $porMes[$m->format('Y-m')] ?? null;
        $serie['etiquetas'][] = ucfirst(MESES_CORTOS[(int)$m->format('n')]) . ' ' . $m->format('y');
        $serie['ingresos'][]  = (float)($fila['ingresos'] ?? 0);
        $serie['egresos'][]   = (float)($fila['egresos'] ?? 0);
    }
    return $serie;
}

/**
 * Paginación corta: primera, última, la actual y sus vecinas; el resto con «…».
 * @param callable $url recibe el número de página y devuelve el enlace
 */
function paginacionCorta(int $actual, int $total, callable $url): string {
    if ($total <= 1) return '';

    $visibles = array_unique(array_filter([1, $actual - 1, $actual, $actual + 1, $total], fn($p) => $p >= 1 && $p <= $total));
    sort($visibles);
    $enlace = fn(int $p, string $texto, string $clase, string $extra = '') =>
        '<a class="' . $clase . '" href="' . e($url($p)) . '"' . $extra . '>' . $texto . '</a>';

    $html = '<nav class="pagination" aria-label="Páginas">'
          . $enlace(max(1, $actual - 1), '‹', $actual <= 1 ? 'disabled' : '', ' aria-label="Página anterior"');
    $previa = 0;
    foreach ($visibles as $p) {
        if ($p - $previa > 1) $html .= '<span class="salto">…</span>';
        $html .= $enlace($p, (string)$p, $p === $actual ? 'current' : '', $p === $actual ? ' aria-current="page"' : '');
        $previa = $p;
    }
    return $html . $enlace(min($total, $actual + 1), '›', $actual >= $total ? 'disabled' : '', ' aria-label="Página siguiente"') . '</nav>';
}

/** Datos de una serie listos para escribirlos dentro de un <script>. */
function jsonParaScript(array $datos): string {
    return json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

/**
 * Lista compacta de citas (próximas o recientes).
 * @param array $colores colores de profesionales; vacío = no mostrar con quién es
 */
function listaCitasCompacta(array $citas, array $colores = [], string $vacio = 'No hay citas por ahora.'): string {
    if (!$citas) return '<p class="graf-vacio graf-vacio--lista">' . e($vacio) . '</p>';

    $html = '<ul class="mini-list">';
    foreach ($citas as $a) {
        $html .= '<li><a class="mini-item" href="/Blue/cita.php?id=' . (int)$a['id'] . '">'
               . '<span class="mini-fecha"><b>' . date('j', strtotime($a['date'])) . '</b>' . MESES_CORTOS[(int)date('n', strtotime($a['date']))] . '</span>'
               . '<span class="mini-main"><span class="mini-name">' . e($a['client_name']) . '</span>'
               . '<span class="mini-sub">' . e(formatTime($a['time_start']) . ' · ' . ($a['services'] ?? '—')) . '</span>'
               . '<span class="mini-pie">' . badgeEstadoCita($a['status']);
        // Con quién es la cita: el color de la profesional se reconoce de un vistazo.
        if ($colores && !empty($a['staff_name'])) {
            $html .= etiquetaProfesional($a['staff_name'], colorDeProfesional($colores, (int)$a['staff_id']));
        }
        $html .= '</span></span></a></li>';
    }
    return $html . '</ul>';
}
