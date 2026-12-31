<?php
defined( 'ABSPATH' ) || exit;

class Kunaki_API_Client {

	const ENDPOINT = 'https://kunaki.com/XMLService.ASP';

	/**
	 * Countries Kunaki ships to, but spells differently from WooCommerce.
	 *
	 * An unrecognised name isn't an API error: Kunaki returns success with no
	 * shipping options, so customers just see "no shipping options". Checked
	 * against https://kunaki.com/XMLService.htm and the live API.
	 */
	const COUNTRY_NAME_OVERRIDES = array(
		'CZ' => 'Czech Republic', // Some WooCommerce versions use "Czechia".
		'TR' => 'Turkey',         // WooCommerce uses "Türkiye".
		'VA' => 'Vatican City',   // WooCommerce uses "Vatican".
	);

	/**
	 * ISO codes of the countries on Kunaki's list at https://kunaki.com/XMLService.htm.
	 *
	 * Kunaki returns no shipping options for any other country. "Yugoslavia" is
	 * on Kunaki's list but isn't mapped: it's unknown whether Kunaki delivers
	 * to Serbia or Montenegro under that name.
	 */
	const SUPPORTED_COUNTRIES = array(
		'AU', 'AT', 'BE', 'BG', 'CA', 'CN', 'CY', 'CZ', 'DK', 'EE', 'FI',
		'FR', 'DE', 'GI', 'GL', 'HK', 'HU', 'IS', 'IE', 'IT', 'JP', 'LV',
		'LI', 'LT', 'LU', 'MX', 'NL', 'NZ', 'NO', 'PL', 'PT', 'RO', 'SG',
		'SK', 'SI', 'ES', 'SE', 'CH', 'TW', 'TR', 'UA', 'GB', 'US', 'VA',
	);

	const TIMEOUT  = 30;

	/**
	 * The product the circuit breaker's probe asks rates for: the example in
	 * Kunaki's API documentation. The probe only needs an answer Kunaki can
	 * give: an unknown ID is answered too (HTTP 200, ErrorCode 400, checked
	 * 2026-12-20), and any answer that can be read closes the circuit.
	 */
	const PROBE_PRODUCT_ID = 'PX00LRNY2H';

	/**
	 * Shorter timeout for a customer's rate lookup — it blocks the cart and
	 * checkout page, while order submissions run in the background.
	 *
	 * Not for the circuit breaker's probe lookup, which is sent in place of an
	 * order and gets the order's TIMEOUT: given less, a Kunaki that answers
	 * slower than this, but fast enough to take an order, would fail every
	 * probe, and no order would be sent while the circuit is open.
	 */
	const RATES_TIMEOUT = 10;

	private $user_id;
	private $password;
	private $mode;
	private $circuit_breaker;

	public function __construct( $user_id = '', $password = '', $mode = '', $circuit_breaker = null ) {
		$this->user_id         = $user_id ?: get_option( 'kunaki_wc_user_id', '' );
		$this->password        = $password ?: kunaki_wc_get_password();
		$this->mode            = $mode ?: get_option( 'kunaki_wc_mode', 'TEST' );
		$this->circuit_breaker = $circuit_breaker ?: new Kunaki_Circuit_Breaker();
	}

	/**
	 * Get shipping options for a destination and products.
	 *
	 * @param string $country      Full country name.
	 * @param string $state        Two-letter state/province code.
	 * @param string $postal_code  Postal/ZIP code.
	 * @param array  $products     Array of ['product_id' => string, 'quantity' => int].
	 * @return array|WP_Error      Array of shipping options or WP_Error.
	 */
	public function get_shipping_options( $country, $state, $postal_code, $products ) {
		return $this->request_shipping_options( $country, $state, $postal_code, $products, false );
	}

	/**
	 * Ask Kunaki for shipping options, for a customer or as the circuit breaker's probe.
	 *
	 * @param string $country      Full country name.
	 * @param string $state        Two-letter state/province code.
	 * @param string $postal_code  Postal/ZIP code.
	 * @param array  $products     Array of ['product_id' => string, 'quantity' => int].
	 * @param bool   $probe_lookup Whether this is the probe lookup, whose success closes the circuit without reporting a recovery.
	 * @return array|WP_Error      Array of shipping options or WP_Error.
	 */
	private function request_shipping_options( $country, $state, $postal_code, $products, $probe_lookup ) {
		$xml  = '<ShippingOptions>';
		$xml .= '<Country>' . esc_xml( $country ) . '</Country>';
		$xml .= '<State_Province>' . esc_xml( $state ) . '</State_Province>';
		$xml .= '<PostalCode>' . esc_xml( $postal_code ) . '</PostalCode>';

		foreach ( $products as $product ) {
			$xml .= '<Product>';
			$xml .= '<ProductId>' . esc_xml( $product['product_id'] ) . '</ProductId>';
			$xml .= '<Quantity>' . absint( $product['quantity'] ) . '</Quantity>';
			$xml .= '</Product>';
		}

		$xml .= '</ShippingOptions>';

		$response = $this->send_request( $xml, $probe_lookup ? self::TIMEOUT : self::RATES_TIMEOUT, $probe_lookup );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$options = array();
		if ( isset( $response->Option ) ) {
			foreach ( $response->Option as $option ) {
				$options[] = array(
					'description'   => (string) $option->Description,
					'delivery_time' => (string) $option->DeliveryTime,
					'price'         => (float) $option->Price,
				);
			}
		}

		return $options;
	}

	/**
	 * Submit an order to Kunaki.
	 *
	 * An order is never the circuit breaker's probe: if it failed, nothing
	 * would say whether Kunaki is down or turns this one order down. When a
	 * probe is due, a rate lookup (probe()) goes first, and the order is sent
	 * only if that closed the circuit. If the lookup failed, the order is
	 * turned away (kunaki_circuit_open, which uses none of its attempts), with
	 * the lookup's error as the reason.
	 *
	 * @param array  $address              Shipping address fields.
	 * @param string $shipping_description Must match a ShippingOptions description.
	 * @param array  $products             Array of ['product_id' => string, 'quantity' => int].
	 * @return string|WP_Error             Kunaki Order ID on success, WP_Error on failure.
	 */
	public function submit_order( $address, $shipping_description, $products ) {
		$xml  = '<Order>';
		$xml .= '<UserId>' . esc_xml( $this->user_id ) . '</UserId>';
		$xml .= '<Password>' . esc_xml( $this->password ) . '</Password>';
		$xml .= '<Mode>' . esc_xml( strtoupper( $this->mode ) ) . '</Mode>';
		$xml .= '<Name>' . esc_xml( $address['name'] ) . '</Name>';
		$xml .= '<Company>' . esc_xml( $address['company'] ?? '' ) . '</Company>';
		$xml .= '<Address1>' . esc_xml( $address['address_1'] ) . '</Address1>';
		$xml .= '<Address2>' . esc_xml( $address['address_2'] ?? '' ) . '</Address2>';
		$xml .= '<City>' . esc_xml( $address['city'] ) . '</City>';
		$xml .= '<State_Province>' . esc_xml( $address['state'] ) . '</State_Province>';
		$xml .= '<PostalCode>' . esc_xml( $address['postcode'] ) . '</PostalCode>';
		$xml .= '<Country>' . esc_xml( $address['country'] ) . '</Country>';
		$xml .= '<ShippingDescription>' . esc_xml( $shipping_description ) . '</ShippingDescription>';

		foreach ( $products as $product ) {
			$xml .= '<Product>';
			$xml .= '<ProductId>' . esc_xml( $product['product_id'] ) . '</ProductId>';
			$xml .= '<Quantity>' . absint( $product['quantity'] ) . '</Quantity>';
			$xml .= '</Product>';
		}

		$xml .= '</Order>';

		$lookup   = $this->circuit_breaker->probe_due() ? $this->probe() : null;
		$response = $this->send_request( $xml );

		if ( is_wp_error( $response ) ) {
			// Turned away after this lookup failed: say why, not "circuit open".
			if ( 'kunaki_circuit_open' === $response->get_error_code() && is_wp_error( $lookup )
				&& in_array( $lookup->get_error_code(), Kunaki_Circuit_Breaker::TRIPPABLE_ERROR_CODES, true ) ) {
				return new WP_Error(
					'kunaki_circuit_open',
					sprintf(
						/* translators: %s: the error Kunaki's rate lookup failed with */
						__( 'Kunaki is still not answering (%s), so this order was not sent. It is retried automatically once Kunaki answers.', 'kunaki-woocommerce' ),
						$lookup->get_error_message()
					)
				);
			}
			return $response;
		}

		return self::plain_text( $response->OrderId );
	}

	/**
	 * The circuit breaker's probe: a rate lookup with nothing of the store's in
	 * it and no credentials. Its failure can only mean Kunaki isn't answering.
	 *
	 * It is given as long to answer as the order it goes ahead of (TIMEOUT,
	 * not a customer's RATES_TIMEOUT), so it never fails where the order
	 * itself would have got through.
	 *
	 * @return array|WP_Error
	 */
	private function probe() {
		return $this->request_shipping_options( 'United States', 'NY', '10001', array( array( 'product_id' => self::PROBE_PRODUCT_ID, 'quantity' => 1 ) ), true );
	}

	/**
	 * Get order status from Kunaki.
	 *
	 * @param string $order_id Kunaki order ID.
	 * @return array|WP_Error  Status array or WP_Error.
	 */
	public function get_order_status( $order_id ) {
		$xml  = '<OrderStatus>';
		$xml .= '<UserId>' . esc_xml( $this->user_id ) . '</UserId>';
		$xml .= '<Password>' . esc_xml( $this->password ) . '</Password>';
		$xml .= '<OrderId>' . esc_xml( $order_id ) . '</OrderId>';
		$xml .= '</OrderStatus>';

		$response = $this->send_request( $xml );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return array(
			'order_id'      => self::plain_text( $response->OrderId ),
			'status'        => strtoupper( self::plain_text( $response->OrderStatus ) ),
			'tracking_type' => self::plain_text( $response->TrackingType ),
			'tracking_id'   => self::plain_text( $response->TrackingId ),
		);
	}

	/**
	 * Whether discs can be shipped to a country.
	 *
	 * @param string $country_code ISO country code.
	 * @return bool
	 */
	public static function is_supported_country( $country_code ) {
		/**
		 * Filters the countries discs can be shipped to.
		 *
		 * For a store that doesn't ship discs everywhere Kunaki does: take a
		 * country off and its customers are told discs can't be shipped there.
		 * A country added here is only useful once Kunaki ships to it, since
		 * Kunaki returns no shipping options for a country it doesn't serve.
		 *
		 * @param string[] $countries ISO country codes. Defaults to the ones on Kunaki's list.
		 */
		$countries = apply_filters( 'kunaki_wc_supported_countries', self::SUPPORTED_COUNTRIES );
		if ( ! is_array( $countries ) ) {
			$countries = self::SUPPORTED_COUNTRIES;
		}
		return in_array( $country_code, $countries, true );
	}

	/**
	 * Convert an ISO 3166-1 alpha-2 code to the English country name Kunaki expects.
	 *
	 * WC()->countries->get_countries() returns names translated into the site
	 * language (e.g. "Vereinigte Staaten" on a German site), which Kunaki
	 * rejects. This loads WooCommerce's country list with translation disabled.
	 * Falls back to the translated list for codes not in that file (e.g. ones
	 * added by the woocommerce_countries filter).
	 *
	 * @param string      $country_code  ISO country code.
	 * @param string|null $countries_file Path to WooCommerce's i18n/countries.php (for tests).
	 * @return string English country name, or '' if unknown.
	 */
	public static function get_country_name( $country_code, $countries_file = null ) {
		static $cache = array();

		if ( isset( self::COUNTRY_NAME_OVERRIDES[ $country_code ] ) ) {
			return self::COUNTRY_NAME_OVERRIDES[ $country_code ];
		}

		if ( null === $countries_file && defined( 'WC_PLUGIN_FILE' ) ) {
			$countries_file = dirname( WC_PLUGIN_FILE ) . '/i18n/countries.php';
		}

		$cache_key = (string) $countries_file;
		if ( ! isset( $cache[ $cache_key ] ) ) {
			$cache[ $cache_key ] = array();
			if ( $countries_file && is_readable( $countries_file ) ) {
				$untranslate = function ( $translation, $text ) {
					return $text;
				};
				add_filter( 'gettext_woocommerce', $untranslate, PHP_INT_MAX, 2 );
				try {
					$english = include $countries_file;
				} finally {
					remove_filter( 'gettext_woocommerce', $untranslate, PHP_INT_MAX );
				}
				if ( is_array( $english ) ) {
					$cache[ $cache_key ] = $english;
				}
			}
		}

		$name = $cache[ $cache_key ][ $country_code ] ?? '';
		if ( '' === $name ) {
			$countries = WC()->countries->get_countries();
			$name      = $countries[ $country_code ] ?? '';
		}

		// Strip parenthetical codes like "(US)" that WooCommerce appends.
		return (string) preg_replace( '/\s*\([A-Z]{2}\)$/', '', $name );
	}

	/**
	 * Get product image URL from Kunaki.
	 *
	 * @param string $product_id Kunaki product ID.
	 * @param string $view       View type: FO, BO, FS, BS, LI, RI, BX.
	 * @return string            Image URL.
	 */
	public static function get_product_image_url( $product_id, $view = 'BX' ) {
		return 'https://kunaki.com/ProductImage.ASP?T=I&ST=' . urlencode( $view ) . '&PID=' . urlencode( $product_id );
	}

	/**
	 * Send raw XML to the Kunaki endpoint and parse the response.
	 *
	 * @param string $xml          Raw XML body.
	 * @param int    $timeout      Request timeout in seconds.
	 * @param bool   $probe_lookup Whether this is the circuit breaker's probe lookup.
	 * @return SimpleXMLElement|WP_Error
	 */
	private function send_request( $xml, $timeout = self::TIMEOUT, $probe_lookup = false ) {
		$allowed = $this->circuit_breaker->pre_request();
		if ( is_wp_error( $allowed ) ) {
			Kunaki_Logger::error( 'Circuit breaker prevented request.', array( 'error' => $allowed->get_error_message() ) );
			return $allowed;
		}

		Kunaki_Logger::debug( 'API request.', array( 'body' => $this->redact_for_log( $xml ) ) );

		$response = wp_remote_post( self::ENDPOINT, array(
			'timeout' => $timeout,
			'headers' => array(
				'Content-Type' => 'text/xml; charset=utf-8',
			),
			'body' => $xml,
		) );

		if ( is_wp_error( $response ) ) {
			Kunaki_Logger::error( 'HTTP error.', array( 'error' => $response->get_error_message() ) );
			$this->circuit_breaker->post_request( $response, $probe_lookup );
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = wp_remote_retrieve_body( $response );

		Kunaki_Logger::debug( 'API response.', array( 'status_code' => $status_code, 'body' => $body ) );

		if ( 200 !== $status_code ) {
			$error = new WP_Error(
				'kunaki_http_error',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Kunaki API returned HTTP %d', 'kunaki-woocommerce' ),
					$status_code
				)
			);
			$this->circuit_breaker->post_request( $error, $probe_lookup );
			return $error;
		}

		// Kunaki sometimes wraps responses in HTML — extract the XML Response block.
		if ( preg_match( '/<Response\b[^>]*>.*<\/Response>/s', $body, $matches ) ) {
			$body = $matches[0];
		}
		$body = trim( $body );

		$prev_libxml = libxml_use_internal_errors( true );
		$parsed      = simplexml_load_string( $body, 'SimpleXMLElement', LIBXML_NONET );
		libxml_use_internal_errors( $prev_libxml );

		if ( false === $parsed ) {
			Kunaki_Logger::error( 'XML parse error.', array( 'body' => $body ) );
			$error = new WP_Error(
				'kunaki_xml_error',
				__( 'Failed to parse Kunaki API response.', 'kunaki-woocommerce' )
			);
			$this->circuit_breaker->post_request( $error, $probe_lookup );
			return $error;
		}

		$error_code = (int) $parsed->ErrorCode;
		if ( 0 !== $error_code ) {
			$error_text = self::plain_text( $parsed->ErrorText );
			Kunaki_Logger::error( 'Kunaki API error.', array( 'error_code' => $error_code, 'error_text' => $error_text ) );
			$error = new WP_Error( 'kunaki_api_error', $error_text, array( 'error_code' => $error_code ) );
			$this->circuit_breaker->post_request( $error, $probe_lookup );
			return $error;
		}

		$this->circuit_breaker->post_request( $parsed, $probe_lookup );
		return $parsed;
	}

	/**
	 * A text field of Kunaki's answer, as plain text on one line.
	 *
	 * These are shown to people: in order notes, in wp-admin, in alerts, and in
	 * the email that tells a customer their order shipped. None of them is
	 * meant to hold markup, so any that arrives is dropped here, before the
	 * value is stored or shown.
	 *
	 * Not for a shipping option's description or delivery time. The
	 * description is sent back to Kunaki with the order and has to match.
	 * WooCommerce strips markup from both where it shows the rate to a
	 * shopper, and Kunaki_Order_Fulfillment escapes both in its order note.
	 *
	 * @param mixed $value An element of the parsed answer.
	 * @return string
	 */
	private static function plain_text( $value ) {
		return sanitize_text_field( (string) $value );
	}

	/**
	 * Redact the Kunaki login and the customer's details from XML for logging.
	 *
	 * The state, postal code and country stay: a shipping problem can't be
	 * diagnosed from the log without them.
	 *
	 * @param string $xml Raw XML string.
	 * @return string XML with those values replaced by [REDACTED].
	 */
	private function redact_for_log( $xml ) {
		foreach ( array( 'UserId', 'Password', 'Name', 'Company', 'Address1', 'Address2', 'City' ) as $tag ) {
			$xml = preg_replace( "/<{$tag}>.*?<\/{$tag}>/s", "<{$tag}>[REDACTED]</{$tag}>", $xml );
		}
		return $xml;
	}
}
