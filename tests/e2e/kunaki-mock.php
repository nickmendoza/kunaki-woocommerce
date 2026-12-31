<?php
// Disposable test container only: fakes the Kunaki HTTP endpoint.

// Lets run.py prove that web requests really reach debug.log.
if ( isset( $_GET['kunaki_e2e_log_check'] ) ) {
	error_log( 'kunaki-e2e-log-check' );
}

add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( false === strpos( $url, 'kunaki.com' ) ) { return $pre; }
	$body = (string) $args['body'];
	$log  = get_option( 'mock_kunaki_log', array() ); $log[] = $body; update_option( 'mock_kunaki_log', $log, false );
	if ( 'down' === get_option( 'mock_kunaki_mode', 'ok' ) ) { return new WP_Error( 'http_request_failed', 'mock outage' ); }
	if ( 0 === strpos( $body, '<ShippingOptions' ) && preg_match( '#<Country>(United States|Canada)</Country>#', $body ) && false !== strpos( $body, '<PostalCode></PostalCode>' ) ) {
		// What the real Kunaki answers to a US address without a postal code.
		$r = '<Response><ErrorCode>6</ErrorCode><ErrorText>PostalCode element is missing</ErrorText></Response>';
	} elseif ( 0 === strpos( $body, '<ShippingOptions' ) ) {
		// A dearer option listed first, only when a scenario asks for it: the
		// checkout checks expect exactly one rate.
		$dearer = get_option( 'mock_kunaki_two_rates' ) ? '<Option><Description>UPS Ground</Description><DeliveryTime>1-5 business days</DeliveryTime><Price>9.80</Price></Option>' : '';
		// mock_kunaki_rate: array( 'name' => ..., 'time' => ... ) to report another
		// name and delivery time for the usual option. Escaped for XML, so the
		// plugin reads them back as given.
		$rate = get_option( 'mock_kunaki_rate' );
		$rate = is_array( $rate ) ? $rate : array();
		$r = '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText>' . $dearer . '<Option><Description>' . htmlspecialchars( (string) ( $rate['name'] ?? 'USPS First Class Mail' ), ENT_XML1 ) . '</Description><DeliveryTime>' . htmlspecialchars( (string) ( $rate['time'] ?? '2-5 business days' ), ENT_XML1 ) . '</DeliveryTime><Price>6.29</Price></Option></Response>';
	} elseif ( 0 === strpos( $body, '<Order>' ) ) {
		// 'no_id': a success answer that carries no order ID.
		$r = 'no_id' === get_option( 'mock_kunaki_mode', 'ok' )
			? '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText></Response>'
			: '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText><OrderId>KUN' . count( $log ) . '</OrderId></Response>';
	} else {
		// A status request. The answer names the order asked about, as Kunaki's does.
		// mock_kunaki_unknown_ids: order IDs Kunaki has no order for. It answers
		// those with its error 21.
		$asked = preg_match( '~<OrderId>(.*?)</OrderId>~s', $body, $m ) ? $m[1] : '';
		// mock_kunaki_tracking: array( 'type' => ..., 'id' => ... ) to report other
		// tracking details. Escaped for XML, so the plugin reads them back as given.
		$tracking = get_option( 'mock_kunaki_tracking' );
		$tracking = is_array( $tracking ) ? $tracking : array();
		$r = in_array( html_entity_decode( $asked, ENT_QUOTES | ENT_XML1 ), (array) get_option( 'mock_kunaki_unknown_ids', array() ), true )
			? '<Response><ErrorCode>21</ErrorCode><ErrorText>Order Id is not valid</ErrorText></Response>'
			: '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText><OrderId>' . $asked . '</OrderId><OrderStatus>' . get_option( 'mock_kunaki_status', 'PROCESSING' ) . '</OrderStatus><TrackingType>' . htmlspecialchars( (string) ( $tracking['type'] ?? 'USPS' ), ENT_XML1 ) . '</TrackingType><TrackingId>' . htmlspecialchars( (string) ( $tracking['id'] ?? '9400' ), ENT_XML1 ) . '</TrackingId></Response>';
	}
	return array( 'headers' => array(), 'body' => $r, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
}, 10, 3 );

// Fakes GitHub for the update checker, so the checks never use the network.
// GitHub is unreachable unless mock_github_release holds the latest release to
// report: array( 'tag' => 'v9.9.9', 'zip' => true ). 'zip' is whether the release
// has the ZIP the release workflow attaches. 'header' is the version in the main
// plugin file at that tag, which the library asks for and goes by: the tag's
// unless given, or false for a file that can't be fetched. Every URL asked for
// is kept in mock_github_log. The release ZIP downloads as the file named in
// mock_github_zip (setup.sh builds one), or is missing when that is empty.
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( false !== $pre ) { return $pre; }
	$host = (string) wp_parse_url( $url, PHP_URL_HOST );
	if ( 'github.com' !== $host && '.github.com' !== substr( $host, -11 ) && '.githubusercontent.com' !== substr( $host, -22 ) ) { return $pre; }
	$log = get_option( 'mock_github_log', array() ); $log[] = $url; update_option( 'mock_github_log', $log, false );
	$release = get_option( 'mock_github_release' );
	if ( ! is_array( $release ) ) { return new WP_Error( 'http_request_failed', 'mock: GitHub unreachable' ); }
	$reply = function ( $code, $data ) { return array( 'headers' => array(), 'body' => wp_json_encode( $data ), 'response' => array( 'code' => $code, 'message' => 200 === $code ? 'OK' : 'Not Found' ), 'cookies' => array(), 'filename' => null ); };
	$tag  = (string) $release['tag'];
	$repo = 'nickmendoza/kunaki-woocommerce';
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	$main = WP_PLUGIN_DIR . '/kunaki-woocommerce/kunaki-woocommerce.php';
	if ( "/repos/$repo/contents/kunaki-woocommerce.php" === $path && is_readable( $main ) && false !== ( $release['header'] ?? null ) ) {
		// The installed file, with the version changed.
		$version = isset( $release['header'] ) ? (string) $release['header'] : ltrim( $tag, 'v' );
		$source  = preg_replace( '/^( \* Version:\s*)\S+$/m', '${1}' . $version, (string) file_get_contents( $main ), 1 );
		return $reply( 200, array( 'name' => 'kunaki-woocommerce.php', 'encoding' => 'base64', 'content' => base64_encode( $source ) ) );
	}
	$served = (string) get_option( 'mock_github_zip' );
	if ( "/$repo/releases/download/$tag/kunaki-woocommerce-$tag.zip" === $path && is_readable( $served ) && ! empty( $args['filename'] ) ) {
		// WordPress streams a download to the file it names, and reads it from there.
		copy( $served, $args['filename'] );
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] );
	}
	if ( "/repos/$repo/releases/latest" !== $path ) { return $reply( 404, array( 'message' => 'Not Found' ) ); }
	$zip  = 'kunaki-woocommerce-' . $tag . '.zip';
	return $reply( 200, array(
		'tag_name'    => $tag,
		'draft'       => false,
		'prerelease'  => false,
		'created_at'  => '2026-01-01T00:00:00Z',
		'body'        => 'Mock release notes.',
		'zipball_url' => "https://api.github.com/repos/$repo/zipball/$tag",
		'assets'      => empty( $release['zip'] ) ? array() : array( array(
			'name'                 => $zip,
			'url'                  => "https://api.github.com/repos/$repo/releases/assets/1",
			'browser_download_url' => "https://github.com/$repo/releases/download/$tag/$zip",
			'download_count'       => 0,
		) ),
	) );
}, 10, 3 );
