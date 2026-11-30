<?php
/**
 * Checks a built copy of the plugin before it is published as a release.
 *
 * From 1.5.0 on, every store is offered the newest release ZIP as an update.
 * A ZIP whose version isn't the tag's would be published and offered under
 * the wrong number, or not at all. A ZIP without the update checker, or without the library it runs on,
 * would install and work, but that store would never be told about a release
 * again. A ZIP with part of that library missing could take wp-admin down. A
 * ZIP holding a library other than the one that was read and tested would put
 * unread code on every store. In each case the release stops here.
 *
 * Usage: php check-release-zip.php <the unzipped kunaki-woocommerce folder> [<the tag being released>]
 *
 * .github/workflows/release.yml runs this on the ZIP it has just built, with
 * the tag. The unit tests (tests/Unit/ReleaseCheckTest.php) run it on the
 * checkout, without one, so a library that has changed or two version numbers
 * that disagree are noticed in a pull request, not at a release.
 */

const KUNAKI_WC_LIBRARY_PACKAGE = 'yahnis-elsts/plugin-update-checker';

// The commit "6.0" in composer.json stood for when the library was read and
// tested. A version is a tag, and a tag can be moved. When the library is
// updated on purpose, read the new one and change this with it.
const KUNAKI_WC_LIBRARY_COMMIT = 'bb71d4eaf1e83b645d5ae368eb4f2f6986752b5d';

/**
 * @param string      $dir The plugin folder to check.
 * @param string|null $tag The tag it is being released under, or null when it isn't being released.
 * @return string|null What is wrong with it, or null when it can be published.
 */
function kunaki_wc_release_problem( $dir, $tag = null ) {
	if ( '' === $dir || ! is_dir( $dir ) ) {
		return 'give the unzipped plugin folder as the first argument.';
	}

	$problem = kunaki_wc_version_problem( $dir, $tag );
	if ( null !== $problem ) {
		return $problem;
	}

	$updater = $dir . '/includes/class-kunaki-updater.php';
	if ( ! is_readable( $updater ) ) {
		return 'includes/class-kunaki-updater.php is missing. A store that installed this build would never be offered another update.';
	}

	// The plugin's files exit without it.
	define( 'ABSPATH', $dir . '/' );
	require $updater;

	// Looked for, not loaded yet: nothing in the vendor folder is run until it
	// is known to be the library that was read.
	if ( ! is_readable( $dir . '/' . Kunaki_Updater::LIBRARY ) ) {
		return Kunaki_Updater::LIBRARY . ' is missing. A store that installed this build would never be offered another update. Was it built without "composer install --no-dev", or with the vendor folder left out?';
	}

	// Composer's record of what it installed, which is in the build too. This
	// and the comparison after it come before the library is loaded, and have
	// to stay there. Loaded first, a library nobody read would run inside this
	// check, where it could end the check with a pass, and inside a release
	// job that may write to the repository.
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

	// The library's code in the build against the copy Composer installed
	// beside this script, which is the one the tests ran with. Loading the
	// plugin's classes below would not notice a missing file that they only
	// use later, and some of those take wp-admin down on a store when they
	// are asked for.
	$installed_library = dirname( __DIR__, 2 ) . '/vendor/' . KUNAKI_WC_LIBRARY_PACKAGE;
	if ( ! is_dir( $installed_library ) ) {
		return 'there is no installed library to compare the build with at ' . $installed_library . '. Run "composer install" in the repository first.';
	}
	$difference = kunaki_wc_library_difference( $dir . '/vendor/' . KUNAKI_WC_LIBRARY_PACKAGE, $installed_library );
	if ( null !== $difference ) {
		return 'the update library in this build is not the one Composer installed: ' . $difference . '. A store with part of it missing can lose wp-admin, or every later update. Was a file left out of the build?';
	}

	// Now load it, through the plugin's own code: Kunaki_Updater::init() starts
	// with this same call, so a plugin that no longer finds or loads its
	// library, or that asks it for a part it doesn't have, fails here and not
	// on a store.
	try {
		$classes = Kunaki_Updater::load_library( $dir . '/kunaki-woocommerce.php' );
		if ( null === $classes ) {
			return 'the plugin does not find its library, though ' . Kunaki_Updater::LIBRARY . ' is in this build. A store that installed it would never be offered another update.';
		}
		foreach ( $classes as $class ) {
			if ( ! class_exists( $class ) ) {
				return 'the library in the vendor folder has no ' . ltrim( $class, '\\' ) . ', which the plugin builds the update checker with.';
			}
		}
	} catch ( \Throwable $e ) {
		return 'the plugin could not load its library, so on a store the update checker would not start: ' . $e->getMessage();
	}

	return null;
}

/**
 * The version in the plugin's header, the one in KUNAKI_WC_VERSION, and the
 * tag have to be the same.
 *
 * WordPress reads the installed version from the header. The update checker
 * reads the new version from the header of this file as it is at the tag, and
 * goes by the tag's name only when it can't fetch the file. So a tag pushed
 * without the version bump is built and published, and a store is then either
 * not offered it, or offered it again after every install. A header ahead of
 * its tag is offered under the header's number.
 *
 * @param string      $dir The plugin folder to check.
 * @param string|null $tag The tag it is being released under, or null when it isn't being released.
 * @return string|null What is wrong, or null.
 */
function kunaki_wc_version_problem( $dir, $tag ) {
	$main   = $dir . '/kunaki-woocommerce.php';
	$source = is_readable( $main ) ? (string) file_get_contents( $main ) : '';

	// The header as WordPress and the library read it.
	$header   = preg_match( '/^[ \t\/*#@]*Version:(.*)$/mi', $source, $match ) ? trim( $match[1] ) : '';
	$constant = preg_match( '/^define\(\s*\'KUNAKI_WC_VERSION\'\s*,\s*\'([^\']*)\'\s*\)/m', $source, $match ) ? $match[1] : '';

	if ( '' === $header ) {
		return 'kunaki-woocommerce.php is missing, or has no Version header.';
	}
	if ( $constant !== $header ) {
		return 'kunaki-woocommerce.php says Version: ' . $header . ' in its header and \'' . $constant . '\' in KUNAKI_WC_VERSION. They have to be the same.';
	}
	if ( null === $tag ) {
		return null;
	}

	// Tags are pushed as v1.5.0 or 1.5.0. The workflow accepts both.
	$tagged = 'v' === substr( $tag, 0, 1 ) ? substr( $tag, 1 ) : $tag;
	if ( $tagged !== $header ) {
		return 'the tag is ' . ( '' === $tag ? 'empty' : $tag ) . ', and kunaki-woocommerce.php says Version: ' . $header . '. The update checker reads the new version from that file as it is at the tag, and from the tag only when it cannot, so stores would be offered this release under the wrong number, or not at all. Set the version in the header and in KUNAKI_WC_VERSION, then tag that commit.';
	}

	return null;
}

/**
 * Compare the PHP files of two copies of the library. The rest (translations,
 * the debug panel's script and stylesheet, composer.json, which the release
 * build leaves out) can't break a store.
 *
 * @param string $built     The library folder in the build.
 * @param string $installed The library folder Composer installed.
 * @return string|null The first file that isn't the same in both and how, or null when they all are.
 */
function kunaki_wc_library_difference( $built, $installed ) {
	$files = array();
	foreach ( array( $installed, $built ) as $folder ) {
		$all = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $folder, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $all as $file ) {
			if ( 'php' === strtolower( $file->getExtension() ) ) {
				$files[ substr( $file->getPathname(), strlen( $folder ) + 1 ) ] = true;
			}
		}
	}
	ksort( $files );

	foreach ( array_keys( $files ) as $file ) {
		if ( ! is_file( $built . '/' . $file ) ) {
			return $file . ' is missing';
		}
		if ( ! is_file( $installed . '/' . $file ) ) {
			return $file . ' is not part of the installed library';
		}
		if ( file_get_contents( $built . '/' . $file ) !== file_get_contents( $installed . '/' . $file ) ) {
			return $file . ' has been changed';
		}
	}

	return null;
}

$kunaki_wc_problem = kunaki_wc_release_problem( isset( $argv[1] ) ? rtrim( $argv[1], '/' ) : '', isset( $argv[2] ) ? $argv[2] : null );
if ( null !== $kunaki_wc_problem ) {
	fwrite( STDERR, 'Release check failed: ' . $kunaki_wc_problem . "\n" );
	exit( 1 );
}

echo 'Release check passed: the version numbers agree' . ( isset( $argv[2] ) ? ' with the tag ' . $argv[2] : '' ) . ', and the update checker and its library (' . KUNAKI_WC_LIBRARY_PACKAGE . ' at ' . substr( KUNAKI_WC_LIBRARY_COMMIT, 0, 7 ) . ') are in this build, whole.' . "\n";
