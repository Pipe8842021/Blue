# Inventario de insumos y margen de los servicios

Responsable: **Felipe**. Código en `includes/h-inventario.php`, `includes/h-consumo-insumos.php`,
`includes/h-rentabilidad.php` y `admin/inventory.php`.

**Insumo** es lo que se *gasta* al hacer un servicio (gel, crema, guantes). No es lo mismo que los
**productos** de la tienda, que se le *venden* al cliente.

---

## 1. Activarlo

```bash
mysql -u root blue_db < database/migrations/03_agenda.sql
```

Se puede repetir sin problema. Esa misma migración borra las tablas del antiguo bot de WhatsApp.

## 2. Puesta en marcha (una sola vez)

1. **Inventario → Insumos → Nuevo insumo.** Nombre, cómo se mide (unidades, ml o g) y con cuánto quiere
   que se le avise.
2. **Comprar.** Cuántos envases, cuánto trae cada uno y cuánto se pagó. Para cargar lo que **ya
   tenía**, desmarque «Registrar como egreso en Finanzas», así no se anota un gasto dos veces.
3. **Inventario → Insumos por servicio.** Cuánto se lleva una sesión de cada servicio. Ahí mismo se ve
   el margen estimado.

## 3. El día a día

| Qué pasa | Qué hace el sistema |
|---|---|
| Se completa una cita | Descuenta los insumos de cada servicio y guarda su costo de ese momento |
| Se gastó distinto a lo habitual | En la cita, bloque **Insumos utilizados**: se corrige la cantidad o se agrega otro insumo (0 = quitar) |
| La cita deja de estar completada (se reabre desde «Editar cita») | Devuelve los insumos |
| Se cambian los servicios de una cita completada | Devuelve los del que se quitó y descuenta los del nuevo; las correcciones de los demás se conservan |
| Un insumo llega a su mínimo | Aviso en pantalla, en la campana de los administradores y contador en el menú |
| No alcanza el inventario | La cita se completa igual y las existencias quedan en negativo para revisarlas |
| Se derramó, venció o no cuadra el conteo | **Ajustar por conteo**: se escribe lo que hay y el motivo |

La profesional puede corregir los insumos de **sus** citas y ve cantidades, no costos.

## 4. Costos y margen

- **Costo por unidad:** promedio ponderado. Si había 1.000 ml a $40 y entran 1.000 ml a $60, queda en $50.
- Un cambio de precio **no modifica** lo ya gastado: cada cita guarda el costo del momento.
- **Margen = precio del servicio al completar la cita − costo de los insumos gastados.** No resta
  comisiones, arriendo ni otros gastos.
- El detalle por periodo está en **Inventario → Rentabilidad**; el resumen, en **Finanzas**.

### Margen y balance no son lo mismo

- **Balance (Finanzas):** dinero que entró y salió. La compra de insumos es un egreso el día que se paga.
- **Margen:** lo que dejó cada servicio realizado, restando solo lo que gastó. Gastar un insumo **no** crea
  otro egreso, así no se cuenta dos veces.

## 5. Cosas a tener en cuenta

- Las citas completadas **antes** de activar el inventario no descuentan nada ni entran en la rentabilidad.
- Una cita de «Otro servicio» no tiene receta: lo gastado se anota en la cita.
- **Eliminar** una cita completada conserva su consumo (igual que su ingreso en Finanzas). Para devolver
  los insumos, primero reabra la cita y después elimínela.
- Una compra mal registrada se corrige así: **Ajustar por conteo** (cantidad), **Editar** (costo por unidad)
  y borrar o editar su egreso en Finanzas.
- Un insumo **desactivado** no se descuenta ni suma al costo de los servicios.

## 6. Pruebas

```bash
php tests/inventario.php
```

Cubre compras y costo promedio, ajustes, recetas, descuento al completar citas, correcciones, devoluciones,
rentabilidad y permisos por HTTP. Crea y borra sus propios datos.
