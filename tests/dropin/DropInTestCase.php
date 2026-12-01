<?php
/**
 * Base class for the drop-in cases.
 *
 * The cases are served by PHP's built-in web server (`DropInHttpHarness`), not
 * by a bare CLI subprocess: from G1.6 on, half of what the engine does is about
 * response headers — requiring an explicit `Content-Type`, replaying the stored
 * ones and keeping the cache state out of production responses — and PHP's CLI
 * SAPI has no response headers at all.
 *
 * Each test gets its own temporary site root and its own server; both are gone
 * on tearDown.
 *
 * `tests/dropin/StoreCharacterisationTest.php` is the one exception: it asserts
 * what a response with no `Content-Type` at all does, which only the CLI
 * transport can produce.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\DropIn;

abstract class DropInTestCase extends HttpDropInTestCase {
}
