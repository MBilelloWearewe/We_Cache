# Medios y fuentes (G8) — contrato de integración

Módulos puros de la optimización de medios y fuentes: **G8.1 imagen LCP (Divi
multi-view)**, **G8.2 lazyload**, **G8.3 dimensiones faltantes**, **G8.4 fuentes**
y **G8.5 preconnect/dns-prefetch**.

Todos reciben el HTML que se va a guardar y devuelven HTML. No leen opciones, no
consultan la base, no escriben archivos y no hacen red. Eso los hace testeables
sin WordPress (solo necesitan el HTML API) y triviales de cablear en el motor.

- Requisitos: PHP >= 8.0 (el plugin) y WordPress >= 6.2 (`WP_HTML_Tag_Processor`, D10).
- Namespace: `WeCache\Media` (PSR-4 desde `plugin/src/`).
- Todo el markup se lee y reescribe con `WP_HTML_Tag_Processor`. Nunca hay regex
  sobre markup. Las dos operaciones que el API no cubre (insertar `<link>` en
  `<head>` y borrar `<link>`) las hace `Html` por offset, validando cada tag con
  el propio API (`Html::insert_into_head()`, `Html::remove_tags()`).

## API pública

```php
use WeCache\Media\{Context, Settings, LcpImage, LazyLoad, ImageDimensions, Fonts, ResourceHints};

$settings = Settings::from_array( $option );            // array crudo -> tipado y saneado
$context  = Context::mobile( $assets_url, $home_host );  // o Context::desktop(), Context::from_device($dev)

$html = ( new LcpImage( $settings, $sources ) )->apply( $html, $context );
$html = ( new LazyLoad( $settings ) )->apply( $html, $context );
$html = ( new ImageDimensions( $settings, $resolver ) )->apply( $html, $context );
$html = ( new Fonts( $settings ) )->apply( $html, $context );
$html = ( new ResourceHints( $settings ) )->apply( $html, $context );
```

`$resolver` es `callable( string $url ): ?array{0:int,1:int}` (ancho, alto) y lo
inyecta quien integra: es la única pieza que sabe de attachments y de disco.

`$sources` es `callable( string $url ): array<int, array{url:string,width:int,height:int}>`
y devuelve **solo archivos que WordPress ya generó** para ese attachment (el
original más cada tamaño registrado, leídos de `wp_get_attachment_metadata()`).
Es opcional: sin él, `LcpImage` deja el `srcset`/`sizes` del tema tal como están.

### `srcset`/`sizes` del hero móvil y posición del `preload` (LCP)

**Un hero de Divi multi-view se guarda como un solo archivo** (G9 redespliegue).
Divi escribe las variantes por dispositivo en `data-et-multi-view` y las vuelve a
**aplicar con JavaScript después de cargar**. Si la página guardada promete otro
candidato, el navegador paga dos descargas —la que eligió el plugin y la que
impone el payload— y la que se pinta es la del payload. Medido en un sitio real
con SiteGround + Divi: hero
móvil con dos pedidos (768w y el original de 446 KB) y LCP 9,0 s, contra 7,0 s
antes de reescribirlo. Por eso, en la variante móvil de una imagen con payload:

- `src`: el archivo del payload para el dispositivo (`phone`), tal cual;
- `srcset` y `sizes`: se quitan (la página guardada no compite con el payload);
- el `preload` apunta a ese mismo archivo y **no** lleva `imagesrcset`.

En una imagen que el tema no vuelve a tocar (sin payload) la variante móvil sí
reescribe, cuando `$sources` ofrece al menos un archivo **más chico** que el
elegido:

- `srcset`: todos los archivos generados, de menor a mayor, incluido el elegido
  (nunca se cae el archivo al que apunta `src`);
- `sizes`: `(max-width: <mobile_max_width>px) 100vw, <mayor>px`. El hero es full
  bleed: la afirmación honesta es el ancho del viewport, no el `480px` que declara
  el tema, que con DPR 2 obligaba al navegador a bajar el archivo de 980 px para
  un viewport de 412 px (148 KB, medido en PSI móvil);
- el `preload` lleva el mismo `imagesrcset`/`imagesizes`.

El `preload` se inserta justo después del **primer** par `charset`/`viewport` del
`<head>` (`Html::insert_into_head( ..., true )`). Antes se anclaba en el último:
Divi imprime `<meta name="viewport">` en el byte 165 403 de la home real, así que
el `preload` quedaba detrás de 165 KB de markup y perdía la prioridad que existe
para ganar. La variante de escritorio no se toca (su `sizes` ya describe el
espacio y su LCP medido es 1,4 s).

**Orden obligatorio**: `LcpImage` antes que `LazyLoad`. `LcpImage` marca el
candidato con `fetchpriority="high"` y `LazyLoad` usa esa marca para no
diferirlo. `ImageDimensions` va después de los dos (corrige dimensiones sin
pisar nada) y las fuentes/hints van al final porque solo agregan `<link>`.

`apply()` es idempotente: pasarle su propia salida no agrega un segundo preload,
ni un segundo `fetchpriority`, ni un segundo `data-we-bg`, ni un segundo
`lazy-bg.js`.

## Punto de enganche

El pipeline corre **al guardar**, con WordPress cargado, sobre el HTML que el
motor está por escribir en disco (el equivalente actual de
`We_Cache_Engine::apply()` en `drop-in/advanced-cache.php`, antes de
`store_page()`), y solo en páginas cacheables. Nueva ruta de G2/G3:

1. Se construye el HTML final de la respuesta.
2. Si la página es cacheable (las reglas de `skip_reason()` ya pasaron):
   - `Settings::from_array( $options['media'] ?? array() )`;
   - `Context::from_device( $variant, $assets_url, $home_host )` donde
     `$variant` es `mobile` para la entrada `-mobile` de la cache (G3) y
     `desktop` para la otra;
   - los cinco `apply()` en el orden de arriba.
3. Se guarda **ese** HTML (es el que se sirve después sin volver a optimizar).

No correr el pipeline en un hit: la variante de dispositivo tiene que estar
decidida antes de guardar, no al servir, porque el móvil necesita otra `src`.

## Settings

`Settings::defaults()` es la fuente de verdad; `Settings::sanitize()` devuelve
**siempre** todas las claves, con el tipo y el rango esperados. Un valor
inválido vuelve al default, no rompe la página.

| Clave | Tipo | Default | Sanitizador | Efecto |
|---|---|---|---|---|
| `lcp_enabled` | bool | `true` | booleano laxo (`1`, `on`, `true`, `yes`) | G8.1 activo |
| `lcp_image_url` | string | `''` | http(s) o relativa a la raíz | URL manual de la imagen LCP (meta box por página) |
| `lcp_priority_images` | int | `1` | 1–10 | primeras N imágenes sin `loading="lazy"` |
| `mobile_max_width` | int | `980` | 320–1920 | breakpoint superior de la variante móvil (Divi: 980) |
| `lazyload_enabled` | bool | `true` | booleano laxo | G8.2 activo |
| `lazyload_skip_images` | int | `1` | 0–10 | primeras N imágenes quedan eager |
| `lazyload_backgrounds` | bool | `false` | booleano laxo | fondos inline a `data-we-bg` + `lazy-bg.js` |
| `lazyload_exclusions` | string[] | `['et_pb_slider']` | clases `[A-Za-z0-9_-]+` | clases que nunca se difieren |
| `dimensions_enabled` | bool | `true` | booleano laxo | G8.3 activo |
| `fonts_enabled` | bool | `true` | booleano laxo | G8.4 activo |
| `fonts_preload` | string[] | `[]` | URLs http(s)/relativas, sin duplicados | fuentes a precargar |
| `fonts_google_local` | bool | `false` | booleano laxo | Google Fonts ya self-hosted: borra sus `<link>` |
| `font_display_swap` | bool | `true` | booleano laxo | `font-display: swap` en `@font-face` locales |
| `resource_hints_enabled` | bool | `true` | booleano laxo | G8.5 activo |
| `preconnect_hosts` | string[] | `[]` | host normalizado (sin esquema/ruta, minúsculas, sin duplicados) | hosts a preconnectar |
| `dns_prefetch_hosts` | string[] | `[]` | idem | hosts a resolver antes |
| `delayed_hosts` | string[] | `[]` | idem | hosts retrasados por G7.4: nunca se preconnectan |

`delayed_hosts` lo escribe G7.4 (lista blanca de terceros retrasados). Mientras
G7.4 no exista, se puede dejar vacío: solo significa que G8.5 no excluye nada.

## Controles de UI (G6)

Cada control con su ayuda, en español, tal cual va en la pantalla:

- **Imagen LCP** (`lcp_enabled`): "Marca la imagen más grande de la página como
  prioritaria, la saca del lazyload y la precarga. En Divi elige la imagen que
  corresponde a cada dispositivo (escritorio, tablet, celular)."
- **URL manual de la imagen LCP** (`lcp_image_url`): "Solo si la detección
  automática falla. Pegá la URL de la imagen principal de esta página; tiene
  prioridad sobre la detección automática."
- **Imágenes prioritarias** (`lcp_priority_images`): "Cuántas imágenes de arriba
  de la página se cargan sin diferir. 1 es lo recomendado."
- **Ancho de la variante móvil** (`mobile_max_width`): "Ancho máximo (en px) de
  la cache móvil. Con Divi, 980. Cambialo solo si cambiaste los breakpoints del
  tema."
- **Diferir imágenes** (`lazyload_enabled`): "Carga las imágenes y los iframes
  que están fuera de pantalla recién cuando el visitante llega. La imagen
  principal y las primeras N nunca se difieren."
- **Imágenes sin diferir** (`lazyload_skip_images`): "Cuántas imágenes de arriba
  de la página se cargan siempre. 1 es lo recomendado."
- **Diferir fondos** (`lazyload_backgrounds`): "También difiere las imágenes de
  fondo de las secciones. Viene apagado: hasta que carga el script, el fondo se
  ve liso. Probalo en QA antes de activarlo."
- **Exclusiones** (`lazyload_exclusions`): "Clases CSS que nunca se optimizan.
  Por defecto `et_pb_slider`: el slider de Divi mide sus diapositivas antes de
  que las imágenes diferidas tengan tamaño y se rompe."
- **Dimensiones faltantes** (`dimensions_enabled`): "Completa `width` y `height`
  de las imágenes locales para que el navegador reserve el espacio y no salte el
  contenido (CLS)."
- **Precargar fuentes** (`fonts_preload`): "Una URL por línea. El botón 'Detectar
  fuentes del primer render' propone las que usa el `body` y los títulos."
- **Google Fonts local** (`fonts_google_local`): "Activalo recién cuando las
  fuentes de Google estén alojadas en el sitio: quita el preconnect y el
  stylesheet remotos."
- **font-display: swap** (`font_display_swap`): "Agrega `font-display: swap` a
  las fuentes locales que no lo declaran, así el texto se ve con la fuente del
  sistema mientras llega la del diseño."
- **Preconnect** (`preconnect_hosts`): "Un host por línea. Se agrega solo si la
  página realmente lo usa y si sus requests no están retrasados."
- **DNS-prefetch** (`dns_prefetch_hosts`): "Un host por línea, para conexiones
  que se abren más tarde (video, mapas, chat)."
- **Botón "Detectar fuentes del primer render"**: usa
  `Fonts::propose_preloads( $css_local )` sobre el CSS del tema y propone hasta 2
  `.woff2`; el usuario confirma antes de guardar.
- **Diagnóstico** (solo lectura): `Fonts::diagnostics( $html, $css )` y
  `ResourceHints::suggest_hosts( $html, $context )` alimentan los avisos
  ("Improve Google Fonts Loading de Divi está activo", "la fuente de marca está
  en `.otf` sin `.woff2`", "estos hosts de terceros no tienen preconnect").

## Exclusiones

- Por atributo/clase, en cualquier módulo: `data-no-optimize`, `data-no-lazy`,
  `data-no-lazyload`, `we-cache-skip`, `skip-lazy`, `no-lazy`.
- Por settings: `lazyload_exclusions` (por defecto `et_pb_slider`; se evalúa en
  el elemento y en sus ancestros `div`/`section`).
- El logo nunca es candidato LCP (`src`, `class`, `alt` o `title` con "logo").
- Un placeholder de lazy-loader (`data-src` con `src` vacío o `data:`) no es
  candidato ni se toca.
- Un SVG no se mide (`width`/`height` se dejan como están).

## Lo que tiene que proveer quien integra

1. `$assets_url` para el `Context`: URL pública de `plugin/assets/`, con barra
   final, p. ej. `plugins_url( 'assets/', WE_CACHE_FILE )`. Sin ella, el
   lazyload de fondos no se activa (el fondo quedaría vacío).
2. `$home_host` para el `Context`: host de `home_url()`, para no preconnectar el
   propio sitio.
3. El `$resolver` de `ImageDimensions`: `attachment_url_to_postid()` +
   `wp_get_attachment_metadata()` primero, `getimagesize()` de un archivo local
   después, con cache en transient (clave = URL + `mtime`). Devolver `null`
   cuando no se sabe: el módulo no inventa tamaños.
4. El `$sources` de `LcpImage` (G8.1): los archivos que WordPress generó para el
   attachment (`wp_get_upload_dir()` + `meta['file']` + `meta['sizes']`), con
   ancho y alto de la metadata. Misma regla: nada que no exista en la metadata.
   Sin `$sources`, el hero móvil conserva el `srcset`/`sizes` del tema.
5. La variante de dispositivo de cada entrada de cache (G3) para construir el
   `Context` correcto.
6. `delayed_hosts`, desde G7.4.
7. Un meta box por página que escriba `lcp_image_url` en las opciones de la
   página (G6).
8. Un lugar donde persistir el option array: `Settings::sanitize()` al guardar y
   `Settings::to_array()` tal cual en `options.json`/`config.php`.

## Fuera de este módulo (pendiente de integración)

- Meta box "URL de la imagen LCP" por página (G6) y su pantalla de opciones.
- Descarga y self-hosting de Google Fonts (red y disco: G2/G7) que habilita
  `fonts_google_local`.
- Descarga de fuentes `.otf` → `.woff2` (solo se avisa; no se convierte).
- Validaciones que necesitan el sitio en vivo: PSI móvil de `/` (LCP ≤ 4,0 s con
  el hero como elemento LCP), capturas del carrusel `et_pb_section_1` en
  375×812 y 1440×900, y comprobar en el navegador que el JS de Divi no vuelve a
  cambiar la imagen a la variante equivocada después del swap.

Ya resuelto por la integración (`plugin/src/Integration/`): el orden
`LcpImage → LazyLoad → Dimensions → Fonts → …→ Hints` y la llamada a
`Fonts::font_display_swap()` desde el minificador de CSS (G7.1), vía
`Integration\FontSwapMinifier`. El harness de tests también dejó de necesitar
copias locales: la tabla de entidades HTML5 y el doble de `esc_url()` se cargan en
`tests/bootstrap.php` y `tests/support/wp-functions.php`.
