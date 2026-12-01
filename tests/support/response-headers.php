<?php
/**
 * The header container WordPress really returns, for the in-process suite.
 *
 * `wp_remote_retrieve_headers()` hands back an object whose values live in a
 * protected property: `(array) $headers` gives `array( 'data' => ... )` and every
 * lookup silently returns nothing. The suite had no version of it, so a plugin
 * that cast the response headers to array passed its tests and failed on the live
 * site (see `WeCache\Response` and `tests/unit/Cache/ResponseHeadersTest.php`).
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

if ( ! class_exists( 'WpOrg\Requests\Utility\CaseInsensitiveDictionary' ) ) {
	/**
	 * The header container WordPress really returns, aliased to its real name.
	 *
	 * `wp_remote_retrieve_headers()` hands back this object, whose values live in
	 * a protected property: `(array) $headers` gives `array( 'data' => … )` and
	 * every lookup silently returns nothing. The in-process suite had no version of
	 * it, so code that cast the response headers to array passed its tests and
	 * failed on the live site (see WeCache\Response).
	 */
	class WeCacheTestsCaseInsensitiveDictionary implements \ArrayAccess, \IteratorAggregate {

		/** @var array<string, mixed> */
		protected array $data = array();

		/** @param array<string, mixed> $data */
		public function __construct( array $data = array() ) {
			foreach ( $data as $name => $value ) {
				$this->data[ strtolower( (string) $name ) ] = $value;
			}
		}

		/** @return array<string, mixed> */
		public function getAll(): array {
			return $this->data;
		}

		/** @param mixed $offset */
		public function offsetExists( $offset ): bool {
			return isset( $this->data[ strtolower( (string) $offset ) ] );
		}

		/**
		 * @param mixed $offset
		 * @return mixed
		 */
		#[\ReturnTypeWillChange]
		public function offsetGet( $offset ) {
			return $this->data[ strtolower( (string) $offset ) ] ?? null;
		}

		/**
		 * @param mixed $offset
		 * @param mixed $value
		 */
		public function offsetSet( $offset, $value ): void {
			$this->data[ strtolower( (string) $offset ) ] = $value;
		}

		/** @param mixed $offset */
		public function offsetUnset( $offset ): void {
			unset( $this->data[ strtolower( (string) $offset ) ] );
		}

		/** @return \Iterator<string, mixed> */
		public function getIterator(): \Iterator {
			return new \ArrayIterator( $this->data );
		}
	}

	class_alias( WeCacheTestsCaseInsensitiveDictionary::class, 'WpOrg\Requests\Utility\CaseInsensitiveDictionary' );
}
