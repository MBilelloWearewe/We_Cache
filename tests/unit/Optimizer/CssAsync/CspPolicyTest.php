<?php
/**
 * What a Content-Security-Policy allows the optimizer to add (G7.2).
 *
 * The non-blocking stylesheet swap is an inline `onload` handler and the
 * `critical` mode inlines a `<style>` block: both are inline code, which a
 * policy with a `script-src`/`style-src` that lacks `'unsafe-inline'` blocks.
 * Reading the policy before rewriting is what keeps the optimizer from turning a
 * styled page into an unstyled one on a site that hardens itself.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Optimizer\CssAsync;

use WeCache\Optimizer\CssAsync\CspPolicy;
use PHPUnit\Framework\TestCase;

final class CspPolicyTest extends TestCase {

	/**
	 * @dataProvider script_policies
	 */
	public function test_it_tells_whether_inline_scripts_may_run( string $policy, bool $expected ): void {
		self::assertSame( $expected, CspPolicy::allows_inline_script( $policy ) );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function script_policies(): array {
		return array(
			'no policy at all'               => array( '', true ),
			'upgrade only (real site today)' => array( 'upgrade-insecure-requests', true ),
			'unsafe-inline allowed'          => array( "script-src 'self' 'unsafe-inline'", true ),
			'unsafe-inline case'             => array( "SCRIPT-SRC 'UNSAFE-INLINE'", true ),
			'default-src unsafe-inline'      => array( "default-src 'unsafe-inline'", true ),
			'strict script-src'              => array( "script-src 'self' https://cdn.example.org", false ),
			'strict default-src'             => array( "default-src 'self'", false ),
			'nonce ignores unsafe-inline'    => array( "script-src 'self' 'unsafe-inline' 'nonce-abc123'", false ),
			'hash ignores unsafe-inline'     => array( "script-src 'unsafe-inline' 'sha256-abc'", false ),
			'other directives only'          => array( 'img-src *; connect-src https://api.example.org', true ),
			'script-src wins'                => array( "default-src 'unsafe-inline'; script-src 'self'", false ),
			'whitespace and dropped name'    => array( "  script-src   'self'  ;  ", false ),
		);
	}

	/**
	 * @dataProvider style_policies
	 */
	public function test_it_tells_whether_inline_styles_may_be_added( string $policy, bool $expected ): void {
		self::assertSame( $expected, CspPolicy::allows_inline_style( $policy ) );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function style_policies(): array {
		return array(
			'empty'              => array( '', true ),
			'inline allowed'     => array( "style-src 'self' 'unsafe-inline'", true ),
			'strict'             => array( "style-src 'self'", false ),
			'strict default-src' => array( "default-src 'self'", false ),
			'nonce only'         => array( "style-src 'nonce-abc'", false ),
		);
	}
}
