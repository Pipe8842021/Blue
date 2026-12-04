<?php
/**
 * h-fechas.php — Fechas cortas en español para tablas, listas y gráficas.
 * (date('M') devuelve los meses en inglés: «Dec» en vez de «dic».)
 */

const MESES_CORTOS = [1 => 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
const MESES_LARGOS = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
const DIAS_CORTOS  = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];
const DIAS_LARGOS  = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

/** "29 nov" */
function fechaDiaMes(string $fecha): string {
    $t = strtotime($fecha);
    return date('j', $t) . ' ' . MESES_CORTOS[(int)date('n', $t)];
}

/** "29 nov 2026" */
function fechaCorta(string $fecha): string {
    return fechaDiaMes($fecha) . ' ' . date('Y', strtotime($fecha));
}

/** "Domingo 29 de noviembre" */
function fechaConDia(string $fecha): string {
    $t = strtotime($fecha);
    return ucfirst(DIAS_LARGOS[(int)date('w', $t)]) . ' ' . date('j', $t) . ' de ' . MESES_LARGOS[(int)date('n', $t)];
}
