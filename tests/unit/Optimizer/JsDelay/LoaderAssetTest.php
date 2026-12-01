<?php
/**
 * The delay loader itself (G7.4): a tiny, dependency-free script.
 *
 * It cannot be executed by PHPUnit, so what is pinned here is its contract with
 * the PHP side and the size budget: the plan asks for less than 2 KB minified,
 * because the loader runs before anything else on every page.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Optimizer\JsDelay;

use WeCache\Optimizer\JsDelay\Delay;
use WeCache\Tests\Unit\Optimizer\OptimizerTestCase;

final class LoaderAssetTest extends OptimizerTestCase {

	private function source(): string {
		return WE_CACHE_PLUGIN_DIR . 'assets/js/delay.js';
	}

	private function minified(): string {
		return WE_CACHE_PLUGIN_DIR . 'assets/js/delay.min.js';
	}

	public function test_the_loader_exists_in_both_forms(): void {
		self::assertFileExists( $this->source() );
		self::assertFileExists( $this->minified() );
	}

	public function test_the_minified_loader_is_under_two_kilobytes(): void {
		$bytes = (int) filesize( $this->minified() );

		self::assertLessThan( 2048, $bytes, 'the minified loader must stay under 2 KB, is ' . $bytes . ' bytes' );
		self::assertLessThanOrEqual( (int) filesize( $this->source() ), $bytes );
	}

	/**
	 * @dataProvider loader_contract
	 */
	public function test_the_loader_honours_its_contract_with_php( string $needle ): void {
		foreach ( array( $this->source(), $this->minified() ) as $file ) {
			self::assertStringContainsString( $needle, (string) file_get_contents( $file ), basename( $file ) . ' must mention ' . $needle );
		}
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function loader_contract(): array {
		return array(
			'the type it replaces'  => array( Delay::DELAY_TYPE ),
			'the source attribute'  => array( 'data-src' ),
			'the timeout attribute' => array( 'data-timeout' ),
			'keyboard'              => array( 'keydown' ),
			'pointer down'          => array( 'mousedown' ),
			'touch'                 => array( 'touchstart' ),
			'scroll'                => array( 'scroll' ),
			'wheel'                 => array( 'wheel' ),
		);
	}

	public function test_the_loader_never_uses_eval_or_document_write(): void {
		$source = (string) file_get_contents( $this->source() );

		self::assertStringNotContainsString( 'eval(', $source );
		self::assertStringNotContainsString( 'document.write', $source );
		self::assertStringNotContainsString( 'new Function', $source );
	}

	public function test_the_loader_only_runs_once(): void {
		$source = (string) file_get_contents( $this->source() );

		self::assertStringContainsString( 'weCacheDelay', $source );
	}
}
