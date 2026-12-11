<?php

namespace Kunaki\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

class EncryptionTest extends KunakiTestCase {

	public function test_round_trip() {
		Functions\when( 'wp_salt' )->justReturn( 'test-salt-value-for-unit-tests' );
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'get_option' )->justReturn( false );

		$original  = 'MySecretPassword123!';
		$encrypted = kunaki_wc_encrypt_password( $original );

		$this->assertNotSame( $original, $encrypted );
		$this->assertNotEmpty( $encrypted );
		$this->assertSame( $original, kunaki_wc_decrypt_password( $encrypted ) );
	}

	public function test_empty_string_passthrough() {
		$this->assertSame( '', kunaki_wc_encrypt_password( '' ) );
		$this->assertSame( '', kunaki_wc_decrypt_password( '' ) );
	}

	public function test_invalid_base64_returns_original() {
		$result = kunaki_wc_decrypt_password( '!!!not-base64!!!' );
		$this->assertSame( '!!!not-base64!!!', $result );
	}

	public function test_short_data_returns_original() {
		// Valid base64 but decoded data is too short for either GCM or CBC format.
		$short = base64_encode( 'short' );
		$this->assertSame( $short, kunaki_wc_decrypt_password( $short ) );
	}

	public function test_wrong_key_returns_empty_and_sets_flag() {
		Functions\when( 'wp_salt' )->justReturn( 'original-salt' );
		Functions\when( 'delete_option' )->justReturn( true );
		$encrypted = kunaki_wc_encrypt_password( 'MyPassword' );

		// Simulate salt rotation.
		Monkey\tearDown();
		Monkey\setUp();
		Functions\when( 'wp_salt' )->justReturn( 'different-salt' );
		Functions\when( 'wc_get_logger' )->justReturn(
			\Mockery::mock( 'WC_Logger' )->shouldIgnoreMissing()
		);
		Functions\when( 'get_option' )->justReturn( false );
		Functions\expect( 'update_option' )
			->once()
			->with( 'kunaki_wc_decrypt_failed', 'yes', 'no' )
			->andReturn( true );
		Actions\expectDone( 'kunaki_wc_password_decrypt_failed' )->once();

		$this->assertSame( '', kunaki_wc_decrypt_password( $encrypted ) );
	}

	public function test_listeners_are_not_told_when_the_flag_could_not_be_saved() {
		// Unsaved, the next read fails the same way, and would tell them again on every read.
		$encrypted = $this->encrypted_under_other_salts();
		Functions\when( 'get_option' )->justReturn( false );
		Functions\when( 'update_option' )->justReturn( false );
		Actions\expectDone( 'kunaki_wc_password_decrypt_failed' )->never();

		$this->assertSame( '', kunaki_wc_decrypt_password( $encrypted ) );
	}

	public function test_listener_that_throws_does_not_break_reading_the_password() {
		$encrypted = $this->encrypted_under_other_salts();
		Functions\when( 'get_option' )->justReturn( false );
		Functions\when( 'update_option' )->justReturn( true );
		Actions\expectDone( 'kunaki_wc_password_decrypt_failed' )->once()->whenHappen( function () {
			throw new \RuntimeException( 'listener blew up' );
		} );

		$this->assertSame( '', kunaki_wc_decrypt_password( $encrypted ) );
	}

	public function test_plaintext_too_short_for_encrypted_format_is_not_flagged() {
		// Valid base64 decoding to 17-28 bytes can't hold IV + tag + ciphertext.
		$plaintext = base64_encode( str_repeat( 'x', 28 ) );

		Functions\expect( 'update_option' )->never();

		$this->assertSame( $plaintext, kunaki_wc_decrypt_password( $plaintext ) );
	}

	public function test_failure_already_flagged_is_not_logged_again() {
		Functions\when( 'wp_salt' )->justReturn( 'original-salt' );
		Functions\when( 'delete_option' )->justReturn( true );
		$encrypted = kunaki_wc_encrypt_password( 'MyPassword' );

		Monkey\tearDown();
		Monkey\setUp();
		Functions\when( 'wp_salt' )->justReturn( 'different-salt' );
		Functions\when( 'get_option' )->justReturn( 'yes' );
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'wc_get_logger' )->never();
		Actions\expectDone( 'kunaki_wc_password_decrypt_failed' )->never();

		$this->assertSame( '', kunaki_wc_decrypt_password( $encrypted ) );
	}

	public function test_successful_decrypt_clears_stale_flag() {
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Functions\when( 'delete_option' )->justReturn( true );
		$encrypted = kunaki_wc_encrypt_password( 'MyPassword' );

		Monkey\tearDown();
		Monkey\setUp();
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Functions\when( 'get_option' )->justReturn( 'yes' );
		Functions\expect( 'delete_option' )->once()->with( 'kunaki_wc_decrypt_failed' );

		$this->assertSame( 'MyPassword', kunaki_wc_decrypt_password( $encrypted ) );
	}

	public function test_successful_encrypt_clears_decrypt_flag() {
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Functions\expect( 'delete_option' )
			->once()
			->with( 'kunaki_wc_decrypt_failed' );

		kunaki_wc_encrypt_password( 'NewPassword' );
	}

	// ── Reading it, and saving back what was read ──────────────────────
	//
	// get_option() returns the password as it is stored, encrypted. Only
	// kunaki_wc_get_password() decrypts it.

	public function test_the_saved_password_is_read_decrypted() {
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Functions\when( 'delete_option' )->justReturn( true );
		$stored = kunaki_wc_encrypt_password( 'MyPassword' );

		Functions\when( 'get_option' )->alias( function ( $name, $default = false ) use ( $stored ) {
			return 'kunaki_wc_password' === $name ? $stored : $default;
		} );

		$this->assertSame( 'MyPassword', kunaki_wc_get_password() );
	}

	public function test_no_saved_password_reads_as_empty() {
		Functions\when( 'get_option' )->returnArg( 2 );

		$this->assertSame( '', kunaki_wc_get_password() );
	}

	public function test_an_encrypted_value_saved_back_is_not_encrypted_again() {
		// An options import or WordPress's all-options screen saves back what
		// it read. A second layer would be a password nothing can use.
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'get_option' )->justReturn( false );
		$this->expect_no_warning();
		$stored = kunaki_wc_encrypt_password( 'MyPassword' );

		$this->assertSame( $stored, kunaki_wc_encrypt_password( $stored, $stored ) );

		// An earlier saved value of this site's, put back: still one layer.
		$earlier = kunaki_wc_encrypt_password( 'EarlierPassword' );
		$this->assertSame( $earlier, kunaki_wc_encrypt_password( $earlier, $stored ) );
		$this->assertSame( 'EarlierPassword', kunaki_wc_decrypt_password( $earlier ) );
	}

	public function test_an_unreadable_stored_value_saved_back_unchanged_keeps_the_flag() {
		// After a change of salts. Encrypted again it would read as a password,
		// the flag would clear, and orders would be sent with it and turned away.
		$stored = $this->encrypted_under_other_salts();
		Functions\expect( 'delete_option' )->never();
		$this->expect_no_warning();

		$this->assertSame( $stored, kunaki_wc_encrypt_password( $stored, $stored ) );
	}

	public function test_a_new_password_shaped_like_an_encrypted_value_is_still_encrypted() {
		// Long, and all base64 characters, but not what is stored: a new password.
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'get_option' )->justReturn( false );
		$this->expect_the_warning_once();
		$password = str_repeat( 'Abc4', 12 );

		$stored = kunaki_wc_encrypt_password( $password, 'what-was-stored-before' );

		$this->assertNotSame( $password, $stored );
		$this->assertSame( $password, kunaki_wc_decrypt_password( $stored ) );
	}

	public function test_a_value_encrypted_elsewhere_is_saved_as_a_new_password_and_the_log_says_so() {
		// An options export carries the encrypted value. Imported on another
		// site, or from before a change of salts, it can't be told from a long
		// password: it is saved as one, and Kunaki will turn it away. The log is
		// the only place that says what happened.
		$imported = $this->encrypted_under_other_salts();
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'get_option' )->justReturn( false );
		$this->expect_the_warning_once();

		$stored = kunaki_wc_encrypt_password( $imported, 'what-was-stored-before' );

		$this->assertNotSame( $imported, $stored );
		$this->assertSame( $imported, kunaki_wc_decrypt_password( $stored ) );
	}

	public function test_an_ordinary_new_password_is_saved_without_a_warning() {
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Functions\when( 'delete_option' )->justReturn( true );
		$this->expect_no_warning();

		$this->assertNotSame( 'MyPassword', kunaki_wc_encrypt_password( 'MyPassword', 'what-was-stored-before' ) );
	}

	/** The one warning: the saved value looked encrypted and this site can't read it. */
	private function expect_the_warning_once() {
		$logger = \Mockery::mock( 'WC_Logger' );
		$logger->shouldReceive( 'warning' )->once()->with(
			\Mockery::pattern( '/looks like an encrypted value that this site can.t read.*saved as a new password.*enter the password again/' ),
			array( 'source' => 'kunaki-woocommerce' )
		);
		Functions\when( 'wc_get_logger' )->justReturn( $logger );
	}

	/** Any warning written fails the test. */
	private function expect_no_warning() {
		$logger = \Mockery::mock( 'WC_Logger' );
		$logger->shouldReceive( 'warning' )->never();
		Functions\when( 'wc_get_logger' )->justReturn( $logger );
	}

	/** A stored password this site can no longer decrypt, as after a change of salts. */
	private function encrypted_under_other_salts() {
		Functions\when( 'wp_salt' )->justReturn( 'original-salt' );
		Functions\when( 'delete_option' )->justReturn( true );
		$encrypted = kunaki_wc_encrypt_password( 'MyPassword' );

		Monkey\tearDown();
		Monkey\setUp();
		Functions\when( 'wp_salt' )->justReturn( 'different-salt' );
		Functions\when( 'wc_get_logger' )->justReturn(
			\Mockery::mock( 'WC_Logger' )->shouldIgnoreMissing()
		);

		return $encrypted;
	}
}
