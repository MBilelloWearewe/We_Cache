# Integración (G7 + G8) — el único punto de entrada del motor

`WeCache\Integration\HtmlPipeline` compone los tres módulos puros en el único
llamado que el motor de cache necesita hacer cuando guarda una página:

```php
$optimized = \WeCache\Integration\HtmlPipeline::apply( $html, $settings, $device, $site );
```

- `$html`: el documento tal cual lo produjo WordPress (todavía no se guardó).
- `$settings`: **un solo array plano** con las claves de los `Settings` de los
  tres módulos (ver §2).
- `$device`: `desktop` o `mobile` — qué variante de cache se está escribiendo.
  Cualquier otro valor escribe la variante de escritorio; nunca hay excepción.
- `$site`: dónde viven el sitio y el plugin (ver §3).

Devuelve el documento optimizado, o **el original** ante cualquier `Throwable`:
una página que no se puede optimizar se guarda igual. Es determinístico respecto
de (HTML, archivos, settings) e idempotente: pasar la salida otra vez no cambia
nada.

## 1. Orden y por qué

| # | Paso | Motivo de la posición |
|---|---|---|
| 1 | `Media\LcpImage` (G8.1) | Necesita el markup original: elige el hero desde `data-et-multi-view`, escribe la variante del dispositivo, marca `fetchpriority="high"` e inserta el `preload` justo después del **primer** par `<meta charset>`/`<meta name="viewport">` (Divi imprime el viewport en el byte 165 403 de la home real: anclar en el último enterraba el `preload` detrás de 165 KB y le quitaba la prioridad). Va primero para que ese `preload` sea el primer `<link>` del `<head>`. En móvil también reescribe `srcset`/`sizes` del hero con los archivos que WordPress generó (`$site['sources']`), para que un viewport de 412 px pueda elegir un candidato más chico que el de 980 px. |
| 2 | `Media\LazyLoad` (G8.2) | Lee esa marca: el candidato y las primeras N imágenes quedan eager; el resto, diferido. |
| 3 | `Media\ImageDimensions` (G8.3) | Después de los dos, para que una imagen ya diferida tenga el `width`/`height` que reserva su espacio (la mitad CLS de G8.2). |
| 4 | `Media\Fonts` (G8.4) | Solo agrega `<link rel="preload">`; corre antes de los hints para quedar más arriba en el `<head>`. |
| 5 | `Optimizer\Pipeline` (G7.1–G7.4) | `CssAsync → Minify → Delay → Defer`, el orden que exige ese módulo. Dos cableados viven acá: el minificador de CSS se decora con `Fonts::font_display_swap()` (`FontSwapMinifier`), y con CSP estricto se usa `assets/js/css-loader.js` en lugar del `onload` en línea. |
| 6 | `Media\ResourceHints` (G8.5) | **Último, y es la decisión de intercalado que importa:** no se puede `preconnect` un host cuyos scripts G7.4 retrasó, y la única forma de saberlo es leer los hosts del HTML **después** del paso de retraso (`Delay::delayed_hosts()`). Correrlo antes precalentaría justo la conexión que el retraso evita. |

Entre el paso 4 y el 5 no hay dependencia en el otro sentido: el minificador se
construye antes de correr el `Pipeline`, y `font_display_swap` se aplica *después*
de minificar y *antes* de mover el CSS a su URL nueva.

Límite conocido: `Delay::delayed_hosts()` lee el `data-src` de los scripts
retrasados. Un script retrasado **en línea** (el snippet estándar de GTM) lleva su
URL adentro del código, no en un atributo, así que ese host no aparece y un
`preconnect` configurado a mano para él se sigue emitiendo. Es una lista que
escribe el humano en la UI: no se agrega sola.

## 2. Settings: lista completa de claves y defaults

Un solo array. Las claves de `WeCache\Media\Settings` van en la raíz; las cuatro
secciones de `WeCache\Optimizer\Settings\OptimizerSettings` van anidadas con la
forma que ese módulo ya consume (`OptimizerSettings::from_array()` recibe el mismo
array). Claves desconocidas se ignoran; los tipos se sanean en cada `Settings`.

`WeCache\Server\Settings` (`browser_cache`, `static_html`) **no** se consume acá:
configura `.htaccess`/nginx y las copias estáticas, no HTML. Si llega en el mismo
array, se ignora sin error.

```php
array(
    // ---- WeCache\Media\Settings (G8) ---------------------------------
    'lcp_enabled'            => true,                 // G8.1
    'lcp_image_url'          => '',                   // meta box por página
    'lcp_priority_images'    => 1,                    // 1..10
    'mobile_max_width'       => 980,                  // 320..1920 (Divi: 980)
    'lazyload_enabled'       => true,                 // G8.2
    'lazyload_skip_images'   => 1,                    // 0..10
    'lazyload_backgrounds'   => false,                // fondos inline diferidos
    'lazyload_exclusions'    => array( 'et_pb_slider' ),
    'dimensions_enabled'     => true,                 // G8.3
    'fonts_enabled'          => true,                 // G8.4
    'fonts_preload'          => array(),              // URLs .woff2 a precargar
    'fonts_google_local'     => false,                // Google Fonts self-hosted
    'font_display_swap'      => true,                 // decora el minificador
    'resource_hints_enabled' => true,                 // G8.5
    'preconnect_hosts'       => array(),
    'dns_prefetch_hosts'     => array(),
    'delayed_hosts'          => array(),              // lo completa el pipeline

    // ---- WeCache\Optimizer\Settings (G7) ------------------------------
    'minify'    => array(
        'enabled'          => false,                  // G7.1
        'max_bytes'        => 2097152,                // 1 KiB..8 MiB
        'exclude_patterns' => array(),
    ),
    'css_async' => array(
        'enabled'          => false,                  // G7.2
        'mode'             => 'patterns',              // patterns|critical
        'patterns'         => array(),
        'critical_css'     => '',
        'keep_blocking'    => array( 'style.css', 'et-core-unified' ),
        'exclude_patterns' => array(),
        'csp'              => '',                     // header del sitio, si hay
    ),
    'js_defer'  => array(
        'enabled'           => false,                 // G7.3
        'exclude_patterns'  => array( 'jquery', 'jquery-migrate', '/wp-includes/js/jquery/', 'webtoffee', 'cookie-consent', 'gcm.min.js', 'cookieyes' ),
        'external_patterns' => array( 'googletagmanager.com', 'google-analytics.com', 'connect.facebook.net', 'script.crazyegg.com', 'hotjar', 'clarity.ms', 'tiktok', 'snap.licdn.com', 'px.ads.linkedin.com', 'bat.bing.com' ),
        'defer_external'    => false,                 // opción heredada de 0.3.0
    ),
    'js_delay'  => array(
        'enabled'         => false,                   // G7.4
        'mode'            => 'whitelist',             // whitelist|aggressive
        'timeout'         => 10,                       // 0..60; 0 = solo interacción
        'whitelist'       => array( 'googletagmanager.com', 'google-analytics.com', 'analytics.google.com', 'connect.facebook.net', 'script.crazyegg.com', 'static.hotjar.com', 'script.hotjar.com', 'clarity.ms', 'analytics.tiktok.com', 'snap.licdn.com', 'px.ads.linkedin.com', 'bat.bing.com' ),
        'never_delay'     => array( 'webtoffee', 'cookie-consent', 'cookieyes', 'gcm.min.js', 'cookiebot', 'complianz', 'borlabs', 'onetrust', 'iubenda', 'termly', 'usercentrics' ),
        'inline_patterns' => array( 'gtm.start', 'googletagmanager.com', 'gtag(', 'dataLayer.push', 'fbq(', 'hj(', 'clarity(', '_linkedin_', 'ttq.', 'crazyegg' ),
        'safe_mode'       => true,
        'loader_url'      => '',                       // vacío -> el pipeline lo pone
    ),
)
```

`js_delay.loader_url` es la única clave que el pipeline completa: si viene vacía
la setea a `{plugin_assets_url}js/delay.js`, **absoluta**. Vacía no sirve: los
módulos rechazan una URL relativa (la cache se sirve desde cualquier
profundidad) y G7.4 se apagaría en silencio.

## 3. `$site`: lo que aporta quien integra

| Clave | Tipo | Default | Para qué |
|---|---|---|---|
| `context` | `Optimizer\Context` | `Context::from_wordpress()` | Paths y URLs de `wp-content`/`wp-includes` y la carpeta de assets minificados. Inyectarlo es lo que permite testear sin WordPress. |
| `assets_url` | string | `''` | URL pública de `plugin/assets/`, con barra final: `lazy-bg.js` de G8.2 sale de acá. Sin ella, el lazyload de fondos no se activa (el fondo quedaría vacío). |
| `plugin_assets_url` | string | `assets_url` | Base absoluta de `delay.js` y `css-loader.js`. Relativa se resuelve contra el origen del `context`. |
| `home_host` | string | `context->host()` | El propio sitio: nunca se le agrega un hint. |
| `resolver` | callable(string): ?array{0:int,1:int} | `null` (no inventa tamaños) | G8.3: `attachment_url_to_postid()` + `wp_get_attachment_metadata()`, después `getimagesize()` local, con cache en transient. |
| `sources` | callable(string): array<int, array{url:string,width:int,height:int}> | `null` (deja el markup del tema) | G8.1: los archivos que WordPress generó para el attachment (`meta['file']` + `meta['sizes']`). Con ellos el hero móvil recibe un `srcset` completo y `sizes` = `100vw` hasta el breakpoint, así un viewport de 412 px puede elegir un candidato menor al de 980 px. Nunca se inventa un archivo. |
| `minifier` | `Optimizer\Minify\Minifier` | `MatthiasmullieMinifier` (copia prefijada en `plugin/vendor-prefixed/`) | Inyección para tests; en producción no se pasa. |

### Cableado sugerido en el motor

El drop-in corre antes de WordPress y no puede instanciar clases del plugin. El
contrato es un callable global que el plugin registra una vez y que el motor usa
**en lugar** del optimizador viejo (nunca en cadena: dos optimizadores duplican
`<noscript>` y `defer`).

```php
// plugin/ (init o plugins_loaded): con WordPress cargado.
$GLOBALS['we_cache_html_pipeline'] = static function ( string $html, string $device ) use ( $options ): string {
	return \WeCache\Integration\HtmlPipeline::apply(
		$html,
		$options,                       // el option plano de §2
		$device,                        // 'mobile' para la entrada -mobile de G3
		array(
			'assets_url'        => plugins_url( 'assets/', WE_CACHE_FILE ),
			'plugin_assets_url' => plugins_url( 'assets/', WE_CACHE_FILE ),
			'home_host'         => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'resolver'          => static function ( string $url ): ?array { /* G8.3 */ },
			'sources'           => static function ( string $url ): array { /* G8.1 */ },
		)
	);
};
```

```php
// drop-in/advanced-cache.php, en store_now(), con la página ya cacheable.
$pipeline = $GLOBALS['we_cache_html_pipeline'] ?? null;
$html     = is_callable( $pipeline ) ? (string) $pipeline( $html, $mobile ? 'mobile' : 'desktop' ) : $html;
```

Reglas del enganche:

- Solo páginas cacheables: un 404, un POST o un `DONOTCACHEPAGE` no se optimiza.
- La variante de dispositivo se decide **al guardar**, nunca al servir: el móvil
  necesita otro `src` en el HTML guardado.
- `HtmlPipeline` ya atrapa `Throwable`; el motor no necesita su propio `try`.
- Si el pipeline no está registrado, el motor guarda el HTML sin tocar.

## 4. Pruebas

```bash
composer test:unit -- --filter Integration      # 11 tests: escritorio y móvil sobre el fixture real
php vendor/bin/phpunit -c phpunit.xml.dist --filter HtmlPipelineTest
```

`tests/unit/Integration/HtmlPipelineTest.php` corre sobre
`tests/fixtures/divi-home.html` (la home de un sitio real con Divi, 234 KB, con
el JSON multi-view de Divi y el snippet en línea de GTM) y cubre, por dispositivo: hero
correcto, un solo `fetchpriority="high"` por imagen, variante móvil
`…_mobile-980x1508.webp` con su `preload` después del primer `charset`, GTM
retrasado, consentimiento de cookies intacto, cero corrupción de markup
(cantidad de `<img>`, `</div>` y `</html>`), segunda pasada idéntica, CSP estricta
con loader externo, device desconocido = escritorio, excepción = HTML original, y
`delayed_hosts` excluido de los `preconnect`.

Pendiente de integración (necesita el sitio en vivo): capturas de FOUC a 375 y
1440, corrida real del retraso con GTM/Facebook, delta de TBT en PSI y el
`preconnect` de un host retrasado **en línea** (ver el límite de §1).
