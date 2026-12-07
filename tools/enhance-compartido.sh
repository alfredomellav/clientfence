#!/usr/bin/env bash
# Configuración y datos de ClientFence que sobreviven a cada despliegue de Enhance.
#
# Enhance despliega cada commit en una carpeta nueva (<sitio>/deploys/<commit>/) y cambia
# deploys/current para que apunte a ella. Sin este paso, la carpeta nueva no tiene config.php ni
# data/ (logo, archivos subidos, registros), y el sitio queda sin configuración.
#
# Este script deja config.php y data/ en <sitio>/clientfence-compartido/, fuera de deploys/, y en la
# carpeta del despliegue pone accesos directos (enlaces) a ellos. La primera vez copia la
# configuración y los datos del despliegue anterior. Nunca borra nada fuera de este despliegue.
#
# Si el despliegue no es nuevo y no encuentra la configuración, termina con error: Enhance no debe
# publicar un sitio sin configuración.
#
# Uso: bash tools/enhance-compartido.sh   (lo llama tools/deploy-enhance.sh al final)
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd -P)"
SELF="$(basename "$ROOT")"
DEPLOYS="$(dirname "$ROOT")"

echo "== Configuración compartida"
echo "Carpeta de este despliegue: $ROOT"

if [ "$(basename "$DEPLOYS")" != "deploys" ]; then
  # No es el formato de Enhance (por ejemplo, una instalación de prueba o local).
  if [ -f "$ROOT/src/config.php" ] || [ "${CLIENTFENCE_INSTALACION_NUEVA:-}" = "1" ]; then
    echo "No está dentro de una carpeta deploys/: no se comparte nada."
    exit 0
  fi
  echo "ERROR: este despliegue no está en <sitio>/deploys/<commit>/ y no tiene src/config.php." >&2
  echo "Se detiene para no publicar un sitio sin configuración." >&2
  echo "Si es una instalación nueva, vuelve a desplegar con CLIENTFENCE_INSTALACION_NUEVA=1." >&2
  exit 1
fi

SITE="$(dirname "$DEPLOYS")"
SHARED="$SITE/clientfence-compartido"
echo "Carpeta compartida: $SHARED"
mkdir -p "$SHARED/data/cache" "$SHARED/data/log" "$SHARED/data/uploads"
chmod 750 "$SHARED"
# Los archivos de protección de data/ que vienen con ClientFence (.htaccess, index.html), sin pisar nada.
[ ! -d "$ROOT/src/data" ] || [ -L "$ROOT/src/data" ] || ( cd "$ROOT/src/data" && find . -type f \( -name '.htaccess' -o -name 'index.html' -o -name '.gitkeep' \) -print0 \
    | while IFS= read -r -d '' f; do [ -e "$SHARED/data/$f" ] || cp "$f" "$SHARED/data/$f"; done )

# El despliegue que estaba activo antes de este: el destino de deploys/current, o si no, el más
# reciente que tenga config.php propio.
previous=""
if [ -e "$DEPLOYS/current" ]; then
  if [ -L "$DEPLOYS/current" ]; then
    target="$(readlink "$DEPLOYS/current")"
  else
    target="$(tr -d '[:space:]' < "$DEPLOYS/current" || true)"
  fi
  target="$(basename "${target%/}")"
  if [ -n "$target" ] && [ "$target" != "$SELF" ] && [ -f "$DEPLOYS/$target/src/config.php" ]; then
    previous="$DEPLOYS/$target"
  fi
fi
if [ -z "$previous" ]; then
  while IFS= read -r dir; do
    dir="${dir%/}"
    [ -n "$dir" ] || continue
    [ -L "$dir" ] && continue
    [ "$(basename "$dir")" = "$SELF" ] && continue
    if [ -f "$dir/src/config.php" ] && [ ! -L "$dir/src/config.php" ]; then previous="$dir"; break; fi
  done <<LISTA
$(ls -1dt "$DEPLOYS"/*/ 2>/dev/null || true)
LISTA
fi
[ -n "$previous" ] && echo "Despliegue anterior: $previous"

if [ ! -f "$SHARED/config.php" ] && [ -n "$previous" ]; then
  echo "Primera vez: se copian config.php y data/ del despliegue anterior a la carpeta compartida."
  # La carpeta de datos que usaba ese config.php (el instalador guarda su ruta completa).
  old_data="$(php -r '$c = require $argv[1]; echo is_array($c) ? (string) ($c["path_data"] ?? "") : "";' "$previous/src/config.php")"
  if [ -n "$old_data" ] && [ -d "$old_data" ]; then
    cp -a "$old_data/." "$SHARED/data/"
    echo "  datos copiados desde $old_data"
  fi
  # Los archivos subidos van siempre a src/data/uploads de la carpeta del despliegue.
  if [ -d "$previous/src/data/uploads" ]; then
    ( cd "$previous/src/data/uploads" && find . -type f -print0 \
        | while IFS= read -r -d '' f; do
            [ -e "$SHARED/data/uploads/$f" ] || { mkdir -p "$(dirname "$SHARED/data/uploads/$f")"; cp -p "$f" "$SHARED/data/uploads/$f"; }
          done )
    echo "  archivos subidos copiados desde $previous/src/data/uploads"
  fi
  cp -p "$previous/src/config.php" "$SHARED/config.php"
  chmod 640 "$SHARED/config.php"
  echo "  config.php copiado"
fi

if [ ! -f "$SHARED/config.php" ]; then
  other="$(find "$DEPLOYS" -mindepth 1 -maxdepth 1 -type d ! -name "$SELF" | head -1)"
  if [ -n "$other" ] && [ "${CLIENTFENCE_INSTALACION_NUEVA:-}" != "1" ]; then
    echo "ERROR: hay despliegues anteriores pero no encontré ningún config.php." >&2
    echo "Se detiene para no publicar un sitio sin configuración. No ejecutes el instalador." >&2
    exit 1
  fi
  echo "Instalación nueva: el instalador escribirá config.php en la carpeta compartida."
fi

if [ -f "$SHARED/config.php" ]; then
  # La carpeta de datos y la caché de plantillas, siempre en la carpeta compartida.
  php -r '
    $file = $argv[1]; $data = $argv[2];
    $c = require $file;
    if (!is_array($c)) { fwrite(STDERR, "config.php no es válido\n"); exit(1); }
    if (($c["path_data"] ?? null) === $data && ($c["twig"]["cache"] ?? null) === $data . "/cache") { exit(0); }
    $c["path_data"] = $data;
    $c["twig"]["cache"] = $data . "/cache";
    $tmp = $file . ".nuevo";
    file_put_contents($tmp, "<?php\nreturn " . var_export($c, true) . ";\n");
    chmod($tmp, 0640);
    rename($tmp, $file);
    echo "  config.php apunta ahora a los datos compartidos\n";
  ' "$SHARED/config.php" "$SHARED/data"
fi

# En este despliegue: accesos directos a la configuración y los datos compartidos.
if [ -d "$ROOT/src/data" ] && [ ! -L "$ROOT/src/data" ]; then
  rm -rf "$ROOT/src/data"
fi
ln -sfn "$SHARED/data" "$ROOT/src/data"
if [ -e "$ROOT/src/config.php" ] && [ ! -L "$ROOT/src/config.php" ]; then
  rm -f "$ROOT/src/config.php"
fi
ln -sfn "$SHARED/config.php" "$ROOT/src/config.php"

if [ -f "$SHARED/config.php" ]; then
  rm -rf "$ROOT/src/install"
  echo "Carpeta install eliminada de este despliegue (ClientFence ya está instalado)."
fi

# Una descripción legible de este despliegue, para LEEME.txt (Enhance no deja la historia de git).
git -C "$ROOT" log -1 --format='%s' > "$ROOT/.despliegue" 2>/dev/null || rm -f "$ROOT/.despliegue"

if [ -f "$SHARED/config.php" ]; then
  echo "Ordenando deploys/ (quedan este despliegue y el anterior):"
  # shellcheck source=tools/enhance-despliegues.sh
  . "$ROOT/tools/enhance-despliegues.sh"
  enhance_ordenar_despliegues "$DEPLOYS" "$SHARED" "$SELF"
fi

echo "Configuración compartida lista. Este despliegue ($SELF) queda activo cuando Enhance lo publique."
# El cron de Enhance ejecuta siempre clientfence-compartido/cron.sh, que busca el despliegue activo.
if [ ! -f "$SHARED/cron.sh" ]; then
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
fi
echo "Cron de Enhance (no cambia entre despliegues): bash $SHARED/cron.sh"
