#!/usr/bin/env bash
# Deja deploys/ ordenado: solo el despliegue nuevo (o activo) y el anterior, y un LEEME.txt que dice
# en palabras qué es cada carpeta. Lo usan tools/enhance-compartido.sh (en cada despliegue) y
# tools/reparar-enhance.sh. Antes de borrar una carpeta guarda su config.php propio (si tenía) en
# clientfence-compartido/respaldos/ y junta sus archivos subidos con los compartidos.
#
# Uso: enhance_ordenar_despliegues <deploys> <shared> <carpeta-nueva-o-activa>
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
