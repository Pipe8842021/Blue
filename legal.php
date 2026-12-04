<?php
// ============================================================
// Blue Therapy — Información legal (pública)
// ------------------------------------------------------------
// Privacidad, tratamiento de datos, términos, cancelaciones, cookies,
// permisos y aviso legal en una sola página con índice. Los datos del
// negocio y las reglas salen de Configuración; los textos, de
// includes/_legal_textos.php.
// ============================================================
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/h-negocio.php';
require_once __DIR__ . '/includes/h-fechas.php';
require_once __DIR__ . '/includes/h-compartir.php';   // vista previa al compartir

const LEGAL_ACTUALIZADO = '2026-12-03';   // cambiar cada vez que se modifique un texto

$documentos = [
    'privacidad'    => 'Política de privacidad',
    'datos'         => 'Tratamiento de datos personales',
    'terminos'      => 'Términos y condiciones',
    'cancelaciones' => 'Cancelaciones y devoluciones',
    'cookies'       => 'Política de cookies',
    'permisos'      => 'Permisos y licencias',
    'aviso'         => 'Aviso legal',
];
$nombre = datoNegocio('nombre');
[$marca1, $marca2] = partesNombreNegocio();
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Información legal — <?= e($nombre) ?></title>
  <meta name="description" content="Privacidad, tratamiento de datos, términos, cancelaciones y cookies de <?= e($nombre) ?>.">
  <?= etiquetasCompartir('Información legal — ' . $nombre, 'Privacidad, tratamiento de datos, términos, cancelaciones y cookies de ' . $nombre . '.', '/legal.php') ?>
  <?= enlaceIconoNegocio() ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600;700&family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="/Blue/assets/css/legal.css?v=<?= @filemtime(__DIR__ . '/assets/css/legal.css') ?>">
</head>
<body>
<a class="lg-saltar" href="#contenido">Saltar al contenido</a>

<header class="lg-barra">
  <a class="lg-marca" href="/Blue/" aria-label="<?= e($nombre) ?>, ir al inicio">
    
      <span class="lg-marca-sello" aria-hidden="true">
        <?php if ($sello = selloLogoNegocio()): echo $sello; else: ?><svg viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5c-1.38 0-2.5-1.12-2.5-2.5S10.62 6.5 12 6.5s2.5 1.12 2.5 2.5S13.38 11.5 12 11.5z"/></svg><?php endif; ?>
      </span>
      <span class="lg-marca-texto"><span><?= e($marca1) ?></span><span><?= e($marca2) ?></span></span>
    
  </a>
  <a class="lg-volver" href="/Blue/">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="15 18 9 12 15 6"/></svg>
    Volver al inicio
  </a>
</header>

<div class="lg-cabecera">
  <h1>Información legal</h1>
  <p>Cómo cuidamos tus datos, las condiciones de nuestras reservas y compras, y quién está detrás de <?= e($nombre) ?>.
     Última actualización: <?= (int)date('j', strtotime(LEGAL_ACTUALIZADO)) ?> de <?= MESES_LARGOS[(int)date('n', strtotime(LEGAL_ACTUALIZADO))] ?> de <?= date('Y', strtotime(LEGAL_ACTUALIZADO)) ?>.</p>
</div>

<div class="lg-cuerpo">
  <nav class="lg-indice" aria-label="Documentos legales">
    <p class="lg-indice-titulo">En esta página</p>
    <ol>
      <?php foreach ($documentos as $ancla => $titulo): ?>
        <li><a href="#<?= $ancla ?>"><?= e($titulo) ?></a></li>
      <?php endforeach; ?>
    </ol>
  </nav>

  <main id="contenido" class="lg-documentos" tabindex="-1">
    <?php require __DIR__ . '/includes/_legal_textos.php'; ?>
  </main>
</div>

<footer class="lg-pie">
  <p>© <?= date('Y') ?> <?= e($nombre) ?>. Todos los derechos reservados.</p>
  <p>¿Dudas sobre tus datos? Escríbenos a <a href="mailto:<?= e(datoNegocio('correo')) ?>"><?= e(datoNegocio('correo')) ?></a></p>
</footer>

<script>
// Marca en el índice el documento que se está leyendo.
(() => {
  const enlaces = new Map([...document.querySelectorAll('.lg-indice a')].map(a => [a.hash.slice(1), a]));
  if (!('IntersectionObserver' in window)) return;
  const observador = new IntersectionObserver(entradas => {
    entradas.forEach(e => {
      if (!e.isIntersecting) return;
      enlaces.forEach(a => a.removeAttribute('aria-current'));
      enlaces.get(e.target.id)?.setAttribute('aria-current', 'true');
    });
  }, { rootMargin: '-20% 0px -70% 0px' });
  enlaces.forEach((_, id) => { const s = document.getElementById(id); if (s) observador.observe(s); });
})();
</script>
</body>
</html>
