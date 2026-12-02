# Productos «solo correo»

Cómo vender un plan de correo con dominio propio (Correo Individual, Correo Equipo, Correo Empresa)
sin que el cliente vea nada de hosting web. Última actualización: 2026-12-02.

## Qué hace la marca «Solo correo»

Un producto de hosting marcado como **solo correo** sigue siendo, para Enhance, un hosting normal:
al activar el pedido se crea la organización del cliente, la suscripción al plan y **un sitio web con
el dominio del cliente**, del que cuelgan los buzones. Eso no cambia. Lo que cambia es lo que ve el
cliente y cómo se crean los buzones:

| | Hosting normal | Solo correo |
|---|---|---|
| Página de la cuenta (`/hosting/<id>`) | Pestañas Uso, Dominios, Correo y Respaldos; botón «Panel de control»; «Visitar sitio» | Solo la pestaña **Correo** (buzones, contraseñas, reenvíos, respuesta automática, webmail) y el dominio. Sin panel de Enhance. |
| Tarjeta del servicio (`/order/service/manage/<id>`) | Dominio con enlace, plan, IP y host del servidor, usuario, contraseña, disco, transferencia | Dominio, plan y cantidad de cuentas de correo del plan. Sin pestaña Contraseña ni «Iniciar sesión en el panel». |
| API del cliente | `servicehosting/usage`, `server`, `domains`, `backups`, `get_login_url`, `change_password` | Todas responden «esta cuenta no ofrece esta función»; solo funcionan `servicehosting/emails*`. |
| Tamaño de cada buzón | El que elija el cliente (vacío = sin límite) | El **Espacio por casilla** del producto por defecto; el cliente puede poner menos, nunca más. |
| Cantidad de buzones | El límite del plan de Enhance | Igual: el límite del plan de Enhance (`max_pop` / recurso `mailboxes` de la suscripción). |

En el admin, la página del pedido muestra la etiqueta **Email only**, la cantidad de cuentas de correo
del plan y el **Mailbox size** (o un aviso si no se definió).

## Configurar un producto solo correo, paso a paso

Antes: el plan existe en Enhance y está importado como plan de hosting en ClientFence
(ver [planes-y-productos.md](planes-y-productos.md), secciones 1 y 2).

1. Admin → **Productos** → el producto (o **Nuevo producto**, tipo **Hosting**).
2. Pestaña **Configuración** (Hosting Settings):
   - **Server**: `SCL`. **Hosting Plan**: el plan de correo que corresponde. **Reseller Hosting**: No.
   - **Clients can restore backups**: Sí si quieres que el cliente pueda restaurar sus propias copias
     (la pestaña Respaldos igual no se muestra en un producto solo correo; déjalo en No).
   - **Email only**: **Yes**.
   - **Mailbox size (GB)**: el espacio de cada casilla: `10` para Correo Individual y Correo Equipo,
     `25` para Correo Empresa. Número entero de GB, de 1 a 1000.
   - Las opciones de dominio como en cualquier hosting: «Allow Using Own Domain» Sí; registro y
     transferencia según lo que ofrezcas.
3. **Update**.

Se guarda en la configuración del producto como `mail_only = 1` y `mailbox_quota_gb = 10`. El cambio
rige **de inmediato para todos los pedidos del producto**, también los ya activos: se lee la
configuración actual del producto, no la copia que guarda el pedido.

Valores para los tres planes:

| Producto | Email only | Mailbox size (GB) | Plan de Enhance (buzones) |
|---|---|---|---|
| Correo Individual | Yes | 10 | Correo Individual (1) |
| Correo Equipo | Yes | 10 | Correo Equipo (15) |
| Correo Empresa | Yes | 25 | Correo Empresa (40) |

## Qué pasa si falta el espacio por casilla

Con **Email only = Yes** y el tamaño vacío, la cuenta igual se muestra solo con la pestaña Correo,
pero el cliente elige el tamaño de cada buzón (o lo deja sin límite), como en un hosting normal. El
admin lo avisa en la página del pedido («Not set: the client chooses»). Conviene siempre definirlo:
el disco total de la suscripción en Enhance es buzones × cuota y sin cuota un solo buzón puede
ocuparlo todo.

## Cómo está hecho (para quien toque el código)

Todo lo nuevo está en una clase, `src/modules/Servicehosting/Panel/MailOnly.php`, y tres llamadas de
una línea en el núcleo, marcadas con `// Datandes:` y registradas en `tools/core-patch-markers.json`:

- `Panels::orderFeatures()` pide a `MailOnly::features()` que deje solo `email` cuando el producto del
  pedido es solo correo. Como **todo** el área de clientes (pestañas de la cuenta, botón del panel,
  tarjeta del servicio, API del cliente) ya decide por esa lista de funciones (así «narrowea» el
  módulo Pro de cPFence con el evento `onServicehostingOrderFeatures`), no hace falta tocar cada
  plantilla ni cada llamada: `Panels::forClientOrder()` rechaza las funciones que no están.
- `Api\Client::mailboxQuota()` pide a `MailOnly::quota()` el tamaño: el del producto si no se pidió
  ninguno, error si se pidió más. Se aplica antes del evento `onBeforeServicehostingMailboxWrite`
  (una extensión podría seguir ajustando). `Api\Client::emails()` entrega `mailbox_quota_mb` para que
  el formulario de la pestaña Correo parta con ese valor y lo use como máximo.
- `Service::toApiArray()` agrega `mail_only` y `mailbox_quota_mb` solo para el staff, para la página
  del pedido.

Plantillas: campos nuevos en `templates/admin/mod_servicehosting_config.html.twig`, etiqueta y datos
en `templates/admin/mod_servicehosting_manage.html.twig`, cuota del plan en el formulario de
`templates/client/mod_servicehosting_account_email.html.twig`, y la tarjeta del servicio en
`src/themes/palisade/html/mod_servicehosting_manage.html.twig` (el tema Datandes la hereda; la
página de la cuenta y el encabezado del servicio ya respetaban la lista de funciones).

Tests: `src/modules/Servicehosting/tests/Unit/MailOnlyTest.php` y
`tests/Unit/Themes/PalisadeMailOnlyTest.php`.

Si algún día se quiere mostrar al cliente la pestaña «DNS de correo» (registros MX y SPF que debe
poner en su dominio), basta agregar `'dns'` a `MailOnly::FEATURES`: la pestaña ya existe y en modo
solo correo muestra únicamente las comprobaciones de correo.

## Pendiente de verificar con Enhance real

- Que al crear el buzón con `quota` en bytes (10 GB = 10 000 000 000, en MB decimales de Enhance) el
  panel lo muestre como 10 GB y no como 9,31 GiB.
- Que el disco del plan en Enhance (buzones × cuota) alcance; si no, Enhance rechaza el buzón y el
  cliente ve el mensaje del panel.
