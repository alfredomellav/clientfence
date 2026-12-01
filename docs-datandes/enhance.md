# Conectar ClientFence (clientes.datandes.cl) al panel Enhance de Datandes

Guía corta para enlazar esta instalación con el Enhance que Datandes usa a través de Infofractal.
Lo que se afirma aquí sale del código de esta rama (`src/library/Server/Manager/Enhance.php`,
`src/modules/Servicehosting/Panel/…` y sus tests). Donde el código no lo dice, se indica.
**No guardes credenciales en este repositorio ni en este documento.**

## 1. Qué pide el administrador de servidor «Enhance (ClientFence)»

Se crea en **Ajustes → Planes y servidores de hosting → Servidores → Nuevo servidor**, con el
administrador (manager) **Enhance (ClientFence)**. Campos que usa el código (`Server_Manager_Enhance`):

| Campo del formulario | Qué va | Notas |
|---|---|---|
| Nombre, IP | Un nombre y la IP del panel | Campos genéricos de ClientFence; la IP es solo un dato del registro. |
| Hostname (nombre de host) | El host del panel, p. ej. `panel.<proveedor>.cl`, **sin** `https://` | El código arma `https://<host>` y llama a `/api/...`. Puerto 443 salvo que se indique otro. |
| Organization ID (campo *username*) | El **UUID de la organización** a la que pertenece el token | Se valida que sea un UUID (`xxxxxxxx-xxxx-…`). En Enhance aparece en la dirección del panel cuando entras a la organización (`…/orgs/<uuid>/…`). Para Datandes es la organización *reseller/cliente directo* de Datandes en el Enhance de Infofractal: la que es dueña de los planes y de los clientes. |
| API token (campo *accesshash*) | Un **token de acceso** de Enhance | Se envía como `Authorization: Bearer <token>`. El formulario pide «permitir la IP de este servidor en el token». |
| Verificar TLS | Dejar activado | Solo desactivar con certificados autofirmados. |

Al guardar, **Probar conexión** llama a `GET /api/orgs/<uuid>` y exige que la respuesta tenga ese mismo
`id` y no esté `deleted`. Si Enhance devuelve 401/403 sin motivo, el mensaje es «el servidor rechazó el
token; revisa organización, token y sus IP permitidas».

### Dónde se crean en Enhance

- **Token de acceso:** en Enhance los tokens se crean desde el panel, en el menú del usuario /
  ajustes de la organización (sección de *Access tokens*), asociados a un usuario con rol suficiente
  (Owner o Super Admin de la organización) y con lista de IP permitidas. **No pude leer la página de
  enhance.com/docs que lo describe** (el agente solo recuperó la navegación y la página de usuarios y
  roles, que confirma los roles Owner / Super Admin pero no habla de tokens), así que la ruta exacta en
  el menú debe confirmarse en el panel o con Infofractal. Lo que sí es seguro por el código: el token
  debe poder leer y modificar la organización indicada y sus clientes (ver permisos más abajo) y la IP
  pública del servidor donde corre ClientFence debe estar permitida en él.
- **UUID de la organización:** es la organización a la que pertenece el token; está en la URL del panel
  al abrirla.
- **Rol del token:** el código rechaza crear una cuenta si el correo del cliente es un *login de staff*
  del panel, y nunca toca organizaciones de otros revendedores: todas las llamadas van a
  `/orgs/<org-de-Datandes>/…` o a las organizaciones-cliente que esta crea.

### Qué hace ClientFence en Enhance (para saber qué permisos necesita el token)

Según `Panel.php`: crea organizaciones-cliente (`POST /orgs/{org}/customers`), les crea el
dueño/login, crea suscripciones a un plan (`POST /orgs/{org}/customers/{cliente}/subscriptions`),
crea el sitio web (`POST /orgs/{cliente}/websites`), suspende/reactiva, cambia plan y dominio,
cambia la contraseña del login, pide a Enhance que envíe el correo de «define tu contraseña»
(`PUT /login/password-recovery`), genera enlaces de inicio de sesión, lee uso, estadísticas, buzones,
DNS y respaldos, y lanza restauraciones. Si el token no puede hacer algo, el error de Enhance se
muestra tal cual al cliente o al staff.

## 2. Activar el panel y los planes

1. **Ajustes → Planes y servidores de hosting → pestaña Servidores → «Hosting panels» (Paneles de
   hosting):** activa el interruptor **Use Enhance**. Sin esto, el administrador de servidor se niega a
   actuar («Enhance (ClientFence) is switched off») y no aparecen las pestañas de hosting en el área de
   clientes. La opción «Webmail on the global webmail domain» cambia qué abre el botón Webmail;
   déjala apagada salvo que Infofractal tenga dominio global de webmail y lo prefieras.
2. **Importar los planes de Enhance:** en la misma página, bloque **Planes del panel**: lista los
   planes de Enhance (`GET /orgs/{org}/plans`) y crea un *hosting plan* de ClientFence por cada uno con
   el mismo nombre y límites (disco y transferencia en MB, dominios adicionales, subdominios, alias,
   FTP, bases de datos, buzones). Cada hosting plan queda enlazado por el **valor personalizado
   `plan_id`** (el ID numérico del plan en Enhance) y `server_id`. Vuelve a importar con «actualizar»
   si cambian los límites en Enhance.
3. Si prefieres crear el hosting plan a mano: pon en sus valores personalizados `plan_id` = ID del plan
   en Enhance. Sin `plan_id`, el código busca un plan de Enhance **con el mismo nombre**; si no hay,
   falla con «No Enhance plan matches the hosting plan».
4. Valor personalizado opcional del hosting plan **`send_setup_email` = 1**: al crear la cuenta, Enhance
   envía al cliente el correo para definir su contraseña del panel.

## 3. Definir un producto de hosting ligado a un plan de Enhance

**Productos → Nuevo producto**, tipo **Hosting**. En su pestaña de configuración (*Hosting Settings*):

- **Server:** el servidor Enhance creado en el paso 1.
- **Hosting Plan:** el hosting plan importado (el que tiene el `plan_id` de Enhance).
- **Reseller Hosting:** No.
- **Clients can restore backups:** Sí si quieres que el dueño de la cuenta pueda restaurar respaldos
  desde el área de clientes (solo Enhance; los usuarios autorizados solo ven la lista).

Precio en CLP con IVA incluido según la configuración de impuestos del sistema. Para correo
corporativo y sitios administrados, un producto por plan de Enhance; el dominio lo ingresa el cliente
en el formulario del pedido (o lo fija el staff) y es el *website* que se crea en Enhance.

Al activar el pedido, ClientFence (en este orden): busca una organización-cliente cuyo dueño sea el
correo del cliente (si existe y el correo **no está confirmado** en ClientFence, se niega a reutilizarla
por seguridad: hay que marcar el correo como confirmado o cambiarlo); si no existe, la crea con el
nombre de la empresa o del cliente; crea el login dueño; crea la suscripción al `plan_id` y el sitio con
el dominio del pedido; guarda en la cuenta de hosting el **ID de organización** y el **ID de
suscripción** de Enhance (campos «Enhance Link» en el pedido, editables por el staff cuando hay que
enlazar a mano un sitio que ya existía). Si una etapa falla, deshace lo creado para poder reintentar.
Si el dominio ya existe en Enhance bajo otra suscripción, falla y pide moverlo o borrarlo primero.

En el área de clientes, cada cuenta tiene pestañas **Uso, Servidor, Correo, DNS y Respaldos**
(`features` del panel) y el botón de inicio de sesión al panel (enlace de un solo uso que pide Enhance).

## 4. El chequeo diario

`Panel\StatusCheck::runIfDue()` corre desde el cron (cada 5 minutos se evalúa; se ejecuta una vez al
día, guarda `hosting_status_check` en `mod_clientfence_state`). Solo si el panel Enhance está
activado. Para cada pedido de hosting **activo o suspendido** en un servidor Enhance:

- lee la suscripción guardada (`GET /orgs/{org}/subscriptions/{id}`) y comprueba que exista y que
  pertenezca a esa organización y al vendedor (la organización de Datandes);
- compara el estado: si la suscripción **ya no existe**, si está **suspendida en Enhance pero activa en
  facturación**, o **activa en Enhance pero suspendida en facturación**, o si la cuenta **no tiene
  enlace** (sin ID de organización/suscripción), registra una **acción fallida** del pedido
  (`status_check`).

Una acción fallida: envía un correo al staff (`mod_staff_order_action_failed`), aparece en el panel de
inicio del admin, en **Pedidos → Acciones fallidas** y en la página del pedido, y se cierra sola cuando
el siguiente chequeo pasa. No corrige nada por sí mismo: es un aviso para arreglar en Enhance o en
ClientFence (Reintentar o Descartar). También se puede lanzar para un pedido desde su página.

## 5. Respaldos

- **Qué se muestra:** la pestaña **Respaldos** de la cuenta lista, por cada sitio de la suscripción, los
  **10 respaldos más recientes** (`GET /orgs/{org}/websites/{sitio}/backups`), con fecha, tamaño (suma
  de archivos + bases de datos + correo) y qué partes resultaron bien (Archivos, Bases de datos,
  Correo). Los respaldos los hace Enhance con su propia programación; ClientFence no los crea.
- **Quién restaura:** solo el **dueño de la cuenta** (no usuarios autorizados), solo en un pedido
  **activo**, solo si el producto tiene **«Clients can restore backups» = Sí**, con confirmación, y solo
  respaldos cuyo respaldo de archivos fue exitoso. La restauración envía `PUT …/backups/{id}` con
  `restoreFiles: true` y, si el cliente lo marca, `restoreAllEmails: true`; reemplaza archivos y bases
  de datos del sitio con ese respaldo (se pierde lo cambiado después). Queda registrada en la
  actividad del cliente y en el log.
- El uso de la cuenta (pestaña Uso) muestra además la fecha del último respaldo de archivos exitoso.

## 6. Lista de verificación para la puesta en marcha

1. En Enhance: token de acceso con la IP del servidor de clientes.datandes.cl permitida; anotar el UUID
   de la organización de Datandes. Guardarlos solo en el formulario del servidor de ClientFence.
2. Crear el servidor «Enhance (ClientFence)», probar conexión.
3. Activar **Use Enhance** en Hosting panels.
4. Importar planes; revisar `plan_id` en cada hosting plan; opcional `send_setup_email`.
5. Crear los productos de hosting (CLP, IVA incluido) apuntando al servidor y al hosting plan.
6. Hacer un pedido de prueba con un correo confirmado; verificar en Enhance la organización, la
   suscripción y el sitio; probar el botón de inicio de sesión y las pestañas Uso y Respaldos.
7. Esperar al cron del día siguiente (o revisar **Pedidos → Acciones fallidas**) para ver el chequeo.

## Lo que no está en el código ni pude verificar

- La ruta exacta en el menú de Enhance para crear el token y configurar sus IP (la documentación en
  enhance.com/docs no se pudo leer por completo desde aquí).
- Si Infofractal entrega a Datandes un token de su propia organización-reseller o uno de la
  organización raíz: el código funciona con cualquiera, siempre que el UUID indicado sea el de la
  organización dueña de los planes y clientes de Datandes.
- Pruebas contra un Enhance real: los tests (`src/modules/Servicehosting/tests/Unit/EnhancePanelTest.php`
  y `EnhanceBackupsTest.php`) usan un panel simulado (MockHttpClient) y pasan; nada de esta guía se
  probó contra el Enhance de Infofractal.
