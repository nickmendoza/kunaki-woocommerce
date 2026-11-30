<?php

namespace Kunaki\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Kunaki_Updater;

/**
 * Update notices from GitHub releases.
 *
 * The library itself needs WordPress, so these tests run Kunaki_Updater with
 * stand-ins where its two classes would be loaded (UpdaterWithStandIns, at the
 * end of this file) and check what they are told to do. The real-install
 * checks (tests/e2e) run the real library against a faked GitHub.
 */
class UpdaterTest extends KunakiTestCase {

	use BuildsPluginFolders;

	const PLUGIN_FILE = '/var/www/wp-content/plugins/kunaki-woocommerce/kunaki-woocommerce.php';

	const ROW = 'kunaki-woocommerce/kunaki-woocommerce.php';

	protected function set_up() {
		parent::set_up();

		FakeVcsApi::$fails_at      = null;
		FakeVcsApi::$built         = array();
		FakeUpdateChecker::$fails  = false;
		FakeUpdateChecker::$built  = array();

		UpdaterWithStandIns::$looked_beside = array();
		UpdaterWithStandIns::$turns_down    = null;

		Functions\when( 'wp_normalize_path' )->alias( function ( $path ) {
			return str_replace( '\\', '/', $path );
		} );
		Functions\when( 'plugin_basename' )->alias( function ( $path ) {
			return basename( dirname( $path ) ) . '/' . basename( $path );
		} );
	}

	protected function tear_down() {
		$this->delete_builds();
		parent::tear_down();
	}

	// ── What the library is told ───────────────────────────────────────

	public function test_the_checker_is_pointed_at_this_plugin_on_github() {
		$this->assertTrue( $this->start() );

		$this->assertCount( 1, FakeVcsApi::$built );
		$this->assertSame( 'https://github.com/nickmendoza/kunaki-woocommerce/', FakeVcsApi::$built[0]->repository );

		$this->assertCount( 1, FakeUpdateChecker::$built );
		$this->assertSame( FakeVcsApi::$built[0], FakeUpdateChecker::$built[0]['api'] );
		$this->assertSame( self::PLUGIN_FILE, FakeUpdateChecker::$built[0]['plugin_file'] );
		$this->assertSame( 'kunaki-woocommerce', FakeUpdateChecker::$built[0]['slug'] );
	}

	public function test_the_plugin_file_is_given_the_way_the_library_s_factory_gave_it() {
		// The factory normalized the path. The checker is built without it now.
		$this->assertTrue( UpdaterWithStandIns::init( 'C:\\www\\plugins\\kunaki-woocommerce\\kunaki-woocommerce.php' ) );

		$this->assertSame( 'C:/www/plugins/kunaki-woocommerce/kunaki-woocommerce.php', FakeUpdateChecker::$built[0]['plugin_file'] );
	}

	public function test_only_a_release_with_the_built_zip_is_offered() {
		// Without "required", a release that has no ZIP is offered as GitHub's
		// "Source code" archive, which has no vendor folder.
		$this->start();

		$this->assertSame(
			array( array( Kunaki_Updater::ZIP_PATTERN, FakeVcsApi::REQUIRE_RELEASE_ASSETS ) ),
			FakeVcsApi::$built[0]->asset_settings
		);
	}

	public function test_tags_and_branches_are_never_offered() {
		// The library falls back to the newest tag, then a branch, when it
		// finds no usable release. Both are source archives too.
		Filters\expectAdded( Kunaki_Updater::STRATEGIES_FILTER )->once()->with( \Mockery::capture( $only_releases ), 10, 1 );

		$this->start();

		$this->assertSame( Kunaki_Updater::STRATEGIES_FILTER, FakeVcsApi::$built[0]->strategy_filter, 'The API has to be told which filter to run its list through.' );
		$this->assertSame(
			array( 'latest_release' => 'release lookup' ),
			$only_releases(
				array(
					'latest_release' => 'release lookup',
					'latest_tag'     => 'tag lookup',
					'branch'         => 'branch lookup',
				)
			)
		);
	}

	public function test_both_limits_are_in_place_before_the_checker_exists() {
		// The real checker hooks itself into WordPress as it is built. Limited
		// only afterwards, one that failed part-way would be left running with
		// the library's defaults, and nothing would hold it to switch it off.
		$this->start();

		$seen = FakeUpdateChecker::$built[0];
		$this->assertSame( array( array( Kunaki_Updater::ZIP_PATTERN, FakeVcsApi::REQUIRE_RELEASE_ASSETS ) ), $seen['asset_settings'] );
		$this->assertSame( Kunaki_Updater::STRATEGIES_FILTER, $seen['strategy_filter'] );
		$this->assertTrue( $seen['filter_added'] );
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

	// ── Finding and loading the library ────────────────────────────────
	//
	// Every test above went the way a store goes: init() asks load_library()
	// for the two classes and builds what it hands back. These are about the
	// real load_library().

	public function test_the_library_is_looked_for_beside_the_plugin_file_it_was_given() {
		$this->start();

		$this->assertSame( array( self::PLUGIN_FILE ), UpdaterWithStandIns::$looked_beside );
	}

	public function test_the_library_in_this_checkout_is_found_and_its_two_classes_named_api_first() {
		// init() builds the first with the repository, and the second with the first.
		//
		// What this can't show is that the library gets loaded: Composer has
		// already loaded it for these tests. ReleaseCheckTest shows that, by
		// running this same method where nothing else has.
		$this->assertSame(
			array( Kunaki_Updater::API, Kunaki_Updater::CHECKER ),
			Kunaki_Updater::load_library( dirname( __DIR__, 2 ) . '/kunaki-woocommerce.php' )
		);
	}

	public function test_a_folder_without_the_library_hands_back_nothing_to_build() {
		$this->assertNull( Kunaki_Updater::load_library( sys_get_temp_dir() . '/kunaki-no-such-folder/kunaki-woocommerce.php' ) );
	}

	// The library hooks its checker into WordPress while the checker is being
	// built. One that stopped at a class it couldn't load would stay hooked
	// in, half-built, and wp-admin would fail on every request. So what the
	// checker is made of, and what it builds every time, is loaded first, and
	// a library without one of them is turned down before anything is built.
	//
	// These run the real load_library() on a copy of the library with a file
	// taken out, in a process that has loaded nothing else. That building the
	// checker asks for nothing else it needs is checked on a real install
	// (tests/e2e), where the library's constructor can run.

	public function test_a_whole_library_is_loaded_and_its_two_classes_handed_back() {
		$this->assertSame(
			array( 0, json_encode( array( Kunaki_Updater::API, Kunaki_Updater::CHECKER ) ) ),
			$this->load_in_a_new_process( $this->build() )
		);
	}

	/**
	 * @dataProvider what_the_checker_is_made_of
	 */
	public function test_a_library_without_something_the_checker_is_made_of_is_turned_down( $class ) {
		$build = $this->build();
		unlink( $build . substr( ( new \ReflectionClass( $class ) )->getFileName(), strlen( $this->root() ) ) );

		// Thrown, not a PHP error that ends the process: init() catches it.
		$this->assertSame(
			array( 0, 'RuntimeException: part of its library is missing: ' . ltrim( $class, '\\' ) ),
			$this->load_in_a_new_process( $build )
		);
	}

	public function what_the_checker_is_made_of() {
		$classes = array();
		foreach ( array_merge( array( Kunaki_Updater::API, Kunaki_Updater::CHECKER ), Kunaki_Updater::PARTS ) as $class ) {
			$classes[ substr( $class, strlen( '\\YahnisElsts\\PluginUpdateChecker\\' ) ) ] = array( $class );
		}

		return $classes;
	}

	public function test_a_part_whose_own_parent_is_missing_is_turned_down_as_well() {
		// The file a part is in is there, and the class it extends is not.
		$parent = ( new \ReflectionClass( Kunaki_Updater::PARTS[0] ) )->getParentClass();
		$build  = $this->build();
		unlink( $build . substr( $parent->getFileName(), strlen( $this->root() ) ) );

		list( $status, $output ) = $this->load_in_a_new_process( $build );

		$this->assertSame( 0, $status, $output );
		$this->assertStringStartsWith( 'Error: Class ', $output );
		$this->assertStringContainsString( $parent->getShortName(), $output );
	}

	/**
	 * @dataProvider what_the_checker_only_builds_sometimes
	 */
	public function test_a_library_without_what_the_checker_only_builds_sometimes_is_not_turned_down( $path ) {
		// The classes come from whichever copy of this version was loaded
		// first, which may be another plugin's. The library runs without its
		// debug panel where that folder is missing, so a copy trimmed that
		// way is whole. Asking for these would leave a store with a working
		// library and no update notices.
		$build = $this->build();
		$path  = $this->library_in( $build ) . '/Puc/' . $this->installed_version() . '/' . $path;
		$this->assertFileExists( $path );
		is_dir( $path ) ? $this->delete_folder( $path ) : unlink( $path );

		$this->assertSame(
			array( 0, json_encode( array( Kunaki_Updater::API, Kunaki_Updater::CHECKER ) ) ),
			$this->load_in_a_new_process( $build )
		);
	}

	public function what_the_checker_only_builds_sometimes() {
		return array(
			'the debug panel, for Debug Bar' => array( 'DebugBar' ),
			'the trigger, under WP-CLI'      => array( 'WpCliCheckTrigger.php' ),
		);
	}

	public function test_every_part_is_something_the_checker_builds() {
		// Read from the library, because building a checker needs WordPress.
		// A part that nothing builds any more would be loaded on every request
		// for nothing, and would hide that the list needs reading again.
		$built = '';
		foreach ( array( 'UpdateChecker.php', 'Plugin/UpdateChecker.php' ) as $file ) {
			$built .= (string) file_get_contents( dirname( dirname( __DIR__, 2 ) . '/' . Kunaki_Updater::LIBRARY ) . '/Puc/' . $this->installed_version() . '/' . $file );
		}

		$prefix = '\\YahnisElsts\\PluginUpdateChecker\\' . $this->installed_version() . '\\';
		$names  = array();
		foreach ( Kunaki_Updater::PARTS as $class ) {
			$this->assertStringStartsWith( $prefix, $class );
			$names[] = substr( $class, strlen( $prefix ) );
		}
		// Spelled out, in the order the checker builds them: the tests above are
		// made from the list, so one taken off it would not be missed there.
		$this->assertSame( array( 'Plugin\\Package', 'Scheduler', 'UpgraderStatus', 'StateStore', 'Plugin\\Ui' ), $names );

		foreach ( Kunaki_Updater::PARTS as $class ) {
			$this->assertTrue( class_exists( $class ), $class );

			$name = ( new \ReflectionClass( $class ) )->getShortName();
			$this->assertMatchesRegularExpression( '/new ' . $name . '\(/', $built, $name . ' is not built by the checker.' );
		}
	}

	// ── When it can't start ────────────────────────────────────────────

	public function test_a_plugin_folder_without_the_library_shows_no_updates_and_still_loads() {
		// A git clone, or GitHub's "Source code" archive.
		$this->assertFalse( Kunaki_Updater::init( sys_get_temp_dir() . '/kunaki-no-such-folder/kunaki-woocommerce.php' ) );
	}

	public function test_a_library_that_throws_does_not_take_the_plugin_down() {
		// An \Error, not an \Exception: a missing class or a type error is as likely.
		FakeVcsApi::$fails_at = 'construct';

		$this->assertFalse( $this->start() );
	}

	public function test_a_library_that_is_turned_down_is_never_built() {
		// Not the API, not the checker, and nothing of the plugin's own hooked
		// in for a checker that isn't there.
		UpdaterWithStandIns::$turns_down = 'part of its library is missing: Some\\Part';
		Filters\expectAdded( Kunaki_Updater::STRATEGIES_FILTER )->never();
		Filters\expectAdded( 'site_transient_' . Kunaki_Updater::MANUAL_CHECK_ERRORS )->never();

		$this->assertFalse( $this->start() );

		$this->assertSame( array(), FakeVcsApi::$built );
		$this->assertSame( array(), FakeUpdateChecker::$built );
	}

	/**
	 * @dataProvider limits_that_can_fail
	 */
	public function test_no_checker_is_built_unless_both_limits_were_set( $step ) {
		// A checker built without them would offer the source archives.
		FakeVcsApi::$fails_at = $step;

		$this->assertFalse( $this->start() );
		$this->assertSame( array(), FakeUpdateChecker::$built );
	}

	public function limits_that_can_fail() {
		return array(
			'requiring the ZIP'    => array( 'assets' ),
			'limiting to releases' => array( 'filter name' ),
		);
	}

	public function test_a_checker_that_fails_part_way_was_already_limited() {
		// It can't be switched off: a constructor that throws hands nothing
		// back. Whatever it hooked in before failing is held to release ZIPs.
		FakeUpdateChecker::$fails = true;

		$this->assertFalse( $this->start() );

		$seen = FakeUpdateChecker::$built[0];
		$this->assertSame( array( array( Kunaki_Updater::ZIP_PATTERN, FakeVcsApi::REQUIRE_RELEASE_ASSETS ) ), $seen['asset_settings'] );
		$this->assertSame( Kunaki_Updater::STRATEGIES_FILTER, $seen['strategy_filter'] );
		$this->assertTrue( $seen['filter_added'] );
	}

	// ── Saying so on the Plugins page ──────────────────────────────────
	//
	// A store whose update checker isn't running would otherwise look just
	// like one that is up to date.

	public function test_a_copy_without_the_library_says_so_on_the_plugins_page() {
		Filters\expectAdded( 'plugin_row_meta' )->once()->with( \Mockery::capture( $row_meta ), 10, 2 );

		Kunaki_Updater::init( sys_get_temp_dir() . '/kunaki-woocommerce/kunaki-woocommerce.php' );

		$links = $row_meta( array( 'Version 1.5.0' ), self::ROW );
		$this->assertCount( 2, $links );
		$this->assertStringContainsString( 'No update notices: this copy doesn\'t include the update checker.', $links[1] );
		$this->assertStringContainsString( 'Install the ZIP from the latest GitHub release', $links[1] );
	}

	public function test_a_checker_that_could_not_start_says_why_on_the_plugins_page() {
		Filters\expectAdded( 'plugin_row_meta' )->once()->with( \Mockery::capture( $row_meta ), 10, 2 );
		FakeVcsApi::$fails_at = 'construct';

		$this->start();

		$links = $row_meta( array( 'Version 1.5.0' ), self::ROW );
		$this->assertCount( 2, $links );
		// The error is escaped: it is text from wherever the failure came from.
		$this->assertSame( 'No update notices: the update checker could not start (library &lt;b&gt;blew up&lt;/b&gt;).', $links[1] );
	}

	public function test_a_library_that_was_turned_down_is_named_on_the_plugins_page() {
		Filters\expectAdded( 'plugin_row_meta' )->once()->with( \Mockery::capture( $row_meta ), 10, 2 );
		UpdaterWithStandIns::$turns_down = 'part of its library is missing: Some\\Part';

		$this->start();

		$links = $row_meta( array( 'Version 1.5.0' ), self::ROW );
		$this->assertSame( 'No update notices: the update checker could not start (part of its library is missing: Some\\Part).', $links[1] );
	}

	public function test_the_note_is_only_on_this_plugin_s_row() {
		Filters\expectAdded( 'plugin_row_meta' )->once()->with( \Mockery::capture( $row_meta ), 10, 2 );
		FakeVcsApi::$fails_at = 'construct';

		$this->start();

		$this->assertSame( array( 'Version 11.2.2' ), $row_meta( array( 'Version 11.2.2' ), 'woocommerce/woocommerce.php' ) );
	}

	public function test_a_running_checker_adds_no_note() {
		Filters\expectAdded( 'plugin_row_meta' )->never();

		$this->assertTrue( $this->start() );
	}

	// ── "Check for updates" while the newest release has no ZIP ────────
	//
	// The library finds nothing it may offer and says it either can't connect
	// or is configured incorrectly. Neither is so.

	public function test_a_release_without_the_zip_is_explained_as_that() {
		$errors = Kunaki_Updater::explain_release_without_zip( array( $this->found_nothing() ) );

		$this->assertCount( 1, $errors );
		$this->assertSame( 'kunaki-wc-release-without-zip', $errors[0]['error']->get_error_code() );
		$this->assertStringContainsString( 'its newest release has no ZIP this plugin can install', $errors[0]['error']->get_error_message() );
		$this->assertStringContainsString( 'Nothing is wrong with this site.', $errors[0]['error']->get_error_message() );
		// The rest of what the library stored with it is left alone.
		$this->assertSame( array( 'error', 'httpResponse', 'url' ), array_keys( $errors[0] ) );
	}

	public function test_a_request_github_refused_keeps_the_library_s_own_wording() {
		// Then "can't connect" is right, and the first error says how it failed.
		$refused = array(
			'error'        => new \WP_Error( 'puc-github-http-error', 'GitHub API error. Base URL: "/repos/:user/:repo/releases/latest",  HTTP status code: 403.' ),
			'httpResponse' => array(),
			'url'          => 'https://api.github.com/repos/nickmendoza/kunaki-woocommerce/releases/latest',
		);
		$errors  = array( $refused, $this->found_nothing() );

		$this->assertSame( $errors, Kunaki_Updater::explain_release_without_zip( $errors ) );
		$this->assertSame( array( $refused ), Kunaki_Updater::explain_release_without_zip( array( $refused ) ) );
		// Whatever order they are stored in, another error means GitHub didn't simply answer.
		$errors = array( $this->found_nothing(), $refused );
		$this->assertSame( $errors, Kunaki_Updater::explain_release_without_zip( $errors ) );
	}

	/**
	 * @dataProvider not_a_list_of_errors
	 */
	public function test_anything_else_in_the_library_s_store_is_passed_through( $stored ) {
		$this->assertSame( $stored, Kunaki_Updater::explain_release_without_zip( $stored ) );
	}

	public function not_a_list_of_errors() {
		return array(
			'nothing stored'      => array( false ),
			'an empty list'       => array( array() ),
			'not the usual shape' => array( array( 'puc-no-update-source' ) ),
		);
	}

	public function test_the_explanation_is_hooked_to_what_the_library_stores() {
		$this->start();

		$this->assertNotFalse( has_filter( 'site_transient_puc_manual_check_errors-kunaki-woocommerce', array( Kunaki_Updater::class, 'explain_release_without_zip' ) ) );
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
		$this->assertFileIsReadable( dirname( __DIR__, 2 ) . '/' . Kunaki_Updater::LIBRARY );
		// Not load-v6p0.php: that name changes with every release of the library.
		$this->assertSame( 'plugin-update-checker.php', basename( Kunaki_Updater::LIBRARY ) );

		// The two classes the plugin builds live in a namespace named after the
		// exact version (v6p0 for 6.0), as the loader file is.
		$namespace = '\\YahnisElsts\\PluginUpdateChecker\\' . $this->installed_version() . '\\Vcs\\';
		$this->assertSame( $namespace . 'GitHubApi', Kunaki_Updater::API );
		$this->assertSame( $namespace . 'PluginUpdateChecker', Kunaki_Updater::CHECKER );
		$this->assertTrue( class_exists( Kunaki_Updater::API ) );
		$this->assertTrue( class_exists( Kunaki_Updater::CHECKER ) );

		$pinned = array_slice( explode( '.', $this->pinned_version() ), 0, 2 );
		$this->assertSame( 'v' . implode( 'p', $pinned ), $this->installed_version(), 'composer.json pins another version than the one installed.' );
	}

	public function test_the_installed_library_has_what_the_updater_calls() {
		$api = Kunaki_Updater::API;
		$this->assertTrue( method_exists( $api, 'enableReleaseAssets' ) );
		$this->assertTrue( method_exists( $api, 'setStrategyFilterName' ) );
		$this->assertTrue( defined( $api . '::REQUIRE_RELEASE_ASSETS' ) );
		$this->assertSame( 'latest_release', constant( $api . '::STRATEGY_LATEST_RELEASE' ) );

		// Built by hand, not by the library's factory, so what the two
		// constructors take matters here.
		$this->assertSame( array( 'repositoryUrl' ), array_slice( $this->constructor_parameters( $api ), 0, 1 ) );
		$this->assertSame( array( 'api', 'pluginFile', 'slug' ), array_slice( $this->constructor_parameters( Kunaki_Updater::CHECKER ), 0, 3 ) );
	}

	public function test_the_installed_library_uses_the_names_the_updater_relies_on() {
		// The library works these names out from the slug. Asked here without
		// building a checker, which would need WordPress.
		$checker       = ( new \ReflectionClass( Kunaki_Updater::CHECKER ) )->newInstanceWithoutConstructor();
		$checker->slug = Kunaki_Updater::SLUG;
		$this->assertSame( Kunaki_Updater::STRATEGIES_FILTER, $checker->getUniqueName( 'vcs_update_detection_strategies' ) );
		$this->assertSame( Kunaki_Updater::MANUAL_CHECK_ERRORS, $checker->getUniqueName( 'manual_check_errors' ) );

		// And that it still asks for them by those names, and still records
		// that error when it finds nothing it may offer.
		$library = dirname( dirname( __DIR__, 2 ) . '/' . Kunaki_Updater::LIBRARY ) . '/Puc/' . $this->installed_version();
		$checker = (string) file_get_contents( $library . '/Vcs/PluginUpdateChecker.php' );
		$this->assertStringContainsString( "setStrategyFilterName(\$this->getUniqueName('vcs_update_detection_strategies'))", $checker );
		$this->assertStringContainsString( "'" . Kunaki_Updater::NO_UPDATE_SOURCE . "'", $checker );
		$this->assertStringContainsString( "getUniqueName('manual_check_errors')", (string) file_get_contents( $library . '/Plugin/Ui.php' ) );
	}

	// ── Helpers ────────────────────────────────────────────────────────

	private function start() {
		return UpdaterWithStandIns::init( self::PLUGIN_FILE );
	}

	/** What the library records when it finds no release, tag or branch to offer. */
	private function found_nothing() {
		return array(
			'error'        => new \WP_Error( 'puc-no-update-source', 'Could not retrieve version information from the repository. This usually means that the update checker either can\'t connect to the repository or it\'s configured incorrectly.' ),
			'httpResponse' => null,
			'url'          => null,
		);
	}

	private function pinned_version() {
		$composer = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/composer.json' ), true );
		return (string) ( $composer['require']['yahnis-elsts/plugin-update-checker'] ?? '' );
	}

	/** The installed library's version as it appears in its file and class names, such as v6p0. */
	private function installed_version() {
		$loaders = glob( dirname( dirname( __DIR__, 2 ) . '/' . Kunaki_Updater::LIBRARY ) . '/load-v*.php' );
		$this->assertCount( 1, $loaders );

		return substr( basename( $loaders[0], '.php' ), strlen( 'load-' ) );
	}

	private function constructor_parameters( $class ) {
		$names = array();
		foreach ( ( new \ReflectionMethod( $class, '__construct' ) )->getParameters() as $parameter ) {
			$names[] = $parameter->getName();
		}
		return $names;
	}
}

/**
 * Kunaki_Updater as a store runs it, except that loading the library hands
 * back the two stand-ins below.
 */
class UpdaterWithStandIns extends Kunaki_Updater {

	/** @var string[] The plugin files the library was looked for beside. */
	public static $looked_beside = array();

	/** @var string|null What to turn the library down with, as the real load_library() does one with a part missing. */
	public static $turns_down = null;

	public static function load_library( $plugin_file ) {
		self::$looked_beside[] = $plugin_file;

		if ( null !== self::$turns_down ) {
			throw new \RuntimeException( self::$turns_down );
		}

		return array( FakeVcsApi::class, FakeUpdateChecker::class );
	}
}

/** Stands in for the library's GitHub API class, with the same constants. */
class FakeVcsApi {

	const PREFER_RELEASE_ASSETS   = 1;
	const REQUIRE_RELEASE_ASSETS  = 2;
	const STRATEGY_LATEST_RELEASE = 'latest_release';

	/** @var string|null Where to throw: 'construct', 'assets' or 'filter name'. */
	public static $fails_at = null;

	/** @var FakeVcsApi[] */
	public static $built = array();

	/** @var string */
	public $repository;

	/** @var array[] */
	public $asset_settings = array();

	/** @var string|null */
	public $strategy_filter = null;

	public function __construct( $repository_url ) {
		$this->fail_at( 'construct' );
		$this->repository = $repository_url;
		self::$built[]    = $this;
	}

	public function enableReleaseAssets( $name_regex = null, $preference = self::PREFER_RELEASE_ASSETS ) {
		$this->fail_at( 'assets' );
		$this->asset_settings[] = array( $name_regex, $preference );
	}

	public function setStrategyFilterName( $name ) {
		$this->fail_at( 'filter name' );
		$this->strategy_filter = $name;
	}

	private function fail_at( $step ) {
		if ( $step === self::$fails_at ) {
			throw new \Error( 'library <b>blew up</b>' );
		}
	}
}

/** Stands in for the library's update checker. */
class FakeUpdateChecker {

	/** @var bool Whether to throw part-way through being built. */
	public static $fails = false;

	/** @var array[] What each one was built with, and how its API was limited at that moment. */
	public static $built = array();

	public function __construct( $api, $plugin_file, $slug ) {
		self::$built[] = array(
			'api'             => $api,
			'plugin_file'     => $plugin_file,
			'slug'            => $slug,
			'asset_settings'  => $api->asset_settings,
			'strategy_filter' => $api->strategy_filter,
			'filter_added'    => has_filter( Kunaki_Updater::STRATEGIES_FILTER ),
		);

		if ( self::$fails ) {
			throw new \Error( 'checker blew up part-way' );
		}
	}
}
