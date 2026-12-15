# Instalación en producción de «Servicesitioweb» (para aprobación del dueño)

**Estado: NO ejecutado en ningún servidor.** Este documento es el plan; nada se hace sin el OK explícito del dueño, y el paso 1 (respaldo) es condición de todo lo demás.

Qué es: una carpeta nueva `src/modules/Servicesitioweb/` (extensión, no módulo del núcleo) que crea **una tabla propia** `service_sitioweb` y un tipo de producto nuevo. No modifica código ni tablas existentes de órdenes, facturas ni pagos.

## Seguridad por diseño (qué se garantiza y cómo)
| Requisito | Cómo |
|---|---|
| Desactivado por defecto | Copiar la carpeta no hace nada: hay que **activar la extensión** en Admin → Extensions, y además marcar «enabled» en su configuración (sin marcar, nada sale del servidor y los eventos quedan pendientes). El producto no se puede comprar (`orderable()`=false) hasta tener URL https + secreto + enabled. |
| Sin migraciones destructivas | `install()` solo ejecuta `CREATE TABLE IF NOT EXISTS service_sitioweb` (idempotente). No hay `ALTER`/`DROP` sobre tablas ajenas. |
| Reversión de BD | `uninstall()` borra `service_sitioweb` **solo si está vacía**; con filas la conserva (y lo registra). |
| No toca órdenes/facturas/pagos | Solo lee/escribe su tabla. Los `action_*` del núcleo devuelven siempre `true`. |
| Un error nunca rompe el checkout | Todo el envío está en `try/catch (\Throwable)`; se registra en el log (canal `servicesitioweb`, sin URL ni secreto) y el evento queda pendiente; el cron reintenta con el mismo `event_id`. Solo pedidos del tipo «Sitio web administrado» pasan por el módulo; los demás productos ni lo cargan. |
| Secreto no versionado | Se guarda en la configuración de la extensión, **cifrada en la BD** (`extension_meta`, `Crypt`). No hay secretos en el repo. |

## Pasos
Todas las rutas/comandos de abajo se ejecutan **en `panel`** solo tras el OK. `<RAIZ>` = carpeta de instalación de ClientFence (donde está `config.php`; confirmar en el servidor).

### 1. Respaldo de la base de datos (obligatorio, antes de cualquier cambio)
```bash
# En panel, como el usuario dueño de ClientFence. Credenciales: las de <RAIZ>/config.php (clave 'db'); NO las pegues en chats ni commits.
umask 077
mkdir -p /var/backups/clientfence            # o el directorio de respaldos que el dueño indique
STAMP=$(date +%Y%m%d-%H%M%S)
mysqldump --defaults-extra-file=/root/.clientfence-my.cnf \
  --single-transaction --quick --routines --triggers --events \
  NOMBRE_BD | gzip > /var/backups/clientfence/clientfence-$STAMP.sql.gz
```
(`/root/.clientfence-my.cnf` con `[client] user= password= host=` modo 600, para que la clave no quede en el historial ni en `ps`.)

Verificación del respaldo (los tres deben pasar):
```bash
ls -l /var/backups/clientfence/clientfence-$STAMP.sql.gz          # tamaño > 0 y plausible vs. respaldos anteriores
gzip -t /var/backups/clientfence/clientfence-$STAMP.sql.gz && echo gzip-ok
zcat /var/backups/clientfence/clientfence-$STAMP.sql.gz | grep -c '^CREATE TABLE'   # = nº de tablas de la BD
zcat /var/backups/clientfence/clientfence-$STAMP.sql.gz | tail -1                    # "-- Dump completed on …"
sha256sum /var/backups/clientfence/clientfence-$STAMP.sql.gz > /var/backups/clientfence/clientfence-$STAMP.sha256
```
Copiar además el archivo **fuera de `panel`** (otro servidor del dueño) antes de seguir. Registrar la ruta y el sha256 en el informe. Si algo falla: detenerse.

### 2. Copiar el módulo (inactivo)
```bash
# desde la rama spike/servicesitioweb, solo la carpeta del módulo:
rsync -a src/modules/Servicesitioweb/ panel:<RAIZ>/modules/Servicesitioweb/
```
(Confirmar en `panel` si las extensiones viven en `<RAIZ>/modules/` o en `<RAIZ>/src/modules/`; ver «Hallazgos». Excluir `tests/` y `docs/` es opcional.) Aún no pasa nada: ClientFence lo lista como extensión sin instalar.

### 3. Activar la extensión (crea la tabla)
Admin → Extensions → «Managed website» → Activate. Esto llama `install()` (solo `CREATE TABLE IF NOT EXISTS`).
Verificar: `SHOW CREATE TABLE service_sitioweb;` existe y está vacía.

### 4. Configurar y encender (solo cuando el midware o el simulado exista)
Admin → Extensions → Managed website → Settings: URL https, secreto HMAC (el mismo del midware), timeout; marcar «enabled».
Hasta marcar «enabled», el tipo de producto no es comprable y no sale ninguna llamada.

### 5. Crear un producto de prueba
Producto «Sitio web administrado» **oculto** (no listado en la tienda), precio 0 o mínimo; pedirlo con una cuenta de prueba; activar → comprobar en `service_sitioweb` `sync_state=synced` (con el simulado o el midware). Suspender/reactivar/cancelar desde admin y ver cada evento.

## Verificación posterior (en `panel`)
1. `SELECT COUNT(*) FROM client_order; SELECT COUNT(*) FROM invoice;` iguales a antes del paso 2 (salvo la orden de prueba).
2. Hacer un pedido de un producto **existente** (hosting) con el módulo encendido y apagado: comportamiento idéntico.
3. Admin → System → Health: sin filas nuevas en rojo (hay una fila «unsynced» solo si hay eventos sin entregar).
4. Log: `grep servicesitioweb` en el log de ClientFence: sin errores inesperados.
5. Probar con el midware caído (URL inválida): la orden de prueba se activa igual y el evento queda `failed`/`pending`.

## Reversión (3 pasos máximo)
1. Admin → Extensions → Managed website → **Deactivate** (o desmarcar «enabled»: ya no sale nada).
2. Si se quiere quitar del todo: Uninstall (borra la tabla si está vacía; si no, la conserva) y `rm -r <RAIZ>/modules/Servicesitioweb`.
3. Solo si algo no cuadra con órdenes/facturas: restaurar el respaldo del paso 1 (`zcat respaldo.sql.gz | mysql NOMBRE_BD`) en ventana de mantenimiento. No debería hacer falta: el módulo no escribe fuera de su tabla.
Nota: las órdenes del tipo «Sitio web administrado» ya creadas siguen existiendo; con la extensión desactivada se renuevan/suspenden/cancelan como cualquier orden (ver «Riesgos» del informe).
