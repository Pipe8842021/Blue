# Configuración editable y diseño del panel

Responsable: **Felipe** (cambio acordado con el equipo).

## 1. Poner la base al día

```bash
mysql -u root blue_db < database/migrations/03_agenda.sql   # crea la tabla `settings`
```

Sin la migración el sitio sigue funcionando con los datos de `config/negocio.php`, pero no se puede guardar.

## 2. Qué se edita en Configuración

| Sección | Qué cambia | Dónde se ve |
|---|---|---|
| Datos del negocio | Nombre, teléfono, correo, dirección, horario, redes | Sitio, reserva, tienda, correos, enlaces de WhatsApp |
| Logo | Imagen PNG, JPG o WEBP (máx. 1 MB, mínimo 64 px) | Sitio, reserva, tienda, vista de cita y pedido, inicio de sesión, menú del panel, comprobante e informes |
| Página de inicio | Textos de la portada, pie y cifras (vacía = no se muestra) | Portada |
| Reservas y tienda | Horas para cancelar, minutos de «Otro servicio», horas para anular pedidos | Agenda y tienda |

Lo guardado en el panel **manda sobre** `config/negocio.php`, que queda como valores de fábrica.

- Para sumar un dato editable: agrégalo en `camposAjustes()` (`includes/h-ajustes.php`) y su valor de fábrica
  en `config/negocio.php`; léelo con `datoNegocio('clave')`.
- El logo se guarda en `assets/img/marca/` (no se versiona; la carpeta no ejecuta código). No se admite SVG.
- El nombre configurado se usa en el sitio, los correos, los mensajes de WhatsApp y los títulos. El remitente
  de los correos también, salvo que `config/mail.php` o `mail.local.php` fijen `remitente_nombre`.

## 3. Piezas de diseño reutilizables

- `assets/css/m-panel.css`: capa común a ambos paneles (se carga al final). Colores de gráficas
  `--viz-1` (turquesa) y `--viz-2` (dorado), validados para daltonismo; los colores de estado solo para estados.
- `includes/h-graficas.php`: `tiraIndicadores()`, `barrasHorizontales()`, `barrasEstados()`,
  `barrasIngresoDividido()`, `tablaDeGrafica()`, `listaCitasCompacta()`, `paginacionCorta()`.
- `assets/js/graficas.js`: `BlueGraficas.agenda()` y `BlueGraficas.finanzas()` sobre Chart.js.
- `includes/h-fechas.php`: fechas en español (no usar `date('M')`, que sale en inglés).

## 4. Informes

**Finanzas** e **Inventario → Rentabilidad** tienen «Imprimir informe» (el navegador permite guardarlo como PDF).

## 5. Pruebas

```bash
php tests/ajustes.php   # datos del negocio, logo y permisos
php tests/panel.php     # periodos comparados, citas sin cerrar y nombre configurable
```
