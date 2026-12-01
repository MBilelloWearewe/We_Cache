<?php
/**
 * Base class for the drop-in cases that need a real SAPI.
 *
 * Response headers only exist under a web SAPI, so the Content-Type and
 * cache-state cases use the built-in web server instead of a plain subprocess.
 * Each test gets its own temporary site root and its own server; both are gone
 * on tearDown.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

use PHPUnit\Framework\TestCase;

abstract class HttpDropInTestCase extends TestCase {

	protected DropInHttpHarness $harness;

	protected function setUp(): void {
		parent::setUp();

		$this->harness = new DropInHttpHarness();
	}

	protected function tearDown(): void {
		$root = $this->harness->temp_dir();

		$this->harness->cleanup();

		self::assertDirectoryDoesNotExist( $root, 'the harness must remove its temporary tree' );

		parent::tearDown();
	}
}
