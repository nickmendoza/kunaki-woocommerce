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

	/**
	 * What the checker builds every time it is built, in the order it builds
	 * them. load_library() loads these before init() builds the checker.
	 *
	 * The checker hooks itself into WordPress as it goes. One that stopped at
	 * a class it couldn't load would stay hooked in, half-built, and fail on
	 * every wp-admin request: the scheduler is hooked to admin_init before
	 * the state it reads exists. A constructor that throws hands nothing back,
	 * so there would be nothing to unhook it with.
	 *
	 * Two more are built only sometimes, and are left off on purpose: one
	 * under WP-CLI, and the debug panel's when Debug Bar is active. Both come
	 * after everything the checker's hooks read, so one that stopped there
	 * still runs. And these classes come from whichever copy of this version
	 * of the library was loaded first, which may be another plugin's. The
	 * library does without its debug panel where that folder is missing, so
	 * a copy trimmed that way is whole, and asking for the panel here would
	 * turn it down.
	 *
	 * When the library is updated, read its three constructors again and run
	 * tests/e2e, which checks this list against what building the checker
	 * really loads.
	 */
	const PARTS = array(
		'\YahnisElsts\PluginUpdateChecker\v6p0\Plugin\Package',
		'\YahnisElsts\PluginUpdateChecker\v6p0\Scheduler',
		'\YahnisElsts\PluginUpdateChecker\v6p0\UpgraderStatus',
		'\YahnisElsts\PluginUpdateChecker\v6p0\StateStore',
		'\YahnisElsts\PluginUpdateChecker\v6p0\Plugin\Ui',
	);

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
	 * A library that lacks something the checker is built from is turned down
	 * by load_library(), before anything is built or hooked in (see PARTS).
	 *
	 * Two things can't be caught. On older PHP, some missing files stop PHP
	 * outright: a failed require before PHP 8.0, and a missing trait before
	 * PHP 8.5. And a file the library only loads later, to run a check or to
	 * show what it found, fails then, in wp-admin or in cron. A release in
	 * either state isn't published (the release workflow compares the
	 * library's code in the ZIP with the installed copy, file by file), so
	 * both take damage to the files on the store's own disk, which the
	 * plugin's other files are no safer from.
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
	 * @throws \RuntimeException When the library is there and part of it can't be loaded.
	 */
	public static function load_library( $plugin_file ) {
		$library = dirname( $plugin_file ) . '/' . self::LIBRARY;
		if ( ! is_readable( $library ) ) {
			return null;
		}

		// This file, not vendor/autoload.php. In a development checkout
		// Composer's autoloader would also load the test libraries.
		require_once $library;

		// The two classes init() builds, and what the checker always builds in
		// turn. Loaded now, so that none of it is first asked for half-way
		// through building the checker (see PARTS).
		foreach ( array_merge( array( self::API, self::CHECKER ), self::PARTS ) as $class ) {
			if ( ! class_exists( $class ) ) {
				throw new \RuntimeException( 'part of its library is missing: ' . ltrim( $class, '\\' ) );
			}
		}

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
