#!/usr/bin/env bash
# Ordena una instalación de ClientFence desplegada desde Git en Enhance (clientes.datandes.cl).
#
# Qué hace (no borra nada fuera de la carpeta del despliegue activo, y no toca la base de datos):
#   1. Encuentra el sitio (la carpeta que contiene deploys/) y el despliegue activo.
#   2. Deja config.php y data/ en <sitio>/clientfence-compartido/, con el dueño y los permisos que ya
#      tenían, y pone accesos directos en el despliegue activo. Así ningún despliegue los vuelve a perder.
#   3. Borra la carpeta install del despliegue activo.
#   4. Crea <sitio>/clientfence-compartido/cron.sh, que siempre ejecuta el cron del despliegue activo,
#      y lo ejecuta una vez para comprobarlo.
#   5. Dice qué carpetas viejas de deploys/ se pueden borrar y qué poner en el cron de Enhance.
#
# Uso, en la consola del servidor:
#   bash -c "$(curl -fsSL https://raw.githubusercontent.com/alfredomellav/clientfence/claude/datandes/tools/reparar-enhance.sh)"
# o, si hay más de un sitio con despliegues, indicando la carpeta del sitio al final:
#   bash -c "$(curl -fsSL https://raw.githubusercontent.com/alfredomellav/clientfence/claude/datandes/tools/reparar-enhance.sh)" - /var/www/<carpeta-del-sitio>
set -euo pipefail

fail() { echo; echo "ERROR: $*" >&2; echo "No se cambió nada más. Copia todo este texto y mándaselo a Claude." >&2; exit 1; }
step() { echo; echo "== $*"; }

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
  candidates=()
  while IFS= read -r d; do [ -n "$d" ] && candidates+=("$d"); done <<LISTA
$found
LISTA
  [ "${#candidates[@]}" -eq 0 ] && fail "no encontré ninguna carpeta deploys/ con ClientFence. Indica la carpeta del sitio al final del comando."
  if [ "${#candidates[@]}" -gt 1 ]; then
    printf '  %s\n' "${candidates[@]}" >&2
    fail "encontré más de un sitio (arriba). Repite el comando agregando al final un espacio, un guion, otro espacio y la carpeta correcta."
  fi
  SITE="${candidates[0]}"
fi
SITE="$(cd "$SITE" && pwd -P)" || fail "no existe la carpeta $1"
DEPLOYS="$SITE/deploys"
[ -d "$DEPLOYS" ] || fail "$SITE no tiene carpeta deploys/"
echo "Sitio: $SITE"

active=""
if [ -L "$DEPLOYS/current" ]; then
  active="$(basename "$(readlink "$DEPLOYS/current")")"
elif [ -f "$DEPLOYS/current" ]; then
  active="$(basename "$(tr -d '[:space:]' < "$DEPLOYS/current")")"
fi
[ -n "$active" ] && [ -d "$DEPLOYS/$active/src" ] || fail "no pude saber cuál es el despliegue activo (deploys/current)."
ACTIVE="$DEPLOYS/$active"
echo "Despliegue activo: $active"

OWNER="$(stat -c '%U:%G' "$ACTIVE/src")"
echo "Dueño de los archivos del sitio: $OWNER"
as_owner() {
  if [ "$(id -u)" -eq 0 ] && [ "$(id -un)" != "${OWNER%%:*}" ]; then
    runuser -u "${OWNER%%:*}" -- "$@"
  else
    "$@"
  fi
}

# ---------------------------------------------------------------- 2. Configuración y datos compartidos
step "2. Configuración y datos fuera de deploys/"
SHARED="$SITE/clientfence-compartido"
if [ -f "$SHARED/config.php" ]; then
  echo "Ya existe $SHARED/config.php: se usa ese."
else
  # El config.php de verdad: el del despliegue activo si es un archivo propio; si no, el más reciente.
  source_config=""
  if [ -f "$ACTIVE/src/config.php" ] && [ ! -L "$ACTIVE/src/config.php" ]; then
    source_config="$ACTIVE/src/config.php"
  else
    while IFS= read -r dir; do
      dir="${dir%/}"; [ -L "$dir" ] && continue
      if [ -f "$dir/src/config.php" ] && [ ! -L "$dir/src/config.php" ]; then source_config="$dir/src/config.php"; break; fi
    done <<LISTA
$(ls -1dt "$DEPLOYS"/*/ 2>/dev/null || true)
LISTA
  fi
  [ -n "$source_config" ] || fail "no encontré ningún config.php en deploys/. No ejecutes el instalador."
  echo "Configuración encontrada en: $source_config"

  mkdir -p "$SHARED/data/cache" "$SHARED/data/log" "$SHARED/data/uploads"
  old_data="$(php -r '$c = require $argv[1]; echo is_array($c) ? (string) ($c["path_data"] ?? "") : "";' "$source_config")"
  if [ -n "$old_data" ] && [ -d "$old_data" ] && [ "$(cd "$old_data" && pwd -P)" != "$(cd "$SHARED/data" && pwd -P)" ]; then
    cp -a "$old_data/." "$SHARED/data/"
    echo "Datos copiados desde: $old_data"
  fi
  # Los archivos subidos quedan en src/data/uploads de cada despliegue: se juntan todos, sin pisar.
  while IFS= read -r up; do
    [ -n "$up" ] || continue
    ( cd "$up" && find . -type f -print0 | while IFS= read -r -d '' f; do
        [ -e "$SHARED/data/uploads/$f" ] || { mkdir -p "$(dirname "$SHARED/data/uploads/$f")"; cp -p "$f" "$SHARED/data/uploads/$f"; }
      done )
  done <<LISTA
$(find "$DEPLOYS" -mindepth 4 -maxdepth 4 -type d -path '*/src/data/uploads' 2>/dev/null || true)
LISTA
  # Protección de data/ que trae ClientFence.
  for f in .htaccess index.html cache/.gitkeep log/index.html uploads/index.html; do
    [ -e "$SHARED/data/$f" ] || [ ! -e "$ACTIVE/src/data/$f" ] || cp -p "$ACTIVE/src/data/$f" "$SHARED/data/$f" 2>/dev/null || true
  done
  cp -p "$source_config" "$SHARED/config.php"
  echo "config.php copiado (con sus permisos)."
fi

# path_data y la caché de plantillas, siempre en la carpeta compartida.
php -r '
  $file = $argv[1]; $data = $argv[2];
  $c = require $file;
  if (!is_array($c)) { fwrite(STDERR, "config.php no es válido\n"); exit(1); }
  if (($c["path_data"] ?? null) === $data && ($c["twig"]["cache"] ?? null) === $data . "/cache") { exit(0); }
  $mode = fileperms($file) & 0777;
  $c["path_data"] = $data;
  $c["twig"]["cache"] = $data . "/cache";
  $tmp = $file . ".nuevo";
  file_put_contents($tmp, "<?php\nreturn " . var_export($c, true) . ";\n");
  chmod($tmp, $mode);
  rename($tmp, $file);
  echo "config.php apunta ahora a los datos compartidos.\n";
' "$SHARED/config.php" "$SHARED/data" || fail "config.php no se pudo leer."

# Dueño: el mismo que los archivos del sitio (si esto corre como root).
if [ "$(id -u)" -eq 0 ]; then chown -R "$OWNER" "$SHARED"; fi
chmod 750 "$SHARED"

# Accesos directos en el despliegue activo. El archivo propio se guarda aparte, no se borra.
if [ -f "$ACTIVE/src/config.php" ] && [ ! -L "$ACTIVE/src/config.php" ]; then
  mv "$ACTIVE/src/config.php" "$SHARED/config.php.respaldo-$active"
  echo "El config.php que tenía el despliegue activo quedó respaldado en $SHARED/config.php.respaldo-$active"
fi
ln -sfn "$SHARED/config.php" "$ACTIVE/src/config.php"
if [ -d "$ACTIVE/src/data" ] && [ ! -L "$ACTIVE/src/data" ]; then
  mv "$ACTIVE/src/data" "$SHARED/data-respaldo-$active"
fi
ln -sfn "$SHARED/data" "$ACTIVE/src/data"
if [ "$(id -u)" -eq 0 ]; then chown -h "$OWNER" "$ACTIVE/src/config.php" "$ACTIVE/src/data"; fi
echo "Listo: el despliegue activo usa $SHARED"

# ---------------------------------------------------------------- 3. Instalador
step "3. Instalador"
if [ -d "$ACTIVE/src/install" ]; then rm -rf "$ACTIVE/src/install"; echo "Carpeta install borrada."; else echo "No hay carpeta install: bien."; fi

# ---------------------------------------------------------------- 4. Cron
step "4. Cron"
cat > "$SHARED/cron.sh" <<'CRON'
#!/usr/bin/env bash
# Ejecuta el cron de ClientFence en el despliegue activo de Enhance (deploys/current), sea cual sea.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd -P)"
deploys="$(dirname "$here")/deploys"
if [ -L "$deploys/current" ]; then active="$(basename "$(readlink "$deploys/current")")"; else active="$(tr -d '[:space:]' < "$deploys/current")"; fi
cd "$deploys/$active/src"
exec php cron.php
CRON
chmod 750 "$SHARED/cron.sh"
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
# Las mismas funciones que tools/enhance-despliegues.sh, incluidas aquí para no descargar nada más.
enhance_describe() {
  local dir="$1" when what
  when="$(date -r "$dir" '+%Y-%m-%d %H:%M' 2>/dev/null || echo '?')"
  what="$(git -C "$dir" log -1 --format='%s' 2>/dev/null || true)"
  [ -n "$what" ] || what="$(cat "$dir/.despliegue" 2>/dev/null || true)"
  echo "$when  ${what:-commit $(basename "$dir")}"
}

enhance_ordenar_despliegues() {
  local deploys="$1" shared="$2" keep_new="$3" keep_prev="" d n
  if [ -L "$deploys/current" ]; then keep_prev="$(basename "$(readlink "$deploys/current")")"
  elif [ -f "$deploys/current" ]; then keep_prev="$(basename "$(tr -d '[:space:]' < "$deploys/current")")"; fi
  [ "$keep_prev" = "$keep_new" ] && keep_prev=""
  if [ -z "$keep_prev" ]; then
    # El activo es el nuevo: se conserva también el más reciente de los otros, para volver atrás.
    for d in $(ls -1dt "$deploys"/*/ 2>/dev/null); do
      d="${d%/}"; [ -L "$d" ] && continue   # deploys/current es un acceso directo, no una carpeta
      n="$(basename "$d")"; [ "$n" != "$keep_new" ] && keep_prev="$n" && break
    done
  fi
  mkdir -p "$shared/respaldos"
  for d in "$deploys"/*/; do
    d="${d%/}"; n="$(basename "$d")"
    [ -L "$d" ] && continue   # nunca deploys/current ni otro acceso directo
    if [ "$n" = "$keep_new" ] || [ "$n" = "$keep_prev" ]; then continue; fi
    [ -d "$d/src" ] || continue   # solo carpetas de despliegue de ClientFence
    if [ -f "$d/src/config.php" ] && [ ! -L "$d/src/config.php" ]; then
      cp -p "$d/src/config.php" "$shared/respaldos/config.php.$n"
    fi
    if [ -d "$d/src/data/uploads" ] && [ ! -L "$d/src/data" ]; then
      ( cd "$d/src/data/uploads" && find . -type f -print0 | while IFS= read -r -d '' f; do
          [ -e "$shared/data/uploads/$f" ] || { mkdir -p "$(dirname "$shared/data/uploads/$f")"; cp -p "$f" "$shared/data/uploads/$f"; }
        done )
    fi
    rm -rf "$d"
    echo "  carpeta vieja borrada: $n"
  done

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
    echo "La configuración y los datos NO están aquí: están en $shared"
    echo "Las carpetas de despliegue se pueden borrar sin perder nada; los despliegues lo hacen solos."
  } > "$deploys/LEEME.txt"
  echo "  deploys/LEEME.txt actualizado"
}

enhance_ordenar_despliegues "$DEPLOYS" "$SHARED" "$active"
if [ "$(id -u)" -eq 0 ]; then chown -R "$OWNER" "$SHARED"; chown "$OWNER" "$DEPLOYS/LEEME.txt"; fi

# ---------------------------------------------------------------- 6. Resumen
step "6. Resumen"
echo "Todo listo. Lo único que falta, en Enhance:"
echo
echo "  Tareas programadas (cron) del sitio: deja UNA sola tarea, cada 5 minutos, con este comando:"
echo "       bash $SHARED/cron.sh"
echo "  y borra cualquier otra tarea de cron de ClientFence que hubiera."
echo
echo "En deploys/LEEME.txt queda escrito qué es cada carpeta."
