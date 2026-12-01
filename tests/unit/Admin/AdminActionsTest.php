<?php
/**
 * Every action reports the real result, and a purge only happens when it is
 * justified (G6.2, acceptance: `composer test -- --filter AdminActions`).
 *
 * The three regressions this file exists for:
 *
 * - an unknown operation used to do nothing and say nothing;
 * - a failed settings write used to purge anyway;
 * - a failed purge used to print "Operación completada." (S-SEC7).
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Admin;

use Brain\Monkey\Functions;
use WeCache\Admin\Actions;
use WeCache\Admin\Notices;
use WeCache\Admin\Schema;
use WeCache\Admin\Settings;

final class AdminActionsTest extends AdminTestCase {

	private FakeStorage $storage;

	private Notices $notices;

	private int $purge_calls = 0;

	/**
	 * What the injected purge callback answers.
	 *
	 * @var int|\WP_Error
	 */
	private $purge_result = 0;

	protected function setUp(): void {
		parent::setUp();

		$this->storage      = new FakeStorage();
		$this->notices      = new Notices();
		$this->purge_calls  = 0;
		$this->purge_result = 0;
	}

	/**
	 * @param array<string, array{label?: string, callback: callable, destructive?: bool}> $operations Extra operations.
	 */
	private function actions( array $operations = array(), string $capability = 'manage_options' ): Actions {
		return new Actions(
			new Settings( $this->storage ),
			$this->notices,
			function () {
				++$this->purge_calls;

				return $this->purge_result;
			},
			$capability,
			$operations
		);
	}

	/**
	 * @param array<string, mixed> $extra Extra request fields.
	 * @return array<string, mixed>
	 */
	private function request( string $operation, array $extra = array() ): array {
		return array_merge(
			array(
				Actions::FIELD_OPERATION => $operation,
				Actions::FIELD_NONCE     => 'nonce',
				Actions::FIELD_CONFIRM   => $operation,
			),
			$extra
		);
	}

	public function test_an_unknown_operation_is_an_error_notice_and_no_purge(): void {
		$result = $this->actions()->handle( $this->request( 'delete_everything' ) );

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_unknown_operation', $result->get_error_code() );
		self::assertSame( 0, $this->purge_calls );
		self::assertSame( 0, $this->storage->save_calls );
		self::assertSame( array( 'error: Operación desconocida: delete_everything.' ), $this->notice_messages() );
	}

	public function test_a_failed_settings_write_is_an_error_and_zero_purges(): void {
		$this->storage->fail_group = Schema::GROUP_CACHE;

		$result = $this->actions()->handle(
			$this->request(
				Actions::OP_SAVE,
				array(
					Actions::FIELD_TAB        => Schema::TAB_CACHE,
					'wc_cache_mobile_variant' => '',
				)
			)
		);

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_disk_full', $result->get_error_code() );
		self::assertSame( 0, $this->purge_calls, 'nothing was stored, so nothing may be purged' );
		self::assertCount( 1, $this->notice_messages() );
		self::assertStringStartsWith( 'error: ', $this->notice_messages()[0] );
	}

	public function test_a_failed_purge_says_it_could_not_instead_of_completed(): void {
		$this->purge_result = new \WP_Error( 'sg_proxy', 'El proxy del hosting no responde.' );

		$result = $this->actions()->handle( $this->request( Actions::OP_PURGE ) );

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_purge_failed', $result->get_error_code() );
		self::assertSame( 1, $this->purge_calls );

		$messages = implode( ' ', $this->notice_messages() );

		self::assertStringContainsString( 'No se pudo invalidar la cache', $messages );
		self::assertStringContainsString( 'El proxy del hosting no responde.', $messages );
		self::assertStringNotContainsString( 'Operación completada', $messages );
	}

	public function test_a_purge_that_removed_pages_says_how_many(): void {
		$this->purge_result = 3;

		self::assertTrue( $this->actions()->handle( $this->request( Actions::OP_PURGE ) ) );
		self::assertSame( array( 'success: Cache invalidada: 3 páginas borradas.' ), $this->notice_messages() );
	}

	public function test_a_purge_of_an_empty_cache_is_honest(): void {
		$this->purge_result = 0;

		self::assertTrue( $this->actions()->handle( $this->request( Actions::OP_PURGE ) ) );
		self::assertSame( array( 'success: La cache ya estaba vacía: no había páginas para borrar.' ), $this->notice_messages() );
	}

	public function test_saving_an_html_affecting_change_purges_once(): void {
		$result = $this->actions()->handle(
			$this->request(
				Actions::OP_SAVE,
				array(
					Actions::FIELD_TAB        => Schema::TAB_CACHE,
					'wc_cache_mobile_variant' => '',
				)
			)
		);

		self::assertTrue( $result );
		self::assertSame( 1, $this->purge_calls );

		$messages = implode( ' ', $this->notice_messages() );

		self::assertStringContainsString( 'Ajustes guardados.', $messages );
		self::assertStringContainsString( 'Se invalidó la cache porque el cambio afecta al HTML.', $messages );
	}

	public function test_saving_a_change_that_does_not_touch_html_does_not_purge(): void {
		$result = $this->actions()->handle(
			$this->request(
				Actions::OP_SAVE,
				array(
					Actions::FIELD_TAB        => Schema::TAB_CACHE,
					'wc_cache_ttl'            => '7200',
					'wc_cache_mobile_variant' => '1',
				)
			)
		);

		self::assertTrue( $result );
		self::assertSame( 0, $this->purge_calls );
		self::assertSame( array( 'success: Ajustes guardados.' ), $this->notice_messages() );
	}

	public function test_a_failed_purge_after_a_successful_save_is_reported_as_partial(): void {
		$this->purge_result = new \WP_Error( 'disk', 'No se pudo borrar el árbol.' );

		$result = $this->actions()->handle(
			$this->request(
				Actions::OP_SAVE,
				array(
					Actions::FIELD_TAB       => Schema::TAB_ADVANCED,
					'wc_cache_trusted_proxy' => '1',
				)
			)
		);

		self::assertTrue( is_wp_error( $result ) );

		$messages = implode( ' ', $this->notice_messages() );

		self::assertStringContainsString( 'Los ajustes se guardaron, pero no se pudo invalidar la cache', $messages );
		self::assertStringContainsString( 'No se pudo borrar el árbol.', $messages );
	}

	public function test_every_action_requires_the_injected_capability(): void {
		$seen = array();

		Functions\when( 'current_user_can' )->alias(
			static function ( $capability ) use ( &$seen ): bool {
				$seen[] = (string) $capability;

				return false;
			}
		);

		$result = $this->actions( array(), 'manage_network_options' )->handle( $this->request( Actions::OP_PURGE ) );

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_forbidden', $result->get_error_code() );
		self::assertSame( array( 'manage_network_options' ), $seen, 'a network has to be governed by the network capability' );
		self::assertSame( 0, $this->purge_calls );
		self::assertSame( array( 'error: Sin permisos.' ), $this->notice_messages() );
	}

	public function test_a_bad_nonce_stops_before_doing_anything(): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( 0 );

		$result = $this->actions()->handle( $this->request( Actions::OP_RESET ) );

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_bad_nonce', $result->get_error_code() );
		self::assertSame( 0, $this->purge_calls );
		self::assertSame( 0, $this->storage->save_calls );
	}

	public function test_a_destructive_action_without_confirmation_is_refused(): void {
		$request = $this->request( Actions::OP_PURGE );
		unset( $request[ Actions::FIELD_CONFIRM ] );

		$result = $this->actions()->handle( $request );

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_confirm_required', $result->get_error_code() );
		self::assertSame( 0, $this->purge_calls );
	}

	public function test_reset_writes_the_defaults_and_purges_only_when_html_changed(): void {
		$this->storage = new FakeStorage(
			array(
				Schema::GROUP_MEDIA => array_merge(
					Schema::defaults_for( Schema::GROUP_MEDIA ),
					array( 'lazyload_backgrounds' => true )
				),
			)
		);

		self::assertTrue( $this->actions()->handle( $this->request( Actions::OP_RESET ) ) );
		self::assertFalse( $this->storage->value( Schema::GROUP_MEDIA, array( 'lazyload_backgrounds' ) ) );
		self::assertSame( 1, $this->purge_calls );

		$this->notices->clear();
		$this->purge_calls = 0;

		self::assertTrue( $this->actions()->handle( $this->request( Actions::OP_RESET ) ) );
		self::assertSame( 0, $this->purge_calls, 'resetting an already default install changes nothing' );
	}

	public function test_a_registered_operation_runs_and_reports_its_label(): void {
		$ran = 0;

		$actions = $this->actions(
			array(
				Actions::OP_INSTALL_DROPIN => array(
					'label'    => 'Instalar drop-in',
					'callback' => static function () use ( &$ran ): bool {
						++$ran;

						return true;
					},
				),
			)
		);

		self::assertTrue( $actions->handle( $this->request( Actions::OP_INSTALL_DROPIN ) ) );
		self::assertSame( 1, $ran );
		self::assertSame( array( 'success: Listo: Instalar drop-in.' ), $this->notice_messages() );
	}

	public function test_a_registered_operation_that_fails_reports_its_error(): void {
		$actions = $this->actions(
			array(
				Actions::OP_ENABLE => array(
					'label'    => 'Activar el motor',
					'callback' => static fn(): \WP_Error => new \WP_Error( 'we_cache_enable_failed', 'No se pudo escribir el estado del motor en config.php.' ),
				),
			)
		);

		$result = $actions->handle( $this->request( Actions::OP_ENABLE ) );

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_enable_failed', $result->get_error_code() );
		self::assertSame( array( 'error: No se pudo escribir el estado del motor en config.php.' ), $this->notice_messages() );
	}

	public function test_a_registered_operation_flagged_destructive_needs_confirmation(): void {
		$ran     = 0;
		$actions = $this->actions(
			array(
				'flush_proxy' => array(
					'label'       => 'Purgar el proxy',
					'callback'    => static function () use ( &$ran ): bool {
						++$ran;

						return true;
					},
					'destructive' => true,
				),
			)
		);

		$request = $this->request( 'flush_proxy' );
		unset( $request[ Actions::FIELD_CONFIRM ] );

		self::assertTrue( is_wp_error( $actions->handle( $request ) ) );
		self::assertSame( 0, $ran );
	}

	public function test_notices_belong_to_the_current_user_and_are_shown_once(): void {
		$notices = new Notices();

		$notices->push( Notices::WARNING, 'El motor está encendido pero no cuenta decisiones.' );

		self::assertSame( 'we_cache_notice_7', $notices->key() );
		self::assertCount( 1, $notices->peek() );
		self::assertCount( 1, $notices->take() );
		self::assertSame( array(), $notices->take(), 'a notice is shown once' );
	}

	public function test_notices_reject_unknown_types_and_cap_the_message(): void {
		$notices = new Notices();

		$notices->push( 'hacked', str_repeat( 'a', 2000 ) );

		$stored = $notices->peek();

		self::assertSame( Notices::INFO, $stored[0]['type'] );
		self::assertLessThanOrEqual( Notices::MAX_MESSAGE_BYTES, strlen( $stored[0]['message'] ) );
	}

	public function test_the_settings_nonce_is_issued_per_tab(): void {
		self::assertSame( 'we_cache_op_save_settings_cache', Actions::nonce_action( Actions::OP_SAVE, Schema::TAB_CACHE ) );
		self::assertSame( 'we_cache_op_save_settings_medios', Actions::nonce_action( Actions::OP_SAVE, Schema::TAB_MEDIA ) );
		self::assertSame( 'we_cache_op_purge_all', Actions::nonce_action( Actions::OP_PURGE ) );
	}
}
