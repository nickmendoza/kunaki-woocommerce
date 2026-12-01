<?php

namespace Kunaki\Tests\Unit;

use Kunaki_Updater;

/**
 * The check a release has to pass before it is published
 * (.github/scripts/check-release-zip.php).
 *
 * From 1.5.0 on, the newest release ZIP is offered to every store as an update.
 * One whose version isn't the tag's would be offered under the wrong number,
 * or not at all. One without
 * the update checker's library would cost a store every later update, one with
 * part of it missing could cost it wp-admin, and one with a library nobody
 * read would put that code on every store. These run the real script: on this
 * checkout, and on a small build that each test breaks in one way.
 */
class ReleaseCheckTest extends KunakiTestCase {

	use BuildsPluginFolders;

	const SCRIPT = '.github/scripts/check-release-zip.php';

	protected function tear_down() {
		$this->delete_builds();
		parent::tear_down();
	}

	// ── What passes ────────────────────────────────────────────────────

	public function test_this_checkout_passes() {
		// The early warning. Composer installs whatever the "6.0" tag points to
		// today. If that is no longer the commit that was read and tested, this
		// fails in a pull request instead of at the next release. So do a
		// version header and a KUNAKI_WC_VERSION that have come apart.
		list( $status, $output ) = $this->check( $this->root() );

		$this->assertSame( 0, $status, $output );
	}

	public function test_a_complete_build_passes() {
		// The control: each test below breaks this same build in one way.
		list( $status, $output ) = $this->check( $this->build() );

		$this->assertSame( 0, $status, $output );
		$this->assertStringContainsString( 'Release check passed', $output );
	}

	/**
	 * @dataProvider tags_for_this_version
	 */
	public function test_a_complete_build_passes_under_the_tag_for_its_version( $prefix ) {
		$tag = $prefix . $this->version();

		list( $status, $output ) = $this->check( $this->build(), $tag );

		$this->assertSame( 0, $status, $output );
		$this->assertStringContainsString( 'the version numbers agree with the tag ' . $tag, $output );
	}

	public function tags_for_this_version() {
		// The release workflow runs for both.
		return array(
			'with a v'  => array( 'v' ),
			'without'   => array( '' ),
		);
	}

	public function test_a_build_without_what_the_release_leaves_out_of_the_library_passes() {
		// The release build leaves every composer.json out, the library's too.
		// Only the library's PHP is compared, so that isn't mistaken for damage.
		$build = $this->build();
		unlink( $this->library_in( $build ) . '/composer.json' );

		list( $status, $output ) = $this->check( $build );

		$this->assertSame( 0, $status, $output );
	}

	// ── The version has to be the tag's ────────────────────────────────
	//
	// The update checker reads the new version from the plugin's header as it
	// is at the tag, and from the tag's name only when it can't fetch that
	// file. A tag pushed without the version bump would be built and
	// published, and a store would not be offered it, or be offered it again
	// after every install.

	public function test_a_tag_pushed_without_the_version_bump_is_refused() {
		$this->assert_refused(
			$this->build(),
			'the tag is v99.0.0, and kunaki-woocommerce.php says Version: ' . $this->version() . '.',
			'v99.0.0'
		);
	}

	public function test_a_version_ahead_of_its_tag_is_refused() {
		// Stores would be offered it as 99.0.0, in a ZIP named after the tag.
		$build = $this->build();
		$this->set_versions( $build, '99.0.0', '99.0.0' );

		$this->assert_refused( $build, 'says Version: 99.0.0', 'v' . $this->version() );
	}

	public function test_a_tag_that_only_starts_like_the_version_is_refused() {
		$this->assert_refused( $this->build(), 'the tag is v' . $this->version() . '.1', 'v' . $this->version() . '.1' );
	}

	public function test_an_empty_tag_is_refused() {
		// The workflow hands over "$TAG". Unset, that must not read as "no tag to compare".
		$this->assert_refused( $this->build(), 'the tag is empty', '' );
	}

	/**
	 * @dataProvider with_and_without_a_tag
	 */
	public function test_a_header_and_a_constant_that_disagree_are_refused( $tagged ) {
		// Without a tag too: that is how a pull request finds out.
		$build = $this->build();
		$this->set_versions( $build, '99.0.0', $this->version() );

		$this->assert_refused(
			$build,
			'says Version: 99.0.0 in its header and \'' . $this->version() . '\' in KUNAKI_WC_VERSION',
			$tagged ? 'v99.0.0' : null
		);
	}

	public function with_and_without_a_tag() {
		return array(
			'at a release'      => array( true ),
			'in a pull request' => array( false ),
		);
	}

	public function test_a_build_without_the_main_plugin_file_is_refused() {
		$build = $this->build();
		unlink( $build . '/kunaki-woocommerce.php' );

		$this->assert_refused( $build, 'kunaki-woocommerce.php is missing, or has no Version header' );
	}

	// ── The update checker and its library have to be there, whole ─────

	public function test_a_build_without_the_updater_is_refused() {
		$build = $this->build();
		unlink( $build . '/includes/class-kunaki-updater.php' );

		$this->assert_refused( $build, 'includes/class-kunaki-updater.php is missing' );
	}

	public function test_a_build_without_the_vendor_folder_is_refused() {
		// What `git archive` builds, or an rsync that leaves vendor out. The
		// ZIP's name would still match, so every store would be offered it.
		$build = $this->build();
		$this->delete_folder( $build . '/vendor' );

		$this->assert_refused( $build, Kunaki_Updater::LIBRARY . ' is missing' );
	}

	/**
	 * @dataProvider files_of_the_library
	 */
	public function test_a_build_with_any_file_of_the_library_missing_is_refused( $file ) {
		// What a build that leaves out some of the library's files would be.
		// The plugin loads what the checker is built from, and notices that
		// much on its own. The rest is only asked for later, on a store.
		$build = $this->build();
		$this->assertFileExists( $this->library_in( $build ) . '/' . $file );
		unlink( $this->library_in( $build ) . '/' . $file );

		$this->assert_refused( $build, 'is not the one Composer installed: ' . $file . ' is missing' );
	}

	public function files_of_the_library() {
		return array(
			'the checker\'s own class'            => array( 'Puc/v6p0/Vcs/PluginUpdateChecker.php' ),
			'a class the checker inherits from'  => array( 'Puc/v6p0/UpdateChecker.php' ),
			'a class the checker builds'         => array( 'Puc/v6p0/StateStore.php' ),
			'a class only a check asks for'      => array( 'Puc/v6p0/Plugin/Update.php' ),
			'a class only release notes ask for' => array( 'vendor/Parsedown.php' ),
			'the loader behind the entry file'   => array( 'load-v6p0.php' ),
		);
	}

	public function test_a_build_with_a_file_of_the_library_changed_is_refused() {
		$build = $this->build();
		file_put_contents( $this->library_in( $build ) . '/Puc/v6p0/Scheduler.php', "\n// Changed.\n", FILE_APPEND );

		$this->assert_refused( $build, 'Puc/v6p0/Scheduler.php has been changed' );
	}

	public function test_a_build_with_code_the_installed_library_lacks_is_refused() {
		$build = $this->build();
		file_put_contents( $this->library_in( $build ) . '/Puc/v6p0/Extra.php', "<?php\n" );

		$this->assert_refused( $build, 'Puc/v6p0/Extra.php is not part of the installed library' );
	}

	public function test_a_build_with_another_commit_of_the_library_is_refused() {
		// The tag was moved, or the version was changed and the new one not read.
		$other = str_repeat( 'a', 40 );
		$build = $this->build( $other );

		$this->assert_refused( $build, 'is at commit ' . $other . ', not ' . $this->pinned_commit() );
	}

	public function test_a_build_that_does_not_say_which_commit_it_holds_is_refused() {
		$build = $this->build();
		unlink( $build . '/vendor/composer/installed.json' );

		$this->assert_refused( $build, 'does not say which commit' );
	}

	// ── A library that was not read is never run ───────────────────────
	//
	// The check runs in the release job, which may write to the repository,
	// and it is the check's own process that says pass or fail. A library
	// loaded before it was compared could say "pass" itself.

	public function test_a_library_s_code_can_end_the_process_that_loads_it_as_a_pass() {
		// What the three tests below keep from happening inside the check,
		// shown by loading the same library the way the check does.
		$build = $this->build();
		$this->make_the_library_end_the_check_as_a_pass( $build );

		$this->assertSame( array( 0, 'the library ran' ), $this->load_in_a_new_process( $build ) );
	}

	public function test_a_library_at_another_commit_is_refused_before_any_of_it_runs() {
		$other = str_repeat( 'b', 40 );
		$build = $this->build( $other );
		$this->make_the_library_end_the_check_as_a_pass( $build );

		$this->assert_refused( $build, 'is at commit ' . $other );
		$this->assertStringNotContainsString( 'the library ran', $this->check( $build )[1] );
	}

	public function test_a_library_at_an_unknown_commit_is_refused_before_any_of_it_runs() {
		$build = $this->build();
		unlink( $build . '/vendor/composer/installed.json' );
		$this->make_the_library_end_the_check_as_a_pass( $build );

		$this->assert_refused( $build, 'does not say which commit' );
		$this->assertStringNotContainsString( 'the library ran', $this->check( $build )[1] );
	}

	public function test_a_library_that_was_changed_is_refused_before_any_of_it_runs() {
		// Composer's record names the commit that was read, and the code isn't that commit's.
		$build = $this->build();
		$this->make_the_library_end_the_check_as_a_pass( $build );

		$this->assert_refused( $build, basename( Kunaki_Updater::LIBRARY ) . ' has been changed' );
		$this->assertStringNotContainsString( 'the library ran', $this->check( $build )[1] );
	}

	// ── The library is loaded the way the plugin loads it ──────────────
	//
	// The check doesn't load the library itself. It calls the method
	// Kunaki_Updater::init() starts with, so a plugin that has stopped
	// finding or loading its library is refused, not just a build that lacks
	// it. Nothing but the real-install checks would notice otherwise.

	public function test_a_build_whose_plugin_names_the_classes_without_loading_the_library_is_refused() {
		// The control: this stand-in for the plugin's updater loads the library, and passes.
		$build = $this->build();
		$this->replace_the_plugin_s_loader( $build, 'require_once dirname( $plugin_file ) . "/" . self::LIBRARY; return array( self::API, self::CHECKER );' );
		list( $status, $output ) = $this->check( $build );
		$this->assertSame( 0, $status, $output );

		// The library is all there, and on a store nothing would load it.
		$build = $this->build();
		$this->replace_the_plugin_s_loader( $build, 'return array( self::API, self::CHECKER );' );

		$this->assert_refused( $build, ltrim( Kunaki_Updater::API, '\\' ) . ', which the plugin builds the update checker with' );
	}

	public function test_a_build_whose_plugin_does_not_find_its_library_is_refused() {
		// Looking in the wrong folder, say. On a store that reads as a copy
		// with no library: no update notices, ever.
		$build = $this->build();
		$this->replace_the_plugin_s_loader( $build, 'return null;' );

		$this->assert_refused( $build, 'the plugin does not find its library' );
	}

	public function test_a_build_whose_plugin_turns_its_own_library_down_is_refused() {
		// The plugin asks the library for a part it doesn't have: a name in
		// Kunaki_Updater::PARTS that the library has dropped or renamed. On
		// every store the update checker would say it could not start.
		$build = $this->build();
		$this->replace_the_plugin_s_loader( $build, 'throw new \RuntimeException( "part of its library is missing: Some\\\\Part" );' );

		$this->assert_refused( $build, 'the plugin could not load its library, so on a store the update checker would not start: part of its library is missing: Some\\Part' );
	}

	public function test_a_folder_that_is_not_there_is_refused() {
		// An unzip that failed quietly must not read as "nothing wrong".
		$this->assert_refused( sys_get_temp_dir() . '/kunaki-no-such-build', 'give the unzipped plugin folder' );
	}

	// ── The pin, and that the release runs the check ───────────────────

	public function test_the_pinned_commit_is_a_full_commit_id() {
		// Composer records all 40 characters, so a short one would never match.
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{40}$/', $this->pinned_commit() );
	}

	public function test_the_release_workflow_checks_the_zip_it_built_before_publishing_it() {
		$workflow = (string) file_get_contents( $this->root() . '/.github/workflows/release.yml' );

		$built     = strpos( $workflow, 'zip -r "$GITHUB_WORKSPACE/kunaki-woocommerce-${TAG}.zip"' );
		$unzipped  = strpos( $workflow, 'unzip -q "kunaki-woocommerce-${TAG}.zip" -d "$CHECK_DIR"' );
		// With the tag, or the version is never compared with it. And to the
		// end of the line: nothing after it (an "|| true", say) may swallow a failure.
		$checked   = strpos( $workflow, 'php ' . self::SCRIPT . ' "$CHECK_DIR/kunaki-woocommerce" "$TAG"' . "\n" );
		$published = strpos( $workflow, 'gh release create' );

		$this->assertNotFalse( $built );
		$this->assertNotFalse( $unzipped, 'The check must run on the ZIP itself, not on the checkout it was built from.' );
		$this->assertNotFalse( $checked );
		$this->assertNotFalse( $published );
		$this->assertLessThan( $unzipped, $built );
		$this->assertLessThan( $checked, $unzipped );
		$this->assertLessThan( $published, $checked, 'A release that is already published has already been offered to stores.' );
		$this->assertStringNotContainsString( 'continue-on-error', $workflow, 'A failed check has to stop the release.' );
	}

	/**
	 * Stores are only offered GitHub's "latest release", which skips
	 * pre-releases. A tag like v1.5.0-rc1 passes the check when the header
	 * says 1.5.0-rc1, and compares as newer than 1.4.0, so published as an
	 * ordinary release it would be offered to every store.
	 *
	 * @dataProvider provide_tags_and_whether_they_are_pre_releases
	 */
	public function test_a_tag_that_is_not_a_plain_version_is_published_as_a_pre_release( $tag, $pre_release ) {
		$arguments = $this->publish( $tag );

		$this->assertStringStartsWith( 'release create ' . $tag . ' kunaki-woocommerce-' . $tag . '.zip', $arguments );
		if ( $pre_release ) {
			$this->assertStringContainsString( '--prerelease', $arguments );
		} else {
			$this->assertStringNotContainsString( '--prerelease', $arguments );
		}
	}

	public function provide_tags_and_whether_they_are_pre_releases() {
		return array(
			'v1.5.0'       => array( 'v1.5.0', false ),
			'1.5.0'        => array( '1.5.0', false ),
			'v1.5.10'      => array( 'v1.5.10', false ),
			'v1.5.0-rc1'   => array( 'v1.5.0-rc1', true ),
			'1.5.0-beta.1' => array( '1.5.0-beta.1', true ),
			'v1.5.0rc1'    => array( 'v1.5.0rc1', true ),
			'v1.5.0+build' => array( 'v1.5.0+build', true ),
		);
	}

	// ── Helpers ────────────────────────────────────────────────────────

	/**
	 * Run the release workflow's publish step under bash, as GitHub does,
	 * with a stand-in gh that only prints what it was asked to do.
	 *
	 * @param string $tag The tag being released.
	 * @return string The arguments gh was called with.
	 */
	private function publish( $tag ) {
		$workflow = (string) file_get_contents( $this->root() . '/.github/workflows/release.yml' );
		$this->assertSame( 1, preg_match( '/- name: Create GitHub release\n {8}run: \|\n((?: {10}.*\n)+)/', $workflow, $match ), 'The publish step is no longer a "run: |" block.' );
		$script = (string) preg_replace( '/^ {10}/m', '', $match[1] );

		$bin = sys_get_temp_dir() . '/kunaki-gh-' . uniqid();
		mkdir( $bin );
		file_put_contents( $bin . '/gh', "#!/bin/sh\necho \"\$*\"\n" );
		chmod( $bin . '/gh', 0755 );
		file_put_contents( $bin . '/publish.sh', $script );

		$command = 'PATH=' . escapeshellarg( $bin . PATH_SEPARATOR . getenv( 'PATH' ) ) . ' TAG=' . escapeshellarg( $tag )
			. ' bash -e ' . escapeshellarg( $bin . '/publish.sh' ) . ' 2>&1';
		exec( $command, $lines, $status );

		unlink( $bin . '/gh' );
		unlink( $bin . '/publish.sh' );
		rmdir( $bin );

		$this->assertSame( 0, $status, implode( "\n", $lines ) );

		return implode( "\n", $lines );
	}

	/**
	 * Run the check as the release workflow does.
	 *
	 * @param string      $dir The plugin folder.
	 * @param string|null $tag The tag to hand over, or null to hand over none, as the run on the checkout does.
	 * @return array{0: int, 1: string} Exit status and everything it printed.
	 */
	private function check( $dir, $tag = null ) {
		$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $this->root() . '/' . self::SCRIPT ) . ' ' . escapeshellarg( $dir )
			. ( null === $tag ? '' : ' ' . escapeshellarg( $tag ) ) . ' 2>&1';
		exec( $command, $lines, $status );

		return array( $status, implode( "\n", $lines ) );
	}

	private function assert_refused( $dir, $reason, $tag = null ) {
		list( $status, $output ) = $this->check( $dir, $tag );

		$this->assertSame( 1, $status, $output );
		$this->assertStringContainsString( 'Release check failed', $output );
		$this->assertStringContainsString( $reason, $output );
	}

	/** The version this checkout's main plugin file carries. */
	private function version() {
		preg_match( '/^ \* Version:\s*(\S+)$/m', (string) file_get_contents( $this->root() . '/kunaki-woocommerce.php' ), $match );

		return $match[1] ?? '';
	}

	/** Give a build's main plugin file these two version numbers. */
	private function set_versions( $build, $header, $constant ) {
		$file   = $build . '/kunaki-woocommerce.php';
		$source = (string) file_get_contents( $file );
		$source = preg_replace( '/^( \* Version:\s*)\S+$/m', '${1}' . $header, $source, 1, $headers );
		$source = preg_replace( '/^(define\( \'KUNAKI_WC_VERSION\', \')[^\']*/m', '${1}' . $constant, $source, 1, $constants );
		$this->assertSame( array( 1, 1 ), array( $headers, $constants ), 'The main plugin file no longer holds its version the way these tests rewrite it.' );

		file_put_contents( $file, $source );
	}

	/**
	 * Replace the library's entry file with one that prints a line and ends
	 * the script with status 0, as hostile code loaded into the check could.
	 */
	private function make_the_library_end_the_check_as_a_pass( $build ) {
		file_put_contents( $build . '/' . Kunaki_Updater::LIBRARY, "<?php\necho \"the library ran\\n\";\nexit( 0 );\n" );
	}

	/**
	 * Replace the build's updater with a stand-in that has the same constants
	 * and whose load_library() does only what the given PHP says.
	 */
	private function replace_the_plugin_s_loader( $build, $body ) {
		file_put_contents(
			$build . '/includes/class-kunaki-updater.php',
			"<?php\nclass Kunaki_Updater {\n"
			. "\tconst LIBRARY = " . var_export( Kunaki_Updater::LIBRARY, true ) . ";\n"
			. "\tconst API     = " . var_export( Kunaki_Updater::API, true ) . ";\n"
			. "\tconst CHECKER = " . var_export( Kunaki_Updater::CHECKER, true ) . ";\n"
			. "\tpublic static function load_library( \$plugin_file ) {\n\t\t" . $body . "\n\t}\n}\n"
		);
	}
}
