<?php
/**
 * Plugin lifecycle: activation, deactivation and the per-request wiring.
 *
 * Deactivation is the one that matters for security (G1.4, C3). 0.3.0 had only
 * an activation hook, so switching the plugin off left
 * `wp-content/advanced-cache.php` serving cached HTML with no plugin behind it:
 * the operator believed the cache was off and it was not. Deactivation now
 * stops the engine, removes our drop-in, removes the `WP_CACHE` line only when
 * this plugin added it, and unschedules the collector.
 *
 * @package WeCache
 */

declare(strict_types=1);

namespace WeCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {

	/**
	 * Hook the plugin into WordPress.
	 */
	public static function boot(): void {
		add_action( 'plugins_loaded', array( self::class, 'on_plugins_loaded' ) );
	}

	/**
	 * Everything that has to happen on every request.
	 */
	public static function on_plugins_loaded(): void {
		// G6.3: the panel and the notices are translated; without this the domain is
		// never loaded and every string stays in Spanish for every locale.
		load_plugin_textdomain( 'we-cache', false, dirname( plugin_basename( WE_CACHE_FILE ) ) . '/languages' );

		// G7/G8: the engine stores the page at `shutdown`, when WordPress is loaded.
		// Registering the pipeline here is what makes the store path optimize exactly
		// once, with the cache variant as the device (Integration/README.md §3).
		Html::register();

		// G5.2: the static copy of a stored page, written by the same contract shape:
		// one callable the drop-in may call without loading a plugin class.
		Server::register_static_writer();

		// The schema check is a single read of config.php: cheap, and it is what
		// makes an upgrade of the deployed 0.3.0 self-healing.
		Upgrade::maybe_run();

		// G2.1: WordPress loads the installed drop-in forever, so the plugin has to
		// replace it when it is behind. Cheap (one 4 KB read) and only on requests
		// that are already admin or cron.
		self::maybe_upgrade_dropin();

		add_action( 'upgrader_process_complete', array( self::class, 'on_upgrader_complete' ), 10, 2 );

		Gc::schedule();
		add_action(
			Gc::HOOK,
			static function (): void {
				Gc::run();
			}
		);

		// G4.3: the warmup queue moves one batch at a time from cron; the CLI is
		// the on-demand path (`wp we-cache preload --run`).
		if ( class_exists( Preloader::class ) ) {
			Preloader::schedule();
			add_action(
				Preloader::HOOK,
				static function (): void {
					Preloader::run_batch();
				}
			);
		}

		// The host list only changes from the admin, so a front-end request does
		// not pay for it.
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			Engine::sync_hosts();
		}

		Purge::boot();
		Admin::boot();
	}

	/**
	 * Reinstall the drop-in when the installed one is behind the template (G2.1).
	 *
	 * Only on admin and cron requests: a front-end request must never pay for a
	 * write, and an operator who never opens the panel is still covered by cron.
	 */
	public static function maybe_upgrade_dropin(): void {
		$is_cron  = function_exists( 'wp_doing_cron' ) && wp_doing_cron();
		$is_admin = function_exists( 'is_admin' ) && is_admin();

		if ( ! $is_cron && ! $is_admin ) {
			return;
		}

		Dropin::maybe_upgrade();
	}

	/**
	 * A plugin or theme upgrade may have touched our drop-in, or this plugin may
	 * have been upgraded: re-check it right away (G2.1).
	 *
	 * @param mixed $upgrader Unused.
	 * @param mixed $options  Upgrade context.
	 */
	public static function on_upgrader_complete( $upgrader = null, $options = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The hook signature is fixed by WordPress.
		Dropin::maybe_upgrade();
	}

	/**
	 * Activation: clean up legacy artifacts, define WP_CACHE when allowed, and
	 * install the drop-in that makes both of them mean something (T10/S13).
	 */
	public static function activate(): void {
		// T1.1: earlier versions left wp-config backups in the docroot.
		Config::cleanup_backups();

		// T1.2: and a public log holding full URIs, reset keys included.
		Log::purge_legacy();

		// G1.8: 0.3.0 state is plain files; migrate it to config.php.
		Upgrade::maybe_run();

		// T1.3: every cache directory carries its guards before it is used.
		Guard::ensure_root();

		// G5.1/G5.2: the marked blocks match the saved settings from the first
		// request on (idempotent: an unchanged file is not touched).
		Server::sync();

		// T11/S14: only the repairable case. A line that is already true is the
		// operator's (or another plugin's) and is left exactly as it is; a
		// wp-config.php that cannot be written is reported by `wp we-cache enable`,
		// not here, because an activation hook has nobody to answer to.
		$config_ready = Config::is_defined() || ! is_wp_error( Config::ensure_wp_cache() );

		// T10/S13: the drop-in is installed by the plugin that ships it. Without this
		// an activated plugin with an intact `WP_CACHE` line served nothing, and no
		// later request could fix it: the drop-in it would have to write is the file
		// that boots before it. Never over a foreign drop-in: `install()` refuses it.
		if ( $config_ready ) {
			Dropin::install();
		}

		Gc::schedule();
	}

	/**
	 * Deactivation: stop serving now, clean up what this plugin created.
	 */
	public static function deactivate(): void {
		// The switch first: serving must stop even if anything below fails.
		Engine::disable();

		// Only our own drop-in. A foreign one is never touched (M10 is G2.3).
		Dropin::remove();

		// G5.2: a static copy is served by the web server, so it would keep answering
		// after the plugin is gone. The copies go, and so do the blocks that point at
		// them; `.htaccess` keeps every other line it had.
		Server::purge_static();
		Server::remove_rules();

		// Only the line this plugin added, recorded when it added it, or the exact
		// line it took over, restored (G2.3, decision L13).
		Config::remove_wp_cache();

		Gc::unschedule();

		// Nothing below is allowed to keep the plugin from shutting down cleanly:
		// a deactivation that fatals is a site with a cache nobody can switch off.
		if ( class_exists( Preloader::class ) ) {
			Preloader::unschedule();
		}
	}
}
