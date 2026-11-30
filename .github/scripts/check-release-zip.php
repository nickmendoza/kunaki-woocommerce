<?php
/**
 * Checks a built copy of the plugin before it is published as a release.
 *
 * From 1.5.0 on, every store is offered the newest release ZIP as an update.
 * A ZIP without the update checker, or without the library it runs on, would
 * install and work, but that store would never be told about a release again.
 * A ZIP holding a library other than the one that was read and tested would
 * put unread code on every store. Either way the release stops here.
 *
 * Usage: php check-release-zip.php <the unzipped kunaki-woocommerce folder>
 *
 * .github/workflows/release.yml runs this on the ZIP it has just built. The
 * unit tests (tests/Unit/ReleaseCheckTest.php) run it on the checkout, so a
 * library that has changed is noticed in a pull request, not at a release.
 */

const KUNAKI_WC_LIBRARY_PACKAGE = 'yahnis-elsts/plugin-update-checker';

// The commit "6.0" in composer.json stood for when the library was read and
// tested. A version is a tag, and a tag can be moved. When the library is
// updated on purpose, read the new one and change this with it.
const KUNAKI_WC_LIBRARY_COMMIT = 'bb71d4eaf1e83b645d5ae368eb4f2f6986752b5d';

/**
 * @param string $dir The plugin folder to check.
 * @return string|null What is wrong with it, or null when it can be published.
 */
function kunaki_wc_release_problem( $dir ) {
	if ( '' === $dir || ! is_dir( $dir ) ) {
		return 'give the unzipped plugin folder as the only argument.';
	}

	$updater = $dir . '/includes/class-kunaki-updater.php';
	if ( ! is_readable( $updater ) ) {
		return 'includes/class-kunaki-updater.php is missing. A store that installed this build would never be offered another update.';
	}

	// The plugin's files exit without it.
	define( 'ABSPATH', $dir . '/' );
	require $updater;

	// What Kunaki_Updater::init() needs before it can start the update checker.
	$library = $dir . '/' . Kunaki_Updater::LIBRARY;
	if ( ! is_readable( $library ) ) {
		return Kunaki_Updater::LIBRARY . ' is missing. A store that installed this build would never be offered another update. Was it built without "composer install --no-dev", or with the vendor folder left out?';
	}

	// Loading the library and the two classes the plugin builds also loads what
	// they are made of, from this build. On a store, a class that can't be
	// loaded stops the update checker, and on older PHP a missing part of one
	// stops the whole site.
	try {
		require $library;
		foreach ( array( Kunaki_Updater::API, Kunaki_Updater::CHECKER ) as $class ) {
			if ( ! class_exists( $class ) ) {
				return 'the library in the vendor folder has no ' . ltrim( $class, '\\' ) . ', which the plugin builds the update checker with.';
			}
		}
	} catch ( \Throwable $e ) {
		return 'part of the library is missing from the vendor folder: ' . $e->getMessage();
	}

	// Composer's record of what it installed, which is in the build too.
	$list      = $dir . '/vendor/composer/installed.json';
	$installed = is_readable( $list ) ? json_decode( (string) file_get_contents( $list ), true ) : null;
	$commit    = null;
	foreach ( $installed['packages'] ?? array() as $package ) {
		if ( KUNAKI_WC_LIBRARY_PACKAGE === ( $package['name'] ?? '' ) ) {
			$commit = $package['dist']['reference'] ?? null;
		}
	}
	if ( ! is_string( $commit ) || '' === $commit ) {
		return 'vendor/composer/installed.json does not say which commit of ' . KUNAKI_WC_LIBRARY_PACKAGE . ' this build holds, so it can\'t be told apart from one that was never read.';
	}
	if ( KUNAKI_WC_LIBRARY_COMMIT !== $commit ) {
		return KUNAKI_WC_LIBRARY_PACKAGE . ' is at commit ' . $commit . ', not ' . KUNAKI_WC_LIBRARY_COMMIT . ', the one that was read and tested. If the library was updated on purpose, read the new one and change KUNAKI_WC_LIBRARY_COMMIT in ' . basename( __FILE__ ) . '.';
	}

	return null;
}

$kunaki_wc_problem = kunaki_wc_release_problem( isset( $argv[1] ) ? rtrim( $argv[1], '/' ) : '' );
if ( null !== $kunaki_wc_problem ) {
	fwrite( STDERR, 'Release check failed: ' . $kunaki_wc_problem . "\n" );
	exit( 1 );
}

echo 'Release check passed: the update checker and its library (' . KUNAKI_WC_LIBRARY_PACKAGE . ' at ' . substr( KUNAKI_WC_LIBRARY_COMMIT, 0, 7 ) . ') are in this build.' . "\n";
