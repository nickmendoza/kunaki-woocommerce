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

	/**
	 * The library's two classes for a plugin on GitHub, from the version in the
	 * vendor folder (v6p0 is 6.0). Named as strings, so this file still loads
	 * when the library is missing.
	 *
	 * The library's factory isn't used. It builds with the newest 6.x that any
	 * active plugin has loaded, which need not be the version this plugin was
	 * tested with. It also builds the checker in one step, so the limits below
	 * could only be set on a checker that was already running.
	 */
	const API     = '\YahnisElsts\PluginUpdateChecker\v6p0\Vcs\GitHubApi';
	const CHECKER = '\YahnisElsts\PluginUpdateChecker\v6p0\Vcs\PluginUpdateChecker';

	/** The ZIP the release workflow builds and attaches, such as kunaki-woocommerce-v1.5.0.zip. */
	const ZIP_PATTERN = '/^kunaki-woocommerce-.+\.zip$/';

	/** The library's names for what it filters and stores, for the slug above. */
	const STRATEGIES_FILTER   = 'puc_vcs_update_detection_strategies-' . self::SLUG;
	const MANUAL_CHECK_ERRORS = 'puc_manual_check_errors-' . self::SLUG;
	const NO_UPDATE_SOURCE    = 'puc-no-update-source';

	/**
	 * Start checking GitHub for new releases.
	 *
	 * Nothing is thrown from here. This runs every time the plugin loads, and
	 * update notices are not worth taking order fulfillment down for.
	 *
	 * One thing can't be caught: a library with files missing, on older PHP. A
	 * failed require before PHP 8.0, and a missing trait before PHP 8.5, stop
	 * PHP outright. A release in that state isn't published (the release
	 * workflow loads these classes from the ZIP first), so it takes damage to
	 * the files on the store's own disk, which the plugin's other files are no
	 * safer from.
	 *
	 * @param string $plugin_file Full path of the main plugin file.
	 * @return bool Whether the update checker is running.
	 */
	public static function init( $plugin_file ) {
		try {
			// static, not self: the unit tests put stand-ins in the library's place.
			$classes = static::load_library( $plugin_file );
			if ( null === $classes ) {
				// A git clone, or GitHub's "Source code" archive: neither has
				// the vendor folder the release ZIP is built with. The plugin
				// works as usual and simply shows no update notices.
				self::explain_on_plugins_page( $plugin_file, null );
				return false;
			}
			list( $api_class, $checker_class ) = $classes;

			$api = new $api_class( self::REPOSITORY );

			// An update is only ever the ZIP the release workflow built. Left to
			// its defaults, the library would offer GitHub's "Source code" archive
			// for a release with no ZIP, then the newest tag, then a branch. None
			// of those has the vendor folder, so a store that updated to one would
			// lose this update checker and never be told about a release again.
			//
			// Both limits are set on the API before the checker is built with it.
			// The checker hooks itself into WordPress as it is built, so even one
			// that fails part-way and is left behind can't offer anything else.
			$api->enableReleaseAssets( self::ZIP_PATTERN, $api::REQUIRE_RELEASE_ASSETS );

			$releases = $api::STRATEGY_LATEST_RELEASE;
			add_filter(
				self::STRATEGIES_FILTER,
				function ( $strategies ) use ( $releases ) {
					return array_intersect_key( (array) $strategies, array( $releases => true ) );
				}
			);
			$api->setStrategyFilterName( self::STRATEGIES_FILTER );

			// The path is normalized as the library's factory would have done.
			new $checker_class( $api, wp_normalize_path( $plugin_file ), self::SLUG );

			add_filter( 'site_transient_' . self::MANUAL_CHECK_ERRORS, array( __CLASS__, 'explain_release_without_zip' ) );

			return true;
		} catch ( \Throwable $e ) {
			self::explain_on_plugins_page( $plugin_file, $e->getMessage() );

			// The plugin's logger and WooCommerce's are not loaded this early.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only in debug mode.
				error_log( 'Kunaki WooCommerce: the update checker could not start. ' . $e->getMessage() );
			}

			return false;
		}
	}

	/**
	 * Find the library beside the plugin and load it.
	 *
	 * Apart from init() so that the release workflow's check
	 * (.github/scripts/check-release-zip.php) loads the library through this
	 * same code: on every pull request, and on the ZIP it is about to publish.
	 * A plugin that has stopped finding or loading its library fails there,
	 * not on a store. That check runs without WordPress, so nothing in here
	 * may call WordPress.
	 *
	 * @param string $plugin_file Full path of the main plugin file.
	 * @return string[]|null The API class and the checker class to build, in that order, or null when the library isn't there.
	 */
	public static function load_library( $plugin_file ) {
		$library = dirname( $plugin_file ) . '/' . self::LIBRARY;
		if ( ! is_readable( $library ) ) {
			return null;
		}

		// This file, not vendor/autoload.php. In a development checkout
		// Composer's autoloader would also load the test libraries.
		require_once $library;

		return array( self::API, self::CHECKER );
	}

	/**
	 * Say on the Plugins page why this copy shows no update notices. Without
	 * it, a store whose update checker isn't running looks just like one that
	 * is up to date.
	 *
	 * @param string      $plugin_file Full path of the main plugin file.
	 * @param string|null $error       What stopped the checker, or null when the library isn't there.
	 */
	private static function explain_on_plugins_page( $plugin_file, $error ) {
		add_filter(
			'plugin_row_meta',
			function ( $links, $file ) use ( $plugin_file, $error ) {
				if ( plugin_basename( $plugin_file ) !== $file ) {
					return $links;
				}

				// Worded here, not in init(): that runs before translations can be loaded.
				if ( null === $error ) {
					$links[] = esc_html__( 'No update notices: this copy doesn\'t include the update checker. Install the ZIP from the latest GitHub release to get them.', 'kunaki-woocommerce' );
				} else {
					/* translators: %s: the error that stopped the update checker */
					$links[] = esc_html( sprintf( __( 'No update notices: the update checker could not start (%s).', 'kunaki-woocommerce' ), $error ) );
				}

				return $links;
			},
			10,
			2
		);
	}

	/**
	 * Reword what "Check for updates" says when the newest release has no ZIP.
	 *
	 * The library finds nothing it may offer and can only guess that it
	 * couldn't connect or is configured wrongly. When that guess is the one
	 * error it recorded, GitHub did answer: a request that failed would have
	 * left an error of its own before it.
	 *
	 * @param mixed $errors What the library stored for the check it just ran.
	 * @return mixed
	 */
	public static function explain_release_without_zip( $errors ) {
		if ( ! is_array( $errors ) || 1 !== count( $errors ) ) {
			return $errors;
		}

		$key   = key( $errors );
		$error = $errors[ $key ]['error'] ?? null;
		if ( ! is_wp_error( $error ) || self::NO_UPDATE_SOURCE !== $error->get_error_code() ) {
			return $errors;
		}

		$errors[ $key ]['error'] = new \WP_Error(
			'kunaki-wc-release-without-zip',
			__( 'GitHub answered, but its newest release has no ZIP this plugin can install, so there is no update to offer yet. Nothing is wrong with this site.', 'kunaki-woocommerce' )
		);

		return $errors;
	}
}
