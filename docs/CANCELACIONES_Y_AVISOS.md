# Cancelaciones, devolución del abono y avisos al equipo

Responsable: **Felipe**. Código en `includes/h-cancelaciones.php` e `includes/h-notificaciones.php`.

---

## 1. Poner la base al día

```bash
mysql -u root blue_db < database/migrations/02_finanzas.sql   # devolución del abono en `payments`
mysql -u root blue_db < database/migrations/03_agenda.sql     # quién canceló + tabla `notifications`
```

Ambas son idempotentes. **Sin la 03 la cancelación no funciona** (usa `cancelled_at`, `cancelled_by`,
`cancel_reason`). La campana del panel sí degrada: sin la tabla simplemente no aparece.

## 2. Política de cancelación

Se configura en `config/negocio.php`:

```php
'horas_minimas_cancelacion' => 24,
```

| Quién cancela | Cuándo | Qué pasa con el abono |
|---|---|---|
| **Cliente**, desde su enlace (`cita.php`) | con al menos 24 h de anticipación | queda **por devolver** |
| Cliente | con menos de 24 h | no puede cancelar en línea: se le pide escribir por WhatsApp |
| **Equipo** (Citas, Mis citas o «Editar cita») | a tiempo | queda **por devolver** |
| Equipo | tarde | el centro **conserva** el abono |

- El cliente no puede cancelar mientras su pago en línea está en proceso.
- Un **administrador** puede decidir devolver igual un abono de cancelación tardía
  (botón «Devolverlo de todas formas» en la cita), por ejemplo si canceló el centro.

## 3. Devolver el abono

1. La devolución se hace **en el panel de Wompi** (la referencia aparece en la cita).
2. En la cita, un administrador pulsa **«Ya lo devolví: registrar devolución»**.
3. Eso marca el abono como devuelto y crea el **egreso** «Devolución de abono» en Finanzas.

El cliente ve en su enlace si el abono está por devolver o ya fue devuelto.

## 4. Avisos al equipo (campana)

La campana está en la barra superior del panel de admin y del panel de la profesional.

| Aviso | Lo reciben |
|---|---|
| Nueva reserva en línea | administradores + profesional asignada |
| Abono aprobado: cita confirmada | administradores + profesional asignada |
| Cita cancelada | administradores + profesional asignada (menos quien canceló) |
| Novedad del equipo | todo el equipo activo menos quien la publica |

- Las **novedades** las envía un administrador desde la campana → «Enviar una novedad al equipo».
- Al cliente, cuando se cancela, le llega el correo (si lo pidió).

## 5. WhatsApp

El sistema **no envía mensajes de WhatsApp por su cuenta**. La integración con la API de Meta (envíos,
webhook y bot) se retiró el 2026-11-29 porque exige Cámara de Comercio. Quedan los botones que abren
WhatsApp en el dispositivo del equipo o del cliente (`wa.me`), que no requieren ninguna cuenta.

## 6. Pruebas

```bash
php tests/cancelaciones.php
```

Cubre el teléfono para los enlaces de WhatsApp, la política, la regla del abono, la devolución, las
notificaciones, las novedades y la cancelación del cliente por HTTP. Crea y borra sus propios datos.
