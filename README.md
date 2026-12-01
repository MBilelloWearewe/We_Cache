# We Cache

**Cache de página propia para WordPress.** Genera, optimiza, sirve e invalida el HTML dentro del sitio: sin CDN, sin servicios externos y sin depender de `wp-cron`. Reemplaza a un plugin de cache de página en cualquier hosting, con una diferencia deliberada: lo que hace se puede ver, medir y revertir desde `wp-admin`.

[![Versión](https://img.shields.io/badge/versi%C3%B3n-1.0.1-0f766e?style=flat-square)](https://github.com/MBilelloWearewe/We_Cache/releases)
[![WordPress](https://img.shields.io/badge/WordPress-6.4%2B-21759b?style=flat-square)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-8.0%2B-777bb4?style=flat-square)](https://www.php.net/)
[![Licencia](https://img.shields.io/badge/licencia-GPL--2.0--or--later-16a34a?style=flat-square)](https://www.gnu.org/licenses/old-licenses/gpl-2.0.html)

<p>
  <a href="https://wearewe.one/"><img src="assets/wearewe-logo.png" alt="WE — Agencia Digital" width="200"></a>
</p>

**Desarrollado por [WeareWe](https://wearewe.one/)** · [Contacto](mailto:hola@wearewe.one) · [Manual completo](plugin/README.md) · [Changelog](CHANGELOG.md)

> **Lo medido, en una línea.** Mismo sitio con y sin We Cache, PageSpeed Insights (laboratorio), mediana de 3 corridas: puntaje mobile **46 → 76** y **57 → 70**; desktop **40 → 76** y **38 → 73**. TTFB medido en el servidor: **~15 ms con We Cache** contra **670–855 ms sin cache**. La cache del hosting sola también responde rápido (**~11 ms**), pero el puntaje no se mueve (**40 mobile / 43 desktop**). Todo, con gráficos y tablas, en [Resultados](#resultados).

---

## Resultados

Los dos sitios medidos se publican sin nombre, como **Sitio A** y **Sitio B**:

| | Qué es | Stack |
|---|---|---|
| **Sitio A** | sitio institucional con catálogo de productos | WordPress + Divi, SiteGround |
| **Sitio B** | sitio de marca con catálogo y actividades | WordPress + Divi, SiteGround |

### Cómo se midió

- **PageSpeed Insights (laboratorio), mediana de 3 corridas**, sobre la home de cada sitio, mismo build y misma ventana horaria para todas las mediciones de cada sitio.
- **TTFB medido desde el servidor**, no desde una oficina con latencia, mediana de 5 pedidos.
- Los números son de **laboratorio, no de campo**: sirven para comparar escenarios del mismo sitio, no para prometer lo que va a ver cada visitante.

Los gráficos de esta sección se generan desde `docs/data/performance.json` con `php scripts/build-readme-charts.php`: sumar un escenario es editar el JSON y volver a correr el script.

### Escenarios

| Escenario | Qué había en el sitio |
|---|---|
| **Sin cache** | We Cache desactivado y sin cache del hosting (`x-proxy-cache: MISS`). |
| **Solo cache del hosting (SiteGround)** | We Cache y el plugin optimizador del hosting desactivados; la cache dinámica del hosting sirviendo (`x-proxy-cache: HIT`, también para las URLs con parámetros `utm` que pide PageSpeed). HTML sin ninguna optimización. |
| **Cache del hosting + plugin anterior** | La cache del hosting de SiteGround activa (`x-proxy-cache: HIT`) más el plugin de cache anterior. |
| **We Cache** | We Cache 1.0.1 sirviendo las páginas. |

Cada sitio tiene los escenarios que se midieron: el **Sitio A** se midió **sin cache**, **con sólo la cache del hosting** y **con We Cache**; el **Sitio B**, con la **cache del hosting más el plugin anterior** y **con We Cache**. Lo que no se midió está en [Lo que todavía no está medido](#lo-que-todavía-no-está-medido): **no hay ningún número de WP Rocket en esta página**.

### Puntaje de rendimiento · mobile

![Puntaje de rendimiento mobile: Sitio A 46 sin cache, 40 con la cache del hosting sola y 76 con We Cache; Sitio B 57 con la cache del hosting más el plugin anterior contra 70 con We Cache](assets/score-mobile.svg)

| Sitio | Escenario | Puntaje |
|---|---|---|
| Sitio A | Sin cache | 46 |
| Sitio A | Solo cache del hosting (SiteGround) | 40 |
| Sitio A | We Cache | **76** |
| Sitio B | Cache del hosting + plugin anterior | 57 |
| Sitio B | We Cache | **70** |

*Sitio A y Sitio B · home · mobile · puntaje de rendimiento de PageSpeed Insights (laboratorio), mediana de 3 corridas.*

### Puntaje de rendimiento · desktop

![Puntaje de rendimiento desktop: Sitio A 40 sin cache, 43 con la cache del hosting sola y 76 con We Cache; Sitio B 38 con la cache del hosting más el plugin anterior contra 73 con We Cache](assets/score-desktop.svg)

| Sitio | Escenario | Puntaje |
|---|---|---|
| Sitio A | Sin cache | 40 |
| Sitio A | Solo cache del hosting (SiteGround) | 43 |
| Sitio A | We Cache | **76** |
| Sitio B | Cache del hosting + plugin anterior | 38 |
| Sitio B | We Cache | **73** |

*Sitio A y Sitio B · home · desktop · puntaje de rendimiento de PageSpeed Insights (laboratorio), mediana de 3 corridas.*

### Qué muestra la cache del hosting sola

El Sitio A se midió también con **sólo la cache del hosting**: We Cache y el plugin optimizador del hosting desactivados, la cache dinámica de SiteGround sirviendo (`x-proxy-cache: HIT`, también para las URLs con parámetros `utm` que pide PageSpeed) y el HTML sin ninguna optimización.

- **El servidor ya responde rápido**: TTFB de ~11 ms, prácticamente el mismo que los 13–15 ms de We Cache.
- **Pero el navegador recibe el mismo HTML de siempre**: el puntaje queda en el nivel de «sin cache» (mobile 40 contra 46; desktop 43 contra 40), con TBT de 700 ms mobile y 380 ms desktop, y CLS de 0,341 en mobile.
- **We Cache consigue las dos cosas**: la misma respuesta rápida del servidor (13–15 ms) y la página optimizada (76/76 de puntaje, TBT 20 ms mobile y 10 ms desktop, CLS 0 en mobile).

Una cache que sólo guarda el HTML cambia **cuándo llega** la página, no **cuánto trabajo le queda** al navegador. Eso es lo que mide el puntaje de PageSpeed, y es lo que el optimizador de We Cache cambia al guardar.

### Total Blocking Time · mobile

![Total Blocking Time mobile: Sitio A 320 ms sin cache, 700 ms con la cache del hosting sola y 20 ms con We Cache; Sitio B 330 ms con la cache del hosting más el plugin anterior contra 0 ms con We Cache](assets/tbt-mobile.svg)

| Sitio | Escenario | TBT |
|---|---|---|
| Sitio A | Sin cache | 320 ms |
| Sitio A | Solo cache del hosting (SiteGround) | 700 ms |
| Sitio A | We Cache | **20 ms** |
| Sitio B | Cache del hosting + plugin anterior | 330 ms |
| Sitio B | We Cache | **0 ms** |

*Sitio A y Sitio B · home · mobile · Total Blocking Time de PageSpeed Insights (laboratorio), mediana de 3 corridas.*

### Largest Contentful Paint · mobile

![Largest Contentful Paint mobile: Sitio A 13,4 s sin cache, 13,7 s con la cache del hosting sola y 6,5 s con We Cache; Sitio B 19,0 s con la cache del hosting más el plugin anterior contra 7,9 s con We Cache](assets/lcp-mobile.svg)

| Sitio | Escenario | LCP |
|---|---|---|
| Sitio A | Sin cache | 13,4 s |
| Sitio A | Solo cache del hosting (SiteGround) | 13,7 s |
| Sitio A | We Cache | **6,5 s** |
| Sitio B | Cache del hosting + plugin anterior | 19,0 s |
| Sitio B | We Cache | **7,9 s** |

*Sitio A y Sitio B · home · mobile · Largest Contentful Paint de PageSpeed Insights (laboratorio), mediana de 3 corridas.*

### TTFB medido en el servidor

![TTFB: Sitio A 13–15 ms con We Cache, ~11 ms con la cache del hosting sola y 670–742 ms sin cache; Sitio B 15–18 ms con We Cache contra ~855 ms sin cache](assets/ttfb.svg)

| Sitio | Con We Cache | Solo cache del hosting | Sin cache |
|---|---|---|---|
| Sitio A | **13–15 ms** | ~11 ms | 670–742 ms |
| Sitio B | **15–18 ms** | — | ~855 ms |

*Sitio A y Sitio B · home · TTFB (tiempo hasta el primer byte) medido desde el servidor, mediana de 5 pedidos.*

### Todos los números

**Sitio A · mobile** — PageSpeed Insights (laboratorio), mediana de 3 corridas.

| Escenario | Puntaje | LCP | FCP | TBT | CLS | Speed Index |
|---|---|---|---|---|---|---|
| Sin cache | 46 | 13,4 s | — | 320 ms | 0,372 | 3,3 s |
| Solo cache del hosting (SiteGround) | 40 | 13,7 s | 1,2 s | 700 ms | 0,341 | 3,8 s |
| We Cache | **76** | **6,5 s** | — | **20 ms** | **0** | — |

**Sitio A · desktop** — PageSpeed Insights (laboratorio), mediana de 3 corridas.

| Escenario | Puntaje | LCP | FCP | TBT | CLS | Speed Index |
|---|---|---|---|---|---|---|
| Sin cache | 40 | 1,6 s | — | 190 ms | 0,041 | 1,0 s |
| Solo cache del hosting (SiteGround) | 43 | 1,7 s | 0,3 s | 380 ms | 0,047 | 0,8 s |
| We Cache | **76** | **1,3 s** | — | **10 ms** | **0,019** | — |

**Sitio B · mobile** — PageSpeed Insights (laboratorio), mediana de 3 corridas.

| Escenario | Puntaje | LCP | FCP | TBT | CLS | Speed Index |
|---|---|---|---|---|---|---|
| Cache del hosting + plugin anterior | 57 | 19,0 s | 2,3 s | 330 ms | 0,005 | 8,1 s |
| We Cache | **70** | **7,9 s** | 2,3 s | **0 ms** | 0,005 | **5,0 s** |

**Sitio B · desktop** — PageSpeed Insights (laboratorio), mediana de 3 corridas.

| Escenario | Puntaje | LCP | FCP | TBT | CLS | Speed Index |
|---|---|---|---|---|---|---|
| Cache del hosting + plugin anterior | 38 | 1,5 s | — | 580 ms | 0,005 | 0,9 s |
| We Cache | **73** | **1,3 s** | **0,4 s** | **0 ms** | 0,005 | **0,6 s** |

`—` = no medido en ese escenario. CLS es un índice, no una duración: 0 es lo mejor posible.

### Lo que todavía no está medido

- **WP Rocket**: no se midió. Cuando haya una medición de WP Rocket en el mismo sitio, con la misma ventana y la misma metodología, se agrega a los gráficos y a las tablas. Hasta entonces esta página no publica ningún número de WP Rocket ni hace afirmaciones sobre sus funciones.
- **Cache del hosting sola en el Sitio B**: se midió en el Sitio A (ver [Qué muestra la cache del hosting sola](#qué-muestra-la-cache-del-hosting-sola)); en el Sitio B no se midió. Su escenario «antes» es **cache del hosting + plugin anterior**, nunca «cache del hosting» a secas.
- **Datos de campo (CrUX)**: no se usan. Todo lo de esta página es laboratorio.

### Comparación con la cache del hosting (cualitativa)

Lo que sigue son hechos del funcionamiento del plugin, no una medición. Esta tabla no incluye a WP Rocket: no se midió y no se afirma nada sobre sus funciones.

| | Cache del hosting (SiteGround) | We Cache |
|---|---|---|
| Qué guarda | Lo que se configure en el panel del hosting | El HTML de las páginas para visitantes anónimos, una copia por variante de dispositivo |
| Optimización del HTML | La que ofrezca el panel del hosting | Al guardar: imagen LCP, lazyload, dimensiones, fuentes, minificación de CSS/JS, CSS asíncrono, `defer` y retraso de terceros |
| Purga | Su panel, o `wp sg purge` | Por contenido, desde `wp-admin` o WP-CLI; además avisa a la cache del hosting por su API pública cuando existe |
| `WP_CACHE` | Puede escribir la línea | La toma prestada y la devuelve tal como estaba al desactivar o desinstalar |
| Otros plugins de cache | No los ve | Detecta el drop-in de otro plugin, **no lo toca**, y ofrece reemplazarlo como acción explícita, destructiva y confirmada |
| Configuración y verificación | Panel del hosting | Nueve pestañas en `wp-admin` más WP-CLI, con un diagnóstico de cuatro estados donde «No verificable» nunca es un OK |

### Calidad de la entrega

- **Tests**: 844 tests / 4522 aserciones en la suite del plugin + 175 tests / 749 aserciones en la del drop-in (`composer test`).
- **Lint**: PHP_CodeSniffer con WordPress-Extra, 0 hallazgos. **PHPStan nivel 6**, sin errores.
- **PHP 8.0**: cada archivo publicado compila en un PHP 8.0 real.
- **En vivo**: gate HTTP y QA humana en PASS en los dos sitios (banner de cookies, menú móvil, sin errores de consola, y los tags de terceros recién después de interactuar).

---

## Cómo funciona

![Diagrama: el visitante llega al servidor y el drop-in entrega el HTML cacheado en ~15 ms; si no hay copia, WordPress y la base de datos responden en ~700–850 ms y la página se optimiza una sola vez al guardarse](assets/como-funciona.svg)

1. **Se genera una vez.** La primera visita anónima renderiza la página con WordPress; antes de guardarla, el HTML pasa por el optimizador (imagen LCP, lazyload, dimensiones, fuentes, minificación, CSS asíncrono, `defer`, retraso de terceros, `preconnect`).
2. **Se guarda en disco**, una copia por variante de dispositivo (escritorio y móvil). La variante se decide al guardar, nunca al servir.
3. **Se sirve sin arrancar WordPress.** En un acierto, el drop-in `advanced-cache.php` entrega el archivo desde `wp-content/cache/we-cache/` en los ~15 ms medidos. Si además se activan las copias estáticas (opción apagada por defecto), el servidor entrega el HTML sin ejecutar PHP.
4. **Se invalida por contenido.** Editar una entrada, comentar, cambiar un menú, un widget, una taxonomía o un adjunto purga sólo las claves que corresponden, en las dos variantes, y avisa a la cache del hosting cuando existe.
5. **Se verifica.** El panel, el aviso del admin, Site Health y `wp we-cache status` leen la misma respuesta: «sirviendo cache» sólo con `WP_CACHE` en true, el drop-in propio instalado y el motor encendido.

El plugin no toca la base de datos, el tema ni el diseño, no borra `et-cache/` de Divi y no cambia opciones de otros plugins: los detecta y te dice qué hacer.

---

## Funciones

Todo se administra desde **Herramientas → We Cache** (nueve pestañas) y desde WP-CLI. Cada formulario lleva su propio nonce y las acciones destructivas, además, una confirmación que se verifica en el servidor. En las tablas, **Por defecto** dice qué viene activado al instalar; el detalle de cada opción, con su clave y su nivel de riesgo, está en el [manual completo](plugin/README.md).

### Panel

Modo actual (sirviendo, sólo-log, encendido sin tráfico, `not-serving` con el requisito que falta, drop-in ajeno o falta `WP_CACHE`), páginas guardadas, tamaño, generación, estado del drop-in y requisitos del entorno. Desde acá salen los botones de motor, purga y registro.

### Cache

| Opción | Por defecto | Qué hace |
|---|---|---|
| Tiempo de vida de las páginas (`cache.ttl`) | 36000 s (10 h) | Cuánto se guarda una página antes de volver a generarse. `0` no vence nunca y no se recomienda: los nonces de algunos plugins dejan de valer. |
| Cache separada para móviles (`cache.mobile_variant`) | **Activado** | Una copia distinta para celulares. Con Divi es obligatorio: el tema entrega otra imagen y otro CSS al móvil. |
| Parámetros de URL que no cambian la página (`cache.ignored_query_params`) | `utm_*`, `gclid`, `gbraid`, `wbraid`, … | Los parámetros de campaña caen en la misma página cacheada en vez de generar una copia por variante. |
| Cookies que nunca reciben cache (`cache.bypass_cookies`) | Sesión y contraseña, más `pll_language` y `wpml_`/`_icl_*` | Quien tenga una de estas cookies recibe la página generada por WordPress. Las cuatro de sesión y contraseña son obligatorias: el panel puede agregar, nunca quitar. |
| Cookies que separan copias (`cache.vary_cookies`) | — | La página se guarda en una copia por combinación de estas cookies (idioma, moneda). No es para excluir visitantes. |

### Archivos (CSS y JS)

| Opción | Por defecto | Qué hace |
|---|---|---|
| Minificar CSS y JavaScript (`optimizer.minify.enabled`) | Desactivado | Entrega el CSS y el JS propios del sitio en versiones más livianas, servidas desde la carpeta de cache. No toca otros dominios ni lo que ya está minificado. |
| Tamaño máximo por archivo (`optimizer.minify.max_bytes`) | 2 MB | Arriba de este tamaño el archivo se deja como está. Protege la memoria del servidor. |
| Archivos que no se minifican (`optimizer.minify.exclude_patterns`) | — | Fragmentos de URL, uno por línea. |
| Cargar el CSS sin bloquear (`optimizer.css_async.enabled`) | Desactivado | La página se muestra antes de que lleguen todas las hojas. Se agrega un `<noscript>` de respaldo. |
| Modo de CSS asíncrono (`optimizer.css_async.mode`) | `patterns` | Por patrón es seguro y selectivo; «todo salvo el crítico» necesita que pegues el CSS crítico. |
| Hojas no críticas (`optimizer.css_async.patterns`) | — | Fragmentos de URL, uno por línea (`swiper`, `animate.css`). Nunca el CSS del tema. |
| CSS crítico (`optimizer.css_async.critical_css`) | — | Reglas que se insertan en el `<head>` para que la parte visible se pinte al instante. |
| Nunca diferir (`optimizer.css_async.keep_blocking`) | `style.css`, `et-core-unified` | Fragmentos que siguen bloqueando aunque el modo sea «todo asíncrono». Protege el CSS de Divi. |
| Hojas que nunca se tocan (`optimizer.css_async.exclude_patterns`) | — | Fragmentos de URL, uno por línea. |
| Content-Security-Policy del sitio (`optimizer.css_async.csp`) | — | Campo oculto: lo completa el diagnóstico con el header real. Con CSP estricta se usa `css-loader.js` en lugar del `onload` en línea. |
| Diferir JavaScript (`optimizer.js_defer.enabled`) | Desactivado | Los scripts se descargan en paralelo y se ejecutan después del HTML. Nunca se difieren jQuery, el consentimiento ni los scripts con código en línea pegado. |
| Scripts que no se difieren (`optimizer.js_defer.exclude_patterns`) | `jquery`, `jquery-migrate`, `webtoffee`, `cookie-consent`, `gcm.min.js`, `cookieyes` | Fragmentos de URL, uno por línea. |
| Terceros que no se difieren (`optimizer.js_defer.external_patterns`) | GTM, GA, Facebook, Crazy Egg, Hotjar, Clarity, TikTok, LinkedIn, Bing | Los que quedan para el retraso hasta la interacción. |
| Diferir también los scripts externos (`optimizer.js_defer.defer_external`) | Desactivado | Apagado, los terceros se retrasan en vez de descargarse durante la carga. |
| Retrasar scripts de terceros (`optimizer.js_delay.enabled`) | Desactivado | GTM, píxeles y chats no se descargan hasta que el visitante toca la página. Es la mayor mejora y la que más hay que probar. |
| Modo de retraso (`optimizer.js_delay.mode`) | `whitelist` | Sólo la lista blanca retrasa terceros conocidos. «Todo salvo las exclusiones» es avanzado. |
| Segundos de espera (`optimizer.js_delay.timeout`) | 10 s | Si nadie interactúa, los scripts se cargan igual después de estos segundos. `0` = sólo con interacción. |
| Terceros que se retrasan (`optimizer.js_delay.whitelist`) | `googletagmanager.com`, `google-analytics.com`, … | Dominios o fragmentos, uno por línea. |
| Nunca retrasar (`optimizer.js_delay.never_delay`) | Consentimiento (WebToffee, CookieYes, Cookiebot, Complianz, Borlabs, OneTrust, Iubenda, Termly, Usercentrics) y `gcm.min.js` | Consentimiento y todo lo que corre antes que los tags. Un valor vacío retrasa todo lo demás. |
| Código en línea de terceros (`optimizer.js_delay.inline_patterns`) | `gtm.start`, `googletagmanager.com`, `gtag(`, `dataLayer.push`, … | Fragmentos del código en línea que arma el pedido de un tercero. |
| Modo seguro (`optimizer.js_delay.safe_mode`) | **Activado** | En modo avanzado deja afuera jQuery, WordPress, el tema y el consentimiento. Dejalo activado. |
| URL del loader de retraso (`optimizer.js_delay.loader_url`) | vacío | Vacío usa el loader que trae el plugin. Sólo cambialo si servís el archivo desde un CDN propio. |

### Medios

| Opción | Por defecto | Qué hace |
|---|---|---|
| Imagen LCP (`media.lcp_enabled`) | **Activado** | Marca como prioritaria la imagen más grande del primer pantallazo (no la primera del HTML), la saca del lazyload y la precarga. En Divi elige la imagen de cada dispositivo leyendo el JSON multi-view. |
| URL manual de la imagen LCP (`media.lcp_image_url`) | — | Sólo si la detección automática falla. Tiene prioridad sobre la detección. |
| Imágenes prioritarias (`media.lcp_priority_images`) | 1 | Cuántas imágenes de arriba se cargan sin diferir. 1 es lo recomendado. |
| Ancho de la variante móvil (`media.mobile_max_width`) | 980 px | Ancho máximo de la cache móvil. Con Divi, 980. |
| Diferir imágenes (`media.lazyload_enabled`) | **Activado** | Carga las imágenes e iframes fuera de pantalla cuando el visitante llega. La principal y las primeras N nunca se difieren. |
| Imágenes sin diferir (`media.lazyload_skip_images`) | 1 | Cuántas imágenes de arriba se cargan siempre. |
| Diferir fondos (`media.lazyload_backgrounds`) | Desactivado | También difiere las imágenes de fondo. Hasta que carga el script, el fondo se ve liso. |
| Exclusiones (`media.lazyload_exclusions`) | `et_pb_slider` | Clases CSS que nunca se optimizan, una por línea. El slider de Divi mide sus diapositivas antes de que las imágenes diferidas tengan tamaño. |
| Completar dimensiones faltantes (`media.dimensions_enabled`) | **Activado** | Completa `width`/`height` de imágenes locales para que el navegador reserve el espacio (CLS). |

### Fuentes

| Opción | Por defecto | Qué hace |
|---|---|---|
| Optimizar fuentes (`media.fonts_enabled`) | **Activado** | Precarga las fuentes del primer render y agrega `font-display: swap` a las locales. |
| Precargar fuentes (`media.fonts_preload`) | — | Una URL por línea. El botón *Detectar fuentes del primer render* propone las del `body` y los títulos. |
| Google Fonts local (`media.fonts_google_local`) | Desactivado | Activalo cuando las fuentes de Google ya estén alojadas en el sitio: quita el preconnect y el stylesheet remotos. |
| font-display: swap (`media.font_display_swap`) | **Activado** | El texto se ve con la fuente del sistema mientras llega la del diseño. |
| Preconnect y dns-prefetch (`media.resource_hints_enabled`) | **Activado** | Abre la conexión con los hosts que la página realmente usa. Un host cuyos scripts están retrasados no se preconnecta. |
| Preconnect (`media.preconnect_hosts`) | — | Un host por línea. |
| DNS-prefetch (`media.dns_prefetch_hosts`) | — | Un host por línea, para conexiones que se abren más tarde. |
| Hosts retrasados (`media.delayed_hosts`) | — | Campo oculto: lo escribe el optimizador con los hosts que nunca se preconnectan. |

### Precarga

| Opción | Por defecto | Qué hace |
|---|---|---|
| Precargar después de purgar (`preload.enabled`) | **Activado** | Después de una purga el plugin pide en segundo plano las páginas del sitemap. Nunca lo hace durante una visita. |
| URL del sitemap (`preload.sitemap`) | vacío | Vacío: se usa `/sitemap_index.xml`, `/wp-sitemap.xml` o `/sitemap.xml`, el primero que exista. |
| Verificar el certificado TLS en la precarga (`preload.sslverify`) | **Activado** | Dejalo activado. Apagalo sólo en desarrollo con certificado autofirmado. |

### Avanzado

| Opción | Por defecto | Qué hace |
|---|---|---|
| Cache-Control de las páginas (`cache.cache_control`) | `max-age=0, must-revalidate` | Lo que el navegador guarda de un HTML servido por el motor. Revalida siempre: nunca muestra una copia vieja. |
| s-maxage para el proxy del hosting (`cache.s_maxage`) | 0 (no se manda) | No lo actives sin verificar que la purga llega a ese proxy. |
| Tamaño máximo de la cache (`cache.max_bytes`) | 500 MB | Cuando el árbol de páginas supera este tamaño, el recolector borra las más viejas. |
| Confiar en el proxy del hosting (`cache.trusted_proxy`) | Desactivado | Usa `X-Forwarded-Proto` para decidir el esquema. Sólo detrás de un proxy o CDN de confianza. |
| Dominios propios adicionales (`cache.hosts_extra`) | — | Un dominio por línea. El motor sólo sirve cache para esos hosts: nunca para un dominio ajeno. |
| Cache del navegador para archivos estáticos (`server.browser_cache.enabled`) | Desactivado | Le dice al navegador que guarde imágenes, fuentes, CSS y JS. Escribe un bloque marcado en `.htaccess` o muestra el snippet de nginx. |
| Cuánto guardar imágenes y fuentes (`server.browser_cache.images_fonts_max_age`) | 10368000 s (120 días) | Entre 4 meses y 1 año. Si cambiás un logo, cambiá también su nombre. |
| Cuánto guardar CSS y JS (`server.browser_cache.assets_max_age`) | 31536000 s (1 año) | Entre 4 meses y 1 año. |
| Comprimir respuestas (`server.browser_cache.compression`) | **Activado** | Compresión del servidor para CSS, JS, JSON y SVG. Si el proxy ya comprime, se puede apagar. |
| Servir el HTML sin PHP (`server.static_html.enabled`) | Desactivado | El servidor entrega la página ya generada. Con cache móvil activa no se instala: el servidor no puede elegir la variante. Al apagarlo se borran las copias y el guard de la carpeta, no sólo las reglas. |
| Guardar una copia comprimida `.gz` (`server.static_html.precompress`) | **Activado** | Guarda un `.gz` al lado de cada página. Necesita `mod_mime` (Apache) o `gzip on` (nginx). |
| Variante móvil de las copias estáticas (`server.static_html.mobile_variant`) | Desactivado | Campo oculto: lo mantiene la integración a partir de la cache móvil. Con variante móvil activa, las copias estáticas no se generan. |

### Diagnóstico

Requisitos del entorno (PHP, WordPress, `WP_CACHE`, drop-in, permisos, espacio, guards, exposición, plugins de otros), verificación de headers de estáticos por loopback, estado de las reglas del servidor, pipeline de optimización, contadores y registro de decisiones. Además, los snippets de nginx listos para copiar cuando el servidor no lee `.htaccess`.

Cada fila tiene cuatro estados: **OK**, **Atención**, **Falta** y **No verificable**. El último es el que más importa: un desafío antibot, un `403`, un `429` o un timeout nunca se muestran como aprobados.

### Herramientas

Exportar e importar ajustes en JSON (validado: tamaño, esquema, claves conocidas), restablecer valores por defecto, instalar/quitar/reemplazar el drop-in, encender y apagar el registro de decisiones de 24 h, y la lista de operaciones disponibles con su nonce y su confirmación.

### WP-CLI

```bash
wp we-cache status [--format=json]   # modo real, drop-in, páginas por variante, alarma
wp we-cache enable                  # repara WP_CACHE, instala el drop-in y enciende
wp we-cache disable                 # apaga sin borrar la configuración
wp we-cache purge [--all] [--url=/ruta/] [--post=<id>]
wp we-cache preload [--run] [--url=/ruta/]
wp we-cache diagnose [--format=json]
wp we-cache config get <clave>
wp we-cache config set <clave> <valor>
```

`wp we-cache enable` deja el sitio en condiciones de servir: escribe `define( 'WP_CACHE', true );` con respaldo de la línea previa y sin tocar ninguna otra línea, e instala el drop-in desde la plantilla del plugin si falta. Si `wp-config.php` no es escribible falla con un mensaje concreto y no instala nada.

`wp we-cache status` imprime el estado real, no el interruptor: `modo: serving` sólo cuando `WP_CACHE` es true, el drop-in es el nuestro y el motor está encendido; en cualquier otro caso dice `not-serving`, nombra el requisito que falta y devuelve exit code `1`, igual que `wp we-cache diagnose` cuando tiene requisitos sin cumplir. Sirve para monitoreo.

### Modelo de seguridad

| Riesgo | Cómo se cierra |
|---|---|
| Descargar el estado del plugin | Todo el estado son archivos `.php` con `<?php exit; ?>` adelante: devuelven `200` con cuerpo vacío incluso en un servidor que ignora `.htaccess`, más guards en cada directorio. |
| Servir una página cacheada a un visitante equivocado | Clave `sha1(esquema\|host\|ruta\|variante)`, lista blanca de hosts, cookies de sesión y contraseña siempre excluidas; `Authorization`, Basic Auth, previews, `DONOTCACHEPAGE`, páginas con contraseña y `POST` nunca se cachean. |
| `Host` ajeno leyendo la cache | El host entra en la clave y en la lista blanca. En las reglas del servidor el `Host` sólo se compara contra literales escapados, nunca se interpola en una ruta. |
| Path traversal (`//`, `%2e`, `%2f`, `..`, no ASCII) | Se rechaza en la ruta canónica del motor y en el escritor de copias estáticas, con test. |
| Purgar de más o de menos | La purga deriva las mismas claves que el motor, recorre las dos variantes y todos los esquemas, y con `vary_cookies` borra todas las combinaciones leyendo el sidecar. |
| Un `.htaccess` roto por el plugin | Bloques marcados e idempotentes, respaldo del archivo completo, escritura atómica; nunca crea el archivo y al desactivar queda byte a byte como estaba. |
| Un optimizador roto rompiendo la página | El pipeline corre al guardar, atrapa cualquier `Throwable` y guarda el HTML original. |
| Permisos en `wp-admin` | Capability antes del nonce, nonce por operación, confirmación explícita en las destructivas. |
| Inyección por datos guardados | Todo se sanea al guardar y se escapa al imprimir; el import valida esquema, tope de 64 KB y claves conocidas. |
| Dependencias de terceros | Una sola librería (`matthiasmullie/minify`, MIT), vendorizada y prefijada en `WeCache\Vendor\`, con manifest de hashes y verificación por script. |

Lo que el plugin no puede garantizar: que un CDN delante cachee HTML sin que la purga lo alcance, que LiteSpeed lea las reglas igual que Apache (por eso la verificación por loopback) y que el hosting permita `AllowOverride`.

### Convivencia con SiteGround y otras caches

Regla general: **un solo dueño del HTML**. El plugin detecta a los demás y te dice qué hacer; nunca cambia sus opciones.

- **`WP_CACHE`**: si SiteGround ya definió la línea, el plugin la toma y anota la línea exacta. Al desactivar o desinstalar **la devuelve como estaba**, con su comentario.
- **`siteground_optimizer_file_caching`**: si está en `1`, Speed Optimizer reescribe `advanced-cache.php` y el motor deja de servir. El diagnóstico lo marca como bloqueante y el watchdog diario avisa.
- **nginx de SiteGround**: cachea las respuestas del sitio aunque sus opciones estén en `0`. Después de una purga, el plugin avisa por la API pública de SiteGround; si la API no está disponible, se degrada sin romper. Para invalidar a mano: `wp sg purge`.
- **Otras caches de página** (WP Rocket, LiteSpeed Cache, W3TC, Swift): el drop-in tiene marcador de propiedad. Si lo administra otro plugin, We Cache **no lo toca** y ofrece «Reemplazar el drop-in de otro plugin» como acción explícita, destructiva y confirmada.
- Nunca borra `et-cache/` de Divi, ni `wp-content/cache/` de otros plugins, ni la cache de objetos.

---

## Instalación

### Subir el zip

1. Descargá `we-cache.zip` desde [Releases](https://github.com/MBilelloWearewe/We_Cache/releases).
2. En `wp-admin`: **Plugins → Añadir nuevo → Subir plugin**, elegí el zip, **Instalar ahora** y **Activar**.
3. **Herramientas → We Cache → Diagnóstico**: resolvé lo que esté en rojo. Un renglón «No verificable» nunca es un OK.
4. **Herramientas → We Cache → Herramientas**: *Instalar el drop-in* y después *Activar el motor*. El botón de activar está deshabilitado mientras haya requisitos sin cumplir.
5. Navegá el sitio como visitante anónimo: la primera visita genera y guarda, la segunda se sirve desde cache. Con `WE_CACHE_DEBUG` definido en `wp-config.php`, la respuesta trae `X-We-Cache: hit|miss` y `Age`.

El zip tiene la estructura que espera WordPress (`we-cache.php`, `autoload.php`, `includes/`, `src/`, `vendor-prefixed/`, `assets/`, `drop-in/`, `languages/`). No hace falta Composer ni Node: la única librería viaja prefijada en `WeCache\Vendor\`.

### WP-CLI

```bash
wp plugin install https://github.com/MBilelloWearewe/We_Cache/releases/latest/download/we-cache.zip --activate
wp we-cache enable     # repara WP_CACHE, instala el drop-in y enciende el motor
wp we-cache diagnose   # requisitos, headers y proxy; exit 1 si falta algo
wp we-cache status     # modo real: serving, o not-serving y qué falta
```

### Requisitos

| Requisito | Mínimo | Notas |
|---|---|---|
| PHP | 8.0 | El plugin usa `str_contains`, `match` y tipos estrictos. Probado en 8.1 y 8.3; cada archivo publicado compila en 8.0. |
| WordPress | 6.4 | El optimizador reescribe HTML con `WP_HTML_Tag_Processor`, no con regex sobre markup. |
| Escritura en `wp-content` | sí | El estado vive en `wp-content/cache/we-cache/config.php`. |
| `WP_CACHE` | lo define el plugin | Si `wp-config.php` no es escribible, el panel te muestra la línea exacta para pegar. |
| Drop-in | lo instala el plugin | `wp-content/advanced-cache.php`, con marcador propio y actualización atómica. |
| Servidor | Apache, LiteSpeed, nginx, IIS | Sin `.htaccess` funciona igual, con un snippet que se copia una vez. |

Extensiones de PHP: ninguna obligatoria más allá de las que WordPress ya pide. Para la copia `.gz` opcional se usa `mod_mime` (Apache) o `gzip on` (nginx).

### Compatibilidad

- **Probado en vivo** en dos sitios WordPress + Divi sobre SiteGround, y en local (`wp-env`) con WordPress 7.1 / PHP 8.3 y WordPress 6.4 / PHP 8.1.
- **Apache 2.4 y nginx**: probados los bloques de `.htaccess` y el snippet; el plugin nunca crea `.htaccess` y, si no existe, lo dice.
- **WooCommerce**: hay rutas de código para WooCommerce (purga por cambio de stock y cookies de carrito en el bypass), pero **no se probaron en una tienda en vivo**. Si vas a cachear una tienda, probalo primero en staging.
- **Multisitio**: **no soportado en la v1**. El plugin lo detecta y no se activa.
- **AWS (ALB, CloudFront)**: funciona detrás de proxy, con tres ajustes: confiar en el proxy del hosting, dominios propios adicionales y `s-maxage` sólo si la purga llega al CDN.

### Actualizar

Subí la carpeta nueva y listo: el drop-in se reemplaza solo en la primera petición de admin o cron si quedó atrás, y el panel avisa si el número de revisión del archivo instalado no coincide con el del plugin.

### Desinstalar

Desinstalar desde `wp-admin` ejecuta `uninstall.php` y borra sólo lo que creó el plugin: el drop-in propio, el árbol `wp-content/cache/we-cache/`, los assets generados, los bloques marcados de `.htaccess`, los eventos de cron y sus opciones. La línea `WP_CACHE` se quita si la agregó el plugin, o se restaura tal como estaba si la había tomado prestada. No toca la base de datos (más allá de sus opciones), el tema, Divi (`et-cache/`) ni otros plugins.

---

## Changelog

Ver [CHANGELOG.md](CHANGELOG.md). Última versión: **1.0.1** (2026-12-01), con las correcciones que aparecieron al instalar la 1.0.0 en sitios reales: `enable` y la activación se reparan solas, el estado ya no miente, el diagnóstico detecta la cache del hosting por cabeceras, Divi deja de vaciar toda la cache al crear el CSS de una página nueva, y el temporal de `wp-config.php` ya no es legible por HTTP.

## Licencia

GPL-2.0-or-later · Copyright (C) 2026 WeareWe.

Este plugin se distribuye bajo la GNU General Public License, versión 2 o cualquier versión posterior: se puede usar, estudiar, modificar y redistribuir con la misma licencia. El texto completo está en <https://www.gnu.org/licenses/old-licenses/gpl-2.0.html>.

Licenciamiento, soporte comercial e implementación a medida: escribinos a [hola@wearewe.one](mailto:hola@wearewe.one) o en <https://wearewe.one/#contacto>.

---

## Sobre WeareWe

<a href="https://wearewe.one/"><img src="assets/wearewe-logo.png" alt="WE — Agencia Digital" width="160"></a>

**WE** es una agencia de branding y plataformas digitales. En sus palabras: *"En WE activamos la integración potenciando marca, marketing, tecnología y datos, para que cada acción tenga impacto y cada área trabaje en la misma dirección."*

We Cache nace del área de **Plataformas Digitales** (diseño y desarrollo web, mantenimiento web, ciberseguridad, integraciones e infraestructura): es la herramienta que usamos para que los sitios WordPress que construimos y mantenemos carguen rápido sin depender de servicios externos.

Otras áreas: **Branding y Estrategia**, **Growth** (Paid Media, SEO & GEO, CRO, Analytics) e **IA y Automatización**.

- Web: <https://wearewe.one/>
- Contacto: [hola@wearewe.one](mailto:hola@wearewe.one)

*Si tu empresa necesita ordenar su ecosistema digital, hablemos.*

---

Hecho por [WeareWe](https://wearewe.one/).
