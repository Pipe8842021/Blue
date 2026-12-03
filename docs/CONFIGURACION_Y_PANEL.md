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
| Página de inicio | Textos de la portada y del pie (la franja de datos sale sola del catálogo y las reglas) | Portada |
| Datos legales | Razón social, NIT y permisos y licencias | Página «Información legal» (vacíos = «pendiente de publicar») |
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

## 6. Información legal

`legal.php` reúne privacidad, tratamiento de datos (Ley 1581 de 2012), términos, cancelaciones y devoluciones,
cookies, permisos y aviso legal; se enlaza desde la columna «Legal» del pie de la portada. Los datos del negocio
y las horas de cancelación salen de Configuración; los textos están en `includes/_legal_textos.php`.

- Si cambia qué datos se piden, qué se guarda en el navegador o con quién se comparten, actualiza los textos y
  la constante `LEGAL_ACTUALIZADO` de `legal.php`.
- «Permisos y licencias» se escribe en Configuración → Datos del negocio → Datos legales (un permiso por renglón); vacío muestra «Próximamente».
- Es un borrador: el negocio debe revisarlo con su asesor legal antes de publicar el sitio.
