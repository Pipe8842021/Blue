-- ============================================================
-- Migración 03 — Agenda y Tablero  ·  Responsable: Felipe
-- Módulos: Citas · Dashboard · Panel Staff
-- ------------------------------------------------------------
-- Cómo correrla en tu MySQL local (XAMPP):
--   mysql -u root blue_db < database/migrations/03_agenda.sql
-- o pégala en phpMyAdmin (base de datos: blue_db).
--
-- Reglas:
--   - Aquí van TODOS tus cambios de estructura (ALTER/CREATE/INSERT).
--   - Usa "IF NOT EXISTS" cuando puedas para poder re-ejecutarla sin error.
--   - NO edites database/blue.sql directo; al final consolidamos todo.
-- ============================================================

USE blue_db;

-- Ejemplo (descomenta y ajusta cuando lo necesites):
-- ALTER TABLE appointments ADD COLUMN IF NOT EXISTS reminded_at DATETIME NULL;

-- ============================================================
-- Agendas por profesional (tarea 5)
-- ------------------------------------------------------------
-- Cada profesional (rol staff, activo) tiene su horario semanal en
-- `staff_schedules` (ya existía en blue.sql) y puede limitar qué
-- servicios realiza en `staff_services`:
--   · sin filas para esa profesional → hace TODOS los servicios
--   · con filas → solo los servicios listados
--
-- Mientras ninguna profesional staff tenga horario, la reserva en
-- línea funciona en "modo general" (un solo cupo, Lun–Sáb 8:00–19:00).
-- Los administradores no aparecen en la reserva en línea.
-- ============================================================
CREATE TABLE IF NOT EXISTS staff_schedules (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    staff_id    INT UNSIGNED     NOT NULL,
    day_of_week TINYINT UNSIGNED NOT NULL COMMENT '0=Dom, 1=Lun, ..., 6=Sab',
    time_start  TIME             NOT NULL,
    time_end    TIME             NOT NULL,
    active      TINYINT(1)       NOT NULL DEFAULT 1,
    FOREIGN KEY (staff_id) REFERENCES users(id) ON DELETE CASCADE
);

ALTER TABLE staff_schedules ADD INDEX IF NOT EXISTS idx_staff_schedules_dia (staff_id, day_of_week);

CREATE TABLE IF NOT EXISTS staff_services (
    staff_id   INT UNSIGNED NOT NULL,
    service_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (staff_id, service_id),
    KEY idx_staff_services_service (service_id),
    CONSTRAINT fk_staff_services_staff
        FOREIGN KEY (staff_id)   REFERENCES users(id)    ON DELETE CASCADE,
    CONSTRAINT fk_staff_services_service
        FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- La disponibilidad consulta las citas de un día por profesional.
ALTER TABLE appointments ADD INDEX IF NOT EXISTS idx_appointments_fecha_staff (date, staff_id);

-- ============================================================
-- Cancelaciones y notificaciones internas (tarea 6)
-- ------------------------------------------------------------
-- Quién canceló la cita, cuándo y por qué. El cliente puede cancelar
-- desde su enlace con la anticipación mínima de config/negocio.php.
--   cancelled_by: cliente · equipo · sistema (pago vencido o rechazado)
-- ============================================================
ALTER TABLE appointments ADD COLUMN IF NOT EXISTS cancelled_at DATETIME NULL AFTER notes;
ALTER TABLE appointments ADD COLUMN IF NOT EXISTS cancelled_by ENUM('cliente','equipo','sistema') NULL AFTER cancelled_at;
ALTER TABLE appointments ADD COLUMN IF NOT EXISTS cancel_reason VARCHAR(255) NULL AFTER cancelled_by;

-- Una fila por aviso y por persona del equipo (campana del panel).
-- `read_at` en NULL = sin leer. Si se borra la cita, se borran sus avisos.
CREATE TABLE IF NOT EXISTS notifications (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id        INT UNSIGNED NOT NULL,
    type           VARCHAR(40)  NOT NULL COMMENT 'reserva_nueva · pago_aprobado · cita_cancelada · novedad',
    title          VARCHAR(150) NOT NULL,
    body           VARCHAR(500) NULL,
    url            VARCHAR(255) NULL,
    appointment_id INT UNSIGNED NULL,
    read_at        DATETIME     NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_notifications_usuario (user_id, read_at, created_at),
    CONSTRAINT fk_notifications_user
        FOREIGN KEY (user_id)        REFERENCES users(id)        ON DELETE CASCADE,
    CONSTRAINT fk_notifications_appointment
        FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- WhatsApp por la API de Meta: RETIRADO (2026-11-29)
-- ------------------------------------------------------------
-- El centro no tiene Cámara de Comercio, que Meta exige para
-- verificar la cuenta. Estas tablas solo las usaba el bot.
-- ============================================================
DROP TABLE IF EXISTS wa_messages;
DROP TABLE IF EXISTS wa_conversations;

-- ============================================================
-- «Otro servicio» en la reserva en línea (mejora 1 de la revisión 2)
-- ------------------------------------------------------------
-- El centro ofrece servicios pequeños que no están en el catálogo. El
-- cliente los describe con sus palabras y el texto queda en la cita:
--   · NULL  → la cita es de servicios del catálogo (lo normal)
--   · texto → la cita es solo «Otro servicio» (no lleva filas en
--             appointment_services, no tiene precio y no pasa por Wompi:
--             el equipo cotiza y confirma)
-- La duración que ocupa en la agenda sale de config/negocio.php.
-- ============================================================
ALTER TABLE appointments ADD COLUMN IF NOT EXISTS other_service VARCHAR(300) NULL
    COMMENT 'Servicio fuera del catálogo descrito por el cliente' AFTER notes;

-- ============================================================
-- Color de cada profesional (mejora 2 de la revisión 2)
-- ------------------------------------------------------------
-- Cada persona del equipo tiene un color con el que se reconoce en los
-- calendarios, la lista de citas, la asignación y la reserva en línea.
-- Formato #rrggbb. Si queda en NULL, includes/h-colores.php le asigna uno
-- de la paleta (sin repetir mientras haya libres) la primera vez que se pide.
-- ============================================================
ALTER TABLE users ADD COLUMN IF NOT EXISTS color CHAR(7) NULL
    COMMENT 'Color de identificación en agendas y calendarios (#rrggbb)' AFTER photo;

-- ============================================================
-- Tienda de productos (mejora 3 de la revisión 2)
-- ------------------------------------------------------------
-- El centro vende productos además de servicios. El cliente arma su pedido
-- en tienda.php y lo paga con Wompi (mismo flujo que el abono de una cita);
-- el equipo lo prepara y, al marcarlo «Listo», el cliente recibe el aviso.
--
-- Estados del pedido (orders.status):
--   pending_payment → creado, falta el pago (o lo cobra el equipo a mano)
--   paid            → pagado, por preparar
--   preparing       → el equipo lo está alistando
--   ready           → listo para recoger  ← aquí se avisa al cliente
--   delivered       → entregado
--   cancelled       → cancelado (se devuelve el stock)
--
-- `delivery_type`: por ahora solo 'pickup' (recoger en el centro). El envío
-- a domicilio queda previsto en la BD y apagado hasta que el cliente lo defina.
-- ============================================================
CREATE TABLE IF NOT EXISTS products (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(150)  NOT NULL,
    description TEXT          NULL,
    price       DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    image       VARCHAR(255)  NULL COMMENT 'Archivo en assets/img/productos/',
    stock       INT           NULL COMMENT 'NULL = sin control de inventario; si no, unidades disponibles',
    active      TINYINT(1)    NOT NULL DEFAULT 1,
    featured    TINYINT(1)    NOT NULL DEFAULT 0 COMMENT '1 = se muestra en la página de inicio',
    created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_products_activo (active, featured)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS orders (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_id          INT UNSIGNED NOT NULL,
    status             ENUM('pending_payment','paid','preparing','ready','delivered','cancelled')
                       NOT NULL DEFAULT 'pending_payment',
    delivery_type      ENUM('pickup','delivery') NOT NULL DEFAULT 'pickup',
    total              DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    notes              VARCHAR(500)  NULL,
    token              CHAR(32)      NOT NULL COMMENT 'Clave del enlace privado con el que el cliente sigue su pedido',
    email_reminder     TINYINT(1)    NOT NULL DEFAULT 0 COMMENT '1 = el cliente pidió avisos por correo',
    whatsapp_reminder  TINYINT(1)    NOT NULL DEFAULT 0 COMMENT '1 = el cliente pidió avisos por WhatsApp',
    paid_at            DATETIME NULL,
    preparing_at       DATETIME NULL,
    ready_at           DATETIME NULL,
    ready_notified_at  DATETIME NULL COMMENT 'Cuándo se le avisó al cliente que está listo',
    delivered_at       DATETIME NULL,
    cancelled_at       DATETIME NULL,
    cancel_reason      VARCHAR(255) NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_orders_token (token),
    KEY idx_orders_estado (status, created_at),
    CONSTRAINT fk_orders_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cada línea guarda nombre y precio del momento de la compra: si el producto
-- cambia de precio o se borra, el pedido conserva lo que el cliente pagó.
CREATE TABLE IF NOT EXISTS order_items (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id    INT UNSIGNED  NOT NULL,
    product_id  INT UNSIGNED  NULL,
    name        VARCHAR(150)  NOT NULL,
    unit_price  DECIMAL(10,2) NOT NULL,
    quantity    SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    KEY idx_order_items_pedido (order_id),
    CONSTRAINT fk_order_items_order   FOREIGN KEY (order_id)   REFERENCES orders(id)   ON DELETE CASCADE,
    CONSTRAINT fk_order_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Intentos de pago de un pedido (misma forma que `payments`, que es de las citas).
-- kind = 'online' (Wompi) o 'manual' (el equipo lo cobró por otro medio).
CREATE TABLE IF NOT EXISTS order_payments (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id        INT UNSIGNED  NOT NULL,
    kind            ENUM('online','manual') NOT NULL DEFAULT 'online',
    environment     ENUM('test','prod') NOT NULL DEFAULT 'test',
    reference       VARCHAR(64)   NOT NULL COMMENT 'Referencia única enviada a la pasarela (PED-…)',
    amount          DECIMAL(10,2) NOT NULL,
    currency        CHAR(3)       NOT NULL DEFAULT 'COP',
    status          ENUM('pending','approved','declined','voided','error','expired') NOT NULL DEFAULT 'pending',
    transaction_id  VARCHAR(64)   NULL,
    payment_method  VARCHAR(40)   NULL,
    received_by     INT UNSIGNED  NULL COMMENT 'Quien del equipo cobró (pagos manuales)',
    expires_at      DATETIME      NULL COMMENT 'Hasta cuándo se le guarda el stock al cliente',
    paid_at         DATETIME      NULL,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_order_payments_reference   (reference),
    UNIQUE KEY uq_order_payments_transaction (transaction_id),
    KEY idx_order_payments_pedido (order_id),
    KEY idx_order_payments_vence  (status, expires_at),
    CONSTRAINT fk_order_payments_order FOREIGN KEY (order_id)    REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_order_payments_user  FOREIGN KEY (received_by) REFERENCES users(id)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Los avisos de la campana pueden apuntar a un pedido (y no solo a una cita).
ALTER TABLE notifications ADD COLUMN IF NOT EXISTS order_id INT UNSIGNED NULL AFTER appointment_id;

-- ============================================================
-- Inventario de insumos y rentabilidad por servicio
-- ------------------------------------------------------------
-- Insumos = lo que se GASTA al hacer un servicio. Es distinto de
-- `products`, que es lo que la tienda le VENDE al cliente.
--
--   supplies                existencias y costo promedio por unidad
--   service_supplies        cuánto de cada insumo se lleva un servicio
--   supply_movements        historial: compras, consumos, devoluciones y ajustes
--   service_records         un servicio realizado (precio del momento)
--   service_record_supplies lo que se gastó en ese servicio (costo del momento)
--
-- Al completar una cita se llena service_records a partir de la receta y se
-- descuentan las existencias (includes/h-consumo-insumos.php). El margen de
-- cada servicio sale de esas dos últimas tablas.
-- ============================================================
CREATE TABLE IF NOT EXISTS supplies (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(150)  NOT NULL,
    unit       ENUM('und','ml','g') NOT NULL DEFAULT 'und',
    stock      DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'En la unidad base; negativo = se gastó más de lo registrado',
    min_stock  DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Con esto o menos se avisa que se está acabando',
    unit_cost  DECIMAL(14,4) NOT NULL DEFAULT 0.0000 COMMENT 'Costo promedio ponderado de una unidad',
    active     TINYINT(1)    NOT NULL DEFAULT 1,
    created_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_supplies_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS service_supplies (
    service_id INT UNSIGNED  NOT NULL,
    supply_id  INT UNSIGNED  NOT NULL,
    quantity   DECIMAL(10,2) NOT NULL COMMENT 'Cuánto se gasta en una sesión del servicio',
    PRIMARY KEY (service_id, supply_id),
    KEY idx_service_supplies_insumo (supply_id),
    CONSTRAINT fk_service_supplies_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE CASCADE,
    CONSTRAINT fk_service_supplies_supply  FOREIGN KEY (supply_id)  REFERENCES supplies(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS supply_movements (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    supply_id      INT UNSIGNED  NOT NULL,
    type           ENUM('purchase','consumption','return','adjustment') NOT NULL,
    quantity       DECIMAL(12,2) NOT NULL COMMENT 'Con signo: positivo entra, negativo sale',
    unit_cost      DECIMAL(14,4) NOT NULL DEFAULT 0.0000,
    total_cost     DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Con el mismo signo que quantity',
    appointment_id INT UNSIGNED  NULL,
    finance_id     INT UNSIGNED  NULL COMMENT 'Egreso creado en Finanzas por la compra',
    note           VARCHAR(255)  NULL,
    created_by     INT UNSIGNED  NULL,
    moved_on       DATE          NOT NULL,
    created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_supply_movements_insumo (supply_id, moved_on),
    KEY idx_supply_movements_fecha  (moved_on, type),
    CONSTRAINT fk_supply_movements_supply  FOREIGN KEY (supply_id)      REFERENCES supplies(id)     ON DELETE CASCADE,
    CONSTRAINT fk_supply_movements_appt    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE SET NULL,
    CONSTRAINT fk_supply_movements_finance FOREIGN KEY (finance_id)     REFERENCES finances(id)     ON DELETE SET NULL,
    CONSTRAINT fk_supply_movements_user    FOREIGN KEY (created_by)     REFERENCES users(id)        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Nombre y precio se copian: el historial no cambia si luego cambia el catálogo.
-- Si se borra la cita, el registro se conserva (igual que su ingreso en Finanzas).
CREATE TABLE IF NOT EXISTS service_records (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    appointment_id INT UNSIGNED  NULL,
    service_id     INT UNSIGNED  NULL COMMENT 'NULL = «Otro servicio» o servicio ya borrado',
    service_name   VARCHAR(150)  NOT NULL,
    price          DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    performed_on   DATE          NOT NULL,
    created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_service_records_cita  (appointment_id),
    KEY idx_service_records_fecha (performed_on),
    CONSTRAINT fk_service_records_appt    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE SET NULL,
    CONSTRAINT fk_service_records_service FOREIGN KEY (service_id)     REFERENCES services(id)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Configuración editable desde el panel (2026-11-29)
-- ------------------------------------------------------------
-- Datos del negocio, textos de la portada, reglas y logo. Lo que no esté
-- aquí sale de config/negocio.php (los valores de fábrica).
-- ============================================================
CREATE TABLE IF NOT EXISTS settings (
    clave      VARCHAR(60)  NOT NULL PRIMARY KEY,
    valor      TEXT         NOT NULL,
    updated_by INT UNSIGNED NULL,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_settings_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS service_record_supplies (
    id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    record_id INT UNSIGNED  NOT NULL,
    supply_id INT UNSIGNED  NOT NULL,
    quantity  DECIMAL(10,2) NOT NULL,
    unit_cost DECIMAL(14,4) NOT NULL DEFAULT 0.0000,
    UNIQUE KEY uq_record_supply (record_id, supply_id),
    KEY idx_record_supplies_insumo (supply_id),
    CONSTRAINT fk_record_supplies_record FOREIGN KEY (record_id) REFERENCES service_records(id) ON DELETE CASCADE,
    CONSTRAINT fk_record_supplies_supply FOREIGN KEY (supply_id) REFERENCES supplies(id)        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Clientes VIP (2026-12-03)
-- ------------------------------------------------------------
-- El administrador registra el documento del cliente (solo él lo llena) y lo
-- marca como VIP; sin documento no puede ser VIP. En la reserva en línea, el
-- VIP escribe su teléfono + su número de documento: no paga abono y la cita
-- entra confirmada.
-- ============================================================
ALTER TABLE clients
    ADD COLUMN IF NOT EXISTS document VARCHAR(20) NULL AFTER phone,
    ADD COLUMN IF NOT EXISTS is_vip   TINYINT(1)  NOT NULL DEFAULT 0 AFTER notes;
ALTER TABLE clients ADD UNIQUE INDEX IF NOT EXISTS uq_clients_document (document);

-- ============================================================
-- Auditoría de seguridad (2026-12-04)
-- ------------------------------------------------------------
-- · orders.contact_email: el correo que se escribió en CADA pedido. Los avisos del
--   pedido van ahí, así un pedido anónimo no cambia la ficha de un cliente existente.
-- · ip_origen en pedidos y citas: para limitar cuántos pedidos/solicitudes sin pagar
--   puede dejar abiertos una misma IP (el límite por sesión se saltaba con otra sesión).
-- ============================================================
ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS contact_email VARCHAR(150) NULL AFTER email_reminder,
    ADD COLUMN IF NOT EXISTS ip_origen     VARCHAR(45)  NULL AFTER contact_email;
ALTER TABLE orders ADD INDEX IF NOT EXISTS idx_orders_ip_estado (ip_origen, status);
ALTER TABLE appointments
    ADD COLUMN IF NOT EXISTS ip_origen VARCHAR(45) NULL AFTER other_service;
ALTER TABLE appointments ADD INDEX IF NOT EXISTS idx_appointments_ip_estado (ip_origen, status);
