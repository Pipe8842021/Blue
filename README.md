# Blue Therapy

Plataforma web para un centro de estética y spa: el cliente **reserva en línea las 24 horas** y el centro gestiona citas, equipo, clientes, productos y finanzas desde un panel privado.

Proyecto en equipo de 3 personas. Sin frameworks: PHP 8, MySQL y JavaScript puros.

![PHP](https://img.shields.io/badge/PHP-8-777BB4?logo=php&logoColor=white)
![MySQL](https://img.shields.io/badge/MySQL-PDO-4479A1?logo=mysql&logoColor=white)
![JavaScript](https://img.shields.io/badge/JavaScript-vanilla-F7DF1E?logo=javascript&logoColor=black)

<!-- Agrega aquí 2 o 3 capturas: la reserva en línea, el dashboard y el calendario.
     ![Reserva en línea](docs/img/reserva.png) -->

## Qué hace

**Para el cliente**
- Reserva en 4 pasos: servicios, horario con disponibilidad real, datos y confirmación.
- Agenda propia por profesional.
- Abono en línea con Wompi: la cita queda confirmada sola cuando el pago se aprueba.
- Cancelación con política de 24 horas y devolución del abono.
- Clientes VIP: con su teléfono y su documento registrado reservan sin abono y la cita queda confirmada al instante.
- Tienda de productos dentro de la página de inicio: catálogo, carrito y pedido sin salir de la portada.
- Vista previa al compartir el enlace (WhatsApp, Facebook): tarjeta con el logo, el nombre y la frase de la portada, generada sola.

**Para el centro**
- Dashboard con indicadores y gráficas (Chart.js).
- Citas con ciclo completo: pendiente, confirmada, completada o cancelada.
- Calendario, clientes con historial, servicios, galería y finanzas con resumen mensual.
- Etiqueta VIP para clientes: requiere su documento, que solo registra el administrador; desde la ficha se le avisa por WhatsApp.
- Panel del profesional (staff) con su agenda y sus citas.
- Inventario de insumos: cada cita completada los descuenta y muestra el margen real de cada servicio ([guía](docs/INVENTARIO.md)).
- Avisos por correo, enlaces directos a WhatsApp y comprobante imprimible.

## Cómo está hecho

| Capa | Tecnología |
|---|---|
| Backend | PHP 8 sin framework, PDO con consultas preparadas |
| Base de datos | MySQL / MariaDB, esquema normalizado con llaves foráneas |
| Frontend | HTML5, CSS3 propio, JavaScript vanilla, Chart.js por CDN |
| Pagos | Wompi (checkout firmado y webhook de eventos) |
| Servidor | Apache; corre en XAMPP y en un hosting LAMP estándar |

### Decisiones de diseño que vale la pena mirar

- **El monto del pago nunca viene del navegador.** El servidor suma los precios desde la base de datos y firma el checkout.
- **El horario se aparta mientras el cliente paga.** Si no paga en el tiempo configurado, el cupo se libera solo, sin necesidad de un cron.
- **Confirmar un pago es idempotente.** El regreso del cliente y el webhook llegan casi a la vez, y solo uno confirma la cita y registra el ingreso.
- **Sin llaves de Wompi, el sistema sigue funcionando** con el flujo manual de solicitud y confirmación.

## Seguridad

- Contraseñas con Bcrypt y sesiones con cookies `HttpOnly`.
- Protección CSRF en todas las acciones que modifican datos.
- Consultas preparadas (PDO) y escape de salida contra inyección SQL y XSS.
- Control de acceso por rol (administrador y profesional).
- Límite de intentos de login por IP y correo.
- `.htaccess` que bloquea `.git`, archivos `.sql`, `.md`, `.env` y las carpetas internas, y añade cabeceras de seguridad.

## Instalación local (XAMPP)

1. Clona el repositorio en `C:\xampp\htdocs\Blue`.
2. Arranca Apache y MySQL desde el panel de XAMPP.
3. Crea la base de datos `blue_db` e importa `database/blue.sql`.
4. Revisa `config/db.php` si tu usuario de MySQL no es el predeterminado.
5. Abre `http://localhost/Blue`.
6. El usuario administrador inicial viene en los datos de ejemplo de `blue.sql`. **Cambia su contraseña** en Configuración antes de usar el sistema con datos reales.

### Pagos con Wompi

Copia tus llaves de pruebas en `config/wompi.local.php` (ese archivo no se versiona) y usa el botón «Probar conexión con Wompi» en Configuración → Pagos en línea. La guía completa está en [`docs/PAGOS_WOMPI.md`](docs/PAGOS_WOMPI.md).

Mientras el archivo tenga las llaves de relleno, el sistema funciona en modo demostración y no cobra nada.

## Pruebas

Hay scripts de prueba en `tests/`. Cada uno crea datos temporales y los borra al terminar:

```bash
php tests/pagos_wompi.php   # 47 comprobaciones del flujo de pagos
php tests/agendas.php
php tests/cancelaciones.php
php tests/correo.php
php tests/tienda.php
php tests/inventario.php
php tests/xss_panel.php
php tests/ajustes.php
php tests/panel.php
php tests/legal.php
php tests/vip.php
php tests/compartir.php
php tests/seguridad.php    # correcciones de la auditoría de seguridad
```

Datos del negocio, logo, tableros e informes: [`docs/CONFIGURACION_Y_PANEL.md`](docs/CONFIGURACION_Y_PANEL.md).

## Estructura

```
admin/       panel de administración
staff/       panel del profesional
api/         reserva, pagos y webhooks (JSON)
includes/    sesión, funciones y ayudas por módulo
config/      conexión a la base de datos y pagos
database/    esquema, datos de ejemplo y migraciones
docs/        guías de cada módulo
tests/       scripts de prueba
assets/      CSS, JavaScript e imágenes
```

## Equipo

Felipe Toro, Ana y Jhonatan. Cada integrante trabajó en su propia rama y sus módulos, con migraciones separadas para no pisarse.

## Estado

Funcional de extremo a extremo. Los pagos están integrados y probados en modo pruebas de Wompi. WhatsApp se usa con enlaces manuales: la API de Meta se retiró porque exige Cámara de Comercio.
