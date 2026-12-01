<?php
/**
 * Everything the CSS/JS optimizers read, in one typed object.
 *
 * This is the single place the admin screen (G6), the runtime config written for
 * the drop-in and the future WP-CLI command have to agree on: `from_array()` and
 * `to_array()` are the contract. The README of this directory documents each key
 * with its default, its sanitizer and its Spanish label.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache\Optimizer\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class OptimizerSettings {

	private MinifySettings $minify;

	private CssAsyncSettings $css_async;

	private JsDeferSettings $js_defer;

	private JsDelaySettings $js_delay;

	/**
	 * @param MinifySettings|null $minify    G7.1 settings.
	 * @param CssAsyncSettings|null $css_async G7.2 settings.
	 * @param JsDeferSettings|null $js_defer  G7.3 settings.
	 * @param JsDelaySettings|null $js_delay  G7.4 settings.
	 */
	public function __construct(
		?MinifySettings $minify = null,
		?CssAsyncSettings $css_async = null,
		?JsDeferSettings $js_defer = null,
		?JsDelaySettings $js_delay = null
	) {
		$this->minify    = $minify ?? new MinifySettings();
		$this->css_async = $css_async ?? new CssAsyncSettings();
		$this->js_defer  = $js_defer ?? new JsDeferSettings();
		$this->js_delay  = $js_delay ?? new JsDelaySettings();
	}

	/**
	 * @param array<string, mixed> $data Raw settings, one key per optimizer.
	 */
	public static function from_array( array $data ): self {
		return new self(
			MinifySettings::from_array( self::section( $data, 'minify' ) ),
			CssAsyncSettings::from_array( self::section( $data, 'css_async' ) ),
			JsDeferSettings::from_array( self::section( $data, 'js_defer' ) ),
			JsDelaySettings::from_array( self::section( $data, 'js_delay' ) )
		);
	}

	/**
	 * @return array{minify: array<string, mixed>, css_async: array<string, mixed>, js_defer: array<string, mixed>, js_delay: array<string, mixed>}
	 */
	public function to_array(): array {
		return array(
			'minify'    => $this->minify->to_array(),
			'css_async' => $this->css_async->to_array(),
			'js_defer'  => $this->js_defer->to_array(),
			'js_delay'  => $this->js_delay->to_array(),
		);
	}

	/**
	 * Whether any optimizer would change a page. The pipeline skips the whole
	 * run when this is false, which is the shipped state.
	 */
	public function is_active(): bool {
		return $this->minify->enabled()
			|| $this->css_async->enabled()
			|| $this->js_defer->enabled()
			|| $this->js_delay->enabled();
	}

	/**
	 * G7.1 settings.
	 */
	public function minify(): MinifySettings {
		return $this->minify;
	}

	/**
	 * G7.2 settings.
	 */
	public function css_async(): CssAsyncSettings {
		return $this->css_async;
	}

	/**
	 * G7.3 settings.
	 */
	public function js_defer(): JsDeferSettings {
		return $this->js_defer;
	}

	/**
	 * G7.4 settings.
	 */
	public function js_delay(): JsDelaySettings {
		return $this->js_delay;
	}

	/**
	 * @param array<string, mixed> $data Raw settings.
	 *
	 * @return array<string, mixed>
	 */
	private static function section( array $data, string $key ): array {
		if ( ! isset( $data[ $key ] ) || ! is_array( $data[ $key ] ) ) {
			return array();
		}

		/**
		 * The section is a plain array of scalars by contract; `from_array()` of
		 * each settings object sanitizes it field by field.
		 *
		 * @var array<string, mixed> $section
		 */
		$section = $data[ $key ];

		return $section;
	}
}
