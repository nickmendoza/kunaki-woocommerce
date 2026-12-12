<?php
/**
 * Kunaki WooCommerce password encryption/decryption helpers.
 *
 * Extracted into a standalone file so it can be loaded without triggering
 * the main plugin bootstrap side effects (constants, hooks, cron, etc.).
 *
 * @package Kunaki_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'kunaki_wc_encrypt_password' ) ) {

	/**
	 * Encrypt the password as it is saved.
	 *
	 * @param mixed $value     The value being saved.
	 * @param mixed $old_value The value stored now, as get_option() returns it.
	 * @return mixed
	 */
	function kunaki_wc_encrypt_password( $value, $old_value = null ) {
		if ( '' === $value ) {
			return $value;
		}
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->warning( 'OpenSSL not available — Kunaki password stored unencrypted.', array( 'source' => 'kunaki-woocommerce' ) );
			}
			return $value;
		}

		// Reading the option gives the stored, encrypted value, and some things
		// save back what they read: an options import, WordPress's all-options
		// screen. Encrypted a second time, it would be a password nothing can
		// use. So a value this site's key opens is left as it is, and so is the
		// stored value saved back unchanged while the key doesn't open it (then
		// the flag stays, and orders go on waiting for the password).
		$opened = kunaki_wc_open_password( $value );
		if ( is_string( $opened ) || ( false === $opened && $value === $old_value ) ) {
			return $value;
		}

		// Shaped like an encrypted value, not opened by this site's key, and not
		// what is stored. Someone may have typed a long password. Or it is a
		// value exported from another site, or from before a change of salts,
		// and Kunaki will turn it away. Nothing here can tell the two apart, so
		// it is saved as a new password either way, and the log says so.
		if ( false === $opened && function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( 'The Kunaki password that was saved looks like an encrypted value that this site can\'t read. It was saved as a new password. If it was copied from another site or from a backup, Kunaki will reject it: enter the password again in the Kunaki settings.', array( 'source' => 'kunaki-woocommerce' ) );
		}

		$key = hash( 'sha256', wp_salt( 'auth' ), true );
		$iv  = openssl_random_pseudo_bytes( 12 ); // GCM uses 12-byte nonce.
		$tag = '';

		$encrypted = openssl_encrypt( $value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $encrypted ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->warning( 'openssl_encrypt failed — Kunaki password stored unencrypted.', array( 'source' => 'kunaki-woocommerce' ) );
			}
			return $value;
		}

		// Password re-saved successfully — clear any previous decrypt failure flag.
		delete_option( 'kunaki_wc_decrypt_failed' );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return base64_encode( $iv . $tag . $encrypted );
	}

	/**
	 * Decrypt a stored value. Reports nothing and changes nothing.
	 *
	 * @param mixed $value The value as it is stored.
	 * @return string|false|null The password. False when the value has the
	 *                           shape of an encrypted one and this site's key
	 *                           doesn't open it. Null when it isn't an
	 *                           encrypted value: a password stored as it is.
	 */
	function kunaki_wc_open_password( $value ) {
		if ( ! is_string( $value ) || '' === $value || ! function_exists( 'openssl_decrypt' ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$data = base64_decode( $value, true );

		// Encrypted values are a 12-byte IV + 16-byte tag + at least 1 byte of
		// ciphertext. Anything shorter is a plaintext password that happens to
		// be valid base64, not a failed decryption.
		if ( false === $data || strlen( $data ) <= 28 ) {
			return null;
		}

		$key = hash( 'sha256', wp_salt( 'auth' ), true );

		return openssl_decrypt( substr( $data, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $data, 0, 12 ), substr( $data, 12, 16 ) );
	}

	/**
	 * The saved Kunaki password, decrypted. The one way to read it.
	 *
	 * get_option() returns the option as it is stored, encrypted. That is on
	 * purpose: whatever reads options without knowing about this one (a REST
	 * route, an export, an all-options screen) gets nothing it can use.
	 *
	 * @return string
	 */
	function kunaki_wc_get_password() {
		return (string) kunaki_wc_decrypt_password( get_option( 'kunaki_wc_password', '' ) );
	}

	function kunaki_wc_decrypt_password( $value ) {
		$decrypted = kunaki_wc_open_password( $value );
		if ( null === $decrypted ) {
			return $value;
		}

		$flagged = 'yes' === get_option( 'kunaki_wc_decrypt_failed' );

		if ( false !== $decrypted ) {
			// The password works again (e.g. the previous salts were restored).
			if ( $flagged ) {
				delete_option( 'kunaki_wc_decrypt_failed' );
			}
			return $decrypted;
		}

		// This runs on every read of the password, so only report it once.
		if ( ! $flagged ) {
			$saved = update_option( 'kunaki_wc_decrypt_failed', 'yes', 'no' );

			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( 'Failed to decrypt Kunaki password. Auth salts may have changed.', array( 'source' => 'kunaki-woocommerce' ) );
			}

			// Only once the flag is saved. If it wasn't, the next read lands
			// here again, and would tell listeners again on every read.
			if ( $saved ) {
				// A listener that throws must not get out: this runs inside
				// every read of the password, including a shopper's shipping rates.
				try {
					/**
					 * Fires once when the saved Kunaki password can't be decrypted.
					 * Fulfillment is paused until the password is saved again.
					 */
					do_action( 'kunaki_wc_password_decrypt_failed' );
				} catch ( \Throwable $e ) {
					if ( function_exists( 'wc_get_logger' ) ) {
						wc_get_logger()->error( 'A listener on kunaki_wc_password_decrypt_failed threw: ' . $e->getMessage(), array( 'source' => 'kunaki-woocommerce' ) );
					}
				}
			}
		}
		return '';
	}
}
