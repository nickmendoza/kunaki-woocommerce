<?php

namespace Kunaki\Tests\Unit;

/**
 * Reading the GitHub workflows (.github/workflows/) as text, for the tests
 * that check what they run and that run a step of theirs.
 */
trait ReadsWorkflows {

	/**
	 * Every workflow GitHub would run: each .yml and .yaml file in the folder.
	 *
	 * @return string[] File names, sorted.
	 */
	private function workflow_files() {
		$folder = dirname( __DIR__, 2 ) . '/.github/workflows';
		$files  = array_merge( glob( $folder . '/*.yml' ) ?: array(), glob( $folder . '/*.yaml' ) ?: array() );
		$files  = array_map( 'basename', $files );
		sort( $files );

		return $files;
	}

	private function workflow( $file ) {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/.github/workflows/' . $file );
	}

	/**
	 * The script of a step written as a "run: |" block, as bash is given it.
	 *
	 * All of it. A blank line is part of the block, and so is everything
	 * after it: a test that ran the script only up to its first blank line
	 * would pass whatever the rest did.
	 *
	 * @param string $workflow The workflow's text.
	 * @param string $step     The step's name.
	 * @return string
	 */
	private function step_script( $workflow, $step ) {
		// A line of the block, or a blank one. The block ends at the first
		// line that is neither, such as the step's "env:".
		$found = preg_match(
			'/- name: ' . preg_quote( $step, '/' ) . '\n {8}run: \|\n((?: {10}.*(?:\n|\z)|[ \t]*\n)+)/',
			$workflow,
			$match
		);
		$this->assertSame( 1, $found, 'The "' . $step . '" step is no longer a "run: |" block.' );

		return (string) preg_replace( '/^ {10}/m', '', $match[1] );
	}
}
