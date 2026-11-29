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
	if ( 0 === strpos( $body, '<ShippingOptions' ) ) {
		// A dearer option listed first, only when a scenario asks for it: the
		// checkout checks expect exactly one rate.
		$dearer = get_option( 'mock_kunaki_two_rates' ) ? '<Option><Description>UPS Ground</Description><DeliveryTime>1-5 business days</DeliveryTime><Price>9.80</Price></Option>' : '';
		$r = '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText>' . $dearer . '<Option><Description>USPS First Class Mail</Description><DeliveryTime>2-5 business days</DeliveryTime><Price>6.29</Price></Option></Response>';
	} elseif ( 0 === strpos( $body, '<Order>' ) ) {
		$r = '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText><OrderId>KUN' . count( $log ) . '</OrderId></Response>';
	} else {
		$r = '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText><OrderStatus>' . get_option( 'mock_kunaki_status', 'PROCESSING' ) . '</OrderStatus><TrackingType>USPS</TrackingType><TrackingId>9400</TrackingId></Response>';
	}
	return array( 'headers' => array(), 'body' => $r, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
}, 10, 3 );

// Fakes GitHub for the update checker, so the checks never use the network.
// GitHub is unreachable unless mock_github_release holds the latest release to
// report: array( 'tag' => 'v9.9.9', 'zip' => true ). 'zip' is whether the release
// has the ZIP the release workflow attaches. Every URL asked for is kept in
// mock_github_log.
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$host = (string) wp_parse_url( $url, PHP_URL_HOST );
	if ( 'github.com' !== $host && '.github.com' !== substr( $host, -11 ) && '.githubusercontent.com' !== substr( $host, -22 ) ) { return $pre; }
	$log = get_option( 'mock_github_log', array() ); $log[] = $url; update_option( 'mock_github_log', $log, false );
	$release = get_option( 'mock_github_release' );
	if ( ! is_array( $release ) ) { return new WP_Error( 'http_request_failed', 'mock: GitHub unreachable' ); }
	$reply = function ( $code, $data ) { return array( 'headers' => array(), 'body' => wp_json_encode( $data ), 'response' => array( 'code' => $code, 'message' => 200 === $code ? 'OK' : 'Not Found' ), 'cookies' => array(), 'filename' => null ); };
	if ( '/repos/nickmendoza/kunaki-woocommerce/releases/latest' !== wp_parse_url( $url, PHP_URL_PATH ) ) { return $reply( 404, array( 'message' => 'Not Found' ) ); }
	$tag  = (string) $release['tag'];
	$repo = 'nickmendoza/kunaki-woocommerce';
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
