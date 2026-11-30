<?php

namespace Kunaki\Tests\Unit;

use Kunaki_Updater;

/**
 * The check a release has to pass before it is published
 * (.github/scripts/check-release-zip.php).
 *
 * From 1.5.0 on, the newest release ZIP is offered to every store as an update.
 * One without the update checker's library would cost a store every later
 * update, and one with a library nobody read would put that code on every
 * store. These run the real script: on this checkout, and on a small build
 * that each test breaks in one way.
 */
class ReleaseCheckTest extends KunakiTestCase {

	const SCRIPT = '.github/scripts/check-release-zip.php';

	const PACKAGE = 'yahnis-elsts/plugin-update-checker';

	/** @var string[] Folders to delete afterwards. */
	private $builds = array();

	protected function tear_down() {
		foreach ( $this->builds as $build ) {
			$this->delete_folder( $build );
		}
		$this->builds = array();
		parent::tear_down();
	}

	// ── What passes ────────────────────────────────────────────────────

	public function test_this_checkout_passes() {
		// The early warning. Composer installs whatever the "6.0" tag points to
		// today. If that is no longer the commit that was read and tested, this
		// fails in a pull request instead of at the next release.
		list( $status, $output ) = $this->check( $this->root() );

		$this->assertSame( 0, $status, $output );
	}

	public function test_a_complete_build_passes() {
		// The control: each test below breaks this same build in one way.
		list( $status, $output ) = $this->check( $this->build() );

		$this->assertSame( 0, $status, $output );
		$this->assertStringContainsString( 'Release check passed', $output );
	}

	// ── What is refused ────────────────────────────────────────────────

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

	public function test_a_build_whose_library_lacks_the_classes_the_plugin_builds_is_refused() {
		// A library of another version, say: its entry file loads, and the two
		// classes the plugin builds the checker with aren't there.
		$build = $this->build();
		file_put_contents( $build . '/' . Kunaki_Updater::LIBRARY, "<?php\n" );

		$this->assert_refused( $build, ltrim( Kunaki_Updater::API, '\\' ) . ', which the plugin builds the update checker with' );
	}

	public function test_a_build_without_the_checker_class_is_refused() {
		// The other of the two classes: the API class alone loading isn't enough.
		$file  = substr( ( new \ReflectionClass( Kunaki_Updater::CHECKER ) )->getFileName(), strlen( $this->root() ) );
		$build = $this->build();
		unlink( $build . $file );

		$this->assert_refused( $build, ltrim( Kunaki_Updater::CHECKER, '\\' ) . ', which the plugin builds the update checker with' );
	}

	public function test_a_build_with_part_of_the_library_missing_is_refused() {
		// What a build that leaves out some of the library's files would be.
		// On a store that stops the update checker, or on older PHP the site.
		$parent = ( new \ReflectionClass( Kunaki_Updater::API ) )->getParentClass();
		$file   = substr( $parent->getFileName(), strlen( $this->root() ) );
		$build  = $this->build();
		unlink( $build . $file );

		$this->assert_refused( $build, 'part of the library is missing from the vendor folder' );
		$this->assert_refused( $build, $parent->getShortName() );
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
	// loaded before its commit was compared could say "pass" itself.

	public function test_a_library_at_another_commit_is_refused_before_any_of_it_runs() {
		// What a library's code can do once it is loaded, shown on the commit
		// that was read: it ends the check as a pass.
		$read = $this->build();
		$this->make_the_library_end_the_check_as_a_pass( $read );
		list( $status, $output ) = $this->check( $read );
		$this->assertSame( 0, $status, $output );
		$this->assertStringContainsString( 'the library ran', $output );

		// The same library at any other commit doesn't get that far.
		$other  = str_repeat( 'b', 40 );
		$unread = $this->build( $other );
		$this->make_the_library_end_the_check_as_a_pass( $unread );

		$this->assert_refused( $unread, 'is at commit ' . $other );
		$this->assertStringNotContainsString( 'the library ran', $this->check( $unread )[1] );
	}

	public function test_a_library_at_an_unknown_commit_is_refused_before_any_of_it_runs() {
		$build = $this->build();
		unlink( $build . '/vendor/composer/installed.json' );
		$this->make_the_library_end_the_check_as_a_pass( $build );

		$this->assert_refused( $build, 'does not say which commit' );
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
		// To the end of the line: nothing after it (an "|| true", say) may swallow a failure.
		$checked   = strpos( $workflow, 'php ' . self::SCRIPT . ' "$CHECK_DIR/kunaki-woocommerce"' . "\n" );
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

	// ── Helpers ────────────────────────────────────────────────────────

	private function root() {
		return dirname( __DIR__, 2 );
	}

	/**
	 * Run the check as the release workflow does.
	 *
	 * @return array{0: int, 1: string} Exit status and everything it printed.
	 */
	private function check( $dir ) {
		$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $this->root() . '/' . self::SCRIPT ) . ' ' . escapeshellarg( $dir ) . ' 2>&1';
		exec( $command, $lines, $status );

		return array( $status, implode( "\n", $lines ) );
	}

	private function assert_refused( $dir, $reason ) {
		list( $status, $output ) = $this->check( $dir );

		$this->assertSame( 1, $status, $output );
		$this->assertStringContainsString( 'Release check failed', $output );
		$this->assertStringContainsString( $reason, $output );
	}

	/**
	 * A plugin folder with the parts the check looks at, as the release ZIP
	 * has them: the updater, the library, and Composer's record of the commit.
	 *
	 * @param string|null $commit The library commit to record. Defaults to the pinned one.
	 */
	private function build( $commit = null ) {
		$build = sys_get_temp_dir() . '/kunaki-release-check-' . uniqid( '', true );
		$this->builds[] = $build;

		mkdir( $build . '/includes', 0777, true );
		copy( $this->root() . '/includes/class-kunaki-updater.php', $build . '/includes/class-kunaki-updater.php' );

		$library = dirname( Kunaki_Updater::LIBRARY );
		$this->copy_folder( $this->root() . '/' . $library, $build . '/' . $library );

		mkdir( $build . '/vendor/composer', 0777, true );
		file_put_contents(
			$build . '/vendor/composer/installed.json',
			json_encode(
				array(
					'packages' => array(
						array(
							'name' => self::PACKAGE,
							'dist' => array( 'reference' => null === $commit ? $this->pinned_commit() : $commit ),
						),
					),
				)
			)
		);

		return $build;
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

	private function pinned_commit() {
		$script = (string) file_get_contents( $this->root() . '/' . self::SCRIPT );
		preg_match( "/^const KUNAKI_WC_LIBRARY_COMMIT = '([^']*)';$/m", $script, $match );

		return $match[1] ?? '';
	}

	private function copy_folder( $from, $to ) {
		mkdir( $to, 0777, true );
		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $from, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ( $files as $file ) {
			$target = $to . '/' . $files->getSubPathname();
			if ( $file->isDir() ) {
				mkdir( $target );
			} else {
				copy( $file->getPathname(), $target );
			}
		}
	}

	private function delete_folder( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $files as $file ) {
			// A link is removed, never followed.
			if ( $file->isDir() && ! $file->isLink() ) {
				rmdir( $file->getPathname() );
			} else {
				unlink( $file->getPathname() );
			}
		}
		rmdir( $dir );
	}
}
