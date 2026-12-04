<?php
/**
 * La tienda vive en la página de inicio (sección #tienda, includes/_tienda_inicio.php).
 * Esta dirección se conserva para que los enlaces viejos (correos, redes, favoritos)
 * sigan funcionando: lleva directo a la sección.
 */
header('Location: /Blue/#tienda', true, 301);
exit;
