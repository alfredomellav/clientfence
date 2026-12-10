#!/usr/bin/env bash
# Ordena una instalación de ClientFence desplegada desde Git en Enhance (clientes.datandes.cl).
#
# Qué hace (no toca la base de datos ni borra nada sin rescatar antes lo que ClientFence guardó):
#   1. Encuentra el sitio (la carpeta que contiene deploys/) y el despliegue activo.
#   2. Junta en <sitio>/clientfence-compartido/ todo lo que ClientFence guarda mientras funciona
#      (configuración, archivos subidos, logos y color de marca, ajustes de temas, comprobantes,
#      adjuntos y archivos de clientes), sacándolo de todas las carpetas de deploys/, y pone accesos
#      directos en el despliegue activo. Así ningún despliegue los vuelve a perder.
#   3. Borra la carpeta install del despliegue activo.
#   4. Prepara <sitio>/clientfence-compartido/cron.sh y lo ejecuta una vez para comprobarlo.
#   5. Deja en deploys/ solo el activo y el anterior, y un LEEME.txt.
#   6. Pide al propio sitio cada logo y la hoja de color, y dice si los entrega.
#
# Uso, en la consola del servidor (siempre con la dirección de un commit fijo):
#   bash -c "$(curl -fsSL https://raw.githubusercontent.com/alfredomellav/clientfence/<commit>/tools/reparar-enhance.sh)"
# o, si hay más de un sitio con despliegues, indicando la carpeta del sitio al final:
#   bash -c "$(curl -fsSL .../tools/reparar-enhance.sh)" - /var/www/<carpeta-del-sitio>
set -euo pipefail

fail() { echo; echo "ERROR: $*" >&2; echo "No se cambió nada más. Copia todo este texto y mándaselo a Claude." >&2; exit 1; }
step() { echo; echo "== $*"; }

# --- enhance-lib (copia de tools/enhance-lib.sh; no editar aquí) ---
# Funciones para que ClientFence conserve sus archivos entre despliegues de Enhance.
# Las usan tools/enhance-compartido.sh (en cada despliegue) y tools/reparar-enhance.sh (que las
# lleva copiadas dentro, entre las marcas «enhance-lib», para no descargar nada más).
#
# Enhance despliega cada commit en <sitio>/deploys/<commit>/. Todo lo que ClientFence escribe mientras
# funciona vive en <sitio>/clientfence-compartido/, y cada despliegue tiene accesos directos a ello:
#
#   en el despliegue                        en clientfence-compartido/
#   src/config.php                          config.php
#   src/data/                               data/                (subidos, registros, caché)
#   src/public/uploads/                     public-uploads/      (logos, ícono, color de marca)
#   src/themes/<tema>/config/settings_data.json   themes/<tema>/settings_data.json
#   .clientfence-receipts/ y demás          clientfence-receipts/ y demás (comprobantes, adjuntos de
#                                           tickets, archivos y documentos de clientes, respaldos)
#
# Las rutas salen del código: Branding::DIR, Theme::getPathSettingsDataFile(), Receipts::dir(),
# TicketFiles::dir(), Client\Files::dir(), IdDocuments::dir() y Backups::localDir().

# carpeta en el despliegue | carpeta en clientfence-compartido
ENHANCE_DIRS="src/data|data
.clientfence-receipts|clientfence-receipts
.clientfence-ticket-files|clientfence-ticket-files
.clientfence-client-files|clientfence-client-files
.clientfence-id-documents|clientfence-id-documents
.clientfence-backups|clientfence-backups"

# Lo que el servidor web entrega directamente (logos, ícono, hoja de color de marca): nginx de Enhance no
# sigue enlaces a carpetas fuera del sitio publicado, así que en cada despliegue va una COPIA real,
# y lo nuevo que tenga se rescata a clientfence-compartido antes de borrar la carpeta.
ENHANCE_COPIES="src/public/uploads|public-uploads"

# Copia los archivos de una carpeta a otra sin pisar los que ya están.
enhance_copy_missing() {
  local from="$1" to="$2" f
  [ -d "$from" ] && [ ! -L "$from" ] || return 0
  mkdir -p "$to"
  ( cd "$from" && find . -type f -print0 | while IFS= read -r -d '' f; do
      [ -e "$to/$f" ] || { mkdir -p "$(dirname "$to/$f")"; cp -p "$f" "$to/$f"; }
    done )
}

# Rescata de una carpeta de despliegue todo lo que ClientFence guardó en ella (sin pisar nada).
enhance_rescatar() {
  local deploy="$1" shared="$2" pair here there theme name
  [ -d "$deploy" ] && [ ! -L "$deploy" ] || return 0
  while IFS='|' read -r here there; do
    [ -n "$here" ] || continue
    enhance_copy_missing "$deploy/$here" "$shared/$there"
  done <<LISTA
$ENHANCE_DIRS
$ENHANCE_COPIES
LISTA
  for theme in "$deploy"/src/themes/*/config/settings_data.json; do
    [ -f "$theme" ] && [ ! -L "$theme" ] || continue
    name="$(basename "$(dirname "$(dirname "$theme")")")"
    mkdir -p "$shared/themes/$name"
    [ -e "$shared/themes/$name/settings_data.json" ] || cp -p "$theme" "$shared/themes/$name/settings_data.json"
  done
  if [ -f "$deploy/src/config.php" ] && [ ! -L "$deploy/src/config.php" ] && [ ! -e "$shared/config.php" ]; then
    cp -p "$deploy/src/config.php" "$shared/config.php"
  fi
}

# Pone en una carpeta de despliegue los accesos directos a clientfence-compartido (rescatando antes
# lo que tuviera). Sin config.php compartido deja el de config.php apuntando a donde lo escribirá el
# instalador.
enhance_enlazar() {
  local deploy="$1" shared="$2" here there dir name
  enhance_rescatar "$deploy" "$shared"
  while IFS='|' read -r here there; do
    [ -n "$here" ] || continue
    mkdir -p "$shared/$there"
    # Comprobantes, adjuntos, archivos de clientes y copias: solo el usuario del sitio (Salud del sistema pide 700).
    case "$there" in clientfence-*) chmod 700 "$shared/$there" ;; esac
    if [ -d "$deploy/$here" ] && [ ! -L "$deploy/$here" ]; then rm -rf "${deploy:?}/$here"; fi
    mkdir -p "$(dirname "$deploy/$here")"
    ln -sfn "$shared/$there" "$deploy/$here"
  done <<LISTA
$ENHANCE_DIRS
LISTA
  while IFS='|' read -r here there; do
    [ -n "$here" ] || continue
    mkdir -p "$shared/$there"
    [ -L "$deploy/$here" ] && rm -f "$deploy/$here"
    mkdir -p "$deploy/$here"
    cp -a "$shared/$there/." "$deploy/$here/"
  done <<LISTA
$ENHANCE_COPIES
LISTA
  for dir in "$deploy"/src/themes/*/config; do
    [ -d "$dir" ] && [ ! -L "$dir" ] || continue
    name="$(basename "$(dirname "$dir")")"
    mkdir -p "$shared/themes/$name"
    if [ -e "$dir/settings_data.json" ] && [ ! -L "$dir/settings_data.json" ]; then rm -f "$dir/settings_data.json"; fi
    ln -sfn "$shared/themes/$name/settings_data.json" "$dir/settings_data.json"
  done
  if [ -e "$deploy/src/config.php" ] && [ ! -L "$deploy/src/config.php" ]; then rm -f "$deploy/src/config.php"; fi
  ln -sfn "$shared/config.php" "$deploy/src/config.php"
  # Los idiomas desactivados en el admin son marcas dentro de src/locale: se copian del despliegue activo.
  if [ -n "${ENHANCE_ACTIVO:-}" ] && [ "$ENHANCE_ACTIVO" != "$deploy" ]; then
    for dir in "$ENHANCE_ACTIVO"/src/locale/*/; do
      name="$(basename "$dir")"
      [ -f "$dir.disabled" ] && [ -d "$deploy/src/locale/$name" ] && touch "$deploy/src/locale/$name/.disabled"
    done
  fi
  return 0
}

# config.php: datos en la carpeta compartida y solo legible por el dueño (Salud del sistema pide 600).
enhance_config() {
  local shared="$1"
  [ -f "$shared/config.php" ] || return 0
  php -r '
    $file = $argv[1]; $data = $argv[2];
    $c = require $file;
    if (!is_array($c)) { fwrite(STDERR, "config.php no es válido\n"); exit(1); }
    // update_branch: el sitio se actualiza solo desde Git (el instalador pone "preview" en una copia de Git).
    if (($c["path_data"] ?? null) !== $data || ($c["twig"]["cache"] ?? null) !== $data . "/cache" || ($c["update_branch"] ?? null) !== "release") {
      $c["path_data"] = $data;
      $c["twig"]["cache"] = $data . "/cache";
      $c["update_branch"] = "release";
      $tmp = $file . ".nuevo";
      file_put_contents($tmp, "<?php\nreturn " . var_export($c, true) . ";\n");
      rename($tmp, $file);
      echo "  config.php apunta a los datos compartidos y a las versiones estables\n";
    }
  ' "$shared/config.php" "$shared/data"
  chmod 600 "$shared/config.php"
}

# El cron de Enhance ejecuta siempre clientfence-compartido/cron.sh, que busca el despliegue activo.
enhance_cron() {
  local shared="$1" php_bin
  # La ruta completa de PHP: el cron de Enhance corre con menos PATH que la consola.
  php_bin="$(command -v php 2>/dev/null || true)"
  [ -n "$php_bin" ] || php_bin=php
  {
    printf '#!/usr/bin/env bash\n'
    printf '# Ejecuta el cron de ClientFence en el despliegue activo de Enhance (deploys/current), sea cual sea.\n'
    printf '# Cada ejecución queda en cron.log (las últimas 500 líneas), junto a este archivo.\n'
    printf 'PHP_BIN=%q\n' "$php_bin"
    cat <<'CRON'
export PATH="/usr/local/bin:/usr/bin:/bin:${PATH:-}"
here="$(cd "$(dirname "$0")" && pwd -P)"
log="$here/cron.log"
{
  echo "== $(date '+%Y-%m-%d %H:%M:%S') inicio"
  deploys="$(dirname "$here")/deploys"
  if [ -L "$deploys/current" ]; then active="$(basename "$(readlink "$deploys/current")")"; else active="$(tr -d '[:space:]' < "$deploys/current")"; fi
  [ -x "$PHP_BIN" ] || PHP_BIN="$(command -v php || echo php)"
  rc=0
  cd "$deploys/$active/src" && "$PHP_BIN" cron.php || rc=$?
  echo
  echo "== $(date '+%Y-%m-%d %H:%M:%S') fin (salida $rc)"
  echo "$rc" > "$here/.cron-salida"
} >> "$log" 2>&1
code="$(cat "$here/.cron-salida" 2>/dev/null || echo 1)"
tail -n 500 "$log" > "$log.tmp" 2>/dev/null && mv "$log.tmp" "$log"
exit $code
CRON
  } > "$shared/cron.sh"
  chmod 750 "$shared/cron.sh"
}

# El despliegue activo según deploys/current (enlace o archivo con el nombre), o vacío.
enhance_activo() {
  local deploys="$1"
  if [ -L "$deploys/current" ]; then basename "$(readlink "$deploys/current")"
  elif [ -f "$deploys/current" ]; then basename "$(tr -d '[:space:]' < "$deploys/current")"; fi
}

# Las carpetas de despliegue (no los enlaces), de la más nueva a la más vieja.
enhance_carpetas() {
  local deploys="$1" d
  for d in $(ls -1dt "$deploys"/*/ 2>/dev/null); do
    d="${d%/}"
    [ -L "$d" ] && continue
    [ -d "$d/src" ] || continue
    echo "$d"
  done
}

enhance_describe() {
  local dir="$1" when what
  when="$(date -r "$dir" '+%Y-%m-%d %H:%M' 2>/dev/null || echo '?')"
  what="$(git -C "$dir" log -1 --format='%s' 2>/dev/null || true)"
  [ -n "$what" ] || what="$(cat "$dir/.despliegue" 2>/dev/null || true)"
  echo "$when  ${what:-commit $(basename "$dir")}"
}

# Deja en deploys/ solo la carpeta nueva (o activa) y la anterior, rescatando antes lo que tuvieran
# las que se borran, y escribe deploys/LEEME.txt.
enhance_ordenar_despliegues() {
  local deploys="$1" shared="$2" keep_new="$3" keep_prev d n
  keep_prev="$(enhance_activo "$deploys")"
  [ "$keep_prev" = "$keep_new" ] && keep_prev=""
  if [ -z "$keep_prev" ]; then
    while IFS= read -r d; do
      [ -n "$d" ] || continue
      n="$(basename "$d")"; [ "$n" != "$keep_new" ] && keep_prev="$n" && break
    done <<LISTA
$(enhance_carpetas "$deploys")
LISTA
  fi
  while IFS= read -r d; do
    [ -n "$d" ] || continue
    n="$(basename "$d")"
    if [ "$n" = "$keep_new" ] || [ "$n" = "$keep_prev" ]; then continue; fi
    enhance_rescatar "$d" "$shared"
    if [ -f "$d/src/config.php" ] && [ ! -L "$d/src/config.php" ]; then
      mkdir -p "$shared/respaldos"; cp -p "$d/src/config.php" "$shared/respaldos/config.php.$n"; chmod 600 "$shared/respaldos/config.php.$n"
    fi
    rm -rf "${d:?}"
    echo "  carpeta vieja borrada (antes se rescató lo que tenía): $n"
  done <<LISTA
$(enhance_carpetas "$deploys")
LISTA

  {
    echo "Despliegues de ClientFence (lo escribe cada despliegue; no hace falta tocar esta carpeta)"
    echo
    echo "$keep_new  <- ESTE ES EL NUEVO / ACTIVO"
    echo "    $(enhance_describe "$deploys/$keep_new")"
    if [ -n "$keep_prev" ] && [ -d "$deploys/$keep_prev" ]; then
      echo "$keep_prev  <- el anterior (se guarda para volver atrás; el próximo despliegue lo borra)"
      echo "    $(enhance_describe "$deploys/$keep_prev")"
    fi
    echo
    echo "Lo que ClientFence guarda (configuración, logos, archivos, ajustes de temas) NO está aquí:"
    echo "está en $shared"
    echo "Las carpetas de despliegue se pueden borrar sin perder nada; los despliegues lo hacen solos."
  } > "$deploys/LEEME.txt"
  echo "  deploys/LEEME.txt actualizado"
}

# Pide al propio sitio cada archivo de clientfence-compartido/public-uploads y dice si lo entrega.
enhance_comprobar_publicos() {
  local shared="$1" url f code ok=0 bad=0
  url="$(php -r '$c = require $argv[1]; $u = rtrim((string) ($c["url"] ?? ""), "/"); echo $u === "" ? "" : ((empty($c["security"]["force_https"]) ? "http://" : "https://") . preg_replace("#^https?://#", "", $u));' "$shared/config.php" 2>/dev/null || true)"
  [ -n "$url" ] || { echo "  (no pude leer la dirección del sitio en config.php)"; return 0; }
  while IFS= read -r f; do
    [ -n "$f" ] || continue
    case "$f" in */index.html|*/.htaccess) continue ;; esac
    code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 "$url/public/uploads/$f" || echo 000)"
    if [ "$code" = 200 ]; then ok=$((ok + 1)); else bad=$((bad + 1)); echo "  NO se ve ($code): $url/public/uploads/$f"; fi
  done <<LISTA
$(cd "$shared/public-uploads" 2>/dev/null && find . -type f | sed 's#^\./##')
LISTA
  echo "  Archivos públicos que el sitio entrega bien: $ok. Con problema: $bad."
}
# --- fin enhance-lib ---

# ---------------------------------------------------------------- 1. El sitio y el despliegue activo
step "1. Buscando el sitio"
SITE="${1:-}"
if [ -z "$SITE" ]; then
  # Sin "< <(...)": algunas consolas de Enhance no tienen /dev/fd.
  found=""
  for base in "$PWD" "$HOME" /var/www; do
    [ -d "$base" ] || continue
    dirs="$(find "$base" -maxdepth 3 -type d -name deploys 2>/dev/null || true)"
    while IFS= read -r d; do
      [ -n "$d" ] || continue
      ls "$d"/*/src/cron.php >/dev/null 2>&1 && found="$found$(cd "$(dirname "$d")" && pwd -P)
"
    done <<LISTA
$dirs
LISTA
  done
  found="$(printf '%s' "$found" | sort -u | sed '/^$/d')"
  [ -n "$found" ] || fail "no encontré ninguna carpeta deploys/ con ClientFence. Indica la carpeta del sitio al final del comando."
  if [ "$(printf '%s\n' "$found" | wc -l)" -gt 1 ]; then
    printf '  %s\n' $found >&2
    fail "encontré más de un sitio (arriba). Repite el comando agregando al final un espacio, un guion, otro espacio y la carpeta correcta."
  fi
  SITE="$found"
fi
SITE="$(cd "$SITE" && pwd -P)" || fail "no existe la carpeta $1"
DEPLOYS="$SITE/deploys"
[ -d "$DEPLOYS" ] || fail "$SITE no tiene carpeta deploys/"
echo "Sitio: $SITE"
active="$(enhance_activo "$DEPLOYS")"
[ -n "$active" ] && [ -d "$DEPLOYS/$active/src" ] || fail "no pude saber cuál es el despliegue activo (deploys/current)."
ACTIVE="$DEPLOYS/$active"
echo "Despliegue activo: $active"
OWNER="$(stat -c '%U:%G' "$ACTIVE/src")"
echo "Dueño de los archivos del sitio: $OWNER"
as_owner() {
  if [ "$(id -u)" -eq 0 ] && [ "$(id -un)" != "${OWNER%%:*}" ]; then runuser -u "${OWNER%%:*}" -- "$@"; else "$@"; fi
}

# ---------------------------------------------------------------- 2. Todo a clientfence-compartido
step "2. Juntando lo que ClientFence guardó en las carpetas de deploys/"
SHARED="$SITE/clientfence-compartido"
mkdir -p "$SHARED"
# Primero el despliegue activo, después los demás de más nuevo a más viejo: nada se pisa.
enhance_rescatar "$ACTIVE" "$SHARED"
while IFS= read -r d; do
  [ -n "$d" ] || continue
  [ "$d" = "$ACTIVE" ] && continue
  enhance_rescatar "$d" "$SHARED"
  echo "  revisada: $(basename "$d")"
done <<LISTA
$(enhance_carpetas "$DEPLOYS")
LISTA
[ -f "$SHARED/config.php" ] || fail "no encontré ningún config.php. No ejecutes el instalador."
old_data="$(php -r '$c = require $argv[1]; echo is_array($c) ? (string) ($c["path_data"] ?? "") : "";' "$SHARED/config.php")"
if [ -n "$old_data" ] && [ "$old_data" != "$SHARED/data" ]; then enhance_copy_missing "$old_data" "$SHARED/data"; fi
enhance_config "$SHARED" || fail "config.php no se pudo leer."
ENHANCE_ACTIVO=""
enhance_enlazar "$ACTIVE" "$SHARED"
if [ "$(id -u)" -eq 0 ]; then
  chown -R "$OWNER" "$SHARED"
  find "$ACTIVE" -maxdepth 5 -type l -user root -exec chown -h "$OWNER" {} + 2>/dev/null || true
fi
chmod 750 "$SHARED"
echo "Listo: el despliegue activo usa $SHARED"

# ---------------------------------------------------------------- 3. Instalador
step "3. Instalador"
if [ -d "$ACTIVE/src/install" ]; then rm -rf "$ACTIVE/src/install"; echo "Carpeta install borrada."; else echo "No hay carpeta install: bien."; fi

# ---------------------------------------------------------------- 4. Cron
step "4. Cron"
enhance_cron "$SHARED"
if [ "$(id -u)" -eq 0 ]; then chown "$OWNER" "$SHARED/cron.sh"; fi
echo "Ejecutando el cron una vez para comprobarlo..."
if as_owner bash "$SHARED/cron.sh" > /tmp/clientfence-cron-prueba.txt 2>&1; then
  rm -f /tmp/clientfence-cron-prueba.txt
  echo "El cron corrió bien."
else
  tail -20 /tmp/clientfence-cron-prueba.txt
  fail "el cron falló (arriba está el error)."
fi

# ---------------------------------------------------------------- 5. Carpetas de deploys/
step "5. Ordenando deploys/ (quedan el activo y el anterior)"
enhance_ordenar_despliegues "$DEPLOYS" "$SHARED" "$active"
if [ "$(id -u)" -eq 0 ]; then chown -R "$OWNER" "$SHARED"; chown "$OWNER" "$DEPLOYS/LEEME.txt"; fi

# ---------------------------------------------------------------- 6. Lo que el sitio muestra
step "6. Comprobando que el sitio entrega los logos y el color"
enhance_comprobar_publicos "$SHARED"

# ---------------------------------------------------------------- 7. Resumen
step "7. Resumen"
logos="$({ find "$SHARED/public-uploads" -type f \( -name '*.png' -o -name '*.svg' -o -name '*.css' -o -name '*.ico' \) 2>/dev/null || true; } | wc -l || true)"
temas="$({ find "$SHARED/themes" -name settings_data.json -type f 2>/dev/null || true; } | wc -l || true)"
echo "Logos, ícono y color de marca guardados: $logos archivo(s)."
echo "Ajustes de temas guardados: $temas."
if [ "$logos" -eq 0 ]; then
  echo "  No quedaba ningún logo en el servidor: súbelos de nuevo en el admin; desde ahora se conservan."
fi
echo
echo "Cron de Enhance (si ya lo pusiste, no cambia): bash $SHARED/cron.sh"
echo "En deploys/LEEME.txt queda escrito qué es cada carpeta."
echo "Todo listo."
