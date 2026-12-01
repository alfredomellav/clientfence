# Tema «Datandes» del área de clientes

El tema vive en `src/themes/datandes` y **extiende Palisade** (`"extends": "palisade"` en su
`manifest.json`). Solo contiene lo propio de Datandes; todo lo demás (plantillas, JavaScript, iconos,
página de ajustes) se toma de Palisade. Así, al actualizar ClientFence, el tema sigue funcionando sin
copiar nada.

## Qué incluye

| Archivo | Para qué |
|---|---|
| `manifest.json` | Nombre, descripción y `extends: palisade`. |
| `html/partials/head.html.twig` | El `<head>` de Palisade más la hoja de estilos `datandes.css` y el favicon de Datandes cuando la empresa no tiene uno cargado. |
| `html/partial_company_logo.html.twig` | El logo de la empresa (Ajustes → Empresa) y, si no hay ninguno cargado, el logo de Datandes que viene con el tema (claro u oscuro según el fondo). |
| `assets/datandes.css` | Colores (azul `#0b5fff`, azul oscuro `#083a9a`, fondo nocturno `#050e21`, papel `#f7f9fc`, textos `#35465e` / `#5b6b83`), menú lateral y panel de inicio de sesión en azul nocturno, botones planos, y las tipografías Plus Jakarta Sans (títulos) y Source Sans 3 (texto). |
| `assets/fonts/*.woff2` | Las mismas fuentes que usa datandes.cl (licencia SIL OFL, copia en `plus-jakarta-sans-OFL.txt`). |
| `assets/img/` | `datandes-logo.svg`, `datandes-logo-dark.svg`, `datandes-isotipo.svg`, `favicon.svg`. |
| `config/settings_data.json.example` | Ajustes iniciales del tema, preajuste «Datandes»: enlace al sitio en el menú, textos del pie y títulos de enlaces en español. La página de ajustes es la de Palisade. |

## Cómo activarlo

1. En el área de administración: **Ajustes → Temas** (`/extension/settings/theme`). En la tabla
   «Client Area Themes» aparece **Datandes**; pulsa **Set as default** (o el botón de activar) en su fila.
   Equivale a la llamada a la API de administración `theme/select` con `code=datandes`, que guarda el
   parámetro `theme` del sistema.
2. En la misma fila, **Settings** abre los ajustes del tema (el formulario de Palisade con los valores
   del preajuste «Datandes»). Ahí se cambian enlaces del menú, textos del pie, color claro/oscuro, etc.
3. En **Ajustes → Empresa** sube el logo y el favicon de la empresa si quieres otros distintos a los que
   trae el tema; si están vacíos, el tema usa los de Datandes.
4. El idioma del área de clientes se define en **Ajustes → Idioma** (`i18n.locale`): usa `es_ES`, que es
   el español disponible en ClientFence (no hay `es_CL`). Las traducciones de las plantillas vienen de
   `src/locale/es_ES` y `src/themes/palisade/locale/es_ES`.

Si se vuelve a Palisade, nada se pierde: los ajustes de cada tema se guardan por separado.

## Cómo funciona la herencia (cambio en el núcleo)

Para que un tema pueda extender a otro sin copiarlo, esta rama añade soporte de `extends` en tres puntos:

- `ClientFence\Twig\TwigLoader`: busca las plantillas primero en el tema hijo y después en el padre
  (`TwigLoader::themeChain()`), incluidos los iconos SVG (`@symbol`).
- Filtro `asset_url` y función `svg_sprite()` (`ClientFenceExtension`): si el tema hijo no tiene el
  archivo pedido, la URL apunta al archivo del tema padre. Por eso `datandes.css` se sirve desde
  `themes/datandes/assets/` y `palisade.css` o `palisade.js` desde `themes/palisade/assets/build/`.
- `Mod\Theme\Model\Theme::getSettingsPageHtml()`: si el hijo no tiene `config/settings.html.twig`, usa el
  del padre (`Theme::parentOf()` lee el `extends` del manifiesto).

El servicio de temas (`Mod\Theme\Service::buildThemeConfig()`) ya conocía `extends` para las rutas de
plantillas; esta rama lo hace efectivo en el cargador real.

## Mantenimiento

- `head.html.twig` es una copia del de Palisade con dos líneas más. El test
  `tests/Unit/Themes/DatandesThemeTest.php` comprueba que todas las líneas del head de Palisade sigan
  presentes en el de Datandes: si una actualización de ClientFence cambia el head de Palisade, el test
  avisa y hay que copiar el cambio.
- Los assets de Palisade (`assets/build/`) los genera `npm run build` en `src/themes/palisade` (o la
  imagen Docker de release); el tema Datandes no necesita compilación.
- Pruebas: `src/vendor/bin/pest --test-directory ../tests --configuration phpunit.xml.dist
  tests/Unit/Themes/DatandesThemeTest.php tests/Unit/Box/TwigLoaderTest.php
  tests/Unit/ClientFence/Twig/Extension/ClientFenceExtensionTest.php`.
