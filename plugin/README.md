# We Cache

Cache de página propia para WordPress: genera, optimiza, sirve e invalida el HTML
dentro del sitio, sin CDN, sin servicios externos y sin depender de `wp-cron`.
Reemplaza a WP Rocket en un hosting cualquiera, con una diferencia deliberada: lo
que hace se puede ver, medir y revertir desde `wp-admin`.

- **Versión**: `1.0.1`. La `1.0.0` fue la primera versión revisada y validada
  (plan completo, QA humana y revisión de seguridad); la `1.0.1` corrige los problemas
  que aparecieron al instalarla en sitios reales (ver `CHANGELOG.md` en la raíz del
  repositorio). Todo lo que describe este documento ya está en el código.
- **Requiere**: WordPress 6.4+ · PHP 8.0+
- **Licencia**: GPL-2.0-or-later
- **Dominio de texto**: `we-cache`

---

## Índice

1. [Qué hace y qué no hace](#1-qué-hace-y-qué-no-hace)
2. [Requisitos](#2-requisitos)
3. [Instalación](#3-instalación)
4. [Apache y LiteSpeed](#4-apache-y-litespeed)
5. [nginx](#5-nginx)
6. [AWS: ALB, CloudFront y proxies](#6-aws-alb-cloudfront-y-proxies)
7. [El panel: las nueve pestañas](#7-el-panel-las-nueve-pestañas)
8. [WP-CLI](#8-wp-cli)
9. [Modelo de seguridad](#9-modelo-de-seguridad)
10. [Convivencia con SiteGround Optimizer y otras caches](#10-convivencia-con-siteground-optimizer-y-otras-caches)
11. [Solución de problemas](#11-solución-de-problemas)
12. [Desinstalación](#12-desinstalación)
13. [Cómo se construye y se prueba](#13-cómo-se-construye-y-se-prueba)

---

## 1. Qué hace y qué no hace

Qué hace:

- Guarda el HTML de las páginas para visitantes anónimos y lo sirve desde disco, sin
  arrancar WordPress cuando el servidor puede entregar una copia estática.
- Guarda **una copia por variante** de dispositivo (escritorio y móvil). La variante
  se decide al guardar, nunca al servir: el móvil de Divi necesita otro HTML.
- Optimiza **una sola vez, al guardar la página** (no en cada visita): imagen LCP,
  lazyload, dimensiones, fuentes, minificación de CSS/JS, CSS asíncrono, `defer`,
  retraso de terceros hasta la interacción y `preconnect`/`dns-prefetch`.
- Invalida sólo lo que corresponde cuando editás contenido, comentás, cambiás un
  menú, un widget, una taxonomía o un adjunto, y purga también en la cache del
  hosting cuando la hay (SiteGround incluido).
- Precarga el sitemap después de una purga, en lotes por cron, sin frenar visitas.
- Escribe las reglas de servidor de los archivos estáticos (`Cache-Control` largo y
  compresión) y, si lo pedís, las copias estáticas para servir el HTML sin PHP.
- Muestra qué está pasando: contadores reales (servidas, generadas, tasa de acierto,
  motivos de bypass), diagnóstico que nunca dice OK cuando no pudo verificar, y un
  registro de decisiones de 24 h que no guarda parámetros de URL ni IPs.
- Todo se administra desde `wp-admin` y desde WP-CLI. Se revierte con un clic.

Qué no hace, a propósito:

- No toca la base de datos, el tema ni el diseño. No borra `et-cache/` de Divi.
- No reescribe `wp-config.php` más allá de la línea `WP_CACHE` (y si la tomó
  prestada, la devuelve como estaba).
- No cambia opciones de otros plugins (D9): las detecta y te dice qué hacer.
- No manda datos a ningún lado. No hay teléfono a casa.

---

## 2. Requisitos

| Requisito | Mínimo | Notas |
|---|---|---|
| PHP | 8.0 | El plugin usa `str_contains`, `match` y tipos estrictos. Probado en 8.1 y 8.3. |
| WordPress | 6.4 | El optimizador reescribe HTML con `WP_HTML_Tag_Processor` (no hay regex sobre markup). |
| Escritura en `wp-content` | sí | El estado vive en `wp-content/cache/we-cache/config.php`. |
| `WP_CACHE` | lo define el plugin | Si `wp-config.php` no es escribible, el panel te muestra la línea exacta para pegar. |
| Drop-in | lo instala el plugin | `wp-content/advanced-cache.php`, con marcador propio y actualización atómica. |
| Servidor | Apache, LiteSpeed, nginx, IIS | Sin `.htaccess` funciona igual, con un snippet que copiás una vez. |

Extensiones de PHP: ninguna obligatoria más allá de las que WordPress ya pide. Para
la copia `.gz` opcional se usa `mod_mime` (Apache) o `gzip on` (nginx).

---

## 3. Instalación

1. Copiá la carpeta del build (`dist/we-cache/`) a `wp-content/plugins/we-cache/`.
   La estructura tiene que ser exactamente:

   ```
   wp-content/plugins/we-cache/we-cache.php
   wp-content/plugins/we-cache/autoload.php
   wp-content/plugins/we-cache/includes/…
   wp-content/plugins/we-cache/src/…
   wp-content/plugins/we-cache/vendor-prefixed/…
   wp-content/plugins/we-cache/assets/…
   wp-content/plugins/we-cache/drop-in/…
   ```

   No hace falta Composer, ni Node, ni `vendor/`: el build trae el cargador de
   clases (`autoload.php`) y la única librería que usa (`vendor-prefixed/`, con
   namespace propio `WeCache\Vendor\` y sus licencias).

2. Plugins → **Activar**. La activación: migra el estado de versiones anteriores,
   crea los guards de los directorios de cache, define `WP_CACHE` si puede y
   sincroniza las reglas de servidor que estén activadas.

3. Herramientas → **We Cache** → pestaña **Diagnóstico**: resolvé lo que esté en
   rojo. Un renglón «No verificable» nunca es un OK.

4. Pestaña **Herramientas** → *Instalar el drop-in*, y después *Activar el motor*.
   El botón de activar está deshabilitado mientras haya requisitos sin cumplir.

5. Navegá el sitio como visitante anónimo: la primera visita genera y guarda, la
   segunda se sirve desde cache. Con `WE_CACHE_DEBUG` en `wp-config.php` el
   response trae `X-We-Cache: hit|miss` y `Age`.

### Actualizar

Subí la carpeta nueva, y listo: el drop-in se reemplaza solo en la primera
petición de admin o cron si quedó atrás, y el número de revisión del archivo
instalado se compara con el del plugin (el panel avisa si no coincide).

---

## 4. Apache y LiteSpeed

Los dos leen `.htaccess`. El plugin escribe **bloques marcados** y no toca nada más:

```
# BEGIN We Cache
…
# END We Cache
# BEGIN We Cache Static
…
# END We Cache Static
```

- El bloque de estáticos (pestaña **Avanzado** → *Cache del navegador para archivos
  estáticos*) pone `Cache-Control` de 4 meses a 1 año a imágenes, fuentes, CSS y JS,
  más la compresión. No menciona `text/html`: el HTML lo decide el motor.
- El bloque de copias estáticas (*Servir el HTML sin PHP*) agrega la lista blanca de
  dominios y el `rewrite` al árbol `static/`. Nunca interpola `%{HTTP_HOST}`: el host
  de la petición sólo se compara contra el literal escapado, así que un `Host`
  ajeno no matchea ninguna regla y la petición sigue a WordPress.
- El plugin **nunca crea** `.htaccess`. Si no existe, el resultado es
  `missing-file` y el panel lo dice: crear el archivo del servidor es decisión del
  operador.
- Antes de reemplazar un bloque guarda el archivo completo anterior en
  `wp-content/cache/we-cache/private/htaccess-previous.txt` (con `<?php exit; ?>`
  adelante y permisos 0600), y escribe con temporal + `rename()`.
- Al desactivar y al desinstalar se quitan los dos bloques y el archivo queda byte a
  byte como estaba.

Verificación: pestaña **Diagnóstico** → *Cache del navegador para estáticos* pide un
archivo real de `uploads` por loopback y juzga los headers. Un `202` de antibot, un
`403`, un `429`, un `5xx` o un timeout son **No verificable**, nunca OK.

---

## 5. nginx

nginx no lee `.htaccess`, así que el plugin no escribe nada en el servidor: la
pestaña **Diagnóstico** muestra el snippet equivalente, listo para copiar.

- El bloque de estáticos va dentro del `server {}` del sitio.
- El de copias estáticas trae tres `map` (host → directorio, `$https` → sufijo,
  `$http_cookie` → privado) que van en `http {}`, y el resto dentro del `server {}`,
  **antes** del `try_files` del `location /` existente. Es un merge manual: el
  plugin no puede editar la configuración de nginx sin riesgo.
- La protección del estado del plugin (que `config.php` no se pueda descargar) no
  depende de `.htaccess`: el estado está en archivos `.php` con `<?php exit; ?>`,
  así que en nginx también devuelven `200` con cuerpo vacío.

---

## 6. AWS: ALB, CloudFront y proxies

El plugin funciona detrás de un balanceador o de un CDN, con tres ajustes que
importan:

1. **Confiar en el proxy del hosting** (`cache.trusted_proxy`, pestaña **Avanzado**).
   Con ALB/CloudFront el TLS termina en el proxy y PHP ve `http`; sin este ajuste se
   guardarían páginas con el esquema equivocado. Activalo sólo cuando el sitio está
   de verdad detrás de un proxy de confianza.
2. **Dominios propios adicionales** (`cache.hosts_extra`). El motor sólo sirve cache
   para los hosts de `home_url()`/`site_url()` y esta lista. Es una lista blanca: un
   `Host` ajeno no recibe cache del plugin, y tampoco puede hacerse pasar por el
   sitio para leer la cache.
3. **`s-maxage`** (`cache.s_maxage`) sólo si el CDN está delante *y* la purga llega a
   él. Un `s-maxage` sin purga es una página vieja que el plugin no puede borrar.
   CloudFront no se purga por API desde este plugin: si el CDN cachea HTML, la purga
   es responsabilidad del operador (y queda documentada como recomendación, no como
   promesa).

Recomendaciones para AWS:

- Terminá el TLS en el ALB y dejá que el origen sea Apache/nginx con el plugin.
- Si usás CloudFront, no caches `text/html` en el CDN salvo que tengas invalidación
  automática; dejá que el plugin (o las copias estáticas) sirvan el HTML.
- En ECS/EKS, `wp-content/cache/` tiene que estar en un volumen persistente; si es
  efímero, la cache se pierde en cada despliegue (funciona, pero no acelera nada).
- La copia estática acelera mucho en ALB → EC2: el `Try Files` de ALB no hace falta,
  la regla de Apache/nginx sirve el archivo.

---

## 7. El panel: las nueve pestañas

Herramientas → **We Cache** (en multisitio, Network Admin; requiere
`manage_network_options`). Cada formulario lleva su propio nonce y las acciones
destructivas, además, un campo de confirmación que se verifica en el servidor.

### Panel

Modo actual (sirviendo / solo-log / encendido sin tráfico / not-serving con el
requisito que falta / drop-in ajeno / falta `WP_CACHE`), páginas guardadas,
tamaño, generación, estado del drop-in y los requisitos del entorno. Los botones
de motor, purga y registro están acá. El panel, el aviso persistente, Site Health
y `wp we-cache status` leen la misma respuesta (`Admin::serving_state()`):
`sirviendo cache` sólo aparece con `WP_CACHE` en true, el drop-in instalado y
propio y el motor encendido.

### Cache

| Ajuste | Clave | Por defecto | Riesgo | Qué hace |
|---|---|---|---|---|
| Tiempo de vida de las páginas (segundos) | `cache.ttl` | 36000 | bajo | Cuánto tiempo se guarda una página antes de volver a generarse. `0` significa que no vence nunca y no se recomienda: los nonces que imprimen algunos plugins dejan de valer. |
| Cache separada para móviles | `cache.mobile_variant` | sí | medio | Guarda una copia distinta para celulares. Con Divi es obligatorio: el tema entrega otra imagen y otro CSS al móvil. Cambiarlo invalida la cache entera. |
| Parámetros de URL que no cambian la página | `cache.ignored_query_params` | `utm_*`, `gclid`, `gbraid`, `wbraid`, … | medio | Uno por línea. Los parámetros de campaña caen en la misma página cacheada en vez de generar una copia por variante. Un asterisco al final es prefijo. |
| Cookies que nunca reciben cache | `cache.bypass_cookies` | `wordpress_logged_in_`, `wordpress_sec_`, `wp-postpass_`, `wp-resetpass-`, `pll_language`, `wpml_`/`_icl_*` | alto | Prefijos de cookie, uno por línea. Quien tenga una de estas cookies recibe la página generada por WordPress. Las cuatro de sesión/contraseña son obligatorias: el panel puede agregar, nunca quitar. Las de Polylang y WPML vienen puestas: el tema lee el idioma de la cookie antes de renderizar y, sin ellas, la primera visita guardaba su idioma y se servía a todos.  |
| Cookies que separan copias | `cache.vary_cookies` | — | alto | Prefijos de cookie, uno por línea. La página se guarda en una copia por combinación de estas cookies (idioma, moneda). No es para excluir visitantes. |

### Archivos (CSS y JS)

| Ajuste | Clave | Por defecto | Riesgo | Qué hace |
|---|---|---|---|---|
| Minificar CSS y JavaScript | `optimizer.minify.enabled` | no | medio | Entrega el CSS y el JS propios del sitio en versiones más livianas, servidas desde la carpeta de cache. No toca otros dominios ni lo que ya está minificado. |
| Tamaño máximo por archivo (bytes) | `optimizer.minify.max_bytes` | 2097152 | bajo | Arriba de este tamaño el archivo se deja como está. Protege la memoria del servidor. |
| Archivos que no se minifican | `optimizer.minify.exclude_patterns` | — | bajo | Fragmentos de URL, uno por línea. |
| Cargar el CSS sin bloquear | `optimizer.css_async.enabled` | no | alto | La página se muestra antes de que lleguen todas las hojas. Se agrega un `<noscript>` de respaldo. |
| Modo de CSS asíncrono | `optimizer.css_async.mode` | `patterns` | medio | Por patrón es seguro y selectivo; «todo salvo el crítico» necesita que pegues el CSS crítico. |
| Hojas no críticas | `optimizer.css_async.patterns` | — | alto | Fragmentos de URL, uno por línea (`swiper`, `animate.css`). Nunca el CSS del tema: vas a ver la página sin estilos. |
| CSS crítico | `optimizer.css_async.critical_css` | — | medio | Reglas que se insertan en el `<head>` para que la parte visible se pinte al instante. |
| Nunca diferir | `optimizer.css_async.keep_blocking` | `style.css`, `et-core-unified` | medio | Fragmentos que siguen bloqueando aunque el modo sea «todo asíncrono». Protege el CSS de Divi. |
| Hojas que nunca se tocan | `optimizer.css_async.exclude_patterns` | — | bajo | Fragmentos de URL, uno por línea. |
| Content-Security-Policy del sitio | `optimizer.css_async.csp` | — | bajo | Campo oculto: lo completa el diagnóstico con el header real. Con CSP estricta se usa `css-loader.js` en lugar del `onload` en línea. |
| Diferir JavaScript | `optimizer.js_defer.enabled` | no | medio | Los scripts se descargan en paralelo y se ejecutan después del HTML. Nunca se difieren jQuery, el consentimiento ni los scripts con código en línea pegado. |
| Scripts que no se difieren | `optimizer.js_defer.exclude_patterns` | `jquery`, `jquery-migrate`, `/wp-includes/js/jquery/`, `webtoffee`, `cookie-consent`, `gcm.min.js`, `cookieyes` | bajo | Fragmentos de URL, uno por línea. |
| Terceros que no se difieren | `optimizer.js_defer.external_patterns` | GTM, GA, Facebook, Crazy Egg, Hotjar, Clarity, TikTok, LinkedIn, Bing | bajo | Los que quedan para el retraso hasta la interacción. |
| Diferir también los scripts externos | `optimizer.js_defer.defer_external` | no | medio | Apagado: los terceros se retrasan en vez de descargarse durante la carga. |
| Retrasar scripts de terceros | `optimizer.js_delay.enabled` | no | alto | GTM, píxeles y chats no se descargan hasta que el visitante toca la página. Es la mayor mejora y la que más hay que probar. |
| Modo de retraso | `optimizer.js_delay.mode` | `whitelist` | alto | Sólo la lista blanca retrasa terceros conocidos. «Todo salvo las exclusiones» es avanzado. |
| Segundos de espera | `optimizer.js_delay.timeout` | 10 | bajo | Si nadie interactúa, los scripts se cargan igual después de estos segundos. `0` = sólo con interacción. |
| Terceros que se retrasan | `optimizer.js_delay.whitelist` | `googletagmanager.com`, `google-analytics.com`, … | medio | Dominios o fragmentos, uno por línea. |
| Nunca retrasar | `optimizer.js_delay.never_delay` | `webtoffee`, `cookie-consent`, `cookieyes`, `gcm.min.js`, `cookiebot`, `complianz`, `borlabs`, `onetrust`, `iubenda`, `termly`, `usercentrics` | alto | Consentimiento y todo lo que corre antes que los tags. Un valor vacío retrasa todo lo demás. |
| Código en línea de terceros | `optimizer.js_delay.inline_patterns` | `gtm.start`, `googletagmanager.com`, `gtag(`, `dataLayer.push`, … | medio | Fragmentos del código en línea que arma el pedido de un tercero. El retraso mira la URL y este código, también para `delayed_hosts`. |
| Modo seguro | `optimizer.js_delay.safe_mode` | sí | bajo | En modo avanzado deja afuera jQuery, WordPress, el tema y el consentimiento. Dejalo activado. |
| URL del loader de retraso | `optimizer.js_delay.loader_url` | vacío | medio | Vacío usa el loader que trae el plugin. Sólo cambialo si servís el archivo desde un CDN propio. |

### Medios

| Ajuste | Clave | Por defecto | Riesgo | Qué hace |
|---|---|---|---|---|
| Imagen LCP | `media.lcp_enabled` | sí | bajo | Marca como prioritaria la imagen más grande del primer pantallazo (no la primera del HTML), la saca del lazyload y la precarga. En Divi elige la imagen de cada dispositivo leyendo el JSON multi-view. |
| URL manual de la imagen LCP | `media.lcp_image_url` | — | bajo | Sólo si la detección automática falla. Tiene prioridad sobre la detección. |
| Imágenes prioritarias | `media.lcp_priority_images` | 1 | bajo | Cuántas imágenes de arriba se cargan sin diferir. 1 es lo recomendado. |
| Ancho de la variante móvil (px) | `media.mobile_max_width` | 980 | medio | Ancho máximo de la cache móvil. Con Divi, 980. |
| Diferir imágenes | `media.lazyload_enabled` | sí | medio | Carga las imágenes e iframes fuera de pantalla cuando el visitante llega. La principal y las primeras N nunca se difieren. |
| Imágenes sin diferir | `media.lazyload_skip_images` | 1 | bajo | Cuántas imágenes de arriba se cargan siempre. |
| Diferir fondos | `media.lazyload_backgrounds` | no | alto | También difiere las imágenes de fondo. Hasta que carga el script, el fondo se ve liso. |
| Exclusiones | `media.lazyload_exclusions` | `et_pb_slider` | medio | Clases CSS que nunca se optimizan, una por línea. El slider de Divi mide sus diapositivas antes de que las imágenes diferidas tengan tamaño. |
| Completar dimensiones faltantes | `media.dimensions_enabled` | sí | bajo | Completa `width`/`height` de imágenes locales para que el navegador reserve el espacio (CLS). |

### Fuentes

| Ajuste | Clave | Por defecto | Riesgo | Qué hace |
|---|---|---|---|---|
| Optimizar fuentes | `media.fonts_enabled` | sí | bajo | Precarga las fuentes del primer render y agrega `font-display: swap` a las locales. |
| Precargar fuentes | `media.fonts_preload` | — | bajo | Una URL por línea. El botón *Detectar fuentes del primer render* propone las del `body` y los títulos. |
| Google Fonts local | `media.fonts_google_local` | no | alto | Activalo cuando las fuentes de Google ya estén alojadas en el sitio: quita el preconnect y el stylesheet remotos. |
| font-display: swap | `media.font_display_swap` | sí | bajo | El texto se ve con la fuente del sistema mientras llega la del diseño. |
| Preconnect y dns-prefetch | `media.resource_hints_enabled` | sí | bajo | Abre la conexión con los hosts que la página realmente usa. Un host cuyos scripts están retrasados no se preconnecta. |
| Preconnect | `media.preconnect_hosts` | — | bajo | Un host por línea. |
| DNS-prefetch | `media.dns_prefetch_hosts` | — | bajo | Un host por línea, para conexiones que se abren más tarde. |
| Hosts retrasados | `media.delayed_hosts` | — | bajo | Campo oculto: lo escribe el optimizador con los hosts que nunca se preconnectan. |

### Precarga

| Ajuste | Clave | Por defecto | Riesgo | Qué hace |
|---|---|---|---|---|
| Precargar después de purgar | `preload.enabled` | sí | bajo | Después de una purga el plugin pide en segundo plano las páginas del sitemap. Nunca lo hace durante una visita. |
| URL del sitemap | `preload.sitemap` | vacío | bajo | Vacío: se usa `/sitemap_index.xml`, `/wp-sitemap.xml` o `/sitemap.xml`, el primero que exista. |
| Verificar el certificado TLS en la precarga | `preload.sslverify` | sí | medio | Dejalo activado. Apagalo sólo en desarrollo con certificado autofirmado. |

### Avanzado

| Ajuste | Clave | Por defecto | Riesgo | Qué hace |
|---|---|---|---|---|
| Cache-Control de las páginas | `cache.cache_control` | `max-age=0, must-revalidate` | alto | Lo que el navegador guarda de un HTML servido por el motor. El navegador revalida y nunca muestra una copia vieja. |
| s-maxage para el proxy del hosting (segundos) | `cache.s_maxage` | 0 | alto | `0` = no se manda. No lo actives sin verificar que la purga llega a ese proxy. |
| Tamaño máximo de la cache (bytes) | `cache.max_bytes` | 524288000 | bajo | Cuando el árbol de páginas supera este tamaño, el recolector borra las más viejas (10 MB – 10 GB). |
| Confiar en el proxy del hosting | `cache.trusted_proxy` | no | alto | Usa `X-Forwarded-Proto` para decidir el esquema. Sólo detrás de un proxy/CDN de confianza. |
| Dominios propios adicionales (alias) | `cache.hosts_extra` | — | medio | Un dominio por línea. El motor sólo sirve cache para esos hosts. Nunca un dominio ajeno. |
| Cache del navegador para archivos estáticos | `server.browser_cache.enabled` | no | bajo | Le dice al navegador que guarde imágenes, fuentes, CSS y JS. Escribe un bloque marcado en `.htaccess` (o muestra el snippet de nginx). |
| Cuánto guardar imágenes y fuentes (segundos) | `server.browser_cache.images_fonts_max_age` | 10368000 | bajo | Entre 4 meses y 1 año. Si cambiás un logo, cambiá también su nombre. |
| Cuánto guardar CSS y JS (segundos) | `server.browser_cache.assets_max_age` | 31536000 | bajo | Entre 4 meses y 1 año. |
| Comprimir respuestas | `server.browser_cache.compression` | sí | bajo | Compresión del servidor para CSS, JS, JSON y SVG. Si el proxy ya comprime, se puede apagar. |
| Servir el HTML sin PHP | `server.static_html.enabled` | no | alto | El servidor entrega la página ya generada. Con cache móvil activa no se instala: el servidor no puede elegir la variante y sigue sirviendo PHP. Tampoco con `cache.vary_cookies` configurado: un archivo por URL no puede tener una entrada por combinación de cookies. Al apagarlo se borran las copias y el guard de la carpeta, no sólo las reglas. |
| Guardar una copia comprimida (.gz) | `server.static_html.precompress` | sí | bajo | Guarda un `.gz` al lado de cada página. Necesita `mod_mime` (Apache) o `gzip on` (nginx). |
| Variante móvil de las copias estáticas | `server.static_html.mobile_variant` | no | alto | Campo oculto: lo mantiene la integración a partir de la cache móvil. Con variante móvil activa, las copias estáticas no se generan. |

### Diagnóstico

Requisitos del entorno (PHP, WordPress, `WP_CACHE`, drop-in, permisos, espacio,
guards, exposición, antójitos de otros plugins), la verificación de headers de
estáticos, el estado de las reglas estáticas, el pipeline de optimización, los
contadores y el registro de decisiones. Además, los snippets de nginx listos para
copiar cuando el servidor no lee `.htaccess`.

Cada fila tiene cuatro estados: **OK**, **Atención**, **Falta** y **No
verificable**. Este último es el que más importa: un desafío antibot, un `403`, un
`429` o un timeout nunca se muestran como aprobados.

### Herramientas

Exportar/importar ajustes en JSON (validado: tamaño, esquema, claves conocidas),
restablecer valores por defecto, instalar/quitar/reemplazar el drop-in, encender y
apagar el registro de 24 h, y la lista de operaciones disponibles con su nonce y su
confirmación.

---

## 8. WP-CLI

```bash
wp we-cache status [--format=json]   # modo, drop-in, páginas por variante, alarma
wp we-cache enable                  # repara WP_CACHE, instala el drop-in y enciende
wp we-cache disable                 # apaga sin borrar la configuración
wp we-cache purge [--all] [--url=/ruta/] [--post=<id>]
wp we-cache preload [--run] [--url=/ruta/]
wp we-cache diagnose [--format=json]
wp we-cache config get <clave>
wp we-cache config set <clave> <valor>
```

`wp we-cache enable` deja el sitio en condiciones de servir: escribe
`define( 'WP_CACHE', true );` en `wp-config.php` con la maquinaria de `Config`
(backup de la línea previa, ninguna otra línea tocada) e instala
`advanced-cache.php` desde la plantilla del plugin si falta, antes de pedir la
compuerta del diagnóstico. Si `wp-config.php` no es escribible falla con el
mensaje concreto y no instala el drop-in.

`wp we-cache status` imprime el estado real, no el interruptor: `modo: serving
(sirviendo cache)` sólo cuando `WP_CACHE` es true, el drop-in está instalado y es
el nuestro, y el motor está encendido. En cualquier otro caso imprime
`modo: not-serving (falta …)` nombrando el requisito que falta y devuelve exit
code `1`, igual que `wp we-cache diagnose` cuando tiene requisitos sin cumplir:
sirve para monitoreo.

La fila `Cache de hosting o proxy delante del sitio` de `diagnose` se resuelve con
las cabeceras HTTP reales de la sonda: si la respuesta trae `x-proxy-cache: HIT`,
la fila avisa y nombra la capa (SiteGround) en vez de dejarlo en `unknown`.
`unknown` queda sólo cuando la sonda no obtiene respuesta HTTP.

---

## 9. Modelo de seguridad

Qué queda garantizado (y con qué):

| Riesgo | Cómo se cierra |
|---|---|
| Descargar el estado del plugin (`config.php`, páginas, sidecars, log) | Todo el estado son archivos `.php` con `<?php exit; ?>` adelante: devuelven `200` con cuerpo vacío incluso en un servidor que ignora `.htaccess`. Además, guards `index.php` + `.htaccess` en cada directorio, incluida la carpeta de cada host bajo `pages/`; un archivo de estado sin extensión que haya quedado de una versión anterior (`enabled`) se borra en cada arranque del plugin, no sólo al migrar. |
| Servir una página cacheada a un visitante equivocado | Clave `sha1(esquema|host|ruta|variante[|huella de cookies])`; lista blanca de hosts; cookies de sesión/contraseña siempre excluidas; `Authorization` y Basic Auth nunca cachean; previews, `DONOTCACHEPAGE`, password y POST tampoco. |
| `Host` ajeno leyendo la cache | El host entra en la clave y en la lista blanca. En las reglas de servidor el `Host` sólo se compara contra literales escapados, nunca se interpola en una ruta. |
| Path traversal (`//`, `%2e`, `%2f`, `..`, no ASCII) | Se rechaza en la ruta canónica del motor y en el escritor de copias estáticas, con test. |
| Purgar de más o de menos | La purga deriva las mismas claves que el motor (`Purge::key()` es un espejo con test), recorre las dos variantes y todas las esquemas, y con `vary_cookies` configuradas borra todas las combinaciones leyendo el sidecar. |
| Un `.htaccess` roto por el plugin | Bloques marcados, idempotentes, con respaldo del archivo completo y escritura atómica; nunca crea el archivo; al desactivar el archivo vuelve byte a byte. |
| Un optimizador roto rompiendo la página | El pipeline corre al guardar, atrapa cualquier `Throwable` y guarda el HTML original; el motor tampoco falla si el callable no está. |
| Permisos en `wp-admin` | Capability antes del nonce; nonce por operación (y por pestaña al guardar); confirmación explícita en las destructivas; en multisitio, `manage_network_options` y sólo Network Admin. |
| Inyección por datos guardados | Todo se sanea al guardar (`Field::sanitize`) y se escapa al imprimir (`esc_html`/`esc_attr`/`esc_url`/`esc_textarea`). El import valida esquema, tope de 64 KB y claves conocidas. |
| Dependencias de terceros | Una sola librería (`matthiasmullie/minify`, MIT), vendorizada y **prefijada** en `WeCache\Vendor\`, con manifest de hashes y verificación por script. |
| Herramientas de desarrollo en producción | El build (`scripts/build-plugin.php`) copia sólo el runtime y `--check` falla si algo requiere el `vendor/` de Composer. |

Lo que el plugin no puede garantizar: que un CDN delante cachee HTML sin que la
purga lo alcance; que LiteSpeed lea las reglas igual que Apache (por eso la
verificación por loopback); y que el hosting permita `AllowOverride` (si no, el
bloque no tiene efecto y el diagnóstico lo muestra).

---

## 10. Convivencia con SiteGround Optimizer y otras caches

Regla general: **un solo dueño del HTML**. El plugin detecta a los demás y te dice
qué hacer; nunca cambia sus opciones.

### SiteGround Optimizer

- `WP_CACHE`: si SG ya definió la línea, el plugin la toma y anota la línea exacta.
  Al desactivar o desinstalar, **la devuelve como estaba**, con su comentario. Si la
  línea la agregó el plugin, la quita.
- `siteground_optimizer_file_caching`: si está en `1`, SG Optimizer reescribe
  `advanced-cache.php` y el motor de We Cache deja de servir. El diagnóstico lo
  marca como **bloqueante** y el watchdog de todos los días avisa.
- El nginx de SiteGround cachea **nuestras** respuestas aunque sus opciones estén en
  `0`. Después de una purga, el plugin avisa a SG por su API pública
  (`HostingCaches::purge_all()`); si la API no está disponible, se degrada sin
  romper. Para invalidar a mano: `wp sg purge`.
- `s-maxage` se puede usar junto con esa purga; sin la purga, no.

### Otras caches de página (WP Rocket, LiteSpeed Cache, W3TC, Swift)

- El drop-in `advanced-cache.php` tiene un marcador de propiedad. Si otro plugin lo
  administra, We Cache **no lo toca**: el panel ofrece «Reemplazar el drop-in de otro
  plugin» como acción explícita, destructiva y confirmada.
- Nunca borra `et-cache/` de Divi, ni `wp-content/cache/` de otros plugins, ni la
  cache de objetos.
- Dos caches de página a la vez se pelean por la misma línea `WP_CACHE`: dejá un solo
  dueño del HTML.

---

## 11. Solución de problemas

| Síntoma | Qué revisar |
|---|---|
| La primera visita es lenta y la segunda igual | El motor está en «solo-log»: pestaña **Panel**, encendé el motor. |
| `X-We-Cache` no aparece | `WE_CACHE_DEBUG` no está definido en `wp-config.php`. El header sólo existe en modo debug. |
| El panel dice «encendido sin tráfico» | O no hay visitas, o el drop-in no se ejecuta: revisá `WP_CACHE` y que `wp-content/advanced-cache.php` sea el del plugin. |
| «Falta `WP_CACHE`» | `wp-config.php` no es escribible: pegá la línea que muestra el panel antes de `/* That's all, stop editing! */`, o corré `wp we-cache enable` con permisos de escritura. |
| `modo: not-serving (falta …)` | El motor está encendido y el sitio no sirve: el paréntesis nombra el requisito que falta (`WP_CACHE en wp-config.php`, el drop-in, o un drop-in propio). Se repara con `wp we-cache enable`. |
| Los estáticos no traen `Cache-Control` | El hosting no permite `AllowOverride`, o es nginx (pegá el snippet). La pestaña **Diagnóstico** dice exactamente qué devolvió el servidor. |
| Quiero ver el sitio sin cache | Agregá una cookie de sesión (logueate) o usá `?nowecache=1`. Purgá desde **Panel** → *Invalidar toda la cache*. |
| Un cambio de diseño no se ve | El navegador tiene la copia vieja de los estáticos: cambiá el nombre del archivo (o purgá y forzá recarga). El HTML lo purga el plugin solo. |
| Rollback inmediato | **Panel** → *Desactivar* (no sirve más) o desactivá el plugin: quita el drop-in, los bloques de `.htaccess`, las copias estáticas y devuelve `WP_CACHE` a como estaba. |

---

## 12. Desinstalación

Desinstalar (borrar el plugin desde `wp-admin`) ejecuta `uninstall.php`, que borra
sólo lo que creó este plugin:

1. El drop-in `advanced-cache.php`, sólo si el marcador es nuestro.
2. Las copias estáticas (`static/`) y el árbol `wp-content/cache/we-cache/`
   completo, incluido `private/`.
3. El directorio público de assets generados (`wp-content/cache/we-cache-assets/`).
4. Los bloques marcados de `.htaccess` (el resto del archivo queda igual).
5. Los eventos de cron (recolector y precarga) y los transients de las sondas.
6. Las opciones `we_cache_server`, `we_cache_wp_cache_added`,
   `we_cache_wp_cache_previous` y `we_cache_settings`.
7. La línea `WP_CACHE`: se quita si la agregó el plugin, se **restaura** si la había
   tomado prestada.
8. Los backups legados de `wp-config.php` que dejaba la versión 0.1.

Lo que nunca toca: la base de datos (más allá de sus opciones), el tema, Divi
(`et-cache/`), otros plugins, otros drop-ins.

---

## 13. Cómo se construye y se prueba

```bash
composer install
composer test          # unit (Brain Monkey) + drop-in (subproceso, sin WordPress)
composer lint          # PHP_CodeSniffer, WordPress-Extra
composer stan          # PHPStan nivel 6

php scripts/build-plugin.php          # escribe dist/we-cache/
php scripts/build-plugin.php --check  # reproducible + php -l + sin dependencia de vendor/
php scripts/build-vendor-prefixed.php --check   # la librería prefijada está en sync
bash scripts/lint-php80.sh             # compila cada archivo que se publica con PHP 8.0 (Docker)

npx @wordpress/env start
bash tests/e2e/smoke.sh                                  # WP 7.1 + PHP 8.3
bash tests/e2e/smoke.sh --config tests/e2e/wp-env-wp64.json  # WP 6.4 + PHP 8.1
npx @wordpress/env stop
```

El build contiene sólo archivos de runtime: sin `tests/`, sin `docs/`, sin
`scripts/`, sin `docker/`, sin `vendor/` de desarrollo y sin archivos ocultos. El
`.pot` de traducciones se genera con WP-CLI (`plugin/languages/README.md`).

El plugin declara **Requires PHP: 8.0**, y `composer test` corre con el PHP de la
máquina de desarrollo (8.4 acá), que acepta sintaxis que 8.0 rechaza.
`scripts/lint-php80.sh` compila cada archivo publicado con un PHP 8.0 real
(imagen `php:8.0-cli`, fuente montada de sólo lectura), y
`tests/unit/Package/Php80CompatibilityTest.php` revisa el tokenizador por si el
intérprete viejo no puede verlo: `never` como tipo de retorno, por ejemplo, no es
un error de sintaxis en 8.0 (lo lee como nombre de clase) y aun así no es válido
para el mínimo declarado.
