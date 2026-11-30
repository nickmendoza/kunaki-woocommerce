<?php

namespace Kunaki\Tests\Unit;

use Kunaki_Updater;

/**
 * Small copies of the plugin folder, for tests that break one in some way and
 * then run PHP on it in a process of its own. Call delete_builds() in
 * tear_down().
 */
trait BuildsPluginFolders {

	/** @var string[] Folders to delete afterwards. */
	private $builds = array();

	private function root() {
		return dirname( __DIR__, 2 );
	}

	/**
	 * A plugin folder with the parts the release check and the updater look
	 * at, as the release ZIP has them: the main file, the updater, the
	 * library, and Composer's record of the library's commit.
	 *
	 * @param string|null $commit The library commit to record. Defaults to the pinned one.
	 */
	private function build( $commit = null ) {
		$build          = sys_get_temp_dir() . '/kunaki-build-' . uniqid( '', true );
		$this->builds[] = $build;

		mkdir( $build . '/includes', 0777, true );
		copy( $this->root() . '/kunaki-woocommerce.php', $build . '/kunaki-woocommerce.php' );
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
							'name' => 'yahnis-elsts/plugin-update-checker',
							'dist' => array( 'reference' => null === $commit ? $this->pinned_commit() : $commit ),
						),
					),
				)
			)
		);

		return $build;
	}

	/** The library folder inside a build. */
	private function library_in( $build ) {
		return $build . '/' . dirname( Kunaki_Updater::LIBRARY );
	}

	/**
	 * Run this checkout's Kunaki_Updater::load_library() on a build, in a
	 * process where nothing else has loaded the library. In the tests' own
	 * process Composer has, and a class can't be unloaded.
	 *
	 * @return array{0: int, 1: string} Exit status, and what was printed: the classes handed back as JSON, or the class and message of what was thrown.
	 */
	private function load_in_a_new_process( $build ) {
		$code = 'define( "ABSPATH", "/" ); require $argv[1];'
			. ' try { echo json_encode( Kunaki_Updater::load_library( $argv[2] ) ); }'
			. ' catch ( \Throwable $e ) { echo get_class( $e ), ": ", $e->getMessage(); }';

		$command = escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) . ' -- '
			. escapeshellarg( $this->root() . '/includes/class-kunaki-updater.php' ) . ' '
			. escapeshellarg( $build . '/kunaki-woocommerce.php' ) . ' 2>&1';
		exec( $command, $lines, $status );

		return array( $status, implode( "\n", $lines ) );
	}

	/** The library commit the release check is pinned to. */
	private function pinned_commit() {
		$script = (string) file_get_contents( $this->root() . '/.github/scripts/check-release-zip.php' );
		preg_match( "/^const KUNAKI_WC_LIBRARY_COMMIT = '([^']*)';$/m", $script, $match );

		return $match[1] ?? '';
	}

	private function delete_builds() {
		foreach ( $this->builds as $build ) {
			$this->delete_folder( $build );
		}
		$this->builds = array();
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
