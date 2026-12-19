<?php

namespace Kunaki\Tests\Unit;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use Kunaki_Order_Fulfillment;
use Kunaki_Retry_Queue;
use WP_Error;

class RetryQueueTest extends KunakiTestCase {

	/** Kunaki's answer to a rate lookup, with the dearer option listed first. */
	const TWO_SHIPPING_OPTIONS = '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText>'
		. '<Option><Description>UPS Ground</Description><DeliveryTime>1-5 business days</DeliveryTime><Price>9.80</Price></Option>'
		. '<Option><Description>USPS First Class Mail</Description><DeliveryTime>2-5 business days</DeliveryTime><Price>6.29</Price></Option>'
		. '</Response>';

	/** What the scan, or a failed submission, leaves on an order with no Kunaki shipping choice. */
	const HELD_WITHOUT_SHIPPING = array(
		'_kunaki_fulfillment_exhausted'  => 'yes',
		'_kunaki_fulfillment_last_error' => 'This order has no Kunaki shipping option. Retry it to send it with the cheapest Kunaki shipping option for its address.',
		'_kunaki_fulfillment_failed_at'  => '2026-01-15T10:00:00+00:00',
		'_kunaki_needs_shipping'         => 'yes',
	);

	/** @var Kunaki_Order_Fulfillment */
	private $fulfillment;

	/** @var array<string, mixed> Meta of the order built by create_retry_order(), including what a Retry writes. */
	public $meta = array();

	/** @var string[] Bodies of the requests sent to Kunaki. */
	public $requests = array();

	/** @var string|WP_Error What Kunaki answers to a shipping-options request. */
	public $shipping_response = '';

	/** @var string[] Order notes added. */
	public $notes = array();

	/** @var int How many times the order was saved. */
	public $saves = 0;

	/** @var array<string, mixed> The order's meta as the last save wrote it. */
	public $saved = array();

	/** @var array<string, mixed>|null What had been saved when the order was sent to Kunaki. */
	public $saved_at_send = null;

	/** @var string[] 'save' and 'send', in the order they happened. */
	public $events = array();

	/** @var string[] Options deleted. */
	public $deleted_options = array();

	/** @var \Throwable|null Thrown by the order's save_meta_data(), if set. */
	public $save_meta_throws = null;

	/** @var int Quantity on the line of the order built by create_retry_order(). */
	public $quantity = 1;

	/** @var int How many of them were refunded, as WooCommerce gives it: 0 or negative. */
	public $refunded = 0;

	protected function set_up() {
		parent::set_up();
		$this->fulfillment = new FulfillmentWithReadBack();

		FulfillmentWithReadBack::$read_back = null;
		FulfillmentWithReadBack::$asked     = array();

		// handle_order_processing() clears the order's cache before its re-check.
		Functions\when( 'clean_post_cache' )->justReturn();

		// Retry's hold message carries the time it was started.
		Functions\when( 'wp_date' )->justReturn( '2026-12-01 14:02' );

		Functions\when( 'wc_get_logger' )->justReturn(
			Mockery::mock( 'WC_Logger' )->shouldIgnoreMissing()
		);
		// render_page() clears the catch-up notice.
		$this->deleted_options = array();
		$test                  = $this;
		Functions\when( 'delete_option' )->alias( function ( $key ) use ( $test ) {
			$test->deleted_options[] = $key;
			return true;
		} );

		$this->meta              = array();
		$this->requests          = array();
		$this->notes             = array();
		$this->saves             = 0;
		$this->quantity          = 1;
		$this->refunded          = 0;
		$this->shipping_response = self::TWO_SHIPPING_OPTIONS;
	}

	protected function tear_down() {
		unset( $GLOBALS['wpdb'], $_POST['order_id'], $_POST['kunaki_order_id'] );
		parent::tear_down();
	}

	public function test_record_failure_sets_error_meta() {
		$this->saves_land();
		$order = $this->create_submittable_order();

		Functions\expect( 'get_post_meta' )->with( 42, '_kunaki_product_id', true )->andReturn( 'PXZZ111111' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$order->shouldReceive( 'get_shipping_methods' )->andReturn( array() );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_chosen_shipping' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '' );

		$error_captured = null;
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_error' )->once();
		$order->shouldReceive( 'update_meta_data' )
			->with( '_kunaki_fulfillment_last_error', Mockery::type( 'string' ) )
			->once()
			->andReturnUsing( function ( $key, $value ) use ( &$error_captured ) {
				$error_captured = $value;
			} );
		$order->shouldReceive( 'update_meta_data' )
			->with( '_kunaki_fulfillment_failed_at', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'update_meta_data' )
			->with( '_kunaki_fulfillment_exhausted', 'yes' )->once();
		$order->shouldNotReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_attempts', Mockery::any() );
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_needs_shipping', 'yes' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();
		$order->shouldReceive( 'add_order_note' )->once();

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertStringContainsString( 'No matching Kunaki shipping', $error_captured );
	}

	public function test_successful_submission_clears_failure_meta() {
		$this->saves_land();
		$order = $this->create_full_order_mock( 'PXZZ111111' );

		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( array( 'body' => '<Response><ErrorCode>0</ErrorCode><OrderId>KUN999</OrderId></Response>' ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->andReturn(
			'<Response><ErrorCode>0</ErrorCode><OrderId>KUN999</OrderId></Response>'
		);
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_error' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_failed_at' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_attempts' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_exhausted' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_last_error' )->once();
		$order->shouldReceive( 'save' )->once();
		$order->shouldReceive( 'add_order_note' )->zeroOrMoreTimes();

		$this->fulfillment->handle_order_processing( 100, $order );
	}

	public function test_attempt_counter_increments_on_repeated_failure() {
		$this->saves_land();
		$order = $this->create_full_order_mock( 'PXZZ111111' );

		// Simulate a transient API failure (non-permanent).
		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( new WP_Error( 'http_request_failed', 'Connection timed out' ) );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );
		Functions\expect( 'update_option' )->zeroOrMoreTimes();

		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '1' );
		$order->shouldReceive( 'update_meta_data' )
			->with( '_kunaki_fulfillment_attempts', 2 )->once();
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		// A retryable failure clears any held state: the order is retrying.
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_exhausted' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_last_error' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();
		$order->shouldReceive( 'add_order_note' )->once();

		$this->fulfillment->handle_order_processing( 100, $order );
	}

	public function test_prepare_for_retry_rejects_non_processing_order() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_status' )->andReturn( 'cancelled' );

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'invalid_status', $result->get_error_code() );
	}

	public function test_prepare_for_retry_rejects_already_submitted_order() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_status' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( 'yes' );

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'already_submitted', $result->get_error_code() );
	}

	public function test_prepare_for_retry_returns_error_for_invalid_order() {
		Functions\expect( 'wc_get_order' )->with( 999 )->andReturn( false );

		$result = $this->fulfillment->prepare_for_retry( 999 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'invalid_order', $result->get_error_code() );
	}

	public function test_prepare_for_retry_succeeds_when_submission_works() {
		$this->create_retry_order( array(
			'_kunaki_fulfillment_error'    => 'API down',
			'_kunaki_fulfillment_attempts' => 1,
		), true );

		$this->assertTrue( $this->fulfillment->prepare_for_retry( 100 ) );
		$this->assertSame( 'KUN777', $this->saved['_kunaki_order_id'] );
		$this->assertSame( 'yes', $this->saved['_kunaki_submitted'] );
	}

	/**
	 * Retry is how a held order is sent: a status change doesn't send one.
	 */
	public function test_retry_still_sends_a_held_order() {
		$this->create_retry_order( array(
			'_kunaki_fulfillment_exhausted'  => 'yes',
			'_kunaki_fulfillment_last_error' => 'Retries exhausted: Kunaki was unreachable.',
			'_kunaki_fulfillment_attempts'   => 3,
		), true );

		$this->assertTrue( $this->fulfillment->prepare_for_retry( 100 ) );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'yes', $this->saved['_kunaki_submitted'] );
		$this->assertSame( 'KUN777', $this->saved['_kunaki_order_id'] );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_exhausted', $this->saved );
		$this->assertStringNotContainsString( 'was not sent to Kunaki', implode( "\n", $this->notes ) );
	}

	public function test_prepare_for_retry_returns_error_on_failure() {
		$this->create_retry_order( array(
			'_kunaki_fulfillment_error'    => 'Some error',
			'_kunaki_fulfillment_attempts' => 1,
		), true );
		$this->kunaki_answers( new WP_Error( 'http_request_failed', 'Connection timed out' ) );

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'retry_failed', $result->get_error_code() );
	}

	// --- An interrupted Retry: the order is held until the attempt has a result ---

	/**
	 * What a Retry that dies while waiting for Kunaki leaves behind is what was
	 * saved before the request went out. That must be a held order with a
	 * message, listed on the Failures page and skipped by the retry cron.
	 */
	public function test_prepare_for_retry_holds_the_order_until_it_has_a_result() {
		$this->create_retry_order( array(
			'_kunaki_fulfillment_exhausted'  => 'yes',
			'_kunaki_fulfillment_last_error' => 'Retries exhausted: Kunaki was unreachable.',
			'_kunaki_fulfillment_attempts'   => 3,
			'_kunaki_fulfillment_error'      => 'Kunaki was unreachable.',
		), true );
		$this->kunaki_answers( new WP_Error( 'http_request_failed', 'Connection timed out' ) );

		$this->fulfillment->prepare_for_retry( 100 );

		$this->assertLessThan( array_search( 'send', $this->events, true ), array_search( 'save', $this->events, true ), 'The hold is saved before Kunaki is asked.' );
		$left = $this->saved_at_send;
		$this->assertSame( 'yes', $left['_kunaki_fulfillment_exhausted'] );
		$this->assertStringContainsString( 'was started at 2026-12-01 14:02 and has not recorded a result', $left['_kunaki_fulfillment_last_error'] );
		$this->assertStringContainsString( 'Check your Kunaki account.', $left['_kunaki_fulfillment_last_error'] );
		// What to do either way: a Retry of an order Kunaki has makes and bills it twice.
		$this->assertStringContainsString( "If Kunaki has the order, don't retry", $left['_kunaki_fulfillment_last_error'] );
		// Not "complete it by hand": that leaves it unsent here, with no tracking.
		$this->assertStringContainsString( 'Enter its Kunaki order ID on the order page instead, and its tracking will sync.', $left['_kunaki_fulfillment_last_error'] );
		$this->assertStringNotContainsString( 'by hand', $left['_kunaki_fulfillment_last_error'] );
		$this->assertStringContainsString( "If Kunaki doesn't have it, retry.", $left['_kunaki_fulfillment_last_error'] );
		$this->assertNotEmpty( $left['_kunaki_fulfillment_failed_at'] );
		// No ERROR: the retry cron must not pick it up, and the page shows the hold's message.
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_error', $left );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_attempts', $left );
	}

	/**
	 * Retry's hold is its record of the send. A send record as well would make
	 * the admin's next Retry, after an interrupted one, hold the order again
	 * instead of sending it.
	 */
	public function test_prepare_for_retry_writes_no_send_record_of_its_own() {
		$this->create_retry_order( array(
			'_kunaki_fulfillment_exhausted'  => 'yes',
			'_kunaki_fulfillment_last_error' => 'Retries exhausted: Kunaki was unreachable.',
		), true );
		$this->kunaki_answers( new WP_Error( 'http_request_failed', 'Connection timed out' ) );
		$inserted = new \ArrayObject();
		$wpdb     = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function ( $query, ...$args ) {
			return array( 'query' => $query, 'args' => $args );
		} );
		$wpdb->shouldReceive( 'query' )->andReturnUsing( function ( $prepared ) use ( $inserted ) {
			if ( 0 === strpos( $prepared['query'], 'INSERT IGNORE' ) ) {
				$inserted[] = $prepared['args'][0];
			}
			return 1;
		} );
		$wpdb->shouldReceive( 'get_var' )->andReturn( null );
		$wpdb->shouldReceive( 'delete' )->andReturn( true );
		$GLOBALS['wpdb'] = $wpdb;

		$this->fulfillment->prepare_for_retry( 100 );

		$this->assertContains( 'send', $this->events );
		$this->assertSame( array( '_kunaki_lock_100' ), $inserted->getArrayCopy() );
	}

	public function test_retry_that_fails_again_is_retried_automatically() {
		$order = $this->create_retry_order( array(
			'_kunaki_fulfillment_exhausted'  => 'yes',
			'_kunaki_fulfillment_last_error' => 'Retries exhausted: Kunaki was unreachable.',
			'_kunaki_fulfillment_attempts'   => 3,
		), true );
		$this->kunaki_answers( new WP_Error( 'http_request_failed', 'Connection timed out' ) );

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertStringContainsString( 'Connection timed out', $result->get_error_message() );
		$this->assertSame( 'retrying', Kunaki_Order_Fulfillment::get_failure_state( $order ) );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_exhausted', $this->saved );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_last_error', $this->saved );
		$this->assertSame( 1, $this->saved['_kunaki_fulfillment_attempts'], 'A fresh budget: this is the first attempt of it.' );
	}

	public function test_retry_that_fails_permanently_keeps_its_own_message() {
		// No Kunaki shipping line, and not flagged for Retry to choose one: a permanent failure.
		$order = $this->create_retry_order( array(
			'_kunaki_fulfillment_exhausted'  => 'yes',
			'_kunaki_fulfillment_last_error' => 'Earlier message.',
		), false );
		Functions\expect( 'wp_remote_post' )->never();

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertStringContainsString( 'No matching Kunaki shipping method', $result->get_error_message() );
		$this->assertSame( 'exhausted', Kunaki_Order_Fulfillment::get_failure_state( $order ) );
		$this->assertStringContainsString( 'No matching Kunaki shipping method', $this->saved['_kunaki_fulfillment_last_error'] );
		$this->assertStringNotContainsString( 'has not recorded a result', $this->saved['_kunaki_fulfillment_last_error'] );
	}

	public function test_retry_that_succeeds_clears_the_hold() {
		$order = $this->create_retry_order( array(
			'_kunaki_fulfillment_exhausted'  => 'yes',
			'_kunaki_fulfillment_last_error' => 'Retries exhausted: Kunaki was unreachable.',
		), true );
		$this->kunaki_answers( '<Response><ErrorCode>0</ErrorCode><OrderId>KUN777</OrderId></Response>' );

		$this->assertTrue( $this->fulfillment->prepare_for_retry( 100 ) );

		$this->assertSame( 'yes', $this->saved_at_send['_kunaki_fulfillment_exhausted'], 'Held while the request was out.' );
		$this->assertNull( Kunaki_Order_Fulfillment::get_failure_state( $order ) );
		$this->assertSame( 'KUN777', $this->saved['_kunaki_order_id'] );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_exhausted', $this->saved );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_last_error', $this->saved );
	}

	/**
	 * A second click (another tab), a click within five minutes of a Retry that
	 * was killed (its lock is still there), or a click while the retry cron is
	 * sending the order: nothing is sent and nothing is written. The hold of
	 * the Retry that may have reached Kunaki keeps its start time, and a copy
	 * of the order loaded before this click can still clear what it finds.
	 */
	public function test_retry_while_the_order_is_being_sent_writes_nothing() {
		$meta = array(
			'_kunaki_fulfillment_exhausted'  => 'yes',
			'_kunaki_fulfillment_last_error' => 'A Retry of this order was started at 2026-12-01 13:58 and has not recorded a result.',
			'_kunaki_fulfillment_failed_at'  => '2026-12-01T18:58:00+00:00',
		);
		$this->create_retry_order( $meta, true );
		$this->mock_wpdb_lock( false, time() + 120 );
		Functions\expect( 'wp_remote_post' )->never();

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'in_progress', $result->get_error_code() );
		// The lock can be a send, or a Kunaki order ID being checked for the order.
		$this->assertStringContainsString( 'Another request started work on this order in the last 5 minutes and has not finished: a send to Kunaki, or a Kunaki order ID being checked. Nothing was sent.', $result->get_error_message() );
		$this->assertSame( 0, $this->saves );
		$this->assertSame( $meta, $this->meta, 'Nothing changed on the order, saved or not.' );
	}

	public function test_retry_while_the_cron_sends_a_retrying_order_leaves_it_retrying() {
		$meta = array(
			'_kunaki_fulfillment_error'    => 'Connection timed out',
			'_kunaki_fulfillment_attempts' => 2,
		);
		$order = $this->create_retry_order( $meta, true );
		$this->mock_wpdb_lock( false, time() + 120 );
		Functions\expect( 'wp_remote_post' )->never();

		$this->assertSame( 'in_progress', $this->fulfillment->prepare_for_retry( 100 )->get_error_code() );
		$this->assertSame( 0, $this->saves );
		$this->assertSame( 'retrying', Kunaki_Order_Fulfillment::get_failure_state( $order ) );
	}

	public function test_retry_with_an_expired_lock_sends_the_order() {
		$this->create_retry_order( array(
			'_kunaki_fulfillment_exhausted'  => 'yes',
			'_kunaki_fulfillment_last_error' => 'A Retry of this order was started at 2026-12-01 13:50 and has not recorded a result.',
		), true );
		// Left by a Retry that was killed more than 5 minutes ago.
		$this->mock_wpdb_lock( true, time() - 60 );

		$this->assertTrue( $this->fulfillment->prepare_for_retry( 100 ) );
		$this->assertSame( 'KUN777', $this->saved['_kunaki_order_id'] );
	}

	/**
	 * The product was deleted, or its Kunaki ID removed, since the order failed.
	 * Sending would return without a result and leave the hold saying the Retry
	 * was interrupted. It is held with the real reason instead.
	 */
	public function test_retry_with_no_kunaki_product_left_is_held_with_the_reason() {
		$order = $this->create_retry_order( array(
			'_kunaki_fulfillment_exhausted'  => 'yes',
			'_kunaki_fulfillment_last_error' => 'Kunaki rejected the product.',
			'_kunaki_fulfillment_error'      => 'Kunaki rejected the product.',
		), true );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\expect( 'wp_remote_post' )->never();
		// The admin is reading the answer: no alert as well.
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'no_kunaki_products', $result->get_error_code() );
		$this->assertStringContainsString( 'None of the products on this order has a Kunaki Product ID', $result->get_error_message() );
		$this->assertSame( 'exhausted', Kunaki_Order_Fulfillment::get_failure_state( $order ) );
		$this->assertSame( $result->get_error_message(), $this->saved['_kunaki_fulfillment_last_error'] );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_error', $this->saved );
	}

	/**
	 * The same on an order Kunaki declined: the reason is recorded before the
	 * declined order's details would be cleared, so they stay. The order is
	 * still listed as declined, with the reason as its message, and a Retry
	 * once the ID is back submits a new Kunaki order as usual.
	 */
	public function test_retry_on_a_declined_order_with_no_kunaki_product_left_keeps_it_declined() {
		$order = $this->create_retry_order( array(
			'_kunaki_order_status' => 'DECLINED',
			'_kunaki_order_id'     => 'KUNOLD',
			'_kunaki_submitted'    => 'yes',
			'_kunaki_tracking_id'  => '1Z999',
		), true );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertSame( 'no_kunaki_products', $result->get_error_code() );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( 'KUNOLD', $this->meta['_kunaki_order_id'] );
		$this->assertSame( 'DECLINED', $this->meta['_kunaki_order_status'] );
		$this->assertSame( 'yes', $this->meta['_kunaki_submitted'] );
		$this->assertSame( '1Z999', $this->meta['_kunaki_tracking_id'] );
		$this->assertSame( 'declined', Kunaki_Order_Fulfillment::get_failure_state( $order ) );
		$this->assertSame( $result->get_error_message(), Kunaki_Order_Fulfillment::get_failure_message( $order ) );

		// The Kunaki Product ID is added back to the product.
		Functions\when( 'get_post_meta' )->justReturn( 'PXZZ111111' );

		$this->assertTrue( $this->fulfillment->prepare_for_retry( 100 ) );
		$this->assertSame( 'KUN777', $this->saved['_kunaki_order_id'] );
		$this->assertArrayNotHasKey( '_kunaki_order_status', $this->saved );
		$this->assertNull( Kunaki_Order_Fulfillment::get_failure_state( $order ) );
		$this->assertStringContainsString( 'KUNOLD', implode( ' ', $this->notes ) );
	}

	/**
	 * Retry on a held order that fails in a way worth retrying: the order is
	 * "retrying", with a fresh run of automatic retries, and the retry cron
	 * holds it again once those are used up. Retry is the one path where a held
	 * order meets a retryable failure: nothing else sends a held order.
	 */
	public function test_retryable_failure_clears_a_held_state() {
		$order = $this->create_retry_order( array(
			'_kunaki_fulfillment_exhausted'  => 'yes',
			'_kunaki_fulfillment_last_error' => 'Retries exhausted: Kunaki was unreachable.',
			'_kunaki_fulfillment_attempts'   => 3,
		), true );
		$this->kunaki_answers( new WP_Error( 'http_request_failed', 'Connection timed out' ) );

		$this->fulfillment->prepare_for_retry( 100 );

		$this->assertSame( 'retrying', Kunaki_Order_Fulfillment::get_failure_state( $order ) );
		$this->assertSame( 'Connection timed out', $this->saved['_kunaki_fulfillment_error'] );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_exhausted', $this->saved );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_last_error', $this->saved );
		// Retry resets the budget: this failure is the first of the new run.
		$this->assertSame( 1, $this->saved['_kunaki_fulfillment_attempts'] );
	}

	/**
	 * The failure that uses up the last attempt holds the order there and
	 * then. It used to show "Retrying automatically" until the next cron run,
	 * up to a whole sync interval, with the alert waiting as long.
	 */
	public function test_retryable_failure_at_max_attempts_holds_the_order_at_once() {
		$order = $this->create_retry_order( array(
			'_kunaki_fulfillment_error'    => 'Kunaki was unreachable.',
			'_kunaki_fulfillment_attempts' => 2,
		), true );
		$this->kunaki_answers( new WP_Error( 'http_request_failed', 'Connection timed out' ) );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->once()->with( 100, 'retries_exhausted', 'Connection timed out' );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never()->with( 100, 'permanent_failure', Mockery::any() );

		$this->fulfillment->run_queued_submission( 100 );

		$this->assertSame( 'exhausted', Kunaki_Order_Fulfillment::get_failure_state( $order ) );
		$this->assertSame( 'Connection timed out', $this->saved['_kunaki_fulfillment_last_error'] );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_error', $this->saved );
		$this->assertSame( 3, $this->saved['_kunaki_fulfillment_attempts'] );

		// The cron finds nothing to send, and nothing to alert again.
		Functions\when( 'wc_get_orders' )->justReturn( array( $order ) );
		$this->fulfillment->retry_failed_orders();

		$this->assertSame( 'exhausted', Kunaki_Order_Fulfillment::get_failure_state( $order ) );
		$this->assertSame( 1, substr_count( implode( ',', $this->events ), 'send' ), 'Only the queued submission asked Kunaki.' );
	}

	public function test_last_automatic_retry_failing_holds_the_order_at_once() {
		$order = $this->create_retry_order( array(
			'_kunaki_fulfillment_error'    => 'Connection timed out',
			'_kunaki_fulfillment_attempts' => 2,
		), true );
		$this->kunaki_answers( new WP_Error( 'http_request_failed', 'Connection refused' ) );
		Functions\when( 'wc_get_orders' )->justReturn( array( $order ) );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->once()->with( 100, 'retries_exhausted', 'Connection refused' );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never()->with( 100, 'permanent_failure', Mockery::any() );

		$this->fulfillment->retry_failed_orders();

		$this->assertSame( 'exhausted', Kunaki_Order_Fulfillment::get_failure_state( $order ) );
		$this->assertSame( 3, $this->saved['_kunaki_fulfillment_attempts'] );
		$this->assertSame( 'Connection refused', $this->saved['_kunaki_fulfillment_last_error'] );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_error', $this->saved );
		$this->assertStringContainsString( 'all 3 automatic retries exhausted', implode( ' ', $this->notes ) );

		// Next run: not sent again, not alerted again.
		$this->fulfillment->retry_failed_orders();
		$this->assertSame( 1, substr_count( implode( ',', $this->events ), 'send' ) );
	}

	public function test_failure_before_the_last_attempt_keeps_retrying() {
		$order = $this->create_retry_order( array(
			'_kunaki_fulfillment_error'    => 'Connection timed out',
			'_kunaki_fulfillment_attempts' => 1,
		), true );
		$this->kunaki_answers( new WP_Error( 'http_request_failed', 'Connection refused' ) );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->run_queued_submission( 100 );

		$this->assertSame( 'retrying', Kunaki_Order_Fulfillment::get_failure_state( $order ) );
		$this->assertSame( 2, $this->saved['_kunaki_fulfillment_attempts'] );
	}

	public function test_max_attempts_setting_of_one_holds_the_order_on_its_first_failure() {
		$order = $this->create_retry_order( array(), true );
		Functions\when( 'get_option' )->alias( function ( $key ) {
			return 'kunaki_wc_max_retries' === $key ? '1' : 'no';
		} );
		$this->kunaki_answers( new WP_Error( 'http_request_failed', 'Connection refused' ) );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->once()->with( 100, 'retries_exhausted', 'Connection refused' );

		$this->fulfillment->run_queued_submission( 100 );

		$this->assertSame( 'exhausted', Kunaki_Order_Fulfillment::get_failure_state( $order ) );
		$this->assertStringContainsString( 'all 1 automatic retries exhausted', implode( ' ', $this->notes ) );
	}

	/**
	 * A failure that doesn't use an attempt (the password can't be read, the
	 * circuit is open) waits for that to clear, even on the last attempt.
	 */
	public function test_failure_that_uses_no_attempt_never_holds_the_order() {
		$order = $this->create_retry_order( array(
			'_kunaki_fulfillment_error'    => 'Connection timed out',
			'_kunaki_fulfillment_attempts' => 3,
		), true );
		Functions\when( 'get_option' )->alias( function ( $key ) {
			return 'kunaki_wc_decrypt_failed' === $key ? 'yes' : 'no';
		} );
		Functions\expect( 'wp_remote_post' )->never();
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->run_queued_submission( 100 );

		$this->assertSame( 'retrying', Kunaki_Order_Fulfillment::get_failure_state( $order ) );
		$this->assertSame( 3, $this->saved['_kunaki_fulfillment_attempts'] );
	}

	public function test_no_alert_or_exhausted_note_when_the_held_state_could_not_be_saved() {
		$order = $this->create_retry_order( array(
			'_kunaki_fulfillment_error'    => 'Connection timed out',
			'_kunaki_fulfillment_attempts' => 2,
		), true );
		$this->save_meta_throws = new \RuntimeException( 'Deadlock found' );
		$this->kunaki_answers( new WP_Error( 'http_request_failed', 'Connection refused' ) );
		// The durable marker brings the order back as retrying, and the cron
		// sends it again, so it isn't out of retries yet. It alerts and notes
		// that once a later failure holds it.
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->run_queued_submission( 100 );

		$this->assertSame( 0, $this->saves );
		$notes = implode( "\n", $this->notes );
		$this->assertStringContainsString( 'Kunaki fulfillment failed: Connection refused', $notes );
		$this->assertStringNotContainsString( 'automatic retries exhausted', $notes );
	}

	public function test_record_failure_save_throws_still_releases_lock() {
		$delete_calls = array();

		$wpdb = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function () { return 'prepared_query'; } );
		$wpdb->shouldReceive( 'get_var' )->andReturn( null );
		$wpdb->shouldReceive( 'query' )->andReturn( 1 );
		$wpdb->shouldReceive( 'delete' )->andReturnUsing( function ( $table, $where ) use ( &$delete_calls ) {
			$delete_calls[] = $where;
			return true;
		} );
		$GLOBALS['wpdb'] = $wpdb;

		$item = Mockery::mock( 'WC_Order_Item_Product' );
		$item->shouldReceive( 'get_product_id' )->andReturn( 42 );
		$item->shouldReceive( 'get_variation_id' )->andReturn( 0 );
		$item->shouldReceive( 'get_quantity' )->andReturn( 1 );
		$item->shouldReceive( 'get_id' )->andReturn( 11 );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '' );
		$order->shouldReceive( 'get_items' )->andReturn( array( $item ) );
		$order->shouldReceive( 'get_qty_refunded_for_item' )->andReturn( 0 );
		$order->shouldReceive( 'get_shipping_methods' )->andReturn( array() );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_chosen_shipping' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_needs_shipping' )->andReturn( 'yes' );
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save_meta_data' )->once()->andThrow( new \RuntimeException( 'DB down' ) );
		$order->shouldReceive( 'add_order_note' )->once();

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );
		Functions\expect( 'get_post_meta' )->with( 42, '_kunaki_product_id', true )->andReturn( 'PXZZ111111' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->fulfillment->handle_order_processing( 100, $order );

		// Lock must be released even though save_meta_data() threw.
		$this->assertNotEmpty( $delete_calls, 'Lock must be released when record_failure save_meta_data() throws.' );
	}

	public function test_ajax_rejects_missing_capability() {
		$retry_queue = new Kunaki_Retry_Queue();

		Functions\expect( 'check_ajax_referer' )->once()->with( 'kunaki_retry_order', 'nonce' );
		Functions\expect( 'current_user_can' )->once()->with( 'manage_woocommerce' )->andReturn( false );

		$test = $this;
		Functions\expect( 'wp_send_json_error' )->once()->andReturnUsing( function ( $data ) use ( $test ) {
			$test->assertSame( 'Permission denied.', $data['message'] );
			throw new \RuntimeException( 'wp_die' );
		} );

		$this->expectException( \RuntimeException::class );
		$retry_queue->ajax_retry_order();
	}

	public function test_ajax_rejects_missing_order_id() {
		$retry_queue = new Kunaki_Retry_Queue();
		$_POST['order_id'] = 0;

		Functions\expect( 'check_ajax_referer' )->once()->with( 'kunaki_retry_order', 'nonce' );
		Functions\expect( 'current_user_can' )->once()->with( 'manage_woocommerce' )->andReturn( true );

		$test = $this;
		Functions\expect( 'wp_send_json_error' )->once()->andReturnUsing( function ( $data ) use ( $test ) {
			$test->assertSame( 'Invalid order ID.', $data['message'] );
			throw new \RuntimeException( 'wp_die' );
		} );

		$this->expectException( \RuntimeException::class );
		$retry_queue->ajax_retry_order();
	}

	public function test_ajax_rejects_non_numeric_order_id() {
		$retry_queue = new Kunaki_Retry_Queue();
		$_POST['order_id'] = 'abc';

		Functions\expect( 'check_ajax_referer' )->once()->with( 'kunaki_retry_order', 'nonce' );
		Functions\expect( 'current_user_can' )->once()->with( 'manage_woocommerce' )->andReturn( true );

		$test = $this;
		Functions\expect( 'wp_send_json_error' )->once()->andReturnUsing( function ( $data ) use ( $test ) {
			$test->assertSame( 'Invalid order ID.', $data['message'] );
			throw new \RuntimeException( 'wp_die' );
		} );

		$this->expectException( \RuntimeException::class );
		$retry_queue->ajax_retry_order();
	}

	public function test_ajax_returns_error_from_prepare_for_retry() {
		$retry_queue = new Kunaki_Retry_Queue();
		$_POST['order_id'] = '100';

		Functions\expect( 'check_ajax_referer' )->once()->with( 'kunaki_retry_order', 'nonce' );
		Functions\expect( 'current_user_can' )->once()->with( 'manage_woocommerce' )->andReturn( true );
		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( false );

		$test = $this;
		Functions\expect( 'wp_send_json_error' )->once()->andReturnUsing( function ( $data ) use ( $test ) {
			$test->assertSame( 'Order not found.', $data['message'] );
			throw new \RuntimeException( 'wp_die' );
		} );

		$this->expectException( \RuntimeException::class );
		$retry_queue->ajax_retry_order();
	}

	public function test_ajax_returns_success_on_successful_retry() {
		$retry_queue = new Kunaki_Retry_Queue();
		$_POST['order_id'] = '100';

		Functions\expect( 'check_ajax_referer' )->once()->with( 'kunaki_retry_order', 'nonce' );
		Functions\expect( 'current_user_can' )->once()->with( 'manage_woocommerce' )->andReturn( true );

		$this->create_retry_order( array( '_kunaki_fulfillment_error' => 'API down' ), true );

		$test = $this;
		Functions\expect( 'wp_send_json_success' )->once()->andReturnUsing( function ( $data ) use ( $test ) {
			$test->assertStringContainsString( '#100', $data['message'] );
			throw new \RuntimeException( 'wp_die' );
		} );

		$this->expectException( \RuntimeException::class );
		$retry_queue->ajax_retry_order();
	}

	public function test_ajax_handler_registers_on_init() {
		$retry_queue = new Kunaki_Retry_Queue();

		Functions\expect( 'add_action' )
			->once()->with( 'admin_menu', Mockery::type( 'array' ) );
		Functions\expect( 'add_action' )
			->once()->with( 'wp_ajax_kunaki_retry_order', array( $retry_queue, 'ajax_retry_order' ) );
		Functions\expect( 'add_action' )
			->once()->with( 'wp_ajax_kunaki_record_order_id', array( $retry_queue, 'ajax_record_order_id' ) );
		// Logged-in admins only: neither has a wp_ajax_nopriv_ twin.
		Functions\expect( 'add_action' )
			->never()->with( Mockery::pattern( '/^wp_ajax_nopriv_/' ), Mockery::any() );

		$retry_queue->init();
	}

	public function test_ajax_record_order_id_rejects_missing_capability() {
		$retry_queue = new Kunaki_Retry_Queue();
		$_POST['order_id']        = '100';
		$_POST['kunaki_order_id'] = '567129';

		Functions\expect( 'check_ajax_referer' )->once()->with( 'kunaki_record_order_id', 'nonce' );
		Functions\expect( 'check_ajax_referer' )->never()->with( 'kunaki_retry_order', Mockery::any() );
		Functions\expect( 'current_user_can' )->once()->with( 'manage_woocommerce' )->andReturn( false );
		// Nothing is read or asked for someone who may not do this.
		Functions\expect( 'wc_get_order' )->never();
		Functions\expect( 'wp_remote_post' )->never();

		$test = $this;
		Functions\expect( 'wp_send_json_error' )->once()->andReturnUsing( function ( $data ) use ( $test ) {
			$test->assertSame( 'Permission denied.', $data['message'] );
			throw new \RuntimeException( 'wp_die' );
		} );

		$this->expectException( \RuntimeException::class );
		$retry_queue->ajax_record_order_id();
	}

	/**
	 * @dataProvider posted_order_ids_that_are_not_ids
	 */
	public function test_ajax_record_order_id_rejects_a_bad_order_id( $posted ) {
		$retry_queue = new Kunaki_Retry_Queue();
		$_POST['kunaki_order_id'] = '567129';
		if ( null !== $posted ) {
			$_POST['order_id'] = $posted;
		}

		Functions\expect( 'check_ajax_referer' )->once()->with( 'kunaki_record_order_id', 'nonce' );
		Functions\expect( 'current_user_can' )->once()->with( 'manage_woocommerce' )->andReturn( true );
		Functions\expect( 'wc_get_order' )->never();
		Functions\expect( 'wp_remote_post' )->never();

		$test = $this;
		Functions\expect( 'wp_send_json_error' )->once()->andReturnUsing( function ( $data ) use ( $test ) {
			$test->assertSame( 'Invalid order ID.', $data['message'] );
			throw new \RuntimeException( 'wp_die' );
		} );

		$this->expectException( \RuntimeException::class );
		$retry_queue->ajax_record_order_id();
	}

	public function posted_order_ids_that_are_not_ids() {
		return array(
			'none'        => array( null ),
			'zero'        => array( '0' ),
			'not a number' => array( 'abc' ),
		);
	}

	public function test_ajax_record_order_id_passes_on_why_nothing_was_recorded() {
		$retry_queue = new Kunaki_Retry_Queue();
		$_POST['order_id']        = '100';
		$_POST['kunaki_order_id'] = '567129';

		Functions\expect( 'check_ajax_referer' )->once()->with( 'kunaki_record_order_id', 'nonce' );
		Functions\expect( 'current_user_can' )->once()->with( 'manage_woocommerce' )->andReturn( true );
		// Another process has the order.
		$this->mock_wpdb_lock( false );
		Functions\expect( 'wp_remote_post' )->never();
		Functions\expect( 'wp_send_json_success' )->never();

		$test = $this;
		Functions\expect( 'wp_send_json_error' )->once()->andReturnUsing( function ( $data ) use ( $test ) {
			$test->assertStringContainsString( 'Another request started work on this order in the last 5 minutes and has not finished: a send to Kunaki, or a Kunaki order ID being checked. Nothing was changed.', $data['message'] );
			throw new \RuntimeException( 'wp_die' );
		} );

		$this->expectException( \RuntimeException::class );
		$retry_queue->ajax_record_order_id();
	}

	public function test_render_page_empty_shows_no_failed_orders() {
		$retry_queue = new Kunaki_Retry_Queue();

		Functions\expect( 'wc_get_orders' )->times( 3 )->andReturn( array() );

		ob_start();
		$retry_queue->render_page();
		$html = ob_get_clean();

		$this->assertStringContainsString( '(0)', $html );
		$this->assertStringContainsString( 'No failed orders found', $html );
		$this->assertStringNotContainsString( '<table', $html );
	}

	public function test_render_page_lists_failed_orders() {
		$retry_queue = new Kunaki_Retry_Queue();

		$date_created = Mockery::mock( 'WC_DateTime' );
		$date_created->shouldReceive( 'date_i18n' )->andReturn( '2026-01-15' );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_edit_order_url' )->andReturn( 'https://example.com/order/100' );
		$order->shouldReceive( 'get_meta' )
			->with( Kunaki_Order_Fulfillment::META_KUNAKI_SUBMITTED )
			->andReturn( '' );
		$order->shouldReceive( 'get_meta' )
			->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_EXHAUSTED )
			->andReturn( '' );
		$order->shouldReceive( 'get_meta' )
			->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_ERROR )
			->andReturn( 'Connection timed out' );
		$order->shouldReceive( 'get_meta' )
			->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_ATTEMPTS )
			->andReturn( '2' );
		$order->shouldReceive( 'get_meta' )
			->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_FAILED )
			->andReturn( '2026-01-15T10:00:00+00:00' );
		$order->shouldReceive( 'get_date_created' )->andReturn( $date_created );
		$order->shouldReceive( 'get_billing_first_name' )->andReturn( 'John' );
		$order->shouldReceive( 'get_billing_last_name' )->andReturn( 'Doe' );

		$order->shouldReceive( 'get_meta' )
			->with( Kunaki_Order_Fulfillment::META_KUNAKI_STATUS )
			->andReturn( '' );
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );

		Functions\expect( 'wc_get_orders' )->times( 3 )->andReturn( array( $order ), array(), array() );
		Functions\when( 'get_option' )->justReturn( 'Y-m-d' );

		ob_start();
		$retry_queue->render_page();
		$html = ob_get_clean();

		$this->assertStringContainsString( '(1)', $html );
		$this->assertStringContainsString( '<table', $html );
		$this->assertStringContainsString( '#100', $html );
		$this->assertStringContainsString( 'Connection timed out', $html );
		$this->assertStringContainsString( 'John Doe', $html );
		$this->assertStringContainsString( 'Retry', $html );
		$this->assertStringContainsString( 'Retrying automatically', $html );
	}

	public function test_render_page_lists_exhausted_and_declined_orders() {
		$retry_queue = new Kunaki_Retry_Queue();

		$exhausted = $this->create_listed_order( 100, 'processing', array(
			Kunaki_Order_Fulfillment::META_KUNAKI_SUBMITTED       => '',
			Kunaki_Order_Fulfillment::META_FULFILLMENT_EXHAUSTED  => 'yes',
			Kunaki_Order_Fulfillment::META_FULFILLMENT_ERROR      => '',
			Kunaki_Order_Fulfillment::META_FULFILLMENT_LAST_ERROR => 'Invalid product ID',
		) );
		$declined  = $this->create_listed_order( 200, 'on-hold', array(
			Kunaki_Order_Fulfillment::META_KUNAKI_STATUS => 'DECLINED',
		) );

		// Retrying query: none. Exhausted query: one. Declined query: one, plus a duplicate.
		Functions\expect( 'wc_get_orders' )->times( 3 )
			->andReturn( array(), array( $exhausted ), array( $declined, $exhausted ) );
		Functions\when( 'get_option' )->justReturn( 'Y-m-d' );

		ob_start();
		$retry_queue->render_page();
		$html = ob_get_clean();

		$this->assertStringContainsString( '(2)', $html );
		$this->assertStringContainsString( 'Retries exhausted', $html );
		$this->assertStringContainsString( 'Invalid product ID', $html );
		$this->assertStringContainsString( 'data-order-id="100"', $html );
		$this->assertStringContainsString( 'Declined by Kunaki', $html );
		// On-hold declined order: guidance instead of a button that would fail.
		$this->assertStringNotContainsString( 'data-order-id="200"', $html );
		$this->assertStringContainsString( 'Change the order status to Processing', $html );
		// Newest first.
		$this->assertLessThan( strpos( $html, '#100' ), strpos( $html, '#200' ) );
	}

	public function test_prepare_for_retry_resubmits_declined_order() {
		$this->create_retry_order( array(
			'_kunaki_order_status' => 'DECLINED',
			'_kunaki_order_id'     => 'KUNOLD',
			'_kunaki_submitted'    => 'yes',
			'_kunaki_tracking_id'  => '1Z999',
		), true );

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertTrue( $result );
		// The declined order's details are gone, and the new Kunaki order is recorded.
		$this->assertSame( 'KUN777', $this->saved['_kunaki_order_id'] );
		$this->assertArrayNotHasKey( '_kunaki_order_status', $this->saved );
		$this->assertArrayNotHasKey( '_kunaki_tracking_id', $this->saved );
		$this->assertStringContainsString( 'KUNOLD', implode( ' ', $this->notes ) );
	}

	public function test_prepare_for_retry_rejects_declined_order_not_in_processing() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_status' )->andReturn( 'on-hold' );
		$order->shouldNotReceive( 'delete_meta_data' );

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'invalid_status', $result->get_error_code() );
	}

	public function test_render_page_clears_the_catch_up_notice() {
		$retry_queue = new Kunaki_Retry_Queue();
		Functions\expect( 'wc_get_orders' )->times( 3 )->andReturn( array() );

		ob_start();
		$retry_queue->render_page();
		ob_end_clean();

		// The notice links here, so opening this page answers it.
		$this->assertContains( 'kunaki_wc_catch_up_notice', $this->deleted_options );
	}

	// --- Retry on an order with no Kunaki shipping choice ---

	public function test_retry_sends_a_flagged_order_with_the_cheapest_kunaki_shipping() {
		$this->create_retry_order( self::HELD_WITHOUT_SHIPPING );

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertTrue( $result );
		$this->assertCount( 2, $this->requests );

		// First Kunaki is asked what it offers for this address and these discs.
		$this->assertStringStartsWith( '<ShippingOptions>', $this->requests[0] );
		$this->assertStringContainsString( '<Country>United States</Country>', $this->requests[0] );
		$this->assertStringContainsString( '<State_Province>CA</State_Province>', $this->requests[0] );
		$this->assertStringContainsString( '<PostalCode>90210</PostalCode>', $this->requests[0] );
		$this->assertStringContainsString( '<ProductId>PXZZ111111</ProductId><Quantity>1</Quantity>', $this->requests[0] );

		// Then the order goes out with the cheaper option, although it was listed second.
		$this->assertStringStartsWith( '<Order>', $this->requests[1] );
		$this->assertStringContainsString( '<ShippingDescription>USPS First Class Mail</ShippingDescription>', $this->requests[1] );
		$this->assertStringNotContainsString( 'UPS Ground', $this->requests[1] );

		$this->assertSame( 'USPS First Class Mail', $this->meta['_kunaki_chosen_shipping'] );
		$this->assertSame( 'yes', $this->meta['_kunaki_submitted'] );

		// The note says what was used, how long it takes and what Kunaki charges.
		$notes = implode( "\n", $this->notes );
		$this->assertStringContainsString( 'Sending it with the cheapest Kunaki option for its address: USPS First Class Mail (2-5 business days), Kunaki price 6.29.', $notes );
	}

	public function test_the_retry_note_shows_kunakis_name_and_delivery_time_for_the_option_as_text() {
		// WooCommerce prints an order note on the order screen with links and
		// images left in, so markup in either would be shown as markup.
		$name = 'USPS First Class Mail<img src=x onerror=alert(1)>';
		$time = '2-5 business days <a href="https://evil.example/pay">confirm your card</a>';

		$this->create_retry_order( self::HELD_WITHOUT_SHIPPING );
		// Escaped in the XML, so the parser hands back real markup.
		$this->shipping_response = '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText>'
			. '<Option><Description>' . htmlspecialchars( $name, ENT_XML1 ) . '</Description><DeliveryTime>' . htmlspecialchars( $time, ENT_XML1 ) . '</DeliveryTime><Price>6.29</Price></Option>'
			. '</Response>';

		$this->assertTrue( $this->fulfillment->prepare_for_retry( 100 ) );

		$note = implode( "\n", array_filter( $this->notes, function ( $note ) {
			return false !== strpos( $note, 'Sending it with the cheapest Kunaki option' );
		} ) );
		$this->assertStringContainsString(
			'USPS First Class Mail&lt;img src=x onerror=alert(1)&gt; (2-5 business days &lt;a href=&quot;https://evil.example/pay&quot;&gt;confirm your card&lt;/a&gt;), Kunaki price 6.29.',
			$note
		);
		$this->assertStringNotContainsString( '<img', $note );
		$this->assertStringNotContainsString( '<a ', $note );

		// The name goes back to Kunaki with the order and has to match, so it
		// is kept and sent exactly as it came.
		$this->assertSame( $name, $this->meta['_kunaki_chosen_shipping'] );
		$this->assertStringContainsString( '<ShippingDescription>' . esc_xml( $name ) . '</ShippingDescription>', $this->requests[1] );
	}

	public function test_retry_keeps_the_first_of_two_equally_cheap_options() {
		$this->create_retry_order( self::HELD_WITHOUT_SHIPPING );
		$this->shipping_response = '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText>'
			. '<Option><Description>Listed First</Description><DeliveryTime>3 days</DeliveryTime><Price>6.29</Price></Option>'
			. '<Option><Description>Listed Second</Description><DeliveryTime>2 days</DeliveryTime><Price>6.29</Price></Option>'
			. '</Response>';

		$this->assertTrue( $this->fulfillment->prepare_for_retry( 100 ) );

		$this->assertSame( 'Listed First', $this->meta['_kunaki_chosen_shipping'] );
	}

	public function test_retry_looks_the_options_up_again_when_a_choice_is_already_stored() {
		// An earlier Retry chose shipping, then the submission failed. Prices or
		// the address may have changed since, so this click asks again.
		$this->create_retry_order( self::HELD_WITHOUT_SHIPPING + array( '_kunaki_chosen_shipping' => 'UPS Ground' ) );

		$this->assertTrue( $this->fulfillment->prepare_for_retry( 100 ) );

		$this->assertStringStartsWith( '<ShippingOptions>', $this->requests[0] );
		$this->assertSame( 'USPS First Class Mail', $this->meta['_kunaki_chosen_shipping'] );
		$this->assertStringContainsString( '<ShippingDescription>USPS First Class Mail</ShippingDescription>', $this->requests[1] );
	}

	/**
	 * @dataProvider failed_lookups
	 */
	public function test_retry_leaves_the_order_untouched_when_no_shipping_can_be_chosen( $shipping_response, $country, $expected_code, $expected_requests ) {
		$this->create_retry_order( self::HELD_WITHOUT_SHIPPING, false, $country );
		$this->shipping_response = $shipping_response;
		$before                  = $this->meta;

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $expected_code, $result->get_error_code() );
		$this->assertNotSame( '', $result->get_error_message() );

		// The order keeps its failure record, so it stays on the Failures page.
		// Had the retry budget been reset first, it would now have no record at all.
		$this->assertSame( $before, $this->meta );
		$this->assertSame( 0, $this->saves );
		$this->assertSame( array(), $this->notes );

		// Nothing was sent.
		$this->assertCount( $expected_requests, $this->requests );
		foreach ( $this->requests as $request ) {
			$this->assertStringStartsNotWith( '<Order>', $request );
		}
	}

	public function failed_lookups() {
		return array(
			'Kunaki unreachable'  => array( new WP_Error( 'http_request_failed', 'Could not resolve host: kunaki.com' ), 'US', 'http_request_failed', 1 ),
			'no options offered'  => array( '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText></Response>', 'US', 'kunaki_no_shipping_options', 1 ),
			'only nameless options' => array( '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText><Option><Description></Description><DeliveryTime>2 days</DeliveryTime><Price>1.00</Price></Option></Response>', 'US', 'kunaki_no_shipping_options', 1 ),
			// Kunaki would answer with no options, so it isn't asked.
			'unsupported country' => array( self::TWO_SHIPPING_OPTIONS, 'BR', 'kunaki_no_shipping_options', 0 ),
		);
	}

	/**
	 * Kunaki ships to Australia, but this store doesn't. The message mustn't
	 * say Kunaki doesn't ship there.
	 */
	public function test_retry_to_a_country_the_store_took_off_asks_kunaki_nothing() {
		$this->create_retry_order( self::HELD_WITHOUT_SHIPPING, false, 'AU' );
		$this->shipping_response = self::TWO_SHIPPING_OPTIONS;
		Filters\expectApplied( 'kunaki_wc_supported_countries' )->andReturnUsing( function ( $countries ) {
			return array_values( array_diff( $countries, array( 'AU' ) ) );
		} );

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'kunaki_no_shipping_options', $result->get_error_code() );
		$this->assertSame( "Discs can't be shipped to this order's country, so it can't be sent to Kunaki.", $result->get_error_message() );
		$this->assertSame( array(), $this->requests );
	}

	public function test_failed_lookup_on_a_declined_order_leaves_the_old_kunaki_order_in_place() {
		// Sent once with a chosen option, then declined by Kunaki.
		$this->create_retry_order( array(
			'_kunaki_order_status'    => 'DECLINED',
			'_kunaki_order_id'        => 'KUNOLD',
			'_kunaki_submitted'       => 'yes',
			'_kunaki_needs_shipping'  => 'yes',
			'_kunaki_chosen_shipping' => 'USPS First Class Mail',
		) );
		$this->shipping_response = new WP_Error( 'http_request_failed', 'Could not resolve host: kunaki.com' );
		$before                  = $this->meta;

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $before, $this->meta, 'Nothing about the declined order may change, not even in memory.' );
		$this->assertSame( 0, $this->saves );
	}

	public function test_first_retry_on_an_order_that_failed_before_this_version_only_explains() {
		// What 1.4.0 left on an order with no Kunaki shipping line. Its message
		// never said Retry would choose shipping, so this click must not.
		$this->create_retry_order( array(
			'_kunaki_fulfillment_exhausted'  => 'yes',
			'_kunaki_fulfillment_last_error' => 'No matching Kunaki shipping method found on this order.',
			'_kunaki_fulfillment_failed_at'  => '2026-01-15T10:00:00+00:00',
		) );

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'retry_failed', $result->get_error_code() );
		// The admin is told what the next click will do. (This used to be blank:
		// a permanent failure keeps its message under LAST_ERROR.)
		$this->assertStringContainsString( 'cheapest', $result->get_error_message() );

		// Nothing was asked of Kunaki and nothing was sent.
		$this->assertSame( array(), $this->requests );
		$this->assertArrayNotHasKey( '_kunaki_chosen_shipping', $this->meta );

		// The order is held again, now with the new message and the flag.
		$this->assertSame( 'yes', $this->meta['_kunaki_fulfillment_exhausted'] );
		$this->assertStringContainsString( 'cheapest', $this->meta['_kunaki_fulfillment_last_error'] );
		$this->assertSame( 'yes', $this->meta['_kunaki_needs_shipping'] );

		// So the second click sends it.
		$this->assertTrue( $this->fulfillment->prepare_for_retry( 100 ) );
		$this->assertStringContainsString( '<ShippingDescription>USPS First Class Mail</ShippingDescription>', end( $this->requests ) );
	}

	/**
	 * @dataProvider flag_states
	 */
	public function test_retry_never_looks_up_shipping_for_an_order_that_has_a_kunaki_shipping_line( $flag ) {
		$meta = array(
			'_kunaki_fulfillment_exhausted'  => 'yes',
			'_kunaki_fulfillment_last_error' => 'Connection timed out',
		);
		if ( '' !== $flag ) {
			$meta['_kunaki_needs_shipping'] = $flag;
		}
		$this->create_retry_order( $meta, true );

		$this->assertTrue( $this->fulfillment->prepare_for_retry( 100 ) );

		// One request: the order itself, with what the customer chose at checkout.
		$this->assertCount( 1, $this->requests );
		$this->assertStringStartsWith( '<Order>', $this->requests[0] );
		$this->assertStringContainsString( '<ShippingDescription>USPS Priority</ShippingDescription>', $this->requests[0] );
		$this->assertArrayNotHasKey( '_kunaki_chosen_shipping', $this->meta );
	}

	public function flag_states() {
		return array(
			'not flagged' => array( '' ),
			'flagged'     => array( 'yes' ),
		);
	}

	public function test_retry_on_an_order_whose_discs_were_all_refunded_says_so_and_takes_it_off_the_list() {
		// Held by the catch-up scan. Its disc was refunded before anyone clicked Retry.
		$this->refunded = -1;
		$this->create_retry_order( array(
			'_kunaki_fulfillment_exhausted'  => 'yes',
			'_kunaki_fulfillment_last_error' => 'This order was paid while the Kunaki plugin was inactive.',
			'_kunaki_fulfillment_failed_at'  => '2026-01-15T10:00:00+00:00',
		), true );

		$result = $this->fulfillment->prepare_for_retry( 100 );

		// The admin is told why nothing happened. (This used to be a blank message.)
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'nothing_to_send', $result->get_error_code() );
		$this->assertStringContainsString( 'has been refunded', $result->get_error_message() );

		// Nothing was asked of Kunaki and nothing was sent.
		$this->assertSame( array(), $this->requests );

		// It no longer needs anyone, so it leaves the Failures page.
		$this->assertSame( array(), $this->meta );
		$this->assertSame( 1, $this->saves );
		$this->assertStringContainsString( 'Every Kunaki disc on this order has been refunded', implode( "\n", $this->notes ) );
	}

	public function test_retry_on_a_flagged_order_whose_discs_were_all_refunded_looks_nothing_up() {
		$this->refunded = -1;
		$this->create_retry_order( self::HELD_WITHOUT_SHIPPING );

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertSame( 'nothing_to_send', $result->get_error_code() );
		$this->assertSame( array(), $this->requests );
		$this->assertArrayNotHasKey( '_kunaki_chosen_shipping', $this->meta );
	}

	public function test_retry_on_a_declined_order_whose_discs_were_all_refunded_changes_nothing() {
		$this->refunded = -1;
		$this->create_retry_order( array(
			'_kunaki_order_status' => 'DECLINED',
			'_kunaki_order_id'     => 'KUNOLD',
			'_kunaki_submitted'    => 'yes',
		), true );
		$before = $this->meta;

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertSame( 'nothing_to_send', $result->get_error_code() );
		// What Kunaki said about the old order is not this click's to clear.
		$this->assertSame( $before, $this->meta );
		$this->assertSame( 0, $this->saves );
		$this->assertSame( array(), $this->requests );
	}

	public function test_retry_sends_what_is_left_after_a_partial_refund() {
		// Three copies ordered, one refunded while the order waited.
		$this->quantity = 3;
		$this->refunded = -1;
		$this->create_retry_order( self::HELD_WITHOUT_SHIPPING );

		$this->assertTrue( $this->fulfillment->prepare_for_retry( 100 ) );

		// Rates are asked for, and the order is placed, for the two that are left.
		$this->assertCount( 2, $this->requests );
		$this->assertStringContainsString( '<ProductId>PXZZ111111</ProductId><Quantity>2</Quantity>', $this->requests[0] );
		$this->assertStringContainsString( '<ProductId>PXZZ111111</ProductId><Quantity>2</Quantity>', $this->requests[1] );
	}

	public function test_retry_lookup_sends_no_state_outside_the_us_and_canada() {
		// Kunaki only accepts a state or province for US and CA addresses.
		$this->create_retry_order( self::HELD_WITHOUT_SHIPPING, false, 'GB' );

		$this->assertTrue( $this->fulfillment->prepare_for_retry( 100 ) );

		$this->assertStringContainsString( '<Country>United Kingdom</Country>', $this->requests[0] );
		$this->assertStringContainsString( '<State_Province></State_Province>', $this->requests[0] );
	}

	public function test_retry_makes_no_lookup_for_an_order_with_no_discs() {
		$this->create_retry_order( self::HELD_WITHOUT_SHIPPING );
		// The product is no longer linked to a Kunaki disc.
		Functions\when( 'get_post_meta' )->justReturn( '' );

		$result = $this->fulfillment->prepare_for_retry( 100 );

		// There is nothing to send, so nothing to ask Kunaki about.
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( array(), $this->requests );
		$this->assertArrayNotHasKey( '_kunaki_chosen_shipping', $this->meta );
	}

	public function test_retry_on_an_already_submitted_order_makes_no_lookup() {
		$this->create_retry_order( array(
			'_kunaki_submitted'      => 'yes',
			'_kunaki_needs_shipping' => 'yes',
		) );

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'already_submitted', $result->get_error_code() );
		$this->assertSame( array(), $this->requests );
	}

	// --- Helpers ---

	/**
	 * A Processing disc order that keeps its meta in $this->meta, with Kunaki's
	 * HTTP endpoint faked, so a test can see what a Retry wrote, saved and sent.
	 *
	 * @param array  $meta         The order's meta before the Retry.
	 * @param bool   $kunaki_line  Whether the order has a Kunaki shipping line from checkout.
	 * @param string $country_code Shipping country.
	 */
	private function create_retry_order( array $meta, $kunaki_line = false, $country_code = 'US' ) {
		$test        = $this;
		$this->meta  = $meta;
		$this->saved = $meta;

		$item = Mockery::mock( 'WC_Order_Item_Product' );
		$item->shouldReceive( 'get_product_id' )->andReturn( 42 );
		$item->shouldReceive( 'get_variation_id' )->andReturn( 0 );
		$item->shouldReceive( 'get_quantity' )->andReturnUsing( function () use ( $test ) {
			return $test->quantity;
		} );
		$item->shouldReceive( 'get_id' )->andReturn( 12 );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order->shouldReceive( 'get_items' )->andReturn( array( $item ) );
		$order->shouldReceive( 'get_qty_refunded_for_item' )->with( 12 )->andReturnUsing( function () use ( $test ) {
			return $test->refunded;
		} );
		$order->shouldReceive( 'get_meta' )->andReturnUsing( function ( $key ) use ( $test ) {
			return isset( $test->meta[ $key ] ) ? $test->meta[ $key ] : '';
		} );
		$order->shouldReceive( 'update_meta_data' )->andReturnUsing( function ( $key, $value ) use ( $test ) {
			$test->meta[ $key ] = $value;
		} );
		$order->shouldReceive( 'delete_meta_data' )->andReturnUsing( function ( $key ) use ( $test ) {
			unset( $test->meta[ $key ] );
		} );
		$order->shouldReceive( 'save' )->andReturnUsing( function () use ( $test ) {
			$test->saves++;
			$test->saved    = $test->meta;
			$test->events[] = 'save';
		} );
		$order->shouldReceive( 'save_meta_data' )->andReturnUsing( function () use ( $test ) {
			if ( $test->save_meta_throws ) {
				throw $test->save_meta_throws;
			}
			$test->saves++;
			$test->saved    = $test->meta;
			$test->events[] = 'save';
		} );
		$order->shouldReceive( 'add_order_note' )->andReturnUsing( function ( $note ) use ( $test ) {
			$test->notes[] = $note;
		} );

		if ( $kunaki_line ) {
			$this->setup_shipping_methods_on_order( $order );
		} else {
			// What the customer picked while the plugin was inactive.
			$other = Mockery::mock( 'WC_Order_Item_Shipping' );
			$other->shouldReceive( 'get_method_id' )->andReturn( 'flat_rate' );
			$order->shouldReceive( 'get_shipping_methods' )->andReturn( array( $other ) );
		}
		$this->setup_address_on_order( $order, $country_code );

		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'get_post_meta' )->justReturn( 'PXZZ111111' );
		Functions\when( 'get_option' )->justReturn( 'no' );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		$this->mock_wpdb_lock( true );

		Functions\when( 'wp_remote_post' )->alias( function ( $url, $args ) use ( $test ) {
			$body             = (string) $args['body'];
			$test->requests[] = $body;
			if ( 0 === strpos( $body, '<ShippingOptions' ) ) {
				return $test->shipping_response instanceof WP_Error
					? $test->shipping_response
					: array( 'body' => $test->shipping_response );
			}
			return array( 'body' => '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText><OrderId>KUN777</OrderId></Response>' );
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( function ( $response ) {
			return $response['body'];
		} );

		return $order;
	}

	private function create_listed_order( $id, $status, $meta ) {
		$meta += array(
			Kunaki_Order_Fulfillment::META_KUNAKI_STATUS          => '',
			Kunaki_Order_Fulfillment::META_KUNAKI_SUBMITTED       => 'yes',
			Kunaki_Order_Fulfillment::META_FULFILLMENT_EXHAUSTED  => '',
			Kunaki_Order_Fulfillment::META_FULFILLMENT_ERROR      => '',
			Kunaki_Order_Fulfillment::META_FULFILLMENT_LAST_ERROR => '',
			Kunaki_Order_Fulfillment::META_FULFILLMENT_ATTEMPTS   => '',
			Kunaki_Order_Fulfillment::META_FULFILLMENT_FAILED     => '',
		);
		$date_created = Mockery::mock( 'WC_DateTime' );
		$date_created->shouldReceive( 'date_i18n' )->andReturn( '2026-01-15' );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( $id );
		$order->shouldReceive( 'get_status' )->andReturn( $status );
		$order->shouldReceive( 'get_edit_order_url' )->andReturn( "https://example.com/order/{$id}" );
		$order->shouldReceive( 'get_date_created' )->andReturn( $date_created );
		$order->shouldReceive( 'get_billing_first_name' )->andReturn( 'Jane' );
		$order->shouldReceive( 'get_billing_last_name' )->andReturn( 'Roe' );
		$order->shouldReceive( 'get_meta' )->andReturnUsing( function ( $key ) use ( $meta ) {
			return $meta[ $key ];
		} );
		return $order;
	}

	private function create_order_mock() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		return $order;
	}

	private function create_submittable_order( $items = null ) {
		if ( null === $items ) {
			$item = Mockery::mock( 'WC_Order_Item_Product' );
			$item->shouldReceive( 'get_product_id' )->andReturn( 42 );
			$item->shouldReceive( 'get_variation_id' )->andReturn( 0 );
			$item->shouldReceive( 'get_quantity' )->andReturn( 1 );
			$item->shouldReceive( 'get_id' )->andReturn( 13 );
			$items = array( $item );
		}

		$order = $this->create_order_mock();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' )->byDefault();
		// A send saves the Kunaki order ID on its own before it marks the order sent.
		$order->shouldReceive( 'save_meta_data' )->zeroOrMoreTimes()->byDefault();
		$order->shouldReceive( 'get_items' )->andReturn( $items );
		$order->shouldReceive( 'get_qty_refunded_for_item' )->andReturn( 0 );

		$this->mock_wpdb_lock( true );

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );

		return $order;
	}

	private function create_full_order_mock( $kunaki_id, $country_code = 'US', $state = 'CA' ) {
		$order = $this->create_submittable_order();

		Functions\expect( 'get_post_meta' )
			->with( 42, '_kunaki_product_id', true )
			->andReturn( $kunaki_id );

		$this->setup_shipping_methods_on_order( $order );
		$this->setup_address_on_order( $order, $country_code, $state );

		return $order;
	}

	private function setup_shipping_methods_on_order( $order ) {
		$shipping_item = Mockery::mock( 'WC_Order_Item_Shipping' );
		$shipping_item->shouldReceive( 'get_method_id' )->andReturn( 'kunaki_shipping' );
		$shipping_item->shouldReceive( 'get_meta' )
			->with( 'kunaki_shipping_description' )->andReturn( 'USPS Priority' );

		$order->shouldReceive( 'get_shipping_methods' )->andReturn( array( $shipping_item ) );
	}

	private function setup_address_on_order( $order, $country_code = 'US', $state = 'CA' ) {
		$countries_obj = Mockery::mock( 'WC_Countries' );
		$countries_obj->shouldReceive( 'get_countries' )->andReturn( array(
			'US' => 'United States', 'CA' => 'Canada', 'GB' => 'United Kingdom',
		) );

		$wc = Mockery::mock( 'WooCommerce' );
		$wc->countries = $countries_obj;
		Functions\when( 'WC' )->justReturn( $wc );

		$order->shouldReceive( 'get_shipping_country' )->andReturn( $country_code );
		$order->shouldReceive( 'get_shipping_state' )->andReturn( $state );
		$order->shouldReceive( 'get_shipping_first_name' )->andReturn( 'John' );
		$order->shouldReceive( 'get_shipping_last_name' )->andReturn( 'Doe' );
		$order->shouldReceive( 'get_shipping_company' )->andReturn( '' );
		$order->shouldReceive( 'get_shipping_address_1' )->andReturn( '123 Main St' );
		$order->shouldReceive( 'get_shipping_address_2' )->andReturn( '' );
		$order->shouldReceive( 'get_shipping_city' )->andReturn( 'Beverly Hills' );
		$order->shouldReceive( 'get_shipping_postcode' )->andReturn( '90210' );
	}

	/**
	 * Kunaki's answer to the next order sent: a WP_Error, or a response body.
	 * Records the send, and what had been saved on the order at that moment:
	 * what a request killed while waiting for Kunaki leaves behind.
	 */
	private function kunaki_answers( $answer ) {
		$test = $this;
		Functions\when( 'wp_remote_post' )->alias( function () use ( $test, $answer ) {
			$test->saved_at_send = $test->saved;
			$test->events[]      = 'send';
			return is_wp_error( $answer ) ? $answer : array( 'body' => $answer );
		} );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( is_wp_error( $answer ) ? '' : $answer );
	}

	/**
	 * @param bool     $acquired    Whether the lock INSERT wins.
	 * @param int|null $lock_expiry The expiry an existing lock row holds, or null for none.
	 */
	private function mock_wpdb_lock( $acquired = true, $lock_expiry = null ) {
		$wpdb = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function ( $query, ...$args ) {
			return 'prepared_query' . ( $args ? ':' . $args[0] : '' );
		} );
		$wpdb->shouldReceive( 'query' )->andReturn( $acquired ? 1 : 0 );
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing( function ( $prepared ) use ( $lock_expiry ) {
			return null !== $lock_expiry && 0 === strpos( (string) $prepared, 'prepared_query:_kunaki_lock_' ) ? (string) $lock_expiry : null;
		} );
		$wpdb->shouldReceive( 'delete' )->andReturn( true );
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() );
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( function ( $text ) { return $text; } );

		$GLOBALS['wpdb'] = $wpdb;
	}

	/**
	 * This test's saves land. Its order is built from strict mocks, which can't
	 * be read back after a save, so the read-back is answered yes.
	 */
	private function saves_land() {
		FulfillmentWithReadBack::$read_back = function () {
			return true;
		};
	}
}
