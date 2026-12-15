#!/usr/bin/env bash
# Limpieza de despliegues viejos de Enhance para TODO el servidor (se instala en scl2 como tarea diaria).
#
# Enhance despliega cada commit en <sitio>/deploys/<commit>/ y nunca borra las carpetas anteriores:
# cada push de un cliente deja una copia completa del sitio. Esto deja en cada sitio solo:
#   - la carpeta activa (deploys/current),
#   - la más nueva de las demás (para volver atrás, o el despliegue que se está compilando),
# y no toca carpetas modificadas hace menos de 2 horas, sitios sin deploys/current, enlaces, archivos
# sueltos ni el sitio de ClientFence (que se limpia solo y rescata sus archivos antes).
#
# Uso: limpiar-despliegues            (solo muestra)
#      limpiar-despliegues --borrar   (borra)
set -euo pipefail

WWW="${WWW:-/var/www}"
MIN_EDAD_MIN="${MIN_EDAD_MIN:-120}"
borrar=0
[ "${1:-}" = "--borrar" ] && borrar=1

total=0
echo "== $(date '+%Y-%m-%d %H:%M') limpieza de despliegues en $WWW ($([ $borrar = 1 ] && echo borrando || echo solo mostrando))"
for dep in "$WWW"/*/deploys; do
  [ -d "$dep" ] || continue
  site="$(dirname "$dep")"
  if [ -d "$site/clientfence-compartido" ]; then echo "ClientFence, se limpia solo: $dep"; continue; fi
  if [ -L "$dep/current" ]; then act="$(basename "$(readlink "$dep/current")")"
  else echo "sin deploys/current, no se toca: $dep"; continue; fi
  [ -n "$act" ] && [ -d "$dep/$act" ] || { echo "deploys/current no apunta a una carpeta, no se toca: $dep"; continue; }
  prev=""
  for d in $(ls -1dt "$dep"/*/ 2>/dev/null); do
    d="${d%/}"; n="$(basename "$d")"
    [ -L "$d" ] && continue
    [ "$n" = "$act" ] && continue
    if [ -z "$prev" ]; then prev="$n"; continue; fi
    # Una carpeta tocada hace poco puede ser un despliegue en curso.
    [ -n "$(find "$d" -maxdepth 0 -mmin +"$MIN_EDAD_MIN" 2>/dev/null)" ] || { echo "reciente, se deja: $d"; continue; }
    mb=$(du -sm "$d" 2>/dev/null | cut -f1); mb=${mb:-0}; total=$((total + mb))
    if [ "$borrar" = 1 ]; then rm -rf "${d:?}" && echo "borrada $d ($mb MB)"
    else echo "se borraría $d ($mb MB)"; fi
  done
done
echo "TOTAL: $total MB"
df -h "$WWW" | tail -1 | awk '{print "Disco: " $3 " usados de " $2 " (" $5 ")"}'
