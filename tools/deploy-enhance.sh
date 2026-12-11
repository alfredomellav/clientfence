#!/usr/bin/env bash
# Script de compilación para el despliegue desde Git en Enhance (clientes.datandes.cl).
# Reproduce lo que hace el Dockerfile para armar una release, pero sobre el mismo árbol:
# dependencias PHP en src/vendor, assets del núcleo y de los temas, y el autoload optimizado.
# Enhance lo ejecuta desde la raíz del repositorio; la carpeta a publicar es `src`.
# Uso: bash tools/deploy-enhance.sh
set -euo pipefail
cd "$(dirname "$0")/.."

echo "== PHP y extensiones"
php -v | head -1
for ext in curl intl mbstring pdo_mysql zip gd; do  # bz2 no se usa en el código
  php -m | grep -qi "^${ext}$" || echo "AVISO: falta la extensión PHP ${ext}"
done

echo "== Dependencias PHP (src/vendor)"
# COMPOSER_DISCARD_CHANGES: el compresor de symfony/intl modifica archivos de vendor tras instalar; sin esto,
# la segunda compilación se niega a actualizar paquetes "con cambios sin confirmar".
# --no-scripts: Composer lanza sus scripts con proc_open, que está deshabilitado en el PHP del sitio
# (disable_functions, alerta de funciones peligrosas). El único script (comprimir symfony/intl) se corre
# aquí con PHP directo, que no lo necesita.
COMPOSER_DISCARD_CHANGES=true COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress --no-scripts
php src/vendor/symfony/intl/Resources/bin/compress || echo "AVISO: no se pudieron comprimir los datos de symfony/intl (el sitio funciona igual)"

echo "== Assets del núcleo y del tema de administración"
# npm ci sin NODE_ENV: las herramientas de compilación son devDependencies.
CYPRESS_INSTALL_BINARY=0 npm ci --no-audit --no-fund
NODE_ENV=production npm run build-core
NODE_ENV=production npm run build-admin_default

echo "== Assets del tema Palisade (del que hereda el tema Datandes)"
( cd src/themes/palisade && npm ci --no-audit --no-fund && NODE_ENV=production npm run build )
cp src/themes/palisade/assets/src/fonts/*OFL.txt src/themes/palisade/assets/build/css/ 2>/dev/null || true

echo "== Herramientas de compilación fuera (el sitio no las usa; la versión oficial tampoco las trae)"
# Unos 330 MB por despliegue; la de Palisade además quedaba dentro de la carpeta pública (src).
rm -rf node_modules src/themes/palisade/node_modules

echo "== Versión de assets del tema de administración"
cat src/themes/admin_default/assets/clientfence/clientfence-admin.css \
    src/themes/admin_default/assets/clientfence/clientfence-admin.js \
    src/themes/admin_default/assets/clientfence/clientfence-passkeys.js \
    src/themes/admin_default/assets/build/js/clientfence.js \
    src/themes/admin_default/assets/build/css/vendor.css \
    src/themes/admin_default/assets/build/css/vendor.rtl.css \
    src/themes/admin_default/assets/build/css/clientfence.css \
  | sha256sum | cut -c1-12 > src/themes/admin_default/html_custom/partial_clientfence_asset_version.html.twig

echo "== Manifiesto de archivos"
php tools/build-pack-manifest.php src

echo "== Versión y lista de archivos (como la versión oficial)"
php tools/enhance-release-files.php src

echo "== Configuración y datos que sobreviven a cada despliegue"
# Enhance despliega cada commit en una carpeta nueva: config.php y data/ deben vivir fuera de ella.
# Si no encuentra la configuración, este paso termina con error y el despliegue no se publica.
bash tools/enhance-compartido.sh

echo "== Listo. Carpeta a publicar: src"
