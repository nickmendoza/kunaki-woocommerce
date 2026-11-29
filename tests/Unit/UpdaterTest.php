<?php

namespace Kunaki\Tests\Unit;

use Kunaki_Updater;

/**
 * Update notices from GitHub releases.
 *
 * The library itself needs WordPress, so these tests hand Kunaki_Updater a
 * stand-in and check what it is told to do. The real-install checks
 * (tests/e2e) run the real library against a faked GitHub.
 */
class UpdaterTest extends KunakiTestCase {

	const PLUGIN_FILE = '/var/www/wp-content/plugins/kunaki-woocommerce/kunaki-woocommerce.php';

	// ── What the library is told ───────────────────────────────────────

	public function test_the_checker_is_pointed_at_this_plugin_on_github() {
		$built   = array();
		$checker = new FakeUpdateChecker();

		$started = Kunaki_Updater::init( self::PLUGIN_FILE, function () use ( &$built, $checker ) {
			$built[] = func_get_args();
			return $checker;
		} );

		$this->assertTrue( $started );
		$this->assertSame(
			array( array( 'https://github.com/nickmendoza/kunaki-woocommerce/', self::PLUGIN_FILE, 'kunaki-woocommerce' ) ),
			$built
		);
	}

	public function test_only_a_release_with_the_built_zip_is_offered() {
		// Without "required", a release that has no ZIP is offered as GitHub's
		// "Source code" archive, which has no vendor folder.
		$checker = $this->start();

		$this->assertSame(
			array( array( Kunaki_Updater::ZIP_PATTERN, FakeVcsApi::REQUIRE_RELEASE_ASSETS ) ),
			$checker->api->asset_settings
		);
	}

	public function test_tags_and_branches_are_never_offered() {
		// The library falls back to the newest tag, then a branch, when it
		// finds no usable release. Both are source archives too.
		$checker = $this->start();

		$this->assertSame( array( 'vcs_update_detection_strategies' ), array_keys( $checker->filters ) );
		$this->assertSame(
			array( 'latest_release' => 'release lookup' ),
			call_user_func(
				$checker->filters['vcs_update_detection_strategies'],
				array(
					'latest_release' => 'release lookup',
					'latest_tag'     => 'tag lookup',
					'branch'         => 'branch lookup',
				)
			)
		);
	}

	/**
	 * @dataProvider asset_names
	 */
	public function test_the_zip_pattern_only_matches_the_release_zip( $name, $expected ) {
		$this->assertSame( $expected, 1 === preg_match( Kunaki_Updater::ZIP_PATTERN, $name ) );
	}

	public function asset_names() {
		return array(
			'tag with a v'             => array( 'kunaki-woocommerce-v1.5.0.zip', true ),
			'tag without a v'          => array( 'kunaki-woocommerce-1.3.2.zip', true ),
			'no version'               => array( 'kunaki-woocommerce.zip', false ),
			'another file'             => array( 'screenshots.zip', false ),
			'another archive type'     => array( 'kunaki-woocommerce-v1.5.0.tar.gz', false ),
			'a signature next to it'   => array( 'kunaki-woocommerce-v1.5.0.zip.sig', false ),
			'a name that only ends so' => array( 'old-kunaki-woocommerce-v1.5.0.zip', false ),
		);
	}

	public function test_the_release_workflow_names_its_zip_to_match() {
		// With a ZIP required, renaming it in the workflow would stop every
		// store being offered updates, and nothing else would say so.
		$workflow = (string) file_get_contents( dirname( __DIR__, 2 ) . '/.github/workflows/release.yml' );

		$this->assertStringContainsString( 'kunaki-woocommerce-${TAG}.zip', $workflow );
		$this->assertSame( 1, preg_match( Kunaki_Updater::ZIP_PATTERN, str_replace( '${TAG}', 'v9.9.9', 'kunaki-woocommerce-${TAG}.zip' ) ) );
		// The ZIP is built with the library in it.
		$this->assertStringContainsString( 'composer install --no-dev', $workflow );
	}

	// ── When it can't start ────────────────────────────────────────────

	public function test_a_plugin_folder_without_the_library_shows_no_updates_and_still_loads() {
		// A git clone, or GitHub's "Source code" archive.
		$this->assertFalse( Kunaki_Updater::init( sys_get_temp_dir() . '/kunaki-no-such-folder/kunaki-woocommerce.php' ) );
	}

	public function test_a_library_that_throws_does_not_take_the_plugin_down() {
		$started = Kunaki_Updater::init( self::PLUGIN_FILE, function () {
			// An \Error, not an \Exception: a missing class or a type error is as likely.
			throw new \Error( 'library blew up' );
		} );

		$this->assertFalse( $started );
	}

	/**
	 * @dataProvider steps_that_can_fail
	 */
	public function test_a_checker_that_could_not_be_set_up_is_switched_off( $break ) {
		// Built, but not limited to release ZIPs: left running, it would offer
		// the source archives.
		$checker = new FakeUpdateChecker();
		$break( $checker );

		$started = Kunaki_Updater::init( self::PLUGIN_FILE, function () use ( $checker ) {
			return $checker;
		} );

		$this->assertFalse( $started );
		$this->assertSame( 1, $checker->hooks_removed );
	}

	public function steps_that_can_fail() {
		return array(
			'requiring the ZIP'     => array( function ( $checker ) {
				$checker->api->throws = true;
			} ),
			'limiting to releases'  => array( function ( $checker ) {
				$checker->filter_throws = true;
			} ),
		);
	}

	// ── The library that is installed ──────────────────────────────────
	//
	// An earlier attempt loaded a file named after the library's version and
	// asked Composer for a version range. A new release renamed the file, and
	// the update checker was skipped without an error. These fail instead.

	public function test_the_library_version_is_pinned_exactly() {
		$this->assertMatchesRegularExpression( '/^\d+\.\d+(\.\d+)?$/', $this->pinned_version(), 'A range lets the release build ship a version nobody tested.' );
	}

	public function test_the_installed_library_is_the_one_this_plugin_was_written_for() {
		$root = dirname( __DIR__, 2 );

		$this->assertFileIsReadable( $root . '/' . Kunaki_Updater::LIBRARY );
		// Not load-v6p0.php: that name changes with every release of the library.
		$this->assertSame( 'plugin-update-checker.php', basename( Kunaki_Updater::LIBRARY ) );
		$this->assertTrue( is_callable( array( Kunaki_Updater::FACTORY, 'buildUpdateChecker' ) ), 'The factory class is named after the major version.' );

		$major = explode( '.', $this->pinned_version() )[0];
		$this->assertStringContainsString( '\\v' . $major . '\\', Kunaki_Updater::FACTORY );
	}

	public function test_the_installed_library_has_what_the_updater_calls() {
		// Its classes live in a namespace named after the exact version (v6p0),
		// which the loader file's name gives away.
		$loaders = glob( dirname( dirname( __DIR__, 2 ) . '/' . Kunaki_Updater::LIBRARY ) . '/load-v*.php' );
		$this->assertCount( 1, $loaders );
		$namespace = '\\YahnisElsts\\PluginUpdateChecker\\' . substr( basename( $loaders[0], '.php' ), strlen( 'load-' ) );

		$api = $namespace . '\\Vcs\\GitHubApi';
		$this->assertTrue( method_exists( $api, 'enableReleaseAssets' ) );
		$this->assertTrue( defined( $api . '::REQUIRE_RELEASE_ASSETS' ) );
		$this->assertSame( 'latest_release', constant( $api . '::STRATEGY_LATEST_RELEASE' ) );

		$checker = $namespace . '\\Vcs\\PluginUpdateChecker';
		foreach ( array( 'getVcsApi', 'addFilter', 'removeHooks' ) as $method ) {
			$this->assertTrue( method_exists( $checker, $method ), "The library's update checker has no $method()." );
		}
	}

	// ── Helpers ────────────────────────────────────────────────────────

	private function start() {
		$checker = new FakeUpdateChecker();
		$this->assertTrue( Kunaki_Updater::init( self::PLUGIN_FILE, function () use ( $checker ) {
			return $checker;
		} ) );
		return $checker;
	}

	private function pinned_version() {
		$composer = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/composer.json' ), true );
		return (string) ( $composer['require']['yahnis-elsts/plugin-update-checker'] ?? '' );
	}
}

/** Stands in for the library's update checker. */
class FakeUpdateChecker {

	/** @var FakeVcsApi */
	public $api;

	/** @var array<string, callable> */
	public $filters = array();

	/** @var bool */
	public $filter_throws = false;

	/** @var int */
	public $hooks_removed = 0;

	public function __construct() {
		$this->api = new FakeVcsApi();
	}

	public function getVcsApi() {
		return $this->api;
	}

	public function addFilter( $tag, $callback ) {
		if ( $this->filter_throws ) {
			throw new \Error( 'filter blew up' );
		}
		$this->filters[ $tag ] = $callback;
	}

	public function removeHooks() {
		$this->hooks_removed++;
	}
}

/** Stands in for the library's GitHub API class, with the same constants. */
class FakeVcsApi {

	const PREFER_RELEASE_ASSETS   = 1;
	const REQUIRE_RELEASE_ASSETS  = 2;
	const STRATEGY_LATEST_RELEASE = 'latest_release';

	/** @var array[] */
	public $asset_settings = array();

	/** @var bool */
	public $throws = false;

	public function enableReleaseAssets( $name_regex = null, $preference = self::PREFER_RELEASE_ASSETS ) {
		if ( $this->throws ) {
			throw new \Error( 'asset setting blew up' );
		}
		$this->asset_settings[] = array( $name_regex, $preference );
	}
}
