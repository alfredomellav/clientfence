#!/usr/bin/env bash
# Último paso de cada despliegue de Enhance (lo llama tools/deploy-enhance.sh).
#
# Enhance despliega cada commit en una carpeta nueva (<sitio>/deploys/<commit>/). Todo lo que
# ClientFence guarda mientras funciona (configuración, archivos subidos, logos y color de marca,
# ajustes de los temas, comprobantes, adjuntos y archivos de clientes) vive en
# <sitio>/clientfence-compartido/, y este paso pone en la carpeta nueva los accesos directos
# (ver tools/enhance-lib.sh). Después deja en deploys/ solo esta carpeta y la anterior, rescatando
# antes lo que tuvieran las que borra.
#
# Si el despliegue no es el primero y no encuentra la configuración, termina con error: Enhance no
# debe publicar un sitio sin configuración.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd -P)"
SELF="$(basename "$ROOT")"
DEPLOYS="$(dirname "$ROOT")"
# shellcheck source=tools/enhance-lib.sh
. "$ROOT/tools/enhance-lib.sh"

echo "== Archivos de ClientFence que sobreviven a cada despliegue"
echo "Carpeta de este despliegue: $ROOT"

if [ "$(basename "$DEPLOYS")" != "deploys" ]; then
  # No es el formato de Enhance (por ejemplo, una instalación de prueba o local).
  if [ -f "$ROOT/src/config.php" ] || [ "${CLIENTFENCE_INSTALACION_NUEVA:-}" = "1" ]; then
    echo "No está dentro de una carpeta deploys/: no se comparte nada."
    exit 0
  fi
  echo "ERROR: este despliegue no está en <sitio>/deploys/<commit>/ y no tiene src/config.php." >&2
  echo "Se detiene para no publicar un sitio sin configuración." >&2
  exit 1
fi

SITE="$(dirname "$DEPLOYS")"
SHARED="$SITE/clientfence-compartido"
echo "Carpeta compartida: $SHARED"
mkdir -p "$SHARED"
chmod 750 "$SHARED"

# Lo que hubiera quedado guardado en carpetas de despliegue (de la más nueva a la más vieja).
others=0
while IFS= read -r d; do
  [ -n "$d" ] || continue
  [ "$(basename "$d")" = "$SELF" ] && continue
  others=1
  enhance_rescatar "$d" "$SHARED"
done <<LISTA
$(enhance_carpetas "$DEPLOYS")
LISTA

if [ ! -f "$SHARED/config.php" ]; then
  if [ "$others" = 1 ] && [ "${CLIENTFENCE_INSTALACION_NUEVA:-}" != "1" ]; then
    echo "ERROR: hay despliegues anteriores pero no encontré ningún config.php." >&2
    echo "Se detiene para no publicar un sitio sin configuración. No ejecutes el instalador." >&2
    exit 1
  fi
  echo "Instalación nueva: el instalador escribirá config.php en la carpeta compartida."
else
  # La carpeta de datos que usaba config.php, si estaba en otro lado (el instalador guarda su ruta).
  old_data="$(php -r '$c = require $argv[1]; echo is_array($c) ? (string) ($c["path_data"] ?? "") : "";' "$SHARED/config.php")"
  if [ -n "$old_data" ] && [ "$old_data" != "$SHARED/data" ]; then enhance_copy_missing "$old_data" "$SHARED/data"; fi
  enhance_config "$SHARED"
fi

active="$(enhance_activo "$DEPLOYS")"
ENHANCE_ACTIVO=""
if [ -n "$active" ] && [ "$active" != "$SELF" ]; then ENHANCE_ACTIVO="$DEPLOYS/$active"; fi
enhance_enlazar "$ROOT" "$SHARED"
echo "Accesos directos a la carpeta compartida listos."

if [ -f "$SHARED/config.php" ]; then
  rm -rf "$ROOT/src/install"
  echo "Carpeta install eliminada de este despliegue (ClientFence ya está instalado)."
fi

# Una descripción legible de este despliegue, para LEEME.txt (Enhance no deja la historia de git).
git -C "$ROOT" log -1 --format='%s' > "$ROOT/.despliegue" 2>/dev/null || rm -f "$ROOT/.despliegue"

enhance_cron "$SHARED"
if [ -f "$SHARED/config.php" ]; then
  echo "Ordenando deploys/ (quedan este despliegue y el anterior):"
  enhance_ordenar_despliegues "$DEPLOYS" "$SHARED" "$SELF"
fi

# Plantillas compiladas: cada despliegue usa su propia carpeta cache/twig-<código> (TwigFactory). Las de
# despliegues que ya no se usan desde hace 3 días se borran; se vuelven a crear solas si hicieran falta.
if [ -d "$SHARED/data/cache" ]; then
  find "$SHARED/data/cache" -mindepth 1 -maxdepth 1 -type d -name 'twig-*' -mtime +3 -exec rm -rf {} + 2>/dev/null || true
fi

echo "Listo. Este despliegue ($SELF) queda activo cuando Enhance lo publique."
echo "Cron de Enhance (no cambia entre despliegues): bash $SHARED/cron.sh"
