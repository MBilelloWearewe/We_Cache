<?php
/**
 * One setting: where it lives, what it means and how it is sanitised.
 *
 * The settings screen never invents a key, a default, a label or a sanitizer:
 * every control is described by a `Field` built by `Schema`. That is what makes
 * the schema the single source of truth for the panel, for the export/import
 * file and for whatever persists the values (G6.1).
 *
 * The sanitizers mirror the module that owns the value:
 *
 * - `optimizer` fields follow `WeCache\Optimizer\Settings\Fields`;
 * - `media` fields follow `WeCache\Media\Settings`;
 * - `server` fields follow `WeCache\Server\Settings` / `StaticSettings`;
 * - `cache` and `preload` fields follow `WeCache\RuntimeConfig`.
 *
 * `tests/unit/Admin/SchemaTest.php` drives the same hostile inputs through both
 * sides, so a divergence is a red test instead of a value drift nobody sees.
 *
 * @package WeCache\Admin
 */

declare(strict_types=1);

namespace WeCache\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Field {

	public const TYPE_BOOL = 'bool';

	public const TYPE_INT = 'int';

	public const TYPE_TEXT = 'text';

	public const TYPE_TEXTAREA = 'textarea';

	public const TYPE_CHOICE = 'choice';

	public const TYPE_URL = 'url';

	/** Array-only list, sanitised like `WeCache\Optimizer\Settings\Fields::strings()`. */
	public const TYPE_STRINGS = 'strings';

	/** Lower-cased token list, sanitised like `WeCache\Paths::sanitize_tokens()`. */
	public const TYPE_TOKENS = 'tokens';

	/** List of free strings from an array or a comma/space separated string. */
	public const TYPE_LIST = 'list';

	/** List of http(s) or root-relative URLs. */
	public const TYPE_URLS = 'urls';

	/** List of normalised host names. */
	public const TYPE_HOSTS = 'hosts';

	/** List of CSS class names. */
	public const TYPE_CLASSES = 'classes';

	/** A `Cache-Control` header line. */
	public const TYPE_CACHE_CONTROL = 'cache_control';

	public const BOOL_FILTER = 'filter';

	public const BOOL_MEDIA = 'media';

	public const BOOL_SERVER = 'server';

	/** Maximum length of a short text value, in bytes. */
	public const MAX_TEXT_BYTES = 500;

	/** Maximum length of a textarea value, in bytes (critical CSS fits). */
	public const MAX_TEXTAREA_BYTES = 32768;

	/** Maximum number of items kept in a list. */
	public const MAX_LIST_ITEMS = 200;

	/** Maximum length of one list item, in bytes. */
	public const MAX_ITEM_BYTES = 300;

	/** A `Cache-Control` value is one header line, not a document. */
	public const MAX_CACHE_CONTROL = 200;

	/**
	 * Field definition.
	 *
	 * @var array{
	 *     id: string,
	 *     group: string,
	 *     path: list<string>,
	 *     tab: string,
	 *     type: string,
	 *     label: string,
	 *     help: string,
	 *     risk: string,
	 *     affects_html: bool,
	 *     default: mixed,
	 *     min: int|null,
	 *     max: int|null,
	 *     zero_allowed: bool,
	 *     choices: array<string, string>,
	 *     style: string,
	 *     pattern: string|null,
	 *     fallback_when_empty: bool,
	 *     bool_style: string,
	 *     hidden: bool
	 * }
	 */
	private array $args;

	/**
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
	 *     default?: mixed,
	 *     min?: int|null,
	 *     max?: int|null,
	 *     zero_allowed?: bool,
	 *     choices?: array<string, string>,
	 *     style?: string,
	 *     pattern?: string|null,
	 *     fallback_when_empty?: bool,
	 *     bool_style?: string,
	 *     hidden?: bool
	 * } $args Definition, as built by the schema.
	 */
	public function __construct( array $args ) {
		$this->args = array(
			'id'                  => $args['id'],
			'group'               => $args['group'],
			'path'                => array_values( $args['path'] ),
			'tab'                 => $args['tab'],
			'type'                => $args['type'],
			'label'               => $args['label'],
			'help'                => $args['help'],
			'risk'                => $args['risk'],
			'affects_html'        => $args['affects_html'] ?? false,
			'default'             => $args['default'] ?? null,
			'min'                 => $args['min'] ?? null,
			'max'                 => $args['max'] ?? null,
			'zero_allowed'        => $args['zero_allowed'] ?? false,
			'choices'             => $args['choices'] ?? array(),
			'style'               => $args['style'] ?? self::TYPE_LIST,
			'pattern'             => $args['pattern'] ?? null,
			'fallback_when_empty' => $args['fallback_when_empty'] ?? false,
			'bool_style'          => $args['bool_style'] ?? self::BOOL_FILTER,
			'hidden'              => $args['hidden'] ?? false,
		);
	}

	/**
	 * Full id: group plus the path inside it (`cache.ttl`).
	 */
	public function id(): string {
		return $this->args['id'];
	}

	/**
	 * Storage bucket the value lives in.
	 */
	public function group(): string {
		return $this->args['group'];
	}

	/**
	 * Path of the key inside its group.
	 *
	 * @return list<string>
	 */
	public function path(): array {
		return $this->args['path'];
	}

	/**
	 * Tab that paints the control.
	 */
	public function tab(): string {
		return $this->args['tab'];
	}

	/**
	 * Control type, one of the `TYPE_*` constants.
	 */
	public function type(): string {
		return $this->args['type'];
	}

	/**
	 * Spanish label of the control.
	 */
	public function label(): string {
		return $this->args['label'];
	}

	/**
	 * Spanish help text, painted under the control.
	 */
	public function help(): string {
		return $this->args['help'];
	}

	/**
	 * Risk indicator: `bajo`, `medio` or `alto`.
	 */
	public function risk(): string {
		return $this->args['risk'];
	}

	/**
	 * Whether changing this value changes the HTML that is stored and served,
	 * which is the only reason the caller has to purge (G6.1, G6.2).
	 */
	public function affects_html(): bool {
		return $this->args['affects_html'];
	}

	/**
	 * @return mixed
	 */
	public function default_value() {
		return $this->args['default'];
	}

	/**
	 * Lower bound of an integer field, when it has one.
	 */
	public function min(): ?int {
		return $this->args['min'];
	}

	/**
	 * Upper bound of an integer field, when it has one.
	 */
	public function max(): ?int {
		return $this->args['max'];
	}

	/**
	 * Select/radio options: value => label.
	 *
	 * @return array<string, string>
	 */
	public function choices(): array {
		return $this->args['choices'];
	}

	/**
	 * Whether the field is part of the schema but not painted as a control
	 * (values the integration keeps in sync from another group).
	 */
	public function hidden(): bool {
		return $this->args['hidden'];
	}

	/**
	 * Whether this field holds a list, and therefore is painted as a textarea.
	 */
	public function is_list(): bool {
		return in_array(
			$this->args['type'],
			array(
				self::TYPE_STRINGS,
				self::TYPE_TOKENS,
				self::TYPE_LIST,
				self::TYPE_URLS,
				self::TYPE_HOSTS,
				self::TYPE_CLASSES,
			),
			true
		);
	}

	/**
	 * Name of the form control. One prefix for every field, so the saved
	 * request is easy to tell apart from any other plugin's form.
	 */
	public function input_name(): string {
		return 'wc_' . str_replace( array( '.', '-' ), '_', $this->args['id'] );
	}

	/**
	 * Sanitise one submitted or imported value.
	 *
	 * @param mixed $value Raw value.
	 * @return mixed
	 */
	public function sanitize( $value ) {
		switch ( $this->args['type'] ) {
			case self::TYPE_BOOL:
				return $this->sanitize_bool( $value );
			case self::TYPE_INT:
				return $this->sanitize_int( $value );
			case self::TYPE_CHOICE:
				return $this->sanitize_choice( $value );
			case self::TYPE_TEXT:
				return $this->sanitize_text( $value, self::MAX_TEXT_BYTES );
			case self::TYPE_TEXTAREA:
				return $this->sanitize_text( $value, self::MAX_TEXTAREA_BYTES );
			case self::TYPE_CACHE_CONTROL:
				return $this->sanitize_cache_control( $value );
			case self::TYPE_URL:
				return $this->sanitize_url( $value );
			case self::TYPE_STRINGS:
				return $this->sanitize_strings( $value );
			case self::TYPE_TOKENS:
				return $this->sanitize_tokens( $value );
			case self::TYPE_URLS:
				return $this->sanitize_urls( $value );
			case self::TYPE_HOSTS:
				return $this->sanitize_hosts( $value );
			case self::TYPE_CLASSES:
				return $this->sanitize_classes( $value );
			case self::TYPE_LIST:
				return $this->sanitize_free_list( $value );
		}

		return $this->default_value();
	}

	/**
	 * @param mixed $value Raw value.
	 */
	private function sanitize_bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return 0 !== (int) $value;
		}

		if ( ! is_string( $value ) ) {
			return (bool) $this->default_value();
		}

		$normalized = strtolower( trim( $value ) );

		if ( self::BOOL_FILTER === $this->args['bool_style'] ) {
			$parsed = filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );

			return null === $parsed ? (bool) $this->default_value() : $parsed;
		}

		$truthy = array( '1', 'true', 'on', 'yes' );

		if ( self::BOOL_SERVER === $this->args['bool_style'] ) {
			$truthy[] = 'si';
			$truthy[] = 'sí';
		}

		if ( in_array( $normalized, $truthy, true ) ) {
			return true;
		}

		if ( in_array( $normalized, array( '', '0', 'false', 'off', 'no' ), true ) ) {
			return false;
		}

		// `Media\Settings::to_bool()` answers false for anything it cannot parse,
		// even when the default is true; the other two answer the default.
		return self::BOOL_MEDIA === $this->args['bool_style'] ? false : (bool) $this->default_value();
	}

	/**
	 * @param mixed $value Raw value.
	 */
	private function sanitize_int( $value ): int {
		$default = (int) $this->default_value();
		$minimum = null === $this->args['min'] ? PHP_INT_MIN : $this->args['min'];
		$maximum = null === $this->args['max'] ? PHP_INT_MAX : $this->args['max'];

		// A checkbox or an array is not a number: the module sanitizers fall back
		// to the default instead of casting (Fields::int(), Media::to_int()).
		if ( is_bool( $value ) || ! is_scalar( $value ) ) {
			return max( $minimum, min( $maximum, $default ) );
		}

		$number = trim( (string) $value );

		if ( '' === $number || ! is_numeric( $number ) ) {
			return max( $minimum, min( $maximum, $default ) );
		}

		$parsed = (int) $number;

		// `0` is a real value for the page lifetime and for `s-maxage`.
		if ( 0 === $parsed && ! $this->args['zero_allowed'] ) {
			return max( $minimum, min( $maximum, $default ) );
		}

		if ( 0 === $parsed ) {
			return 0;
		}

		return max( $minimum, min( $maximum, $parsed ) );
	}

	/**
	 * @param mixed $value Raw value.
	 */
	private function sanitize_choice( $value ): string {
		$default = (string) $this->default_value();
		$text    = $this->sanitize_text( $value, self::MAX_TEXT_BYTES );

		return array_key_exists( $text, $this->args['choices'] ) ? $text : $default;
	}

	/**
	 * @param mixed $value Raw value.
	 */
	private function sanitize_text( $value, int $max_bytes ): string {
		if ( ! is_scalar( $value ) || is_bool( $value ) ) {
			return (string) $this->default_value();
		}

		$text = trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string) $value ) );

		if ( '' === $text ) {
			return '';
		}

		return substr( $text, 0, $max_bytes );
	}

	/**
	 * A single `Cache-Control` line, mirroring `RuntimeConfig::sanitize_cache_control()`.
	 *
	 * @param mixed $value Raw value.
	 */
	private function sanitize_cache_control( $value ): string {
		$default = (string) $this->default_value();

		if ( ! is_scalar( $value ) || is_bool( $value ) ) {
			return $default;
		}

		$text = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $value );
		$text = trim( (string) preg_replace( '/\s*,\s*/', ', ', $text ) );
		$text = (string) preg_replace( '/\s+/', ' ', $text );

		if ( '' === $text ) {
			return $default;
		}

		return substr( $text, 0, self::MAX_CACHE_CONTROL );
	}

	/**
	 * One URL: http(s) or root relative. Anything else is the default.
	 *
	 * @param mixed $value Raw value.
	 */
	private function sanitize_url( $value ): string {
		$default = (string) $this->default_value();

		if ( ! is_string( $value ) ) {
			return $default;
		}

		$url = trim( $value );

		if ( '' === $url ) {
			return '';
		}

		$clean = $this->sanitize_urls( array( $url ) );

		return $clean[0] ?? $default;
	}

	/**
	 * Array-only list, exactly like `Fields::strings()`: a string is not a list.
	 *
	 * @param mixed $value Raw value.
	 * @return list<string>
	 */
	private function sanitize_strings( $value ): array {
		if ( ! is_array( $value ) ) {
			return array_values( (array) $this->default_value() );
		}

		$clean = array();

		foreach ( $value as $item ) {
			if ( ! is_scalar( $item ) || is_bool( $item ) ) {
				continue;
			}

			$item = trim( (string) $item );

			if ( '' === $item || in_array( $item, $clean, true ) ) {
				continue;
			}

			$clean[] = substr( $item, 0, self::MAX_ITEM_BYTES );

			if ( count( $clean ) >= self::MAX_LIST_ITEMS ) {
				break;
			}
		}

		return $clean;
	}

	/**
	 * Lower-cased tokens, like `Paths::sanitize_tokens()`.
	 *
	 * @param mixed $value Raw value.
	 * @return list<string>
	 */
	private function sanitize_tokens( $value ): array {
		$default = array_values( (array) $this->default_value() );
		$items   = $this->to_list( $value );

		if ( array() === $items ) {
			return array() === $this->args['default'] ? array() : $default;
		}

		$clean = array();

		foreach ( $items as $item ) {
			$token = strtolower( trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $item ) ) );

			if ( '' === $token || in_array( $token, $clean, true ) ) {
				continue;
			}

			$clean[] = substr( $token, 0, self::MAX_ITEM_BYTES );

			if ( count( $clean ) >= self::MAX_LIST_ITEMS ) {
				break;
			}
		}

		return $clean;
	}

	/**
	 * @param mixed $value Raw value.
	 * @return list<string>
	 */
	private function sanitize_urls( $value ): array {
		$clean = array();

		foreach ( $this->to_list( $value ) as $url ) {
			if ( str_starts_with( $url, '/' ) ) {
				$clean[] = substr( $url, 0, self::MAX_ITEM_BYTES );
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure module: wp_parse_url() only exists with WordPress loaded and the tests sanitise without it.
			$parts = parse_url( $url );

			if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
				continue;
			}

			$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';

			if ( 'http' !== $scheme && 'https' !== $scheme ) {
				continue;
			}

			$clean[] = substr( $url, 0, self::MAX_ITEM_BYTES );
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * @param mixed $value Raw value.
	 * @return list<string>
	 */
	private function sanitize_hosts( $value ): array {
		$clean = array();

		foreach ( $this->to_list( $value ) as $candidate ) {
			$host  = strtolower( $candidate );
			$host  = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', $host );
			$host  = ltrim( $host, '/' );
			$slash = strcspn( $host, '/?# ' );
			$host  = substr( $host, 0, $slash );

			if ( 1 !== preg_match( '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+(?::[0-9]{1,5})?$/', $host ) ) {
				continue;
			}

			$clean[] = $host;
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * @param mixed $value Raw value.
	 * @return list<string>
	 */
	private function sanitize_classes( $value ): array {
		$clean = array();

		foreach ( $this->to_list( $value ) as $candidate ) {
			if ( 1 === preg_match( '/^[A-Za-z0-9_-]+$/', $candidate ) ) {
				$clean[] = $candidate;
			}
		}

		$clean = array_values( array_unique( $clean ) );

		if ( array() === $clean && $this->args['fallback_when_empty'] ) {
			return array_values( (array) $this->default_value() );
		}

		return $clean;
	}

	/**
	 * Free strings: order kept, duplicates dropped, each item optionally
	 * validated by the field pattern.
	 *
	 * @param mixed $value Raw value.
	 * @return list<string>
	 */
	private function sanitize_free_list( $value ): array {
		$clean = array();

		foreach ( $this->to_list( $value ) as $item ) {
			$item = substr( $item, 0, self::MAX_ITEM_BYTES );

			if ( null !== $this->args['pattern'] && 1 !== preg_match( $this->args['pattern'], $item ) ) {
				continue;
			}

			if ( in_array( $item, $clean, true ) ) {
				continue;
			}

			$clean[] = $item;

			if ( count( $clean ) >= self::MAX_LIST_ITEMS ) {
				break;
			}
		}

		return $clean;
	}

	/**
	 * Flatten an array or a comma/space/newline separated string into tokens.
	 *
	 * @param mixed $value Raw value.
	 * @return list<string>
	 */
	private function to_list( $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\s,]+/', $value );
			$value = false === $value ? array() : $value;
		}

		if ( ! is_array( $value ) ) {
			return array();
		}

		$items = array();

		foreach ( $value as $item ) {
			if ( ! is_string( $item ) && ! is_int( $item ) && ! is_float( $item ) ) {
				continue;
			}

			$item = trim( (string) $item );

			if ( '' !== $item ) {
				$items[] = $item;
			}
		}

		return $items;
	}
}
