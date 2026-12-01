# Changelog — We Cache

Formato: [Keep a Changelog](https://keepachangelog.com/es-ES/1.1.0/) · versionado [SemVer](https://semver.org/lang/es/).

## [1.0.1] — 2026-12-01

Correcciones encontradas al instalar la 1.0.0 en sitios reales (Sitio A y Sitio B, WordPress + Divi en SiteGround).

### Corregido

- **`wp we-cache enable` y la activación se reparan solas.** Si otro plugin (Speed Optimizer de SiteGround) deja `define( 'WP_CACHE', false );`, la línea se reescribe a `true` (una sola línea, con respaldo) y, si falta el drop-in `advanced-cache.php` o quedó vacío, se instala desde la plantilla del plugin. Si `wp-config.php` no es escribible, falla con un mensaje concreto y exit 1 sin instalar nada.
- **El estado ya no miente.** `wp we-cache status`, el panel, el aviso del admin y Site Health salen de la misma fuente y sólo dicen "sirviendo cache" con `WP_CACHE` en true, el drop-in propio instalado y el motor encendido. Si falta algo, dicen `not-serving` y nombran el requisito (exit 1 en CLI). `enable` sólo imprime éxito cuando el resultado es servir.
- **El diagnóstico detecta la cache del hosting por cabeceras.** La fila "Cache de hosting o proxy delante del sitio" lee las cabeceras reales de su sonda (`x-proxy-cache`, `cf-cache-status`, `x-varnish`, …) y nombra la capa (SiteGround, Cloudflare, …); `unknown` sólo cuando no hay respuesta HTTP.
- **Al desactivar se restaura la línea `WP_CACHE` original** tal como estaba, aunque fuera `false` con el comentario de otro plugin.
- **Divi ya no vacía toda la cache en cada página nueva.** Crear el CSS estático de una página durante su primera visita (`et_core_static_file_created`) no purga nada; vaciar el CSS estático desde el admin de Divi (`et_builder_purge_static_css`) sigue purgando.

### Seguridad

- **El temporal de `wp-config.php` ya no es legible por HTTP.** Se crea en el mismo directorio como `.<nombre>-we-cache-<32 hex>.tmp.php`, con permisos 0600 antes de recibir las credenciales, y se borra ante cualquier fallo.

### Verificación

- Suites: unit 844 tests / 4522 assertions (1 skip: la aserción 0600 en Windows; pasa en Linux) + dropin 175 / 749; phpcs 0; phpstan nivel 6 sin errores; compila en PHP 8.0.
- En vivo (SiteGround + Divi + WebToffee): gate HTTP y QA humana en PASS en los dos sitios.
- PageSpeed, mediana de 3, mismo sitio con y sin el plugin: Sitio A mobile 46 → 76, desktop 40 → 76; Sitio B mobile 57 → 70, desktop 38 → 73 (TBT 0 ms). Detalle en el README.

## [1.0.0] — 2026-11-30

Primera versión revisada y validada: cache de página por variante (escritorio/móvil), optimización al guardar (imagen LCP, lazyload, dimensiones, fuentes, minificación, CSS asíncrono, `defer`, retraso de terceros hasta la interacción), purga por contenido y del hosting, precarga del sitemap, reglas de servidor para estáticos, panel de 9 pestañas, WP-CLI, diagnóstico y modelo de seguridad revisado.

[1.0.1]: #101--2026-12-01
[1.0.0]: #100--2026-11-30
