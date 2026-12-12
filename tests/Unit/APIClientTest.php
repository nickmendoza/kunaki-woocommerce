<?php

namespace Kunaki\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use Kunaki_API_Client;
use WP_Error;

class APIClientTest extends KunakiTestCase {

	public function test_constructor_uses_injected_credentials() {
		$client = new Kunaki_API_Client( 'user@test.com', 'secret', 'LIVE' );
		$this->assertInstanceOf( Kunaki_API_Client::class, $client );
	}

	public function test_constructor_falls_back_to_options() {
		Functions\expect( 'get_option' )
			->once()->with( 'kunaki_wc_user_id', '' )->andReturn( 'wp@user.com' );
		Functions\expect( 'get_option' )
			->once()->with( 'kunaki_wc_password', '' )->andReturn( 'wp_pass' );
		Functions\expect( 'get_option' )
			->once()->with( 'kunaki_wc_mode', 'TEST' )->andReturn( 'TEST' );

		$client = new Kunaki_API_Client();
		$this->assertInstanceOf( Kunaki_API_Client::class, $client );
	}

	public function test_shipping_options_parses_multiple_options() {
		$xml = '<Response>
			<ErrorCode>0</ErrorCode>
			<Option>
				<Description>USPS First Class</Description>
				<DeliveryTime>3-5 business days</DeliveryTime>
				<Price>3.99</Price>
			</Option>
			<Option>
				<Description>USPS Priority</Description>
				<DeliveryTime>1-3 business days</DeliveryTime>
				<Price>7.99</Price>
			</Option>
		</Response>';

		$this->mock_successful_http_response( $xml );

		$client  = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$options = $client->get_shipping_options( 'United States', 'CA', '90210', array(
			array( 'product_id' => 'PXZZ111111', 'quantity' => 2 ),
		) );

		$this->assertCount( 2, $options );
		$this->assertSame( 'USPS First Class', $options[0]['description'] );
		$this->assertSame( '3-5 business days', $options[0]['delivery_time'] );
		$this->assertSame( 3.99, $options[0]['price'] );
		$this->assertSame( 'USPS Priority', $options[1]['description'] );
		$this->assertSame( 7.99, $options[1]['price'] );
	}

	public function test_shipping_options_returns_empty_when_none() {
		$this->mock_successful_http_response( '<Response><ErrorCode>0</ErrorCode></Response>' );

		$client  = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$options = $client->get_shipping_options( 'United States', 'CA', '90210', array(
			array( 'product_id' => 'PXZZ111111', 'quantity' => 1 ),
		) );

		$this->assertEmpty( $options );
	}

	public function test_shipping_options_http_failure() {
		$this->mock_logger();

		Functions\expect( 'wp_remote_post' )
			->once()
			->andReturn( new WP_Error( 'http_request_failed', 'Connection timed out' ) );

		$client = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$result = $client->get_shipping_options( 'United States', 'CA', '90210', array(
			array( 'product_id' => 'PXZZ111111', 'quantity' => 1 ),
		) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'http_request_failed', $result->get_error_code() );
	}

	public function test_shipping_options_non_200() {
		$this->mock_logger();

		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( array( 'response' => array( 'code' => 500 ), 'body' => 'Server Error' ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->once()->andReturn( 500 );
		Functions\expect( 'wp_remote_retrieve_body' )->once()->andReturn( 'Server Error' );

		$client = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$result = $client->get_shipping_options( 'United States', 'CA', '90210', array(
			array( 'product_id' => 'PXZZ111111', 'quantity' => 1 ),
		) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'kunaki_http_error', $result->get_error_code() );
	}

	public function test_shipping_options_malformed_xml() {
		$this->mock_logger();

		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( array( 'body' => 'not xml at all <<<' ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->once()->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->once()->andReturn( 'not xml at all <<<' );

		$client = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$result = $client->get_shipping_options( 'United States', 'CA', '90210', array(
			array( 'product_id' => 'PXZZ111111', 'quantity' => 1 ),
		) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'kunaki_xml_error', $result->get_error_code() );
	}

	public function test_shipping_options_api_error_code() {
		$xml = '<Response><ErrorCode>1</ErrorCode><ErrorText>Invalid Product ID</ErrorText></Response>';
		$this->mock_logger();

		Functions\expect( 'wp_remote_post' )->once()->andReturn( array( 'body' => $xml ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->once()->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->once()->andReturn( $xml );

		$client = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$result = $client->get_shipping_options( 'United States', 'CA', '90210', array(
			array( 'product_id' => 'INVALID', 'quantity' => 1 ),
		) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'kunaki_api_error', $result->get_error_code() );
		$this->assertSame( 'Invalid Product ID', $result->get_error_message() );
	}

	public function test_shipping_options_html_wrapped_response() {
		$html = '<html><body><Response><ErrorCode>0</ErrorCode>
			<Option><Description>Standard</Description><DeliveryTime>5-7 days</DeliveryTime><Price>4.50</Price></Option>
		</Response></body></html>';

		$this->mock_successful_http_response( $html );

		$client  = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$options = $client->get_shipping_options( 'United States', 'NY', '10001', array(
			array( 'product_id' => 'PXZZ111111', 'quantity' => 1 ),
		) );

		$this->assertCount( 1, $options );
		$this->assertSame( 'Standard', $options[0]['description'] );
		$this->assertSame( 4.50, $options[0]['price'] );
	}

	public function test_submit_order_success() {
		$xml = '<Response><ErrorCode>0</ErrorCode><OrderId>KUN123456</OrderId></Response>';
		$this->mock_successful_http_response( $xml );

		$client = new Kunaki_API_Client( 'user@test.com', 'pass', 'LIVE' );
		$result = $client->submit_order(
			array(
				'name' => 'John Doe', 'company' => '', 'address_1' => '123 Main St',
				'address_2' => '', 'city' => 'Beverly Hills', 'state' => 'CA',
				'postcode' => '90210', 'country' => 'United States',
			),
			'USPS Priority',
			array( array( 'product_id' => 'PXZZ111111', 'quantity' => 1 ) )
		);

		$this->assertSame( 'KUN123456', $result );
	}

	public function test_submit_order_http_failure() {
		$this->mock_logger();

		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( new WP_Error( 'http_request_failed', 'Timeout' ) );

		$client = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$result = $client->submit_order(
			array(
				'name' => 'Jane', 'address_1' => '1 St', 'city' => 'LA',
				'state' => 'CA', 'postcode' => '90210', 'country' => 'US',
			),
			'USPS',
			array( array( 'product_id' => 'PXZZ111111', 'quantity' => 1 ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
	}

	public function test_submit_order_empty_order_id() {
		$xml = '<Response><ErrorCode>0</ErrorCode><OrderId></OrderId></Response>';
		$this->mock_successful_http_response( $xml );

		$client = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$result = $client->submit_order(
			array(
				'name' => 'Jane', 'address_1' => '1 St', 'city' => 'LA',
				'state' => 'CA', 'postcode' => '90210', 'country' => 'US',
			),
			'USPS',
			array( array( 'product_id' => 'PXZZ111111', 'quantity' => 1 ) )
		);

		$this->assertSame( '', $result );
	}

	public function test_order_status_with_tracking() {
		$xml = '<Response>
			<ErrorCode>0</ErrorCode>
			<OrderId>KUN123456</OrderId>
			<OrderStatus>Shipped</OrderStatus>
			<TrackingType>USPS</TrackingType>
			<TrackingId>9400111899223100001234</TrackingId>
		</Response>';

		$this->mock_successful_http_response( $xml );

		$client = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$result = $client->get_order_status( 'KUN123456' );

		$this->assertSame( 'KUN123456', $result['order_id'] );
		$this->assertSame( 'SHIPPED', $result['status'] );
		$this->assertSame( 'USPS', $result['tracking_type'] );
		$this->assertSame( '9400111899223100001234', $result['tracking_id'] );
	}

	public function test_order_status_text_from_kunaki_comes_back_as_plain_text() {
		// Escaped in the XML, so the parser hands back real markup.
		$xml = '<Response>
			<ErrorCode>0</ErrorCode>
			<OrderId>567129&lt;b&gt;&lt;/b&gt;</OrderId>
			<OrderStatus>shipped&lt;i&gt;&lt;/i&gt;</OrderStatus>
			<TrackingType>Fedex&lt;img src=x onerror=alert(1)&gt;</TrackingType>
			<TrackingId>XIU897Z9876&lt;a href="https://evil.example"&gt;&lt;/a&gt;</TrackingId>
		</Response>';

		$this->mock_successful_http_response( $xml );

		$client = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$result = $client->get_order_status( '567129' );

		$this->assertSame( '567129', $result['order_id'] );
		$this->assertSame( 'SHIPPED', $result['status'] );
		$this->assertSame( 'Fedex', $result['tracking_type'] );
		$this->assertSame( 'XIU897Z9876', $result['tracking_id'] );
	}

	public function test_error_text_from_kunaki_comes_back_as_plain_text() {
		$xml = '<Response><ErrorCode>7</ErrorCode><ErrorText>Rejected&lt;img src=x onerror=alert(1)&gt;</ErrorText></Response>';
		$this->mock_successful_http_response( $xml );

		$client = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$result = $client->get_order_status( '567129' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'Rejected', $result->get_error_message() );
	}

	public function test_submit_order_id_that_is_only_markup_counts_as_no_id() {
		// The caller holds an order that came back with no ID, and never sends it again.
		$xml = '<Response><ErrorCode>0</ErrorCode><OrderId>&lt;img src=x onerror=alert(1)&gt;</OrderId></Response>';
		$this->mock_successful_http_response( $xml );

		$client = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$result = $client->submit_order(
			array(
				'name' => 'Jane', 'address_1' => '1 St', 'city' => 'LA',
				'state' => 'CA', 'postcode' => '90210', 'country' => 'US',
			),
			'USPS',
			array( array( 'product_id' => 'PXZZ111111', 'quantity' => 1 ) )
		);

		$this->assertSame( '', $result );
	}

	public function test_shipping_description_comes_back_exactly_as_kunaki_sent_it() {
		// It is sent back to Kunaki with the order and has to match, so it is not tidied.
		$xml = '<Response><ErrorCode>0</ErrorCode><Option><Description>UPS  Ground &amp; Air </Description><DeliveryTime>1-5  business days</DeliveryTime><Price>9.80</Price></Option></Response>';
		$this->mock_successful_http_response( $xml );

		$client  = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$options = $client->get_shipping_options( 'United States', 'CA', '90210', array(
			array( 'product_id' => 'PXZZ111111', 'quantity' => 1 ),
		) );

		$this->assertSame( 'UPS  Ground & Air ', $options[0]['description'] );
		$this->assertSame( '1-5  business days', $options[0]['delivery_time'] );
	}

	public function test_order_status_http_failure() {
		$this->mock_logger();

		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( new WP_Error( 'http_request_failed', 'DNS error' ) );

		$client = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$result = $client->get_order_status( 'KUN123456' );

		$this->assertInstanceOf( WP_Error::class, $result );
	}

	public function test_order_status_non_200() {
		$this->mock_logger();

		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( array( 'response' => array( 'code' => 503 ), 'body' => 'Service Unavailable' ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->once()->andReturn( 503 );
		Functions\expect( 'wp_remote_retrieve_body' )->once()->andReturn( 'Service Unavailable' );

		$client = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$result = $client->get_order_status( 'KUN123456' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'kunaki_http_error', $result->get_error_code() );
	}

	public function test_order_status_malformed_xml() {
		$this->mock_logger();

		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( array( 'body' => '<<not xml' ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->once()->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->once()->andReturn( '<<not xml' );

		$client = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$result = $client->get_order_status( 'KUN123456' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'kunaki_xml_error', $result->get_error_code() );
	}

	public function test_order_status_api_error_code() {
		$xml = '<Response><ErrorCode>2</ErrorCode><ErrorText>Order not found</ErrorText></Response>';
		$this->mock_logger();

		Functions\expect( 'wp_remote_post' )->once()->andReturn( array( 'body' => $xml ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->once()->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->once()->andReturn( $xml );

		$client = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$result = $client->get_order_status( 'KUN123456' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'kunaki_api_error', $result->get_error_code() );
		$this->assertSame( 'Order not found', $result->get_error_message() );
	}

	public function test_submit_order_api_error_code() {
		$xml = '<Response><ErrorCode>3</ErrorCode><ErrorText>Invalid shipping</ErrorText></Response>';
		$this->mock_logger();

		Functions\expect( 'wp_remote_post' )->once()->andReturn( array( 'body' => $xml ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->once()->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->once()->andReturn( $xml );

		$client = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$result = $client->submit_order(
			array(
				'name' => 'Jane', 'address_1' => '1 St', 'city' => 'LA',
				'state' => 'CA', 'postcode' => '90210', 'country' => 'US',
			),
			'BadMethod',
			array( array( 'product_id' => 'PXZZ111111', 'quantity' => 1 ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'kunaki_api_error', $result->get_error_code() );
		$this->assertSame( 'Invalid shipping', $result->get_error_message() );
	}

	public function test_redact_credentials() {
		$client = new Kunaki_API_Client( 'u', 'p', 'TEST' );
		$ref    = new \ReflectionMethod( Kunaki_API_Client::class, 'redact_credentials' );
		if ( PHP_VERSION_ID < 80100 ) {
			$ref->setAccessible( true );
		}

		$xml    = '<Order><UserId>me@example.com</UserId><Password>s3cr3t</Password><Mode>LIVE</Mode></Order>';
		$result = $ref->invoke( $client, $xml );

		$this->assertStringContainsString( '<UserId>[REDACTED]</UserId>', $result );
		$this->assertStringContainsString( '<Password>[REDACTED]</Password>', $result );
		$this->assertStringNotContainsString( 'me@example.com', $result );
		$this->assertStringNotContainsString( 's3cr3t', $result );
		$this->assertStringContainsString( '<Mode>LIVE</Mode>', $result );
	}

	public function test_product_image_url_default_view() {
		$url = Kunaki_API_Client::get_product_image_url( 'PXZZ111111' );
		$this->assertSame( 'https://kunaki.com/ProductImage.ASP?T=I&ST=BX&PID=PXZZ111111', $url );
	}

	public function test_product_image_url_custom_view() {
		$url = Kunaki_API_Client::get_product_image_url( 'PXZZ111111', 'FO' );
		$this->assertSame( 'https://kunaki.com/ProductImage.ASP?T=I&ST=FO&PID=PXZZ111111', $url );
	}

	public function test_the_saved_password_is_decrypted_for_the_request() {
		// get_option() returns it as stored, encrypted. Sent like that, Kunaki
		// would turn away every order.
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Functions\when( 'delete_option' )->justReturn( true );
		$stored = kunaki_wc_encrypt_password( 'S3cret-Pw' );
		$this->assertStringNotContainsString( 'S3cret', $stored );

		Functions\when( 'get_option' )->alias( function ( $key, $default = '' ) use ( $stored ) {
			$saved = array( 'kunaki_wc_user_id' => 'me@test.com', 'kunaki_wc_password' => $stored, 'kunaki_wc_debug_log' => 'no' );
			return $saved[ $key ] ?? $default;
		} );
		Functions\when( 'wc_get_logger' )->justReturn( Mockery::mock( 'WC_Logger' )->shouldIgnoreMissing() );
		Functions\when( 'update_option' )->justReturn( true );

		$captured_body = null;
		$answer        = '<Response><ErrorCode>0</ErrorCode><OrderId>X</OrderId><OrderStatus>PENDING</OrderStatus><TrackingType>NA</TrackingType><TrackingId>NA</TrackingId></Response>';
		Functions\expect( 'wp_remote_post' )->once()
			->andReturnUsing( function ( $url, $args ) use ( &$captured_body, $answer ) {
				$captured_body = $args['body'];
				return array( 'body' => $answer );
			} );
		Functions\expect( 'wp_remote_retrieve_response_code' )->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->andReturn( $answer );

		$client = new Kunaki_API_Client();
		$client->get_order_status( 'X' );

		$this->assertStringContainsString( '<UserId>me@test.com</UserId>', $captured_body );
		$this->assertStringContainsString( '<Password>S3cret-Pw</Password>', $captured_body );
	}

	public function test_submit_order_xml_contains_credentials() {
		$captured_body = null;
		$this->mock_logger();

		Functions\expect( 'wp_remote_post' )->once()
			->andReturnUsing( function ( $url, $args ) use ( &$captured_body ) {
				$captured_body = $args['body'];
				return array( 'body' => '<Response><ErrorCode>0</ErrorCode><OrderId>X</OrderId></Response>' );
			} );
		Functions\expect( 'wp_remote_retrieve_response_code' )->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->andReturnUsing( function () {
			return '<Response><ErrorCode>0</ErrorCode><OrderId>X</OrderId></Response>';
		} );

		$client = new Kunaki_API_Client( 'me@test.com', 'mypass', 'LIVE' );
		$client->submit_order(
			array(
				'name' => 'Test', 'address_1' => '1 A', 'city' => 'C',
				'state' => 'S', 'postcode' => '11111', 'country' => 'US',
			),
			'Standard',
			array( array( 'product_id' => 'ABCDEFGHIJ', 'quantity' => 3 ) )
		);

		$this->assertStringContainsString( '<UserId>me@test.com</UserId>', $captured_body );
		$this->assertStringContainsString( '<Password>mypass</Password>', $captured_body );
		$this->assertStringContainsString( '<Mode>LIVE</Mode>', $captured_body );
		$this->assertStringContainsString( '<ProductId>ABCDEFGHIJ</ProductId>', $captured_body );
		$this->assertStringContainsString( '<Quantity>3</Quantity>', $captured_body );
	}

	public function test_send_request_blocked_by_circuit_breaker() {
		$cb = Mockery::mock( 'Kunaki_Circuit_Breaker' );
		$cb->shouldReceive( 'pre_request' )
			->once()
			->andReturn( new WP_Error( 'kunaki_circuit_open', 'Circuit open' ) );
		$cb->shouldNotReceive( 'post_request' );

		$this->mock_logger();

		$client = new \Kunaki_API_Client( 'u', 'p', 'TEST', $cb );
		$result = $client->get_shipping_options( 'United States', 'CA', '90210', array(
			array( 'product_id' => 'PXZZ111111', 'quantity' => 1 ),
		) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'kunaki_circuit_open', $result->get_error_code() );
	}

	public function test_send_request_records_success_on_circuit_breaker() {
		$cb = Mockery::mock( 'Kunaki_Circuit_Breaker' );
		$cb->shouldReceive( 'pre_request' )->once()->andReturn( true );
		$cb->shouldReceive( 'post_request' )->once()->withArgs( function ( $arg ) {
			return $arg instanceof \SimpleXMLElement;
		} );

		$this->mock_successful_http_response_with_cb(
			'<Response><ErrorCode>0</ErrorCode><Option><Description>Test</Description><DeliveryTime>5d</DeliveryTime><Price>3.99</Price></Option></Response>',
			$cb
		);

		$client = new \Kunaki_API_Client( 'u', 'p', 'TEST', $cb );
		$client->get_shipping_options( 'United States', 'CA', '90210', array(
			array( 'product_id' => 'PXZZ111111', 'quantity' => 1 ),
		) );
	}

	public function test_send_request_records_failure_on_circuit_breaker() {
		$cb = Mockery::mock( 'Kunaki_Circuit_Breaker' );
		$cb->shouldReceive( 'pre_request' )->once()->andReturn( true );
		$cb->shouldReceive( 'post_request' )->once()->withArgs( function ( $arg ) {
			return $arg instanceof WP_Error && 'http_request_failed' === $arg->get_error_code();
		} );

		$this->mock_logger();
		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( new WP_Error( 'http_request_failed', 'Timeout' ) );

		$client = new \Kunaki_API_Client( 'u', 'p', 'TEST', $cb );
		$client->get_shipping_options( 'United States', 'CA', '90210', array(
			array( 'product_id' => 'PXZZ111111', 'quantity' => 1 ),
		) );
	}

	public function test_submit_order_keeps_the_order_id_when_a_breaker_listener_throws() {
		// Kunaki accepts the order on the request that closes the circuit. If a
		// listener on that change could throw out of submit_order(), the ID would
		// be lost and the order submitted again.
		$body  = '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText><OrderId>KUN999</OrderId></Response>';
		$state = json_encode( array( 'state' => 'half_open', 'failure_count' => 5, 'last_failure_at' => time(), 'opened_at' => time() - 999, 'probe_at' => time() - 999 ) );

		Functions\when( 'get_option' )->alias( function ( $key, $default = '' ) use ( &$state ) {
			if ( 'kunaki_wc_circuit_breaker' === $key ) {
				return $state;
			}
			return 'kunaki_wc_debug_log' === $key ? 'no' : $default;
		} );
		Functions\when( 'update_option' )->alias( function ( $key, $value ) use ( &$state ) {
			$state = $value;
			return true;
		} );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'wc_get_logger' )->justReturn( Mockery::mock( 'WC_Logger' )->shouldIgnoreMissing() );
		Functions\expect( 'wp_remote_post' )->once()->andReturn( array( 'body' => $body ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->once()->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->once()->andReturn( $body );

		$wpdb          = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'update' )->once()->andReturn( 1 ); // This request wins the probe.
		$GLOBALS['wpdb'] = $wpdb;

		\Brain\Monkey\Actions\expectDone( 'kunaki_wc_circuit_breaker_closed' )->once()->whenHappen( function () {
			throw new \RuntimeException( 'listener blew up' );
		} );

		try {
			$client = new Kunaki_API_Client( 'u', 'p', 'TEST' );
			$result = $client->submit_order(
				array( 'name' => 'A B', 'address_1' => '1 St', 'city' => 'NYC', 'state' => 'NY', 'postcode' => '10001', 'country' => 'United States' ),
				'USPS First Class Mail',
				array( array( 'product_id' => 'PXZZ111111', 'quantity' => 1 ) )
			);
		} finally {
			unset( $GLOBALS['wpdb'] );
		}

		$this->assertSame( 'KUN999', $result );
		$this->assertSame( 'closed', json_decode( $state, true )['state'] );
	}

	private function mock_successful_http_response_with_cb( $body, $cb = null ) {
		$this->mock_logger();

		Functions\expect( 'wp_remote_post' )->once()->andReturn( array( 'body' => $body ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->once()->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->once()->andReturn( $body );
	}

	private function mock_successful_http_response( $body ) {
		$this->mock_logger();

		Functions\expect( 'wp_remote_post' )->once()->andReturn( array( 'body' => $body ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->once()->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->once()->andReturn( $body );
	}

	private function mock_logger() {
		Functions\when( 'get_option' )->alias( function ( $key, $default = '' ) {
			return 'kunaki_wc_debug_log' === $key ? 'no' : $default;
		} );
		Functions\when( 'wc_get_logger' )->justReturn(
			Mockery::mock( 'WC_Logger' )->shouldIgnoreMissing()
		);
		Functions\when( 'update_option' )->justReturn( true );
	}

	public function test_get_country_name_uses_untranslated_woocommerce_list() {
		$file = tempnam( sys_get_temp_dir(), 'kunaki_countries_' );
		file_put_contents( $file, "<?php return array( 'US' => __( 'United States (US)', 'woocommerce' ), 'DE' => __( 'Germany', 'woocommerce' ) );" );

		\Brain\Monkey\Filters\expectAdded( 'gettext_woocommerce' )->once();
		Functions\expect( 'remove_filter' )->once()->with( 'gettext_woocommerce', Mockery::type( 'Closure' ), PHP_INT_MAX )->andReturn( true );
		// Translated list must not be consulted for known codes.
		Functions\expect( 'WC' )->never();

		$this->assertSame( 'United States', Kunaki_API_Client::get_country_name( 'US', $file ) );
		$this->assertSame( 'Germany', Kunaki_API_Client::get_country_name( 'DE', $file ) );

		unlink( $file );
	}

	/**
	 * @dataProvider kunaki_spelling_provider
	 */
	public function test_get_country_name_uses_kunaki_spelling( $code, $expected ) {
		// Must not depend on WooCommerce's spelling at all.
		Functions\expect( 'WC' )->never();

		$this->assertSame( $expected, Kunaki_API_Client::get_country_name( $code, '/nonexistent/countries.php' ) );
	}

	public function kunaki_spelling_provider() {
		return array(
			'Türkiye' => array( 'TR', 'Turkey' ),
			'Vatican' => array( 'VA', 'Vatican City' ),
			'Czechia' => array( 'CZ', 'Czech Republic' ),
		);
	}

	public function test_supported_countries_match_kunaki_list() {
		// Kunaki's list has 45 names; Yugoslavia is deliberately not mapped.
		$this->assertCount( 44, Kunaki_API_Client::SUPPORTED_COUNTRIES );
		$this->assertSame( Kunaki_API_Client::SUPPORTED_COUNTRIES, array_unique( Kunaki_API_Client::SUPPORTED_COUNTRIES ) );

		foreach ( array( 'US', 'CA', 'GB', 'DE', 'TR', 'VA', 'CZ', 'GL', 'GI' ) as $code ) {
			$this->assertTrue( Kunaki_API_Client::is_supported_country( $code ), $code );
		}
		foreach ( array( 'BR', 'IN', 'ZA', 'RS', 'ME', 'PR', '', 'us' ) as $code ) {
			$this->assertFalse( Kunaki_API_Client::is_supported_country( $code ), $code );
		}
	}

	public function test_supported_countries_filter_gets_kunaki_list_and_can_remove_a_country() {
		Filters\expectApplied( 'kunaki_wc_supported_countries' )
			->with( Kunaki_API_Client::SUPPORTED_COUNTRIES )
			->andReturnUsing( function ( $countries ) {
				return array_values( array_diff( $countries, array( 'CA' ) ) );
			} );

		$this->assertFalse( Kunaki_API_Client::is_supported_country( 'CA' ) );
		$this->assertTrue( Kunaki_API_Client::is_supported_country( 'US' ) );
	}

	public function test_supported_countries_filter_can_add_a_country() {
		Filters\expectApplied( 'kunaki_wc_supported_countries' )->andReturnUsing( function ( $countries ) {
			$countries[] = 'BR';
			return $countries;
		} );

		$this->assertTrue( Kunaki_API_Client::is_supported_country( 'BR' ) );
	}

	/**
	 * A filter that returns something other than a list of codes would
	 * otherwise make every country unsupported, or throw.
	 */
	public function test_supported_countries_filter_returning_no_list_keeps_kunaki_list() {
		Filters\expectApplied( 'kunaki_wc_supported_countries' )->andReturn( null );

		$this->assertTrue( Kunaki_API_Client::is_supported_country( 'US' ) );
		$this->assertFalse( Kunaki_API_Client::is_supported_country( 'BR' ) );
	}

	public function test_get_country_name_strips_code_from_fallback_list() {
		$countries = Mockery::mock( 'WC_Countries' );
		$countries->shouldReceive( 'get_countries' )->andReturn( array( 'GB' => 'United Kingdom (UK)' ) );
		$wc            = Mockery::mock( 'WooCommerce' );
		$wc->countries = $countries;
		Functions\when( 'WC' )->justReturn( $wc );

		$this->assertSame( 'United Kingdom', Kunaki_API_Client::get_country_name( 'GB', '/nonexistent/countries.php' ) );
		$this->assertSame( '', Kunaki_API_Client::get_country_name( 'ZZ', '/nonexistent/countries.php' ) );
	}

	public function test_untranslate_filter_returns_original_text() {
		$file = tempnam( sys_get_temp_dir(), 'kunaki_countries_' );
		// Simulate WordPress running the gettext_woocommerce filter on a German site.
		file_put_contents( $file, "<?php return array( 'US' => \$GLOBALS['kunaki_test_gettext']( 'Vereinigte Staaten (US)', 'United States (US)' ) );" );

		$captured = null;
		\Brain\Monkey\Filters\expectAdded( 'gettext_woocommerce' )->once()
			->whenHappen( function ( $callback ) use ( &$captured ) {
				$captured = $callback;
			} );
		Functions\when( 'remove_filter' )->justReturn( true );
		$GLOBALS['kunaki_test_gettext'] = function ( $translation, $text ) use ( &$captured ) {
			return $captured( $translation, $text );
		};

		$this->assertSame( 'United States', Kunaki_API_Client::get_country_name( 'US', $file ) );

		unset( $GLOBALS['kunaki_test_gettext'] );
		unlink( $file );
	}
}
