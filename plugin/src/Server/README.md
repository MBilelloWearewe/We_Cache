# `WeCache\Server` — reglas de servidor, G5.1 y G5.2

Módulo puro y sin cablear todavía. Acá está todo lo que la integración (G1–G3, G6) necesita para conectar las dos
mitades de G5 sin volver a decidir nada:

- **G5.1** — cache del navegador para estáticos y compresión: bloque marcado en `.htaccess` (Apache/LiteSpeed),
  snippet equivalente para nginx y un verificador de headers por loopback que nunca da un OK falso.
- **G5.2** — servir el HTML sin PHP: copias estáticas bajo `static/<host>/<path>/index[-https][-mobile].html`, reglas
  Apache con lista blanca de dominios validados, snippet nginx y el escritor de copias que el motor llama al guardar.

Ninguna clase de este directorio toca WordPress: son funciones puras (generadores) y escrituras acotadas a un
directorio que el llamador elige. Todo lo demás —cuándo activar, qué opción guardar, dónde está el `.htaccess`— lo
decide la integración con los contratos de abajo.

```
plugin/src/Server/
├── Settings.php          G5.1: ajustes tipados, defaults seguros, saneado y rango de max-age
├── StaticSettings.php    G5.2: enabled / precompress / mobile_variant
├── BypassPolicy.php      listas de cookies y rutas que nunca se sirven estáticamente
├── Host.php              normalización y validación de dominios (nunca se usa un Host crudo)
├── Block.php             bloque marcado: nombre + líneas, validado
├── Htaccess.php          insertar / reemplazar / quitar el bloque, con respaldo y escritura atómica
├── Rules.php             generadores de las reglas Apache (dos bloques independientes)
├── Nginx.php             generadores de los snippets nginx
├── Verdict.php           ok | warn | fail | unknown (unknown nunca cuenta como OK)
├── HeaderVerifier.php    veredicto a partir de una respuesta HTTP real
├── StaticStore.php       escritor de las copias estáticas (+ .gz) y purga del árbol
├── Outcome.php           resultado de una escritura (motivo, archivo, respaldo, mensaje)
└── README.md             este contrato
```

---

## 1. Contrato de cableado — G5.1 (estáticos)

### 1.1 Punto de enganche

| Cuándo | Qué llamar |
|---|---|
| Guardar ajustes con `browser_cache.enabled = true` | `Htaccess::install( $htaccess, Rules::browser_cache( $settings ), $private_dir )` |
| Cualquier guardado posterior (idempotente) | el mismo `install()`: devuelve `Outcome::UNCHANGED` y no toca el archivo |
| Desactivar el plugin | `Htaccess::remove( $htaccess, Rules::BROWSER_CACHE )` |
| Desinstalar (`uninstall.php`) | idem, antes de borrar el árbol de cache |
| Host sin `.htaccess` (nginx) | no escribir nada: mostrar `Nginx::browser_cache( $settings )` y verificar por loopback |

- `$htaccess` = `ABSPATH . '.htaccess'`. Si no existe, `install()` **no lo crea** (`missing-file`): crear un
  `.htaccess` desde un plugin es una decisión del operador, no un efecto secundario.
- `$private_dir` = `Engine::root() . '/private'` (ya protegido por `Guard`). **Requerido** cuando se reemplaza un
  bloque existente (`no-backup-dir` si falta, `backup-failed` si no se puede escribir): el respaldo es el archivo
  completo anterior en `htaccess-previous.txt`, que es lo que un humano necesita para deshacer.
- `Htaccess::supports( $_SERVER['SERVER_SOFTWARE'] ?? '' )` decide entre `.htaccess` y snippet. LiteSpeed entra por
  Apache; nginx, ALB y CloudFront no (`false`).
- Si `Rules::browser_cache()` devuelve `null` (función apagada), la integración debe **quitar** el bloque, nunca
  escribir uno vacío.

### 1.2 Ajustes

Opción única: `we_cache_server` (`Settings::OPTION`), con esta forma:

```php
array(
    'browser_cache' => Settings::sanitize( $raw ),  // array{enabled, images_fonts_max_age, assets_max_age, compression}
    'static_html'   => StaticSettings::sanitize( $raw ),
)
```

| Clave | Tipo | Default | Saneado |
|---|---|---|---|
| `enabled` | bool | `false` | `1/true/on/yes/si` → true; `0/false/off/no/''` → false; otra cosa → default |
| `images_fonts_max_age` | int segundos | `10368000` (120 días ≈ 4 meses) | número entero; **recortado** al rango `10368000…31536000`; texto → default |
| `assets_max_age` | int segundos | `31536000` (365 días) | igual |
| `compression` | bool | `true` | igual que `enabled` |

`Settings::from_array()` es la única forma de construir el objeto desde datos guardados o enviados. Nunca se persiste
un valor sin `sanitize()`: los números terminan dentro de una regla de servidor.

G5.1 no maneja HTML: el `Cache-Control` de los documentos lo decide el motor (G3.5). El bloque no menciona
`text/html` a propósito.

### 1.3 Controles de UI (textos para G6.1)

| Control | Texto sugerido | Ayuda |
|---|---|---|
| Checkbox «Cache del navegador para archivos estáticos» | `Cache del navegador para archivos estáticos` | «Le dice al navegador que guarde imágenes, fuentes, CSS y JS. No cambia el HTML: eso lo sigue decidiendo el motor.» |
| Selector de duración para imágenes y fuentes | `Cuánto guardar imágenes y fuentes` | «Entre 4 meses y 1 año. Los archivos con la misma URL no cambian: si cambiás un logo, cambiá también su nombre.» |
| Selector de duración para CSS y JS | `Cuánto guardar CSS y JS` | «Entre 4 meses y 1 año. Si el tema o un plugin cambian el nombre del archivo, no hace falta tocar esto.» |
| Checkbox «Comprimir respuestas» | `Comprimir respuestas` | «Activa la compresión del servidor para CSS, JS, JSON y SVG. Si tu hosting ya la maneja en el proxy, podés dejarlo apagado.» |
| Aviso de modo nginx | `Tu servidor no lee .htaccess` | «Copiá este bloque en la configuración de nginx (bloque `server {}`) y después usá «Verificar» para comprobar los headers.» |
| Botón «Verificar headers» | `Verificar headers` | «Pide un archivo estático del propio sitio y mira lo que devuelve el servidor. Un desafío del firewall o un 403 cuentan como «no verificable», nunca como OK.» |

Indicador de riesgo: **bajo** para las tres opciones. Nada de esto toca el diseño ni el HTML.

### 1.4 Verificación por loopback (diagnóstico)

```php
$verdict = HeaderVerifier::verify(
    HeaderVerifier::IMAGE,                 // image | font | stylesheet | script | document
    $status,                               // 0 cuando wp_remote_get() devolvió WP_Error/timeout
    $headers,                              // headers de la respuesta, tal cual vienen
    $settings,                             // Settings de G5.1 (max-ages + compresión)
    true                                   // ¿puede servirse una copia .gz? (G5.2 con precompress)
);
```

La sonda la hace el llamador (`wp_remote_head`/`wp_remote_get` a un archivo real de `uploads`, `timeout` 3,
`redirection` 0, `Accept-Encoding: gzip`). El verificador no hace HTTP.

| Respuesta | Veredicto | Motivo |
|---|---|---|
| `0` (sin respuesta / `wp_error` / timeout) | `unknown` | `transport-error` |
| `202` (desafío antibot) | `unknown` | `challenge` |
| `401/403/407/429` | `unknown` | `refused` |
| `404` | `unknown` | `not-found` |
| `5xx` | `unknown` | `server-error` |
| `301/302/303/307/308` | `unknown` | `redirect` |
| otro no contemplado | `unknown` | `unexpected-status` |
| `2xx/304` sin `Cache-Control` | `fail` | `missing-cache-control` |
| `private` / `no-store` | `fail` | `private-or-no-store` |
| `max-age` ausente | `fail` | `missing-max-age` |
| `max-age` menor al configurado | `fail` | `max-age-below-minimum` |
| `max-age` > 1 año | `warn` | `max-age-above-expected` |
| sin `public` | `warn` | `not-public` |
| CSS/JS sin comprimir y compresión activa | `warn` | `not-compressed` |
| `document` con `max-age > 0` | `fail` | `html-cacheable` |
| `document` con `no-cache`/`max-age=0` | `ok` | `document-not-cached` |
| `document` sin `Vary: Accept-Encoding` | `warn` | `missing-vary` |
| todo lo anterior correcto | `ok` | `cached` |

`unknown` **nunca** cuenta como OK en el veredicto global (G2.6): mostrarlo como fila con instrucción
(«repetir más tarde», «elegir un archivo real», «el proxy del hosting responde antes que WordPress»).

---

## 2. Contrato de cableado — G5.2 (servir el HTML sin PHP)

### 2.1 Requisitos que la integración tiene que cumplir

1. **Lista blanca de dominios.** `array<alias, directorio>`:
   `array( 'example.com' => 'example.com', 'www.example.com' => 'example.com' )`.
   Los alias salen de `home_url()`/`site_url()` más la opción de alias de la UI (G1.1). El **valor** es el host
   canónico (el que usa la clave del motor). Se valida con `Host::normalize()` + `Host::is_canonical()`; un solo
   valor inválido hace que no se genere bloque (nunca se escribe una regla «a medias»).
2. **Nunca `%{HTTP_HOST}` crudo.** Las reglas sólo comparan el host contra el literal escapado
   (`RewriteCond %{HTTP_HOST} ^example\.com$`) y usan el directorio del mapa. Un `Host` ajeno no matchea ninguna
   regla y la request sigue a PHP.
3. **Host canónico, path canónico y variante** son los del motor (G1.1/G3.2). El escritor **no** normaliza nada:
   rechaza (`invalid-host`/`invalid-path`) lo que no sea una página pública ASCII.
4. **Con cache móvil activa, G5.2 no se instala.** `StaticSettings::serveable()` devuelve `false` y los generadores
   devuelven `null`: `.htaccess` no puede elegir la variante con seguridad, así que sigue sirviendo PHP (como WP
   Rocket).
5. **La copia estática es un efecto colateral del guardado, nunca una segunda decisión de cacheabilidad.** Se llama
   sólo después de los guards de guardado (G1.3, G1.6) y con los mismos bytes que guardó el drop-in.
6. **`Guard::ensure_root()` y el árbol estático.** Hoy el `.htaccess` del root de cache niega todo el árbol
   (`Require all denied`), lo que también tapa `static/`. Para activar G5.2 hay que dejar de negar `static/` (por
   ejemplo: negar `config.php`, `*.meta.php`, `pages/`, `private/`, `stats/` y **no** `static/`, o escribir la
   negación en cada directorio sensible). Es un cambio de G1.8/G5.2, con su test: el estado del plugin sigue sin
   poder descargarse y el HTML estático sí se sirve.
7. **Base de URL configurable.** El path del árbol se pasa como argumento (`Rules::DEFAULT_BASE_PATH` es el default):
   `content_url( 'cache/we-cache/static' )` puede no ser `/wp-content/...` en instalaciones con `WP_CONTENT_DIR`
   movido. Se valida (absoluto, sin `..`, sin `//`, sin barra final); si no sirve, los generadores devuelven `null`.

### 2.2 Al guardar una página (miss → stored)

```php
$store = new StaticStore( Engine::root(), $sites, $static_settings->precompress() );

// $host: host canónico validado (no $_SERVER['HTTP_HOST']); $path: path canónico; $https/$mobile: variante.
$outcome = $store->write( $host, $path, $https, $mobile, $html );
```

- `write()` valida host (`invalid-host`), path (`invalid-path`) y contenido (`empty-content`) **antes** de tocar el
  disco; crea el árbol (`prepare()`) con sus dos guardas (`static/.htaccess` con
  `Cache-Control: max-age=0, must-revalidate` + `Vary: Accept-Encoding`, y `static/index.php` mudo), y escribe con
  temporal + `rename`. Si los bytes son los mismos, devuelve `UNCHANGED` sin tocar nada.
- `Outcome` trae `reason()`, `changed()`, `file()`, `backup()`, `message()` (en español) y `to_array()` para la UI.

### 2.3 Al purgar

| Situación | Llamada |
|---|---|
| Purga puntual de una URL | `$store->remove( $host, $path, $https, $mobile )` |
| Purga total (G4, «Invalidar toda la cache», desactivación, desinstalación) | `$store->purge()` → entero con la cantidad de archivos borrados |

`purge()` no sigue symlinks, conserva las dos guardas del árbol y no toca nada fuera de `static/`.

### 2.4 Reglas y snippets

```php
$block = Rules::static_html( $static_settings, $sites, BypassPolicy::defaults(), $base_path ); // ?Block
$nginx = Nginx::static_html( $static_settings, $sites, BypassPolicy::defaults(), $base_path ); // ?string

Htaccess::install( $htaccess, $block, $private_dir );   // o Htaccess::remove( $htaccess, Rules::STATIC_HTML )
```

`BypassPolicy` es la lista de lo que **nunca** se sirve estático. `BypassPolicy::defaults()` refleja el drop-in y es
deliberadamente conservadora (más bypass = más requests a PHP, nunca al revés): cookies `wordpress_logged_in_`,
`wordpress_sec_`, `wp-postpass_`, `comment_author_`, `woocommerce_`, `wp_woocommerce_session_`, `edd_`,
`wp-resetpass-`; rutas `/wp-admin`, `/wp-login.php`, `/wp-json`, `/xmlrpc.php`, `/wp-cron.php`,
`/wp-comments-post.php`, `/feed`. Cuando G3.3/G3.7 hagan configurables los parámetros y las cookies, la integración
pasa las listas ya resueltas con `with_cookies()` / `with_paths()`. Las condiciones generadas son, además:
`GET|HEAD` solamente, `QUERY_STRING` vacío, `Accept: text/html`, sin `Authorization` (Basic Auth), sin `..`, `%2e`,
`%2f`, `%5c`, `\` ni `//` en el path, y nada bajo `/wp-content`.

Las exclusiones de rutas salen con `[NC]` en Apache y con `~*` en nginx, igual que las del motor (que compara el
segmento en minúsculas): el servidor recibe el path tal como lo escribió el cliente y WordPress resuelve
`/WP-ADMIN/` con la misma pantalla que `/wp-admin/`, así que una comparación sensible a mayúsculas dejaba alcanzable
la copia estática de una URL privada que el motor se había negado a guardar. `RulesTest` y `NginxTest` recorren
las líneas generadas y fallan si alguna excepción de path no ignora mayúsculas.

### 2.5 nginx

El snippet trae tres `map` (`$host` → directorio, `$https` → sufijo `-https`, `$http_cookie` → privado) y un
`rewrite` que compone la ruta **con el directorio del mapa**, no con `$host`. Va: los `map` en `http {}`, el resto
dentro del `server {}` del sitio, antes del `try_files` del `location /` existente (documentarlo tal cual: es un
merge manual, no se puede instalar solo). El `.gz` precomprimido es una optimización de Apache; en nginx se usa
`gzip on` (el snippet de G5.1 ya lo trae).

### 2.6 Ajustes G5.2

| Clave | Tipo | Default | Saneado |
|---|---|---|---|
| `enabled` | bool | `false` | igual que G5.1 |
| `precompress` | bool | `true` | igual |
| `mobile_variant` | bool | `false` | igual; si es `true`, G5.2 no se instala |

Controles de UI:

| Control | Texto sugerido | Ayuda |
|---|---|---|
| Checkbox «Servir el HTML sin PHP» | `Servir el HTML sin PHP` | «El servidor entrega la página ya generada, sin arrancar WordPress. Baja el tiempo de respuesta, pero si hay cache móvil activa no se puede usar: en ese caso la sirve el motor.» |
| Checkbox «Guardar una copia comprimida (.gz)» | `Guardar una copia comprimida` | «Se guarda un `.gz` al lado de cada página y se sirve a quien lo acepte. Necesita `mod_mime`; si tu hosting no lo permite, desactivalo.» |
| Aviso de incompatibilidad | `Cache móvil activa` | «Con cache separada para móviles, el servidor no puede elegir la variante correcta: esta opción queda inactiva y las páginas las sirve el motor (más lento, pero correcto).» |

Indicador de riesgo: **alto** (el servidor responde antes que WordPress). Mostrar el estado de la última verificación
y la lista de exclusiones (cookies y rutas de `BypassPolicy`) en la misma pestaña.

---

## 3. Seguridad: qué queda garantizado y qué no

Garantizado por diseño (con tests en `tests/unit/Server/`):

- Un `Host` fuera de la lista blanca no produce ruta, no produce regla y no escribe nada.
- El host de la request **nunca** se interpola en una ruta (Apache ni nginx); sólo se compara contra el literal.
- Paths con `..`, `%2e`, `%2f`, `%5c`, `\`, `//`, query, `#`, controles o no ASCII no se escriben ni se sirven.
- El bloque marcado no toca otros bloques, es idempotente y quitarlo devuelve el archivo byte a byte.
- Un bloque con `# BEGIN` sin `# END` no se reescribe (`malformed-block`).
- Reemplazar un bloque exige respaldo previo; sin respaldo no hay escritura.
- Todo se escribe con temporal + `rename` (nunca un archivo a medio escribir).
- Un status que no prueba nada (202, 403, 429, 5xx, redirect, timeout) es `unknown`, jamás `ok`.
- El árbol estático no recibe nada privado por construcción: sólo se llama con los bytes de una página que ya pasó
  los guards de guardado, y bajo un host canónico validado.

Lo que **no** puede garantizar este módulo (queda en la integración):

- Que el motor no llame a `write()` con una página que no debía guardarse (G1.3/G1.6). `StaticStore` no decide
  cacheabilidad.
- Que el `.htaccess` del root de cache deje de tapar `static/` (§2.1.6).
- Que el `.gz` se sirva con el `Content-Encoding` correcto: depende de `mod_mime`/`AddEncoding` y de `AllowOverride`.
- Que un CDN (CloudFront, Cloudflare) no guarde las copias: si el CDN cachea HTML, la purga del plugin no lo alcanza
  (G2.5 cubre SiteGround; el resto queda como recomendación, D1).
- Que LiteSpeed lea el bloque igual que Apache: sí lo hace, pero **verificarlo por loopback** antes de decir OK.
- Que una URL con slug no ASCII se sirva sin PHP: no se sirve, la atiende PHP (limitación explícita y testeada).

---

## 4. Criterios de aceptación: estado

| CA | Estado | Cómo se comprueba |
|---|---|---|
| G5.1: bloque marcado, `<IfModule>`, 4 meses–1 año, compresión | **cumplido en módulo** (test) | `tests/unit/Server/RulesTest.php`, `HtaccessTest.php` |
| G5.1: no toca los otros bloques (SG Optimizer + CSP) | **cumplido en módulo** (test con fixture real) | `tests/fixtures/Server/htaccess-siteground.txt` + round-trip byte a byte |
| G5.1: backup del bloque previo | **cumplido en módulo** (test) | `HtaccessTest::test_replacing_the_block_keeps_its_position_and_the_rest_of_the_file` |
| G5.1: snippet nginx equivalente | **cumplido en módulo** (test) | `tests/unit/Server/NginxTest.php` |
| G5.1: verificador sin OK falso (202/403/antibot → unknown) | **cumplido en módulo** (test) | `tests/unit/Server/HeaderVerifierTest.php` |
| G5.1: API para quitar el bloque al desactivar/desinstalar | **cumplido en módulo** (test) | `Htaccess::remove()` |
| G5.1: `HEAD` a `uploads` con `max-age` de 4 meses a 1 año | **pendiente de integración** | sitio real, motor encendido (R13/R14) + `HeaderVerifier` sobre un archivo real |
| G5.1: PSI deja de marcar «tiempos de vida de caché eficientes» | **pendiente de integración** | PSI móvil/desktop, 5 corridas (L6) |
| G5.1: `git diff` del `.htaccess` muestra sólo el bloque | **pendiente de integración** | comparar antes/después en el servidor |
| G5.2: layout `static/<host>/<path>/index[-https][-mobile].html(.gz)` | **cumplido en módulo** (test) | `tests/unit/Server/StaticStoreTest.php` |
| G5.2: Host ajeno nunca sirve contenido | **cumplido en módulo** (test); verificación HTTP pendiente | `HostTest`, `RulesTest`, `StaticStoreTest` + prueba con `curl -H 'Host: evil.com'` en el servidor |
| G5.2: reglas Apache con lista blanca, sin `%{HTTP_HOST}` crudo | **cumplido en módulo** (test) | `RulesTest::test_static_html_never_interpolates_the_request_host` |
| G5.2: bypass equivalente al drop-in | **cumplido en módulo** (test) | `RulesTest::test_static_html_mirrors_the_dropin_bypass_conditions` |
| G5.2: snippet nginx | **cumplido en módulo** (test) | `NginxTest` |
| G5.2: hit sin PHP (TTFB < 50 ms) | **pendiente de integración** | sitio real: dos requests anónimos, `x-proxy-cache`, TTFB |
| G5.2: `Vary: Accept-Encoding` | **cumplido en módulo** (test) | reglas Apache + guarda `static/.htaccess` |

## 5. Verificación pendiente de integración (lo que no se puede hacer desde el módulo)

1. un sitio real con el motor encendido y R13/R14: `HEAD` a `wp-content/uploads/...jpg` con `HeaderVerifier` → `ok`.
2. un sitio real: `HEAD` a una página servida por el motor: `Cache-Control: max-age=0, must-revalidate` y
   `Vary: Accept-Encoding` (hoy no existen; los pone G3.5 + la guarda del árbol).
3. un sitio real: `Host: evil.com` sobre el árbol estático → 404/200 de WordPress, nunca la copia (prueba de que la regla
   no usa `%{HTTP_HOST}`).
4. un sitio real: `.htaccess` antes/después (`diff`) → sólo el bloque marcado.
5. PSI móvil y desktop: insight de cache de estáticos.
6. Sitio servido por nginx (contenedor G0.3): pegar el snippet, `curl -I` y `HeaderVerifier` → `ok`; sin el snippet,
   `fail`. Repetir con el antibot delante → `unknown`.
