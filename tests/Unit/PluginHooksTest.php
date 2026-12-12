<?php

namespace Kunaki\Tests\Unit;

/**
 * The activation and deactivation hooks record the gap the catch-up scan
 * looks at. Without those two calls the scan never runs, and nothing says so.
 *
 * No unit test can load kunaki-woocommerce.php: it declares functions and
 * constants the test bootstrap already has. The real-install checks cover the
 * hooks, but CI doesn't run those, so only a source check can catch this here.
 */
class PluginHooksTest extends KunakiTestCase {

	public function test_activation_closes_the_inactive_window() {
		$this->assertContains( 'Kunaki_Catch_Up::mark_activated();', $this->statements( 'register_activation_hook' ) );
	}

	public function test_deactivation_records_its_start_before_anything_else() {
		// First, so nothing else in the hook can stop the start of the gap
		// being recorded.
		$statements = $this->statements( 'register_deactivation_hook' );

		$this->assertSame( 'Kunaki_Catch_Up::mark_deactivated();', $statements[0] );
	}

	public function test_the_class_is_loaded_before_the_hooks_that_call_it() {
		// The hooks run without WooCommerce and without the plugin's other
		// classes being loaded, so the main file has to load this one itself.
		$source  = $this->source();
		$require = strpos( $source, "require_once __DIR__ . '/includes/class-kunaki-catch-up.php';" );

		$this->assertNotFalse( $require );
		$this->assertLessThan( strpos( $source, 'register_activation_hook(' ), $require );
		$this->assertLessThan( strpos( $source, 'register_deactivation_hook(' ), $require );
	}

	public function test_silent_deactivation_and_reactivation_are_tracked() {
		// WordPress's older update screen switches the plugin off and on
		// without either hook. The listener must be added at the top level: in
		// the reactivation request, activate_plugin() includes this file long
		// after plugins_loaded. At the start of a line means the top level.
		$source = $this->source();
		$line   = "add_action( 'update_option_active_plugins', array( 'Kunaki_Catch_Up', 'track_active_plugins' ), 10, 2 );";

		$this->assertSame( 1, preg_match( '/^' . preg_quote( $line, '/' ) . '$/m', $source ) );
		$this->assertSame( 1, substr_count( $source, "'track_active_plugins'" ) );
		$this->assertGreaterThan(
			strpos( $source, "require_once __DIR__ . '/includes/class-kunaki-catch-up.php';" ),
			strpos( $source, $line )
		);
	}

	// ── Update notices ─────────────────────────────────────────────────
	//
	// The same goes for the update checker: the main file starts it, and a
	// main file that didn't would pass every other test.

	public function test_the_update_checker_starts_whether_or_not_woocommerce_is_active() {
		// A fix may be the very thing a store with WooCommerce switched off is
		// waiting for, so this can't sit with the classes loaded on plugins_loaded.
		// At the start of a line means at the top level of the file: inside that
		// callback, or any other block, it would be indented.
		$this->assertSame( 1, preg_match( '/^if \( is_readable\( __DIR__ \. \'\/includes\/class-kunaki-updater\.php\' \) \) \{$/m', $this->source() ) );
		$this->assertSame( 1, substr_count( $this->source(), 'Kunaki_Updater::init(' ) );
	}

	public function test_the_updater_file_is_optional() {
		// A build without it (one for WordPress.org, say) must still load.
		$this->assertStringContainsString(
			"\nif ( is_readable( __DIR__ . '/includes/class-kunaki-updater.php' ) ) {\n"
			. "\trequire_once __DIR__ . '/includes/class-kunaki-updater.php';\n"
			. "\tKunaki_Updater::init( __FILE__ );\n"
			. '}',
			$this->source()
		);
	}

	public function test_the_update_checker_starts_after_the_deactivation_hook_is_registered() {
		// The update library registers a deactivation callback of its own as it
		// starts, and WordPress runs callbacks in the order they were registered.
		// Started any earlier, the library's would run before the start of the
		// gap is recorded.
		$source = $this->source();

		$this->assertGreaterThan( strpos( $source, 'register_deactivation_hook(' ), strpos( $source, 'Kunaki_Updater::init( __FILE__ );' ) );
	}

	public function test_the_update_uri_header_names_the_repository_the_checker_asks() {
		// The header tells WordPress.org this plugin isn't one of its own, for
		// an install where the library is missing.
		$this->assertSame( 1, preg_match( '/^ \* Update URI:\s+(\S+)$/m', $this->source(), $match ) );
		$this->assertSame( rtrim( \Kunaki_Updater::REPOSITORY, '/' ), $match[1] );
	}

	// ── The saved password ─────────────────────────────────────────────

	public function test_the_password_is_encrypted_as_it_is_saved_and_not_decrypted_as_it_is_read() {
		// A filter that decrypts the option as it is read hands the password to
		// anything that reads options. Before WooCommerce 11.1.1 its
		// /wc-admin/options route returned it that way to an administrator's
		// API key, a read-only key included.
		$source = $this->source();

		// Two arguments: the value stored now tells a value saved back
		// unchanged from a new password.
		$this->assertSame( 1, preg_match( "/^add_filter\\( 'pre_update_option_kunaki_wc_password', 'kunaki_wc_encrypt_password', 10, 2 \\);$/m", $source ) );
		$this->assertStringNotContainsString( "'option_kunaki_wc_password'", $source );
	}

	private function source() {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/kunaki-woocommerce.php' );
	}

	/**
	 * The top-level statements of a hook's closure, without comments, each
	 * with its whitespace collapsed.
	 *
	 * @param string $register register_activation_hook or register_deactivation_hook.
	 * @return string[]
	 */
	private function statements( $register ) {
		$found = preg_match(
			'/^' . $register . '\( __FILE__, function \(\) \{\n(.*?)\n\} \);$/ms',
			$this->source(),
			$match
		);
		$this->assertSame( 1, $found, "$register() was not found in kunaki-woocommerce.php in the form this test reads." );

		$statements = array();
		$current    = '';
		$depth      = 0;
		foreach ( array_slice( token_get_all( '<?php ' . $match[1] ), 1 ) as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$text = is_array( $token ) ? $token[1] : $token;
			if ( '{' === $text ) {
				$depth++;
			}
			if ( '}' === $text ) {
				$depth--;
			}
			$current .= $text;
			// A statement ends at a semicolon outside any block, or where a block closes.
			if ( 0 === $depth && ( ';' === $text || '}' === $text ) ) {
				$statements[] = trim( (string) preg_replace( '/\s+/', ' ', $current ) );
				$current      = '';
			}
		}

		return $statements;
	}
}
