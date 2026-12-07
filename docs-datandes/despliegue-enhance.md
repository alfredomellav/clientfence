# Levantar clientes.datandes.cl en Enhance (staging y producción)

Pasos para instalar esta rama de ClientFence en un sitio de Enhance, con despliegue desde Git.
Está pensado para probar en staging primero (`clientes-staging.datandes.cl` o el subdominio que
prefieras) y repetir igual en producción. **Nunca pongas credenciales en el repositorio.**

## 1. El sitio en Enhance

1. Crea el sitio (website) con el dominio, en el mismo plan o servidor que uses para PHP.
2. **Servidor web:** con Apache u OpenLiteSpeed basta el `.htaccess` del repositorio. **Con nginx**
   (el caso de Datandes) ClientFence también está soportado oficialmente: hay que pegar las reglas de
   `docs-datandes/nginx-clientes.conf` en la configuración nginx personalizada del sitio en Enhance
   (ajustes avanzados del sitio). Sin esas reglas el sitio funciona, pero quedan expuestas carpetas
   que deben estar bloqueadas (`vendor/`, `library/`, `data/`…). Deja igual el `.htaccess`: el
   instalador lo comprueba. Después de instalar, en **Sistema → Ajustes → Salud del sistema →
   Ejecutar comprobaciones**, la fila «Private paths blocked» confirma que las reglas están activas.
   Sube `upload_max_filesize` y `post_max_size` de PHP a 64M para que coincidan con
   `client_max_body_size`.
3. **PHP 8.3 o superior** con las extensiones `curl`, `intl`, `mbstring`, `pdo_mysql`, `zip` y `gd`.
   En Enhance se eligen en la configuración de PHP del sitio. (`bz2` no hace falta: el código no la
   usa; el Dockerfile la instala por costumbre. `oauth` tampoco: el inicio de sesión con Google va
   por HTTP normal.) `memory_limit` 256M y
   `upload_max_filesize` 32M son suficientes.
4. Crea una **base de datos MySQL/MariaDB** y su usuario desde el panel. Guarda nombre, usuario y
   contraseña para el instalador.
5. Deja el certificado HTTPS activo antes de instalar (`force_https` viene activado en la
   configuración).

## 2. Despliegue desde Git

En el sitio → Aplicaciones → despliegue desde Git (el mismo flujo que usa el sitio público):

| Campo | Valor |
|---|---|
| Repositorio | `alfredomellav/clientfence` |
| Rama | `claude/datandes` (hasta que se mezcle a `main`) |
| Script de compilación | `bash tools/deploy-enhance.sh` |
| Directorio de publicación | `src` |
| Tiempo de ejecución persistente | Ninguno (es PHP) |

El script (`tools/deploy-enhance.sh`) instala las dependencias PHP en `src/vendor`, compila los
assets del núcleo y de los temas con Node y escribe los archivos de versión de assets y el manifiesto.
Necesita `composer`, `php` y `node` (20 o más; el proyecto declara 24) en el entorno de compilación de
Enhance. Si falta `composer`, dímelo: hay que cambiar el script para descargar `composer.phar`.
Probado en este entorno con PHP 8.3 y Node 22: termina sin errores en unos 3 minutos.

Al publicar, `src` pasa a ser la raíz web. Comprueba que `src/.htaccess` llegó (algunas herramientas
omiten archivos que empiezan con punto).

**Configuración y datos entre despliegues.** Enhance despliega cada commit en una carpeta nueva
(`<sitio>/deploys/<commit>/`) y `deploys/current` apunta a la activa. Esa carpeta nueva no trae
`config.php` ni `data/` (logo, archivos subidos, registros). Por eso el último paso del script
(`tools/enhance-compartido.sh`) los guarda en `<sitio>/clientfence-compartido/`, fuera de `deploys/`, y
deja en cada despliegue accesos directos a ellos. La primera vez copia la configuración y los datos
del despliegue anterior. Si un despliegue que no es el primero no encuentra ninguna configuración,
**se detiene con error** y no se publica: nunca queda un sitio sin configuración.

- El registro del despliegue dice qué carpeta es la nueva y desde cuál copió la configuración.
- Las carpetas viejas de `deploys/` se pueden borrar: ya no guardan nada propio. Conviene dejar la
  anterior a la activa por si hay que volver atrás.
- Cron (no cambia entre despliegues): `php <sitio>/deploys/current/src/cron.php`. El registro del
  despliegue muestra la ruta completa.

## 3. Instalación

1. Abre `https://<dominio>/install/` y sigue el instalador: base de datos del paso 1, correo y
   contraseña del primer administrador, URL del sitio.
2. Haz lo que el instalador pide al final: borrar la carpeta `install/` (o renombrarla), dejar
   `config.php` de solo lectura y crear el cron.
3. **Cron en Enhance:** en el sitio → Tareas programadas (cron), cada 5 minutos:

   ```text
   */5 * * * * php /ruta/al/sitio/src/cron.php
   ```

   La ruta exacta la muestra Enhance en el administrador de archivos. Sin el cron no corren las
   facturas automáticas, los recordatorios, el chequeo diario de Enhance ni la relectura de pagos
   pendientes de Mercado Pago.

## 4. Configuración inicial en el administrador

1. **Ajustes → Temas:** activa **Datandes** (ver `docs-datandes/tema.md`). En **Ajustes → Empresa**
   sube logo y favicon si quieres otros; si no, usa los de Datandes.
2. **Ajustes → Localización:** idioma `es_ES` (no hay `es_CL`), moneda **CLP** sin decimales, zona
   horaria `America/Santiago`.
3. **Ajustes → Impuestos:** IVA 19 % con el modo «los precios incluyen impuestos», para que los
   $3.990 y $9.990 publicados sean el precio final.
4. **Correo saliente:** usa el SMTP o la API de mail.baby, igual que el formulario del sitio.
5. **Enhance:** sigue `docs-datandes/enhance.md` para el servidor, el token, los planes y el chequeo
   diario.

## 5. Probar Mercado Pago sin plata real

1. En el panel de desarrolladores de Mercado Pago crea una aplicación con **Checkout Pro** y usa las
   **credenciales de prueba** (access token que empieza con `TEST-`).
2. **Ajustes → Pasarelas de pago → Mercado Pago:** access token de prueba, secreto del webhook,
   moneda CLP, modo de prueba activado.
3. **Webhook en Mercado Pago:** URL `https://<dominio>/ipn.php?gateway_id=<id>` (el `id` numérico de
   la pasarela se ve en su URL de edición en el administrador). Usa **Webhooks**, no el IPN antiguo
   (ese no trae firma y con secreto se rechaza). Tema: pagos.
4. Crea un cliente de prueba, un pedido de Correo Individual y paga desde el área de clientes con un
   **usuario comprador de prueba** y una tarjeta de prueba de Mercado Pago.
5. Qué revisar: la factura queda pagada por el monto exacto en pesos enteros; el pago aparece en
   **Pagos**; un segundo aviso del mismo pago no duplica nada; una factura con decimales
   ($11.888,10) se cobra $11.889 y el peso de diferencia queda como crédito del cliente; cancelar en
   Mercado Pago y volver no genera un aviso de error al equipo.

## 6. Qué queda fuera de esta guía

- La creación del token de Enhance y sus IP permitidas (confirmar con Infofractal).
- Si el entorno de compilación de Enhance tiene `composer`: no se pudo comprobar desde acá.
- Producción: repetir todo con un sitio nuevo y credenciales reales de Mercado Pago, y mezclar
  `claude/datandes` a `main` para no depender de una rama de trabajo.
