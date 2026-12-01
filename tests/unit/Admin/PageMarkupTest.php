<?php
/**
 * Escaping, nonces and capability, form by form (G6.2, G6.3, S5).
 *
 * Every test here is a security test: a value that comes from the database or
 * from a probe cannot become markup, a form without its nonce cannot exist, a
 * destructive form always carries the confirmation field, and a user without the
 * injected capability gets no forms at all.
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Admin;

use Brain\Monkey\Functions;
use WeCache\Admin\Actions;
use WeCache\Admin\Notices;
use WeCache\Admin\Page;
use WeCache\Admin\Schema;
use WeCache\Admin\Settings;

final class PageMarkupTest extends AdminTestCase {

	private const PAGE_URL = 'https://example.test/wp-admin/tools.php?page=we-cache';

	private const FORM_URL = 'https://example.test/wp-admin/admin-post.php';

	private function page( ?Settings $settings = null, string $capability = 'manage_options' ): Page {
		return new Page(
			$settings ?? $this->settings(),
			$this->notices(),
			$capability,
			self::PAGE_URL,
			self::FORM_URL,
			'we_cache_admin'
		);
	}

	/**
	 * @param array<string, mixed> $context Runtime data.
	 */
	private function render( string $tab, array $context = array() ): string {
		return $this->page()->render( $tab, $context );
	}

	/**
	 * Forms of a rendered screen, keyed by the operation they submit.
	 *
	 * @return array<string, string>
	 */
	private function forms( string $html ): array {
		preg_match_all( '/<form\b.*?<\/form>/s', $html, $matches );

		$forms = array();

		foreach ( $matches[0] as $form ) {
			if ( 1 === preg_match( '/name="' . preg_quote( Actions::FIELD_OPERATION, '/' ) . '" value="([^"]+)"/', $form, $operation ) ) {
				$forms[ $operation[1] ] = $form;
			}
		}

		return $forms;
	}

	public function test_the_nine_tabs_render_with_their_navigation(): void {
		$labels = array();

		foreach ( Schema::tabs() as $tab => $definition ) {
			$html = $this->render( $tab );

			self::assertStringContainsString( '<div class="wrap we-cache-admin">', $html );
			self::assertStringContainsString( 'nav-tab-wrapper', $html );
			self::assertStringContainsString( '&amp;tab=' . $tab, $html, 'the navigation links to ' . $tab );

			foreach ( Schema::tabs() as $other => $other_definition ) {
				$labels[ $other ] = $other_definition['label'];

				self::assertStringContainsString( '>' . $other_definition['label'] . '</a>', $html, 'the navigation shows ' . $other );
			}

			self::assertStringContainsString( $definition['description'], $html );
		}

		self::assertCount( 9, $labels );
	}

	public function test_each_settings_tab_form_has_exactly_one_nonce_and_its_own_action(): void {
		foreach ( array( Schema::TAB_CACHE, Schema::TAB_FILES, Schema::TAB_MEDIA, Schema::TAB_FONTS, Schema::TAB_PRELOAD, Schema::TAB_ADVANCED ) as $tab ) {
			$html = $this->render( $tab );

			self::assertSame( 1, substr_count( $html, '<form' ), $tab . ' has one form' );
			self::assertSame( 1, substr_count( $html, 'name="' . Actions::FIELD_NONCE . '"' ), $tab . ' has one nonce' );
			self::assertStringContainsString(
				'nonce-' . Actions::nonce_action( Actions::OP_SAVE, $tab ),
				$html,
				$tab . ' has to carry its own nonce action'
			);
			self::assertStringContainsString( 'name="action" value="we_cache_admin"', $html );
			self::assertStringContainsString( 'name="' . Actions::FIELD_TAB . '" value="' . $tab . '"', $html );
		}
	}

	public function test_destructive_forms_carry_a_dedicated_nonce_a_confirmation_field_and_a_js_confirmation(): void {
		$context = array(
			'operations' => array(
				Actions::OP_PURGE,
				Actions::OP_RESET,
				Actions::OP_IMPORT,
				Actions::OP_REMOVE_DROPIN,
			),
			'panel'      => array(
				'dropin' => array(
					'exists' => true,
					'ours'   => true,
				),
			),
		);

		$forms = $this->forms( $this->render( Schema::TAB_PANEL, $context ) );

		self::assertArrayHasKey( Actions::OP_PURGE, $forms );
		self::assertArrayHasKey( Actions::OP_REMOVE_DROPIN, $forms );

		$tools = $this->forms( $this->render( Schema::TAB_TOOLS, $context ) );

		self::assertArrayHasKey( Actions::OP_IMPORT, $tools );
		self::assertArrayHasKey( Actions::OP_RESET, $tools );

		$all = array_merge( $forms, $tools );

		foreach ( array( Actions::OP_PURGE, Actions::OP_REMOVE_DROPIN, Actions::OP_IMPORT, Actions::OP_RESET ) as $operation ) {
			$form = $all[ $operation ];

			self::assertStringContainsString( 'nonce-' . Actions::nonce_action( $operation ), $form, $operation . ' needs its own nonce' );
			self::assertStringContainsString( 'name="' . Actions::FIELD_CONFIRM . '" value="' . $operation . '"', $form, $operation . ' needs the confirmation field' );
			self::assertStringContainsString( 'return confirm(', $form, $operation . ' asks the browser before submitting' );
		}
	}

	public function test_an_operation_the_integration_flags_as_destructive_gets_the_confirmation_field(): void {
		$html = $this->render(
			Schema::TAB_PANEL,
			array(
				'operations'  => array( Actions::OP_PURGE, Actions::OP_INSTALL_DROPIN ),
				'destructive' => array( Actions::OP_INSTALL_DROPIN ),
				'panel'       => array(
					'dropin' => array(
						'exists' => false,
						'ours'   => false,
					),
				),
			)
		);

		$forms = $this->forms( $html );

		self::assertArrayHasKey( Actions::OP_INSTALL_DROPIN, $forms );
		self::assertStringContainsString( 'name="' . Actions::FIELD_CONFIRM . '" value="' . Actions::OP_INSTALL_DROPIN . '"', $forms[ Actions::OP_INSTALL_DROPIN ] );
		self::assertStringContainsString( 'nonce-' . Actions::nonce_action( Actions::OP_INSTALL_DROPIN ), $forms[ Actions::OP_INSTALL_DROPIN ] );
	}

	public function test_the_panel_shows_only_the_operations_the_integration_registered(): void {
		$default = $this->render( Schema::TAB_PANEL );

		self::assertStringContainsString( 'value="' . Actions::OP_PURGE . '"', $default );
		self::assertStringNotContainsString( 'value="' . Actions::OP_INSTALL_DROPIN . '"', $default );
		self::assertStringNotContainsString( 'value="' . Actions::OP_ENABLE . '"', $default );

		$registered = $this->render(
			Schema::TAB_PANEL,
			array( 'operations' => array( Actions::OP_PURGE, Actions::OP_INSTALL_DROPIN, Actions::OP_ENABLE ) )
		);

		self::assertStringContainsString( 'value="' . Actions::OP_INSTALL_DROPIN . '"', $registered );
		self::assertStringContainsString( 'value="' . Actions::OP_ENABLE . '"', $registered );
	}

	public function test_the_enable_button_is_disabled_while_the_diagnostics_are_red(): void {
		$html = $this->render(
			Schema::TAB_PANEL,
			array(
				'operations' => array( Actions::OP_ENABLE, Actions::OP_PURGE ),
				'panel'      => array(
					'blocking' => 2,
					'state'    => array( 'label' => 'solo-log: no se cachea ninguna página' ),
					'engine'   => array(
						'enabled'    => false,
						'pages'      => 0,
						'bytes'      => 0,
						'generation' => 3,
					),
				),
			)
		);

		self::assertStringContainsString( 'Activar el motor (bloqueado: 2 requisito sin cumplir)', $html );
		self::assertStringContainsString( 'disabled="disabled"', $html );
		self::assertStringNotContainsString( 'value="' . Actions::OP_ENABLE . '"', $html );
	}

	public function test_without_the_capability_there_are_no_forms_and_no_controls(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$html  = $this->render( Schema::TAB_ADVANCED, array( 'operations' => array( Actions::OP_PURGE ) ) );
		$tools = $this->render( Schema::TAB_TOOLS );

		foreach ( array( $html, $tools ) as $rendered ) {
			self::assertStringNotContainsString( '<form', $rendered );
			self::assertStringNotContainsString( '<input', $rendered );
			self::assertStringContainsString( 'Sin permisos', $rendered );
		}
	}

	public function test_the_injected_capability_is_the_one_that_is_checked(): void {
		$seen = array();

		Functions\when( 'current_user_can' )->alias(
			static function ( $capability ) use ( &$seen ): bool {
				$seen[] = (string) $capability;

				return true;
			}
		);

		$this->page( null, 'manage_network_options' )->render( Schema::TAB_ADVANCED );

		self::assertNotSame( array(), $seen );
		self::assertSame( array( 'manage_network_options' ), array_values( array_unique( $seen ) ) );
	}

	public function test_hostile_runtime_values_are_escaped(): void {
		$html = $this->render(
			Schema::TAB_PANEL,
			array(
				'panel'       => array(
					'state'  => array(
						'label'   => '<script>alert("label")</script>',
						'message' => '<img src=x onerror="alert(1)">',
					),
					'dropin' => array(
						'exists' => true,
						'ours'   => false,
						'owner'  => '<b>otro</b>',
					),
					'engine' => array(
						'pages'      => 1,
						'bytes'      => 2048,
						'generation' => 1,
						'enabled'    => false,
					),
				),
				'diagnostics' => array(
					array(
						'label'  => '<script>alert("row")</script>',
						'value'  => '"><svg onload=alert(1)>',
						'status' => 'fail',
						'hint'   => '</td><script>alert(2)</script>',
					),
				),
			)
		);

		self::assertStringNotContainsString( '<script', $html );
		self::assertStringNotContainsString( '<img', $html );
		self::assertStringNotContainsString( '<svg', $html );
		self::assertStringNotContainsString( '<b>', $html );
		self::assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_stored_values_are_escaped_where_they_land(): void {
		$storage = new FakeStorage(
			array(
				Schema::GROUP_OPTIMIZER => array_merge(
					Schema::defaults_for( Schema::GROUP_OPTIMIZER ),
					array(
						'css_async' => array_merge(
							Schema::defaults_for( Schema::GROUP_OPTIMIZER )['css_async'],
							array( 'critical_css' => 'a</textarea><script>alert(1)</script>' )
						),
					)
				),
			)
		);

		$html = $this->page( new Settings( $storage ) )->render( Schema::TAB_FILES );

		self::assertStringNotContainsString( '<script', $html );
		self::assertStringContainsString( '&lt;/textarea&gt;', $html );
	}

	public function test_the_diagnostics_tab_escapes_every_row_and_labels_the_status(): void {
		$html = $this->render(
			Schema::TAB_DIAGNOSTICS,
			array(
				'diagnostics' => array(
					array(
						'label'  => 'Drop-in',
						'value'  => 'instalado',
						'status' => 'ok',
						'hint'   => 'Todo bien.',
					),
					array(
						'label'  => 'Proxy',
						'value'  => 'desconocido',
						'status' => 'unknown',
						'hint'   => 'Repetir luego.',
					),
				),
				'stats'       => array(
					'readable' => true,
					'hit'      => 10,
					'miss'     => 5,
					'rate'     => 66.7,
					'since'    => '30/11/2026 10:00',
					'bypass'   => array( 'session-cookie' => 3 ),
				),
				'log'         => array( '2026-11-30 hit /', '<script>alert(1)</script>' ),
			)
		);

		self::assertStringContainsString( 'No verificable', $html );
		self::assertStringContainsString( '66.7 %', $html );
		self::assertStringContainsString( 'session-cookie', $html );
		self::assertStringNotContainsString( '<script', $html );
	}

	public function test_hidden_controls_are_never_painted(): void {
		self::assertStringNotContainsString( 'wc_optimizer_css_async_csp', $this->render( Schema::TAB_FILES ) );
		self::assertStringNotContainsString( 'wc_media_delayed_hosts', $this->render( Schema::TAB_FONTS ) );
		self::assertStringNotContainsString( 'wc_server_static_html_mobile_variant', $this->render( Schema::TAB_ADVANCED ) );
	}

	public function test_every_form_control_uses_the_we_cache_prefix(): void {
		$allowed = array(
			'action',
			Actions::FIELD_OPERATION,
			Actions::FIELD_TAB,
			Actions::FIELD_NONCE,
			Actions::FIELD_CONFIRM,
			Actions::FIELD_JSON,
		);

		foreach ( array( Schema::TAB_CACHE, Schema::TAB_FILES, Schema::TAB_MEDIA, Schema::TAB_FONTS, Schema::TAB_PRELOAD, Schema::TAB_ADVANCED, Schema::TAB_TOOLS ) as $tab ) {
			preg_match_all( '/name="([^"]+)"/', $this->render( $tab ), $matches );

			foreach ( $matches[1] as $name ) {
				if ( str_starts_with( $name, 'wc_' ) ) {
					continue;
				}

				self::assertContains( $name, $allowed, $tab . ' painted an unexpected control: ' . $name );
			}
		}
	}

	public function test_tab_urls_and_the_export_link_are_escaped(): void {
		$html = $this->render(
			Schema::TAB_TOOLS,
			array( 'export_url' => 'https://example.test/wp-admin/admin-post.php?action=we_cache_admin&we_cache_operation=export_settings&_wpnonce=123' )
		);

		self::assertStringContainsString( '&amp;we_cache_operation=export_settings', $html );
		self::assertStringContainsString( '&amp;tab=cache', $this->render( Schema::TAB_PANEL ) );
	}

	public function test_notices_are_escaped_and_shown_once(): void {
		$this->notices()->push( Notices::ERROR, '<script>alert(1)</script> no se pudo guardar' );

		$first  = $this->render( Schema::TAB_PANEL );
		$second = $this->render( Schema::TAB_PANEL );

		self::assertStringContainsString( '&lt;script&gt;', $first );
		self::assertStringNotContainsString( '<script', $first );
		self::assertStringNotContainsString( 'no se pudo guardar', $second );
	}

	public function test_a_network_notice_is_rendered_escaped(): void {
		$html = $this->render(
			Schema::TAB_PANEL,
			array( 'network_notice' => 'Multisitio no soportado: <script>alert(1)</script>' )
		);

		self::assertStringContainsString( 'Multisitio no soportado', $html );
		self::assertStringNotContainsString( '<script', $html );
	}

	public function test_bytes_are_rendered_as_a_short_size(): void {
		self::assertSame( '512 B', Page::human_size( 512 ) );
		self::assertSame( '2.0 KB', Page::human_size( 2048 ) );
		self::assertSame( '1.0 MB', Page::human_size( 1048576 ) );
	}

	public function test_a_requested_tab_that_does_not_exist_falls_back_to_the_panel(): void {
		self::assertSame( Schema::TAB_PANEL, Page::requested_tab( array() ) );
		self::assertSame( Schema::TAB_MEDIA, Page::requested_tab( array( 'tab' => 'medios' ) ) );
		self::assertSame( Schema::TAB_PANEL, Page::requested_tab( array( 'tab' => '../../etc/passwd' ) ) );
		self::assertSame( Schema::TAB_PANEL, Page::requested_tab( array( 'tab' => array( 'x' ) ) ) );
	}

	/**
	 * G5.1/G5.2: on a host that does not read `.htaccess` (nginx, ALB, CloudFront)
	 * the Diagnóstico tab is the delivery path for the rules, so the snippet has to
	 * be there, escaped, and only when there is one.
	 */
	public function test_the_diagnostics_tab_shows_the_server_snippets_escaped(): void {
		$html = $this->render(
			Schema::TAB_DIAGNOSTICS,
			array(
				'snippets' => array(
					array(
						'label' => 'Cache del navegador para estáticos (nginx)',
						'note'  => 'Va dentro del bloque server {}.',
						'code'  => "location ~* \.(jpg|css)$ {\n\tadd_header Cache-Control \"public, max-age=10368000\";\n}",
					),
				),
			)
		);

		self::assertStringContainsString( 'Reglas para nginx y CDN', $html );
		self::assertStringContainsString( 'we-cache-snippet', $html );
		self::assertStringContainsString( 'max-age=10368000', $html );
		self::assertStringNotContainsString( '<script', $html );
	}

	/**
	 * PRESERVE: without snippets the section is absent, not empty.
	 */
	public function test_without_snippets_the_section_is_absent(): void {
		$html = $this->render( Schema::TAB_DIAGNOSTICS, array() );

		self::assertStringNotContainsString( 'Reglas para nginx y CDN', $html );
	}
}
