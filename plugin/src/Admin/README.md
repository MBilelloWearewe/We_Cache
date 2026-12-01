# `WeCache\Admin` — pantalla de ajustes (G6): contrato de delegación

Módulo del panel de administración: **G6.1** pantalla con pestañas y schema único,
**G6.2** acciones seguras y mensajes veraces, **G6.3** i18n. Es autocontenido: no
lee `wp_options`, no escribe `config.php`, no decide capabilities y no llama a
`Engine`, `Diagnostics` ni `Purge`. Todo eso lo inyecta `plugin/includes/class-admin.php`
cuando delegue acá (contrato completo en §3).

```
plugin/src/Admin/
├── Field.php      un ajuste: grupo, pestaña, tipo, default, saneador, texto, riesgo
├── Schema.php     la única fuente de verdad: 9 pestañas, 5 grupos, 59 claves (56 controles)
├── Storage.php    interfaz de persistencia (load/save por grupo)
├── Settings.php   load + sanitize + save + export + import (true|WP_Error)
├── Notices.php    avisos por usuario en transients (se muestran una vez)
├── Actions.php    toda mutación: capability → nonce → confirmación → resultado real
├── Page.php       render de las 9 pestañas, todo escapado, un nonce por formulario
└── README.md      este contrato
```

- Requisitos: PHP >= 8.0, WordPress >= 6.4, `Text Domain: we-cache`.
- Todos los archivos tienen `declare(strict_types=1)` y la guarda `ABSPATH`.
- No hay autoloader en producción: el integrador hace los `require_once` de §3.1.

## 1. Qué resuelve, punto por punto

| Requisito (PLAN-BRECHA §6) | Dónde |
|---|---|
| 9 pestañas: Panel/Cache/Archivos/Medios/Fuentes/Precarga/Avanzado/Diagnóstico/Herramientas | `Schema::tabs()`, `Page::render()` |
| `Schema.php` como única fuente de clave, default, saneador, texto y riesgo | `Schema::fields()`, `Field` |
| Agregar los ajustes de `Server`, `Optimizer` y `Media` + claves del motor (`ttl`, `mobile_variant`, `ignored_query_params`, `bypass_cookies`, `vary_cookies`) | `Schema::defaults()` por grupo |
| Guardar cada pestaña persiste y purga **sólo** si cambió algo que afecta al HTML | `Settings::save_tab()` + `Schema::affects_html_change()` |
| Aviso sin doble codificación, por usuario | `Notices` |
| Confirmación + nonce propio en quitar drop-in, purgar todo, restablecer e importar | `Actions::DESTRUCTIVE`, `Page::form_open()`, `Page::submit_html()` |
| `switch` con `default` → error; escritura fallida → error y cero purgas; purga fallida → «no se pudo» | `Actions::handle()`, `Actions::settle()`, `Actions::purge_all()` |
| Capability inyectada (`manage_network_options` en multisitio) | `Page`/`Actions` constructor |
| Export/import JSON validado por `Schema`, con tope de tamaño y sin claves desconocidas | `Settings::export()/import()` |
| Todo texto por `__()`/`esc_html__()`, dominio `we-cache` | todos los archivos (ver §6) |
| Corregir Q9 (el texto del LCP) | `media.lcp_enabled` / `media.lcp_priority_images` (§2) |
| Un `Engine::stats()` por render | el contexto se arma una vez (§3.5) |

### 1.1 Indicador de riesgo

`bajo` / `medio` / `alto` por control, con el motivo en el `help`. Los altos son
los que el plan nombra: retrasar JS, CSS asíncrono, lazyload de fondos, cookies de
exclusión/variación, `cache_control`, `s_maxage`, proxy de confianza, servir el
HTML sin PHP y Google Fonts local.

## 2. Los cinco grupos y sus claves

`Schema::groups()` y `Schema::defaults()` son la lista canónica. El valor de cada
default es el que ya publican los módulos dueños; `tests/unit/Admin/SchemaTest.php`
falla si alguno se aparta.

| Grupo | Claves | Dueño del saneado |
|---|---|---|
| `cache` | `ttl`, `mobile_variant`, `ignored_query_params`, `bypass_cookies`, `vary_cookies`, `cache_control`, `s_maxage`, `max_bytes`, `trusted_proxy`, `hosts_extra` | `RuntimeConfig` / `Paths` |
| `preload` | `enabled`, `sitemap`, `sslverify` | `Preloader` |
| `optimizer` | `minify.*`, `css_async.*` (incluye `csp`), `js_defer.*`, `js_delay.*` | `OptimizerSettings` |
| `media` | las 17 claves de `Media\Settings` (incluye `delayed_hosts`) | `Media\Settings` |
| `server` | `browser_cache.*`, `static_html.*` (incluye `mobile_variant`) | `Server\Settings` / `StaticSettings` |

Reglas duras del saneado, con test:

- `ttl = 0` es válido («no vence»); cualquier otro valor se recorta a
  `3600…2592000`.
- `bypass_cookies` **siempre** incluye `wordpress_logged_in_`, `wordpress_sec_`,
  `wp-postpass_` y `wp-resetpass-`: el panel puede agregar prefijos, nunca quitar
  esos cuatro.
- `cache_control` es una línea de header (máximo 200 bytes, sin controles).
- Los campos ocultos (`optimizer.css_async.csp`, `media.delayed_hosts`,
  `server.static_html.mobile_variant`) no se pintan ni se pueden escribir desde un
  formulario: los mantiene la integración.
- Un valor inválido cae al default; nunca hay excepción ni una página rota.

### 2.1 Qué purga y qué no (`affects_html`)

Purgan: `mobile_variant`, `ignored_query_params`, `vary_cookies`,
`trusted_proxy` y **todos** los controles de `optimizer` y `media`. Lo fija
`SchemaTest::test_only_html_affecting_fields_force_a_purge`.

No purgan: `ttl`, `bypass_cookies`, `cache_control`, `s_maxage`, `max_bytes`,
`hosts_extra`, `preload.*` y los controles de `server` (headers y reglas). Cambiar
la política de headers no cambia los bytes guardados.

## 3. Contrato de delegación para `plugin/includes/class-admin.php`

### 3.1 Carga

```php
require_once WE_CACHE_DIR . 'src/Admin/Field.php';
require_once WE_CACHE_DIR . 'src/Admin/Schema.php';
require_once WE_CACHE_DIR . 'src/Admin/Storage.php';
require_once WE_CACHE_DIR . 'src/Admin/Notices.php';
require_once WE_CACHE_DIR . 'src/Admin/Settings.php';
require_once WE_CACHE_DIR . 'src/Admin/Actions.php';
require_once WE_CACHE_DIR . 'src/Admin/Page.php';
```

`Schema` no instancia clases de los otros módulos: no hacen falta
`src/Optimizer`, `src/Media` ni `src/Server` para pintar el panel (los defaults
están copiados y hay un test que detecta el desvío).

### 3.2 Persistencia: `Storage`

```php
final class AdminStorage implements \WeCache\Admin\Storage {

	public function load( string $group ): array {
		switch ( $group ) {
			case \WeCache\Admin\Schema::GROUP_CACHE:
				$values = array();
				foreach ( array( 'ttl', 'mobile_variant', 'ignored_query_params', 'bypass_cookies', 'vary_cookies', 'cache_control', 's_maxage', 'max_bytes', 'trusted_proxy', 'hosts_extra' ) as $key ) {
					$stored = RuntimeConfig::get( $key, null );
					if ( null !== $stored ) {
						$values[ $key ] = $stored;
					}
				}
				return $values;

			case \WeCache\Admin\Schema::GROUP_PRELOAD:
				$state = Preloader::state();
				return array(
					'enabled'   => $state['enabled'],
					'sitemap'   => (string) RuntimeConfig::get( 'preload_sitemap', '' ),
					'sslverify' => (bool) RuntimeConfig::get( 'preload_sslverify', true ),
				);

			case \WeCache\Admin\Schema::GROUP_OPTIMIZER:
				$stored = RuntimeConfig::get( 'optimizer', array() );
				return is_array( $stored ) ? $stored : array();

			case \WeCache\Admin\Schema::GROUP_MEDIA:
				$stored = RuntimeConfig::get( 'media', array() );
				return is_array( $stored ) ? $stored : array();

			case \WeCache\Admin\Schema::GROUP_SERVER:
				$stored = get_option( 'we_cache_server', array() );
				return is_array( $stored ) ? $stored : array();
		}

		return array();
	}

	/** @return true|\WP_Error */
	public function save( string $group, array $values ) {
		if ( \WeCache\Admin\Schema::GROUP_SERVER === $group ) {
			update_option( 'we_cache_server', $values, false );
		} elseif ( ! RuntimeConfig::merge( \WeCache\Admin\Schema::GROUP_CACHE === $group ? $values : array( 'preload' === $group ? 'preload_sitemap' : $group => array() ) ) ) {
			// Ver abajo: cada grupo tiene su propia forma de escribirse.
		}

		if ( $this->load( $group ) !== $values ) {
			return new \WP_Error( 'we_cache_admin_storage', 'No se pudieron guardar los ajustes.' );
		}

		return true;
	}
}
```

Formas de escritura, grupo por grupo (la lectura tiene que devolver lo mismo):

| Grupo | Escritura |
|---|---|
| `cache` | `RuntimeConfig::merge( $values )` (son claves de primer nivel de `config.php`) |
| `preload` | `RuntimeConfig::merge( array( 'preload' => array_merge( Preloader::state(), array( 'enabled' => $values['enabled'] ) ), 'preload_sitemap' => $values['sitemap'], 'preload_sslverify' => $values['sslverify'] ) )` |
| `optimizer` | `RuntimeConfig::merge( array( 'optimizer' => $values ) )` (o la option que lea el pipeline; **una sola** ubicación) |
| `media` | `RuntimeConfig::merge( array( 'media' => $values ) )` |
| `server` | `update_option( 'we_cache_server', $values, false )` |

`save()` **lee de vuelta** antes de devolver `true`: un `file_put_contents` que
falló sin ruido no puede convertirse en «guardado». Un grupo que no se pudo
escribir es un `WP_Error` y `Actions` no purga.

### 3.3 Acciones

```php
public const FORM_ACTION = 'we_cache_admin';

add_action( 'admin_post_' . self::FORM_ACTION, array( self::class, 'handle_action' ) );

public static function handle_action(): void {
	// Capability, nonce, confirmación y resultado se verifican dentro de Actions.
	$request = wp_unslash( $_REQUEST );
	$result  = self::actions()->handle( is_array( $request ) ? $request : array() );

	wp_safe_redirect( self::page_url() );
	exit;
}

private static function actions(): \WeCache\Admin\Actions {
	return new \WeCache\Admin\Actions(
		new \WeCache\Admin\Settings( new AdminStorage() ),
		new \WeCache\Admin\Notices(),
		static function () {                      // purga: int|\WP_Error
			$purged = Purge::purge_all();          // int

			return $purged;                        // 0 = no había páginas (lo informa Actions)
		},
		self::capability(),                        // manage_network_options en red
		self::operations()
	);
}

/** @return array<string, array{label: string, callback: callable, destructive?: bool}> */
private static function operations(): array {
	return array(
		\WeCache\Admin\Actions::OP_INSTALL_DROPIN => array(
			'label'    => __( 'Instalar el drop-in', 'we-cache' ),
			'callback' => static fn() => Dropin::install(),
		),
		\WeCache\Admin\Actions::OP_REMOVE_DROPIN  => array(
			'label'       => __( 'Quitar el drop-in', 'we-cache' ),
			'callback'    => static fn() => Dropin::remove(),
			'destructive' => true,
		),
		\WeCache\Admin\Actions::OP_REPLACE_DROPIN => array(
			'label'       => __( 'Reemplazar el drop-in de otro plugin', 'we-cache' ),
			'callback'    => static fn() => Dropin::install( true ),
			'destructive' => true,
		),
		\WeCache\Admin\Actions::OP_ENABLE          => array(
			'label'    => __( 'Activar el motor', 'we-cache' ),
			// La compuerta del diagnóstico se consulta ANTES de encender (G2.7, A3).
			'callback' => static function () {
				$gate = Diagnostics::enable_gate();

				return null === $gate ? Engine::enable() : $gate;
			},
		),
		\WeCache\Admin\Actions::OP_DISABLE         => array(
			'label'    => __( 'Desactivar el motor', 'we-cache' ),
			'callback' => static fn() => Engine::disable(),
		),
		\WeCache\Admin\Actions::OP_DEBUG_ON        => array(
			'label'    => __( 'Encender el registro 24 h', 'we-cache' ),
			'callback' => static fn() => Log::enable_debug()
				? true
				: new \WP_Error( 'we_cache_debug_dir', __( 'No se pudo crear el directorio del registro.', 'we-cache' ) ),
		),
		\WeCache\Admin\Actions::OP_DEBUG_OFF       => array(
			'label'    => __( 'Apagar el registro', 'we-cache' ),
			'callback' => static fn() => Log::disable_debug()
				? true
				: new \WP_Error( 'we_cache_debug_config', __( 'No se pudo escribir config.php.', 'we-cache' ) ),
		),
	);
}
```

- **No** agregues `purge_all`, `save_settings`, `reset_settings` ni
  `import_settings` al registro: son `Actions::BUILT_IN`. Repetirlos es un error
  de integración, no una costumbre.
- El registro es la lista de acciones disponibles: `Page` pinta sólo las que
  recibe en `$context['operations']`. Si una operación no está registrada, no hay
  botón (y si alguien la invoca igual, `Actions` responde «Operación desconocida»).
- `Purge::purge_all()` devuelve `int`. Si el hosting puede fallar de una forma que
  la clase no puede detectar (proxy de SG), envolvela y devolvé `WP_Error` con el
  motivo: el panel va a decir «no se pudo», nunca «completada».

### 3.4 Nonces y confirmación

- `Actions::nonce_action( $operation )` → `we_cache_op_<operation>`.
- La pestaña de ajustes usa `we_cache_op_save_settings_<tab>`: un nonce emitido
  para Cache no sirve para guardar Archivos.
- Las operaciones destructivas exigen, además del nonce, el campo oculto
  `we_cache_confirm` con el nombre de la operación. Un formulario armado a mano
  sin ese campo se rechaza aunque el nonce sea válido (test en
  `AdminActionsTest::test_a_destructive_action_without_confirmation_is_refused`).
- El botón agrega `confirm()` en el navegador para que la persona lea lo que va a
  pasar. El `confirm()` es una comodidad; la garantía es el servidor.

### 3.5 Render

```php
public static function render(): void {
	if ( ! current_user_can( self::capability() ) ) {
		return;
	}

	$page = new \WeCache\Admin\Page(
		new \WeCache\Admin\Settings( new AdminStorage() ),
		new \WeCache\Admin\Notices(),
		self::capability(),
		self::page_url(),                          // tools.php?page=we-cache o network admin
		admin_url( 'admin-post.php' ),
		self::FORM_ACTION
	);

	$request = wp_unslash( $_GET );
	$tab     = \WeCache\Admin\Page::requested_tab( is_array( $request ) ? $request : array() );

	echo $page->render( $tab, self::context() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- el renderer escapa cada valor.
}

/** @return array<string, mixed> */
private static function context(): array {
	$stats  = Stats::summary();
	$engine = Engine::stats();                     // UNA vez por render (G6.1)
	$status = Dropin::status();

	return array(
		'operations' => array_keys( self::operations() ) + \WeCache\Admin\Actions::BUILT_IN,
		'export_url' => wp_nonce_url(
			add_query_arg(
				array(
					'action'                               => self::FORM_ACTION,
					\WeCache\Admin\Actions::FIELD_OPERATION => 'export_settings',
				),
				admin_url( 'admin-post.php' )
			),
			\WeCache\Admin\Actions::nonce_action( 'export_settings' )
		),
		'network_notice' => self::network_notice(),
		'panel'      => array(
			'state'    => self::serving_state(),   // mode/label/message/alarm
			'engine'   => array(
				'pages'      => (int) $engine['pages'],
				'bytes'      => (int) $engine['bytes'],
				'generation' => (int) $engine['generation'],
				'enabled'    => (bool) $engine['enabled'],
			),
			'dropin'   => $status,
			'blocking' => Diagnostics::count_blocking( Diagnostics::collect() ),
			'unknown'  => self::count_unknown( Diagnostics::collect() ),
		),
		'stats'       => $stats,
		'diagnostics' => array_values( Diagnostics::collect() ),
		'log'         => Log::lines( 200 ),
		'log_note'    => Log::is_debug_enabled()
			? __( 'El registro se apaga solo a las 24 h. Nunca guarda parámetros de URL ni IPs.', 'we-cache' )
			: __( 'El registro está apagado. Los contadores de arriba no dependen de él.', 'we-cache' ),
	);
}
```

Reglas del contexto:

- `Engine::stats()`, `Stats::summary()` y `Diagnostics::collect()` se llaman **una
  vez** y se pasan; el renderer no los llama (así una tabla de 40 filas no
  recorre el disco 40 veces).
- Todo lo que entra al contexto se escapa en la salida. No lo escapes antes: el
  aviso se guarda crudo (una codificación) y se escapa una sola vez al pintarlo.
- `operations` es la lista de acciones registradas; sin `operations`, `Page` pinta
  sólo las internas (`save_settings`, `import_settings`, `reset_settings`,
  `purge_all`).
- `export_url` es opcional: si no se pasa, la pestaña Herramientas muestra la
  instrucción de usar `wp we-cache config get`. La integración registra la
  operación `export_settings` (transmite el `Settings::export()` con
  `Content-Type: application/json` y `Content-Disposition: attachment`) porque
  `Actions` devuelve `true|WP_Error`, no respuestas HTTP.

### 3.6 Ciclo de vida, multisitio y assets

- `Page` y `Actions` reciben la capability: `manage_options` en un sitio,
  `manage_network_options` en una red. La pantalla sigue viviendo en Network Admin
  cuando `is_multisite()` (comportamiento actual de `Admin::register_page()`).
- Los avisos persistentes (`render_notices`) y el test de Site Health **no** se
  mudan a este módulo: los sigue manejando `class-admin.php`.
- Encolar la hoja del panel:

```php
add_action( 'admin_enqueue_scripts', static function ( string $hook ): void {
	if ( false === strpos( $hook, 'we-cache' ) ) {
		return;
	}

	wp_enqueue_style( 'we-cache-admin', plugins_url( 'assets/admin/admin.css', WE_CACHE_FILE ), array(), WE_CACHE_VERSION );
} );
```

- Cargar el dominio de texto en `plugins_loaded`:
  `load_plugin_textdomain( 'we-cache', false, dirname( plugin_basename( WE_CACHE_FILE ) ) . '/languages' );`

### 3.7 Qué se retira de `class-admin.php`

Se borran `handle_action()` (el `switch` con `'Operación completada.'`),
`save_options`, el formulario de tres opciones (`preload_hero`, `css_patterns`,
`defer_external`) y el render único de 350 líneas. Lo que **no** se toca acá:
`serving_state()`, `dropin_watchdog()`, `render_notices()`, el test de Site
Health y `register_page()` (pasan a alimentar el contexto y a montar el menú).

La opción 0.3.0 `preload_hero` se reemplaza por `media.lcp_enabled` +
`media.lcp_priority_images`; `css_patterns` por `optimizer.css_async.patterns`;
`defer_external` por `optimizer.js_delay.*`. La migración la hace el
`Upgrade`/engine worker con su propio test; el panel no lee esas claves viejas.

## 4. Seguridad: qué queda garantizado

- Sin capability inyectada no se pinta **ningún** `<form>` ni `<input>`: ni un
  botón deshabilitado se filtra (`PageMarkupTest`).
- Cada formulario tiene su nonce; cada operación destructiva tiene además el
  campo de confirmación. La verificación está en el servidor, no en el `onclick`.
- Un nonce inválido, una capability ausente o una operación desconocida terminan
  antes de escribir o purgar nada.
- Toda salida pasa por `esc_html`, `esc_attr`, `esc_url`, `esc_textarea` o
  `esc_js` según dónde cae; un valor hostil de la base de datos, de un probe o de
  un aviso no puede convertirse en markup (`PageMarkupTest`).
- El import no acepta claves fuera del esquema, ni archivos de más de 64 KB, ni
  JSON inválido, ni versiones de esquema distintas, ni archivos de otros plugins.
- `bypass_cookies` no permite borrar las cookies de sesión.
- No hay `eval`, `unserialize`, SQL ni lectura de superglobales dentro del
  módulo: el request se recibe como array y se sanea con `sanitize_key`.

## 5. Tests

```bash
composer test:unit -- --filter Admin            # 98 tests, 1658 assertions
composer test:unit -- --filter SettingsTabs     # CA de G6.1
composer test:unit -- --filter AdminActions     # CA de G6.2
composer test:unit -- --filter Import
composer test:unit -- --filter PageMarkup
vendor/bin/phpcs plugin/src/Admin tests/unit/Admin
vendor/bin/phpstan analyse --memory-limit=1G --no-progress plugin/src/Admin tests/unit/Admin
```

| Archivo | Qué fija |
|---|---|
| `SchemaTest` | defaults y saneado iguales a los módulos dueños; cobertura de claves; pestañas; claves desconocidas; `affects_html` |
| `SettingsTabsTest` | guardar cada pestaña persiste; checkbox ausente = apagado; campos ocultos no escribibles; fallo de escritura ≠ purga |
| `AdminActionsTest` | operación desconocida, escritura fallida, purga fallida («no se pudo»), capability, nonce, confirmación, avisos por usuario |
| `ImportTest` | export con forma conocida; round-trip; tope de tamaño; JSON inválido; claves/grupos/version/plugin desconocidos; escritura fallida |
| `PageMarkupTest` | 9 pestañas; un nonce por formulario con su acción; confirmación en las destructivas; escaping; capability; campos ocultos |

## 6. i18n

- Todo texto sale por `__()`, `esc_html__()` o `esc_attr__()` con el dominio
  literal `we-cache`; los plurales por `_n()`.
- Los textos que se guardan en el aviso se traducen al crearlos y se escapan al
  pintarlos: una sola codificación.
- El catálogo se genera con WP-CLI (ver `plugin/languages/README.md`); en esta
  máquina no hay `wp`, así que el `.pot` queda como comando documentado.

## 7. Estado de los criterios de aceptación

| CA | Estado | Cómo se comprueba |
|---|---|---|
| G6.1 `composer test -- --filter SettingsTabs`: guardar cada pestaña persiste, regenera `config.php` y purga sólo si cambió el HTML | **cumplido en módulo** (persistencia y decisión de purga); el `config.php` real lo escribe el `Storage` de la integración | `SettingsTabsTest` + `AdminActionsTest` |
| G6.1 las 9 pestañas cargan sin errores de consola | **pendiente de integración** (ego-browser, `class-admin.php` delegando) | `docs/evidence/G6/` |
| G6.2 operación desconocida → aviso de error, sin purga | **cumplido** | `AdminActionsTest::test_an_unknown_operation_is_an_error_notice_and_no_purge` |
| G6.2 escritura fallida → aviso de error y cero purgas | **cumplido** | `AdminActionsTest::test_a_failed_settings_write_is_an_error_and_zero_purges` |
| G6.2 purga fallida → «no se pudo», no «completada» | **cumplido** | `AdminActionsTest::test_a_failed_purge_says_it_could_not_instead_of_completed` |
| G6.2 los tres botones destructivos piden confirmación | **cumplido en módulo** (nonce + campo + `confirm()`); la prueba con el navegador es de la integración | `PageMarkupTest::test_destructive_forms_carry_a_dedicated_nonce_a_confirmation_field_and_a_js_confirmation` |
| G6.3 todo texto por `__()` con dominio `we-cache` | **cumplido** | `composer lint` sin hallazgos en el módulo |
| G6.3 `wp i18n make-pot` sin warnings | **pendiente de herramientas** (`wp` no está instalado en esta máquina) | `plugin/languages/README.md` |
| Import rechaza claves desconocidas / tamaño / JSON inválido | **cumplido** | `ImportTest` |
| Escaping, nonce y capability por formulario | **cumplido** | `PageMarkupTest` |
