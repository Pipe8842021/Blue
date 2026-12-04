<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/h-inventario.php';
require_once __DIR__ . '/../includes/h-rentabilidad.php';

// Cabeceras de seguridad — costos y márgenes del negocio.
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

requireRole('admin', '/Blue/login.php');
$db         = getDB();
$disponible = inventarioDisponible($db);

$pestanas = [
    'insumos'      => 'Insumos',
    'recetas'      => 'Insumos por servicio',
    'movimientos'  => 'Movimientos',
    'rentabilidad' => 'Rentabilidad',
];

/** Ejecuta la acción del formulario; null si no se reconoce. */
function ejecutarAccionInventario(PDO $db, string $accion, array $post): ?array {
    $yo = (int)currentUser()['id'];
    $id = (int)($post['id'] ?? 0);

    return match ($accion) {
        'supply_save'     => guardarInsumo($db, $post),
        'supply_toggle'   => alternarInsumo($db, $id),
        'supply_delete'   => eliminarInsumo($db, $id),
        'supply_purchase' => registrarCompraInsumo($db, $post, $yo),
        'supply_adjust'   => ajustarExistenciasInsumo($db, $id, $post['real_quantity'] ?? '', (string)($post['reason'] ?? ''), $yo),
        'recipe_save'     => guardarRecetaServicio($db, (int)($post['service_id'] ?? 0),
            lineasDeFormulario((array)($post['linea_insumo'] ?? []), (array)($post['linea_cantidad'] ?? []))),
        default           => null,
    };
}

/** Une las dos listas del formulario de la receta en filas {supply_id, quantity}. */
function lineasDeFormulario(array $insumos, array $cantidades): array {
    $lineas = [];
    foreach ($insumos as $i => $insumoId) {
        $lineas[] = ['supply_id' => $insumoId, 'quantity' => $cantidades[$i] ?? ''];
    }
    return $lineas;
}

// ── Acciones (POST) ───────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion  = (string)($_POST['action'] ?? '');
    $destino = '/Blue/admin/inventory.php?tab=' . ($accion === 'recipe_save' ? 'recetas' : 'insumos');

    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        setFlash('error', 'Token de seguridad inválido. Intenta de nuevo.');
        header('Location: ' . $destino); exit;
    }

    try {
        $r = $disponible ? ejecutarAccionInventario($db, $accion, $_POST) : null;
        if ($r !== null) setFlash($r['ok'] ? 'success' : 'error', $r['msg']);
    } catch (Throwable $e) {
        error_log('[Blue/Inventario] ' . $accion . ': ' . $e->getMessage());
        setFlash('error', 'Ocurrió un error al guardar.');
    }
    header('Location: ' . $destino); exit;   // patrón PRG
}

// ── Datos de la pantalla ──────────────────────────────────
$tab = (string)($_GET['tab'] ?? '');
if (!isset($pestanas[$tab])) $tab = 'insumos';

// Periodo de «Movimientos» y «Rentabilidad»: por defecto, el mes en curso.
$desde = leerFecha($_GET['date_from'] ?? '', date('Y-m-01'));
$hasta = leerFecha($_GET['date_to'] ?? '', date('Y-m-d'));
if ($hasta < $desde) $hasta = $desde;

$pageTitle  = 'Inventario';
$activePage = 'inventory';
$extraCss   = ['/Blue/assets/css/m-inventario.css?v=' . @filemtime(__DIR__ . '/../assets/css/m-inventario.css')];
require_once __DIR__ . '/../includes/admin_layout.php';
?>

<div class="page-head">
  <div>
    <h2>Inventario</h2>
    <p>Los insumos que gastan los servicios, cuánto cuestan y lo que deja cada uno.</p>
  </div>
  <?php if ($disponible && $tab === 'insumos'): ?>
    <button type="button" class="btn btn-primary" data-abrir="insumo">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
      Nuevo insumo
    </button>
  <?php endif; ?>
</div>

<?php if (!$disponible): ?>
  <div class="flash flash-info">
    Para activar el inventario hay que correr la migración
    <strong>database/migrations/03_agenda.sql</strong> en la base de datos.
  </div>
<?php else: ?>
  <nav class="tabs inv-tabs" aria-label="Secciones del inventario">
    <?php foreach ($pestanas as $clave => $nombre): ?>
      <a class="tab <?= $tab === $clave ? 'active' : '' ?>" href="?tab=<?= e($clave) ?>"
         <?= $tab === $clave ? 'aria-current="page"' : '' ?>><?= e($nombre) ?></a>
    <?php endforeach; ?>
  </nav>

  <?php require __DIR__ . '/../includes/_inventario_' . $tab . '.php'; // $tab ya validado contra $pestanas ?>

  <script src="/Blue/assets/js/row-menu.js"></script>
  <script src="/Blue/assets/js/inventario.js?v=<?= @filemtime(__DIR__ . '/../assets/js/inventario.js') ?>"></script>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/admin_footer.php'; ?>
