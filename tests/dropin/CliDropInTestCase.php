<?php
/**
 * Base class for the drop-in cases that need a request without response headers.
 *
 * PHP's CLI SAPI stores no response headers, which is the only way to reproduce
 * a response that arrives with no `Content-Type` at all. That is exactly the
 * state G1.6 refuses to store, so this transport keeps one narrow job.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

use PHPUnit\Framework\TestCase;

abstract class CliDropInTestCase extends TestCase {

	protected DropInHarness $harness;

	protected function setUp(): void {
		parent::setUp();

		$this->harness = new DropInHarness();
	}

	protected function tearDown(): void {
		$root = $this->harness->temp_dir();

		$this->harness->cleanup();

		self::assertDirectoryDoesNotExist( $root, 'the harness must remove its temporary tree' );

		parent::tearDown();
	}
}
