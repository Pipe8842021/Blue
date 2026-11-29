<?php
// ============================================================
// Blue Therapy — Pruebas del inventario de insumos y la rentabilidad
// ------------------------------------------------------------
// Uso, desde la raíz del proyecto y con Apache + MySQL encendidos:
//
//     php tests/inventario.php
//
//   1. Números y formatos
//   2. Insumos
//   3. Compras, costo promedio y ajustes
//   4. Recetas por servicio
//   5. Completar una cita descuenta los insumos
//   6. Corregir lo gastado en una cita
//   7. Reabrir, editar y citas anteriores al módulo
//   8. Rentabilidad
//   9. Por HTTP: pantallas y permisos
//
// Crea sus propios datos (citas en 2031) y los borra al terminar.
// Solo corre por consola: la carpeta tests/ está bloqueada en .htaccess.
// ============================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/h-reservas.php';
require_once __DIR__ . '/../includes/h-agenda.php';
require_once __DIR__ . '/../includes/h-inventario.php';
require_once __DIR__ . '/../includes/h-consumo-insumos.php';
require_once __DIR__ . '/../includes/h-rentabilidad.php';

$resultado = ['ok' => 0, 'falla' => 0, 'omitida' => 0];
$creado    = ['insumos' => [], 'servicios' => [], 'citas' => [], 'usuarios' => [], 'telefonos' => []];
$sello     = bin2hex(random_bytes(3));

function seccion(string $titulo): void {
    echo "\n\033[1m{$titulo}\033[0m\n" . str_repeat('─', 60) . "\n";
}

function comprobar(string $descripcion, bool $cumple, string $detalle = ''): bool {
    global $resultado;
    $resultado[$cumple ? 'ok' : 'falla']++;
    $marca = $cumple ? "\033[32m[OK]\033[0m   " : "\033[31m[FALLA]\033[0m";
    echo "  {$marca} {$descripcion}" . ($detalle !== '' ? "  \033[90m({$detalle})\033[0m" : '') . "\n";
    return $cumple;
}

function omitir(string $descripcion, string $motivo): void {
    global $resultado;
    $resultado['omitida']++;
    echo "  \033[33m[--]\033[0m    {$descripcion}  \033[90m({$motivo})\033[0m\n";
}

/** Crea un insumo de prueba y devuelve su id. */
function insumoDePrueba(PDO $db, string $nombre, string $unidad = 'ml', float $minimo = 0): int {
    global $creado, $sello;
    $r = guardarInsumo($db, ['name' => "Zz {$nombre} {$sello}", 'unit' => $unidad, 'min_stock' => $minimo]);
    if (!$r['ok']) throw new RuntimeException($r['msg']);
    return $creado['insumos'][] = $r['id'];
}

function compra(PDO $db, int $insumo, float $envases, float $contenido, float $total, int $actor, bool $egreso = false): array {
    return registrarCompraInsumo($db, [
        'supply_id' => $insumo, 'packages' => $envases, 'content' => $contenido, 'total' => $total,
        'date' => '2031-03-01', 'note' => '', 'register_expense' => $egreso ? '1' : '',
    ], $actor);
}

function servicioDePrueba(PDO $db, string $nombre, float $precio): int {
    global $creado, $sello;
    $categoria = (int)$db->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $db->prepare('INSERT INTO services (category_id, name, duration_min, price, active) VALUES (?, ?, 30, ?, 1)')
       ->execute([$categoria, "Zz {$nombre} {$sello}", $precio]);
    return $creado['servicios'][] = (int)$db->lastInsertId();
}

function usuarioDePrueba(PDO $db, string $rol, string $clave): array {
    global $creado, $sello;
    $correo = "inv.{$rol}.{$sello}." . bin2hex(random_bytes(2)) . '@blue.test';
    $db->prepare('INSERT INTO users (name, email, password, role, active) VALUES (?, ?, ?, ?, 1)')
       ->execute(["Prueba Inventario {$rol}", $correo, password_hash($clave, PASSWORD_DEFAULT), $rol]);
    $creado['usuarios'][] = $id = (int)$db->lastInsertId();
    return ['id' => $id, 'email' => $correo];
}

/** Datos del formulario «Editar cita» (lo que recibe guardarCita). */
function formularioCita(array $servicios, string $estado, int $citaId = 0, array $extra = []): array {
    global $creado;
    $base = [
        'id' => $citaId, 'services' => $servicios, 'date' => '2031-03-10', 'time_start' => '09:00', 'status' => $estado,
    ];
    if ($citaId === 0) {
        $creado['telefonos'][] = $tel = '+57 397 ' . random_int(1000000, 9999999);
        $base['new_client_name']  = 'Prueba Inventario';
        $base['new_client_phone'] = $tel;
    } else {
        $base['client_id'] = (int)getDB()->query("SELECT client_id FROM appointments WHERE id = {$citaId}")->fetchColumn();
    }
    return array_merge($base, $extra);
}

function citaDePrueba(PDO $db, array $servicios, int $actor, ?int $staff = null, array $extra = []): int {
    global $creado;
    $r = guardarCita($db, formularioCita($servicios, 'confirmed', 0, $extra), $staff, $actor);
    if (!$r['ok']) throw new RuntimeException($r['msg']);
    $id = (int)$db->query('SELECT MAX(id) FROM appointments')->fetchColumn();
    return $creado['citas'][] = $id;
}

function stock(PDO $db, int $insumo): float {
    return (float)(insumoPorId($db, $insumo)['stock'] ?? 0);
}

function igual(float $a, float $b): bool {
    return abs($a - $b) < 0.005;
}

/** Línea de consumo de un insumo en una cita, o null. */
function lineaDe(PDO $db, int $cita, int $insumo): ?array {
    foreach (consumosDeCita($db, $cita) as $registro) {
        foreach ($registro['lineas'] as $l) {
            if ((int)$l['supply_id'] === $insumo) return $l;
        }
    }
    return null;
}

function limpiar(): void {
    global $creado;
    try {
        $db = getDB();
        if ($db->inTransaction()) $db->rollBack();
        foreach ($creado['citas'] as $id) {
            $db->prepare('DELETE FROM service_records WHERE appointment_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM notifications WHERE appointment_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM finances WHERE appointment_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM appointments WHERE id = ?')->execute([$id]);
        }
        foreach ($creado['servicios'] as $id) {
            $db->prepare('DELETE FROM service_records WHERE service_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM service_supplies WHERE service_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM services WHERE id = ?')->execute([$id]);
        }
        foreach ($creado['insumos'] as $id) {
            $nombre = (string)(insumoPorId($db, $id)['name'] ?? '');
            if ($nombre === '') continue;
            $db->prepare('DELETE FROM finances WHERE id IN (SELECT finance_id FROM supply_movements WHERE supply_id = ?)')->execute([$id]);
            $db->prepare("DELETE FROM notifications WHERE type = 'stock_bajo' AND body LIKE ?")->execute(["%{$nombre}%"]);
            $db->prepare('DELETE FROM service_record_supplies WHERE supply_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM service_supplies WHERE supply_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM supplies WHERE id = ?')->execute([$id]);
        }
        foreach ($creado['telefonos'] as $tel) {
            $db->prepare('DELETE FROM clients WHERE phone = ?')->execute([$tel]);
        }
        foreach ($creado['usuarios'] as $id) {
            $db->prepare('DELETE FROM finances WHERE registered_by = ?')->execute([$id]);
            $db->prepare('DELETE FROM login_throttle WHERE email IN (SELECT email FROM users WHERE id = ?)')->execute([$id]);
            $db->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        }
    } catch (Throwable $e) {
        echo "\n\033[31mNo se pudieron borrar todos los datos de prueba: " . $e->getMessage() . "\033[0m\n";
    }
}
register_shutdown_function('limpiar');

echo "\033[1mBlue Therapy — pruebas del inventario de insumos\033[0m\n";

try {
    $db = getDB();
    $db->query('SELECT 1 FROM supplies LIMIT 1');
} catch (Throwable $e) {
    echo "\033[31mFaltan las tablas del inventario: corre database/migrations/03_agenda.sql ({$e->getMessage()})\033[0m\n";
    exit(1);
}

$clave = bin2hex(random_bytes(8));
$admin = usuarioDePrueba($db, 'admin', $clave);
$staff = usuarioDePrueba($db, 'staff', $clave);
$otra  = usuarioDePrueba($db, 'staff', $clave);
$yo    = $admin['id'];

// ── 1. Números y formatos ─────────────────────────────────
seccion('1. Números y formatos');
comprobar('Acepta coma o punto decimal', leerCantidad('12,5') === 12.5 && leerCantidad(' 12.5 ') === 12.5);
comprobar('Rechaza texto, vacío y notación rara', leerCantidad('abc') === null && leerCantidad('') === null
    && leerCantidad('1e9') === null && leerCantidad([]) === null);
comprobar('Rechaza cantidades absurdamente grandes', leerCantidad('999999999999') === null);
comprobar('Muestra la cantidad con su unidad', formatearCantidadInsumo(12.5, 'ml') === '12,5 ml'
    && formatearCantidadInsumo(1500, 'g') === '1.500 g' && formatearCantidadInsumo(3, 'und') === '3 und');
comprobar('El costo por unidad conserva decimales útiles', formatearCostoUnitario(80) === '$80'
    && formatearCostoUnitario(12.5) === '$12,5' && formatearCostoUnitario(0.0375) === '$0,0375');

// ── 2. Insumos ────────────────────────────────────────────
seccion('2. Insumos');
$gel    = insumoDePrueba($db, 'Gel', 'ml', 100);
$guante = insumoDePrueba($db, 'Guantes', 'und', 0);
$crema  = insumoDePrueba($db, 'Crema', 'g', 0);

comprobar('Se crea sin existencias', igual(stock($db, $gel), 0));
comprobar('No admite dos con el mismo nombre', !guardarInsumo($db, ['name' => "Zz Gel {$sello}", 'unit' => 'ml'])['ok']);
comprobar('Exige nombre', !guardarInsumo($db, ['name' => '  ', 'unit' => 'ml'])['ok']);
comprobar('Exige una unidad válida', !guardarInsumo($db, ['name' => "Zz Mal {$sello}", 'unit' => 'litros'])['ok']);
comprobar('El mínimo no puede ser negativo', !guardarInsumo($db, ['name' => "Zz Mal {$sello}", 'unit' => 'ml', 'min_stock' => '-1'])['ok']);

// ── 3. Compras y ajustes ──────────────────────────────────
seccion('3. Compras, costo promedio y ajustes');
$r = compra($db, $gel, 2, 500, 40000, $yo, true);
$fila = insumoPorId($db, $gel);
comprobar('2 envases de 500 ml suman 1.000 ml', $r['ok'] && igual((float)$fila['stock'], 1000), $r['msg']);
comprobar('El costo por ml sale de lo pagado', igual((float)$fila['unit_cost'], 40));

$egreso = $db->prepare('SELECT f.* FROM finances f JOIN supply_movements m ON m.finance_id = f.id WHERE m.supply_id = ?');
$egreso->execute([$gel]);
$f = $egreso->fetch();
comprobar('La compra crea el egreso «Insumos»', $f && $f['type'] === 'expense' && $f['category'] === 'Insumos'
    && igual((float)$f['amount'], 40000) && $f['date'] === '2031-03-01' && (int)$f['registered_by'] === $yo);

compra($db, $gel, 1, 1000, 60000, $yo);
$fila = insumoPorId($db, $gel);
comprobar('Una compra más cara promedia el costo', igual((float)$fila['stock'], 2000) && igual((float)$fila['unit_cost'], 50), (string)$fila['unit_cost']);
$egreso->execute([$gel]);
comprobar('Sin marcar la casilla no se crea egreso', count($egreso->fetchAll()) === 1);

comprobar('Rechaza compras sin envases, contenido o precio', !compra($db, $gel, 0, 500, 100, $yo)['ok']
    && !compra($db, $gel, 1, 0, 100, $yo)['ok'] && !compra($db, $gel, 1, 500, 0, $yo)['ok']);
comprobar('Rechaza comprar un insumo que no existe', !compra($db, 999999999, 1, 1, 100, $yo)['ok']);

compra($db, $guante, 1, 100, 30000, $yo);
compra($db, $crema, 1, 200, 20000, $yo);

$r = ajustarExistenciasInsumo($db, $gel, '1900', 'Se derramó', $yo);
comprobar('El conteo físico deja las existencias reales', $r['ok'] && igual(stock($db, $gel), 1900), $r['msg']);
comprobar('El ajuste no cambia el costo', igual((float)insumoPorId($db, $gel)['unit_cost'], 50));
comprobar('El ajuste exige un motivo', !ajustarExistenciasInsumo($db, $gel, '1800', '  ', $yo)['ok']);
comprobar('Sin diferencia no registra nada', !ajustarExistenciasInsumo($db, $gel, '1900', 'Conteo', $yo)['ok']);
comprobar('No acepta existencias negativas en un conteo', !ajustarExistenciasInsumo($db, $gel, '-5', 'x', $yo)['ok']);
comprobar('Con historial la unidad ya no se cambia',
    !guardarInsumo($db, ['id' => $gel, 'name' => "Zz Gel {$sello}", 'unit' => 'g', 'min_stock' => 100])['ok']);
$r = guardarInsumo($db, ['id' => $crema, 'name' => "Zz Crema {$sello}", 'unit' => 'g', 'min_stock' => 0, 'unit_cost' => '110']);
comprobar('Se puede corregir el costo a mano', $r['ok'] && igual((float)insumoPorId($db, $crema)['unit_cost'], 110), $r['msg']);

// ── 4. Recetas ────────────────────────────────────────────
seccion('4. Recetas por servicio');
$facial = servicioDePrueba($db, 'Facial', 60000);
$masaje = servicioDePrueba($db, 'Masaje', 80000);

$r = guardarRecetaServicio($db, $facial, [
    ['supply_id' => $gel, 'quantity' => '30'], ['supply_id' => $guante, 'quantity' => '2'], ['supply_id' => 0, 'quantity' => ''],
]);
comprobar('Guarda los insumos de un servicio e ignora filas vacías', $r['ok'] && count(recetaDeServicio($db, $facial)) === 2, $r['msg']);
guardarRecetaServicio($db, $masaje, [['supply_id' => $crema, 'quantity' => '20']]);
comprobar('Un insumo repetido se rechaza', !guardarRecetaServicio($db, $facial,
    [['supply_id' => $gel, 'quantity' => 1], ['supply_id' => $gel, 'quantity' => 2]])['ok']);
comprobar('Una cantidad en cero se rechaza', !guardarRecetaServicio($db, $facial, [['supply_id' => $gel, 'quantity' => '0']])['ok']);
comprobar('Una receta rechazada no borra la anterior', count(recetaDeServicio($db, $facial)) === 2);

$costos = array_column(serviciosConCostoDeReceta($db), null, 'id');
comprobar('El costo del servicio suma sus insumos (30×50 + 2×300)', igual((float)$costos[$facial]['costo'], 2100), (string)$costos[$facial]['costo']);
comprobar('No se elimina un insumo con historial o en recetas', !eliminarInsumo($db, $gel)['ok']);
$sobrante = insumoDePrueba($db, 'Sobrante');
comprobar('Uno sin uso sí se elimina', eliminarInsumo($db, $sobrante)['ok'] && insumoPorId($db, $sobrante) === null);

// ── 5. Completar una cita ─────────────────────────────────
seccion('5. Completar una cita descuenta los insumos');
$cita = citaDePrueba($db, [$facial, $masaje], $yo, $staff['id']);
comprobar('Una cita confirmada todavía no descuenta', igual(stock($db, $gel), 1900) && consumosDeCita($db, $cita) === []);

$r = completarCita($db, $cita, $yo);
comprobar('Completar la cita funciona', $r['ok'], $r['msg']);
comprobar('Descuenta la receta de cada servicio',
    igual(stock($db, $gel), 1870) && igual(stock($db, $guante), 98) && igual(stock($db, $crema), 180));
$registros = consumosDeCita($db, $cita);
comprobar('Queda un registro por servicio con su precio', count($registros) === 2
    && igual((float)array_sum(array_column($registros, 'price')), 140000));
comprobar('Guarda el costo del momento', igual((float)lineaDe($db, $cita, $gel)['unit_cost'], 50));

completarCita($db, $cita, $yo);
comprobar('Completarla dos veces no descuenta dos veces', igual(stock($db, $gel), 1870) && count(consumosDeCita($db, $cita)) === 2);
$ing = $db->prepare("SELECT COUNT(*) FROM finances WHERE appointment_id = ? AND type = 'income'");
$ing->execute([$cita]);
comprobar('Y el ingreso se registra una sola vez', (int)$ing->fetchColumn() === 1);
comprobar('Una cita que no existe no se completa', !completarCita($db, 999999999, $yo)['ok']);

compra($db, $gel, 1, 1000, 90000, $yo);
comprobar('Un cambio de precio posterior no altera lo ya gastado', igual((float)lineaDe($db, $cita, $gel)['unit_cost'], 50));

// ── 6. Corregir lo gastado ────────────────────────────────
seccion('6. Corregir lo gastado en una cita');
$gelAntes = stock($db, $gel);
$linea = lineaDe($db, $cita, $gel);
$r = ajustarConsumoDeCita($db, $cita, ['cantidad' => [$linea['id'] => '45']], $yo);
comprobar('Subir la cantidad descuenta solo la diferencia', $r['ok'] && igual(stock($db, $gel), $gelAntes - 15), $r['msg']);
ajustarConsumoDeCita($db, $cita, ['cantidad' => [$linea['id'] => '10']], $yo);
comprobar('Bajarla devuelve la diferencia', igual(stock($db, $gel), $gelAntes + 20));

$idFacial = 0;
foreach (consumosDeCita($db, $cita) as $x) if ((int)$x['service_id'] === $facial) $idFacial = (int)$x['id'];
$r = ajustarConsumoDeCita($db, $cita, ['nuevo_registro' => $idFacial, 'nuevo_insumo' => $crema, 'nueva_cantidad' => '5'], $yo);
comprobar('Se puede agregar un insumo que no estaba en la receta', $r['ok'] && igual(stock($db, $crema), 175), $r['msg']);

$lineaGuante = lineaDe($db, $cita, $guante);
ajustarConsumoDeCita($db, $cita, ['cantidad' => [$lineaGuante['id'] => '0']], $yo);
comprobar('Poner cero quita la línea y devuelve todo', lineaDe($db, $cita, $guante) === null && igual(stock($db, $guante), 100));

$ajena = citaDePrueba($db, [$facial], $yo, $staff['id']);
completarCita($db, $ajena, $yo);
$lineaAjena = lineaDe($db, $ajena, $gel);
$antes = stock($db, $gel);
ajustarConsumoDeCita($db, $cita, ['cantidad' => [$lineaAjena['id'] => '1']], $yo);
comprobar('No se corrigen líneas de otra cita', igual(stock($db, $gel), $antes) && igual((float)lineaDe($db, $ajena, $gel)['quantity'], 30));
$r = ajustarConsumoDeCita($db, $cita, ['cantidad' => [$linea['id'] => 'abc']], $yo);
comprobar('Una cantidad inválida no cambia nada', !$r['ok'] && igual((float)lineaDe($db, $cita, $gel)['quantity'], 10), $r['msg']);

// ── 7. Reabrir, editar e históricas ───────────────────────
seccion('7. Reabrir, editar y citas anteriores al módulo');
$antes = stock($db, $gel);
$r = guardarCita($db, formularioCita([$facial], 'confirmed', $ajena), null, $yo);
comprobar('Reabrir una cita devuelve los insumos', $r['ok'] && igual(stock($db, $gel), $antes + 30) && consumosDeCita($db, $ajena) === [], $r['msg']);
$r = guardarCita($db, formularioCita([$facial], 'completed', $ajena), null, $yo);
comprobar('Volver a completarla desde «Editar cita» los descuenta', $r['ok'] && igual(stock($db, $gel), $antes), $r['msg']);

$antesCrema = stock($db, $crema);
guardarCita($db, formularioCita([$facial], 'completed', $cita, ['staff_id' => $staff['id']]), null, $yo);
comprobar('Quitar un servicio de una cita completada devuelve lo suyo', igual(stock($db, $crema), $antesCrema + 20)
    && count(consumosDeCita($db, $cita)) === 1, (string)stock($db, $crema));
comprobar('Y respeta las correcciones del servicio que sigue', igual((float)lineaDe($db, $cita, $gel)['quantity'], 10)
    && lineaDe($db, $cita, $guante) === null);

$vieja = citaDePrueba($db, [$facial], $yo);
$db->prepare("UPDATE appointments SET status = 'completed' WHERE id = ?")->execute([$vieja]);
$antes = stock($db, $gel);
guardarCita($db, formularioCita([$facial], 'completed', $vieja, ['notes' => 'nota']), null, $yo);
completarCita($db, $vieja, $yo);
comprobar('Una cita completada antes del módulo no descuenta', igual(stock($db, $gel), $antes) && consumosDeCita($db, $vieja) === []);

// El formulario «Editar cita» solo muestra servicios activos.
$retirado = citaDePrueba($db, [$facial, $masaje], $yo);
completarCita($db, $retirado, $yo);
$db->prepare('UPDATE services SET active = 0 WHERE id = ?')->execute([$masaje]);
$antesCrema = stock($db, $crema);
$r = guardarCita($db, formularioCita([$facial], 'completed', $retirado, ['notes' => 'solo una nota']), null, $yo);
comprobar('Editar la cita no borra un servicio desactivado ni devuelve sus insumos', $r['ok']
    && count(consumosDeCita($db, $retirado)) === 2 && igual(stock($db, $crema), $antesCrema), $r['msg'] . ' ' . stock($db, $crema));
$db->prepare('UPDATE services SET active = 1 WHERE id = ?')->execute([$masaje]);

// La devolución queda con la fecha de la cita, igual que el consumo que anula.
guardarCita($db, formularioCita([$facial, $masaje], 'confirmed', $retirado, ['date' => '2031-03-12']), null, $yo);
$fechas = $db->prepare('SELECT DISTINCT moved_on FROM supply_movements WHERE appointment_id = ?');
$fechas->execute([$retirado]);
comprobar('Consumos y devoluciones siguen la fecha de la cita', $fechas->fetchAll(PDO::FETCH_COLUMN) === ['2031-03-12']);

$otroServicio = citaDePrueba($db, [], $yo, null, ['other_service' => 'Perfilado de cejas']);
completarCita($db, $otroServicio, $yo);
$reg = consumosDeCita($db, $otroServicio);
comprobar('«Otro servicio» se registra sin receta', count($reg) === 1 && $reg[0]['service_id'] === null && $reg[0]['lineas'] === []);
$r = ajustarConsumoDeCita($db, $otroServicio, ['nuevo_registro' => $reg[0]['id'], 'nuevo_insumo' => $guante, 'nueva_cantidad' => '1'], $yo);
comprobar('Y se le puede anotar lo gastado', $r['ok'] && igual(stock($db, $guante), 97), $r['msg'] . ' ' . stock($db, $guante));

$escaso = insumoDePrueba($db, 'Escaso', 'und', 5);
compra($db, $escaso, 1, 6, 6000, $yo);
$depil = servicioDePrueba($db, 'Depilacion', 50000);
guardarRecetaServicio($db, $depil, [['supply_id' => $escaso, 'quantity' => '4']]);
$r = completarCita($db, citaDePrueba($db, [$depil], $yo), $yo);
comprobar('Avisa cuando un insumo se está acabando', $r['ok'] && count($r['avisos']) === 1 && str_contains($r['avisos'][0], 'Escaso'));
$n = $db->prepare("SELECT COUNT(*) FROM notifications WHERE type = 'stock_bajo' AND user_id = ? AND body LIKE ?");
$n->execute([$yo, "%Escaso {$sello}%"]);
comprobar('Y les llega a los administradores en la campana', (int)$n->fetchColumn() === 1);
$r = completarCita($db, citaDePrueba($db, [$depil], $yo), $yo);
comprobar('Si no alcanza, la cita se completa igual y queda en negativo', $r['ok'] && igual(stock($db, $escaso), -2), (string)stock($db, $escaso));
$n->execute([$yo, "%Escaso {$sello}%"]);
comprobar('La campana no repite el aviso mientras siga escaso', (int)$n->fetchColumn() === 1);
comprobar('El inventario cuenta los insumos por acabarse', insumosConPocoStock($db) >= 1);
compra($db, $escaso, 1, 10, 20000, $yo);
comprobar('Comprar sobre existencias negativas toma el precio nuevo', igual((float)insumoPorId($db, $escaso)['unit_cost'], 2000));

alternarInsumo($db, $escaso);
$antes = stock($db, $escaso);
completarCita($db, citaDePrueba($db, [$depil], $yo), $yo);
comprobar('Un insumo desactivado ya no se descuenta', igual(stock($db, $escaso), $antes));

// ── 8. Rentabilidad ───────────────────────────────────────
seccion('8. Rentabilidad');
$filas = array_column(rentabilidadPorServicio($db, '2031-03-10', '2031-03-10'), null, 'service_key');
$f = $filas[$facial] ?? [];
$costoEsperado = 0.0;
foreach ([$cita, $ajena] as $id) {
    foreach (consumosDeCita($db, $id) as $registro) {
        foreach ($registro['lineas'] as $l) $costoEsperado += (float)$l['quantity'] * (float)$l['unit_cost'];
    }
}
comprobar('Agrupa las veces que se hizo cada servicio', ($f['veces'] ?? 0) === 2);
comprobar('Suma ingresos al precio del servicio', igual((float)($f['ingresos'] ?? 0), 120000));
comprobar('Suma el costo real de los insumos gastados', igual((float)($f['costo'] ?? 0), $costoEsperado),
    ($f['costo'] ?? '?') . ' vs ' . $costoEsperado);
comprobar('Margen = ingresos − insumos', igual((float)($f['margen'] ?? 0), (float)($f['ingresos'] ?? 0) - (float)($f['costo'] ?? 0)));
$res = resumenRentabilidad($db, '2031-03-10', '2031-03-10');
comprobar('El resumen cuadra con el detalle', igual($res['ingresos'], (float)array_sum(array_column($filas, 'ingresos')))
    && igual($res['costo'], (float)array_sum(array_column($filas, 'costo'))) && igual($res['margen'], $res['ingresos'] - $res['costo']));
comprobar('Cuenta los servicios hechos sin insumos anotados', $res['sin_insumos'] >= 1 && $res['servicios'] >= 4);
$hoy = date('Y-m-d');
comprobar('Informa aparte lo perdido en ajustes', resumenRentabilidad($db, $hoy, $hoy)['ajustes'] <= -4999.99);
comprobar('Sin ingresos no hay porcentaje', margenPorcentaje(0, -10) === null && margenPorcentaje(200, 50) === 25.0);
comprobar('Un periodo sin servicios da ceros', resumenRentabilidad($db, '1999-01-01', '1999-01-02')['servicios'] === 0);

// ── 9. Por HTTP ───────────────────────────────────────────
seccion('9. Por HTTP');
function http(string $url, array $opciones = []): array {
    $ch = curl_init($url);
    $o  = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20];
    if (!empty($opciones['cookies'])) { $o[CURLOPT_COOKIEJAR] = $opciones['cookies']; $o[CURLOPT_COOKIEFILE] = $opciones['cookies']; }
    if (array_key_exists('post', $opciones)) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($opciones['post']); }
    curl_setopt_array($ch, $o);
    $cuerpo = curl_exec($ch);
    $codigo = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$codigo, (string)$cuerpo];
}
function tokenDe(string $html): string {
    return preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m) ? $m[1] : '';
}
function sesion(string $base, array $usuario, string $clave): string {
    $cookies = tempnam(sys_get_temp_dir(), 'blue');
    [, $html] = http("{$base}/login.php", ['cookies' => $cookies]);
    http("{$base}/login.php", ['cookies' => $cookies,
        'post' => ['email' => $usuario['email'], 'password' => $clave, 'csrf_token' => tokenDe($html)]]);
    return $cookies;
}
function sinErroresPhp(string $html): bool {
    return !preg_match('/(Fatal error|Warning|Notice|Deprecated|Parse error)<\/b>/', $html);
}

$base = urlPublicaBlue();
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--base=')) $base = rtrim(substr($arg, 7), '/');
}
[$codigo] = http("{$base}/admin/inventory.php");
if ($codigo === 0) {
    omitir("Pruebas por HTTP contra {$base}", 'Apache no responde');
} else {
    comprobar('Sin sesión el inventario redirige al login', $codigo === 302, "HTTP {$codigo}");

    $ca = sesion($base, $admin, $clave);
    foreach (['insumos', 'recetas', 'movimientos', 'rentabilidad'] as $tab) {
        [$codigo, $html] = http("{$base}/admin/inventory.php?tab={$tab}&date_from=2031-03-01&date_to=2031-03-31", ['cookies' => $ca]);
        comprobar("La pestaña «{$tab}» carga sin errores", $codigo === 200 && sinErroresPhp($html)
            && str_contains($html, '</html>'), "HTTP {$codigo}");
    }
    [, $html] = http("{$base}/admin/inventory.php", ['cookies' => $ca]);
    $compraWeb = ['action' => 'supply_purchase', 'supply_id' => $crema, 'packages' => '1', 'content' => '50',
                  'total' => '5000', 'date' => '2031-03-02'];
    $antes = stock($db, $crema);
    http("{$base}/admin/inventory.php", ['cookies' => $ca, 'post' => $compraWeb + ['csrf_token' => str_repeat('0', 64)]]);
    comprobar('Con un token CSRF falso no se registra la compra', igual(stock($db, $crema), $antes));
    [$codigo] = http("{$base}/admin/inventory.php", ['cookies' => $ca, 'post' => $compraWeb + ['csrf_token' => tokenDe($html)]]);
    comprobar('Con el token correcto la compra se registra', $codigo === 302 && igual(stock($db, $crema), $antes + 50), "HTTP {$codigo}");

    [$codigo, $html] = http("{$base}/admin/finances.php?date_from=2031-03-01&date_to=2031-03-31", ['cookies' => $ca]);
    comprobar('Finanzas muestra el margen de los servicios', $codigo === 200 && sinErroresPhp($html)
        && str_contains($html, 'Margen de los servicios'), "HTTP {$codigo}");

    [$codigo, $html] = http("{$base}/cita.php?id={$cita}", ['cookies' => $ca]);
    comprobar('El administrador ve los insumos y su costo en la cita', $codigo === 200 && sinErroresPhp($html)
        && str_contains($html, 'Insumos utilizados') && str_contains($html, 'Costo de insumos'), "HTTP {$codigo}");

    $cs = sesion($base, $staff, $clave);
    [$codigo] = http("{$base}/admin/inventory.php", ['cookies' => $cs]);
    comprobar('Una profesional no entra al inventario', $codigo === 302, "HTTP {$codigo}");
    [$codigo, $html] = http("{$base}/cita.php?id={$cita}", ['cookies' => $cs]);
    comprobar('En su cita ve las cantidades pero no los costos', $codigo === 200 && sinErroresPhp($html)
        && str_contains($html, 'Insumos utilizados') && !str_contains($html, 'Costo de insumos'), "HTTP {$codigo}");
    $linea = lineaDe($db, $cita, $gel);
    http("{$base}/cita.php?id={$cita}", ['cookies' => $cs, 'post' => [
        'action' => 'guardar_insumos', 'csrf_token' => tokenDe($html), 'cantidad' => [$linea['id'] => '12']]]);
    comprobar('Y puede corregirlas', igual((float)lineaDe($db, $cita, $gel)['quantity'], 12));

    $co = sesion($base, $otra, $clave);
    [, $htmlLogin] = http("{$base}/cita.php?id={$cita}", ['cookies' => $co]);
    http("{$base}/cita.php?id={$cita}", ['cookies' => $co, 'post' => [
        'action' => 'guardar_insumos', 'csrf_token' => tokenDe($htmlLogin), 'cantidad' => [$linea['id'] => '1']]]);
    comprobar('Otra profesional no puede tocar esa cita', igual((float)lineaDe($db, $cita, $gel)['quantity'], 12));

    $token = tokenEnlaceCita($db, $cita);
    [$codigo, $html] = http("{$base}/cita.php?id={$cita}&t={$token}");
    comprobar('El cliente nunca ve los insumos', $codigo === 200 && !str_contains($html, 'Insumos utilizados'), "HTTP {$codigo}");
}

// ── Resumen ───────────────────────────────────────────────
seccion('Resumen');
printf("  %d correctas · %d fallas · %d omitidas\n", $resultado['ok'], $resultado['falla'], $resultado['omitida']);
exit($resultado['falla'] > 0 ? 1 : 0);
