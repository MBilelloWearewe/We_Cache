<?php
/**
 * Saving each tab persists, and only an HTML-affecting change asks for a purge
 * (G6.1, acceptance: `composer test -- --filter SettingsTabs`).
 *
 * @package WeCache\Tests
 */

declare(strict_types=1);

namespace WeCache\Tests\Unit\Admin;

use WeCache\Admin\Schema;

final class SettingsTabsTest extends AdminTestCase {

	public function test_saving_the_cache_tab_persists_its_controls(): void {
		$storage  = new FakeStorage();
		$settings = $this->settings( $storage );

		$result = $settings->save_tab(
			Schema::TAB_CACHE,
			array(
				'wc_cache_ttl'                  => '7200',
				'wc_cache_mobile_variant'       => '1',
				'wc_cache_ignored_query_params' => "utm_*\nfbclid",
				'wc_cache_bypass_cookies'       => "wordpress_logged_in_\nmi_cookie",
				'wc_cache_vary_cookies'         => 'mi_idioma',
			)
		);

		self::assertTrue( $result );
		self::assertSame( 7200, $storage->value( Schema::GROUP_CACHE, array( 'ttl' ) ) );
		self::assertTrue( $storage->value( Schema::GROUP_CACHE, array( 'mobile_variant' ) ) );
		self::assertSame( array( 'utm_*', 'fbclid' ), $storage->value( Schema::GROUP_CACHE, array( 'ignored_query_params' ) ) );
		self::assertSame( array( 'mi_idioma' ), $storage->value( Schema::GROUP_CACHE, array( 'vary_cookies' ) ) );
		self::assertContains( 'mi_cookie', (array) $storage->value( Schema::GROUP_CACHE, array( 'bypass_cookies' ) ) );
	}

	public function test_saving_the_files_tab_persists_and_affects_html(): void {
		$storage  = new FakeStorage();
		$settings = $this->settings( $storage );

		$form                                  = $this->full_form( Schema::TAB_FILES );
		$form['wc_optimizer_minify_enabled']   = '1';
		$form['wc_optimizer_css_async_mode']   = 'critical';
		$form['wc_optimizer_js_delay_timeout'] = '25';

		$result = $settings->save_tab( Schema::TAB_FILES, $form );

		self::assertTrue( $result );
		self::assertTrue( $settings->last_save_affected_html(), 'every optimizer writes markup: the cache has to be purged' );
		self::assertTrue( $storage->value( Schema::GROUP_OPTIMIZER, array( 'minify', 'enabled' ) ) );
		self::assertSame( 'critical', $storage->value( Schema::GROUP_OPTIMIZER, array( 'css_async', 'mode' ) ) );
		self::assertSame( 25, $storage->value( Schema::GROUP_OPTIMIZER, array( 'js_delay', 'timeout' ) ) );
	}

	public function test_saving_the_media_tab_persists_and_affects_html(): void {
		$storage  = new FakeStorage();
		$settings = $this->settings( $storage );

		$form                                  = $this->full_form( Schema::TAB_MEDIA );
		$form['wc_media_lazyload_backgrounds'] = '1';
		$form['wc_media_mobile_max_width']     = '767';

		$result = $settings->save_tab( Schema::TAB_MEDIA, $form );

		self::assertTrue( $result );
		self::assertTrue( $settings->last_save_affected_html() );
		self::assertTrue( $storage->value( Schema::GROUP_MEDIA, array( 'lazyload_backgrounds' ) ) );
		self::assertSame( 767, $storage->value( Schema::GROUP_MEDIA, array( 'mobile_max_width' ) ) );
	}

	public function test_saving_the_fonts_tab_persists_and_affects_html(): void {
		$storage  = new FakeStorage();
		$settings = $this->settings( $storage );

		$form                                = $this->full_form( Schema::TAB_FONTS );
		$form['wc_media_fonts_google_local'] = '1';
		$form['wc_media_preconnect_hosts']   = "fonts.gstatic.com\ncdn.example.test";
		$form['wc_media_fonts_preload']      = 'https://example.test/font.woff2';

		$result = $settings->save_tab( Schema::TAB_FONTS, $form );

		self::assertTrue( $result );
		self::assertTrue( $settings->last_save_affected_html() );
		self::assertTrue( $storage->value( Schema::GROUP_MEDIA, array( 'fonts_google_local' ) ) );
		self::assertSame( array( 'fonts.gstatic.com', 'cdn.example.test' ), $storage->value( Schema::GROUP_MEDIA, array( 'preconnect_hosts' ) ) );
	}

	public function test_saving_the_preload_tab_persists_without_affecting_html(): void {
		$storage  = new FakeStorage();
		$settings = $this->settings( $storage );

		$form                       = $this->full_form( Schema::TAB_PRELOAD );
		$form['wc_preload_sitemap'] = 'https://example.test/sitemap.xml';
		$form['wc_preload_enabled'] = '';

		$result = $settings->save_tab( Schema::TAB_PRELOAD, $form );

		self::assertTrue( $result );
		self::assertFalse( $settings->last_save_affected_html(), 'warming the cache does not change a page' );
		self::assertSame( 'https://example.test/sitemap.xml', $storage->value( Schema::GROUP_PRELOAD, array( 'sitemap' ) ) );
		self::assertFalse( $storage->value( Schema::GROUP_PRELOAD, array( 'enabled' ) ), 'a missing checkbox is unchecked' );
	}

	public function test_saving_the_advanced_tab_persists_both_groups(): void {
		$storage  = new FakeStorage();
		$settings = $this->settings( $storage );

		$form                                    = $this->full_form( Schema::TAB_ADVANCED );
		$form['wc_cache_cache_control']          = 'max-age=0, must-revalidate';
		$form['wc_cache_s_maxage']               = '600';
		$form['wc_cache_max_bytes']              = '104857600';
		$form['wc_cache_trusted_proxy']          = '';
		$form['wc_server_browser_cache_enabled'] = '1';
		$form['wc_server_static_html_enabled']   = '';

		$result = $settings->save_tab( Schema::TAB_ADVANCED, $form );

		self::assertTrue( $result );
		self::assertSame( 600, $storage->value( Schema::GROUP_CACHE, array( 's_maxage' ) ) );
		self::assertSame( 104857600, $storage->value( Schema::GROUP_CACHE, array( 'max_bytes' ) ) );
		self::assertTrue( $storage->value( Schema::GROUP_SERVER, array( 'browser_cache', 'enabled' ) ) );
		self::assertFalse( $storage->value( Schema::GROUP_SERVER, array( 'static_html', 'enabled' ) ) );
		self::assertFalse(
			$settings->last_save_affected_html(),
			'a header, a disk limit and a server rule do not change the stored HTML'
		);
	}

	public function test_a_tab_without_controls_is_a_successful_no_op(): void {
		$storage  = new FakeStorage();
		$settings = $this->settings( $storage );

		foreach ( array( Schema::TAB_PANEL, Schema::TAB_DIAGNOSTICS, Schema::TAB_TOOLS ) as $tab ) {
			self::assertTrue( $settings->save_tab( $tab, array() ) );
			self::assertFalse( $settings->last_save_affected_html() );
		}

		self::assertSame( 0, $storage->save_calls );
	}

	public function test_a_ttl_change_does_not_ask_for_a_purge(): void {
		$settings = $this->settings( new FakeStorage() );

		// The form of the tab carries every checkbox: an unchecked one is off.
		self::assertTrue(
			$settings->save_tab(
				Schema::TAB_CACHE,
				array(
					'wc_cache_ttl'            => '3600',
					'wc_cache_mobile_variant' => '1',
				)
			)
		);
		self::assertFalse( $settings->last_save_affected_html() );

		self::assertTrue( $settings->save_tab( Schema::TAB_CACHE, array( 'wc_cache_mobile_variant' => '' ) ) );
		self::assertTrue( $settings->last_save_affected_html(), 'the mobile variant selects another document' );
	}

	public function test_controls_of_other_tabs_of_the_same_group_are_preserved(): void {
		$storage  = new FakeStorage();
		$settings = $this->settings( $storage );

		self::assertTrue(
			$settings->save_tab(
				Schema::TAB_FONTS,
				array(
					'wc_media_fonts_google_local' => '1',
					'wc_media_fonts_preload'      => 'https://example.test/a.woff2',
				)
			)
		);

		// Medios and Fuentes share the media group: saving one cannot reset the other.
		self::assertTrue( $settings->save_tab( Schema::TAB_MEDIA, array( 'wc_media_mobile_max_width' => '600' ) ) );

		self::assertTrue( $storage->value( Schema::GROUP_MEDIA, array( 'fonts_google_local' ) ) );
		self::assertSame( array( 'https://example.test/a.woff2' ), $storage->value( Schema::GROUP_MEDIA, array( 'fonts_preload' ) ) );
		self::assertSame( 600, $storage->value( Schema::GROUP_MEDIA, array( 'mobile_max_width' ) ) );
	}

	public function test_a_failed_write_is_an_error_and_never_claims_html_changed(): void {
		$storage             = new FakeStorage();
		$storage->fail_group = Schema::GROUP_CACHE;
		$settings            = $this->settings( $storage );

		$result = $settings->save_tab( Schema::TAB_CACHE, array( 'wc_cache_mobile_variant' => '' ) );

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_disk_full', $result->get_error_code() );
		self::assertFalse( $settings->last_save_affected_html(), 'a write that did not happen cannot justify a purge' );
	}

	public function test_an_unknown_tab_is_an_error(): void {
		$result = $this->settings()->save_tab( 'no-existe', array() );

		self::assertTrue( is_wp_error( $result ) );
		self::assertSame( 'we_cache_unknown_tab', $result->get_error_code() );
	}

	public function test_reading_stored_values_sanitizes_them(): void {
		$storage = new FakeStorage(
			array(
				Schema::GROUP_CACHE => array(
					'ttl'            => 'nonsense',
					'bypass_cookies' => array( 'mi_cookie' ),
				),
			)
		);

		$values = $this->settings( $storage )->values( Schema::GROUP_CACHE );

		self::assertSame( Schema::DEFAULT_TTL, $values['ttl'] );
		self::assertContains( 'wordpress_logged_in_', $values['bypass_cookies'] );
	}

	public function test_hidden_fields_are_not_writable_from_a_form(): void {
		$storage  = new FakeStorage();
		$settings = $this->settings( $storage );

		$settings->save_tab(
			Schema::TAB_ADVANCED,
			array(
				'wc_server_static_html_mobile_variant' => '1',
				'wc_cache_ttl'                         => '7200',
			)
		);

		self::assertFalse(
			$storage->value( Schema::GROUP_SERVER, array( 'static_html', 'mobile_variant' ) ),
			'the integration keeps this one in sync; the form cannot set it'
		);
	}
}
