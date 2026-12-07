#!/usr/bin/env bash
# Instala las reglas de nginx de ClientFence en Enhance (servidor web nginx), como root en el servidor.
#   bash nginx-enhance.sh [dominio]          (por defecto clientes.datandes.cl)
# Pasos: busca la carpeta vhost_includes de Enhance, respalda el archivo del dominio si existe,
# escribe las reglas, prueba la configuración con `nginx -t` y solo entonces recarga nginx.
# Si la prueba falla, deja el archivo anterior y no recarga: el servidor web no se cae.
# Las reglas son las de docs-datandes/nginx-clientes.conf (este archivo se arma a partir de ese).
set -euo pipefail

DOMINIO="${1:-clientes.datandes.cl}"
echo "== Reglas de nginx de ClientFence para $DOMINIO"

if [ "$(id -u)" != 0 ]; then
  echo "ERROR: esto se ejecuta como root (por SSH en el servidor), no en la consola del sitio." >&2
  exit 1
fi
if ! command -v nginx >/dev/null 2>&1; then
  echo "ERROR: no encontré el comando nginx en este servidor. ¿Es el servidor donde está el sitio?" >&2
  echo "No cambié nada." >&2
  exit 1
fi

DIR=""
for d in /etc/nginx/vhost_includes /var/local/enhance/nginx/vhost_includes; do
  if [ -d "$d" ]; then DIR="$d"; break; fi
done
if [ -z "$DIR" ]; then
  echo "ERROR: no encontré la carpeta vhost_includes de Enhance (/etc/nginx/vhost_includes)." >&2
  echo "No cambié nada." >&2
  exit 1
fi
if ! nginx -T 2>/dev/null | grep -qE "server_name[^;]*[[:space:]]$DOMINIO([[:space:]]|;)"; then
  echo "ERROR: el nginx de este servidor no tiene el dominio $DOMINIO. No cambié nada." >&2
  exit 1
fi
if ! nginx -t >/dev/null 2>&1; then
  echo "ERROR: la configuración de nginx ya tenía un error antes de tocar nada:" >&2
  nginx -t >&2 || true
  echo "No cambié nada." >&2
  exit 1
fi

codigo() { curl -s -o /dev/null -w '%{http_code}' --max-time 15 "https://$DOMINIO/$1" 2>/dev/null || true; }
responde() { case "$(codigo "$1")" in 200|301|302|303) return 0 ;; *) return 1 ;; esac; }
ANTES_INICIO=0; ANTES_ADMIN=0
responde "" && ANTES_INICIO=1
responde "admin" && ANTES_ADMIN=1

ARCHIVO="$DIR/$DOMINIO.conf"
RESPALDO=""
if [ -f "$ARCHIVO" ]; then
  # Fuera de vhost_includes, para que nginx nunca lo cargue.
  mkdir -p /root/clientfence-nginx-respaldos
  RESPALDO="/root/clientfence-nginx-respaldos/$DOMINIO.conf.$(date +%Y%m%d-%H%M%S)"
  cp -p "$ARCHIVO" "$RESPALDO"
  echo "Había reglas propias del dominio: respaldo en $RESPALDO"
fi

NUEVO="$(mktemp)"
cat > "$NUEVO" <<'REGLAS'
# Reglas de nginx de ClientFence para clientes.datandes.cl (equivalen a src/.htaccess).
# Enhance (servidor web nginx) incluye este archivo AL FINAL del bloque `server` del dominio:
#   Enhance 12 o más nueva:  /etc/nginx/vhost_includes/clientes.datandes.cl.conf
#   Enhance más antigua:     /var/local/enhance/nginx/vhost_includes/clientes.datandes.cl.conf
# No se copia a mano: lo instala y comprueba tools/nginx-enhance.sh (si nginx -t falla, deja todo como estaba).
#
# Como va después de los bloques de Enhance (que ya tienen `location /` y `location ~ \.php$`), aquí
# solo hay bloques que ganan igual: `location =` (exactos) y `location ^~` (por prefijo, antes que
# cualquier regex), más unas regex para tipos de archivo que Enhance no maneja.
# clientfence-nginx-reglas (marca para comprobar que nginx cargó este archivo)

# Archivos PHP que solo se usan desde la consola o desde index.php.
location = /config.php                       { return 404; }
location = /config-sample.php                { return 404; }
location = /console.php                      { return 404; }
location = /cron.php                         { return 404; }
location = /di.php                           { return 404; }
location = /load.php                         { return 404; }
location = /clientfence-security-headers.php { return 404; }

# Carpetas que solo lee PHP: librerías, dependencias, traducciones, datos, SQL del instalador.
location ^~ /library/     { return 404; }
location ^~ /vendor/      { return 404; }
location ^~ /locale/      { return 404; }
location ^~ /data/        { return 404; }
location ^~ /install/     { return 404; }

# Módulos y temas: se entregan sus archivos estáticos (css, js, imágenes); no su PHP, manifiestos,
# plantillas ni configuración. Por prefijo (^~), así ninguna regex de Enhance los adelanta.
location ^~ /modules/ {
    location ~ \.php$ { return 404; }
    location ~ /manifest\.json$ { return 404; }
    location ~* \.(?:twig|ya?ml|md|lock|sql|sh|dist)$ { return 404; }
}
location ^~ /themes/ {
    location ~ ^/themes/[^/]+/(?:html|html_custom|config)/ { return 404; }
    location ~ \.php$ { return 404; }
    location ~ ^/themes/[^/]+/manifest\.json$ { return 404; }
    location ~* \.(?:twig|ya?ml|md|lock|sql|sh|dist)$ { return 404; }
    location ~ /node_modules/ { return 404; }
}
location ~* \.(?:twig|htaccess|htpasswd|bak|inc|ini|lock|log|old|sh|sql|ya?ml|dist)$ { return 404; }
location ~* /(?:composer\.json|package\.json|README\.md|CHANGELOG\.md)$ { return 404; }

# Archivos y carpetas ocultos, salvo .well-known (certificados).
location ~ /\.(?!well-known/) { return 404; }

# Los clientes no pueden cambiar dominio ni usuario de hosting (solo el staff).
location ~* ^/api/client/servicehosting/change_(?:domain|username) { return 403; }
if ($args ~* "(^|&)_url=/api/client/servicehosting/change_(domain|username)") { return 403; }

# Compatibilidad con WHMCS: verificación de licencias y enlaces de afiliados.
location = /modules/servers/licensing/verify.php { rewrite ^ /index.php?_url=/licence/verify last; }
location = /aff.php { rewrite ^ /index.php?_url=/aff.php last; }

# Logos subidos (incluidos SVG): no pueden cargar nada externo.
location ^~ /public/uploads/brand/ {
    add_header Content-Security-Policy "default-src 'none'; img-src data:; style-src 'unsafe-inline'" always;
    add_header X-Content-Type-Options "nosniff" always;
}
REGLAS
install -m 644 "$NUEVO" "$ARCHIVO"
rm -f "$NUEVO"
echo "Reglas escritas en $ARCHIVO"

echo "== Probando la configuración (nginx -t)"
if ! nginx -t; then
  echo >&2
  echo "La prueba falló: dejo todo como estaba y NO recargo nginx (el sitio sigue funcionando igual)." >&2
  if [ -n "$RESPALDO" ]; then cp -p "$RESPALDO" "$ARCHIVO"; else rm -f "$ARCHIVO"; fi
  nginx -t >/dev/null 2>&1 && echo "Configuración anterior restaurada y comprobada." >&2
  echo "Copia el error de arriba y envíaselo a quien te ayuda." >&2
  exit 1
fi

echo "== Recargando nginx"
if command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet nginx 2>/dev/null; then
  systemctl reload nginx
else
  nginx -s reload
fi
sleep 2

if ! nginx -T 2>/dev/null | grep -q "clientfence-nginx-reglas"; then
  echo "AVISO: nginx no está leyendo $ARCHIVO (Enhance no lo incluye en este dominio)." >&2
  echo "No rompe nada, pero las reglas no se aplican. Envía este mensaje a quien te ayuda." >&2
  exit 1
fi

volver_atras() {
  echo "Vuelvo atrás: dejo las reglas como estaban y recargo nginx." >&2
  if [ -n "$RESPALDO" ]; then cp -p "$RESPALDO" "$ARCHIVO"; else rm -f "$ARCHIVO"; fi
  if nginx -t >/dev/null 2>&1; then
    if command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet nginx 2>/dev/null; then systemctl reload nginx; else nginx -s reload; fi
    echo "Listo, quedó como antes." >&2
  fi
}

echo "== Comprobando el sitio"
if [ "$ANTES_INICIO" = 1 ] && ! responde ""; then
  echo "  MAL  la página principal dejó de responder ($(codigo ""))" >&2; volver_atras; exit 1
fi
if [ "$ANTES_ADMIN" = 1 ] && ! responde "admin"; then
  echo "  MAL  el admin dejó de responder ($(codigo admin))" >&2; volver_atras; exit 1
fi
if [ "$ANTES_INICIO" = 0 ]; then
  echo "  (Desde este servidor no se llega a https://$DOMINIO: no puedo comprobar las rutas. Revisa Salud del sistema.)"
  echo "Listo."
  exit 0
fi
echo "  bien la página principal y el admin siguen funcionando"
ok=0; mal=0
for r in config.php vendor/autoload.php locale/ar_SA/LC_MESSAGES/messages.mo vendor/composer/installed.json \
         modules/Clientfence/manifest.json themes/palisade/html/layout_default.html.twig library/ClientFence/Version.php data/index.html; do
  c="$(codigo "$r")"
  if [ "$c" = 200 ]; then echo "  MAL  /$r se sigue viendo ($c)"; mal=$((mal + 1)); else echo "  bien /$r bloqueada ($c)"; ok=$((ok + 1)); fi
done
echo "Rutas privadas bloqueadas: $ok. Que se siguen viendo: $mal."
if [ "$mal" -gt 0 ]; then
  echo "El sitio funciona, pero alguna regla no se aplica: envía esta salida a quien te ayuda."
  exit 1
fi
echo "Listo. En el admin: Sistema → Salud del sistema → Ejecutar comprobaciones ahora."
