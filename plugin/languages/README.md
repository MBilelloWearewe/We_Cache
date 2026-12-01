# Traducciones de We Cache

El dominio de texto del plugin es `we-cache` (cabecera `Text Domain` de
`plugin/we-cache.php`). Todo texto de la interfaz pasa por `__()`,
`esc_html__()`, `esc_attr__()` o `_n()` con ese dominio literal, y el plugin
carga el dominio en `plugins_loaded`:

```php
load_plugin_textdomain( 'we-cache', false, dirname( plugin_basename( WE_CACHE_FILE ) ) . '/languages' );
```

## Catálogo ya generado

`plugin/languages/we-cache.pot` está en el árbol. Se generó con WP-CLI dentro de
`@wordpress/env`, sobre la copia montada del plugin:

```bash
MSYS_NO_PATHCONV=1 npx @wordpress/env run cli \
  wp i18n make-pot /var/www/html/wp-content/plugins/we-cache \
                 /var/www/html/wp-content/plugins/we-cache/languages/we-cache.pot \
                 --domain=we-cache --exclude=vendor-prefixed,node_modules,tests,docs
```

Salida observada: `Plugin file detected. Success: POT file successfully generated.`
Sin warnings.

- `--exclude` deja afuera `vendor-prefixed/` (código de terceros, no se traduce),
  `tests/` y `docs/`.
- Se puede regenerar cuando cambien los textos: el comando es idempotente.

## Traducir

1. Copiá `we-cache.pot` a `we-cache-<locale>.po` (por ejemplo `we-cache-es_ES.po`).
2. Traducí con Poedit o `wp i18n make-mo`.
3. Dejá el `.mo` al lado del `.po` (es lo que WordPress lee en runtime).

Los archivos esperados son `we-cache-es_ES.po`/`.mo` (y los demás locales) más el
`we-cache.pot` de plantilla.
