<?php
/**
 * The single source of truth of the settings screen (G6.1).
 *
 * Every key the panel can write appears here exactly once, with its group (where
 * it is stored), its tab (where it is shown), its type, its safe default, its
 * sanitizer, its Spanish label, its Spanish help text, its risk indicator and
 * whether changing it changes the HTML that is stored and served.
 *
 * Nothing else in `WeCache\Admin` invents a key or a default:
 *
 * - `Settings` sanitises and persists through this schema;
 * - `Page` paints the controls described here;
 * - export/import only accepts keys this schema knows;
 * - `Actions` decides whether to purge with `affects_html_change()`.
 *
 * The groups are the storage buckets the plugin already writes:
 *
 * | Group       | Where the integration stores it                                     |
 * |-------------|---------------------------------------------------------------------|
 * | `cache`     | top-level keys of `wp-content/cache/we-cache/config.php` (`RuntimeConfig`) |
 * | `preload`   | `preload.enabled` under `preload`, plus `preload_sitemap` / `preload_sslverify` |
 * | `optimizer` | the option the `WeCache\Optimizer` pipeline reads (`OptimizerSettings::from_array()`) |
 * | `media`     | the option `WeCache\Media` reads (`Media\Settings::from_array()`)   |
 * | `server`    | the option `we_cache_server` of `WeCache\Server\Settings` / `StaticSettings` |
 *
 * The values mirror the modules that own them; `tests/unit/Admin/SchemaTest.php`
 * drives hostile inputs through both sides so the copies cannot drift silently.
 *
 * @package WeCache\Admin
 */

declare(strict_types=1);

namespace WeCache\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Schema {

	public const TAB_PANEL = 'panel';

	public const TAB_CACHE = 'cache';

	public const TAB_FILES = 'archivos';

	public const TAB_MEDIA = 'medios';

	public const TAB_FONTS = 'fuentes';

	public const TAB_PRELOAD = 'precarga';

	public const TAB_ADVANCED = 'avanzado';

	public const TAB_DIAGNOSTICS = 'diagnostico';

	public const TAB_TOOLS = 'herramientas';

	public const GROUP_CACHE = 'cache';

	public const GROUP_PRELOAD = 'preload';

	public const GROUP_OPTIMIZER = 'optimizer';

	public const GROUP_MEDIA = 'media';

	public const GROUP_SERVER = 'server';

	public const RISK_LOW = 'bajo';

	public const RISK_MEDIUM = 'medio';

	public const RISK_HIGH = 'alto';

	/** Page lifetime: ten hours, the value `RuntimeConfig::DEFAULT_TTL` ships. */
	public const DEFAULT_TTL = 36000;

	/** Shorter than an hour is not worth a cache (`RuntimeConfig::MIN_TTL`). */
	public const MIN_TTL = 3600;

	/** A month is the ceiling (`RuntimeConfig::MAX_TTL`). */
	public const MAX_TTL = 2592000;

	/** Divi renders a different document for phones: on by default. */
	public const DEFAULT_MOBILE_VARIANT = true;

	/** What a hit announces to the browser: revalidate, never serve a stale HTML. */
	public const DEFAULT_CACHE_CONTROL = 'max-age=0, must-revalidate';

	/** Total size of the page cache: 500 MB (`RuntimeConfig::DEFAULT_MAX_BYTES`). */
	public const DEFAULT_MAX_BYTES = 524288000;

	public const MIN_MAX_BYTES = 10485760;

	public const MAX_MAX_BYTES = 10737418240;

	/** `s-maxage` ceiling: the same month as the page lifetime. */
	public const MAX_S_MAXAGE = 2592000;

	/**
	 * Campaign parameters that never select a different page.
	 *
	 * A trailing `*` is a prefix. Mirror of `WeCache\Paths::DEFAULT_IGNORED_QUERY_PARAMS`
	 * and of the drop-in's own copy, which runs before WordPress.
	 */
	public const DEFAULT_IGNORED_QUERY_PARAMS = array(
		'utm_*',
		'gclid',
		'gbraid',
		'wbraid',
		'gad_source',
		'gad_campaignid',
		'gclsrc',
		'_ga',
		'_gl',
		'fbclid',
		'fbadid',
		'msclkid',
		'mc_cid',
		'mc_eid',
		'_hsenc',
		'_hsmi',
		'hsa_*',
		'mtm_*',
		'pk_*',
		'srsltid',
		'_ke',
		'_kx',
	);

	/**
	 * Cookies that always mean a private visitor. The panel cannot remove them:
	 * serving a logged-in visitor's page to the world is the one mistake no
	 * configuration is allowed to make (G3.7).
	 */
	public const ALWAYS_BYPASS_COOKIES = array(
		'wordpress_logged_in_',
		'wordpress_sec_',
		'wp-postpass_',
		'wp-resetpass-',
	);

	/** Default cookie prefixes (`Paths::DEFAULT_BYPASS_COOKIES`). */
	public const DEFAULT_BYPASS_COOKIES = array(
		'wordpress_logged_in_',
		'wordpress_sec_',
		'wp-postpass_',
		'wp-resetpass-',
		'comment_author_',
		'woocommerce_items_in_cart',
		'wp_woocommerce_session_',
		'edd_',
		// F4: Polylang and WPML language cookies (see Paths::DEFAULT_BYPASS_COOKIES).
		'pll_language',
		'_icl_current_language',
		'_icl_current_admin_language_',
		'_icl_visitor_lang_js',
		'wpml_',
	);

	/**
	 * Built fields, keyed by id.
	 *
	 * @var array<string, Field>|null
	 */
	private static ?array $fields = null;

	/**
	 * Tabs in display order.
	 *
	 * @return array<string, array{label: string, description: string}>
	 */
	public static function tabs(): array {
		return array(
			self::TAB_PANEL       => array(
				'label'       => __( 'Panel', 'we-cache' ),
				'description' => __( 'Estado del motor, acciones rápidas y estadísticas.', 'we-cache' ),
			),
			self::TAB_CACHE       => array(
				'label'       => __( 'Cache', 'we-cache' ),
				'description' => __( 'Qué se guarda, por cuánto tiempo y para quién.', 'we-cache' ),
			),
			self::TAB_FILES       => array(
				'label'       => __( 'Archivos', 'we-cache' ),
				'description' => __( 'CSS y JavaScript propios del sitio.', 'we-cache' ),
			),
			self::TAB_MEDIA       => array(
				'label'       => __( 'Medios', 'we-cache' ),
				'description' => __( 'Imágenes, fondos y dimensiones.', 'we-cache' ),
			),
			self::TAB_FONTS       => array(
				'label'       => __( 'Fuentes', 'we-cache' ),
				'description' => __( 'Precarga, font-display y conexiones previas.', 'we-cache' ),
			),
			self::TAB_PRELOAD     => array(
				'label'       => __( 'Precarga', 'we-cache' ),
				'description' => __( 'Calentar la cache después de purgarla.', 'we-cache' ),
			),
			self::TAB_ADVANCED    => array(
				'label'       => __( 'Avanzado', 'we-cache' ),
				'description' => __( 'Headers, límite de disco, proxy y reglas de servidor.', 'we-cache' ),
			),
			self::TAB_DIAGNOSTICS => array(
				'label'       => __( 'Diagnóstico', 'we-cache' ),
				'description' => __( 'Requisitos del entorno, contadores y registro.', 'we-cache' ),
			),
			self::TAB_TOOLS       => array(
				'label'       => __( 'Herramientas', 'we-cache' ),
				'description' => __( 'Exportar, importar y restablecer los ajustes.', 'we-cache' ),
			),
		);
	}

	/**
	 * Storage buckets, in declaration order.
	 *
	 * @return list<string>
	 */
	public static function groups(): array {
		return array(
			self::GROUP_CACHE,
			self::GROUP_OPTIMIZER,
			self::GROUP_MEDIA,
			self::GROUP_SERVER,
			self::GROUP_PRELOAD,
		);
	}

	/**
	 * Spanish name of a group, for messages.
	 *
	 * @param string $group Group name.
	 */
	public static function group_label( string $group ): string {
		$labels = array(
			self::GROUP_CACHE     => __( 'cache del motor', 'we-cache' ),
			self::GROUP_OPTIMIZER => __( 'optimización de archivos', 'we-cache' ),
			self::GROUP_MEDIA     => __( 'medios y fuentes', 'we-cache' ),
			self::GROUP_SERVER    => __( 'reglas de servidor', 'we-cache' ),
			self::GROUP_PRELOAD   => __( 'precarga', 'we-cache' ),
		);

		return $labels[ $group ] ?? $group;
	}

	/**
	 * Risk indicator labels, used by the panel next to each control.
	 *
	 * @return array<string, string>
	 */
	public static function risk_labels(): array {
		return array(
			self::RISK_LOW    => __( 'Riesgo bajo', 'we-cache' ),
			self::RISK_MEDIUM => __( 'Riesgo medio', 'we-cache' ),
			self::RISK_HIGH   => __( 'Riesgo alto', 'we-cache' ),
		);
	}

	/**
	 * Spanish label of a risk level.
	 *
	 * @param string $risk Risk level.
	 */
	public static function risk_label( string $risk ): string {
		$labels = self::risk_labels();

		return $labels[ $risk ] ?? $labels[ self::RISK_LOW ];
	}

	/**
	 * Every field, keyed by id, in tab order.
	 *
	 * @return array<string, Field>
	 */
	public static function fields(): array {
		if ( null === self::$fields ) {
			self::$fields = self::build();
		}

		return self::$fields;
	}

	/**
	 * One field by id, or null when the schema does not know it.
	 *
	 * @param string $id Full field id.
	 */
	public static function field( string $id ): ?Field {
		$fields = self::fields();

		return $fields[ $id ] ?? null;
	}

	/**
	 * Fields of one tab, in declaration order.
	 *
	 * @return list<Field>
	 */
	public static function fields_for_tab( string $tab ): array {
		$fields = array();

		foreach ( self::fields() as $field ) {
			if ( $field->tab() === $tab ) {
				$fields[] = $field;
			}
		}

		return $fields;
	}

	/**
	 * Groups a tab writes to, in declaration order.
	 *
	 * @return list<string>
	 */
	public static function groups_for_tab( string $tab ): array {
		$groups = array();

		foreach ( self::fields_for_tab( $tab ) as $field ) {
			if ( ! in_array( $field->group(), $groups, true ) ) {
				$groups[] = $field->group();
			}
		}

		return $groups;
	}

	/**
	 * Safe defaults of every group, in the exact shape each owner stores.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function defaults(): array {
		return array(
			self::GROUP_CACHE     => array(
				'ttl'                  => self::DEFAULT_TTL,
				'mobile_variant'       => self::DEFAULT_MOBILE_VARIANT,
				'ignored_query_params' => self::DEFAULT_IGNORED_QUERY_PARAMS,
				'bypass_cookies'       => self::DEFAULT_BYPASS_COOKIES,
				'vary_cookies'         => array(),
				'cache_control'        => self::DEFAULT_CACHE_CONTROL,
				's_maxage'             => 0,
				'max_bytes'            => self::DEFAULT_MAX_BYTES,
				'trusted_proxy'        => false,
				'hosts_extra'          => array(),
			),
			self::GROUP_OPTIMIZER => array(
				'minify'    => array(
					'enabled'          => false,
					'max_bytes'        => 2097152,
					'exclude_patterns' => array(),
				),
				'css_async' => array(
					'enabled'          => false,
					'mode'             => 'patterns',
					'patterns'         => array(),
					'critical_css'     => '',
					'keep_blocking'    => array( 'style.css', 'et-core-unified' ),
					'exclude_patterns' => array(),
					'csp'              => '',
				),
				'js_defer'  => array(
					'enabled'           => false,
					'exclude_patterns'  => array(
						'jquery',
						'jquery-migrate',
						'/wp-includes/js/jquery/',
						'webtoffee',
						'cookie-consent',
						'gcm.min.js',
						'cookieyes',
					),
					'external_patterns' => array(
						'googletagmanager.com',
						'google-analytics.com',
						'connect.facebook.net',
						'script.crazyegg.com',
						'hotjar',
						'clarity.ms',
						'tiktok',
						'snap.licdn.com',
						'px.ads.linkedin.com',
						'bat.bing.com',
					),
					'defer_external'    => false,
				),
				'js_delay'  => array(
					'enabled'         => false,
					'mode'            => 'whitelist',
					'timeout'         => 10,
					'whitelist'       => array(
						'googletagmanager.com',
						'google-analytics.com',
						'analytics.google.com',
						'connect.facebook.net',
						'script.crazyegg.com',
						'static.hotjar.com',
						'script.hotjar.com',
						'clarity.ms',
						'analytics.tiktok.com',
						'snap.licdn.com',
						'px.ads.linkedin.com',
						'bat.bing.com',
					),
					'never_delay'     => array(
						'webtoffee',
						'cookie-consent',
						'cookieyes',
						'gcm.min.js',
						'cookiebot',
						'complianz',
						'borlabs',
						'onetrust',
						'iubenda',
						'termly',
						'usercentrics',
					),
					'inline_patterns' => array(
						'gtm.start',
						'googletagmanager.com',
						'gtag(',
						'dataLayer.push',
						'fbq(',
						'hj(',
						'clarity(',
						'_linkedin_',
						'ttq.',
						'crazyegg',
					),
					'safe_mode'       => true,
					'loader_url'      => '',
				),
			),
			self::GROUP_MEDIA     => array(
				'lcp_enabled'            => true,
				'lcp_image_url'          => '',
				'lcp_priority_images'    => 1,
				'mobile_max_width'       => 980,
				'lazyload_enabled'       => true,
				'lazyload_skip_images'   => 1,
				'lazyload_backgrounds'   => false,
				'lazyload_exclusions'    => array( 'et_pb_slider' ),
				'dimensions_enabled'     => true,
				'fonts_enabled'          => true,
				'fonts_preload'          => array(),
				'fonts_google_local'     => false,
				'font_display_swap'      => true,
				'resource_hints_enabled' => true,
				'preconnect_hosts'       => array(),
				'dns_prefetch_hosts'     => array(),
				'delayed_hosts'          => array(),
			),
			self::GROUP_SERVER    => array(
				'browser_cache' => array(
					'enabled'              => false,
					'images_fonts_max_age' => 10368000,
					'assets_max_age'       => 31536000,
					'compression'          => true,
				),
				'static_html'   => array(
					'enabled'        => false,
					'precompress'    => true,
					'mobile_variant' => false,
				),
			),
			self::GROUP_PRELOAD   => array(
				'enabled'   => true,
				'sitemap'   => '',
				'sslverify' => true,
			),
		);
	}

	/**
	 * Safe defaults of one group.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults_for( string $group ): array {
		$defaults = self::defaults();

		return $defaults[ $group ] ?? array();
	}

	/**
	 * Sanitise a whole group: every field, every time, over its default.
	 *
	 * @param string               $group Group name.
	 * @param array<string, mixed> $raw   Stored or submitted values.
	 * @return array<string, mixed>
	 */
	public static function sanitize( string $group, array $raw ): array {
		$clean = self::defaults_for( $group );

		foreach ( self::fields() as $field ) {
			if ( $field->group() !== $group ) {
				continue;
			}

			$path   = $field->path();
			$parent = self::get_path( $raw, array_slice( $path, 0, -1 ) );
			$leaf   = (string) $path[ count( $path ) - 1 ];
			$value  = is_array( $parent ) && array_key_exists( $leaf, $parent ) ? $parent[ $leaf ] : $field->default_value();

			$clean = self::set_path( $clean, $path, $field->sanitize( $value ) );
		}

		if ( self::GROUP_CACHE === $group ) {
			$clean['bypass_cookies'] = self::with_always_bypass_cookies( $clean['bypass_cookies'] ?? array() );
		}

		return $clean;
	}

	/**
	 * The mandatory bypass cookies, first, plus the configured ones.
	 *
	 * Mirrors `Paths::bypass_cookies()`: the panel can add prefixes, never remove
	 * the four that mean a private visitor.
	 *
	 * @param mixed $configured Configured list.
	 * @return list<string>
	 */
	private static function with_always_bypass_cookies( $configured ): array {
		$tokens = array();

		foreach ( is_array( $configured ) ? $configured : array() as $token ) {
			if ( ! is_scalar( $token ) || is_bool( $token ) ) {
				continue;
			}

			$token = strtolower( trim( (string) $token ) );

			if ( '' !== $token ) {
				$tokens[] = $token;
			}
		}

		return array_values( array_unique( array_merge( self::ALWAYS_BYPASS_COOKIES, $tokens ) ) );
	}

	/**
	 * Leaf paths of every field of a group, as `a.b.c` strings.
	 *
	 * @return list<string>
	 */
	public static function known_paths( string $group ): array {
		$paths = array();

		foreach ( self::fields() as $field ) {
			if ( $field->group() === $group ) {
				$paths[] = implode( '.', $field->path() );
			}
		}

		return $paths;
	}

	/**
	 * Submitted paths the schema does not know, as `group.path` strings.
	 *
	 * Import rejects a file with unknown keys instead of dropping them silently:
	 * a key nobody reads is a setting the operator thinks they changed.
	 *
	 * @param string               $group  Group name.
	 * @param array<string, mixed> $values Raw group values.
	 * @return list<string>
	 */
	public static function unknown_keys( string $group, array $values ): array {
		$known   = array_flip( self::known_paths( $group ) );
		$unknown = array();

		foreach ( array_keys( $values ) as $key ) {
			$key    = (string) $key;
			$nested = is_array( $values[ $key ] ) ? $values[ $key ] : null;

			if ( null !== $nested && ! isset( $known[ $key ] ) ) {
				$unknown = array_merge( $unknown, self::unknown_keys( $group, self::with_prefix( $nested, $key ) ) );

				continue;
			}

			if ( ! isset( $known[ $key ] ) ) {
				$unknown[] = $group . '.' . $key;
			}
		}

		return $unknown;
	}

	/**
	 * Whether any HTML-affecting field of a group changed between two values.
	 *
	 * This is the only reason the caller purges after saving (G6.1).
	 *
	 * @param string               $group  Group name.
	 * @param array<string, mixed> $before Values before the change.
	 * @param array<string, mixed> $after  Values after the change.
	 */
	public static function affects_html_change( string $group, array $before, array $after ): bool {
		foreach ( self::fields() as $field ) {
			if ( $field->group() !== $group || ! $field->affects_html() ) {
				continue;
			}

			if ( self::get_path( $before, $field->path() ) !== self::get_path( $after, $field->path() ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Prefix the first level of a nested array with its parent key.
	 *
	 * @param array<string, mixed> $values Nested values.
	 * @param string               $prefix Parent key.
	 * @return array<string, mixed>
	 */
	private static function with_prefix( array $values, string $prefix ): array {
		$prefixed = array();

		foreach ( $values as $key => $value ) {
			$prefixed[ $prefix . '.' . (string) $key ] = $value;
		}

		return $prefixed;
	}

	/**
	 * Build every field from the defaults, so a control can never paint a value
	 * the sanitizer would not produce.
	 *
	 * @return array<string, Field>
	 */
	private static function build(): array {
		$defaults = self::defaults();
		$fields   = array();

		/**
		 * Adds a field and returns nothing: the order of the calls is the order
		 * of the controls.
		 *
		 * @param array{
		 *     id: string,
		 *     group: string,
		 *     path: list<string>,
		 *     tab: string,
		 *     type: string,
		 *     label: string,
		 *     help: string,
		 *     risk: string,
		 *     affects_html?: bool,
		 *     min?: int|null,
		 *     max?: int|null,
		 *     zero_allowed?: bool,
		 *     choices?: array<string, string>,
		 *     pattern?: string|null,
		 *     fallback_when_empty?: bool,
		 *     bool_style?: string,
		 *     hidden?: bool
		 * } $definition Field definition without its default.
		 */
		$add = static function ( array $definition ) use ( &$fields, $defaults ): void {
			$definition['default']  = self::get_path( $defaults[ $definition['group'] ] ?? array(), $definition['path'] );
			$field                  = new Field( $definition );
			$fields[ $field->id() ] = $field;
		};

		// --- Cache (engine keys) -------------------------------------------------
		$add(
			array(
				'id'           => 'cache.ttl',
				'group'        => self::GROUP_CACHE,
				'path'         => array( 'ttl' ),
				'tab'          => self::TAB_CACHE,
				'type'         => Field::TYPE_INT,
				'label'        => __( 'Tiempo de vida de las páginas (segundos)', 'we-cache' ),
				'help'         => __( 'Cuánto tiempo se guarda una página antes de volver a generarse. 0 significa que no vence nunca y no se recomienda: los nonces que imprimen algunos plugins dejan de valer. Por defecto, 10 horas.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'min'          => self::MIN_TTL,
				'max'          => self::MAX_TTL,
				'zero_allowed' => true,
			)
		);
		$add(
			array(
				'id'           => 'cache.mobile_variant',
				'group'        => self::GROUP_CACHE,
				'path'         => array( 'mobile_variant' ),
				'tab'          => self::TAB_CACHE,
				'type'         => Field::TYPE_BOOL,
				'label'        => __( 'Cache separada para móviles', 'we-cache' ),
				'help'         => __( 'Guarda una copia distinta para celulares. Con Divi es obligatorio: el tema entrega otra imagen y otro CSS al móvil. Cambiarlo invalida la cache entera.', 'we-cache' ),
				'risk'         => self::RISK_MEDIUM,
				'affects_html' => true,
				'bool_style'   => Field::BOOL_SERVER,
			)
		);
		$add(
			array(
				'id'           => 'cache.ignored_query_params',
				'group'        => self::GROUP_CACHE,
				'path'         => array( 'ignored_query_params' ),
				'tab'          => self::TAB_CACHE,
				'type'         => Field::TYPE_TOKENS,
				'label'        => __( 'Parámetros de URL que no cambian la página', 'we-cache' ),
				'help'         => __( 'Uno por línea. Los parámetros de campaña y de analítica caen en la misma página cacheada en vez de generar una copia por variante. Un asterisco al final es prefijo.', 'we-cache' ),
				'risk'         => self::RISK_MEDIUM,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'    => 'cache.bypass_cookies',
				'group' => self::GROUP_CACHE,
				'path'  => array( 'bypass_cookies' ),
				'tab'   => self::TAB_CACHE,
				'type'  => Field::TYPE_TOKENS,
				'label' => __( 'Cookies que nunca reciben cache', 'we-cache' ),
				'help'  => __( 'Prefijos de cookie, uno por línea. Quien tenga una de estas cookies recibe la página generada por WordPress, como un visitante con sesión iniciada. Las de sesión y las de contraseña son obligatorias y no se pueden quitar.', 'we-cache' ),
				'risk'  => self::RISK_HIGH,
			)
		);
		$add(
			array(
				'id'           => 'cache.vary_cookies',
				'group'        => self::GROUP_CACHE,
				'path'         => array( 'vary_cookies' ),
				'tab'          => self::TAB_CACHE,
				'type'         => Field::TYPE_TOKENS,
				'label'        => __( 'Cookies que separan copias', 'we-cache' ),
				'help'         => __( 'Prefijos de cookie, uno por línea. La página se guarda en una copia por combinación de estas cookies. Es para contenido que cambia según una cookie (idioma, moneda), no para excluir visitantes.', 'we-cache' ),
				'risk'         => self::RISK_HIGH,
				'affects_html' => true,
			)
		);

		// --- Archivos (optimizer) ------------------------------------------------
		$add(
			array(
				'id'           => 'optimizer.minify.enabled',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'minify', 'enabled' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_BOOL,
				'label'        => __( 'Minificar CSS y JavaScript', 'we-cache' ),
				'help'         => __( 'Entrega el CSS y el JS propios del sitio en versiones más livianas y las sirve desde la carpeta de cache. No toca archivos de otros dominios ni los que ya están minificados.', 'we-cache' ),
				'risk'         => self::RISK_MEDIUM,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.minify.max_bytes',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'minify', 'max_bytes' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_INT,
				'label'        => __( 'Tamaño máximo por archivo (bytes)', 'we-cache' ),
				'help'         => __( 'Arriba de este tamaño el archivo se deja como está. Protege la memoria del servidor.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
				'min'          => 1024,
				'max'          => 8388608,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.minify.exclude_patterns',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'minify', 'exclude_patterns' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_STRINGS,
				'label'        => __( 'Archivos que no se minifican', 'we-cache' ),
				'help'         => __( 'Fragmentos de URL, uno por línea.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.css_async.enabled',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'css_async', 'enabled' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_BOOL,
				'label'        => __( 'Cargar el CSS sin bloquear', 'we-cache' ),
				'help'         => __( 'La página se muestra antes de que lleguen todas las hojas de estilo. Se agrega un respaldo para navegadores sin JavaScript.', 'we-cache' ),
				'risk'         => self::RISK_HIGH,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.css_async.mode',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'css_async', 'mode' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_CHOICE,
				'label'        => __( 'Modo de CSS asíncrono', 'we-cache' ),
				'help'         => __( 'Por patrón es seguro y selectivo. Todo salvo el crítico necesita que pegues el CSS crítico abajo.', 'we-cache' ),
				'risk'         => self::RISK_MEDIUM,
				'affects_html' => true,
				'choices'      => array(
					'patterns' => __( 'Sólo las hojas que coincidan', 'we-cache' ),
					'critical' => __( 'Todo salvo el CSS crítico', 'we-cache' ),
				),
			)
		);
		$add(
			array(
				'id'           => 'optimizer.css_async.patterns',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'css_async', 'patterns' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_STRINGS,
				'label'        => __( 'Hojas no críticas', 'we-cache' ),
				'help'         => __( 'Fragmentos de URL, uno por línea (por ejemplo swiper, animate.css). Nunca pongas el CSS del tema: vas a ver la página sin estilos.', 'we-cache' ),
				'risk'         => self::RISK_HIGH,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.css_async.critical_css',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'css_async', 'critical_css' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_TEXTAREA,
				'label'        => __( 'CSS crítico', 'we-cache' ),
				'help'         => __( 'Reglas que se insertan en el head para que la parte visible se pinte al instante. Se pide por plantilla (home, página, entrada, archivo, producto).', 'we-cache' ),
				'risk'         => self::RISK_MEDIUM,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.css_async.keep_blocking',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'css_async', 'keep_blocking' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_STRINGS,
				'label'        => __( 'Nunca diferir', 'we-cache' ),
				'help'         => __( 'Fragmentos de URL que siguen bloqueando aunque el modo sea todo asíncrono. Por defecto protege style.css y el CSS unificado de Divi.', 'we-cache' ),
				'risk'         => self::RISK_MEDIUM,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.css_async.exclude_patterns',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'css_async', 'exclude_patterns' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_STRINGS,
				'label'        => __( 'Hojas que nunca se tocan', 'we-cache' ),
				'help'         => __( 'Fragmentos de URL, uno por línea.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.css_async.csp',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'css_async', 'csp' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_TEXTAREA,
				'label'        => __( 'Content-Security-Policy del sitio', 'we-cache' ),
				'help'         => __( 'Lo completa el diagnóstico con el header real del sitio. Si la política no permite código en línea, el CSS asíncrono no se aplica: es una degradación segura, no un error.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
				'hidden'       => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.js_defer.enabled',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'js_defer', 'enabled' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_BOOL,
				'label'        => __( 'Diferir JavaScript', 'we-cache' ),
				'help'         => __( 'Los scripts se descargan en paralelo y se ejecutan después del HTML. Nunca se difieren jQuery, el plugin de cookies ni los scripts con código en línea pegado.', 'we-cache' ),
				'risk'         => self::RISK_MEDIUM,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.js_defer.exclude_patterns',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'js_defer', 'exclude_patterns' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_STRINGS,
				'label'        => __( 'Scripts que no se difieren', 'we-cache' ),
				'help'         => __( 'Fragmentos de URL, uno por línea.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.js_defer.external_patterns',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'js_defer', 'external_patterns' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_STRINGS,
				'label'        => __( 'Terceros que no se difieren', 'we-cache' ),
				'help'         => __( 'Fragmentos de URL de terceros que quedan para el retraso hasta la interacción, uno por línea.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.js_defer.defer_external',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'js_defer', 'defer_external' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_BOOL,
				'label'        => __( 'Diferir también los scripts externos', 'we-cache' ),
				'help'         => __( 'Apagado: los terceros se retrasan hasta la interacción. Diferirlos igual los descarga mientras la página carga.', 'we-cache' ),
				'risk'         => self::RISK_MEDIUM,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.js_delay.enabled',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'js_delay', 'enabled' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_BOOL,
				'label'        => __( 'Retrasar scripts de terceros', 'we-cache' ),
				'help'         => __( 'Google Tag Manager, píxeles y chats no se descargan hasta que el visitante toca la página. Es la mayor mejora de velocidad de carga y la que más hay que probar.', 'we-cache' ),
				'risk'         => self::RISK_HIGH,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.js_delay.mode',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'js_delay', 'mode' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_CHOICE,
				'label'        => __( 'Modo de retraso', 'we-cache' ),
				'help'         => __( 'Sólo la lista blanca retrasa los terceros conocidos. Todo salvo las exclusiones es avanzado: probalo con el sitio abierto en otra pestaña.', 'we-cache' ),
				'risk'         => self::RISK_HIGH,
				'affects_html' => true,
				'choices'      => array(
					'whitelist'  => __( 'Sólo la lista blanca', 'we-cache' ),
					'aggressive' => __( 'Todo salvo las exclusiones', 'we-cache' ),
				),
			)
		);
		$add(
			array(
				'id'           => 'optimizer.js_delay.timeout',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'js_delay', 'timeout' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_INT,
				'label'        => __( 'Segundos de espera', 'we-cache' ),
				'help'         => __( 'Si el visitante no interactúa, los scripts se cargan igual después de estos segundos. 0 significa sólo con interacción.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
				'min'          => 0,
				'max'          => 60,
				'zero_allowed' => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.js_delay.whitelist',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'js_delay', 'whitelist' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_STRINGS,
				'label'        => __( 'Terceros que se retrasan', 'we-cache' ),
				'help'         => __( 'Dominios o fragmentos de URL, uno por línea.', 'we-cache' ),
				'risk'         => self::RISK_MEDIUM,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.js_delay.never_delay',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'js_delay', 'never_delay' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_STRINGS,
				'label'        => __( 'Nunca retrasar', 'we-cache' ),
				'help'         => __( 'Consentimiento y todo lo que tenga que correr antes que los tags, uno por línea. Un valor vacío retrasa todo lo demás: no borres esta lista sin probar el banner de cookies.', 'we-cache' ),
				'risk'         => self::RISK_HIGH,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.js_delay.inline_patterns',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'js_delay', 'inline_patterns' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_STRINGS,
				'label'        => __( 'Código en línea de terceros', 'we-cache' ),
				'help'         => __( 'Fragmentos del código en línea que arma el pedido de un tercero (por ejemplo gtm.start), uno por línea. El retraso mira la URL y este código.', 'we-cache' ),
				'risk'         => self::RISK_MEDIUM,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.js_delay.safe_mode',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'js_delay', 'safe_mode' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_BOOL,
				'label'        => __( 'Modo seguro', 'we-cache' ),
				'help'         => __( 'En el modo avanzado deja afuera jQuery, WordPress, el tema y el consentimiento de cookies. Dejalo activado.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'optimizer.js_delay.loader_url',
				'group'        => self::GROUP_OPTIMIZER,
				'path'         => array( 'js_delay', 'loader_url' ),
				'tab'          => self::TAB_FILES,
				'type'         => Field::TYPE_URL,
				'label'        => __( 'URL del loader de retraso', 'we-cache' ),
				'help'         => __( 'Vacío usa el loader que trae el plugin. Sólo cambialo si servís el archivo desde un CDN propio.', 'we-cache' ),
				'risk'         => self::RISK_MEDIUM,
				'affects_html' => true,
			)
		);

		// --- Medios (media group, first half) ------------------------------------
		$add(
			array(
				'id'           => 'media.lcp_enabled',
				'group'        => self::GROUP_MEDIA,
				'path'         => array( 'lcp_enabled' ),
				'tab'          => self::TAB_MEDIA,
				'type'         => Field::TYPE_BOOL,
				'label'        => __( 'Imagen LCP', 'we-cache' ),
				'help'         => __( 'Marca como prioritaria la imagen más grande del primer pantallazo (no la primera del HTML), la saca del lazyload y la precarga. En Divi elige la imagen que corresponde a cada dispositivo.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
				'bool_style'   => Field::BOOL_MEDIA,
			)
		);
		$add(
			array(
				'id'           => 'media.lcp_image_url',
				'group'        => self::GROUP_MEDIA,
				'path'         => array( 'lcp_image_url' ),
				'tab'          => self::TAB_MEDIA,
				'type'         => Field::TYPE_URL,
				'label'        => __( 'URL manual de la imagen LCP', 'we-cache' ),
				'help'         => __( 'Sólo si la detección automática falla. Pegá la URL de la imagen principal de esta página: tiene prioridad sobre la detección automática.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'media.lcp_priority_images',
				'group'        => self::GROUP_MEDIA,
				'path'         => array( 'lcp_priority_images' ),
				'tab'          => self::TAB_MEDIA,
				'type'         => Field::TYPE_INT,
				'label'        => __( 'Imágenes prioritarias', 'we-cache' ),
				'help'         => __( 'Cuántas imágenes de arriba de la página se cargan sin diferir. 1 es lo recomendado.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
				'min'          => 1,
				'max'          => 10,
			)
		);
		$add(
			array(
				'id'           => 'media.mobile_max_width',
				'group'        => self::GROUP_MEDIA,
				'path'         => array( 'mobile_max_width' ),
				'tab'          => self::TAB_MEDIA,
				'type'         => Field::TYPE_INT,
				'label'        => __( 'Ancho de la variante móvil (px)', 'we-cache' ),
				'help'         => __( 'Ancho máximo de la cache móvil. Con Divi, 980. Cambialo sólo si cambiaste los breakpoints del tema.', 'we-cache' ),
				'risk'         => self::RISK_MEDIUM,
				'affects_html' => true,
				'min'          => 320,
				'max'          => 1920,
			)
		);
		$add(
			array(
				'id'           => 'media.lazyload_enabled',
				'group'        => self::GROUP_MEDIA,
				'path'         => array( 'lazyload_enabled' ),
				'tab'          => self::TAB_MEDIA,
				'type'         => Field::TYPE_BOOL,
				'label'        => __( 'Diferir imágenes', 'we-cache' ),
				'help'         => __( 'Carga las imágenes y los iframes que están fuera de pantalla recién cuando el visitante llega. La imagen principal y las primeras N nunca se difieren.', 'we-cache' ),
				'risk'         => self::RISK_MEDIUM,
				'affects_html' => true,
				'bool_style'   => Field::BOOL_MEDIA,
			)
		);
		$add(
			array(
				'id'           => 'media.lazyload_skip_images',
				'group'        => self::GROUP_MEDIA,
				'path'         => array( 'lazyload_skip_images' ),
				'tab'          => self::TAB_MEDIA,
				'type'         => Field::TYPE_INT,
				'label'        => __( 'Imágenes sin diferir', 'we-cache' ),
				'help'         => __( 'Cuántas imágenes de arriba de la página se cargan siempre. 1 es lo recomendado.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
				'min'          => 0,
				'max'          => 10,
				'zero_allowed' => true,
			)
		);
		$add(
			array(
				'id'           => 'media.lazyload_backgrounds',
				'group'        => self::GROUP_MEDIA,
				'path'         => array( 'lazyload_backgrounds' ),
				'tab'          => self::TAB_MEDIA,
				'type'         => Field::TYPE_BOOL,
				'label'        => __( 'Diferir fondos', 'we-cache' ),
				'help'         => __( 'También difiere las imágenes de fondo de las secciones. Viene apagado: hasta que carga el script, el fondo se ve liso. Probalo antes de activarlo.', 'we-cache' ),
				'risk'         => self::RISK_HIGH,
				'affects_html' => true,
				'bool_style'   => Field::BOOL_MEDIA,
			)
		);
		$add(
			array(
				'id'                  => 'media.lazyload_exclusions',
				'group'               => self::GROUP_MEDIA,
				'path'                => array( 'lazyload_exclusions' ),
				'tab'                 => self::TAB_MEDIA,
				'type'                => Field::TYPE_CLASSES,
				'label'               => __( 'Exclusiones', 'we-cache' ),
				'help'                => __( 'Clases CSS que nunca se optimizan, una por línea. Por defecto et_pb_slider: el slider de Divi mide sus diapositivas antes de que las imágenes diferidas tengan tamaño y se rompe.', 'we-cache' ),
				'risk'                => self::RISK_MEDIUM,
				'affects_html'        => true,
				'fallback_when_empty' => true,
			)
		);
		$add(
			array(
				'id'           => 'media.dimensions_enabled',
				'group'        => self::GROUP_MEDIA,
				'path'         => array( 'dimensions_enabled' ),
				'tab'          => self::TAB_MEDIA,
				'type'         => Field::TYPE_BOOL,
				'label'        => __( 'Completar dimensiones faltantes', 'we-cache' ),
				'help'         => __( 'Completa width y height de las imágenes locales para que el navegador reserve el espacio y no salte el contenido (CLS).', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
				'bool_style'   => Field::BOOL_MEDIA,
			)
		);

		// --- Fuentes (media group, second half) ----------------------------------
		$add(
			array(
				'id'           => 'media.fonts_enabled',
				'group'        => self::GROUP_MEDIA,
				'path'         => array( 'fonts_enabled' ),
				'tab'          => self::TAB_FONTS,
				'type'         => Field::TYPE_BOOL,
				'label'        => __( 'Optimizar fuentes', 'we-cache' ),
				'help'         => __( 'Precarga las fuentes del primer render y agrega font-display: swap a las locales. El texto se ve con la fuente del sistema mientras llega la del diseño.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
				'bool_style'   => Field::BOOL_MEDIA,
			)
		);
		$add(
			array(
				'id'           => 'media.fonts_preload',
				'group'        => self::GROUP_MEDIA,
				'path'         => array( 'fonts_preload' ),
				'tab'          => self::TAB_FONTS,
				'type'         => Field::TYPE_URLS,
				'label'        => __( 'Precargar fuentes', 'we-cache' ),
				'help'         => __( 'Una URL por línea. El botón Detectar fuentes del primer render propone las que usa el body y los títulos, y vos confirmás antes de guardar.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'media.fonts_google_local',
				'group'        => self::GROUP_MEDIA,
				'path'         => array( 'fonts_google_local' ),
				'tab'          => self::TAB_FONTS,
				'type'         => Field::TYPE_BOOL,
				'label'        => __( 'Google Fonts local', 'we-cache' ),
				'help'         => __( 'Activalo recién cuando las fuentes de Google estén alojadas en el sitio: quita el preconnect y el stylesheet remotos.', 'we-cache' ),
				'risk'         => self::RISK_HIGH,
				'affects_html' => true,
				'bool_style'   => Field::BOOL_MEDIA,
			)
		);
		$add(
			array(
				'id'           => 'media.font_display_swap',
				'group'        => self::GROUP_MEDIA,
				'path'         => array( 'font_display_swap' ),
				'tab'          => self::TAB_FONTS,
				'type'         => Field::TYPE_BOOL,
				'label'        => __( 'font-display: swap', 'we-cache' ),
				'help'         => __( 'Agrega font-display: swap a las fuentes locales que no lo declaran, así el texto se ve con la fuente del sistema mientras llega la del diseño.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
				'bool_style'   => Field::BOOL_MEDIA,
			)
		);
		$add(
			array(
				'id'           => 'media.resource_hints_enabled',
				'group'        => self::GROUP_MEDIA,
				'path'         => array( 'resource_hints_enabled' ),
				'tab'          => self::TAB_FONTS,
				'type'         => Field::TYPE_BOOL,
				'label'        => __( 'Preconnect y dns-prefetch', 'we-cache' ),
				'help'         => __( 'Abre la conexión con los hosts que la página realmente usa. Un host cuyos scripts están retrasados no se preconnecta: esa conexión es justo la que el retraso evita.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
				'bool_style'   => Field::BOOL_MEDIA,
			)
		);
		$add(
			array(
				'id'           => 'media.preconnect_hosts',
				'group'        => self::GROUP_MEDIA,
				'path'         => array( 'preconnect_hosts' ),
				'tab'          => self::TAB_FONTS,
				'type'         => Field::TYPE_HOSTS,
				'label'        => __( 'Preconnect', 'we-cache' ),
				'help'         => __( 'Un host por línea. Se agrega sólo si la página realmente lo usa y si sus requests no están retrasados.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'media.dns_prefetch_hosts',
				'group'        => self::GROUP_MEDIA,
				'path'         => array( 'dns_prefetch_hosts' ),
				'tab'          => self::TAB_FONTS,
				'type'         => Field::TYPE_HOSTS,
				'label'        => __( 'DNS-prefetch', 'we-cache' ),
				'help'         => __( 'Un host por línea, para conexiones que se abren más tarde (video, mapas, chat).', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
			)
		);
		$add(
			array(
				'id'           => 'media.delayed_hosts',
				'group'        => self::GROUP_MEDIA,
				'path'         => array( 'delayed_hosts' ),
				'tab'          => self::TAB_FONTS,
				'type'         => Field::TYPE_HOSTS,
				'label'        => __( 'Hosts retrasados', 'we-cache' ),
				'help'         => __( 'Lo escribe el optimizador de retraso: son los hosts que nunca se preconnectan. No hace falta editarlo a mano.', 'we-cache' ),
				'risk'         => self::RISK_LOW,
				'affects_html' => true,
				'hidden'       => true,
			)
		);

		// --- Precarga (preload) --------------------------------------------------
		$add(
			array(
				'id'         => 'preload.enabled',
				'group'      => self::GROUP_PRELOAD,
				'path'       => array( 'enabled' ),
				'tab'        => self::TAB_PRELOAD,
				'type'       => Field::TYPE_BOOL,
				'label'      => __( 'Precargar después de purgar', 'we-cache' ),
				'help'       => __( 'Después de purgar, el plugin pide en segundo plano las páginas del sitemap para que el primer visitante no pague la generación. Nunca lo hace durante una visita.', 'we-cache' ),
				'risk'       => self::RISK_LOW,
				'bool_style' => Field::BOOL_SERVER,
			)
		);
		$add(
			array(
				'id'    => 'preload.sitemap',
				'group' => self::GROUP_PRELOAD,
				'path'  => array( 'sitemap' ),
				'tab'   => self::TAB_PRELOAD,
				'type'  => Field::TYPE_URL,
				'label' => __( 'URL del sitemap', 'we-cache' ),
				'help'  => __( 'Vacío: se usa /sitemap_index.xml, /wp-sitemap.xml o /sitemap.xml, el primero que exista.', 'we-cache' ),
				'risk'  => self::RISK_LOW,
			)
		);
		$add(
			array(
				'id'         => 'preload.sslverify',
				'group'      => self::GROUP_PRELOAD,
				'path'       => array( 'sslverify' ),
				'tab'        => self::TAB_PRELOAD,
				'type'       => Field::TYPE_BOOL,
				'label'      => __( 'Verificar el certificado TLS en la precarga', 'we-cache' ),
				'help'       => __( 'Dejalo activado. Apagalo sólo en un sitio de desarrollo con un certificado autofirmado.', 'we-cache' ),
				'risk'       => self::RISK_MEDIUM,
				'bool_style' => Field::BOOL_SERVER,
			)
		);

		// --- Avanzado (cache + server) -------------------------------------------
		$add(
			array(
				'id'         => 'cache.cache_control',
				'group'      => self::GROUP_CACHE,
				'path'       => array( 'cache_control' ),
				'tab'        => self::TAB_ADVANCED,
				'type'       => Field::TYPE_CACHE_CONTROL,
				'label'      => __( 'Cache-Control de las páginas', 'we-cache' ),
				'help'       => __( 'Lo que el navegador guarda de una página servida por el motor. Este valor es el que corresponde a HTML dinámico: el navegador revalida y nunca muestra una copia vieja.', 'we-cache' ),
				'risk'       => self::RISK_HIGH,
				'bool_style' => Field::BOOL_SERVER,
			)
		);
		$add(
			array(
				'id'           => 'cache.s_maxage',
				'group'        => self::GROUP_CACHE,
				'path'         => array( 's_maxage' ),
				'tab'          => self::TAB_ADVANCED,
				'type'         => Field::TYPE_INT,
				'label'        => __( 's-maxage para el proxy del hosting (segundos)', 'we-cache' ),
				'help'         => __( '0 = no se manda. Si tu hosting tiene un proxy que cachea HTML, las purgas del plugin lo invalidan y además esto le pone un techo. No lo actives sin verificar la purga del proxy.', 'we-cache' ),
				'risk'         => self::RISK_HIGH,
				'min'          => 0,
				'max'          => self::MAX_S_MAXAGE,
				'zero_allowed' => true,
			)
		);
		$add(
			array(
				'id'    => 'cache.max_bytes',
				'group' => self::GROUP_CACHE,
				'path'  => array( 'max_bytes' ),
				'tab'   => self::TAB_ADVANCED,
				'type'  => Field::TYPE_INT,
				'label' => __( 'Tamaño máximo de la cache (bytes)', 'we-cache' ),
				'help'  => __( 'Cuando el árbol de páginas supera este tamaño, el recolector borra las más viejas. 500 MB es el valor por defecto; el mínimo es 10 MB y el máximo 10 GB.', 'we-cache' ),
				'risk'  => self::RISK_LOW,
				'min'   => self::MIN_MAX_BYTES,
				'max'   => self::MAX_MAX_BYTES,
			)
		);
		$add(
			array(
				'id'           => 'cache.trusted_proxy',
				'group'        => self::GROUP_CACHE,
				'path'         => array( 'trusted_proxy' ),
				'tab'          => self::TAB_ADVANCED,
				'type'         => Field::TYPE_BOOL,
				'label'        => __( 'Confiar en el proxy del hosting', 'we-cache' ),
				'help'         => __( 'Usa X-Forwarded-Proto para decidir si la página se sirve por https. Activalo sólo si el sitio está detrás de un proxy o CDN y las URLs quedan en http; si te equivocás, se pueden guardar páginas con el esquema equivocado.', 'we-cache' ),
				'risk'         => self::RISK_HIGH,
				'affects_html' => true,
				'bool_style'   => Field::BOOL_SERVER,
			)
		);
		$add(
			array(
				'id'    => 'cache.hosts_extra',
				'group' => self::GROUP_CACHE,
				'path'  => array( 'hosts_extra' ),
				'tab'   => self::TAB_ADVANCED,
				'type'  => Field::TYPE_HOSTS,
				'label' => __( 'Dominios propios adicionales (alias)', 'we-cache' ),
				'help'  => __( 'Un dominio por línea. El motor sólo sirve cache para los dominios del sitio y estos alias. Nunca un dominio ajeno.', 'we-cache' ),
				'risk'  => self::RISK_MEDIUM,
			)
		);
		$add(
			array(
				'id'         => 'server.browser_cache.enabled',
				'group'      => self::GROUP_SERVER,
				'path'       => array( 'browser_cache', 'enabled' ),
				'tab'        => self::TAB_ADVANCED,
				'type'       => Field::TYPE_BOOL,
				'label'      => __( 'Cache del navegador para archivos estáticos', 'we-cache' ),
				'help'       => __( 'Le dice al navegador que guarde imágenes, fuentes, CSS y JS. No cambia el HTML: eso lo sigue decidiendo el motor. Escribe un bloque marcado en .htaccess.', 'we-cache' ),
				'risk'       => self::RISK_LOW,
				'bool_style' => Field::BOOL_SERVER,
			)
		);
		$add(
			array(
				'id'    => 'server.browser_cache.images_fonts_max_age',
				'group' => self::GROUP_SERVER,
				'path'  => array( 'browser_cache', 'images_fonts_max_age' ),
				'tab'   => self::TAB_ADVANCED,
				'type'  => Field::TYPE_INT,
				'label' => __( 'Cuánto guardar imágenes y fuentes (segundos)', 'we-cache' ),
				'help'  => __( 'Entre 4 meses y 1 año. Los archivos con la misma URL no cambian: si cambiás un logo, cambiá también su nombre.', 'we-cache' ),
				'risk'  => self::RISK_LOW,
				'min'   => 10368000,
				'max'   => 31536000,
			)
		);
		$add(
			array(
				'id'    => 'server.browser_cache.assets_max_age',
				'group' => self::GROUP_SERVER,
				'path'  => array( 'browser_cache', 'assets_max_age' ),
				'tab'   => self::TAB_ADVANCED,
				'type'  => Field::TYPE_INT,
				'label' => __( 'Cuánto guardar CSS y JS (segundos)', 'we-cache' ),
				'help'  => __( 'Entre 4 meses y 1 año. Si el tema o un plugin cambian el nombre del archivo, no hace falta tocar esto.', 'we-cache' ),
				'risk'  => self::RISK_LOW,
				'min'   => 10368000,
				'max'   => 31536000,
			)
		);
		$add(
			array(
				'id'         => 'server.browser_cache.compression',
				'group'      => self::GROUP_SERVER,
				'path'       => array( 'browser_cache', 'compression' ),
				'tab'        => self::TAB_ADVANCED,
				'type'       => Field::TYPE_BOOL,
				'label'      => __( 'Comprimir respuestas', 'we-cache' ),
				'help'       => __( 'Activa la compresión del servidor para CSS, JS, JSON y SVG. Si tu hosting ya la maneja en el proxy, podés dejarlo apagado.', 'we-cache' ),
				'risk'       => self::RISK_LOW,
				'bool_style' => Field::BOOL_SERVER,
			)
		);
		$add(
			array(
				'id'         => 'server.static_html.enabled',
				'group'      => self::GROUP_SERVER,
				'path'       => array( 'static_html', 'enabled' ),
				'tab'        => self::TAB_ADVANCED,
				'type'       => Field::TYPE_BOOL,
				'label'      => __( 'Servir el HTML sin PHP', 'we-cache' ),
				'help'       => __( 'El servidor entrega la página ya generada, sin arrancar WordPress. Baja el tiempo de respuesta, pero si hay cache móvil activa no se puede usar: en ese caso la sirve el motor.', 'we-cache' ),
				'risk'       => self::RISK_HIGH,
				'bool_style' => Field::BOOL_SERVER,
			)
		);
		$add(
			array(
				'id'         => 'server.static_html.precompress',
				'group'      => self::GROUP_SERVER,
				'path'       => array( 'static_html', 'precompress' ),
				'tab'        => self::TAB_ADVANCED,
				'type'       => Field::TYPE_BOOL,
				'label'      => __( 'Guardar una copia comprimida (.gz)', 'we-cache' ),
				'help'       => __( 'Se guarda un .gz al lado de cada página y se sirve a quien lo acepte. Necesita mod_mime; si tu hosting no lo permite, desactivalo.', 'we-cache' ),
				'risk'       => self::RISK_LOW,
				'bool_style' => Field::BOOL_SERVER,
			)
		);
		$add(
			array(
				'id'         => 'server.static_html.mobile_variant',
				'group'      => self::GROUP_SERVER,
				'path'       => array( 'static_html', 'mobile_variant' ),
				'tab'        => self::TAB_ADVANCED,
				'type'       => Field::TYPE_BOOL,
				'label'      => __( 'Variante móvil de las copias estáticas', 'we-cache' ),
				'help'       => __( 'La mantiene la integración a partir de la cache móvil: con variante móvil activa, las copias estáticas no se generan porque el servidor no puede elegir la correcta.', 'we-cache' ),
				'risk'       => self::RISK_HIGH,
				'bool_style' => Field::BOOL_SERVER,
				'hidden'     => true,
			)
		);

		return $fields;
	}

	/**
	 * Read a value by path, or `null` when any level is missing.
	 *
	 * @param array<string, mixed> $data Values.
	 * @param list<string>         $path Path of keys.
	 * @return mixed
	 */
	public static function get_path( array $data, array $path ) {
		$current = $data;

		foreach ( $path as $key ) {
			if ( ! is_array( $current ) || ! array_key_exists( $key, $current ) ) {
				return null;
			}

			$current = $current[ $key ];
		}

		return $current;
	}

	/**
	 * Write a value by path, creating the intermediate arrays.
	 *
	 * @param array<string, mixed> $data  Values.
	 * @param list<string>         $path  Path of keys.
	 * @param mixed                $value Value to write.
	 * @return array<string, mixed>
	 */
	public static function set_path( array $data, array $path, $value ): array {
		$leaf = (string) $path[ count( $path ) - 1 ];
		$node = &$data;

		foreach ( array_slice( $path, 0, -1 ) as $key ) {
			if ( ! isset( $node[ $key ] ) || ! is_array( $node[ $key ] ) ) {
				$node[ $key ] = array();
			}

			$node = &$node[ $key ];
		}

		$node[ $leaf ] = $value;

		return $data;
	}
}
