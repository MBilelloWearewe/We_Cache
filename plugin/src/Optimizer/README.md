# Optimización CSS/JS (G7) — contrato de integración

Módulos puros de **G7.1 minificación**, **G7.2 CSS asíncrono**, **G7.3 diferir JS**
y **G7.4 retrasar JS hasta la interacción**. Todos reciben el HTML que se va a
guardar y devuelven HTML: no leen opciones, no consultan la base, no escriben
carpetas fuera de la de assets y no hacen red. Eso los hace testeables sin
WordPress (solo necesitan el HTML API) y triviales de cablear en el motor.

- Requisitos: PHP >= 8.0 y WordPress >= 6.4 (`WP_HTML_Tag_Processor`, D10).
- Namespace: `WeCache\Optimizer` (PSR-4 desde `plugin/src/`).
- Todo el markup se lee y reescribe con `WP_HTML_Tag_Processor`. Nunca hay regex
  sobre markup. La única operación que el API no cubre —insertar markup al lado de
  un tag— la hace `Html\TagInserter` por offset, después de marcar el tag con el
  propio parser (`Html\TagInserter::mark()`), y valida cada tag antes de tocar
  nada.

## API pública

```php
use WeCache\Optimizer\Context;
use WeCache\Optimizer\Pipeline;
use WeCache\Optimizer\Settings\OptimizerSettings;

$context  = Context::from_wordpress();                       // una vez por request
$settings = OptimizerSettings::from_array( $optimizer_option ); // array crudo -> tipado

$pipeline = new Pipeline( $context );                         // minificador por defecto
$html     = $pipeline->apply( $html, $settings );             // HTML que se guarda
```

| Módulo | Clase | API | Qué hace |
|---|---|---|---|
| G7.1 | `Minify\Assets` | `apply( string $html, MinifySettings ): string` | minifica CSS/JS locales y los sirve desde `assets/` |
| G7.2 | `CssAsync\Stylesheets` | `apply( string $html, CssAsyncSettings ): string` | hojas no bloqueantes + `<noscript>` + CSS crítico |
| G7.3 | `JsDefer\Deferral` | `apply( string $html, Context, JsDeferSettings ): string` | `defer` en los scripts que pueden esperar |
| G7.4 | `JsDelay\Delay` | `apply( string $html, Context, JsDelaySettings ): string` | terceros que corren recién con la primera interacción |
| — | `Pipeline` | `apply( string $html, OptimizerSettings ): string` | los cuatro, en orden, con las seguridades |

`Pipeline::apply()` es lo único que el motor necesita llamar. Atrapa cualquier
`Throwable` y devuelve el HTML original: una página que no se puede optimizar se
guarda igual.

**Orden obligatorio dentro del pipeline** (ya implementado):

1. `CssAsync\Stylesheets` — tiene que ver las URLs reales del sitio, antes de que
   la minificación las cambie por las de la cache.
2. `Minify\Assets` — minifica lo que sigue siendo hoja de estilos (incluidas las
   que el paso 1 volvió `preload`) y los scripts locales.
3. `JsDelay\Delay` — primero entre los de JS: diferir algo que se va a retrasar
   sólo agregaría un `defer` que el loader tiene que sacar.
4. `JsDefer\Deferral` — al final: saltea todo lo que ya fue reescrito.

`apply()` es idempotente en los cuatro: pasarle su propia salida no agrega un
segundo `<noscript>`, ni un segundo loader, ni un segundo `defer`, ni minifica dos
veces el mismo archivo.

## Punto de enganche

El pipeline corre **al guardar**, con WordPress cargado, sobre el HTML final de la
respuesta, y sólo en páginas que ya pasaron las reglas de `skip_reason()`. Se
guarda **ese** HTML: servir un hit sigue siendo leer un archivo.

En el motor de hoy (`drop-in/advanced-cache.php`, `store_now()`) el punto exacto
es la línea que hoy dice:

```php
$html = We_Cache_Optimizer::apply( $html );
```

El contrato propuesto, que no requiere que el drop-in cargue clases del plugin
(corre antes de WordPress), es un callable global que el plugin registra y que el
motor usa **en lugar** del optimizador viejo, nunca en cadena:

```php
// plugin/ (G1/G2), cuando WordPress ya está cargado: init o plugins_loaded.
$settings = \WeCache\Optimizer\Settings\OptimizerSettings::from_array(
	$options['optimizer'] ?? array()   // G6: el store de opciones del plugin
);
$pipeline = new \WeCache\Optimizer\Pipeline( \WeCache\Optimizer\Context::from_wordpress() );

$GLOBALS['we_cache_html_optimizer'] = static function ( string $html ) use ( $pipeline, $settings ): string {
	return $pipeline->apply( $html, $settings );
};
```

```php
// drop-in/advanced-cache.php, en store_now()
$optimizer = $GLOBALS['we_cache_html_optimizer'] ?? null;
$html      = is_callable( $optimizer ) ? (string) $optimizer( $html ) : $html;
```

Reglas del enganche:

- **Reemplaza** a `We_Cache_Optimizer::apply()`, no se suma: dos optimizadores
  sobre el mismo HTML duplican `<noscript>` y `defer`.
- `Pipeline` ya atrapa `Throwable`; el motor no necesita su propio `try`.
- Sólo páginas cacheables: un 404, un POST o una página con `DONOTCACHEPAGE` no se
  optimiza (no se va a guardar, y optimizar el HTML de una respuesta que no se
  cachea sólo agrega trabajo).
- El pipeline es determinístico respecto de (HTML, archivos, settings): la misma
  entrada produce la misma salida. Nada de `time()`, de azar ni del visitante.
- El HTML que se guarda queda marcado (`data-we-cache`, `data-we-cache-min`,
  `type="text/we-cache-delay"`), así que volver a pasar el pipeline sobre una
  página ya guardada no cambia nada.

## Assets generados

| Qué | Dónde (por defecto) |
|---|---|
| CSS minificado | `wp-content/cache/we-cache/assets/css/<16 hex>.css` |
| JS minificado | `wp-content/cache/we-cache/assets/js/<16 hex>.js` |
| Loader del retraso | `plugin/assets/js/delay.js` (+ `delay.min.js`), servido desde la carpeta del plugin |
| Loader del CSS asíncrono | `plugin/assets/js/css-loader.js` (+ `.min.js`), para el sitio con CSP estricto |

- El nombre es `sha1( tipo | URL de origen | contenido minificado )`. Nunca se
  reescribe un archivo: un cambio de contenido o un `?ver=` nuevo produce otro
  nombre, y el navegador no puede servir una copia vieja.
- Los archivos viejos **no** se borran acá: los barre el recolector de G4 por
  antigüedad, igual que `pages/`. Un store que borrara al vuelo rompería una
  página cacheada un segundo antes.
- El store nunca lee una URL que `Context::to_path()` no haya resuelto dentro de
  `wp-content`/`wp-includes`, sin segmentos `..`, y rechaza su propia carpeta de
  salida: un asset generado jamás vuelve al minificador.
- `Context` recibe `assets_dir`/`assets_url` por constructor. **Ojo con las
  guardas de T1.3**: `cache/we-cache/.htaccess` niega todo, y un `Require all
  granted` en un hijo no gana contra el padre. El integrador tiene que elegir una
  de estas dos, y verificarlo con un loopback en el diagnóstico de G6:
  1. dejar los assets **fuera** del árbol negado (recomendado:
     `wp-content/uploads/we-cache/assets`, público y ya con `Cache-Control` largo
     en T5.1); o
  2. reglas específicas en el `.htaccess` del padre que permitan `assets/css/*` y
     `assets/js/*` por nombre de archivo.
  En ambos casos la carpeta lleva `index.php` (que no imprime nada) y **no** lleva
  `.htaccess` de denegación, porque sus archivos tienen que ser descargables.
- `assets/js/delay.js` no se copia ni se escribe en runtime: se pasa su URL en
  `js_delay.loader_url` (`plugins_url( 'assets/js/delay.js', WE_CACHE_FILE )`) o se
  deja vacío para que se use `{assets_url}/js/delay.js`. Si en el futuro se
  publica dentro de `assets/`, `loader_url` ya cubre el caso.

## Settings

Todo vive en una option del plugin (G6) y se lee con
`OptimizerSettings::from_array()`. Ningún valor puede romper el request: claves
desconocidas se ignoran, el tipo equivocado cae al default, el timeout se recorta
a `0..60` y los tamaños a `1 KiB..8 MiB`.

| Clave | Tipo | Default | Sanitización |
|---|---|---|---|
| `minify.enabled` | bool | `false` | `Fields::bool()` |
| `minify.max_bytes` | int | `2097152` | recortado a `1024..8388608` |
| `minify.exclude_patterns` | list<string> | `[]` | trim, sin vacíos, sin duplicados |
| `css_async.enabled` | bool | `false` | `Fields::bool()` |
| `css_async.mode` | `patterns`\|`critical` | `patterns` | valor fuera de la lista → `patterns` |
| `css_async.patterns` | list<string> | `[]` | como arriba |
| `css_async.critical_css` | string | `''` | trim |
| `css_async.keep_blocking` | list<string> | `["style.css","et-core-unified"]` | como arriba |
| `css_async.exclude_patterns` | list<string> | `[]` | como arriba |
| `css_async.csp` | string | `''` | valor del header `Content-Security-Policy` del sitio, si hay |
| `js_defer.enabled` | bool | `false` | `Fields::bool()` |
| `js_defer.exclude_patterns` | list<string> | jquery, jquery-migrate, `/wp-includes/js/jquery/`, webtoffee, cookie-consent, gcm.min.js, cookieyes | como arriba |
| `js_defer.external_patterns` | list<string> | gtm, GA, facebook, crazyegg, hotjar, clarity, tiktok, linkedin, bing | como arriba |
| `js_defer.defer_external` | bool | `false` | reemplaza la opción 0.3.0 `defer_external` |
| `js_delay.enabled` | bool | `false` | `Fields::bool()` |
| `js_delay.mode` | `whitelist`\|`aggressive` | `whitelist` | valor fuera de la lista → `whitelist` |
| `js_delay.timeout` | int | `10` | recortado a `0..60`; `0` = sólo interacción |
| `js_delay.whitelist` | list<string> | terceros conocidos (ver `JsDelaySettings::DEFAULT_WHITELIST`) | como arriba |
| `js_delay.never_delay` | list<string> | webtoffee, cookie-consent, cookieyes, gcm.min.js, cookiebot, complianz, borlabs, onetrust, iubenda, termly, usercentrics | como arriba |
| `js_delay.inline_patterns` | list<string> | `gtm.start`, `googletagmanager.com`, `gtag(`, `dataLayer.push`, `fbq(`, `hj(`, `clarity(`, `_linkedin_`, `ttq.`, `crazyegg` | como arriba |
| `js_delay.safe_mode` | bool | `true` | en `aggressive`, deja afuera jQuery, `/wp-includes/`, el tema y el consentimiento |
| `js_delay.loader_url` | string | `''` | vacío → `{assets_url}/js/delay.js`; sólo se acepta `http(s)` |

Migración desde 0.3.0 (`Options::get()`):

| 0.3.0 | Ahora |
|---|---|
| `defer_external` (todo lo externo) | `js_delay.enabled` + `js_delay.whitelist` (lista blanca). La opción vieja se elimina de la UI; `js_defer.defer_external` queda para casos puntuales, apagado |
| `css_patterns` (lista) | `css_async.patterns` |
| `preload_hero` | G8 (no es de este pipeline) |

## Controles de UI (G6), textos listos

| Control | Etiqueta | Ayuda |
|---|---|---|
| checkbox `minify.enabled` | Minificar CSS y JavaScript | Junta el CSS y el JS propios del sitio en versiones más livianas y las sirve desde la carpeta de cache. No toca archivos de otros dominios ni los que ya están minificados. |
| number `minify.max_bytes` | Tamaño máximo por archivo (bytes) | Arriba de este tamaño el archivo se deja como está. Protege la memoria del servidor. |
| checkbox `css_async.enabled` | Cargar el CSS sin bloquear | La página se muestra antes de que lleguen todas las hojas de estilo. Se agrega un respaldo para navegadores sin JavaScript. |
| radio `css_async.mode` | Modo | «Sólo las hojas que coincidan» es seguro y selectivo. «Todo salvo el CSS crítico» necesita que pegues el CSS crítico abajo. |
| textarea `css_async.patterns` | Hojas no críticas | Fragmentos de URL separados por coma (por ejemplo `swiper, animate.css`). Nunca pongas el CSS del tema: vas a ver la página sin estilos. |
| textarea `css_async.critical_css` | CSS crítico | Reglas que se insertan en el `<head>` para que la parte visible se pinte al instante. Se pide por plantilla (home, página, entrada, archivo, producto). |
| textarea `css_async.keep_blocking` | Nunca diferir | Fragmentos de URL que siguen bloqueando aunque el modo sea «todo asíncrono». Por defecto protege `style.css` y el CSS unificado de Divi. |
| checkbox `js_defer.enabled` | Diferir JavaScript | Los scripts se descargan en paralelo y se ejecutan después del HTML. Nunca se difieren jQuery, el plugin de cookies ni los scripts con código en línea pegado. |
| textarea `js_defer.exclude_patterns` | Scripts que no se difieren | Fragmentos de URL separados por coma. |
| checkbox `js_delay.enabled` | Retrasar scripts de terceros | Google Tag Manager, píxeles y chats no se descargan hasta que el visitante toca la página. Es la mayor mejora de velocidad de carga, y la que más hay que probar. |
| radio `js_delay.mode` | Modo | «Sólo la lista blanca» retrasa los terceros conocidos. «Todo salvo las exclusiones» es avanzado: probalo con el sitio abierto en otra pestaña. |
| number `js_delay.timeout` | Segundos de espera | Si el visitante no interactúa, los scripts se cargan igual después de estos segundos. `0` = sólo con interacción. Dejalo en 10 salvo que midas otra cosa. |
| textarea `js_delay.whitelist` | Terceros que se retrasan | Dominios o fragmentos de URL, separados por coma. |
| checkbox `js_delay.safe_mode` | Modo seguro | En el modo avanzado deja afuera jQuery, WordPress, el tema y el consentimiento de cookies. Dejalo activado. |
| textarea `js_delay.never_delay` | Nunca retrasar | Consentimiento y todo lo que tenga que correr antes que los tags. Vacío no significa «retrasar todo»: los patrones por defecto vuelven al guardar sin cambios. |

Aviso que corresponde mostrar en el panel cuando `css_async.mode = critical` y el
sitio tiene el Critical CSS de Divi activo: «Divi ya está generando CSS crítico
para esta página: el modo «todo salvo crítico» es redundante y puede duplicarlo.
Se recomienda el modo por patrón.»

## Exclusiones y garantías

- `data-no-optimize` (con cualquier valor) o la clase `we-cache-skip` en un tag lo
  excluyen de **los cuatro** módulos (`Html\SkipMarker`).
- Nunca se toca el consentimiento de cookies: `never_delay` se compara contra URL,
  `id` y código en línea, y gana sobre la lista blanca.
- Nunca se toca `type="module"`, `async`/`defer` ya presentes, `nomodule`, JSON-LD,
  plantillas, `speculationrules` ni código en línea que no pertenezca a una librería
  retrasada.
- Un tag con `onload` no se vuelve a tocar (Divi maneja dos de sus hojas así).
- Los `<noscript>` existentes y los que generamos no se reescriben.
- El loader `delay.js` no usa `eval`, `new Function` ni `document.write`, mantiene
  el orden del documento y pesa menos de 2 KB minificado.
- CSP estricto: si `script-src` no permite `'unsafe-inline'`, G7.2 no puede usar
  el `onload` en línea. Dos salidas, y la elección es del integrador: con la URL
  del loader externo (`assets/js/css-loader.js`, que el pipeline arma solo con
  `plugins_url()`) el mismo diferido se aplica y el swap lo hace ese archivo — un
  script permitido por la política —; sin ella, G7.2 **no hace nada**. Si
  `style-src` no permite estilos en línea, no se inserta el CSS crítico en
  ninguno de los dos casos. Ver `tests/unit/Optimizer/CssAsync/CspLoaderTest.php`.

## Diagnóstico (G6) que este módulo necesita

1. Carpeta de assets escribible y **descargable** por loopback
   (`/wp-content/.../assets/css/<hash>.css` → 200, `index.php` → 200 vacío).
2. Cantidad de archivos y bytes en `assets/` (para el recolector de G4).
3. CSP del sitio: si es estricto, decir que G7.2 depende de `css-loader.js` y que
   sin esa URL queda desactivado por diseño.
4. Copia prefijada del minificador presente
   (`MatthiasmullieMinifier::available()`): si falta `plugin/vendor-prefixed/`
   (un zip mal armado), la minificación se saltea sin error y el panel tiene que
   decirlo.
5. Divi con Critical CSS activo + `css_async.mode = critical` → redundancia.
6. Los scripts del consentimiento detectados en la home, para confirmar que están
   en `never_delay`.

## Contratos con otros módulos (G8)

**G8.4 fuentes — decorar el minificador.** `Pipeline::__construct()` acepta
cualquier implementación de `Minify\Minifier`, así que el `font_display: swap` de
`WeCache\Media\Fonts` se aplica sin que este módulo dependa de `Media`:

```php
$fonts = new \WeCache\Media\Fonts( \WeCache\Media\Settings::from_array( $options['media'] ?? array() ) );

$minifier  = new \WeCache\Optimizer\Minify\MatthiasmullieMinifier();
$decorated = new class( $minifier, $fonts ) implements \WeCache\Optimizer\Minify\Minifier {
	public function __construct(
		private \WeCache\Optimizer\Minify\Minifier $inner,
		private \WeCache\Media\Fonts $fonts
	) {}

	public function minify_css( string $css ): string {
		return $this->fonts->font_display_swap( $this->inner->minify_css( $css ) );
	}

	public function minify_js( string $js ): string {
		return $this->inner->minify_js( $js );
	}
};

$pipeline = new \WeCache\Optimizer\Pipeline( $context, $decorated );
```

Orden: el swap va **después** de minificar (el minificador puede reescribir el
`@font-face`), y sobre el CSS ya movido, para que las `url()` no cambien.

**G8.5 resource hints — qué hosts no preconectar.** Un host cuyos scripts se
retrasan hasta la interacción no se preconnecta: esa conexión es justo la que el
retraso evita.

```php
$delayed = ( new \WeCache\Optimizer\JsDelay\Delay() )->delayed_hosts( $html_guardado );
// array( 'www.googletagmanager.com', 'connect.facebook.net' )
```

Devuelve los hosts únicos, en orden del documento, de los scripts con
`type="text/we-cache-delay"` y `data-src`. No necesita estado extra: lee el HTML
guardado. `ResourceHints` debería excluirlos de su lista.

## Notas para el harness de tests

Los dobles que el HTML API necesita viven en el harness, no en cada módulo:

- `tests/bootstrap.php` carga la tabla de entidades HTML5
  (`wp-includes/html-api/html5-named-character-references.php`). Sin ella,
  `get_attribute()` explota con cualquier valor con `&amp;`.
- `tests/support/wp-functions.php` define `esc_url()` (que `set_attribute()` usa
  para los atributos de URL) y `wp_trigger_error()`, y se carga **antes** de
  cualquier test: si Brain Monkey tuviera que declararlos, dejaría un stub que
  lanza `MissingFunctionExpectations` para el resto de la corrida.
- Lo mismo con la API de hooks: `core/wp-includes/plugin.php` se carga solo si
  nadie proveyó ya `add_filter()`, porque sus funciones no tienen guardas y
  recargarlo sobre un test con Brain Monkey es un fatal.

Así, `tests/unit/Optimizer/support/` dejó de existir y
`tests/unit/Media/MediaTestCase.php` ya no lleva su propia copia.

- `next_tag( array( 'tag_name' => 'script' ) )` filtra bien en el core 7.1 que usan
  los tests, pero los módulos no confían sólo en eso: cada bucle vuelve a comparar
  `get_tag()` y hay un test que fija que un `<img>` con URL de la lista blanca no se
  toca.

## Estado de los criterios de aceptación

| CA | Estado |
|---|---|
| G7.1 `--filter Minify`: `url(../img/x.png)` funciona movido, archivo excluido intacto, `.min.css` no se toca | **cumplido** (`tests/unit/Optimizer/Minify/`) |
| G7.2 `--filter CssAsync`: `media` se conserva, `onload` no se duplica | **cumplido** (`tests/unit/Optimizer/CssAsync/`) |
| G7.2 sin flash de contenido sin estilo en `/` (capturas 375 y 1440) | **pendiente de integración** (necesita el pipeline cableado y ego-browser) |
| G7.3 `--filter JsDefer`: jQuery con dependiente en línea no se difiere, `//www.googletagmanager.com/gtm.js` es externo, nada con `defer` previo se toca | **cumplido** (`tests/unit/Optimizer/JsDefer/`) |
| G7.4 sin interacción no hay requests a GTM/facebook/crazyegg; tras el scroll se disparan en orden; consola limpia; banner de cookies OK | **pendiente de integración** (marcado y loader cubiertos por test; la corrida en vivo es de la etapa de validación) |
| G7.4 loader < 2 KB minificado, orden, timeout, Safe Mode, consentimiento intacto | **cumplido** (`tests/unit/Optimizer/JsDelay/`) |
| PSI: TBT baja y desaparecen las tareas largas de GTM | **pendiente de integración** (PSI bloqueado en G0.5) |

## Pruebas

```bash
composer test:unit -- --filter Optimizer     # 237 tests, 556 assertions
php vendor/bin/phpunit -c phpunit.xml.dist tests/unit/Optimizer   # idem, aislado
php vendor/bin/phpunit -c phpunit.xml.dist tests/unit/Integration  # el pipeline completo
```

El minificador ya no es una dependencia de desarrollo: la copia prefijada vive en
`plugin/vendor-prefixed/` y se regenera con `php scripts/build-vendor-prefixed.php`
(`--check` es lo que corre `PrefixedVendorTest`, así que no puede quedar
desincronizada con `vendor/`).

El fixture de la home de un sitio real con Divi (`tests/fixtures/divi-home.html`)
se usa en `CssAsync`, `JsDefer`, `JsDelay` y `Pipeline`: el GTM del sitio se carga
con el snippet en línea estándar, y eso está fijado en los tests.
