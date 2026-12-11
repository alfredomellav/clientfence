# Planes en Enhance y productos en ClientFence

Manual paso a paso para dejar a la venta los planes de correo de Datandes. Primero los planes en
Enhance (lo que técnicamente recibe el cliente), después la conexión y los productos en ClientFence
(lo que el cliente ve y paga). Última actualización: 2026-12-11 (planes y precios de datandes.cl/correo).

## 1. Planes en Enhance

Panel de Enhance → **Planes** (Plans) → **Agregar plan**. Un plan por cada producto que vendes.
Campos que ClientFence lee al importar: disco, transferencia, dominios adicionales, subdominios,
alias, cuentas FTP, bases de datos y buzones (`quota, bandwidth, max_addon, max_sub, max_park,
max_ftp, max_sql, max_pop`). Los buzones de Enhance cuelgan de un sitio web, así que todo plan de
correo necesita al menos 1 sitio.

| Plan en Enhance | Sitios | Buzones | Disco | Transferencia | Bases de datos | Para qué |
|---|---|---|---|---|---|---|
| **Correo Individual** | 1 | 1 | 10 GB | la que te dé Infofractal, o ilimitada | 0 | 1 cuenta de 10 GB |
| **Correo Equipo** | 1 | 15 | 150 GB | ídem | 0 | 15 cuentas de 10 GB |
| **Correo Empresa** | 1 | 30 | 300 GB | ídem | 0 | 30 cuentas de 10 GB |
| **Sitio web** | 1 | 0 o los que incluya | 10 GB | ídem | 1 | el sitio con mantención (cuando esté) |

Notas:
- El disco del plan es el total de la suscripción. La cuota **por buzón** no se define en el plan:
  la pone ClientFence al crear cada buzón (10 GB en los tres planes de correo). Por eso el disco total es buzones × cuota.
- En Enhance desactiva en los planes de correo lo que no corresponde: acceso SSH, cron, Node, etc.
  Deja activo el correo, el webmail y las copias de seguridad.
- Usa nombres idénticos en Enhance y en ClientFence: si un plan de ClientFence no tiene `plan_id`,
  se busca por nombre.

## 2. Conectar ClientFence con Enhance

Admin de ClientFence → **Ajustes → Planes y servidores de hosting**.

1. Pestaña **Servidores → Nuevo servidor**. Nombre `SCL` (o el que quieras), host del panel de
   Enhance **sin** `https://`, administrador **Enhance (ClientFence)**, en "usuario" el **UUID de
   la organización** (está en la URL del panel al abrir tu organización: `.../orgs/<uuid>/...`), en
   "hash de acceso" el **token de API** de Enhance. Verificar TLS activado. Guarda y pulsa
   **Probar conexión**.
   - El token se crea en Enhance en los ajustes de la organización, sección de tokens de acceso,
     con rol Owner o Super Admin y con la IP pública del servidor donde corre ClientFence en las IP
     permitidas. Si no ves esa sección, pídesela a Infofractal.
2. Pestaña **Paneles de hosting**: activa **Use Enhance**. "Webmail on the global webmail domain"
   apagado salvo que Infofractal tenga dominio global de webmail.
3. Bloque **Planes del panel → Importar**: lee los planes de Enhance y crea un plan de hosting en
   ClientFence por cada uno, enlazado por su `plan_id`. Si cambias límites en Enhance, vuelve a
   importar con "actualizar". El plan importado trae el total de buzones (`max_pop`), que es el
   límite de casillas que verá el cliente.
4. Opcional, en cada plan de hosting de ClientFence, valor personalizado `send_setup_email = 1`
   para que Enhance mande al cliente el correo de "define tu contraseña".

## 3. Productos en ClientFence

Admin → **Productos → Nuevo producto**, tipo **Hosting**. Un producto por plan.

| Producto | Plan de hosting | Precio mensual | Email only | Mailbox size (GB) | Descripción corta |
|---|---|---|---|---|---|
| Correo Individual | Correo Individual | $2.990 | Yes | 10 | Una cuenta con tu dominio, 10 GB, filtro de spam y copias de seguridad. |
| Correo Equipo | Correo Equipo | $9.990 | Yes | 10 | 15 cuentas con tu dominio, 10 GB cada una. |
| Correo Empresa | Correo Empresa | $16.990 | Yes | 10 | 30 cuentas con tu dominio, 10 GB cada una. |

En cada producto:
- **Configuración general:** nombre, categoría (crea una categoría "Correo"), descripción, precio
  mensual, "Activación tras recibir el pago".
- **Configuración:** Servidor `SCL`, Plan de alojamiento el que corresponde, Grupo de servidores
  "Ninguno", Alojamiento para revendedores "No", "Los clientes pueden restaurar copias" No (la
  pestaña Respaldos no se muestra en un producto solo correo).
- **Configuración → Email only: Yes** y **Mailbox size (GB)**: 10 o 25 según el plan. Con eso el
  cliente ve solo la pestaña Correo (sin uso, servidor, DNS, respaldos ni panel de Enhance) y cada
  casilla se crea con ese espacio, que es también el máximo que puede elegir. El flujo en Enhance
  (organización, suscripción, sitio con el dominio) no cambia. Detalle en
  [correo-solo.md](correo-solo.md).
- El cliente ingresa su dominio en el formulario del pedido. Ese dominio es el sitio que se crea en
  Enhance y del que cuelgan los buzones.
- El producto de ejemplo "Planes de Hosting" que trae la instalación: bórralo o renómbralo.

Antes: Ajustes → Impuestos con IVA 19 % y "los precios incluyen impuestos", y moneda CLP como
predeterminada, para que $3.990 sea el precio final.

## 4. Mercado Pago

Admin → **Ajustes → Pasarelas de pago → Mercado Pago**. Campos:

- **Live access token:** de tu aplicación en Mercado Pago (Tus integraciones → tu aplicación →
  Credenciales de producción → Access Token, empieza con `APP_USR-`).
- **Test access token:** para probar sin plata real. Lo más confiable es entrar a Mercado Pago con el
  **usuario vendedor de prueba**, crear ahí una aplicación Checkout Pro y copiar el Access Token de sus
  credenciales de producción (empieza con `APP_USR-`, pero es de prueba porque la cuenta lo es). Sirve también el
  `TEST-…` de las credenciales de prueba de tu aplicación real: con ese se abre la página sandbox de Mercado Pago;
  con el del vendedor de prueba, la página normal. En ambos casos se paga con el **usuario comprador de prueba**.
- **Webhook secret signature:** recomendado. En Mercado Pago: tu aplicación → **Webhooks** (no
  IPN) → Firma secreta. Con esto se rechazan avisos sin firma válida.
- Modo de prueba activado mientras pruebas; la factura debe estar en CLP.

No hace falta poner la URL del webhook en Mercado Pago: cada página de pago lleva su propia
dirección de aviso. Si igual la pones, agrega `?gateway_id=<ID de la pasarela>`.

Prueba de punta a punta: crea un cliente de prueba, un pedido de Correo Individual, paga con un
usuario comprador de prueba y una tarjeta de prueba de Mercado Pago. Revisa que la factura quede
pagada por el monto exacto, en pesos enteros, y que aparezca en Pagos.

## 5. Abrir la tienda

Ajustes → Pedidos: abrir la tienda a todos. Hasta entonces el área de clientes manda al login y
solo el staff puede crear pedidos.
