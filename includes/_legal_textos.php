<?php
/**
 * Textos legales de legal.php. Describen lo que el sistema hace de verdad:
 * si cambia qué datos se piden, qué cookies se usan o con quién se comparten,
 * hay que actualizar aquí y la constante LEGAL_ACTUALIZADO de legal.php.
 *
 * Borrador para que el negocio lo revise con su asesor legal antes de publicar.
 */
$n         = e(datoNegocio('nombre'));
$titular   = datoNegocio('razon_social') !== '' ? e(datoNegocio('razon_social')) : $n;
$correo    = e(datoNegocio('correo'));
$telefono  = e(datoNegocio('telefono'));
$direccion = e(datoNegocio('direccion'));
$horas     = horasMinimasCancelacion();
$horasPago = horasPedidoSinPago();
$pendiente = '<span class="lg-pendiente">pendiente de publicar</span>';
$contacto  = "<a href=\"mailto:{$correo}\">{$correo}</a> o al {$telefono}";
?>

<section class="lg-doc" id="privacidad" aria-labelledby="t-privacidad">
  <h2 id="t-privacidad">Política de privacidad</h2>
  <p>En <?= $n ?> solo pedimos los datos que necesitamos para atenderte. Esto es lo que recogemos y para qué:</p>
  <ul>
    <li><strong>Al reservar una cita:</strong> nombre, teléfono, correo (opcional) y las notas que quieras dejarnos.
        Los usamos para agendarte, confirmar tu cita y atenderte.</li>
    <li><strong>Al comprar en la tienda:</strong> nombre, teléfono, correo (opcional) y los productos de tu pedido,
        para prepararlo y avisarte cuando esté listo.</li>
    <li><strong>Al pagar en línea:</strong> el pago lo procesa Wompi en su propio sitio. Nosotros no vemos ni guardamos
        los datos de tu tarjeta o cuenta; solo recibimos la referencia, el medio de pago y el valor.</li>
    <li><strong>Durante tu atención:</strong> guardamos el historial de tus citas y los servicios realizados, para
        darte continuidad y recomendarte bien.</li>
    <li><strong>Si eres cliente VIP:</strong> tu número de documento, que registra nuestro equipo con tu autorización.
        Lo usamos solo para confirmar que eres tú cuando reservas sin abono; nunca se muestra en el sitio.</li>
  </ul>
  <p>Solo te escribimos por correo si lo autorizas al reservar o comprar. No vendemos ni alquilamos tus datos.
     Los compartimos únicamente con quienes nos ayudan a prestar el servicio: la pasarela de pagos (Wompi),
     el proveedor de correo con el que enviamos los avisos y el proveedor que aloja el sitio.</p>
</section>

<section class="lg-doc" id="datos" aria-labelledby="t-datos">
  <h2 id="t-datos">Tratamiento de datos personales</h2>
  <p>Esta política cumple la Ley 1581 de 2012 y el Decreto 1377 de 2013 sobre protección de datos personales en Colombia.</p>
  <dl class="lg-ficha">
    <div><dt>Responsable</dt><dd><?= $titular ?></dd></div>
    <div><dt>Dirección</dt><dd><?= $direccion ?></dd></div>
    <div><dt>Contacto para tus datos</dt><dd><?= $contacto ?></dd></div>
  </dl>
  <h3>Para qué usamos tus datos</h3>
  <p>Gestionar tus citas y pedidos, cobrar los abonos y compras, avisarte cambios en lo que reservaste, mantener tu
     historial de atención y cumplir nuestras obligaciones contables y tributarias.</p>
  <h3>Datos sensibles</h3>
  <p>Si en las notas nos cuentas algo sobre tu salud (por ejemplo, alergias), lo usamos solo para atenderte con
     seguridad. Compartir esa información es voluntario.</p>
  <h3>Tus derechos</h3>
  <p>Puedes conocer, actualizar, rectificar y pedir que se borren tus datos; revocar la autorización que nos diste;
     pedir prueba de esa autorización y presentar quejas ante la Superintendencia de Industria y Comercio.
     Escríbenos a <?= $contacto ?>. Respondemos las consultas en máximo 10 días hábiles y los reclamos en máximo
     15 días hábiles, como indica la ley.</p>
  <h3>Cuánto tiempo los guardamos</h3>
  <p>Mientras seas cliente y, después, el tiempo que exijan las normas contables y tributarias. Si eres menor de edad,
     la reserva debe hacerla tu madre, padre o representante legal.</p>
</section>

<section class="lg-doc" id="terminos" aria-labelledby="t-terminos">
  <h2 id="t-terminos">Términos y condiciones</h2>
  <h3>Reservas</h3>
  <p>Al reservar eliges los servicios, el horario y, si quieres, la profesional. La cita queda confirmada cuando el
     equipo la confirma o cuando se aprueba el abono en línea, si se pide. La cita de valoración no tiene costo, y los
     servicios que no están en el catálogo se cotizan antes de confirmarlos.</p>
  <h3>Precios y pagos</h3>
  <p>Los precios están en pesos colombianos y pueden cambiar; te confirmamos el valor al agendar. El abono en línea
     separa tu horario y el saldo se paga en el centro el día de la cita.</p>
  <h3>Tienda</h3>
  <p>Los pedidos se recogen en el centro. Un pedido se prepara cuando se recibe el pago<?php if ($horasPago > 0): ?> y, si no
     se paga en <?= $horasPago ?> horas, se anula y los productos vuelven a estar disponibles<?php endif; ?>.</p>
  <h3>Tratamientos</h3>
  <p>Cada piel y cada cuerpo responden distinto: por eso hacemos valoración previa cuando el tratamiento lo requiere.
     Cuéntanos cualquier condición de salud antes de tu cita.</p>
</section>

<section class="lg-doc" id="cancelaciones" aria-labelledby="t-cancelaciones">
  <h2 id="t-cancelaciones">Cancelaciones y devoluciones</h2>
  <ul>
    <li>Puedes cancelar tu cita desde el enlace que te enviamos hasta <strong><?= $horas ?> horas</strong> antes.
        En ese caso te devolvemos el abono al mismo medio de pago.</li>
    <li>Si faltan menos de <?= $horas ?> horas, escríbenos para cancelar o reprogramar. El abono de una cancelación
        tardía no se devuelve.</li>
    <li>Si el centro cancela tu cita, te devolvemos el abono completo.</li>
    <li>Si cancelas un pedido de la tienda que ya pagaste, te devolvemos el dinero por el mismo medio.</li>
  </ul>
  <p>Las devoluciones se hacen en los días hábiles siguientes; el tiempo en que se ven reflejadas depende de tu banco.</p>
</section>

<section class="lg-doc" id="cookies" aria-labelledby="t-cookies">
  <h2 id="t-cookies">Política de cookies</h2>
  <p>No usamos cookies de publicidad ni de analítica. Esto es lo único que el sitio guarda en tu navegador:</p>
  <div class="lg-tabla">
    <table>
      <thead><tr><th scope="col">Nombre</th><th scope="col">Para qué sirve</th><th scope="col">Cuánto dura</th></tr></thead>
      <tbody>
        <tr><th scope="row"><code>blue_session</code></th><td>Protege los formularios de reserva y compra, y mantiene abierta la sesión del equipo.</td><td>Hasta que cierras el navegador</td></tr>
        <tr><th scope="row">Carrito de la tienda</th><td>Recuerda los productos que agregaste. Se guarda solo en tu navegador hasta que haces el pedido.</td><td>Hasta que lo vacías</td></tr>
      </tbody>
    </table>
  </div>
  <p>Además, el sitio carga sus tipografías desde Google Fonts, y al pagar pasas al sitio de Wompi, que aplica su
     propia política. Puedes borrar o bloquear las cookies desde tu navegador, pero sin la cookie de sesión no
     podrás reservar ni comprar.</p>
</section>

<section class="lg-doc" id="permisos" aria-labelledby="t-permisos">
  <h2 id="t-permisos">Permisos y licencias</h2>
  <?php if (datoNegocio('permisos') !== ''): // Configuración → Datos del negocio → Datos legales ?>
    <?php foreach (explode("\n\n", datoNegocio('permisos')) as $parrafo): ?>
      <p><?= nl2br(e($parrafo)) ?></p>
    <?php endforeach; ?>
  <?php else: ?>
    <p>Aquí publicaremos los registros y permisos sanitarios del centro y la información de las profesionales que
       prestan los servicios.</p>
    <span class="lg-estado">Próximamente</span>
  <?php endif; ?>
</section>

<section class="lg-doc" id="aviso" aria-labelledby="t-aviso">
  <h2 id="t-aviso">Aviso legal</h2>
  <dl class="lg-ficha">
    <div><dt>Nombre comercial</dt><dd><?= $n ?></dd></div>
    <div><dt>Razón social o titular</dt><dd><?= datoNegocio('razon_social') !== '' ? $titular : $pendiente ?></dd></div>
    <div><dt>NIT</dt><dd><?= datoNegocio('nit') !== '' ? e(datoNegocio('nit')) : $pendiente ?></dd></div>
    <div><dt>Dirección</dt><dd><?= $direccion ?></dd></div>
    <div><dt>Contacto</dt><dd><?= $contacto ?></dd></div>
  </dl>
  <p>Los textos, imágenes y marcas de este sitio pertenecen a <?= $titular ?> o se usan con permiso. No los copies sin
     autorización. Este sitio se rige por las leyes de Colombia.</p>
</section>
