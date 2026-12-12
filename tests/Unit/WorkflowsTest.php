<?php

namespace Kunaki\Tests\Unit;

/**
 * The GitHub workflows (.github/workflows/): ci.yml and release.yml today,
 * and any that is added.
 *
 * release.yml runs only when a tag is pushed, with a token that may write to
 * the repository, and what it builds is offered to every store as an update.
 * A pull request never runs it. So what it runs, what its token can reach and
 * what it packs are checked here, where a mistake costs nothing.
 */
class WorkflowsTest extends KunakiTestCase {

	use BuildsPluginFolders;
	use ReadsWorkflows;

	protected function tear_down() {
		$this->delete_builds();
		parent::tear_down();
	}

	// ── What the workflows run ─────────────────────────────────────────

	/**
	 * @dataProvider provide_workflows
	 */
	public function test_every_action_is_pinned_to_a_commit_with_its_release_beside_it( $file ) {
		$used = $this->actions_used( $file );

		$this->assertNotEmpty( $used, $file . ' uses no action, or no longer names them on "uses:" lines.' );
		foreach ( $used as $action ) {
			// A tag such as @v5 can be moved to other code. A commit can't.
			$this->assertMatchesRegularExpression(
				'/^[\w.-]+\/[\w.\/-]+@[0-9a-f]{40} # v?\d+\.\d+\.\d+$/',
				$action,
				$file . ' has to pin this action to a full commit ID, with the release that commit is in a comment.'
			);
		}
	}

	/**
	 * Every workflow in the folder, not the two there are today: one that is
	 * added later is held to the same rules without being named here.
	 */
	public function provide_workflows() {
		$workflows = array();
		foreach ( $this->workflow_files() as $file ) {
			$workflows[ $file ] = array( $file );
		}

		return $workflows;
	}

	public function test_a_release_runs_only_commits_that_ci_runs_too() {
		// A wrong commit in ci.yml fails the pull request that brings it. One
		// in release.yml alone would first run at a release, with the token
		// that can write.
		$ci      = $this->commits_by_action( 'ci.yml' );
		$release = $this->commits_by_action( 'release.yml' );

		$this->assertNotEmpty( $release );
		foreach ( $release as $action => $commits ) {
			$this->assertArrayHasKey( $action, $ci, 'ci.yml does not use ' . $action . ', so a pull request never runs it.' );
			$this->assertSame( $ci[ $action ], $commits, $action . ' is not at the same commit in both workflows.' );
		}
		foreach ( $ci as $action => $commits ) {
			$this->assertCount( 1, $commits, $action . ' is pinned to more than one commit in ci.yml.' );
		}
	}

	// ── What their tokens can reach ────────────────────────────────────

	public function test_ci_jobs_are_given_a_token_that_can_only_read() {
		$ci = $this->workflow( 'ci.yml' );

		// For every job, and nothing but reading the repository.
		$this->assertSame( 1, preg_match( '/^permissions:\n  contents: read\n(?! )/m', $ci ) );
		// The only block: one inside a job would replace it for that job.
		$this->assertSame( 1, substr_count( $ci, 'permissions:' ) );
	}

	/**
	 * @dataProvider provide_workflows
	 */
	public function test_only_the_release_is_given_a_token_that_can_write( $file ) {
		$workflow = $this->workflow( $file );

		// Said in the workflow, not left to the repository's setting. One
		// block, at the top, so that it holds for every job.
		$this->assertSame( 1, substr_count( $workflow, 'permissions:' ), $file . ' has to say once, at the top, what its token may do.' );
		$this->assertSame(
			1,
			preg_match( '/^permissions:\n((?:  \S.*\n)+)(?! )/m', $workflow, $match ),
			$file . ' has to list what its token may do, one permission to a line under "permissions:".'
		);
		$granted = array_map( 'trim', explode( "\n", trim( $match[1] ) ) );

		if ( 'release.yml' === $file ) {
			// It publishes the release, and that is all it may do.
			$this->assertSame( array( 'contents: write' ), $granted );
			return;
		}
		foreach ( $granted as $permission ) {
			$this->assertMatchesRegularExpression( '/^[a-z-]+: (read|none)$/', $permission, $file . ' is not the release, so its token may not write.' );
		}
	}

	public function test_the_release_checkout_does_not_keep_the_token_that_can_write() {
		$release = $this->workflow( 'release.yml' );

		$this->assertSame(
			1,
			preg_match( '/- uses: actions\/checkout@\S+ # \S+\n {8}with:\n(?: {10}#.*\n)* {10}persist-credentials: false\n/', $release ),
			'Checkout leaves the job\'s token in .git/config unless it is told not to.'
		);
		// A second checkout without the setting would put the token back.
		$this->assertSame( 1, substr_count( $release, 'uses: actions/checkout@' ) );
		// Publishing is handed the token itself, so it needs nothing left behind.
		$this->assertStringContainsString( 'GH_TOKEN: ${{ secrets.GITHUB_TOKEN }}', $release );
	}

	// ── What a release packs ───────────────────────────────────────────

	public function test_the_release_zip_leaves_out_the_specs_folder() {
		// Plans and throwaway probe scripts. They are not committed today; if
		// they ever are, they must not reach a store.
		$packed = $this->pack(
			array(
				'kunaki-woocommerce.php',
				'includes/class-kunaki-updater.php',
				'specs/a-plan.md',
				'specs/a-plan.probe.php',
				'vendor/a-library/specs/part.php',
				'tests/Unit/ATest.php',
			)
		);

		$this->assertContains( 'kunaki-woocommerce/kunaki-woocommerce.php', $packed );
		$this->assertContains( 'kunaki-woocommerce/includes/class-kunaki-updater.php', $packed );
		$this->assertSame( array(), array_values( preg_grep( '#^kunaki-woocommerce/specs(/|$)#', $packed ) ) );
		// Only the folder at the top. A library has to arrive whole, whatever
		// its folders are called: the release check compares it file by file.
		$this->assertContains( 'kunaki-woocommerce/vendor/a-library/specs/part.php', $packed );
		// And the rest of the list still applies: this ran the real command.
		$this->assertSame( array(), array_values( preg_grep( '#^kunaki-woocommerce/tests(/|$)#', $packed ) ) );
	}

	// ── That a step is run whole ───────────────────────────────────────

	public function test_a_steps_script_is_read_to_its_end_blank_lines_included() {
		// The build and publish steps are run by these tests. Read only up to
		// a blank line, whatever came after it would never be run here.
		$workflow = "    steps:\n"
			. "      - name: A step\n"
			. "        run: |\n"
			. "          one\n"
			. "\n"
			. "          if two; then\n"
			. "            three\n"
			. "          fi\n"
			. "   \n"
			. "          four\n"
			. "        env:\n"
			. "          TAG: v1\n"
			. "\n"
			. "      - name: The last step\n"
			. "        run: |\n"
			. "          five\n"
			. "\n"
			. "          six";

		$this->assertSame( "one\n\nif two; then\n  three\nfi\n   \nfour\n", $this->step_script( $workflow, 'A step' ) );
		// To the end of the file, with or without a line break there.
		$this->assertSame( "five\n\nsix", $this->step_script( $workflow, 'The last step' ) );
		$this->assertSame( "five\n\nsix\n", $this->step_script( $workflow . "\n", 'The last step' ) );
	}

	// ── Helpers ────────────────────────────────────────────────────────

	/**
	 * What follows "uses:" on each line that has one, comment included.
	 *
	 * @return string[]
	 */
	private function actions_used( $file ) {
		preg_match_all( '/^\s*(?:- )?uses:[ \t]*(.*)$/m', $this->workflow( $file ), $matches );

		return array_map( 'trim', $matches[1] );
	}

	/**
	 * The commits each action is used at.
	 *
	 * @return array<string, string[]> Action name => the distinct commits, sorted.
	 */
	private function commits_by_action( $file ) {
		$commits = array();
		foreach ( $this->actions_used( $file ) as $action ) {
			list( $name, $commit ) = array_pad( explode( '@', (string) strtok( $action, ' ' ), 2 ), 2, '' );
			$commits[ $name ][]    = $commit;
		}
		foreach ( $commits as $name => $list ) {
			$list = array_values( array_unique( $list ) );
			sort( $list );
			$commits[ $name ] = $list;
		}

		return $commits;
	}

	/**
	 * Run the release workflow's build step under bash, as GitHub does, in a
	 * folder holding the given files, and list what the ZIP it makes holds.
	 *
	 * @param string[] $files Paths to create in the folder that stands for the checkout.
	 * @return string[] The path of every entry in the ZIP.
	 */
	private function pack( array $files ) {
		$script = $this->step_script( $this->workflow( 'release.yml' ), 'Build release ZIP' );

		$work           = sys_get_temp_dir() . '/kunaki-pack-' . uniqid( '', true );
		$this->builds[] = $work;
		// "tmp" is where the step's mktemp makes its folder, so it is deleted too.
		foreach ( array( 'checkout', 'tmp', 'out' ) as $folder ) {
			mkdir( $work . '/' . $folder, 0777, true );
		}
		foreach ( $files as $file ) {
			$path = $work . '/checkout/' . $file;
			if ( ! is_dir( dirname( $path ) ) ) {
				mkdir( dirname( $path ), 0777, true );
			}
			file_put_contents( $path, "<?php\n" );
		}
		file_put_contents( $work . '/build.sh', $script );

		$command = 'cd ' . escapeshellarg( $work . '/checkout' )
			. ' && TMPDIR=' . escapeshellarg( $work . '/tmp' )
			. ' GITHUB_WORKSPACE=' . escapeshellarg( $work . '/out' )
			. ' TAG=v9.9.9 bash -e ' . escapeshellarg( $work . '/build.sh' ) . ' 2>&1';
		exec( $command, $lines, $status );
		$this->assertSame( 0, $status, implode( "\n", $lines ) );

		exec( 'unzip -Z1 ' . escapeshellarg( $work . '/out/kunaki-woocommerce-v9.9.9.zip' ) . ' 2>&1', $packed, $status );
		$this->assertSame( 0, $status, implode( "\n", $packed ) );

		return $packed;
	}
}
