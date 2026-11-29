<?php
defined( 'ABSPATH' ) || exit;

/**
 * Update notices in wp-admin for a plugin that is distributed from GitHub.
 *
 * WordPress only looks for updates on WordPress.org. This hands the job to the
 * Plugin Update Checker library, which asks GitHub for the latest release and
 * offers it on the Plugins and Updates screens like any other update.
 *
 * It is kept in this one file, apart from the rest of the plugin, on purpose.
 * WordPress.org doesn't allow a plugin it hosts to update itself from anywhere
 * else, so a build for it would leave out this file and the library.
 */
class Kunaki_Updater {

	const REPOSITORY = 'https://github.com/nickmendoza/kunaki-woocommerce/';

	const SLUG = 'kunaki-woocommerce';

	/**
	 * The library's entry file, relative to the plugin folder. It loads
	 * whichever versioned loader is installed (load-v6p0.php for 6.0), so this
	 * path doesn't change when the library does.
	 */
	const LIBRARY = 'vendor/yahnis-elsts/plugin-update-checker/plugin-update-checker.php';

	/** Named as a string, so this file still loads when the library is missing. */
	const FACTORY = '\YahnisElsts\PluginUpdateChecker\v6\PucFactory';

	/** The ZIP the release workflow builds and attaches, such as kunaki-woocommerce-v1.5.0.zip. */
	const ZIP_PATTERN = '/^kunaki-woocommerce-.+\.zip$/';

	/**
	 * Start checking GitHub for new releases.
	 *
	 * Nothing may be thrown from here. This runs every time the plugin loads,
	 * and update notices are not worth taking order fulfillment down for.
	 *
	 * @param string        $plugin_file Full path of the main plugin file.
	 * @param callable|null $factory     Builds the update checker. Only passed by tests.
	 * @return bool Whether the update checker is running.
	 */
	public static function init( $plugin_file, $factory = null ) {
		$checker = null;

		try {
			if ( null === $factory ) {
				$library = dirname( $plugin_file ) . '/' . self::LIBRARY;
				if ( ! is_readable( $library ) ) {
					// A git clone, or GitHub's "Source code" archive: neither has
					// the vendor folder the release ZIP is built with. The plugin
					// works as usual and simply shows no update notices.
					return false;
				}

				// This file, not vendor/autoload.php. In a development checkout
				// Composer's autoloader would also load the test libraries.
				require_once $library;
				$factory = array( self::FACTORY, 'buildUpdateChecker' );

				// A library of another major version has a different factory.
				// @phpstan-ignore function.alreadyNarrowedType (true for the version installed when this is analysed, not for whatever a build puts in vendor)
				if ( ! is_callable( $factory ) ) {
					throw new \RuntimeException( 'The Plugin Update Checker library in the vendor folder is not the version this plugin was built for.' );
				}
			}

			$checker = call_user_func( $factory, self::REPOSITORY, $plugin_file, self::SLUG );
			$api     = $checker->getVcsApi();

			// An update is only ever the ZIP the release workflow built. Left to
			// its defaults, the library would offer GitHub's "Source code" archive
			// for a release with no ZIP, then the newest tag, then a branch. None
			// of those has the vendor folder, so a store that updated to one would
			// lose this update checker and never be told about a release again.
			$api->enableReleaseAssets( self::ZIP_PATTERN, $api::REQUIRE_RELEASE_ASSETS );

			$releases = $api::STRATEGY_LATEST_RELEASE;
			$checker->addFilter(
				'vcs_update_detection_strategies',
				function ( $strategies ) use ( $releases ) {
					return array_intersect_key( (array) $strategies, array( $releases => true ) );
				}
			);

			return true;
		} catch ( \Throwable $e ) {
			// All or nothing. A checker that was built but not fully set up would
			// still offer the archives ruled out above.
			if ( is_object( $checker ) && method_exists( $checker, 'removeHooks' ) ) {
				try {
					$checker->removeHooks();
				} catch ( \Throwable $_ ) {
					// Nothing more can be done from here.
				}
			}

			// The plugin's logger and WooCommerce's are not loaded this early.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only in debug mode.
				error_log( 'Kunaki WooCommerce: the update checker could not start. ' . $e->getMessage() );
			}

			return false;
		}
	}
}
