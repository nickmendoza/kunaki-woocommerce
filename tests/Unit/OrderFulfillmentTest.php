<?php

namespace Kunaki\Tests\Unit;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mockery;
use Kunaki_Order_Fulfillment;
use Kunaki_Retry_Queue;
use WP_Error;

class OrderFulfillmentTest extends KunakiTestCase {

	/** @var Kunaki_Order_Fulfillment */
	private $fulfillment;

	/** @var int How many times create_waiting_order()'s order had its meta saved. */
	public $meta_saves = 0;

	/** @var bool Whether saving that order's meta throws. */
	public $meta_save_throws = false;

	/** @var bool Whether saving that order as a whole throws. */
	public $save_throws = false;

	/** @var bool Whether adding a note to that order throws. */
	public $note_throws = false;

	/** @var int[] Order IDs passed to clean_post_cache(). */
	public $cleaned_posts = array();

	/** @var int How many times create_waiting_order()'s order was saved as a whole. */
	public $order_saves = 0;

	/** @var array[] The arguments of each order note added to that order. */
	public $note_args = array();

	/** @var bool Whether create_order_with_refunds()'s order has no Kunaki shipping line. */
	public $no_kunaki_shipping_line = false;

	/** Kunaki's answer to a status request for its order 567129. */
	const STATUS_ANSWER = '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText><OrderId>567129</OrderId><OrderStatus>PROCESSING</OrderStatus><TrackingType>NA</TrackingType><TrackingId>NA</TrackingId></Response>';

	/** The statuses WooCommerce lists. The trash is not one of them. */
	const ORDER_STATUSES = array( 'wc-processing' => 'Processing', 'wc-on-hold' => 'On hold', 'wc-completed' => 'Completed' );

	/** The private note left on a held order that something other than Retry met. */
	const HELD_NOTE = 'This order was not sent to Kunaki: it is held, waiting for you. Its Kunaki Fulfillment box says why. Retry it there to send it, or, if Kunaki already has it, enter its Kunaki order ID there.';

	/** What a hold leaves on an order: it isn't known whether Kunaki has it. */
	const HELD = array(
		'_kunaki_fulfillment_exhausted'  => 'yes',
		'_kunaki_fulfillment_last_error' => "An automatic send of this order to Kunaki started at 2026-12-01 14:02 and stopped before Kunaki's answer was recorded.",
		'_kunaki_fulfillment_failed_at'  => '2026-12-01T14:07:00+00:00',
		'_kunaki_fulfillment_attempts'   => 1,
	);

	protected function set_up() {
		parent::set_up();
		$this->fulfillment      = new FulfillmentWithReadBack();
		$this->meta_saves       = 0;
		$this->meta_save_throws = false;
		$this->save_throws      = false;
		$this->cleaned_posts    = array();
		$this->order_saves      = 0;
		$this->note_args        = array();

		FulfillmentWithReadBack::$read_back = null;
		FulfillmentWithReadBack::$asked     = array();

		$test = $this;
		Functions\when( 'clean_post_cache' )->alias( function ( $id ) use ( $test ) {
			$test->cleaned_posts[] = $id;
		} );
		// Retry's hold message carries the time it was started.
		Functions\when( 'wp_date' )->justReturn( '2026-12-01 14:02' );

		Functions\when( 'wc_get_logger' )->justReturn(
			Mockery::mock( 'WC_Logger' )->shouldIgnoreMissing()
		);
	}

	protected function tear_down() {
		unset( $GLOBALS['wpdb'], $_POST['order_id'], $_POST['kunaki_order_id'] );
		parent::tear_down();
	}

	public function test_init_registers_hooks() {
		Functions\expect( 'add_action' )
			->once()->with( 'woocommerce_order_status_processing', array( $this->fulfillment, 'queue_order_submission' ), 10, 1 );
		Functions\expect( 'add_action' )
			->once()->with( 'kunaki_wc_submit_order', array( $this->fulfillment, 'run_queued_submission' ), 10, 1 );
		Functions\expect( 'add_action' )
			->once()->with( 'woocommerce_admin_order_data_after_shipping_address', Mockery::type( 'array' ) );
		Functions\expect( 'add_action' )
			->once()->with( 'kunaki_wc_retry_failed_orders', Mockery::type( 'array' ) );

		$this->fulfillment->init();
	}

	public function test_processing_hook_queues_background_submission_instead_of_calling_api() {
		Functions\expect( 'as_next_scheduled_action' )->once()
			->with( 'kunaki_wc_submit_order', array( 'order_id' => 100 ), 'kunaki-woocommerce' )
			->andReturn( false );
		Functions\expect( 'as_enqueue_async_action' )->once()
			->with( 'kunaki_wc_submit_order', array( 'order_id' => 100 ), 'kunaki-woocommerce' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );
		// No order load, no API call during checkout.
		Functions\expect( 'wc_get_order' )->never();
		Functions\expect( 'wp_remote_post' )->never();

		$this->fulfillment->queue_order_submission( 100 );
	}

	public function test_processing_hook_does_not_queue_duplicate_submission() {
		Functions\expect( 'as_next_scheduled_action' )->once()->andReturn( true );
		Functions\expect( 'as_enqueue_async_action' )->never();

		$this->fulfillment->queue_order_submission( 100 );
	}

	public function test_queued_submission_exception_records_retryable_failure() {
		$this->saves_land();
		$order = $this->create_order_mock();
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );
		// First get_meta('_kunaki_submitted') call throws inside handle_order_processing;
		// the handler then re-checks it before recording the failure.
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )
			->andReturnUsing( function () {
				static $calls = 0;
				if ( 0 === $calls++ ) {
					throw new \RuntimeException( 'Unexpected' );
				}
				return '';
			} );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' );
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_error', 'Unexpected' )->once();
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		// A retryable failure clears any held state: the order is retrying.
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_exhausted' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_last_error' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();
		$order->shouldReceive( 'add_order_note' )->once();

		// It threw before the send was recorded: no record.
		$this->mock_wpdb_send_rows();
		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->fulfillment->run_queued_submission( 100 );
		$this->assertContains( 100, $this->cleaned_posts, 'The order is read past the cache before the failure is recorded.' );
	}

	public function test_queued_submission_that_threw_after_its_send_was_recorded_leaves_the_order_to_the_retry_cron() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta );
		Functions\when( 'wp_remote_post' )->alias( function () use ( $db ) {
			$db->log[] = 'request';
			throw new \RuntimeException( 'A filter on the request blew up.' );
		} );

		$this->fulfillment->run_queued_submission( 100 );

		// Not made retrying: whether Kunaki got the order is unknown.
		$this->assertArrayHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_error', $meta );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_attempts', $meta );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );

		// The next retry cron run holds it, and sends nothing.
		Functions\when( 'wc_get_orders' )->justReturn( array() );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->once()->with( 100, 'interrupted_send', Mockery::type( 'string' ) );

		$this->fulfillment->retry_failed_orders();

		$this->assert_held_as_interrupted( $meta );
		$this->assertSame( 1, count( array_keys( $db->log, 'request', true ) ) );
		$this->assertSame( array(), $db->rows );
	}

	public function test_queued_submission_that_threw_does_not_undo_a_hold_the_retry_cron_made_first() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta );
		// The retry cron holds the order between this send's lock release and
		// its catch: the hold is saved, then the record deleted. Done here, just
		// before the throw, it leaves the catch the same state to read.
		Functions\when( 'wp_remote_post' )->alias( function () use ( $db, $meta ) {
			$meta['_kunaki_fulfillment_exhausted']  = 'yes';
			$meta['_kunaki_fulfillment_last_error'] = "An automatic send of this order to Kunaki started at 2026-12-01 14:02 and stopped before Kunaki's answer was recorded.";
			unset( $db->rows['_kunaki_sending_100'] );
			throw new \RuntimeException( 'A filter on the request blew up.' );
		} );

		$this->fulfillment->run_queued_submission( 100 );

		// Still held: made retrying, the retry cron would send it again.
		$this->assertSame( 'yes', isset( $meta['_kunaki_fulfillment_exhausted'] ) ? $meta['_kunaki_fulfillment_exhausted'] : '' );
		$this->assertStringContainsString( 'stopped before', $meta['_kunaki_fulfillment_last_error'] );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_error', $meta );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_attempts', $meta );
	}

	public function test_queued_submission_skips_order_no_longer_processing() {
		$order = $this->create_order_mock();
		$order->shouldReceive( 'get_status' )->andReturn( 'cancelled' );
		$order->shouldNotReceive( 'get_meta' );

		Functions\expect( 'wc_get_order' )->once()->with( 100 )->andReturn( $order );
		Functions\expect( 'wp_remote_post' )->never();

		$this->fulfillment->run_queued_submission( 100 );
	}

	public function test_cancel_after_submission_adds_kunaki_warning_note() {
		$order = $this->create_order_mock();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( 'yes' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_status' )->andReturn( 'PROCESSING' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_id' )->andReturn( 'KUN555' );
		$order->shouldReceive( 'add_order_note' )->once()
			->with( Mockery::pattern( '/KUN555.*cancel it with Kunaki/' ), false );

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );

		$this->fulfillment->note_cancelled_after_submission( 100 );
	}

	/**
	 * @dataProvider final_kunaki_statuses
	 */
	public function test_cancel_after_kunaki_final_status_adds_no_note( $status ) {
		$order = $this->create_order_mock();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( 'yes' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_status' )->andReturn( $status );
		$order->shouldNotReceive( 'add_order_note' );

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );

		$this->fulfillment->note_cancelled_after_submission( 100 );
	}

	public function final_kunaki_statuses() {
		return array( 'shipped' => array( 'SHIPPED' ), 'declined' => array( 'DECLINED' ) );
	}

	public function test_cancel_of_unsubmitted_order_adds_no_note() {
		$order = $this->create_order_mock();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldNotReceive( 'add_order_note' );

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );

		$this->fulfillment->note_cancelled_after_submission( 100 );
	}

	public function test_partial_refund_after_submission_adds_note() {
		$order = $this->create_order_mock();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( 'yes' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_status' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_id' )->andReturn( 'KUN555' );
		$order->shouldReceive( 'add_order_note' )->once()
			->with( Mockery::pattern( '/KUN555.*refund does not change/' ), false );

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );

		$this->fulfillment->note_partially_refunded_after_submission( 100 );
	}

	public function test_skips_already_submitted_order() {
		$order = $this->create_order_mock();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( 'yes' );
		$order->shouldNotReceive( 'update_meta_data' );

		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->fulfillment->handle_order_processing( 100, $order );
	}

	public function test_skips_order_without_kunaki_products() {
		$order = $this->create_submittable_order();

		Functions\expect( 'get_post_meta' )->with( 42, '_kunaki_product_id', true )->andReturn( '' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$order->shouldNotReceive( 'update_meta_data' );

		$this->fulfillment->handle_order_processing( 100, $order );
	}

	public function test_error_note_when_no_shipping_description() {
		$this->saves_land();
		$order = $this->create_submittable_order();

		Functions\expect( 'get_post_meta' )->with( 42, '_kunaki_product_id', true )->andReturn( 'PXZZ111111' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$order->shouldReceive( 'get_shipping_methods' )->andReturn( array() );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_chosen_shipping' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '' );
		// Permanent: message goes to LAST_ERROR so the order stays out of the retry query.
		// It says what Retry will do, and the flag records that it has been said.
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_last_error', Mockery::pattern( '/No matching Kunaki shipping.*cheapest/' ) )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_needs_shipping', 'yes' )->once();
		// Nothing automatic asks Kunaki for shipping options, or anything else.
		Functions\expect( 'wp_remote_post' )->never();
		$order->shouldNotReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_error', Mockery::any() );
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_error' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_failed_at', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_exhausted', 'yes' )->once();
		$order->shouldNotReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_attempts', Mockery::any() );
		$order->shouldReceive( 'save_meta_data' )->once();
		$order->shouldReceive( 'add_order_note' )
			->once()->with( Mockery::pattern( '/No matching Kunaki shipping/' ), false );

		$this->fulfillment->handle_order_processing( 100, $order );
	}

	public function test_successful_submission_stores_meta() {
		$this->saves_land();
		$order = $this->create_full_order_mock( 'PXZZ111111' );

		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( array( 'body' => '<Response><ErrorCode>0</ErrorCode><OrderId>KUN999</OrderId></Response>' ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->andReturn(
			'<Response><ErrorCode>0</ErrorCode><OrderId>KUN999</OrderId></Response>'
		);
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_order_id', 'KUN999' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_submitted', 'yes' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_all_items', 'yes' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_submitted_at', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_address_hash', Mockery::pattern( '/^[0-9a-f]{32}$/' ) )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_error' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_failed_at' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_attempts' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_exhausted' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_last_error' )->once();
		$order->shouldReceive( 'save' )->once();
		$order->shouldReceive( 'add_order_note' )->with( Mockery::pattern( '/KUN999/' ), false )->once();

		$this->fulfillment->handle_order_processing( 100, $order );

		// The re-check after the lock read the order past this process's cache.
		$this->assertSame( array( 'orders' ), \WC_Cache_Helper::$invalidated );
		$this->assertSame( array( 100 ), $this->cleaned_posts );
	}

	public function test_country_name_strips_parenthetical_code() {
		$this->saves_land();
		$order = $this->create_submittable_order();

		Functions\expect( 'get_post_meta' )
			->with( 42, '_kunaki_product_id', true )
			->andReturn( 'PXZZ111111' );

		$this->setup_shipping_methods_on_order( $order );

		// Override countries to include parenthetical codes.
		$countries_obj = Mockery::mock( 'WC_Countries' );
		$countries_obj->shouldReceive( 'get_countries' )->andReturn( array(
			'US' => 'United States (US)', 'CA' => 'Canada (CA)',
		) );
		$wc = Mockery::mock( 'WooCommerce' );
		$wc->countries = $countries_obj;
		Functions\when( 'WC' )->justReturn( $wc );

		$order->shouldReceive( 'get_shipping_country' )->andReturn( 'US' );
		$order->shouldReceive( 'get_shipping_state' )->andReturn( 'CA' );
		$order->shouldReceive( 'get_shipping_first_name' )->andReturn( 'John' );
		$order->shouldReceive( 'get_shipping_last_name' )->andReturn( 'Doe' );
		$order->shouldReceive( 'get_shipping_company' )->andReturn( '' );
		$order->shouldReceive( 'get_shipping_address_1' )->andReturn( '123 Main St' );
		$order->shouldReceive( 'get_shipping_address_2' )->andReturn( '' );
		$order->shouldReceive( 'get_shipping_city' )->andReturn( 'Beverly Hills' );
		$order->shouldReceive( 'get_shipping_postcode' )->andReturn( '90210' );

		$captured_body = null;
		Functions\expect( 'wp_remote_post' )->once()
			->andReturnUsing( function ( $url, $args ) use ( &$captured_body ) {
				$captured_body = $args['body'];
				return array( 'body' => '<Response><ErrorCode>0</ErrorCode><OrderId>KUN999</OrderId></Response>' );
			} );
		Functions\expect( 'wp_remote_retrieve_response_code' )->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->andReturn(
			'<Response><ErrorCode>0</ErrorCode><OrderId>KUN999</OrderId></Response>'
		);
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save' )->once();
		$order->shouldReceive( 'add_order_note' )->withAnyArgs()->once();

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertStringContainsString( '<Country>United States</Country>', $captured_body );
		$this->assertStringNotContainsString( '(US)', $captured_body );
	}

	public function test_api_failure_adds_error_note() {
		$this->saves_land();
		$order = $this->create_full_order_mock( 'PXZZ111111' );

		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( new WP_Error( 'timeout', 'Connection timed out' ) );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '' );
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_error', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_failed_at', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_attempts', 1 )->once();
		// A retryable failure clears any held state: the order is retrying.
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_exhausted' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_last_error' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();
		$order->shouldReceive( 'add_order_note' )
			->once()->with( Mockery::pattern( '/Connection timed out/' ), false );

		$this->fulfillment->handle_order_processing( 100, $order );
	}

	public function test_submission_uses_variation_kunaki_id() {
		$this->saves_land();
		$item = Mockery::mock( 'WC_Order_Item_Product' );
		$item->shouldReceive( 'get_product_id' )->andReturn( 42 );
		$item->shouldReceive( 'get_variation_id' )->andReturn( 43 );
		$item->shouldReceive( 'get_quantity' )->andReturn( 1 );
		$item->shouldReceive( 'get_id' )->andReturn( 11 );

		$order = $this->create_submittable_order( array( $item ) );

		Functions\when( 'get_post_meta' )->alias( function ( $id ) {
			return array( 42 => 'PXPARENT01', 43 => 'PXVARIANT1' )[ $id ] ?? '';
		} );

		Functions\when( 'get_option' )->alias( function ( $key, $default = '' ) {
			return $default;
		} );

		$sent = '';
		$xml  = '<Response><ErrorCode>0</ErrorCode><OrderId>KUN1</OrderId></Response>';
		Functions\when( 'wp_remote_post' )->alias( function ( $url, $args ) use ( &$sent, $xml ) {
			$sent = $args['body'];
			return array( 'body' => $xml );
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( $xml );
		$this->setup_shipping_methods_on_order( $order );
		$this->setup_address_on_order( $order, 'US', 'CA' );
		$order->shouldIgnoreMissing();

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertStringContainsString( 'PXVARIANT1', $sent );
		$this->assertStringNotContainsString( 'PXPARENT01', $sent );
	}

	public function test_deactivation_hands_queued_orders_to_retry_queue() {
		$this->saves_land();
		$action = Mockery::mock( 'ActionScheduler_Action' );
		$action->shouldReceive( 'get_args' )->andReturn( array( 'order_id' => 100 ) );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order->shouldReceive( 'get_meta' )->with( Kunaki_Order_Fulfillment::META_KUNAKI_SUBMITTED )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_ATTEMPTS )->andReturn( '' );
		$order->shouldReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_FAILED, Mockery::type( 'string' ) )->once();
		// The message says what happens next, which depends on how long the plugin stays off.
		$order->shouldReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_ERROR, Mockery::pattern( '/deactivated.*within a day.*click Retry/' ) )->once();
		// Not Kunaki's fault, so it must not use up a retry attempt.
		$order->shouldNotReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_ATTEMPTS, Mockery::any() );
		// A retryable failure clears any held state: the order is retrying.
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_exhausted' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_last_error' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();
		$order->shouldReceive( 'add_order_note' )->once();

		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\expect( 'as_get_scheduled_actions' )->once()->andReturn( array( $action ) );
		// Hook only: with a group too, Action Scheduler only cancels jobs with no args.
		Functions\expect( 'as_unschedule_all_actions' )->once()->with( 'kunaki_wc_submit_order' );

		$this->fulfillment->park_queued_submissions();
	}

	public function test_deactivation_ignores_orders_not_needing_submission() {
		$action = Mockery::mock( 'ActionScheduler_Action' );
		$action->shouldReceive( 'get_args' )->andReturn( array( 'order_id' => 100 ) );

		$cancelled = Mockery::mock( 'WC_Order' );
		$cancelled->shouldReceive( 'get_status' )->andReturn( 'cancelled' );
		$cancelled->shouldNotReceive( 'update_meta_data' );

		Functions\when( 'wc_get_order' )->justReturn( $cancelled );
		Functions\expect( 'as_get_scheduled_actions' )->once()->andReturn( array( $action ) );
		Functions\expect( 'as_unschedule_all_actions' )->once();

		$this->fulfillment->park_queued_submissions();
	}

	public function test_mixed_cart_sets_all_items_no() {
		$this->saves_land();
		$item_kunaki = Mockery::mock( 'WC_Order_Item_Product' );
		$item_kunaki->shouldReceive( 'get_product_id' )->andReturn( 42 );
		$item_kunaki->shouldReceive( 'get_variation_id' )->andReturn( 0 );
		$item_kunaki->shouldReceive( 'get_quantity' )->andReturn( 1 );
		$item_kunaki->shouldReceive( 'get_id' )->andReturn( 12 );

		$item_other = Mockery::mock( 'WC_Order_Item_Product' );
		$item_other->shouldReceive( 'get_product_id' )->andReturn( 99 );
		$item_other->shouldReceive( 'get_variation_id' )->andReturn( 0 );
		$item_other->shouldReceive( 'get_quantity' )->andReturn( 1 );
		$item_other->shouldReceive( 'get_id' )->andReturn( 13 );

		$order = $this->create_submittable_order( array( $item_kunaki, $item_other ) );

		Functions\when( 'get_post_meta' )->alias( function ( $id, $key, $single ) {
			return ( 42 === $id && '_kunaki_product_id' === $key ) ? 'PXZZ111111' : '';
		} );

		$this->setup_shipping_methods_on_order( $order );
		$this->setup_address_on_order( $order );

		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( array( 'body' => '<Response><ErrorCode>0</ErrorCode><OrderId>KUN888</OrderId></Response>' ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->andReturn(
			'<Response><ErrorCode>0</ErrorCode><OrderId>KUN888</OrderId></Response>'
		);
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_all_items', 'no' )->once();
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save' )->once();
		$order->shouldReceive( 'add_order_note' )->zeroOrMoreTimes();

		$this->fulfillment->handle_order_processing( 100, $order );
	}

	public function test_non_us_ca_sends_empty_state() {
		$this->saves_land();
		$captured_body = null;
		$order = $this->create_full_order_mock( 'PXZZ111111', 'GB', '' );

		Functions\expect( 'wp_remote_post' )->once()
			->andReturnUsing( function ( $url, $args ) use ( &$captured_body ) {
				$captured_body = $args['body'];
				return array( 'body' => '<Response><ErrorCode>0</ErrorCode><OrderId>KUN777</OrderId></Response>' );
			} );
		Functions\expect( 'wp_remote_retrieve_response_code' )->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->andReturn(
			'<Response><ErrorCode>0</ErrorCode><OrderId>KUN777</OrderId></Response>'
		);
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save' )->once();
		$order->shouldReceive( 'add_order_note' )->zeroOrMoreTimes();

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertStringContainsString( '<State_Province></State_Province>', $captured_body );
	}

	public function test_aggregates_duplicate_kunaki_product_quantities() {
		$this->saves_land();
		$captured_body = null;

		$item1 = Mockery::mock( 'WC_Order_Item_Product' );
		$item1->shouldReceive( 'get_product_id' )->andReturn( 42 );
		$item1->shouldReceive( 'get_variation_id' )->andReturn( 0 );
		$item1->shouldReceive( 'get_quantity' )->andReturn( 2 );
		$item1->shouldReceive( 'get_id' )->andReturn( 14 );

		$item2 = Mockery::mock( 'WC_Order_Item_Product' );
		$item2->shouldReceive( 'get_product_id' )->andReturn( 43 );
		$item2->shouldReceive( 'get_variation_id' )->andReturn( 0 );
		$item2->shouldReceive( 'get_quantity' )->andReturn( 3 );
		$item2->shouldReceive( 'get_id' )->andReturn( 15 );

		$order = $this->create_submittable_order( array( $item1, $item2 ) );

		// Both WC products map to the same Kunaki product.
		Functions\when( 'get_post_meta' )->alias( function ( $id, $key, $single ) {
			return '_kunaki_product_id' === $key ? 'PXZZ111111' : '';
		} );

		$this->setup_shipping_methods_on_order( $order );
		$this->setup_address_on_order( $order );

		Functions\expect( 'wp_remote_post' )->once()
			->andReturnUsing( function ( $url, $args ) use ( &$captured_body ) {
				$captured_body = $args['body'];
				return array( 'body' => '<Response><ErrorCode>0</ErrorCode><OrderId>KUN666</OrderId></Response>' );
			} );
		Functions\expect( 'wp_remote_retrieve_response_code' )->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->andReturn(
			'<Response><ErrorCode>0</ErrorCode><OrderId>KUN666</OrderId></Response>'
		);
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save' )->once();
		$order->shouldReceive( 'add_order_note' )->zeroOrMoreTimes();

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertStringContainsString( '<Quantity>5</Quantity>', $captured_body );
	}

	public function test_fallback_marker_restores_meta_and_cleans_up() {
		$this->saves_land();
		$db = $this->mock_wpdb_marker( 'KUN555' );

		$order = $this->create_order_mock();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$this->send_saved_what_it_saves_with_the_id( $order );
		$order->shouldNotReceive( 'get_items' );

		// The ID is saved on its own first. "Sent" is only written after it.
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_order_id', 'KUN555' )->once()->ordered();
		$order->shouldReceive( 'save_meta_data' )->once()->ordered();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_submitted', 'yes' )->once()->ordered();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_error' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_failed_at' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_attempts' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_exhausted' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_last_error' )->once();
		$order->shouldReceive( 'save' )->once()->ordered();
		$order->shouldReceive( 'add_order_note' )
			->with( Mockery::pattern( '/KUN555.*recovered/' ), false )->once();

		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\expect( 'wp_remote_post' )->never();
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->fulfillment->handle_order_processing( 100, $order );

		// Each save is read back: the ID, then the order as sent.
		$this->assertSame(
			array( array( '_kunaki_order_id' => 'KUN555' ), array( '_kunaki_submitted' => 'yes', '_kunaki_order_id' => 'KUN555' ) ),
			FulfillmentWithReadBack::$asked
		);
		// The marker is removed once restored, and the lock is released.
		// The send record goes with the marker: the order is marked sent. So
		// does a failure's durable marker, which the retry cron would restore.
		$this->assertSame( array( '_kunaki_submitted_100', '_kunaki_sending_100', '_kunaki_failed_100', '_kunaki_lock_100' ), $db->deleted );
	}

	public function test_fallback_marker_save_failure_leaves_marker() {
		// The ID lands. The save that marks the order sent is the one that throws.
		$this->saves_land();
		$db = $this->mock_wpdb_marker( 'KUN555' );

		$order = $this->create_order_mock();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$this->send_saved_what_it_saves_with_the_id( $order );
		$order->shouldNotReceive( 'get_items' );

		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save_meta_data' )->once();
		$order->shouldReceive( 'save' )->once()->andThrow( new \RuntimeException( 'DB down' ) );

		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\expect( 'wp_remote_post' )->never();
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->fulfillment->handle_order_processing( 100, $order );

		// Marker should NOT be deleted when save() fails. The lock still is.
		$this->assertSame( array( '_kunaki_lock_100' ), $db->deleted );
	}

	public function test_lock_not_acquired_skips_submission() {
		$this->mock_wpdb_lock( false );

		$order = $this->create_order_mock();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );

		// Should never attempt to get items or submit.
		$order->shouldNotReceive( 'get_items' );
		$order->shouldNotReceive( 'update_meta_data' );

		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->fulfillment->handle_order_processing( 100, $order );

		// Nothing is sent, so nothing is cleared.
		$this->assertSame( array(), \WC_Cache_Helper::$invalidated );
		$this->assertSame( array(), $this->cleaned_posts );
	}

	/**
	 * The retry cron loads its batch first. A Retry can send one of those
	 * orders and release the lock before the cron reaches it, so the cron's
	 * cached copy still says "not submitted". The re-check after the lock
	 * must read past that cache, or the order is sent twice.
	 */
	public function test_recheck_after_lock_reads_past_this_process_cache() {
		$log                 = array();
		$invalidated_at_lock = null;

		$wpdb          = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function ( $query ) { return $query; } );
		$wpdb->shouldReceive( 'get_var' )->andReturn( null );
		$wpdb->shouldReceive( 'query' )->andReturnUsing( function ( $query ) use ( &$log, &$invalidated_at_lock ) {
			if ( 0 === strpos( $query, 'INSERT IGNORE' ) ) {
				$log[]               = 'lock';
				$invalidated_at_lock = \WC_Cache_Helper::$invalidated;
			}
			return 1;
		} );
		$wpdb->shouldReceive( 'delete' )->andReturn( 1 );
		$GLOBALS['wpdb'] = $wpdb;

		// This process's copy, from when its batch was loaded.
		$stale = $this->create_order_mock();
		$stale->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$stale->shouldNotReceive( 'get_items' );

		// What another process saved before this one took the lock.
		$fresh = $this->create_order_mock();
		$fresh->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( 'yes' );
		$fresh->shouldNotReceive( 'get_items' );

		Functions\when( 'clean_post_cache' )->alias( function ( $id ) use ( &$log ) {
			$log[] = 'clean:' . $id;
		} );
		Functions\when( 'wc_get_order' )->alias( function ( $id ) use ( &$log, $stale, $fresh ) {
			$log[]   = 'wc_get_order:' . $id;
			$cleared = in_array( 'orders', \WC_Cache_Helper::$invalidated, true ) && in_array( 'clean:' . $id, $log, true );
			return $cleared ? $fresh : $stale;
		} );
		Functions\expect( 'wp_remote_post' )->never();
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->fulfillment->handle_order_processing( 100, $stale );

		// The orders group is cleared once, after the lock (not before it).
		$this->assertSame( array(), $invalidated_at_lock );
		$this->assertSame( array( 'orders' ), \WC_Cache_Helper::$invalidated );
		// The order's own cache is cleared after the lock and before the re-check.
		$this->assertSame( array( 'lock', 'clean:100', 'wc_get_order:100' ), $log );
	}

	// --- Helpers ---

	/**
	 * The retry cron reads each order in its batch again before deciding on
	 * it. Serve these mocks to that read, by ID.
	 *
	 * @return \ArrayObject IDs read, in order.
	 */
	private function stub_fresh_reads( ...$orders ) {
		$by_id = array();
		foreach ( $orders as $order ) {
			$by_id[ $order->get_id() ] = $order;
		}
		$read = new \ArrayObject();
		Functions\when( 'wc_get_order' )->alias( function ( $id ) use ( $by_id, $read ) {
			$read[] = $id;
			return isset( $by_id[ $id ] ) ? $by_id[ $id ] : false;
		} );
		return $read;
	}

	private function create_order_mock() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		return $order;
	}

	/**
	 * An order restored from its backup "sent" record whose send saved what it
	 * saves with the ID before it died: the restore keeps those, and reads no
	 * products, address or send record for them.
	 *
	 * @param \Mockery\MockInterface $order Order mock with a strict get_meta().
	 */
	private function send_saved_what_it_saves_with_the_id( $order ) {
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_all_items' )->andReturn( 'yes' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_address_hash' )->andReturn( '0123456789abcdef0123456789abcdef' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted_at' )->andReturn( '2026-12-01T14:02:00+00:00' );
	}

	private function create_submittable_order( $items = null ) {
		if ( null === $items ) {
			$item = Mockery::mock( 'WC_Order_Item_Product' );
			$item->shouldReceive( 'get_product_id' )->andReturn( 42 );
			$item->shouldReceive( 'get_variation_id' )->andReturn( 0 );
			$item->shouldReceive( 'get_quantity' )->andReturn( 1 );
			$item->shouldReceive( 'get_id' )->andReturn( 16 );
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

	public function test_an_id_that_cannot_be_saved_keeps_the_durable_marker_and_send_record_and_releases_the_lock() {
		// Set up wpdb with tracking from the start (can't use mock_wpdb_lock
		// because we need to capture specific calls).
		$query_calls  = array();
		$delete_calls = array();

		$wpdb = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function () { return 'prepared_query'; } );
		$wpdb->shouldReceive( 'get_var' )->andReturn( null );
		$wpdb->shouldReceive( 'query' )->andReturnUsing( function ( $sql ) use ( &$query_calls ) {
			$query_calls[] = $sql;
			return 1;
		} );
		$wpdb->shouldReceive( 'delete' )->andReturnUsing( function ( $table, $where ) use ( &$delete_calls ) {
			$delete_calls[] = $where;
			return true;
		} );
		$GLOBALS['wpdb'] = $wpdb;

		$item = Mockery::mock( 'WC_Order_Item_Product' );
		$item->shouldReceive( 'get_product_id' )->andReturn( 42 );
		$item->shouldReceive( 'get_variation_id' )->andReturn( 0 );
		$item->shouldReceive( 'get_quantity' )->andReturn( 1 );
		$item->shouldReceive( 'get_id' )->andReturn( 17 );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' )->byDefault();
		$order->shouldReceive( 'get_items' )->andReturn( array( $item ) );
		$order->shouldReceive( 'get_qty_refunded_for_item' )->andReturn( 0 );

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );
		Functions\expect( 'get_post_meta' )->with( 42, '_kunaki_product_id', true )->andReturn( 'PXZZ111111' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->setup_shipping_methods_on_order( $order );
		$this->setup_address_on_order( $order );

		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( array( 'body' => '<Response><ErrorCode>0</ErrorCode><OrderId>KUN555</OrderId></Response>' ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->andReturn(
			'<Response><ErrorCode>0</ErrorCode><OrderId>KUN555</OrderId></Response>'
		);

		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		// The ID's save throws on both tries, so the order is never marked sent.
		$order->shouldReceive( 'save' )->never();
		$order->shouldReceive( 'save_meta_data' )->twice()->andThrow( new \RuntimeException( 'DB down' ) );

		$this->fulfillment->handle_order_processing( 100, $order );

		// Lock acquire (DELETE + INSERT IGNORE) + send record INSERT + durable marker INSERT = 4 query() calls.
		// The marker was written before the saves, so it isn't written again.
		$this->assertCount( 4, $query_calls, 'Expected 4 $wpdb->query() calls (lock acquire, send record, durable marker).' );
		// The marker holds the result and the send record stays: the next retry
		// cron run finds both and marks the order sent. The lock is released.
		$this->assertNotContains( array( 'option_name' => '_kunaki_sending_100' ), $delete_calls );
		$this->assertNotContains( array( 'option_name' => '_kunaki_submitted_100' ), $delete_calls );
		$this->assertContains( array( 'option_name' => '_kunaki_lock_100' ), $delete_calls );
	}

	public function test_durable_marker_failure_retains_lock() {
		$query_calls  = array();
		$delete_calls = array();

		$wpdb = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function () { return 'prepared_query'; } );
		$wpdb->shouldReceive( 'get_var' )->andReturn( null );

		// Track query() calls: lock acquire and the send record succeed (calls 1-3), both durable marker writes fail (calls 4-5).
		$wpdb->shouldReceive( 'query' )->andReturnUsing( function ( $sql ) use ( &$query_calls ) {
			$query_calls[] = $sql;
			// First two calls are lock acquire (DELETE expired + INSERT IGNORE),
			// the third the send record's INSERT IGNORE.
			// The fourth and fifth are the durable marker's INSERT, before the
			// saves and again after they fail — return 0 to simulate failure.
			return count( $query_calls ) <= 3 ? 1 : 0;
		} );
		$wpdb->shouldReceive( 'delete' )->andReturnUsing( function ( $table, $where ) use ( &$delete_calls ) {
			$delete_calls[] = $where;
			return true;
		} );
		$GLOBALS['wpdb'] = $wpdb;

		$item = Mockery::mock( 'WC_Order_Item_Product' );
		$item->shouldReceive( 'get_product_id' )->andReturn( 42 );
		$item->shouldReceive( 'get_variation_id' )->andReturn( 0 );
		$item->shouldReceive( 'get_quantity' )->andReturn( 1 );
		$item->shouldReceive( 'get_id' )->andReturn( 18 );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' )->byDefault();
		$order->shouldReceive( 'get_items' )->andReturn( array( $item ) );
		$order->shouldReceive( 'get_qty_refunded_for_item' )->andReturn( 0 );

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );
		Functions\expect( 'get_post_meta' )->with( 42, '_kunaki_product_id', true )->andReturn( 'PXZZ111111' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->setup_shipping_methods_on_order( $order );
		$this->setup_address_on_order( $order );

		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( array( 'body' => '<Response><ErrorCode>0</ErrorCode><OrderId>KUN555</OrderId></Response>' ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->andReturn(
			'<Response><ErrorCode>0</ErrorCode><OrderId>KUN555</OrderId></Response>'
		);

		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save' )->never();
		$order->shouldReceive( 'save_meta_data' )->twice()->andThrow( new \RuntimeException( 'DB down' ) );

		$this->fulfillment->handle_order_processing( 100, $order );

		// Lock acquire (DELETE + INSERT IGNORE) + send record INSERT + durable marker INSERT, twice = 5 query() calls.
		$this->assertCount( 5, $query_calls, 'Expected 5 $wpdb->query() calls (lock acquire, send record, durable marker twice).' );
		// Nothing deleted: the lock is retained, and the send record stays so the
		// order is held, not sent again, once the lock expires.
		$this->assertEmpty( $delete_calls, 'Lock and send record must be retained when durable marker write fails.' );
	}

	// --- Retry cron tests ---

	public function test_retry_cron_retries_failed_order() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '1' );
		// Failed long ago — past the backoff window.
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_failed_at' )
			->andReturn( gmdate( 'c', time() - 7200 ) );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' );
		$order->shouldReceive( 'get_items' )->andReturn( array() );
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save' )->zeroOrMoreTimes();
		$order->shouldReceive( 'add_order_note' )->zeroOrMoreTimes();

		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $order ) );
		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );
		Functions\expect( 'get_option' )->with( 'kunaki_wc_max_retries', 3 )->andReturn( '3' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->mock_wpdb_lock( true );

		$this->fulfillment->retry_failed_orders();
	}

	public function test_retry_cron_skips_order_at_max_attempts() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '3' );

		// Should never attempt submission (3 >= 3: exhausted).
		$order->shouldNotReceive( 'get_items' );

		// Should mark exhausted, move the error to LAST_ERROR (so the admin can
		// still see it), add order note, and save.
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_error' )->andReturn( 'Connection timed out' );
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_exhausted', 'yes' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_last_error', 'Connection timed out' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_error' )->once();
		$order->shouldReceive( 'save' )->once();
		$order->shouldReceive( 'add_order_note' )
			->once()->with( Mockery::pattern( '/retries exhausted/' ), false );

		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $order ) );
		Functions\expect( 'get_option' )->with( 'kunaki_wc_max_retries', 3 )->andReturn( '3' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->stub_fresh_reads( $order );
		$this->mock_wpdb_recovery();

		$this->fulfillment->retry_failed_orders();
	}

	public function test_retry_cron_exception_does_not_halt_loop() {
		$order1 = Mockery::mock( 'WC_Order' );
		$order1->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order1->shouldReceive( 'get_id' )->andReturn( 100 );
		$order1->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '0' );
		$order1->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_failed_at' )
			->andReturn( gmdate( 'c', time() - 7200 ) );
		$order1->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order1->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' );
		$order1->shouldReceive( 'get_items' )->andReturn( array() );
		$order1->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order1->shouldReceive( 'save' )->zeroOrMoreTimes();
		$order1->shouldReceive( 'add_order_note' )->zeroOrMoreTimes();

		$order2 = Mockery::mock( 'WC_Order' );
		$order2->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order2->shouldReceive( 'get_id' )->andReturn( 200 );
		$order2->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '0' );
		$order2->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_failed_at' )
			->andReturn( gmdate( 'c', time() - 7200 ) );
		$order2->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order2->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' );
		$order2->shouldReceive( 'get_items' )->andReturn( array() );
		$order2->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order2->shouldReceive( 'save' )->zeroOrMoreTimes();
		$order2->shouldReceive( 'add_order_note' )->zeroOrMoreTimes();

		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $order1, $order2 ) );
		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order1 );
		Functions\expect( 'wc_get_order' )->with( 200 )->andReturn( $order2 );
		Functions\expect( 'get_option' )->with( 'kunaki_wc_max_retries', 3 )->andReturn( '3' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->mock_wpdb_lock( true );

		// Both orders go through handle_order_processing. Neither has Kunaki items,
		// so both exit early after lock. The key assertion is that reaching this point
		// without an uncaught exception means both orders were processed.
		$this->fulfillment->retry_failed_orders();
	}

	public function test_retry_cron_skips_order_within_backoff_window() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '2' );
		// Failed 5 minutes ago — backoff for attempts=2 is 30 min, so too recent.
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_failed_at' )
			->andReturn( gmdate( 'c', time() - 5 * MINUTE_IN_SECONDS ) );

		// Should never attempt submission due to backoff.
		$order->shouldNotReceive( 'get_items' );

		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $order ) );
		Functions\expect( 'get_option' )->with( 'kunaki_wc_max_retries', 3 )->andReturn( '3' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->stub_fresh_reads( $order );
		$this->mock_wpdb_recovery();

		$this->fulfillment->retry_failed_orders();
	}

	public function test_retry_cron_retries_order_past_backoff_window() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '1' );
		// Failed 20 minutes ago — backoff for attempts=1 is 15 min, so eligible.
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_failed_at' )
			->andReturn( gmdate( 'c', time() - 20 * MINUTE_IN_SECONDS ) );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' );
		$order->shouldReceive( 'get_items' )->andReturn( array() );
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save' )->zeroOrMoreTimes();
		$order->shouldReceive( 'add_order_note' )->zeroOrMoreTimes();

		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $order ) );
		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );
		Functions\expect( 'get_option' )->with( 'kunaki_wc_max_retries', 3 )->andReturn( '3' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->mock_wpdb_lock( true );

		$this->fulfillment->retry_failed_orders();
	}

	public function test_retry_cron_no_failed_orders() {
		Functions\expect( 'wc_get_orders' )->once()->andReturn( array() );
		Functions\expect( 'get_option' )->with( 'kunaki_wc_max_retries', 3 )->andReturn( '3' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->mock_wpdb_recovery();

		$this->fulfillment->retry_failed_orders();
	}

	// --- Orders that were already waiting when the plugin went inactive ---

	/**
	 * @dataProvider waits_through_a_long_gap
	 */
	public function test_retry_cron_holds_an_order_that_waited_while_the_plugin_was_inactive_a_day_or_more( $gap_length, $failed_before_reactivation ) {
		// The plugin came back an hour ago.
		$on      = time() - HOUR_IN_SECONDS;
		$options = $this->stub_options( array(
			'kunaki_wc_catch_up_last_gap' => array( 'off' => $on - $gap_length, 'on' => $on ),
		) );
		// Handed over at deactivation, or part-way through its retries.
		$meta  = new \ArrayObject( array(
			'_kunaki_fulfillment_error'     => 'Connection timed out',
			'_kunaki_fulfillment_failed_at' => gmdate( 'c', $on - $failed_before_reactivation ),
			'_kunaki_fulfillment_attempts'  => '1',
		) );
		$notes = new \ArrayObject();
		$order = $this->create_waiting_order( $meta, $notes );

		// Nothing is sent. The order isn't even read for its items.
		$order->shouldNotReceive( 'get_items' );
		Functions\expect( 'wp_remote_post' )->never();
		// It is reported with the other held orders, not on its own.
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $order ) );
		$this->stub_fresh_reads( $order );
		$this->mock_wpdb_recovery();

		$this->fulfillment->retry_failed_orders();

		$this->assertSame( 'yes', $meta['_kunaki_fulfillment_exhausted'] );
		$this->assertStringContainsString( 'inactive for a day or more', $meta['_kunaki_fulfillment_last_error'] );
		// Out of the retry cron's query, so only a click sends it now.
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_error', $meta );
		// Holding it is not an attempt.
		$this->assertSame( '1', $meta['_kunaki_fulfillment_attempts'] );
		$this->assertStringContainsString( 'inactive for a day or more', implode( "\n", (array) $notes ) );
		// In the wp-admin notice, and in the one alert this tick raises.
		$this->assertSame( 1, $options['kunaki_wc_catch_up_notice'] );
		$this->assertSame( 1, $options['kunaki_wc_catch_up_unreported'] );
	}

	/**
	 * The retry cron loads its batch, then can spend minutes on Kunaki requests
	 * before it reaches an order. An admin's Retry can send that order in the
	 * meantime. Deciding on the copy from the batch, the cron would mark the
	 * sent order as out of retries, or hold it, and put it on the Failures page.
	 *
	 * @dataProvider decisions_the_batch_copy_would_make
	 */
	public function test_retry_cron_leaves_alone_an_order_sent_since_its_batch_loaded( $options, $stale_meta ) {
		$this->stub_options( $options );
		$stale_meta = new \ArrayObject( $stale_meta );
		$notes      = new \ArrayObject();
		$stale      = $this->create_waiting_order( $stale_meta, $notes );
		$stale->shouldNotReceive( 'save' );
		$stale->shouldNotReceive( 'save_meta_data' );

		// What the Retry saved: sent, with its failure record cleared.
		$fresh_meta = new \ArrayObject( array(
			'_kunaki_submitted' => 'yes',
			'_kunaki_order_id'  => 'KUN777',
		) );
		$fresh      = $this->create_waiting_order( $fresh_meta, $notes );
		$fresh->shouldNotReceive( 'save' );
		$fresh->shouldNotReceive( 'save_meta_data' );

		// The fresh copy is only what a read past this process's cache returns.
		$cleaned = array();
		Functions\when( 'clean_post_cache' )->alias( function ( $id ) use ( &$cleaned ) {
			$cleaned[] = $id;
		} );
		Functions\when( 'wc_get_order' )->alias( function ( $id ) use ( &$cleaned, $stale, $fresh ) {
			$past_cache = in_array( 'orders', \WC_Cache_Helper::$invalidated, true ) && in_array( $id, $cleaned, true );
			return $past_cache ? $fresh : $stale;
		} );
		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $stale ) );
		Functions\expect( 'wp_remote_post' )->never();
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();
		$this->mock_wpdb_recovery();

		$this->fulfillment->retry_failed_orders();

		$this->assertArrayNotHasKey( '_kunaki_fulfillment_exhausted', $fresh_meta );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_last_error', $fresh_meta );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_exhausted', $stale_meta );
		$this->assertSame( array(), $notes->getArrayCopy() );
	}

	public function decisions_the_batch_copy_would_make() {
		$on = time() - HOUR_IN_SECONDS;
		return array(
			'out of retries' => array(
				array(),
				array(
					'_kunaki_fulfillment_error'     => 'Connection timed out',
					'_kunaki_fulfillment_failed_at' => gmdate( 'c', time() - DAY_IN_SECONDS ),
					'_kunaki_fulfillment_attempts'  => '3',
				),
			),
			'waited through a long break' => array(
				array( 'kunaki_wc_catch_up_last_gap' => array( 'off' => $on - 3 * DAY_IN_SECONDS, 'on' => $on ) ),
				array(
					'_kunaki_fulfillment_error'     => 'Connection timed out',
					'_kunaki_fulfillment_failed_at' => gmdate( 'c', $on - 4 * DAY_IN_SECONDS ),
					'_kunaki_fulfillment_attempts'  => '1',
				),
			),
		);
	}

	/**
	 * An admin's Retry resets the order's retries and saves it, then takes the
	 * lock and sends it. While it waits on Kunaki, the order still has its
	 * failure and its old failure time, so the cron would hold it (or send it,
	 * or mark it out of retries) on top of a Retry that is about to succeed.
	 *
	 * @dataProvider decisions_while_a_retry_is_sending
	 */
	public function test_retry_cron_leaves_alone_an_order_a_retry_is_sending( $options, $meta ) {
		$this->stub_options( $options );
		$meta  = new \ArrayObject( $meta );
		$notes = new \ArrayObject();
		$order = $this->create_waiting_order( $meta, $notes );
		$order->shouldNotReceive( 'save' );
		$order->shouldNotReceive( 'save_meta_data' );
		$order->shouldNotReceive( 'get_items' );

		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $order ) );
		$this->stub_fresh_reads( $order );
		Functions\expect( 'wp_remote_post' )->never();
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();
		// The Retry took the lock a moment ago.
		$this->mock_wpdb_recovery( (string) ( time() + 5 * MINUTE_IN_SECONDS - 2 ) );
		// Nor is a submission tried: that starts by taking the lock.
		$GLOBALS['wpdb']->shouldNotReceive( 'query' );

		$this->fulfillment->retry_failed_orders();

		$this->assertArrayNotHasKey( '_kunaki_fulfillment_exhausted', $meta );
		$this->assertSame( 'Connection timed out', $meta['_kunaki_fulfillment_error'] );
		$this->assertSame( array(), $notes->getArrayCopy() );
	}

	public function decisions_while_a_retry_is_sending() {
		$on = time() - HOUR_IN_SECONDS;
		return array(
			'waited through a long break' => array(
				array( 'kunaki_wc_catch_up_last_gap' => array( 'off' => $on - 3 * DAY_IN_SECONDS, 'on' => $on ) ),
				// Retry deleted the attempts and the exhausted flag, not the failure time.
				array(
					'_kunaki_fulfillment_error'     => 'Connection timed out',
					'_kunaki_fulfillment_failed_at' => gmdate( 'c', $on - 4 * DAY_IN_SECONDS ),
				),
			),
			'due for a retry' => array(
				array(),
				array(
					'_kunaki_fulfillment_error'     => 'Connection timed out',
					'_kunaki_fulfillment_failed_at' => gmdate( 'c', time() - DAY_IN_SECONDS ),
					'_kunaki_fulfillment_attempts'  => '1',
				),
			),
			// A lock kept after a submission whose result couldn't be saved.
			'out of retries' => array(
				array(),
				array(
					'_kunaki_fulfillment_error'     => 'Connection timed out',
					'_kunaki_fulfillment_failed_at' => gmdate( 'c', time() - DAY_IN_SECONDS ),
					'_kunaki_fulfillment_attempts'  => '3',
				),
			),
		);
	}

	/**
	 * A lock past its expiry is left by a process that died. It doesn't stop
	 * the cron deciding on the order.
	 */
	public function test_retry_cron_holds_an_order_whose_lock_has_expired() {
		$on = time() - HOUR_IN_SECONDS;
		$this->stub_options( array(
			'kunaki_wc_catch_up_last_gap' => array( 'off' => $on - 3 * DAY_IN_SECONDS, 'on' => $on ),
		) );
		$meta  = new \ArrayObject( array(
			'_kunaki_fulfillment_error'     => 'Connection timed out',
			'_kunaki_fulfillment_failed_at' => gmdate( 'c', $on - 4 * DAY_IN_SECONDS ),
			'_kunaki_fulfillment_attempts'  => '1',
		) );
		$notes = new \ArrayObject();
		$order = $this->create_waiting_order( $meta, $notes );

		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $order ) );
		$this->stub_fresh_reads( $order );
		Functions\expect( 'wp_remote_post' )->never();
		$this->mock_wpdb_recovery( (string) ( time() - 1 ) );

		$this->fulfillment->retry_failed_orders();

		$this->assertSame( 'yes', $meta['_kunaki_fulfillment_exhausted'] );
		$this->assertStringContainsString( 'inactive for a day or more', $meta['_kunaki_fulfillment_last_error'] );
	}

	/**
	 * The order was cancelled (or refunded in full) while the cron worked
	 * through the orders before it. Its failure meta is still there, but it
	 * must not be sent.
	 */
	public function test_retry_cron_does_not_send_an_order_cancelled_since_its_batch_loaded() {
		$this->stub_options( array() );
		$failure = array(
			'_kunaki_fulfillment_error'     => 'Connection timed out',
			'_kunaki_fulfillment_failed_at' => gmdate( 'c', time() - DAY_IN_SECONDS ),
			'_kunaki_fulfillment_attempts'  => '1',
		);
		$notes = new \ArrayObject();
		$stale = $this->create_waiting_order( new \ArrayObject( $failure ), $notes );
		$fresh = $this->create_waiting_order( new \ArrayObject( $failure ), $notes, 'cancelled' );
		$fresh->shouldNotReceive( 'save' );
		$fresh->shouldNotReceive( 'save_meta_data' );
		$fresh->shouldNotReceive( 'get_items' );

		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $stale ) );
		$this->stub_fresh_reads( $fresh );
		Functions\expect( 'wp_remote_post' )->never();
		$this->mock_wpdb_recovery();
		// A submission starts by taking the lock.
		$GLOBALS['wpdb']->shouldNotReceive( 'query' );

		$this->fulfillment->retry_failed_orders();

		$this->assertSame( array(), $notes->getArrayCopy() );
	}

	public function waits_through_a_long_gap() {
		return array(
			'three days off, failed before the deactivation' => array( 3 * DAY_IN_SECONDS, 4 * DAY_IN_SECONDS ),
			'exactly a day off, handed over at deactivation' => array( DAY_IN_SECONDS, DAY_IN_SECONDS ),
			'last failed a second before the plugin came back' => array( 3 * DAY_IN_SECONDS, 1 ),
		);
	}

	/**
	 * @dataProvider waits_that_are_not_held
	 */
	public function test_retry_cron_still_sends_an_order_the_long_gap_rule_does_not_cover( $gap, $failed_at ) {
		$options = $this->stub_options( null === $gap ? array() : array( 'kunaki_wc_catch_up_last_gap' => $gap ) );
		$meta    = new \ArrayObject( array(
			'_kunaki_fulfillment_error'    => 'Connection timed out',
			'_kunaki_fulfillment_attempts' => '1',
		) );
		if ( null !== $failed_at ) {
			$meta['_kunaki_fulfillment_failed_at'] = gmdate( 'c', $failed_at );
		}
		$notes = new \ArrayObject();
		$order = $this->create_waiting_order( $meta, $notes );

		// It goes on to be submitted: the retry reads its items.
		$order->shouldReceive( 'get_items' )->once()->andReturn( array() );

		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $order ) );
		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );
		$this->mock_wpdb_lock( true );

		$this->fulfillment->retry_failed_orders();

		$this->assertArrayNotHasKey( '_kunaki_fulfillment_exhausted', $meta );
		$this->assertSame( 'Connection timed out', $meta['_kunaki_fulfillment_error'] );
		$this->assertArrayNotHasKey( 'kunaki_wc_catch_up_notice', $options );
		$this->assertArrayNotHasKey( 'kunaki_wc_catch_up_unreported', $options );
	}

	public function waits_that_are_not_held() {
		$on = time() - 2 * HOUR_IN_SECONDS;
		return array(
			// Under a day: retried as before, however long the order itself has waited.
			'off for 23 hours'                        => array( array( 'off' => $on - 23 * HOUR_IN_SECONDS, 'on' => $on ), $on - 3 * DAY_IN_SECONDS ),
			// The plugin was active, and retrying, the whole time since.
			'failed after the plugin came back'       => array( array( 'off' => $on - 3 * DAY_IN_SECONDS, 'on' => $on ), $on + HOUR_IN_SECONDS ),
			// What the catch-up scan writes for a missed order it hands over, when
			// the cron runs in the same second as the activation. Holding it then
			// would undo the hand-over. Found by the real-install run.
			'recorded in the second it came back'     => array( array( 'off' => $on - 3 * DAY_IN_SECONDS, 'on' => $on ), $on ),
			'no record of when it last failed'        => array( array( 'off' => $on - 3 * DAY_IN_SECONDS, 'on' => $on ), null ),
			'no inactive period was ever recorded'    => array( null, $on - 3 * DAY_IN_SECONDS ),
		);
	}

	public function test_retry_cron_holds_a_waiting_order_even_while_kunaki_is_unreachable() {
		// The circuit breaker is open, which ends the retry loop before anything
		// is sent. The order must be held all the same: it would be sent as
		// soon as Kunaki came back.
		$on      = time() - HOUR_IN_SECONDS;
		$options = $this->stub_options( array(
			'kunaki_wc_catch_up_last_gap' => array( 'off' => $on - 3 * DAY_IN_SECONDS, 'on' => $on ),
			'kunaki_wc_circuit_breaker'   => wp_json_encode( array(
				'state'           => 'open',
				'failure_count'   => 5,
				'last_failure_at' => time() - 60,
				'opened_at'       => time() - 60,
			) ),
		) );
		$meta  = new \ArrayObject( array(
			'_kunaki_fulfillment_error'     => 'Connection timed out',
			'_kunaki_fulfillment_failed_at' => gmdate( 'c', $on - 3 * DAY_IN_SECONDS ),
			'_kunaki_fulfillment_attempts'  => '1',
		) );
		$notes = new \ArrayObject();
		$order = $this->create_waiting_order( $meta, $notes );

		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $order ) );
		$this->stub_fresh_reads( $order );
		$this->mock_wpdb_recovery();

		$this->fulfillment->retry_failed_orders();

		$this->assertSame( 'yes', $meta['_kunaki_fulfillment_exhausted'] );
		$this->assertSame( 1, $options['kunaki_wc_catch_up_notice'] );
	}

	public function test_retry_cron_reports_a_waiting_order_that_ran_out_of_retries_as_that() {
		// Out of attempts before the plugin went inactive. That is the truer
		// reason it needs a person, and it has its own alert.
		$on      = time() - HOUR_IN_SECONDS;
		$options = $this->stub_options( array(
			'kunaki_wc_catch_up_last_gap' => array( 'off' => $on - 3 * DAY_IN_SECONDS, 'on' => $on ),
		) );
		$meta  = new \ArrayObject( array(
			'_kunaki_fulfillment_error'     => 'Connection timed out',
			'_kunaki_fulfillment_failed_at' => gmdate( 'c', $on - 3 * DAY_IN_SECONDS ),
			'_kunaki_fulfillment_attempts'  => '3',
		) );
		$notes = new \ArrayObject();
		$order = $this->create_waiting_order( $meta, $notes );

		Actions\expectDone( 'kunaki_wc_order_needs_attention' )
			->once()->with( 100, 'retries_exhausted', 'Connection timed out' );

		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $order ) );
		$this->stub_fresh_reads( $order );
		$this->mock_wpdb_recovery();

		$this->fulfillment->retry_failed_orders();

		$this->assertSame( 'Connection timed out', $meta['_kunaki_fulfillment_last_error'] );
		$this->assertStringContainsString( 'retries exhausted', implode( "\n", (array) $notes ) );
		$this->assertArrayNotHasKey( 'kunaki_wc_catch_up_notice', $options );
	}

	// --- Refunded discs ---

	/**
	 * @dataProvider refunded_lines
	 */
	public function test_refunded_discs_are_not_sent( array $lines, array $expected_products, $all_items ) {
		$meta     = new \ArrayObject();
		$notes    = new \ArrayObject();
		$order    = $this->create_order_with_refunds( $lines, $meta, $notes );
		$requests = $this->capture_kunaki_requests();
		$this->stub_options( array() );
		$this->mock_wpdb_lock( true );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertCount( 1, $requests );
		preg_match_all( '#<Product><ProductId>([^<]+)</ProductId><Quantity>(\d+)</Quantity></Product>#', $requests[0], $sent, PREG_SET_ORDER );
		$this->assertSame(
			$expected_products,
			array_map( function ( $match ) {
				return array( $match[1], (int) $match[2] );
			}, $sent )
		);
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		// A disc line that was refunded is not an item someone else has to ship.
		$this->assertSame( $all_items, $meta['_kunaki_all_items'] );
	}

	public function refunded_lines() {
		// Each line: product, quantity ordered, quantity refunded (negative, as WooCommerce gives it).
		return array(
			'one of three copies refunded'              => array( array( array( 42, 3, -1 ) ), array( array( 'PXZZ111111', 2 ) ), 'yes' ),
			'one disc refunded in full, another not'    => array( array( array( 42, 1, -1 ), array( 43, 2, 0 ) ), array( array( 'PXZZ222222', 2 ) ), 'yes' ),
			'two lines of one disc, one part refunded'  => array( array( array( 42, 2, -1 ), array( 45, 3, 0 ) ), array( array( 'PXZZ111111', 4 ) ), 'yes' ),
			'two lines of one disc, one refunded whole' => array( array( array( 42, 2, -2 ), array( 45, 3, 0 ) ), array( array( 'PXZZ111111', 3 ) ), 'yes' ),
			'a refunded item that is not a disc'        => array( array( array( 42, 2, 0 ), array( 99, 1, -1 ) ), array( array( 'PXZZ111111', 2 ) ), 'no' ),
			'nothing refunded'                          => array( array( array( 42, 2, 0 ) ), array( array( 'PXZZ111111', 2 ) ), 'yes' ),
		);
	}

	/**
	 * @dataProvider failure_records_of_refunded_orders
	 */
	public function test_order_whose_discs_were_all_refunded_is_not_sent_and_leaves_the_failure_lists( array $record, array $left ) {
		// Still Processing because of its other item. It was waiting (for a
		// retry, or for a click) when its discs were refunded.
		$meta     = new \ArrayObject( $record );
		$notes    = new \ArrayObject();
		$order    = $this->create_order_with_refunds( array( array( 42, 2, -2 ), array( 99, 1, 0 ) ), $meta, $notes );
		$requests = $this->capture_kunaki_requests();
		$this->stub_options( array() );
		$rows                             = $this->mock_wpdb_with_rows();
		$rows->rows['_kunaki_failed_100'] = 'Connection timed out';

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertCount( 0, $requests );
		// Nothing will ever be sent for it. Left as it was, it would be listed
		// as failed, and retried, for good.
		$this->assertSame( $left, $meta->getArrayCopy() );
		$this->assertSame( 1, $this->meta_saves );
		$this->assertArrayNotHasKey( '_kunaki_failed_100', $rows->rows );
		$this->assertStringContainsString( 'Every Kunaki disc on this order has been refunded', implode( "\n", (array) $notes ) );
		// The submission lock is released.
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $rows->rows );
	}

	public function failure_records_of_refunded_orders() {
		return array(
			'retrying automatically' => array(
				array(
					'_kunaki_fulfillment_error'     => 'Connection timed out',
					'_kunaki_fulfillment_failed_at' => '2026-01-15T10:00:00+00:00',
					'_kunaki_fulfillment_attempts'  => '2',
				),
				array(),
			),
			'held for a click'       => array(
				array(
					'_kunaki_fulfillment_exhausted'  => 'yes',
					'_kunaki_fulfillment_last_error' => 'Paid while the plugin was inactive.',
					'_kunaki_fulfillment_failed_at'  => '2026-01-15T10:00:00+00:00',
					'_kunaki_needs_shipping'         => 'yes',
				),
				// Not part of the failure record.
				array( '_kunaki_needs_shipping' => 'yes' ),
			),
		);
	}

	public function test_order_whose_discs_were_all_refunded_and_that_never_failed_is_left_untouched() {
		$meta     = new \ArrayObject();
		$notes    = new \ArrayObject();
		$order    = $this->create_order_with_refunds( array( array( 42, 1, -1 ), array( 99, 1, 0 ) ), $meta, $notes );
		$requests = $this->capture_kunaki_requests();
		$this->stub_options( array() );
		$this->mock_wpdb_lock( true );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertCount( 0, $requests );
		$this->assertSame( array(), $meta->getArrayCopy() );
		$this->assertSame( 0, $this->meta_saves );
		$this->assertCount( 0, $notes );
	}

	public function test_order_with_no_disc_products_keeps_its_failure_record() {
		// Its product is no longer linked to Kunaki. That can be put back, so
		// the record stays, as it did before refunds were looked at.
		$record   = array( '_kunaki_fulfillment_error' => 'Connection timed out', '_kunaki_fulfillment_attempts' => '1' );
		$meta     = new \ArrayObject( $record );
		$notes    = new \ArrayObject();
		$order    = $this->create_order_with_refunds( array( array( 99, 1, 0 ) ), $meta, $notes );
		$requests = $this->capture_kunaki_requests();
		$this->stub_options( array() );
		$this->mock_wpdb_lock( true );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertCount( 0, $requests );
		$this->assertSame( $record, $meta->getArrayCopy() );
		$this->assertSame( 0, $this->meta_saves );
	}

	public function test_refunded_order_whose_record_cannot_be_cleared_stays_listed_for_the_next_try() {
		$this->meta_save_throws = true;
		$meta                   = new \ArrayObject( array( '_kunaki_fulfillment_error' => 'Connection timed out' ) );
		$notes                  = new \ArrayObject();
		$order                  = $this->create_order_with_refunds( array( array( 42, 1, -1 ) ), $meta, $notes );
		$this->capture_kunaki_requests();
		$this->stub_options( array() );
		$rows                             = $this->mock_wpdb_with_rows();
		$rows->rows['_kunaki_failed_100'] = 'Connection timed out';

		// Nothing is thrown at the retry cron.
		$this->fulfillment->handle_order_processing( 100, $order );

		// The durable marker is what brings the record back, so it stays.
		$this->assertArrayHasKey( '_kunaki_failed_100', $rows->rows );
		$this->assertCount( 0, $notes );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $rows->rows );
	}

	public function test_missed_order_whose_discs_were_all_refunded_is_left_alone() {
		// Paid while the plugin was inactive, and refunded before it came back.
		$order = $this->create_missed_order( true, true, 2, -2 );
		$order->shouldNotReceive( 'update_meta_data' );
		$order->shouldNotReceive( 'save_meta_data' );
		$order->shouldNotReceive( 'add_order_note' );

		$this->assertSame( '', $this->fulfillment->record_missed_order( $order, true ) );
	}

	public function test_missed_order_with_no_discs_is_left_alone() {
		$order = $this->create_missed_order( true );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		$order->shouldNotReceive( 'update_meta_data' );
		$order->shouldNotReceive( 'save_meta_data' );

		$this->assertSame( '', $this->fulfillment->record_missed_order( $order, false ) );
	}

	/**
	 * Options kept in memory. Anything not set returns the default asked for.
	 *
	 * @param array $initial Option values.
	 * @return \ArrayObject What the options hold, including what the code under test writes.
	 */
	private function stub_options( array $initial ) {
		$options = new \ArrayObject( $initial );
		Functions\when( 'get_option' )->alias( function ( $key, $default = false ) use ( $options ) {
			return isset( $options[ $key ] ) ? $options[ $key ] : $default;
		} );
		Functions\when( 'update_option' )->alias( function ( $key, $value ) use ( $options ) {
			$options[ $key ] = $value;
			return true;
		} );
		Functions\when( 'delete_option' )->alias( function ( $key ) use ( $options ) {
			// Before PHP 8.1, unsetting a key an ArrayObject doesn't have raises a notice.
			if ( isset( $options[ $key ] ) ) {
				unset( $options[ $key ] );
			}
			return true;
		} );
		return $options;
	}

	/**
	 * Order 100, with a retryable failure, as the retry cron's query returns it.
	 *
	 * @param \ArrayObject $meta   The order's meta, including what the code under test writes.
	 * @param \ArrayObject $notes  Order notes added.
	 * @param string       $status The order's status.
	 */
	private function create_waiting_order( \ArrayObject $meta, \ArrayObject $notes, $status = 'processing' ) {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_status' )->andReturn( $status );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->andReturnUsing( function ( $key ) use ( $meta ) {
			return isset( $meta[ $key ] ) ? $meta[ $key ] : '';
		} );
		// No items and no address unless a test gives them: a restore from the
		// backup "sent" record reads both for what a send saves with the ID.
		$order->shouldReceive( 'get_items' )->andReturn( array() )->byDefault();
		foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $field ) {
			$order->shouldReceive( 'get_shipping_' . $field )->andReturn( '' )->byDefault();
		}
		$order->shouldReceive( 'update_meta_data' )->andReturnUsing( function ( $key, $value ) use ( $meta ) {
			$meta[ $key ] = $value;
		} );
		$order->shouldReceive( 'delete_meta_data' )->andReturnUsing( function ( $key ) use ( $meta ) {
			// Before PHP 8.1, unsetting a key an ArrayObject doesn't have raises a notice.
			if ( isset( $meta[ $key ] ) ) {
				unset( $meta[ $key ] );
			}
		} );
		$test = $this;
		$order->shouldReceive( 'save' )->andReturnUsing( function () use ( $test ) {
			if ( $test->save_throws ) {
				throw new \RuntimeException( 'DB down' );
			}
			$test->order_saves++;
			return 100;
		} );
		$order->shouldReceive( 'save_meta_data' )->andReturnUsing( function () use ( $test ) {
			if ( $test->meta_save_throws ) {
				throw new \RuntimeException( 'DB down' );
			}
			$test->meta_saves++;
		} );
		$order->shouldReceive( 'add_order_note' )->andReturnUsing( function ( $note, ...$more ) use ( $notes, $test ) {
			if ( $test->note_throws ) {
				throw new \RuntimeException( 'A listener on the note threw.' );
			}
			$notes[]           = $note;
			$test->note_args[] = array_merge( array( $note ), $more );
			return 1;
		} );
		return $order;
	}

	/**
	 * Order 100 with product lines that can be part or fully refunded, ready to
	 * be submitted.
	 *
	 * Products 42 and 45 are the same disc, 43 is another, anything else is not
	 * a disc.
	 *
	 * @param array        $lines One array per line: product ID, quantity ordered, quantity
	 *                            refunded as WooCommerce gives it (0 or negative).
	 * @param \ArrayObject $meta   The order's meta, including what the code under test writes.
	 * @param \ArrayObject $notes  Order notes added.
	 * @param string       $status The order's status.
	 */
	private function create_order_with_refunds( array $lines, \ArrayObject $meta, \ArrayObject $notes, $status = 'processing' ) {
		$order    = $this->create_waiting_order( $meta, $notes, $status );
		$items    = array();
		$refunded = array();
		foreach ( $lines as $index => $line ) {
			list( $product_id, $quantity, $refunded_quantity ) = $line;
			$item = Mockery::mock( 'WC_Order_Item_Product' );
			$item->shouldReceive( 'get_product_id' )->andReturn( $product_id );
			$item->shouldReceive( 'get_variation_id' )->andReturn( 0 );
			$item->shouldReceive( 'get_quantity' )->andReturn( $quantity );
			$item->shouldReceive( 'get_id' )->andReturn( 500 + $index );
			$items[]                  = $item;
			$refunded[ 500 + $index ] = $refunded_quantity;
		}
		$order->shouldReceive( 'get_items' )->andReturn( $items );
		$order->shouldReceive( 'get_qty_refunded_for_item' )->andReturnUsing( function ( $item_id ) use ( $refunded ) {
			return $refunded[ $item_id ];
		} );
		if ( $this->no_kunaki_shipping_line ) {
			// What the customer picked while the plugin was inactive.
			$other = Mockery::mock( 'WC_Order_Item_Shipping' );
			$other->shouldReceive( 'get_method_id' )->andReturn( 'flat_rate' );
			$order->shouldReceive( 'get_shipping_methods' )->andReturn( array( $other ) );
		} else {
			$this->setup_shipping_methods_on_order( $order );
		}
		$this->setup_address_on_order( $order );

		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'get_post_meta' )->alias( function ( $id, $key ) {
			$discs = array( 42 => 'PXZZ111111', 45 => 'PXZZ111111', 43 => 'PXZZ222222' );
			return '_kunaki_product_id' === $key && isset( $discs[ $id ] ) ? $discs[ $id ] : '';
		} );

		return $order;
	}

	/**
	 * Let requests to Kunaki succeed, and keep their bodies.
	 *
	 * @return \ArrayObject The request bodies, in the order sent.
	 */
	private function capture_kunaki_requests() {
		$requests = new \ArrayObject();
		Functions\when( 'wp_remote_post' )->alias( function ( $url, $args ) use ( $requests ) {
			$requests[] = (string) $args['body'];
			return array( 'body' => '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText><OrderId>KUN777</OrderId></Response>' );
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( function ( $response ) {
			return $response['body'];
		} );
		return $requests;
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

	public function test_attempt_counter_increments() {
		$this->saves_land();
		$order = $this->create_full_order_mock( 'PXZZ111111' );

		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( new WP_Error( 'timeout', 'Connection timed out' ) );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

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
		$item->shouldReceive( 'get_id' )->andReturn( 19 );

		$shipping_item = Mockery::mock( 'WC_Order_Item_Shipping' );
		$shipping_item->shouldReceive( 'get_method_id' )->andReturn( 'kunaki_shipping' );
		$shipping_item->shouldReceive( 'get_meta' )
			->with( 'kunaki_shipping_description' )->andReturn( 'USPS Priority' );

		$countries_obj = Mockery::mock( 'WC_Countries' );
		$countries_obj->shouldReceive( 'get_countries' )->andReturn( array( 'US' => 'United States' ) );
		$wc = Mockery::mock( 'WooCommerce' );
		$wc->countries = $countries_obj;
		Functions\when( 'WC' )->justReturn( $wc );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '' );
		$order->shouldReceive( 'get_items' )->andReturn( array( $item ) );
		$order->shouldReceive( 'get_qty_refunded_for_item' )->andReturn( 0 );
		$order->shouldReceive( 'get_shipping_methods' )->andReturn( array( $shipping_item ) );
		$order->shouldReceive( 'get_shipping_country' )->andReturn( 'US' );
		$order->shouldReceive( 'get_shipping_state' )->andReturn( 'CA' );
		$order->shouldReceive( 'get_shipping_first_name' )->andReturn( 'John' );
		$order->shouldReceive( 'get_shipping_last_name' )->andReturn( 'Doe' );
		$order->shouldReceive( 'get_shipping_company' )->andReturn( '' );
		$order->shouldReceive( 'get_shipping_address_1' )->andReturn( '123 Main St' );
		$order->shouldReceive( 'get_shipping_address_2' )->andReturn( '' );
		$order->shouldReceive( 'get_shipping_city' )->andReturn( 'Beverly Hills' );
		$order->shouldReceive( 'get_shipping_postcode' )->andReturn( '90210' );
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		// A retryable failure clears any held state: the order is retrying.
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_exhausted' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_last_error' )->once();
		$order->shouldReceive( 'save_meta_data' )->once()->andThrow( new \RuntimeException( 'DB down' ) );
		$order->shouldReceive( 'add_order_note' )->once();

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );
		Functions\expect( 'get_post_meta' )->with( 42, '_kunaki_product_id', true )->andReturn( 'PXZZ111111' );
		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( new WP_Error( 'timeout', 'Connection timed out' ) );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->fulfillment->handle_order_processing( 100, $order );

		// Lock must be released even though record_failure's save_meta_data() threw.
		$this->assertNotEmpty( $delete_calls, 'Lock must be released when record_failure save_meta_data() throws.' );
	}

	public function test_retry_cron_respects_max_retries_setting() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '5' );

		// With max_retries=5, attempts=5 >= 5 means exhausted.
		$order->shouldNotReceive( 'get_items' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_error' )->andReturn( 'Connection timed out' );
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_last_error', 'Connection timed out' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_exhausted', 'yes' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_error' )->once();
		$order->shouldReceive( 'save' )->once();
		$order->shouldReceive( 'add_order_note' )
			->once()->with( Mockery::pattern( '/retries exhausted/' ), false );

		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $order ) );
		Functions\expect( 'get_option' )->with( 'kunaki_wc_max_retries', 3 )->andReturn( '5' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->stub_fresh_reads( $order );
		$this->mock_wpdb_recovery();

		$this->fulfillment->retry_failed_orders();
	}

	// ── A send that dies while it waits for Kunaki ─────────────────────

	public function test_a_send_is_recorded_just_before_the_kunaki_request_and_cleared_once_its_result_is_saved() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertSame(
			array( 'insert:_kunaki_lock_100', 'insert:_kunaki_sending_100', 'request', 'delete:_kunaki_sending_100', 'delete:_kunaki_lock_100' ),
			$this->send_events( $db )
		);
		$this->assertEqualsWithDelta( time(), (int) $db->sending_at_request, 5, 'The record holds when the send started.' );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
	}

	/**
	 * @dataProvider kunaki_failures
	 */
	public function test_send_record_is_cleared_once_a_failure_is_saved( $answer ) {
		$meta               = new \ArrayObject( array( '_kunaki_fulfillment_error' => 'Earlier failure.', '_kunaki_fulfillment_attempts' => 1 ) );
		list( $order, $db ) = $this->ready_to_send( $meta, array(), $answer );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertContains( 'request', $db->log );
		$this->assertArrayNotHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertNotSame( 'Earlier failure.', $meta['_kunaki_fulfillment_error'] );
		$this->assertSame( 2, $meta['_kunaki_fulfillment_attempts'] );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_exhausted', $meta );
	}

	public function kunaki_failures() {
		return array(
			'Kunaki unreachable' => array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ),
			'Kunaki refuses it'  => array( '<Response><ErrorCode>500</ErrorCode><ErrorText>Invalid product</ErrorText></Response>' ),
		);
	}

	/**
	 * During an outage the retry cron reaches the oldest waiting order on every
	 * run. Its rate lookup, sent as the circuit breaker's probe, fails, and the
	 * order is turned away without being sent. Nothing about it changes: no
	 * attempt, no hold on its last attempt, the error and time of its last real
	 * attempt kept, and no note.
	 */
	public function test_while_kunaki_is_down_a_retrying_order_on_its_last_attempt_is_left_as_it_was() {
		$before = array( '_kunaki_fulfillment_error' => 'cURL error 28: Operation timed out', '_kunaki_fulfillment_attempts' => 2, '_kunaki_fulfillment_failed_at' => '2026-12-20T10:00:00+00:00' );
		$meta   = new \ArrayObject( $before );
		list( $order, $db, $notes ) = $this->ready_with_a_probe_due( $meta, array( new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' ) ) );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertSame( array( 'lookup' ), $this->kunaki_requests( $db ), 'Only the lookup went out.' );
		$this->assertSame( $before, $meta->getArrayCopy() );
		$this->assertCount( 0, $notes );
		$this->assertArrayNotHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	public function test_while_kunaki_is_down_an_order_not_yet_retrying_is_told_why() {
		$meta = new \ArrayObject();
		list( $order, $db, $notes ) = $this->ready_with_a_probe_due( $meta, array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ) );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertSame( array( 'lookup' ), $this->kunaki_requests( $db ) );
		$this->assertSame( 'Kunaki is still not answering (cURL error 28: Operation timed out), so this order was not sent. It is retried automatically once Kunaki answers.', $meta['_kunaki_fulfillment_error'] );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_attempts', $meta, 'Turned away, it uses no attempt.' );
		$this->assertCount( 1, $notes );
	}

	public function test_a_retry_while_kunaki_is_down_answers_with_the_reason() {
		$meta = new \ArrayObject( self::HELD );
		$this->ready_with_a_probe_due( $meta, array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ) );

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'Kunaki is still not answering (cURL error 28: Operation timed out), so this order was not sent. It is retried automatically once Kunaki answers.', $result->get_error_message() );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_exhausted', $meta, 'Retrying automatically again.' );
	}

	/**
	 * Kunaki is back, but fails this one order the way an outage would. The
	 * lookup has closed the circuit, so the failure counts like any other, and
	 * on its last attempt the order is held with its alert. Free, the order was
	 * the probe on every run and the circuit never closed for the others.
	 */
	public function test_an_order_kunaki_fails_after_the_lookup_uses_its_last_attempt_and_is_held() {
		$meta = new \ArrayObject( array( '_kunaki_fulfillment_error' => 'Kunaki API returned HTTP 500', '_kunaki_fulfillment_attempts' => 2 ) );
		list( $order, $db ) = $this->ready_with_a_probe_due( $meta, array( self::RATES, array( 'response' => array( 'code' => 500 ), 'body' => 'Server Error' ) ) );
		$alerts = array();
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->once()->whenHappen( function ( ...$args ) use ( &$alerts ) {
			$alerts[] = $args;
		} );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertSame( array( 'lookup', 'request' ), $this->kunaki_requests( $db ) );
		$this->assertSame( 3, $meta['_kunaki_fulfillment_attempts'] );
		$this->assertSame( 'yes', $meta['_kunaki_fulfillment_exhausted'] );
		$this->assertSame( 'Kunaki API returned HTTP 500', $meta['_kunaki_fulfillment_last_error'] );
		$this->assertSame( 100, $alerts[0][0] );
		$this->assertSame( 'retries_exhausted', $alerts[0][1] );
	}

	public function test_an_order_kunaki_accepts_after_the_lookup_is_sent() {
		$meta = new \ArrayObject( array( '_kunaki_fulfillment_error' => 'cURL error 28: Operation timed out', '_kunaki_fulfillment_attempts' => 1 ) );
		list( $order, $db ) = $this->ready_with_a_probe_due( $meta, array( self::RATES, '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText><OrderId>KUN777</OrderId></Response>' ) );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertSame( array( 'lookup', 'request' ), $this->kunaki_requests( $db ) );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( 'KUN777', $meta['_kunaki_order_id'] );
	}

	/**
	 * Only a send the open circuit turned away leaves a retrying order as it
	 * was. An unreadable password is news: its message replaces the old one.
	 */
	public function test_an_unreadable_password_still_replaces_a_retrying_orders_message() {
		$meta = new \ArrayObject( array( '_kunaki_fulfillment_error' => 'cURL error 28: Operation timed out', '_kunaki_fulfillment_attempts' => 1 ) );
		list( $order, $db, $notes ) = $this->ready_with_a_probe_due( $meta, array(), array( 'kunaki_wc_decrypt_failed' => 'yes' ) );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertSame( array(), $this->kunaki_requests( $db ) );
		$this->assertStringStartsWith( 'Kunaki password could not be decrypted.', $meta['_kunaki_fulfillment_error'] );
		$this->assertCount( 1, $notes );
	}

	public function test_send_record_is_cleared_after_an_open_circuit_turns_the_send_away() {
		$meta               = new \ArrayObject( array( '_kunaki_fulfillment_error' => 'Earlier failure.', '_kunaki_fulfillment_attempts' => 1 ) );
		list( $order, $db ) = $this->ready_to_send( $meta, array(), null, array(
			'kunaki_wc_circuit_breaker' => wp_json_encode( array( 'state' => 'open', 'failure_count' => 5, 'last_failure_at' => time() - 60, 'opened_at' => time() - 60 ) ),
			'kunaki_wc_circuit_cooldown' => 5,
		) );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertNotContains( 'request', $db->log );
		$this->assertArrayNotHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertSame( 1, $meta['_kunaki_fulfillment_attempts'], 'An open circuit uses no attempt.' );
	}

	public function test_send_record_is_cleared_when_the_order_is_saved_as_sent_by_its_meta_alone() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta );
		$this->save_throws  = true;

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertArrayNotHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_submitted_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	public function test_send_record_stays_when_only_the_durable_marker_holds_the_kunaki_order_id() {
		$meta                   = new \ArrayObject();
		list( $order, $db )     = $this->ready_to_send( $meta );
		$this->save_throws      = true;
		$this->meta_save_throws = true;

		$this->fulfillment->handle_order_processing( 100, $order );

		// The next retry cron run finds both and marks the order sent from the marker.
		$this->assertArrayNotHasKey( '_kunaki_submitted', $meta );
		$this->assertSame( 'KUN777', $db->rows['_kunaki_submitted_100'] );
		$this->assertArrayHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	public function test_send_record_stays_when_nothing_about_the_result_could_be_saved() {
		$meta                   = new \ArrayObject();
		list( $order, $db )     = $this->ready_to_send( $meta );
		$db->refuse[]           = '_kunaki_submitted_100';
		$this->save_throws      = true;
		$this->meta_save_throws = true;

		$logs   = new \ArrayObject();
		$logger = Mockery::mock( 'WC_Logger' )->shouldIgnoreMissing();
		$logger->shouldReceive( 'log' )->andReturnUsing( function ( $level, $message ) use ( $logs ) {
			$logs[] = json_decode( $message, true );
		} );
		Functions\when( 'wc_get_logger' )->justReturn( $logger );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertArrayHasKey( '_kunaki_sending_100', $db->rows, 'Kunaki has the order: once the lock expires, it is held, not sent again.' );
		$this->assertArrayHasKey( '_kunaki_lock_100', $db->rows );
		// The log is the only place left with the Kunaki order ID the admin looks up.
		$catastrophic = array_values( array_filter( $logs->getArrayCopy(), function ( $entry ) {
			return 0 === strpos( (string) $entry['message'], 'CATASTROPHIC' );
		} ) );
		$this->assertCount( 1, $catastrophic );
		$this->assertSame( 'KUN777', $catastrophic[0]['kunaki_order_id'] );
	}

	public function test_send_record_stays_when_the_request_throws() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta );
		Functions\when( 'wp_remote_post' )->alias( function () {
			throw new \RuntimeException( 'A filter on the request blew up.' );
		} );

		try {
			$this->fulfillment->handle_order_processing( 100, $order );
			$this->fail( 'The exception should reach the caller.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'A filter on the request blew up.', $e->getMessage() );
		}

		$this->assertArrayHasKey( '_kunaki_sending_100', $db->rows, 'Whether Kunaki got the order is unknown.' );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	public function test_an_order_whose_earlier_send_left_a_record_is_held_and_not_sent() {
		$meta               = new \ArrayObject( array( '_kunaki_fulfillment_error' => 'Kunaki was unreachable.', '_kunaki_fulfillment_attempts' => 1 ) );
		list( $order, $db ) = $this->ready_to_send( $meta, array( '_kunaki_sending_100' => (string) ( time() - 600 ) ) );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->once()->with( 100, 'interrupted_send', Mockery::type( 'string' ) );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never()->with( 100, 'permanent_failure', Mockery::any() );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertNotContains( 'request', $db->log );
		$this->assert_held_as_interrupted( $meta );
		$this->assertArrayNotHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	public function test_a_hold_that_cannot_be_saved_keeps_the_record_and_raises_no_alert() {
		$meta                   = new \ArrayObject();
		list( $order, $db )     = $this->ready_to_send( $meta, array( '_kunaki_sending_100' => (string) ( time() - 600 ) ) );
		$this->meta_save_throws = true;
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertNotContains( 'request', $db->log );
		// Kept, so the next process to meet it holds the order again, and alerts then.
		$this->assertArrayHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertStringStartsWith( '[kunaki-permanent] [kunaki-no-alert] ', $db->rows['_kunaki_failed_100'] );
	}

	/**
	 * Kunaki answered success, so it has most likely made the order, but there
	 * is no ID to look it up by. Retried, it could be made and billed twice.
	 *
	 * @dataProvider automatic_send_and_retry
	 */
	public function test_a_success_answer_without_an_order_id_holds_the_order( $hold_saved, $answer ) {
		$meta               = new \ArrayObject( array( '_kunaki_fulfillment_error' => 'Kunaki was unreachable.', '_kunaki_fulfillment_attempts' => 1 ) );
		list( $order, $db ) = $this->ready_to_send( $meta, array(), $answer );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->once()->with( 100, 'interrupted_send', Mockery::pattern( '/sent no Kunaki order ID/' ) );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never()->with( 100, 'permanent_failure', Mockery::any() );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never()->with( 100, 'retries_exhausted', Mockery::any() );

		$this->fulfillment->handle_order_processing( 100, $order, $hold_saved );

		$this->assertSame( array( 'request' ), array_values( array_filter( $db->log, function ( $event ) {
			return 'request' === $event;
		} ) ) );
		$this->assertSame( 'yes', $meta['_kunaki_fulfillment_exhausted'] );
		$this->assertStringContainsString( 'sent no Kunaki order ID', $meta['_kunaki_fulfillment_last_error'] );
		$this->assertStringContainsString( "If Kunaki has the order, don't retry", $meta['_kunaki_fulfillment_last_error'] );
		$this->assert_says_to_record_the_kunaki_order_id( $meta['_kunaki_fulfillment_last_error'] );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_error', $meta, 'Not retrying: the retry cron would send it again.' );
		$this->assertSame( 1, $meta['_kunaki_fulfillment_attempts'], 'A hold uses no attempt.' );
		$this->assertArrayNotHasKey( '_kunaki_submitted', $meta );
		$this->assertArrayNotHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	public function automatic_send_and_retry() {
		$no_id    = '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText></Response>';
		$empty_id = '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText><OrderId></OrderId></Response>';
		return array(
			'automatic send, no OrderId'    => array( false, $no_id ),
			'automatic send, empty OrderId' => array( false, $empty_id ),
			'Retry, no OrderId'             => array( true, $no_id ),
		);
	}

	public function test_a_success_answer_without_an_order_id_keeps_the_send_record_when_the_hold_cannot_be_saved() {
		$meta                   = new \ArrayObject();
		list( $order, $db )     = $this->ready_to_send( $meta, array(), '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText></Response>' );
		$this->meta_save_throws = true;
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertContains( 'request', $db->log );
		// Kept, so the next process to meet it holds the order instead of sending it, and alerts then.
		$this->assertArrayHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	// ── A save that doesn't land, though nothing throws ──────────────
	// A database error makes $wpdb return false, and WooCommerce's save() and
	// save_meta_data() carry on as if the write had worked.

	/**
	 * @dataProvider kunaki_failures
	 */
	public function test_a_failure_whose_save_is_lost_writes_its_backup_record_and_the_send_record_goes( $answer ) {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta, array(), $answer );
		$this->writes_lost( '_kunaki_fulfillment_error' );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertContains( 'request', $db->log );
		$this->assertSame( array( array( '_kunaki_fulfillment_error' => $meta['_kunaki_fulfillment_error'] ) ), FulfillmentWithReadBack::$asked, 'The read-back asks for the key the retry cron finds the order by.' );
		$this->assertSame( $meta['_kunaki_fulfillment_error'], $db->rows['_kunaki_failed_100'], 'The retry cron restores it from here.' );
		$this->assertArrayNotHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	/**
	 * @dataProvider kunaki_failures
	 */
	public function test_a_failure_that_nothing_could_record_keeps_the_send_record( $answer ) {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta, array(), $answer );
		$this->writes_lost( '_kunaki_fulfillment_error' );
		$db->refuse[]       = '_kunaki_failed_100';

		$this->fulfillment->handle_order_processing( 100, $order );

		// Kept, so the next retry cron run holds the order and alerts. Deleted,
		// the order would be lost: not listed, never retried.
		$this->assertArrayHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_failed_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	public function test_a_failure_whose_save_is_lost_counts_a_backup_record_an_earlier_failure_left() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta, array( '_kunaki_failed_100' => 'Kunaki was unreachable.' ) );
		Functions\when( 'wp_remote_post' )->justReturn( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
		$this->writes_lost( '_kunaki_fulfillment_error' );

		$this->fulfillment->handle_order_processing( 100, $order );

		// The retry cron restores the earlier record, so the order is found.
		$this->assertSame( 'Kunaki was unreachable.', $db->rows['_kunaki_failed_100'] );
		$this->assertArrayNotHasKey( '_kunaki_sending_100', $db->rows );
	}

	public function test_a_success_without_an_order_id_whose_hold_is_lost_keeps_the_send_record_and_raises_no_alert() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta, array(), '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText></Response>' );
		$this->writes_lost( '_kunaki_fulfillment_exhausted' );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertSame( array( '_kunaki_fulfillment_exhausted', '_kunaki_fulfillment_last_error' ), array_keys( FulfillmentWithReadBack::$asked[0] ) );
		// Kept, so the next retry cron run holds the order, and alerts then.
		$this->assertArrayHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertStringStartsWith( '[kunaki-permanent] [kunaki-no-alert] ', $db->rows['_kunaki_failed_100'] );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	public function test_a_sent_order_whose_save_is_lost_is_marked_sent_by_saving_its_meta_again() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta );
		// The ID, saved on its own, reads back. Then the read-back after save()
		// finds the order not marked sent, the one after save_meta_data() finds it so.
		$answers                            = array( true, false, true );
		FulfillmentWithReadBack::$read_back = function () use ( &$answers ) {
			return array_shift( $answers );
		};

		$this->fulfillment->handle_order_processing( 100, $order );

		$sent_as = array( '_kunaki_submitted' => 'yes', '_kunaki_order_id' => 'KUN777' );
		$this->assertSame( array( array( '_kunaki_order_id' => 'KUN777' ), $sent_as, $sent_as ), FulfillmentWithReadBack::$asked );
		$this->assertSame( 2, $this->meta_saves, 'The ID on its own, then the order marked sent.' );
		$this->assertArrayNotHasKey( '_kunaki_submitted_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	public function test_a_sent_order_whose_saves_are_all_lost_keeps_kunakis_id_in_its_backup_record_and_its_send_record() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta );
		$this->writes_lost( '_kunaki_submitted' );

		$this->fulfillment->handle_order_processing( 100, $order );

		// The ID landed, so status sync and the order's box see it meanwhile.
		$this->assertSame( 'KUN777', $meta['_kunaki_order_id'] );
		// Both rows stay: the next retry cron run finds them and marks the
		// order sent from the backup, and the next send does the same.
		$this->assertSame( 'KUN777', $db->rows['_kunaki_submitted_100'] );
		$this->assertArrayHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	public function test_a_sent_order_whose_id_write_is_lost_is_not_marked_sent() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta );
		$this->writes_lost( '_kunaki_order_id' );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertSame( array( 'request' ), array_values( array_filter( $db->log, function ( $event ) {
			return 'request' === $event;
		} ) ) );
		// Marked sent with no ID, nothing would look at it again.
		$this->assertArrayNotHasKey( '_kunaki_submitted', $meta );
		$this->assertSame( array( array( '_kunaki_order_id' => 'KUN777' ), array( '_kunaki_order_id' => 'KUN777' ) ), FulfillmentWithReadBack::$asked );
		// The next retry cron run finds both rows and marks it sent from the backup.
		$this->assertSame( 'KUN777', $db->rows['_kunaki_submitted_100'] );
		$this->assertArrayHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	public function test_sent_is_only_written_after_the_id_reads_back() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta );
		// The ID's first write is lost; every write after it lands.
		$answers                            = array( false );
		FulfillmentWithReadBack::$read_back = function () use ( &$answers ) {
			return $answers ? array_shift( $answers ) : true;
		};

		$this->fulfillment->handle_order_processing( 100, $order );

		$id_alone = array( '_kunaki_order_id' => 'KUN777' );
		$this->assertSame(
			array( $id_alone, $id_alone, array( '_kunaki_submitted' => 'yes', '_kunaki_order_id' => 'KUN777' ) ),
			FulfillmentWithReadBack::$asked
		);
		$this->assertSame( 2, $this->meta_saves, 'The ID, on its own, twice.' );
		$this->assertSame( 1, $this->order_saves );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( 'KUN777', $meta['_kunaki_order_id'] );
		$this->assertArrayNotHasKey( '_kunaki_submitted_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_sending_100', $db->rows );
	}

	public function test_the_backup_record_is_written_before_the_order_is_saved() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta );
		$test               = $this;
		$saves_at_insert    = null;
		$db->on_insert      = function ( $name ) use ( $test, &$saves_at_insert ) {
			if ( '_kunaki_submitted_100' === $name ) {
				$saves_at_insert = array( $test->meta_saves, $test->order_saves );
			}
		};

		$this->fulfillment->handle_order_processing( 100, $order );

		// A process that dies after Kunaki's answer leaves the ID where every
		// sender looks under the lock.
		$this->assertSame( array( 0, 0 ), $saves_at_insert );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertArrayNotHasKey( '_kunaki_submitted_100', $db->rows, 'Deleted once the order is saved as sent.' );
		$this->assertArrayNotHasKey( '_kunaki_sending_100', $db->rows );
	}

	public function test_a_backup_record_that_cannot_be_written_first_does_not_stop_the_send_being_saved() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta );
		$db->refuse[]       = '_kunaki_submitted_100';
		$logs               = new \ArrayObject();
		$logger             = Mockery::mock( 'WC_Logger' )->shouldIgnoreMissing();
		$logger->shouldReceive( 'log' )->andReturnUsing( function ( $level, $message ) use ( $logs ) {
			$logs[] = json_decode( $message, true );
		} );
		Functions\when( 'wc_get_logger' )->justReturn( $logger );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( 'KUN777', $meta['_kunaki_order_id'] );
		$this->assertArrayNotHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
		foreach ( $logs as $entry ) {
			$this->assertStringStartsNotWith( 'CATASTROPHIC', (string) $entry['message'] );
		}
	}

	public function test_a_retry_whose_id_write_is_lost_leaves_the_order_held_with_its_backup_record() {
		$meta               = new \ArrayObject( self::HELD );
		list( $order, $db ) = $this->ready_to_send( $meta );
		$this->writes_lost( '_kunaki_order_id' );

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'retry_failed', $result->get_error_code() );
		$this->assertArrayNotHasKey( '_kunaki_submitted', $meta );
		$this->assertSame( 'yes', $meta['_kunaki_fulfillment_exhausted'] );
		$this->assertSame( 'KUN777', $db->rows['_kunaki_submitted_100'] );
		$this->assertArrayNotHasKey( '_kunaki_sending_100', $db->rows, "Retry's hold is its record." );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );

		// The next Retry marks it sent from the backup record, and sends nothing.
		$this->saves_land();
		$this->assertTrue( $this->fulfillment->prepare_for_retry( 100 ) );

		$this->assertSame( array( 'request' ), array_values( array_filter( $db->log, function ( $event ) {
			return 'request' === $event;
		} ) ) );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( 'KUN777', $meta['_kunaki_order_id'] );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_exhausted', $meta );
		$this->assertArrayNotHasKey( '_kunaki_submitted_100', $db->rows );
	}

	/**
	 * The backup record's first insert fails, and so does the ID's save. The
	 * insert is tried again, and once it is written the order is left to it:
	 * the send record stays for the next retry cron run, and the lock goes.
	 */
	public function test_a_backup_record_written_on_its_second_try_keeps_the_send_record_and_releases_the_lock() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta );
		$db->refuse_once[]  = '_kunaki_submitted_100';
		$this->writes_lost( '_kunaki_order_id' );
		$logs   = new \ArrayObject();
		$logger = Mockery::mock( 'WC_Logger' )->shouldIgnoreMissing();
		$logger->shouldReceive( 'log' )->andReturnUsing( function ( $level, $message ) use ( $logs ) {
			$logs[] = (string) json_decode( $message, true )['message'];
		} );
		Functions\when( 'wc_get_logger' )->justReturn( $logger );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertArrayNotHasKey( '_kunaki_submitted', $meta );
		$this->assertSame( 'KUN777', $db->rows['_kunaki_submitted_100'] );
		$this->assertArrayHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows, 'The backup record holds the ID, so the lock is not kept.' );
		$critical = array_filter( (array) $logs, function ( $message ) {
			return 0 === strpos( $message, 'CRITICAL' );
		} );
		$catastrophic = array_filter( (array) $logs, function ( $message ) {
			return 0 === strpos( $message, 'CATASTROPHIC' );
		} );
		$this->assertCount( 1, $critical );
		$this->assertSame( array(), $catastrophic );
	}

	/**
	 * Every send writes the backup "sent" record before the order is saved,
	 * and deletes it once the order is saved as sent. When that delete was
	 * lost, the record still holds the ID Kunaki later declined. Resubmitting
	 * must send a new Kunaki order, not mark the order sent again under the
	 * declined ID.
	 */
	public function test_resubmitting_a_declined_order_sends_a_new_order_past_a_backup_record_of_the_declined_id() {
		$meta               = new \ArrayObject( array(
			'_kunaki_submitted'    => 'yes',
			'_kunaki_order_id'     => 'KUNOLD',
			'_kunaki_order_status' => 'DECLINED',
		) );
		list( $order, $db ) = $this->ready_to_send( $meta, array( '_kunaki_submitted_100' => 'KUNOLD' ) );
		$this->saves_land();

		$this->assertTrue( $this->fulfillment->prepare_for_retry( 100 ) );

		$this->assertSame( array( 'request' ), array_values( array_filter( $db->log, function ( $event ) {
			return 'request' === $event;
		} ) ) );
		$this->assertSame( 'KUN777', $meta['_kunaki_order_id'] );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertArrayNotHasKey( '_kunaki_order_status', $meta );
		$this->assertArrayNotHasKey( '_kunaki_submitted_100', $db->rows );
	}

	/**
	 * A backup record with another ID than the declined one is Kunaki's answer
	 * to a later send whose save was lost. Resubmitting marks the order sent
	 * from it, and sends nothing.
	 */
	public function test_resubmitting_a_declined_order_keeps_a_backup_record_of_another_kunaki_order() {
		$meta               = new \ArrayObject( array(
			'_kunaki_submitted'    => 'yes',
			'_kunaki_order_id'     => 'KUNOLD',
			'_kunaki_order_status' => 'DECLINED',
		) );
		list( $order, $db ) = $this->ready_to_send( $meta, array( '_kunaki_submitted_100' => 'KUNNEW' ) );
		$this->saves_land();

		$this->assertTrue( $this->fulfillment->prepare_for_retry( 100 ) );

		$this->assertNotContains( 'request', $db->log );
		$this->assertSame( 'KUNNEW', $meta['_kunaki_order_id'] );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
	}

	/**
	 * The declined send saved the address it sent to. A Resubmit killed after
	 * Kunaki answered leaves the new ID only in the backup record, and the
	 * order marked sent from it must have the address as it is now, the one
	 * the Resubmit sent: the old one would warn that the address changed after
	 * the order was sent.
	 */
	public function test_a_restore_after_resubmitting_a_declined_order_has_the_address_as_it_is_now() {
		$meta               = new \ArrayObject( array(
			'_kunaki_submitted'    => 'yes',
			'_kunaki_order_id'     => 'KUNOLD',
			'_kunaki_order_status' => 'DECLINED',
			'_kunaki_all_items'    => 'yes',
			'_kunaki_address_hash' => '0123456789abcdef0123456789abcdef',
		) );
		list( $order, $db ) = $this->ready_to_send( $meta, array( '_kunaki_submitted_100' => 'KUNNEW' ) );
		$this->saves_land();

		$this->assertTrue( $this->fulfillment->prepare_for_retry( 100 ) );

		$this->assertNotContains( 'request', $db->log );
		$this->assertSame( 'KUNNEW', $meta['_kunaki_order_id'] );
		$this->assertSame( Kunaki_Order_Fulfillment::get_address_hash( $order ), $meta['_kunaki_address_hash'] );
	}

	public function test_a_sent_order_that_nothing_could_record_keeps_its_lock_and_send_record() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta );
		$this->writes_lost( '_kunaki_submitted' );
		$db->refuse[]       = '_kunaki_submitted_100';

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertArrayHasKey( '_kunaki_sending_100', $db->rows, 'Kunaki has the order: once the lock expires, it is held, not sent again.' );
		$this->assertArrayHasKey( '_kunaki_lock_100', $db->rows );
	}

	public function test_a_restore_from_the_backup_sent_record_whose_save_is_lost_keeps_both_records() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta, array( '_kunaki_submitted_100' => 'KUN555', '_kunaki_sending_100' => (string) ( time() - 600 ) ) );
		$this->writes_lost( '_kunaki_submitted' );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertNotContains( 'request', $db->log );
		$this->assertSame(
			array( array( '_kunaki_order_id' => 'KUN555' ), array( '_kunaki_submitted' => 'yes', '_kunaki_order_id' => 'KUN555' ) ),
			FulfillmentWithReadBack::$asked
		);
		// The next process to take the order's lock restores it again.
		$this->assertSame( 'KUN555', $db->rows['_kunaki_submitted_100'] );
		$this->assertArrayHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	/**
	 * Marked sent without its ID, an order is one nothing looks at again: every
	 * sender skips it, status sync has no ID to ask about, and its page shows no
	 * Kunaki box. So the ID is saved first, and "sent" only once it is there.
	 *
	 * @dataProvider id_saves_that_do_not_land
	 */
	public function test_a_restore_whose_kunaki_order_id_is_not_saved_does_not_mark_the_order_sent( $save_throws ) {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta, array( '_kunaki_submitted_100' => 'KUN555', '_kunaki_sending_100' => (string) ( time() - 600 ) ) );
		if ( $save_throws ) {
			$this->meta_save_throws = true;
		} else {
			$this->writes_lost( '_kunaki_order_id' );
		}

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertNotContains( 'request', $db->log );
		$this->assertArrayNotHasKey( '_kunaki_submitted', $meta, '"Sent" is never written before the ID is known to be saved.' );
		$this->assertSame( 0, $this->order_saves );
		$this->assertSame( array(), $this->note_args );
		// The next process to take the order's lock restores it again.
		$this->assertSame( 'KUN555', $db->rows['_kunaki_submitted_100'] );
		$this->assertArrayHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	public function id_saves_that_do_not_land() {
		return array(
			'the save of the ID throws'               => array( true ),
			"the ID's write is lost without an error" => array( false ),
		);
	}

	public function test_a_restore_is_done_when_its_order_note_cannot_be_added() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta, array( '_kunaki_submitted_100' => 'KUN555', '_kunaki_failed_100' => 'An older failure.' ) );
		$this->note_throws  = true;

		// Nothing reaches the caller: the order is saved as sent by then.
		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( 'KUN555', $meta['_kunaki_order_id'] );
		$this->assertSame( array(), $db->rows );
		$this->assertNotContains( 'request', $db->log );
	}

	/**
	 * @dataProvider backup_failure_records
	 */
	public function test_the_retry_cron_keeps_a_backup_failure_record_whose_restore_is_lost( $record, $asked ) {
		$meta  = new \ArrayObject();
		$order = $this->create_waiting_order( $meta, new \ArrayObject() );
		$db    = $this->ready_for_recovery( $order, array( '_kunaki_failed_100' => $record ) );
		$this->writes_lost( $asked );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->retry_failed_orders();

		$this->assertSame( $record, $db->rows['_kunaki_failed_100'], 'Left for the next run.' );
	}

	public function backup_failure_records() {
		return array(
			'retrying' => array( 'Kunaki was unreachable.', '_kunaki_fulfillment_error' ),
			'held'     => array( '[kunaki-permanent] No matching Kunaki shipping method.', '_kunaki_fulfillment_exhausted' ),
		);
	}

	/**
	 * The read-back itself, on the real class: past the cache, every value compared.
	 *
	 * @dataProvider read_backs
	 */
	public function test_the_read_back_reads_past_the_cache_and_compares_every_value( $in_db, $expected, $answer ) {
		$stored = Mockery::mock( 'WC_Order' );
		$stored->shouldReceive( 'get_meta' )->andReturnUsing( function ( $key ) use ( $in_db ) {
			return isset( $in_db[ $key ] ) ? $in_db[ $key ] : '';
		} );
		Functions\expect( 'wc_get_order' )->once()->with( 100 )->andReturn( false === $in_db ? false : $stored );
		\WC_Cache_Helper::$invalidated = array();

		$saved_as = new \ReflectionMethod( Kunaki_Order_Fulfillment::class, 'saved_as' );
		if ( PHP_VERSION_ID < 80100 ) {
			$saved_as->setAccessible( true );
		}

		$this->assertSame( $answer, $saved_as->invoke( null, 100, $expected ) );
		$this->assertSame( array( 'orders' ), \WC_Cache_Helper::$invalidated );
		$this->assertSame( array( 100 ), $this->cleaned_posts );
	}

	public function read_backs() {
		$sent = array( '_kunaki_submitted' => 'yes', '_kunaki_order_id' => 'KUN777' );
		return array(
			'all there'           => array( $sent, $sent, true ),
			'one missing'         => array( array( '_kunaki_order_id' => 'KUN777' ), $sent, false ),
			'one different'       => array( array( '_kunaki_submitted' => 'yes', '_kunaki_order_id' => 'KUN1' ), $sent, false ),
			'a number as stored'  => array( array( '_kunaki_fulfillment_attempts' => 2 ), array( '_kunaki_fulfillment_attempts' => '2' ), true ),
			'no order'            => array( false, $sent, false ),
		);
	}

	public function test_retry_writes_no_send_record_of_its_own() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta );

		$this->fulfillment->handle_order_processing( 100, $order, true );

		$this->assertContains( 'request', $db->log );
		$this->assertNull( $db->sending_at_request, "Retry's hold is its record." );
		$this->assertNotContains( 'insert:_kunaki_sending_100', $db->log );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
	}

	public function test_retry_still_holds_an_order_whose_automatic_send_left_a_record() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta, array( '_kunaki_sending_100' => (string) ( time() - 600 ) ) );

		$this->fulfillment->handle_order_processing( 100, $order, true );

		$this->assertNotContains( 'request', $db->log );
		$this->assert_held_as_interrupted( $meta );
		$this->assertArrayNotHasKey( '_kunaki_sending_100', $db->rows );
	}

	// --- A held order waits for a person: a status change doesn't send it ---

	/**
	 * Moved On hold → Processing, or Completed → Processing, a held order is
	 * queued like any other. Only Retry sends it: for the holds made because
	 * Kunaki may have the order already, a send is the double order the hold
	 * is there to stop.
	 *
	 * @dataProvider kinds_of_hold
	 */
	public function test_a_status_change_does_not_send_a_held_order( array $record ) {
		$meta               = new \ArrayObject( $record );
		list( $order, $db ) = $this->ready_to_send( $meta );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assert_left_held( $record, $meta, $db );
	}

	/**
	 * The status hook's own path: the job queue_order_submission() queued.
	 *
	 * @dataProvider kinds_of_hold
	 */
	public function test_a_queued_submission_does_not_send_a_held_order( array $record ) {
		$meta         = new \ArrayObject( $record );
		list( , $db ) = $this->ready_to_send( $meta );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->run_queued_submission( 100 );

		$this->assert_left_held( $record, $meta, $db );
	}

	public function kinds_of_hold() {
		$at = array( '_kunaki_fulfillment_exhausted' => 'yes', '_kunaki_fulfillment_failed_at' => '2026-12-01T14:02:00+00:00' );
		return array(
			'Kunaki sent no order ID'        => array( $at + array( '_kunaki_fulfillment_last_error' => 'Kunaki answered that it accepted this order but sent no Kunaki order ID.', '_kunaki_fulfillment_attempts' => 1 ) ),
			'an automatic send interrupted'  => array( $at + array( '_kunaki_fulfillment_last_error' => "An automatic send of this order started at 2026-12-01 14:02 and stopped before Kunaki's answer was recorded." ) ),
			'a Retry interrupted'            => array( $at + array( '_kunaki_fulfillment_last_error' => 'A Retry of this order was started at 2026-12-01 14:02 and has not recorded a result.' ) ),
			'retries used up'                => array( $at + array( '_kunaki_fulfillment_last_error' => 'Connection timed out', '_kunaki_fulfillment_attempts' => 3 ) ),
			'waited through a long break'    => array( $at + array( '_kunaki_fulfillment_last_error' => 'Paid while the plugin was inactive, more than a day ago.', '_kunaki_needs_shipping' => 'yes' ) ),
			'no Kunaki shipping choice'      => array( $at + array( '_kunaki_fulfillment_last_error' => 'No matching Kunaki shipping method found on this order.', '_kunaki_needs_shipping' => 'yes' ) ),
		);
	}

	/**
	 * Held because it has no Kunaki shipping choice: met by a status change, it
	 * is not failed again, so its alert isn't raised again on every move.
	 */
	public function test_a_held_order_with_no_shipping_choice_is_not_failed_and_alerted_again() {
		$record = array(
			'_kunaki_fulfillment_exhausted'  => 'yes',
			'_kunaki_fulfillment_last_error' => 'No matching Kunaki shipping method found on this order.',
			'_kunaki_fulfillment_failed_at'  => '2026-12-01T14:02:00+00:00',
			'_kunaki_needs_shipping'         => 'yes',
		);
		$meta                          = new \ArrayObject( $record );
		$this->no_kunaki_shipping_line = true;
		list( $order, $db )            = $this->ready_to_send( $meta );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assert_left_held( $record, $meta, $db );
	}

	public function test_a_held_order_that_cannot_take_its_note_is_still_not_sent() {
		$record             = array( '_kunaki_fulfillment_exhausted' => 'yes', '_kunaki_fulfillment_last_error' => 'Connection timed out' );
		$meta               = new \ArrayObject( $record );
		list( $order, $db ) = $this->ready_to_send( $meta );
		$this->note_throws  = true;

		// Nothing reaches the caller.
		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertNotContains( 'request', $db->log );
		$this->assertSame( $record, $meta->getArrayCopy() );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	/**
	 * Checked before the hold: a held order Kunaki has, whose save was lost, is
	 * marked sent from its backup record. That sends nothing.
	 */
	public function test_a_status_change_still_restores_a_held_order_from_its_backup_sent_record() {
		$meta               = new \ArrayObject( array( '_kunaki_fulfillment_exhausted' => 'yes', '_kunaki_fulfillment_last_error' => 'Connection timed out' ) );
		list( $order, $db ) = $this->ready_to_send( $meta, array( '_kunaki_submitted_100' => 'KUN555' ) );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertNotContains( 'request', $db->log );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( 'KUN555', $meta['_kunaki_order_id'] );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_exhausted', $meta );
		$this->assertArrayNotHasKey( '_kunaki_submitted_100', $db->rows );
		$this->assertNotContains( array( self::HELD_NOTE, false ), $this->note_args );
	}

	/**
	 * Checked before the hold: a send record left behind holds the order again,
	 * with the message that says Kunaki may have it.
	 */
	/**
	 * With no send record (a Retry writes none) there is no send time to give
	 * the order: left out, as Record ID leaves it.
	 */
	public function test_a_restore_with_no_send_record_leaves_the_send_time_empty() {
		$meta               = new \ArrayObject( array( '_kunaki_fulfillment_exhausted' => 'yes', '_kunaki_fulfillment_last_error' => 'Connection timed out' ) );
		list( $order, $db ) = $this->ready_to_send( $meta, array( '_kunaki_submitted_100' => 'KUN555' ) );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertNotContains( 'request', $db->log );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( 'KUN555', $meta['_kunaki_order_id'] );
		$this->assertSame( 'yes', $meta['_kunaki_all_items'] );
		$this->assertSame( Kunaki_Order_Fulfillment::get_address_hash( $order ), $meta['_kunaki_address_hash'] );
		$this->assertArrayNotHasKey( '_kunaki_submitted_at', $meta );
	}

	/**
	 * A mixed order restored: the products on it now include one that isn't a
	 * disc, so auto-complete must leave it for the store to finish.
	 */
	public function test_a_restore_of_a_mixed_order_records_that_not_every_item_is_a_disc() {
		$meta  = new \ArrayObject( array( '_kunaki_fulfillment_error' => 'Kunaki was unreachable.', '_kunaki_fulfillment_attempts' => 1 ) );
		$order = $this->create_order_with_refunds( array( array( 42, 1, 0 ), array( 99, 1, 0 ) ), $meta, new \ArrayObject() );
		$this->ready_for_recovery( $order, array( '_kunaki_sending_100' => (string) ( time() - 600 ), '_kunaki_submitted_100' => 'KUN555' ) );

		$this->fulfillment->retry_failed_orders();

		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( 'no', $meta['_kunaki_all_items'] );
	}

	public function test_a_status_change_still_holds_a_held_order_whose_send_left_a_record() {
		$meta               = new \ArrayObject( array( '_kunaki_fulfillment_exhausted' => 'yes', '_kunaki_fulfillment_last_error' => 'Connection timed out' ) );
		list( $order, $db ) = $this->ready_to_send( $meta, array( '_kunaki_sending_100' => (string) ( time() - 600 ) ) );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertNotContains( 'request', $db->log );
		$this->assert_held_as_interrupted( $meta );
		$this->assertArrayNotHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertNotContains( array( self::HELD_NOTE, false ), $this->note_args );
	}

	/**
	 * A held order met by anything but Retry: not sent, nothing about it
	 * changed or saved, one private note saying so, and its lock released.
	 */
	private function assert_left_held( array $record, \ArrayObject $meta, $db ) {
		$this->assertNotContains( 'request', $db->log );
		$this->assertNotContains( 'insert:_kunaki_sending_100', $db->log );
		$this->assertSame( $record, $meta->getArrayCopy() );
		$this->assertSame( 0, $this->meta_saves );
		$this->assertSame( 0, $this->order_saves );
		$this->assertSame( array( array( self::HELD_NOTE, false ) ), $this->note_args );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	public function test_order_is_not_sent_when_its_send_cannot_be_recorded() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta );
		$db->refuse[]       = '_kunaki_sending_100';

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertNotContains( 'request', $db->log );
		$this->assertStringContainsString( 'could not be recorded', $meta['_kunaki_fulfillment_error'] );
		$this->assertSame( 1, $meta['_kunaki_fulfillment_attempts'] );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_exhausted', $meta );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	public function test_restoring_a_durable_submitted_marker_clears_the_send_record() {
		$meta               = new \ArrayObject();
		list( $order, $db ) = $this->ready_to_send( $meta, array( '_kunaki_submitted_100' => 'KUN555', '_kunaki_sending_100' => (string) ( time() - 600 ) ) );

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertNotContains( 'request', $db->log );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( 'KUN555', $meta['_kunaki_order_id'] );
		$this->assertArrayNotHasKey( '_kunaki_submitted_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_sending_100', $db->rows );
	}

	public function test_retry_cron_holds_an_order_whose_send_died_and_alerts_once() {
		$meta  = new \ArrayObject();
		$order = $this->create_waiting_order( $meta, new \ArrayObject() );
		$db    = $this->ready_for_recovery( $order, array( '_kunaki_sending_100' => (string) ( time() - 600 ) ) );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->once()->with( 100, 'interrupted_send', Mockery::type( 'string' ) );

		$this->fulfillment->retry_failed_orders();

		$this->assert_held_as_interrupted( $meta );
		$this->assertSame( array(), $db->rows, 'The record and the lock are both gone.' );
	}

	public function test_retry_cron_holds_an_order_whose_send_died_even_when_it_is_no_longer_processing() {
		$meta  = new \ArrayObject();
		$order = $this->create_waiting_order( $meta, new \ArrayObject(), 'cancelled' );
		$db    = $this->ready_for_recovery( $order, array( '_kunaki_sending_100' => (string) ( time() - 600 ) ) );

		$this->fulfillment->retry_failed_orders();

		// Held, so it says what happened if it is reopened. The alert itself only
		// reports processing orders (Kunaki_Alerts), and no record is left behind.
		$this->assert_held_as_interrupted( $meta );
		$this->assertSame( array(), $db->rows );
	}

	public function test_retry_cron_holds_an_order_whose_send_died_while_the_password_is_unreadable() {
		$meta  = new \ArrayObject();
		$order = $this->create_waiting_order( $meta, new \ArrayObject() );
		$this->ready_for_recovery( $order, array( '_kunaki_sending_100' => (string) ( time() - 600 ) ), array( 'kunaki_wc_decrypt_failed' => 'yes' ) );

		$this->fulfillment->retry_failed_orders();

		$this->assert_held_as_interrupted( $meta );
	}

	/**
	 * @dataProvider send_records_the_retry_cron_leaves_alone
	 */
	public function test_retry_cron_does_not_hold_an_order_it_should_not( $order_exists, $order_meta, $rows, $row_left ) {
		$meta  = new \ArrayObject( $order_meta );
		$order = $order_exists ? $this->create_waiting_order( $meta, new \ArrayObject() ) : false;
		$db    = $this->ready_for_recovery( $order, $rows );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->retry_failed_orders();

		$this->assertSame( $row_left, isset( $db->rows['_kunaki_sending_100'] ) );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_exhausted', $meta );
	}

	public function send_records_the_retry_cron_leaves_alone() {
		$record = array( '_kunaki_sending_100' => (string) ( time() - 600 ) );
		return array(
			'the order was deleted'            => array( false, array(), $record, false ),
			'the order was sent after all'     => array( true, array( '_kunaki_submitted' => 'yes' ), $record, false ),
			// A live sender's lock: it deletes its own record once its result is saved.
			'the order is being sent right now' => array( true, array(), $record + array( '_kunaki_lock_100' => (string) ( time() + 300 ) ), true ),
		);
	}

	public function test_retry_cron_marks_sent_an_order_whose_send_left_its_durable_submitted_marker() {
		$meta  = new \ArrayObject( array( '_kunaki_fulfillment_error' => 'Kunaki was unreachable.', '_kunaki_fulfillment_attempts' => 1 ) );
		$notes = new \ArrayObject();
		$order = $this->create_waiting_order( $meta, $notes );
		// Kunaki accepted the order and the marker was written, but the send
		// died before it saved anything on the order. Ten minutes ago, so a send
		// time taken from the restore would show.
		$started = (string) ( time() - 600 );
		$db      = $this->ready_for_recovery( $order, array( '_kunaki_sending_100' => $started, '_kunaki_submitted_100' => 'KUN555' ) );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->retry_failed_orders();

		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( 'KUN555', $meta['_kunaki_order_id'] );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_exhausted', $meta );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_error', $meta );
		// What the send saves with the ID: nothing on the order is a non-disc
		// item, the address it was sent to, and when the send started.
		$this->assertSame( 'yes', $meta['_kunaki_all_items'] );
		$this->assertSame( Kunaki_Order_Fulfillment::get_address_hash( $order ), $meta['_kunaki_address_hash'] );
		$this->assertSame( gmdate( 'c', (int) $started ), $meta['_kunaki_submitted_at'] );
		$this->assertStringContainsString( 'KUN555 (recovered from fallback marker)', $notes[0] );
		$this->assertSame( array(), $db->rows, 'The marker, the record and the lock are all gone.' );
	}

	/**
	 * A send that died part way through its save may have saved some of what it
	 * saves with the ID. Those are its own values, and are kept.
	 */
	public function test_a_restore_keeps_what_the_send_saved_and_fills_the_rest() {
		$meta  = new \ArrayObject( array(
			'_kunaki_fulfillment_error'    => 'Kunaki was unreachable.',
			'_kunaki_fulfillment_attempts' => 1,
			'_kunaki_all_items'            => 'no',
			'_kunaki_submitted_at'         => '2026-12-01T14:02:00+00:00',
		) );
		$order = $this->create_waiting_order( $meta, new \ArrayObject() );
		$this->ready_for_recovery( $order, array( '_kunaki_sending_100' => (string) ( time() - 600 ), '_kunaki_submitted_100' => 'KUN555' ) );

		$this->fulfillment->retry_failed_orders();

		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( 'no', $meta['_kunaki_all_items'] );
		$this->assertSame( '2026-12-01T14:02:00+00:00', $meta['_kunaki_submitted_at'] );
		$this->assertSame( Kunaki_Order_Fulfillment::get_address_hash( $order ), $meta['_kunaki_address_hash'] );
	}

	public function test_retry_cron_keeps_both_rows_when_the_order_from_a_durable_submitted_marker_cannot_be_saved() {
		$meta              = new \ArrayObject();
		$order             = $this->create_waiting_order( $meta, new \ArrayObject() );
		$db                = $this->ready_for_recovery( $order, array( '_kunaki_sending_100' => (string) ( time() - 600 ), '_kunaki_submitted_100' => 'KUN555' ) );
		$this->save_throws = true;
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->retry_failed_orders();

		// Not held either: the next run, or any send of the order, restores it.
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_exhausted', $meta );
		$this->assertSame( 'KUN555', $db->rows['_kunaki_submitted_100'] );
		$this->assertArrayHasKey( '_kunaki_sending_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	public function test_retry_cron_leaves_an_order_whose_sender_finished_before_the_lock_was_taken() {
		$meta  = new \ArrayObject();
		$order = $this->create_waiting_order( $meta, new \ArrayObject() );
		$db    = $this->ready_for_recovery( $order, array( '_kunaki_sending_100' => (string) ( time() - 600 ) ) );
		// The sender saves its result and deletes its record between the scan's
		// read and its lock.
		$db->on_insert = function ( $name ) use ( $db ) {
			if ( '_kunaki_lock_100' === $name ) {
				unset( $db->rows['_kunaki_sending_100'] );
			}
		};
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->retry_failed_orders();

		$this->assertArrayNotHasKey( '_kunaki_fulfillment_exhausted', $meta );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
	}

	public function test_recording_a_kunaki_order_id_marks_a_held_order_sent() {
		$meta = new \ArrayObject( self::HELD );
		$db   = $this->ready_to_record( $meta, array( '_kunaki_failed_100' => '[kunaki-permanent] An older failure.' ) );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();
		// The marker has to be there while the order is being saved, and the ID
		// has to be saved before the order is marked sent.
		$marker_at_save                     = null;
		$sent_at_read_back                  = array();
		FulfillmentWithReadBack::$read_back = function ( $order_id, array $expected ) use ( $db, $meta, &$marker_at_save, &$sent_at_read_back ) {
			$marker_at_save      = isset( $db->rows['_kunaki_submitted_100'] ) ? $db->rows['_kunaki_submitted_100'] : null;
			$sent_at_read_back[] = isset( $meta['_kunaki_submitted'] ) ? $meta['_kunaki_submitted'] : '';
			foreach ( $expected as $key => $value ) {
				if ( ! isset( $meta[ $key ] ) || (string) $value !== (string) $meta[ $key ] ) {
					return false;
				}
			}
			return true;
		};

		$result = $this->fulfillment->record_kunaki_order_id( 100, " 567129\n" );

		$this->assertTrue( $result );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( '567129', $meta['_kunaki_order_id'] );
		$this->assertSame( 'yes', $meta['_kunaki_all_items'] );
		$this->assertMatchesRegularExpression( '/\A[0-9a-f]{32}\z/', $meta['_kunaki_address_hash'] );
		foreach ( array_keys( self::HELD ) as $key ) {
			$this->assertArrayNotHasKey( $key, $meta );
		}
		// Left for status sync: it skips an order whose stored status is Kunaki's.
		$this->assertArrayNotHasKey( '_kunaki_order_status', $meta );
		// When Kunaki got the order isn't known.
		$this->assertArrayNotHasKey( '_kunaki_submitted_at', $meta );

		$this->assertSame( array(), $db->rows, 'The marker, the older failure and the lock are all gone.' );
		$this->assertSame( '567129', $marker_at_save );
		$this->assertSame( 1, $this->meta_saves, 'The ID, on its own.' );
		$this->assertSame( 1, $this->order_saves );
		$this->assertSame(
			array( array( '_kunaki_order_id' => '567129' ), array( '_kunaki_submitted' => 'yes', '_kunaki_order_id' => '567129' ) ),
			FulfillmentWithReadBack::$asked
		);
		$this->assertSame( array( '', 'yes' ), $sent_at_read_back, 'Not marked sent until the ID has been read back.' );

		$this->assertCount( 1, $db->requests );
		$this->assertStringStartsWith( '<OrderStatus>', $db->requests[0] );
		$this->assertStringContainsString( '<OrderId>567129</OrderId>', $db->requests[0] );
		$this->assertTrue( $db->lock_at_request, 'The lock is held while Kunaki is asked, so nothing sends the order meanwhile.' );
		$this->assertSame(
			array( 'insert:_kunaki_lock_100', 'request', 'insert:_kunaki_submitted_100', 'delete:_kunaki_submitted_100', 'delete:_kunaki_failed_100', 'delete:_kunaki_lock_100' ),
			$db->log
		);
		// Orders in the trash too: one can be restored. WooCommerce leaves them out unless asked.
		$this->assertSame(
			array( array( 'status' => array( 'wc-processing', 'wc-on-hold', 'wc-completed', 'trash' ), 'meta_key' => '_kunaki_order_id', 'meta_value' => '567129', 'exclude' => array( 100 ), 'limit' => 1 ) ),
			$db->queries
		);
		// And the durable markers of other orders, not this order's own.
		$this->assertSame( array( array( '_kunaki_submitted_%', '_kunaki_submitted_100', '567129' ) ), $db->marker_searches );

		$this->assertCount( 1, $this->note_args );
		$this->assertSame( 'Kunaki order ID 567129 was entered by hand and confirmed with Kunaki. This order is now recorded as sent to Kunaki.', $this->note_args[0][0] );
		$this->assertSame( array( false, true ), array_slice( $this->note_args[0], 1 ), 'A private note, under the name of the admin who entered the ID.' );
	}

	/**
	 * @dataProvider orders_and_answers_an_id_is_recorded_for
	 */
	public function test_recording_a_kunaki_order_id_also_works_for( array $order_meta, $answer, array $lines, $typed, $all_items ) {
		$meta = new \ArrayObject( $order_meta );
		$db   = $this->ready_to_record( $meta, array(), $answer, $lines );

		$this->assertTrue( $this->fulfillment->record_kunaki_order_id( 100, $typed ) );

		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( $typed, $meta['_kunaki_order_id'] );
		$this->assertSame( $all_items, $meta['_kunaki_all_items'] );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_error', $meta );
		$this->assertArrayNotHasKey( '_kunaki_order_status', $meta );
		$this->assertSame( array(), $db->rows );
	}

	public function orders_and_answers_an_id_is_recorded_for() {
		$one_disc = array( array( 42, 1, 0 ) );
		$retrying = array( '_kunaki_fulfillment_error' => 'cURL error 28: Operation timed out', '_kunaki_fulfillment_attempts' => 1, '_kunaki_fulfillment_failed_at' => '2026-12-01T14:07:00+00:00' );
		return array(
			// A request that timed out is retried, and Kunaki may have taken it.
			'an order that is still retrying'            => array( $retrying, self::STATUS_ANSWER, $one_disc, '567129', 'yes' ),
			'an answer that names no order'              => array( self::HELD, '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText><OrderStatus>shipped</OrderStatus><TrackingType>UPS</TrackingType><TrackingId>1Z999</TrackingId></Response>', $one_disc, '567129', 'yes' ),
			'an ID with letters and a hyphen'            => array( self::HELD, str_replace( '567129', 'KUN-777', self::STATUS_ANSWER ), $one_disc, 'KUN-777', 'yes' ),
			// Not completed when Kunaki ships: the rest is the store's to send.
			'an order with something that is not a disc' => array( self::HELD, self::STATUS_ANSWER, array( array( 42, 1, 0 ), array( 99, 1, 0 ) ), '567129', 'no' ),
			'an order whose discs were all refunded'     => array( self::HELD, self::STATUS_ANSWER, array( array( 42, 1, -1 ) ), '567129', 'yes' ),
		);
	}

	/**
	 * @dataProvider ids_that_are_not_recorded
	 */
	public function test_a_kunaki_order_id_that_is_not_confirmed_changes_nothing( $code, $says, array $order_meta, array $rows, $answer, $id_in_use, $requests ) {
		$meta   = new \ArrayObject( $order_meta );
		$others = array();
		if ( $id_in_use ) {
			$other = Mockery::mock( 'WC_Order' );
			$other->shouldReceive( 'get_order_number' )->andReturn( '1077' );
			$others[] = $other;
		}
		$db = $this->ready_to_record( $meta, $rows, $answer, array( array( 42, 1, 0 ) ), $others );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$result = $this->fulfillment->record_kunaki_order_id( 100, '567129' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertStringContainsString( $says, $result->get_error_message() );
		$this->assertSame( $order_meta, $meta->getArrayCopy() );
		$this->assertSame( $rows, $db->rows, 'No marker is written, and only a lock this call took is released.' );
		$this->assertSame( 0, $this->order_saves );
		$this->assertSame( 0, $this->meta_saves );
		$this->assertCount( $requests, $db->requests );
		$this->assertSame( array(), $this->note_args );
	}

	public function ids_that_are_not_recorded() {
		$sent     = array( '_kunaki_submitted' => 'yes', '_kunaki_order_id' => 'KUN555' );
		$declined = str_replace( 'PROCESSING', 'declined', self::STATUS_ANSWER );
		return array(
			'another process holds the lock'    => array( 'in_progress', 'Another request started work on this order in the last 5 minutes and has not finished: a send to Kunaki, or a Kunaki order ID being checked. Nothing was changed.', self::HELD, array( '_kunaki_lock_100' => (string) ( time() + 200 ) ), self::STATUS_ANSWER, false, 0 ),
			'the order is already sent'         => array( 'already_submitted', 'with Kunaki order ID KUN555', $sent, array(), self::STATUS_ANSWER, false, 0 ),
			'a sent order with an old failure'  => array( 'already_submitted', 'with Kunaki order ID KUN555', $sent + self::HELD, array(), self::STATUS_ANSWER, false, 0 ),
			'no failed send on record'          => array( 'not_failed', 'no failed send to Kunaki on record', array(), array(), self::STATUS_ANSWER, false, 0 ),
			'another order has the ID'          => array( 'id_in_use', 'Kunaki order ID 567129 is already recorded on order #1077', self::HELD, array(), self::STATUS_ANSWER, true, 0 ),
			'Kunaki does not know the ID'       => array( 'not_confirmed', 'Kunaki did not confirm order ID 567129, so nothing was changed. The answer was: Order Id is not valid', self::HELD, array(), '<Response><ErrorCode>21</ErrorCode><ErrorText>Order Id is not valid</ErrorText></Response>', false, 1 ),
			'the request to Kunaki fails'       => array( 'not_confirmed', 'The answer was: Connection timed out', self::HELD, array(), new WP_Error( 'http_request_failed', 'Connection timed out' ), false, 1 ),
			'Kunaki names no status'            => array( 'not_confirmed', 'Kunaki did not confirm order ID 567129', self::HELD, array(), '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText><OrderId>567129</OrderId></Response>', false, 1 ),
			'Kunaki answers for another order'  => array( 'not_confirmed', 'Kunaki did not confirm order ID 567129', self::HELD, array(), str_replace( '<OrderId>567129<', '<OrderId>567128<', self::STATUS_ANSWER ), false, 1 ),
			'Kunaki declined the order'         => array( 'declined', 'Kunaki declined its order 567129, so it will not be made', self::HELD, array(), $declined, false, 1 ),
		);
	}

	/**
	 * @dataProvider malformed_kunaki_order_ids
	 */
	public function test_a_malformed_kunaki_order_id_is_refused_before_anything_is_read( $typed ) {
		$meta = new \ArrayObject( self::HELD );
		$db   = $this->ready_to_record( $meta );

		$result = $this->fulfillment->record_kunaki_order_id( 100, $typed );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_kunaki_id', $result->get_error_code() );
		$this->assertSame( array(), $db->log, 'No lock, no request.' );
		$this->assertSame( array(), $this->cleaned_posts, 'The order is not read.' );
		$this->assertSame( self::HELD, $meta->getArrayCopy() );
	}

	public function malformed_kunaki_order_ids() {
		return array(
			'nothing'              => array( '' ),
			'spaces'               => array( '   ' ),
			'two numbers'          => array( '567129 567130' ),
			'markup after a number' => array( '12<b>' ),
			'a web address'        => array( 'https://kunaki.com/567129' ),
			'two lines'            => array( "567\n129" ),
			'65 characters'        => array( str_repeat( '1', 65 ) ),
			// The order box and status sync both read '0' as no ID.
			'zero'                 => array( '0' ),
		);
	}

	public function test_recording_a_kunaki_order_id_for_an_order_that_is_gone_releases_the_lock() {
		$db = $this->ready_to_record( new \ArrayObject( self::HELD ) );
		Functions\when( 'wc_get_order' )->justReturn( false );

		$result = $this->fulfillment->record_kunaki_order_id( 100, '567129' );

		$this->assertSame( 'invalid_order', $result->get_error_code() );
		$this->assertSame( array(), $db->rows );
		$this->assertSame( array(), $db->requests );
	}

	/**
	 * Kunaki has the order and has confirmed the ID. If the order then can't be
	 * saved, the marker is what stops every sender from sending it.
	 *
	 * @dataProvider saves_that_do_not_land
	 */
	public function test_a_confirmed_kunaki_order_id_whose_save_is_lost_stays_in_its_durable_marker( $save_throws ) {
		$meta = new \ArrayObject( self::HELD );
		$db   = $this->ready_to_record( $meta, array( '_kunaki_failed_100' => '[kunaki-permanent] An older failure.' ) );
		if ( $save_throws ) {
			$this->save_throws = true;
		} else {
			$this->writes_lost( '_kunaki_submitted' );
		}

		$result = $this->fulfillment->record_kunaki_order_id( 100, '567129' );

		$this->assertSame( 'save_failed', $result->get_error_code() );
		$this->assertStringContainsString( 'Click Record ID again', $result->get_error_message() );
		$this->assertSame( '567129', $db->rows['_kunaki_submitted_100'] );
		// Not sent as far as the database knows, so its failure stays on record too.
		$this->assertArrayHasKey( '_kunaki_failed_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
		$this->assertSame( array(), $this->note_args );
	}

	public function saves_that_do_not_land() {
		return array(
			'the save throws'                       => array( true ),
			'the write is lost without an error'    => array( false ),
		);
	}

	public function test_a_second_click_after_a_lost_save_records_the_id_without_asking_kunaki_again() {
		// The lost save took the failure off the order and left the marker.
		$meta = new \ArrayObject();
		$db   = $this->ready_to_record( $meta, array( '_kunaki_submitted_100' => '567129' ) );

		$result = $this->fulfillment->record_kunaki_order_id( 100, '567129' );

		$this->assertTrue( $result );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( '567129', $meta['_kunaki_order_id'] );
		$this->assertSame( 'yes', $meta['_kunaki_all_items'] );
		$this->assertSame( array(), $db->requests );
		$this->assertSame( array(), $db->queries );
		$this->assertSame( array(), $db->rows );
		$this->assertStringContainsString( '567129 was entered by hand', $this->note_args[0][0] );
	}

	/**
	 * Marked sent without its ID, the order would leave the Failures page and
	 * lose its Kunaki box, with the ID in a marker nothing reads. It stays as
	 * it was instead: held, with the field still on its page.
	 *
	 * @dataProvider id_saves_that_do_not_land
	 */
	public function test_a_confirmed_kunaki_order_id_that_is_not_saved_leaves_the_order_held( $save_throws ) {
		$meta = new \ArrayObject( self::HELD );
		$db   = $this->ready_to_record( $meta, array( '_kunaki_failed_100' => '[kunaki-permanent] An older failure.' ) );
		if ( $save_throws ) {
			$this->meta_save_throws = true;
		} else {
			$this->writes_lost( '_kunaki_order_id' );
		}
		$status = 'left over';

		$result = $this->fulfillment->record_kunaki_order_id( 100, '567129', $status );

		$this->assertSame( 'save_failed', $result->get_error_code() );
		$this->assertStringContainsString( 'Click Record ID again', $result->get_error_message() );
		$this->assertSame( '', $status );
		$this->assertArrayNotHasKey( '_kunaki_submitted', $meta, '"Sent" is never written before the ID is known to be saved.' );
		foreach ( self::HELD as $key => $value ) {
			$this->assertSame( $value, $meta[ $key ], 'Still held, so still listed, with the field on its page.' );
		}
		$this->assertSame( 'exhausted', Kunaki_Order_Fulfillment::get_failure_state( wc_get_order( 100 ) ) );
		$this->assertSame( 0, $this->order_saves );
		// Kunaki confirmed the ID, so it stays where every sender looks first.
		$this->assertSame( '567129', $db->rows['_kunaki_submitted_100'] );
		$this->assertArrayHasKey( '_kunaki_failed_100', $db->rows );
		$this->assertArrayNotHasKey( '_kunaki_lock_100', $db->rows );
		$this->assertSame( array(), $this->note_args );
	}

	public function test_a_second_click_records_the_id_of_an_order_that_is_still_held() {
		// The first click's save of the ID was lost: the order is as it was, and the marker has the ID.
		$meta = new \ArrayObject( self::HELD );
		$db   = $this->ready_to_record( $meta, array( '_kunaki_submitted_100' => '567129' ) );

		$result = $this->fulfillment->record_kunaki_order_id( 100, '567129' );

		$this->assertTrue( $result );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( '567129', $meta['_kunaki_order_id'] );
		foreach ( array_keys( self::HELD ) as $key ) {
			$this->assertArrayNotHasKey( $key, $meta );
		}
		$this->assertSame( array(), $db->requests, 'Kunaki confirmed it on the first click.' );
		$this->assertSame( array(), $db->rows );
		$this->assertStringContainsString( '567129 was entered by hand', $this->note_args[0][0] );
	}

	/**
	 * Kunaki accepted the other order and it couldn't be saved, so its ID is
	 * only in its durable marker until it is. The query for orders can't see it.
	 *
	 * @dataProvider markers_of_other_orders
	 */
	public function test_a_kunaki_order_id_in_another_orders_durable_marker_is_refused( $other_exists, $named ) {
		$meta = new \ArrayObject( self::HELD );
		$rows = array( '_kunaki_submitted_77' => '567129' );
		$db   = $this->ready_to_record( $meta, $rows );
		$this->another_order( 77, $other_exists ? '1077' : null );

		$result = $this->fulfillment->record_kunaki_order_id( 100, '567129' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'id_in_use', $result->get_error_code() );
		$this->assertSame( 'Kunaki order ID 567129 is already recorded on order #' . $named . ', so nothing was changed. Check the ID.', $result->get_error_message() );
		$this->assertSame( array(), $db->requests, 'Kunaki is not asked about an ID another order has.' );
		$this->assertSame( self::HELD, $meta->getArrayCopy() );
		$this->assertSame( $rows, $db->rows, "The other order's marker is left alone, and none is written for this one." );
		$this->assertSame( 0, $this->order_saves );
		$this->assertSame( 0, $this->meta_saves );
	}

	public function markers_of_other_orders() {
		return array(
			'the other order is there'                        => array( true, '1077' ),
			// A marker can outlive its order. The ID was still that order's.
			'the other order is gone, and its marker is left' => array( false, '77' ),
		);
	}

	public function test_another_orders_durable_marker_with_a_different_id_does_not_stop_a_recording() {
		$meta = new \ArrayObject( self::HELD );
		$db   = $this->ready_to_record( $meta, array( '_kunaki_submitted_77' => '567128' ) );

		$this->assertTrue( $this->fulfillment->record_kunaki_order_id( 100, '567129' ) );

		$this->assertSame( '567129', $meta['_kunaki_order_id'] );
		$this->assertSame( array( '_kunaki_submitted_77' => '567128' ), $db->rows );
	}

	public function test_another_order_that_has_the_id_is_refused_whatever_its_order_number_reads() {
		// A store can filter order numbers. Whether another order has the ID doesn't depend on what one reads.
		$meta  = new \ArrayObject( self::HELD );
		$other = Mockery::mock( 'WC_Order' );
		$other->shouldReceive( 'get_order_number' )->andReturn( '' );
		$db = $this->ready_to_record( $meta, array(), self::STATUS_ANSWER, array( array( 42, 1, 0 ) ), array( $other ) );

		$result = $this->fulfillment->record_kunaki_order_id( 100, '567129' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'id_in_use', $result->get_error_code() );
		$this->assertSame( array(), $db->requests );
		$this->assertSame( self::HELD, $meta->getArrayCopy() );
		$this->assertSame( array(), $db->rows );
	}

	/**
	 * Read past the cache, and only once the lock is held: a send may have
	 * ended since the page was loaded, and this process may hold an older copy.
	 */
	public function test_recording_a_kunaki_order_id_reads_the_order_past_the_cache_under_the_lock() {
		$meta = new \ArrayObject( array( '_kunaki_submitted' => 'yes', '_kunaki_order_id' => 'KUN555' ) );
		$db   = $this->ready_to_record( $meta );
		$log  = new \ArrayObject();
		Functions\when( 'clean_post_cache' )->alias( function ( $id ) use ( $log, $db ) {
			$log[] = 'clean:' . $id . ( isset( $db->rows['_kunaki_lock_100'] ) ? ':locked' : ':not locked' );
		} );
		$order = wc_get_order( 100 );
		Functions\when( 'wc_get_order' )->alias( function ( $id ) use ( $log, $order ) {
			$log[] = 'wc_get_order:' . $id;
			return $order;
		} );

		$result = $this->fulfillment->record_kunaki_order_id( 100, '567129' );

		$this->assertSame( 'already_submitted', $result->get_error_code() );
		$this->assertSame( array( 'orders' ), \WC_Cache_Helper::$invalidated );
		$this->assertSame( array( 'clean:100:locked', 'wc_get_order:100' ), $log->getArrayCopy() );
	}

	public function test_a_kunaki_order_id_already_on_record_from_a_send_wins_over_the_one_typed() {
		$meta = new \ArrayObject( self::HELD );
		// A failure's durable marker is left as well: sent, the order has no use for it.
		$started = (string) ( time() - 600 );
		$db      = $this->ready_to_record( $meta, array( '_kunaki_submitted_100' => 'KUN555', '_kunaki_sending_100' => $started, '_kunaki_failed_100' => '[kunaki-permanent] An older failure.' ) );

		$result = $this->fulfillment->record_kunaki_order_id( 100, '567129' );

		$this->assertSame( 'already_submitted', $result->get_error_code() );
		// Restored from the send's marker: what the send saves with the ID, and
		// its send time from the record the send left.
		$this->assertSame( 'yes', $meta['_kunaki_all_items'] );
		$this->assertSame( Kunaki_Order_Fulfillment::get_address_hash( wc_get_order( 100 ) ), $meta['_kunaki_address_hash'] );
		$this->assertSame( gmdate( 'c', (int) $started ), $meta['_kunaki_submitted_at'] );
		// The marker can be Kunaki's answer to a send, or an earlier Record ID click whose save was lost.
		$this->assertStringContainsString( 'already had Kunaki order ID KUN555 on record, from a send or from an earlier Record ID. That ID was kept', $result->get_error_message() );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( 'KUN555', $meta['_kunaki_order_id'] );
		$this->assertSame( array(), $db->requests, 'Kunaki gave that ID itself.' );
		$this->assertSame( array(), $db->rows );
		$this->assertStringContainsString( 'KUN555 (recovered from fallback marker)', $this->note_args[0][0] );
	}

	/**
	 * An ID typed by hand: when Kunaki got the order isn't known, even with a
	 * send record left. The order may not be the one that send made.
	 */
	public function test_recording_an_id_leaves_the_send_time_empty_even_with_a_send_record() {
		$meta = new \ArrayObject( self::HELD );
		$this->ready_to_record( $meta, array( '_kunaki_sending_100' => (string) ( time() - 600 ) ) );

		$result = $this->fulfillment->record_kunaki_order_id( 100, '567129' );

		$this->assertTrue( $result );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( '567129', $meta['_kunaki_order_id'] );
		$this->assertArrayNotHasKey( '_kunaki_submitted_at', $meta );
	}

	public function test_an_id_on_record_from_a_send_stays_there_when_the_order_cannot_be_saved() {
		$meta = new \ArrayObject( self::HELD );
		$rows = array( '_kunaki_submitted_100' => 'KUN555', '_kunaki_failed_100' => '[kunaki-permanent] An older failure.' );
		$db   = $this->ready_to_record( $meta, $rows );
		$this->writes_lost( '_kunaki_submitted' );

		$result = $this->fulfillment->record_kunaki_order_id( 100, '567129' );

		$this->assertSame( 'save_failed', $result->get_error_code() );
		// Not sent as far as the database knows, so its failure stays on record too.
		$this->assertSame( $rows, $db->rows );
		$this->assertSame( array(), $this->note_args );
	}

	/**
	 * Kunaki would turn the request away, and the admin would be shown its
	 * login error as the reason the ID wasn't confirmed.
	 */
	public function test_kunaki_is_not_asked_about_an_id_while_the_password_cannot_be_decrypted() {
		$meta = new \ArrayObject( self::HELD );
		$db   = $this->ready_to_record( $meta );
		$this->stub_options( array( 'kunaki_wc_decrypt_failed' => 'yes' ) );

		$result = $this->fulfillment->record_kunaki_order_id( 100, '567129' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'kunaki_credentials_invalid', $result->get_error_code() );
		$this->assertStringContainsString( 'Kunaki was not asked about this ID and nothing was changed. Re-enter your password in the Kunaki settings', $result->get_error_message() );
		$this->assertSame( array(), $db->requests );
		$this->assertSame( self::HELD, $meta->getArrayCopy() );
		$this->assertSame( array(), $db->rows, 'No marker is written, and the lock is released.' );
		$this->assertSame( 0, $this->order_saves );
		$this->assertSame( array(), $this->note_args );
	}

	/**
	 * Reading the password is what flags it. Checked before the client is
	 * built, the first click after a change of salts would still ask Kunaki.
	 */
	public function test_kunaki_is_not_asked_on_the_first_read_of_a_password_that_cannot_be_decrypted() {
		$meta    = new \ArrayObject( self::HELD );
		$db      = $this->ready_to_record( $meta );
		$options = $this->stub_options( array( 'kunaki_wc_password' => base64_encode( str_repeat( 'x', 48 ) ) ) );
		Functions\when( 'wp_salt' )->justReturn( 'salts-that-were-changed' );

		$result = $this->fulfillment->record_kunaki_order_id( 100, '567129' );

		$this->assertSame( 'kunaki_credentials_invalid', $result->get_error_code() );
		$this->assertSame( 'yes', $options['kunaki_wc_decrypt_failed'] );
		$this->assertSame( array(), $db->requests );
		$this->assertSame( self::HELD, $meta->getArrayCopy() );
		$this->assertSame( array(), $db->rows );
	}

	public function test_an_id_in_the_durable_marker_is_recorded_while_the_password_cannot_be_decrypted() {
		// Kunaki confirmed it before the save was lost, and isn't asked again.
		$meta = new \ArrayObject();
		$db   = $this->ready_to_record( $meta, array( '_kunaki_submitted_100' => '567129' ) );
		$this->stub_options( array( 'kunaki_wc_decrypt_failed' => 'yes' ) );

		$this->assertTrue( $this->fulfillment->record_kunaki_order_id( 100, '567129' ) );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( '567129', $meta['_kunaki_order_id'] );
		$this->assertSame( array(), $db->requests );
		$this->assertSame( array(), $db->rows );
	}

	public function test_recording_hands_back_the_status_kunaki_reported() {
		$meta = new \ArrayObject( self::HELD );
		$this->ready_to_record( $meta, array(), str_replace( 'PROCESSING', 'shipped', self::STATUS_ANSWER ) );
		$status = 'left over';

		$this->assertTrue( $this->fulfillment->record_kunaki_order_id( 100, '567129', $status ) );
		$this->assertSame( 'SHIPPED', $status );
		// Handed back, not saved on the order: status sync saves it.
		$this->assertArrayNotHasKey( '_kunaki_order_status', $meta->getArrayCopy() );
	}

	public function test_no_status_is_handed_back_when_the_order_is_not_saved() {
		$meta = new \ArrayObject( self::HELD );
		$this->ready_to_record( $meta );
		$this->writes_lost( '_kunaki_submitted' );
		$status = 'left over';

		$result = $this->fulfillment->record_kunaki_order_id( 100, '567129', $status );

		$this->assertSame( 'save_failed', $result->get_error_code() );
		$this->assertSame( '', $status );
	}

	public function test_nothing_is_changed_when_the_durable_marker_cannot_be_written() {
		$meta         = new \ArrayObject( self::HELD );
		$db           = $this->ready_to_record( $meta );
		$db->refuse[] = '_kunaki_submitted_100';

		$result = $this->fulfillment->record_kunaki_order_id( 100, '567129' );

		// Saved without it, a lost save would leave nothing to stop a second send.
		$this->assertSame( 'save_failed', $result->get_error_code() );
		$this->assertSame( self::HELD, $meta->getArrayCopy() );
		$this->assertSame( 0, $this->order_saves );
		$this->assertSame( array(), $db->rows );
	}

	public function test_the_lock_is_released_when_recording_a_kunaki_order_id_throws() {
		$db = $this->ready_to_record( new \ArrayObject( self::HELD ) );
		Functions\when( 'wc_get_orders' )->alias( function () {
			throw new \RuntimeException( 'DB down' );
		} );

		try {
			$this->fulfillment->record_kunaki_order_id( 100, '567129' );
			$this->fail( 'Expected the exception to reach the caller.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'DB down', $e->getMessage() );
		}

		$this->assertSame( array(), $db->rows );
		$this->assertSame( array(), $db->requests );
	}

	/**
	 * @dataProvider record_answers_by_order_status
	 */
	public function test_ajax_records_the_kunaki_order_id_and_says_whether_tracking_is_checked( $status, $says ) {
		$meta = new \ArrayObject( self::HELD );
		$db   = $this->ready_to_record( $meta, array(), self::STATUS_ANSWER, array( array( 42, 1, 0 ) ), array(), $status );

		$message = $this->recorded_through_ajax( ' 567129 ' );

		// The ID as it was recorded, not as it was typed.
		$this->assertSame( 'Recorded under Kunaki order ID 567129, which Kunaki reports as PROCESSING. ' . $says, $message );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
		$this->assertSame( '567129', $meta['_kunaki_order_id'] );
		$this->assertSame( array(), $db->rows );
	}

	public function record_answers_by_order_status() {
		return array(
			'processing' => array( 'processing', "Kunaki's status and tracking for this order are now checked automatically." ),
			// Recorded all the same: moved back to Processing unrecorded, it would be sent again.
			'on hold'    => array( 'on-hold', "This order won't be sent to Kunaki again. Its tracking is only checked while the order is Processing." ),
			'completed'  => array( 'completed', "This order won't be sent to Kunaki again. Its tracking is only checked while the order is Processing." ),
		);
	}

	/**
	 * Kunaki's answer doesn't say whose order the ID is. A status the admin
	 * doesn't expect of this order is the one sign of a wrong ID.
	 */
	public function test_ajax_names_the_status_kunaki_reported_for_the_id() {
		$this->ready_to_record( new \ArrayObject( self::HELD ), array(), str_replace( 'PROCESSING', 'shipped', self::STATUS_ANSWER ) );

		$message = $this->recorded_through_ajax( '567129' );

		$this->assertStringStartsWith( 'Recorded under Kunaki order ID 567129, which Kunaki reports as SHIPPED. ', (string) $message );
	}

	public function test_ajax_names_no_status_when_kunaki_was_not_asked_again() {
		// A second click after a lost save: the ID is in the durable marker.
		$meta = new \ArrayObject();
		$db   = $this->ready_to_record( $meta, array( '_kunaki_submitted_100' => '567129' ) );

		$message = $this->recorded_through_ajax( '567129' );

		$this->assertSame( "Recorded. Kunaki's status and tracking for this order are now checked automatically.", $message );
		$this->assertSame( array(), $db->requests );
		$this->assertSame( 'yes', $meta['_kunaki_submitted'] );
	}

	/**
	 * What the Record ID request answers when it records order 100's ID.
	 *
	 * @param string $posted The Kunaki order ID as posted.
	 * @return string|null The message of the success answer.
	 */
	private function recorded_through_ajax( $posted ) {
		$_POST['order_id']        = '100';
		$_POST['kunaki_order_id'] = $posted;

		Functions\expect( 'check_ajax_referer' )->once()->with( 'kunaki_record_order_id', 'nonce' );
		Functions\expect( 'current_user_can' )->once()->with( 'manage_woocommerce' )->andReturn( true );
		Functions\expect( 'wp_send_json_error' )->never();
		$message = null;
		Functions\expect( 'wp_send_json_success' )->once()->andReturnUsing( function ( $data ) use ( &$message ) {
			$message = $data['message'];
		} );

		( new Kunaki_Retry_Queue() )->ajax_record_order_id();

		return $message;
	}

	/**
	 * Markup stripped off first, "12<b>" would be recorded as Kunaki order 12.
	 *
	 * @dataProvider posted_ids_that_are_not_ids
	 */
	public function test_ajax_does_not_clean_up_what_was_typed_into_a_kunaki_order_id( $posted ) {
		$meta = new \ArrayObject( self::HELD );
		$db   = $this->ready_to_record( $meta );
		$_POST['order_id'] = '100';
		if ( null !== $posted ) {
			$_POST['kunaki_order_id'] = $posted;
		}

		Functions\expect( 'check_ajax_referer' )->once()->with( 'kunaki_record_order_id', 'nonce' );
		Functions\expect( 'current_user_can' )->once()->with( 'manage_woocommerce' )->andReturn( true );
		Functions\expect( 'wp_send_json_success' )->never();
		$message = null;
		Functions\expect( 'wp_send_json_error' )->once()->andReturnUsing( function ( $data ) use ( &$message ) {
			$message = $data['message'];
			throw new \RuntimeException( 'wp_die' );
		} );

		try {
			( new Kunaki_Retry_Queue() )->ajax_record_order_id();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'wp_die', $e->getMessage() );
		}

		$this->assertStringStartsWith( 'Enter the Kunaki order ID as it is shown in your Kunaki account.', (string) $message );
		$this->assertSame( array(), $db->log );
		$this->assertSame( self::HELD, $meta->getArrayCopy() );
	}

	public function posted_ids_that_are_not_ids() {
		return array(
			'markup after a number' => array( '12<b>' ),
			'a list'                => array( array( '567129' ) ),
			'nothing posted'        => array( null ),
		);
	}

	/**
	 * Order 100, with a failed or held send on record, over a wpdb that keeps
	 * its rows, with Kunaki answering a status request.
	 *
	 * @param \ArrayObject $meta   The order's meta, including what the code under test writes.
	 * @param array        $rows   wp_options rows to start with.
	 * @param mixed        $answer Kunaki's answer to the status request: a response body, or a WP_Error.
	 * @param array        $lines  The order's lines (see create_order_with_refunds()).
	 * @param array        $others What the query for other orders with the same Kunaki ID returns.
	 * @param string       $status The order's status.
	 * @return object The wpdb's state (see mock_wpdb_send_rows()), plus `requests` (bodies sent to Kunaki),
	 *                `lock_at_request` (whether the order's lock was held then) and `queries` (order queries made).
	 */
	private function ready_to_record( \ArrayObject $meta, array $rows = array(), $answer = self::STATUS_ANSWER, array $lines = array( array( 42, 1, 0 ) ), array $others = array(), $status = 'processing' ) {
		$this->create_order_with_refunds( $lines, $meta, new \ArrayObject(), $status );
		$this->stub_options( array() );
		$db                  = $this->mock_wpdb_send_rows( $rows );
		$db->requests        = array();
		$db->lock_at_request = null;
		$db->queries         = array();
		Functions\when( 'wp_remote_post' )->alias( function ( $url, $args ) use ( $db, $answer ) {
			$db->log[]           = 'request';
			$db->requests[]      = (string) $args['body'];
			$db->lock_at_request = isset( $db->rows['_kunaki_lock_100'] );
			return $answer instanceof WP_Error ? $answer : array( 'body' => $answer );
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( function ( $response ) {
			return $response['body'];
		} );
		Functions\when( 'wc_get_orders' )->alias( function ( $args ) use ( $db, $others ) {
			$db->queries[] = $args;
			return $others;
		} );
		Functions\when( 'wc_get_order_statuses' )->justReturn( self::ORDER_STATUSES );
		return $db;
	}

	/**
	 * Have wc_get_order() answer for another order as well as order 100.
	 *
	 * @param int         $other_id The other order's ID.
	 * @param string|null $number   Its order number, or null if it no longer exists.
	 */
	private function another_order( $other_id, $number ) {
		$order_100 = wc_get_order( 100 );
		$other     = false;
		if ( null !== $number ) {
			$other = Mockery::mock( 'WC_Order' );
			$other->shouldReceive( 'get_order_number' )->andReturn( $number );
		}
		Functions\when( 'wc_get_order' )->alias( function ( $id ) use ( $order_100, $other, $other_id ) {
			return (int) $id === $other_id ? $other : $order_100;
		} );
	}

	/**
	 * Order 100 with one disc, ready to be sent, over a wpdb that keeps its rows.
	 *
	 * @param \ArrayObject $meta    The order's meta, including what the code under test writes.
	 * @param array        $rows    wp_options rows to start with.
	 * @param mixed        $answer  Kunaki's answer: a response body, or a WP_Error for a failed request. Null for an order ID.
	 * @param array        $options Options to start with.
	 * @return array The order, and the wpdb's state (see mock_wpdb_send_rows()), which also logs each Kunaki request.
	 */
	private function ready_to_send( \ArrayObject $meta, array $rows = array(), $answer = null, array $options = array() ) {
		$order = $this->create_order_with_refunds( array( array( 42, 1, 0 ) ), $meta, new \ArrayObject() );
		$this->stub_options( $options );
		$db     = $this->mock_wpdb_send_rows( $rows );
		$answer = null === $answer ? '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText><OrderId>KUN777</OrderId></Response>' : $answer;
		Functions\when( 'wp_remote_post' )->alias( function () use ( $db, $answer ) {
			$db->log[]              = 'request';
			$db->sending_at_request = isset( $db->rows['_kunaki_sending_100'] ) ? $db->rows['_kunaki_sending_100'] : null;
			return $answer instanceof WP_Error ? $answer : array( 'body' => $answer );
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( function ( $response ) {
			return $response['body'];
		} );
		return array( $order, $db );
	}

	/** A rate lookup's answer. */
	const RATES = '<Response><ErrorCode>0</ErrorCode><ErrorText>success</ErrorText><Option><Description>USPS First Class Mail</Description><DeliveryTime>2-5 business days</DeliveryTime><Price>6.29</Price></Option></Response>';

	/**
	 * Order 100 ready to send while the circuit breaker is open with its
	 * cooldown over, so a probe is due. Kunaki's answers are given in turn: the
	 * lookup's first. Each request is logged as 'lookup' or 'request'.
	 *
	 * @param \ArrayObject $meta    The order's meta.
	 * @param array        $answers An XML body, a response array, or a WP_Error, per request.
	 * @param array        $options More options.
	 * @return array The order, the wpdb's state, the order's notes, and the options.
	 */
	private function ready_with_a_probe_due( \ArrayObject $meta, array $answers, array $options = array() ) {
		$notes   = new \ArrayObject();
		$order   = $this->create_order_with_refunds( array( array( 42, 1, 0 ) ), $meta, $notes );
		$options = $this->stub_options( $options + array(
			'kunaki_wc_circuit_breaker'  => wp_json_encode( array( 'state' => 'open', 'failure_count' => 5, 'last_failure_at' => time() - 600, 'opened_at' => time() - 600, 'probe_at' => 0 ) ),
			'kunaki_wc_circuit_cooldown' => 5,
			'kunaki_wc_max_retries'      => 3,
		) );
		$db = $this->mock_wpdb_send_rows( array() );
		// The probe's claim: an update that only matches the state the breaker read.
		$GLOBALS['wpdb']->shouldReceive( 'update' )->andReturnUsing( function ( $table, $data, $where ) use ( $options ) {
			if ( 'kunaki_wc_circuit_breaker' !== ( $where['option_name'] ?? '' ) || $options['kunaki_wc_circuit_breaker'] !== $where['option_value'] ) {
				return 0;
			}
			$options['kunaki_wc_circuit_breaker'] = $data['option_value'];
			return 1;
		} );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'wp_remote_post' )->alias( function ( $url, $args ) use ( $db, &$answers ) {
			$db->log[] = 0 === strpos( $args['body'], '<ShippingOptions>' ) ? 'lookup' : 'request';
			$answer    = array_shift( $answers );
			if ( null === $answer ) {
				throw new \RuntimeException( 'An unexpected Kunaki request.' );
			}
			return is_string( $answer ) ? array( 'response' => array( 'code' => 200 ), 'body' => $answer ) : $answer;
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( function ( $response ) {
			return $response['response']['code'] ?? 200;
		} );
		Functions\when( 'wp_remote_retrieve_body' )->alias( function ( $response ) {
			return $response['body'] ?? '';
		} );
		return array( $order, $db, $notes, $options );
	}

	/**
	 * The Kunaki requests in a wpdb log, in order: 'lookup' or 'request'.
	 */
	private function kunaki_requests( $db ) {
		return array_values( array_filter( $db->log, function ( $event ) {
			return 'lookup' === $event || 'request' === $event;
		} ) );
	}

	/**
	 * The retry cron with nothing in its batch: only the scans at its start run.
	 *
	 * @param \WC_Order|false $order   Order 100, or false if it was deleted.
	 * @param array           $rows    wp_options rows to start with.
	 * @param array           $options Options to start with.
	 * @return object The wpdb's state.
	 */
	private function ready_for_recovery( $order, array $rows, array $options = array() ) {
		$this->stub_options( $options + array( 'kunaki_wc_max_retries' => 3 ) );
		$db = $this->mock_wpdb_send_rows( $rows );
		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'wc_get_orders' )->justReturn( array() );
		Functions\expect( 'wp_remote_post' )->never();
		return $db;
	}

	/**
	 * Only the order's lock, its send record and the Kunaki request, in the order they happened.
	 */
	private function send_events( $db ) {
		return array_values( array_filter( $db->log, function ( $event ) {
			return 'request' === $event || false !== strpos( $event, '_kunaki_lock_100' ) || false !== strpos( $event, '_kunaki_sending_100' );
		} ) );
	}

	private function assert_held_as_interrupted( \ArrayObject $meta ) {
		$this->assertSame( 'yes', $meta['_kunaki_fulfillment_exhausted'] );
		$this->assertStringContainsString( "started at 2026-12-01 14:02 and stopped before Kunaki's answer was recorded", $meta['_kunaki_fulfillment_last_error'] );
		$this->assertStringContainsString( "If Kunaki has the order, don't retry", $meta['_kunaki_fulfillment_last_error'] );
		$this->assert_says_to_record_the_kunaki_order_id( $meta['_kunaki_fulfillment_last_error'] );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_error', $meta );
	}

	/**
	 * What a hold tells the admin to do when Kunaki has the order. Not to
	 * complete it by hand: that leaves it unsent here, with no tracking.
	 */
	private function assert_says_to_record_the_kunaki_order_id( $message ) {
		$this->assertStringContainsString( "don't retry: it would be made and billed twice. Enter its Kunaki order ID on the order page instead, and its tracking will sync. If Kunaki doesn't have it, retry.", $message );
		$this->assertStringNotContainsString( 'by hand', $message );
	}

	public function test_recover_orphaned_failure_restores_meta() {
		$this->saves_land();
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '' );
		$order->shouldReceive( 'update_meta_data' )
			->with( '_kunaki_fulfillment_error', 'Connection timed out' )->once();
		$order->shouldReceive( 'update_meta_data' )
			->with( '_kunaki_fulfillment_failed_at', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'update_meta_data' )
			->with( '_kunaki_fulfillment_attempts', 1 )->once();
		// Restored as retrying, so a hold left by the failed save is cleared:
		// a Retry's "started, no result" hold, for one.
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_exhausted' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_last_error' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		$marker = (object) array(
			'option_name'  => '_kunaki_failed_100',
			'option_value' => 'Connection timed out',
		);

		$wpdb = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function () { return 'prepared_query'; } );
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( function ( $text ) { return $text; } );
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn( array( $marker ) );
		// Then the scan for sends that died while they waited for Kunaki, which finds none.
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn( array() );
		$wpdb->shouldReceive( 'delete' )
			->with( 'wp_options', array( 'option_name' => '_kunaki_failed_100' ) )->once();
		$GLOBALS['wpdb'] = $wpdb;

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );
		Functions\expect( 'wc_get_orders' )->once()->andReturn( array() );
		Functions\expect( 'get_option' )->with( 'kunaki_wc_max_retries', 3 )->andReturn( '3' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->fulfillment->retry_failed_orders();
	}

	public function test_fallback_marker_recovery_adds_order_note() {
		$this->saves_land();
		$this->mock_wpdb_marker( 'KUN555' );

		$order = $this->create_order_mock();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$this->send_saved_what_it_saves_with_the_id( $order );
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save_meta_data' )->once();
		$order->shouldReceive( 'save' )->once();
		$order->shouldReceive( 'add_order_note' )
			->with( Mockery::pattern( '/KUN555.*recovered/' ), false )->once();

		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->fulfillment->handle_order_processing( 100, $order );
	}

	/**
	 * A process that sends an order and can't save it writes the durable
	 * marker before it releases the lock. A process that read "no marker"
	 * before taking the lock would then send the order again, so the marker
	 * is read under the lock, after the fresh re-check, and restored onto
	 * that fresh copy.
	 */
	public function test_fallback_marker_is_read_under_the_lock_and_restored_onto_a_fresh_copy() {
		$this->saves_land();
		$db = $this->mock_wpdb_marker( 'KUN555' );

		// This process's copy, from before the other process sent the order.
		$stale = $this->create_order_mock();
		$stale->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$stale->shouldNotReceive( 'update_meta_data' );
		$stale->shouldNotReceive( 'save_meta_data' );
		$stale->shouldNotReceive( 'save' );

		// Its saves failed, so the order itself still doesn't say "submitted".
		$fresh = $this->create_order_mock();
		$fresh->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$this->send_saved_what_it_saves_with_the_id( $fresh );
		$fresh->shouldNotReceive( 'get_items' );
		$fresh->shouldReceive( 'update_meta_data' )->with( '_kunaki_order_id', 'KUN555' )->once();
		$fresh->shouldReceive( 'update_meta_data' )->with( '_kunaki_submitted', 'yes' )->once();
		$fresh->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$fresh->shouldReceive( 'save_meta_data' )->once();
		$fresh->shouldReceive( 'save' )->once();
		$fresh->shouldReceive( 'add_order_note' )->once();

		$log = $db->log;
		Functions\when( 'clean_post_cache' )->alias( function ( $id ) use ( $log ) {
			$log[] = 'clean:' . $id;
		} );
		Functions\when( 'wc_get_order' )->alias( function ( $id ) use ( $log, $fresh ) {
			$log[] = 'wc_get_order:' . $id;
			return $fresh;
		} );
		Functions\expect( 'wp_remote_post' )->never();
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->fulfillment->handle_order_processing( 100, $stale );

		$this->assertSame( array( 'lock', 'clean:100', 'wc_get_order:100', 'marker' ), $log->getArrayCopy() );
		// The send record goes with the marker: the order is marked sent. So
		// does a failure's durable marker, which the retry cron would restore.
		$this->assertSame( array( '_kunaki_submitted_100', '_kunaki_sending_100', '_kunaki_failed_100', '_kunaki_lock_100' ), $db->deleted );
	}

	public function test_fallback_marker_is_not_read_when_the_lock_is_taken() {
		$db = $this->mock_wpdb_marker( 'KUN555', false );

		$order = $this->create_order_mock();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldNotReceive( 'update_meta_data' );
		Functions\expect( 'wc_get_order' )->never();
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->fulfillment->handle_order_processing( 100, $order );

		// Restored by whichever process holds the lock, or by the next run.
		$this->assertSame( array( 'lock' ), $db->log->getArrayCopy() );
		$this->assertSame( array(), $db->deleted );
	}

	public function test_race_condition_recheck_skips_already_submitted() {
		$this->mock_wpdb_lock( true );

		$order = $this->create_order_mock();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );

		// After lock acquired, re-fetch returns order already submitted.
		$refetched = Mockery::mock( 'WC_Order' );
		$refetched->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( 'yes' );

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $refetched );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		// Should never attempt to get items or submit.
		$refetched->shouldNotReceive( 'get_items' );
		$refetched->shouldNotReceive( 'update_meta_data' );

		$this->fulfillment->handle_order_processing( 100, $order );
	}

	public function test_save_fails_but_save_meta_succeeds() {
		$this->saves_land();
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
		$item->shouldReceive( 'get_id' )->andReturn( 20 );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' )->byDefault();
		$order->shouldReceive( 'get_items' )->andReturn( array( $item ) );
		$order->shouldReceive( 'get_qty_refunded_for_item' )->andReturn( 0 );

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );
		Functions\expect( 'get_post_meta' )->with( 42, '_kunaki_product_id', true )->andReturn( 'PXZZ111111' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->setup_shipping_methods_on_order( $order );
		$this->setup_address_on_order( $order );

		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( array( 'body' => '<Response><ErrorCode>0</ErrorCode><OrderId>KUN555</OrderId></Response>' ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->andReturn(
			'<Response><ErrorCode>0</ErrorCode><OrderId>KUN555</OrderId></Response>'
		);

		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		// save() throws, but save_meta_data() succeeds: once for the ID on its
		// own, once more to mark the order sent.
		$order->shouldReceive( 'save' )->once()->andThrow( new \RuntimeException( 'DB down' ) );
		$order->shouldReceive( 'save_meta_data' )->twice();
		$order->shouldReceive( 'add_order_note' )->once();

		$this->fulfillment->handle_order_processing( 100, $order );

		// Saved as sent: the lock, the send record and the durable marker written
		// before the saves all go.
		$this->assertContains( array( 'option_name' => '_kunaki_lock_100' ), $delete_calls );
		$this->assertContains( array( 'option_name' => '_kunaki_sending_100' ), $delete_calls );
		$this->assertContains( array( 'option_name' => '_kunaki_submitted_100' ), $delete_calls );
	}

	public function test_recover_orphaned_failures_deleted_order_cleans_marker() {
		$marker = (object) array(
			'option_name'  => '_kunaki_failed_999',
			'option_value' => 'Connection timed out',
		);

		$wpdb = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function () { return 'prepared_query'; } );
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( function ( $text ) { return $text; } );
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn( array( $marker ) );
		// Then the scan for sends that died while they waited for Kunaki, which finds none.
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn( array() );
		// Marker should be cleaned up even though order doesn't exist.
		$wpdb->shouldReceive( 'delete' )
			->with( 'wp_options', array( 'option_name' => '_kunaki_failed_999' ) )->once();
		$GLOBALS['wpdb'] = $wpdb;

		Functions\expect( 'wc_get_order' )->with( 999 )->andReturn( false );
		Functions\expect( 'wc_get_orders' )->once()->andReturn( array() );
		Functions\expect( 'get_option' )->with( 'kunaki_wc_max_retries', 3 )->andReturn( '3' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->fulfillment->retry_failed_orders();
	}

	public function test_recover_orphaned_failures_save_throws_leaves_marker() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '' );
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save_meta_data' )->once()
			->andThrow( new \RuntimeException( 'DB down' ) );

		$marker = (object) array(
			'option_name'  => '_kunaki_failed_100',
			'option_value' => 'Connection timed out',
		);

		$wpdb = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function () { return 'prepared_query'; } );
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( function ( $text ) { return $text; } );
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn( array( $marker ) );
		// Then the scan for sends that died while they waited for Kunaki, which finds none.
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn( array() );
		// Marker should NOT be deleted when save_meta_data() throws.
		$wpdb->shouldNotReceive( 'delete' );
		$GLOBALS['wpdb'] = $wpdb;

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );
		Functions\expect( 'wc_get_orders' )->once()->andReturn( array() );
		Functions\expect( 'get_option' )->with( 'kunaki_wc_max_retries', 3 )->andReturn( '3' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->fulfillment->retry_failed_orders();
	}

	public function test_record_failure_writes_durable_marker_on_save_throw() {
		$order = $this->create_full_order_mock( 'PXZZ111111' );

		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( new \WP_Error( 'timeout', 'Connection timed out' ) );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '' );
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		// A retryable failure clears any held state: the order is retrying.
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_exhausted' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_last_error' )->once();
		$order->shouldReceive( 'save_meta_data' )->once()->andThrow( new \RuntimeException( 'DB down' ) );
		$order->shouldReceive( 'add_order_note' )->zeroOrMoreTimes();

		$queries = array();
		$wpdb = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function () { return 'prepared_query'; } );
		$wpdb->shouldReceive( 'get_var' )->andReturn( null );
		$wpdb->shouldReceive( 'query' )->andReturnUsing( function ( $q ) use ( &$queries ) {
			$queries[] = $q;
			return 1;
		} );
		$wpdb->shouldReceive( 'delete' )->andReturn( true );
		$GLOBALS['wpdb'] = $wpdb;

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );

		$this->fulfillment->handle_order_processing( 100, $order );

		// The durable marker query should contain '_kunaki_failed_100'.
		$this->assertTrue(
			count( $queries ) > 0,
			'At least one query should have been executed (including the durable failure marker).'
		);
	}

	public function test_display_order_info_returns_early_when_no_data() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_id' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_status' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_error' )->andReturn( '' );

		ob_start();
		$this->fulfillment->display_kunaki_order_info( $order );
		$html = ob_get_clean();

		$this->assertEmpty( $html );
	}

	public function test_display_order_info_shows_submitted_order_with_tracking() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_id' )->andReturn( 'KUN555' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( 'yes' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_status' )->andReturn( 'SHIPPED' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_tracking_id' )->andReturn( '9400111' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_tracking_type' )->andReturn( 'USPS' );

		ob_start();
		$this->fulfillment->display_kunaki_order_info( $order );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'KUN555', $html );
		$this->assertStringContainsString( 'SHIPPED', $html );
		$this->assertStringContainsString( 'USPS', $html );
		$this->assertStringContainsString( '9400111', $html );
		$this->assertStringNotContainsString( 'Retry', $html );
	}

	/**
	 * @dataProvider tracking_lines
	 */
	public function test_display_order_info_names_the_carrier_only_when_there_is_one( $type, $line ) {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_id' )->andReturn( 'KUN555' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( 'yes' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_status' )->andReturn( 'SHIPPED' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_tracking_id' )->andReturn( '9400111' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_tracking_type' )->andReturn( $type );

		ob_start();
		$this->fulfillment->display_kunaki_order_info( $order );
		$html = ob_get_clean();

		$this->assertStringContainsString( "<p><strong>Tracking:</strong> {$line}</p>", $html );
	}

	public static function tracking_lines() {
		return array(
			'a carrier'              => array( 'USPS', 'USPS &ndash; 9400111' ),
			'nothing sent'           => array( '', '9400111' ),
			"Kunaki's word for none" => array( 'NA', '9400111' ),
		);
	}

	public function test_display_order_info_shows_failed_with_retry_button() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_id' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_status' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_error' )->andReturn( 'Connection timed out' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '2' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_failed_at' )->andReturn( '2026-01-15T10:00:00+00:00' );
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );

		ob_start();
		$this->fulfillment->display_kunaki_order_info( $order );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Failed', $html );
		$this->assertStringContainsString( 'Connection timed out', $html );
		$this->assertStringContainsString( 'Retry Submission', $html );
		$this->assertStringContainsString( 'data-order-id="100"', $html );
	}

	public function test_display_order_info_shows_exhausted_with_last_error_and_retry_button() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_id' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_status' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( 'yes' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_error' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_last_error' )->andReturn( 'Connection timed out' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '3' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_failed_at' )->andReturn( '' );
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );

		ob_start();
		$this->fulfillment->display_kunaki_order_info( $order );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'retries stopped', $html );
		$this->assertStringContainsString( 'Connection timed out', $html );
		$this->assertStringContainsString( 'Retry Submission', $html );
	}

	/**
	 * @dataProvider orders_whose_kunaki_order_id_can_be_recorded
	 */
	public function test_display_order_info_offers_to_record_the_kunaki_order_id( array $failure, $status ) {
		$order = $this->create_waiting_order( new \ArrayObject( $failure ), new \ArrayObject(), $status );

		ob_start();
		$this->fulfillment->display_kunaki_order_info( $order );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Does Kunaki already have this order?', $html );
		$this->assertStringContainsString( 'retry it: it would be made and billed twice. Enter its Kunaki order ID instead', $html );
		$this->assertSame( 1, preg_match( '/<input[^>]*class="kunaki-record-id"[^>]*>/', $html, $field ) );
		// Inside the order's own form: with a name, it would be posted with it.
		$this->assertStringNotContainsString( 'name=', $field[0] );
		$this->assertStringContainsString( 'id="kunaki-record-id-100"', $field[0] );
		$this->assertStringContainsString( '<label for="kunaki-record-id-100">', $html );
		// Not a submit button, for the same reason.
		$this->assertStringContainsString( '<button type="button" class="button kunaki-record-button" data-order-id="100">Record ID</button>', $html );
		// Retry is only for a processing order. This is for any: see record_kunaki_order_id().
		$this->assertSame( 'processing' === $status, false !== strpos( $html, 'kunaki-retry-button' ) );
	}

	public function orders_whose_kunaki_order_id_can_be_recorded() {
		$retrying = array( '_kunaki_fulfillment_error' => 'cURL error 28: Operation timed out', '_kunaki_fulfillment_attempts' => 1 );
		return array(
			'held, processing'     => array( self::HELD, 'processing' ),
			'held, on hold'        => array( self::HELD, 'on-hold' ),
			'held, completed'      => array( self::HELD, 'completed' ),
			'retrying, processing' => array( $retrying, 'processing' ),
		);
	}

	/**
	 * @dataProvider orders_that_already_have_a_kunaki_order_id
	 */
	public function test_display_order_info_does_not_offer_to_record_an_id_for( array $order_meta ) {
		$order = $this->create_waiting_order( new \ArrayObject( $order_meta ), new \ArrayObject() );

		ob_start();
		$this->fulfillment->display_kunaki_order_info( $order );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'KUN555', $html );
		$this->assertStringNotContainsString( 'kunaki-record', $html );
	}

	public function orders_that_already_have_a_kunaki_order_id() {
		$sent = array( '_kunaki_submitted' => 'yes', '_kunaki_order_id' => 'KUN555' );
		return array(
			'a sent order'                     => array( $sent ),
			'a sent order with an old failure' => array( $sent + self::HELD ),
			'a declined order'                 => array( $sent + array( '_kunaki_order_status' => 'DECLINED' ) ),
		);
	}

	public function test_display_order_info_shows_resubmit_for_declined_processing_order() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_id' )->andReturn( 'KUN555' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_status' )->andReturn( 'DECLINED' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( 'yes' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_tracking_id' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_tracking_type' )->andReturn( '' );
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );

		ob_start();
		$this->fulfillment->display_kunaki_order_info( $order );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Kunaki declined this order', $html );
		$this->assertStringContainsString( 'Resubmit to Kunaki', $html );
		$this->assertStringContainsString( 'data-order-id="100"', $html );
	}

	public function test_display_order_info_declined_on_hold_explains_next_step() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_id' )->andReturn( 'KUN555' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_status' )->andReturn( 'DECLINED' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( 'yes' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_tracking_id' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_tracking_type' )->andReturn( '' );
		$order->shouldReceive( 'get_status' )->andReturn( 'on-hold' );

		ob_start();
		$this->fulfillment->display_kunaki_order_info( $order );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Change the order status to Processing', $html );
		$this->assertStringNotContainsString( 'kunaki-retry-button', $html );
	}

	public function test_display_order_info_warns_when_cancelled_or_address_changed_after_submission() {
		$order = $this->create_display_submitted_order( 'cancelled', 'old-hash' );

		ob_start();
		$this->fulfillment->display_kunaki_order_info( $order );
		$html = ob_get_clean();

		// Sync never refreshes cancelled orders, so the warning must stay true
		// after the admin cancels at Kunaki — it can't flatly claim Kunaki ships it.
		$this->assertStringContainsString( 'Unless it was also cancelled with Kunaki directly, Kunaki will still manufacture and ship it', $html );
		$this->assertStringContainsString( 'shipping address was changed', $html );
	}

	public function test_display_order_info_no_warning_when_address_unchanged() {
		$order = $this->create_display_submitted_order( 'processing', null );

		ob_start();
		$this->fulfillment->display_kunaki_order_info( $order );
		$html = ob_get_clean();

		$this->assertStringNotContainsString( 'still manufacture', $html );
		$this->assertStringNotContainsString( 'address was changed', $html );
	}

	/**
	 * @param string      $status    WooCommerce order status.
	 * @param string|null $sent_hash Stored address hash; null = matches current address.
	 */
	private function create_display_submitted_order( $status, $sent_hash ) {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_status' )->andReturn( $status );
		foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $field ) {
			$order->shouldReceive( 'get_shipping_' . $field )->andReturn( 'x' );
		}
		$meta = array(
			'_kunaki_order_id'      => 'KUN555',
			'_kunaki_order_status'  => 'PROCESSING',
			'_kunaki_submitted'     => 'yes',
			'_kunaki_tracking_id'   => '',
			'_kunaki_tracking_type' => '',
		);
		$meta['_kunaki_address_hash'] = null === $sent_hash ? Kunaki_Order_Fulfillment::get_address_hash( $order ) : $sent_hash;
		$order->shouldReceive( 'get_meta' )->andReturnUsing( function ( $key ) use ( $meta ) {
			return $meta[ $key ];
		} );
		return $order;
	}

	public function test_display_order_info_hides_retry_button_when_not_processing() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_id' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_status' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_error' )->andReturn( 'Connection timed out' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '2' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_failed_at' )->andReturn( '2026-01-15T10:00:00+00:00' );
		$order->shouldReceive( 'get_status' )->andReturn( 'on-hold' );

		ob_start();
		$this->fulfillment->display_kunaki_order_info( $order );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Failed', $html );
		$this->assertStringNotContainsString( 'Retry Submission', $html );
	}

	public function test_handle_order_processing_null_order_wc_get_order_returns_false() {
		Functions\expect( 'wc_get_order' )->with( 999 )->once()->andReturn( false );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		// Should return silently — no exception, no further calls.
		$this->fulfillment->handle_order_processing( 999, null );
		$this->addToAssertionCount( 1 );
	}

	public function test_max_retries_zero_falls_back_to_three() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		// Attempts = 2 — less than fallback of 3, so should NOT be exhausted.
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '2' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_failed_at' )
			->andReturn( gmdate( 'c', time() - 7200 ) );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' );
		$order->shouldReceive( 'get_items' )->andReturn( array() );
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save' )->zeroOrMoreTimes();
		$order->shouldReceive( 'add_order_note' )->zeroOrMoreTimes();

		// Should NOT be marked exhausted since fallback max_retries = 3 > 2.
		$order->shouldNotReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_exhausted', 'yes' );

		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $order ) );
		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );
		Functions\expect( 'get_option' )->with( 'kunaki_wc_max_retries', 3 )->andReturn( '0' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->mock_wpdb_lock( true );

		$this->fulfillment->retry_failed_orders();
	}

	public function test_circuit_open_records_failure_without_incrementing_attempts() {
		$this->saves_land();
		$order = $this->create_full_order_mock( 'PXZZ111111' );

		// Circuit breaker in open state, cooldown not yet elapsed.
		$open_state = wp_json_encode( array(
			'state'           => 'open',
			'failure_count'   => 5,
			'last_failure_at' => time() - 60,
			'opened_at'       => time() - 60,
		) );
		Functions\when( 'get_option' )->alias( function ( $key, $default = '' ) use ( $open_state ) {
			if ( 'kunaki_wc_circuit_breaker' === $key ) {
				return $open_state;
			}
			if ( 'kunaki_wc_circuit_cooldown' === $key ) {
				return 5;
			}
			return $default;
		} );

		// Circuit blocks the request — wp_remote_post should never be called.
		Functions\expect( 'wp_remote_post' )->never();

		// Should record error and timestamp but NOT increment attempts.
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '1' );
		// Not retrying yet: a send the open circuit turns away is recorded as usual.
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_error' )->andReturn( '' );
		$order->shouldReceive( 'update_meta_data' )
			->with( '_kunaki_fulfillment_error', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'update_meta_data' )
			->with( '_kunaki_fulfillment_failed_at', Mockery::type( 'string' ) )->once();
		$order->shouldNotReceive( 'update_meta_data' )
			->with( '_kunaki_fulfillment_attempts', Mockery::any() );
		// A retryable failure clears any held state: the order is retrying.
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_exhausted' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_last_error' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();
		$order->shouldReceive( 'add_order_note' )->once();

		// A failure that will be retried doesn't need a person yet.
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->handle_order_processing( 100, $order );
	}

	public function test_record_failure_add_order_note_throws_does_not_propagate() {
		$this->saves_land();
		$order = $this->create_full_order_mock( 'PXZZ111111' );

		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( new \WP_Error( 'timeout', 'Connection timed out' ) );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '' );
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		// A retryable failure clears any held state: the order is retrying.
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_exhausted' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_last_error' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();
		// add_order_note throws — should be caught, not propagated.
		$order->shouldReceive( 'add_order_note' )->once()
			->andThrow( new \RuntimeException( 'Note save failed' ) );

		$this->mock_wpdb_lock( true );
		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );

		// Should complete without exception — lock is released by the caller.
		$this->fulfillment->handle_order_processing( 100, $order );
		$this->addToAssertionCount( 1 );
	}

	public function test_exhaustion_save_throws_does_not_halt_loop() {
		$order1 = Mockery::mock( 'WC_Order' );
		$order1->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order1->shouldReceive( 'get_id' )->andReturn( 100 );
		$order1->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order1->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' );
		$order1->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '3' );
		$order1->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_error' )->andReturn( 'Connection timed out' );
		$order1->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_last_error', 'Connection timed out' )->once();
		$order1->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_exhausted', 'yes' )->once();
		$order1->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_error' )->once();
		$order1->shouldReceive( 'save' )->once()->andThrow( new \RuntimeException( 'DB down' ) );
		$order1->shouldReceive( 'add_order_note' )->once();

		$order2 = Mockery::mock( 'WC_Order' );
		$order2->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order2->shouldReceive( 'get_id' )->andReturn( 200 );
		$order2->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order2->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' );
		$order2->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '3' );
		$order2->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_error' )->andReturn( 'Connection timed out' );
		$order2->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_last_error', 'Connection timed out' )->once();
		$order2->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_exhausted', 'yes' )->once();
		$order2->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_error' )->once();
		$order2->shouldReceive( 'save' )->once();
		$order2->shouldReceive( 'add_order_note' )->once();

		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $order1, $order2 ) );
		Functions\expect( 'get_option' )->with( 'kunaki_wc_max_retries', 3 )->andReturn( '3' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->stub_fresh_reads( $order1, $order2 );
		$this->mock_wpdb_recovery();

		// Only order2 alerts: order1's exhausted state wasn't saved, so the next
		// cron run exhausts it again and alerts then.
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )
			->once()->with( 200, 'retries_exhausted', 'Connection timed out' );
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )
			->never()->with( 100, Mockery::any(), Mockery::any() );

		// order2 should still be processed even though order1's save() threw.
		$this->fulfillment->retry_failed_orders();
	}

	public function test_exhaustion_add_order_note_throws_does_not_propagate() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '3' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_error' )->andReturn( 'Connection timed out' );
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_last_error', 'Connection timed out' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_exhausted', 'yes' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_error' )->once();
		$order->shouldReceive( 'save' )->once();
		$order->shouldReceive( 'add_order_note' )->once()
			->andThrow( new \RuntimeException( 'Note save failed' ) );

		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $order ) );
		Functions\expect( 'get_option' )->with( 'kunaki_wc_max_retries', 3 )->andReturn( '3' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$this->stub_fresh_reads( $order );
		$this->mock_wpdb_recovery();

		// Should complete without exception; logger is called as fallback.
		$this->fulfillment->retry_failed_orders();
		$this->addToAssertionCount( 1 );
	}

	public function test_credentials_invalid_records_failure_without_incrementing_attempts() {
		$this->saves_land();
		$order = $this->create_full_order_mock( 'PXZZ111111' );

		Functions\when( 'get_option' )->alias( function ( $key, $default = '' ) {
			if ( 'kunaki_wc_decrypt_failed' === $key ) {
				return 'yes';
			}
			return $default;
		} );

		// API should never be called.
		Functions\expect( 'wp_remote_post' )->never();

		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '1' );
		$order->shouldReceive( 'update_meta_data' )
			->with( '_kunaki_fulfillment_error', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'update_meta_data' )
			->with( '_kunaki_fulfillment_failed_at', Mockery::type( 'string' ) )->once();
		$order->shouldNotReceive( 'update_meta_data' )
			->with( '_kunaki_fulfillment_attempts', Mockery::any() );
		// A retryable failure clears any held state: the order is retrying.
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_exhausted' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_last_error' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();
		$order->shouldReceive( 'add_order_note' )->once();

		$this->fulfillment->handle_order_processing( 100, $order );
	}

	public function test_credentials_invalid_retry_bails_early() {
		Functions\when( 'get_option' )->alias( function ( $key, $default = '' ) {
			if ( 'kunaki_wc_max_retries' === $key ) {
				return 3;
			}
			if ( 'kunaki_wc_decrypt_failed' === $key ) {
				return 'yes';
			}
			return $default;
		} );

		$this->mock_wpdb_recovery();

		// wc_get_orders should never be called — bail before the query.
		Functions\expect( 'wc_get_orders' )->never();

		$this->fulfillment->retry_failed_orders();
		$this->addToAssertionCount( 1 );
	}

	public function test_permanent_failure_immediately_exhausts() {
		$this->saves_land();
		$order = $this->create_submittable_order();

		Functions\expect( 'get_post_meta' )->with( 42, '_kunaki_product_id', true )->andReturn( 'PXZZ111111' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$order->shouldReceive( 'get_shipping_methods' )->andReturn( array() );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_chosen_shipping' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '' );
		$order->shouldReceive( 'update_meta_data' )
			->with( '_kunaki_fulfillment_exhausted', 'yes' )->once();
		$order->shouldNotReceive( 'update_meta_data' )
			->with( '_kunaki_fulfillment_attempts', Mockery::any() );
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_error' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();
		$order->shouldReceive( 'add_order_note' )->once();

		Actions\expectDone( 'kunaki_wc_order_needs_attention' )
			->once()->with( 100, 'permanent_failure', Mockery::type( 'string' ) );

		$this->fulfillment->handle_order_processing( 100, $order );
	}

	public function test_needs_attention_listener_that_throws_does_not_escape() {
		// It would otherwise stop the retry run that found the order.
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )
			->once()->with( 100, 'retries_exhausted', 'Connection timed out' )
			->whenHappen( function () {
				throw new \RuntimeException( 'listener blew up' );
			} );

		Kunaki_Order_Fulfillment::notify_needs_attention( 100, 'retries_exhausted', 'Connection timed out' );
	}

	public function test_permanent_failure_that_was_not_saved_does_not_alert() {
		$order = $this->create_submittable_order();

		Functions\expect( 'get_post_meta' )->with( 42, '_kunaki_product_id', true )->andReturn( 'PXZZ111111' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$order->shouldReceive( 'get_shipping_methods' )->andReturn( array() );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_chosen_shipping' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '' );
		// Set on the order just before the save that fails; read to write the marker.
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_needs_shipping' )->andReturn( 'yes' );
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save_meta_data' )->once()->andThrow( new \RuntimeException( 'DB down' ) );
		$order->shouldReceive( 'add_order_note' )->once();

		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->handle_order_processing( 100, $order );
	}

	public function test_success_path_add_order_note_throws_does_not_propagate() {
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
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save' )->once();
		// Success-path note throws — should be caught, not propagated.
		$order->shouldReceive( 'add_order_note' )->once()
			->andThrow( new \RuntimeException( 'Note save failed' ) );

		$this->fulfillment->handle_order_processing( 100, $order );
		$this->addToAssertionCount( 1 );
	}

	public function test_retry_loop_breaks_when_circuit_opens() {
		$order1 = Mockery::mock( 'WC_Order' );
		$order1->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order1->shouldReceive( 'get_id' )->andReturn( 100 );
		$order1->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order1->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' );
		$order1->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '1' );

		$order2 = Mockery::mock( 'WC_Order' );
		$order2->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order2->shouldReceive( 'get_id' )->andReturn( 200 );
		$order2->shouldReceive( 'get_meta' )->with( '_kunaki_submitted' )->andReturn( '' );
		$order2->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_exhausted' )->andReturn( '' );
		$order2->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '1' );

		Functions\expect( 'wc_get_orders' )->once()->andReturn( array( $order1, $order2 ) );

		$open_state = wp_json_encode( array(
			'state'           => 'open',
			'failure_count'   => 5,
			'last_failure_at' => time() - 60,
			'opened_at'       => time() - 60,
		) );
		Functions\when( 'get_option' )->alias( function ( $key, $default = '' ) use ( $open_state ) {
			if ( 'kunaki_wc_max_retries' === $key ) {
				return 3;
			}
			if ( 'kunaki_wc_circuit_breaker' === $key ) {
				return $open_state;
			}
			return $default;
		} );

		$this->mock_wpdb_recovery();

		// Neither order should attempt submission — circuit is open. The loop
		// stops at the first order, so the second isn't even read again.
		$read = $this->stub_fresh_reads( $order1, $order2 );
		$order1->shouldNotReceive( 'get_items' );
		$order2->shouldNotReceive( 'get_items' );
		Functions\expect( 'wp_remote_post' )->never();

		$this->fulfillment->retry_failed_orders();
		$this->assertSame( array( 100 ), $read->getArrayCopy() );
	}

	public function test_prepare_for_retry_save_throws_returns_wp_error() {
		$order = $this->create_submittable_order();
		Functions\when( 'get_post_meta' )->justReturn( 'PXZZ111111' );
		$this->mock_wpdb_lock( true );
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_status' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_needs_shipping' )->andReturn( '' );
		// The hold: three keys set, two deleted, then the save that throws.
		$order->shouldReceive( 'update_meta_data' )->times( 3 );
		$order->shouldReceive( 'delete_meta_data' )->times( 2 );
		$order->shouldReceive( 'save' )->andThrow( new \Exception( 'DB error' ) );

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );

		$result = $this->fulfillment->prepare_for_retry( 100 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'save_failed', $result->get_error_code() );
	}

	// --- Shipping chosen at Retry ---

	public function test_stored_shipping_choice_is_used_when_the_order_has_no_kunaki_shipping_line() {
		$this->saves_land();
		// An admin clicked Retry earlier and accepted this option. The submission
		// then failed for a temporary reason, and the retry cron is sending it now.
		$order = $this->create_submittable_order();
		Functions\expect( 'get_post_meta' )->with( 42, '_kunaki_product_id', true )->andReturn( 'PXZZ111111' );
		$this->setup_address_on_order( $order );
		$order->shouldReceive( 'get_shipping_methods' )->andReturn( array() );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_chosen_shipping' )->andReturn( 'USPS First Class Mail' );

		$sent = '';
		// Once: the order itself. Nothing automatic asks Kunaki for shipping options.
		Functions\expect( 'wp_remote_post' )->once()->andReturnUsing( function ( $url, $args ) use ( &$sent ) {
			$sent = $args['body'];
			return array( 'body' => '<Response><ErrorCode>0</ErrorCode><OrderId>KUN999</OrderId></Response>' );
		} );
		Functions\expect( 'wp_remote_retrieve_response_code' )->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->andReturn(
			'<Response><ErrorCode>0</ErrorCode><OrderId>KUN999</OrderId></Response>'
		);
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_submitted', 'yes' )->once();
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save' )->once();
		$order->shouldReceive( 'add_order_note' )->zeroOrMoreTimes();

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertStringStartsWith( '<Order>', $sent );
		$this->assertStringContainsString( '<ShippingDescription>USPS First Class Mail</ShippingDescription>', $sent );
	}

	// --- Orders paid while the plugin was inactive ---

	public function test_missed_order_that_is_recent_and_has_kunaki_shipping_is_handed_to_the_retry_cron() {
		$this->saves_land();
		$order = $this->create_missed_order( true );
		$order->shouldReceive( 'get_meta' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_ATTEMPTS )->andReturn( '' );
		$order->shouldReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_FAILED, Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_ERROR, Mockery::pattern( '/inactive.*sent to Kunaki automatically/' ) )->once();
		// The plugin being off isn't Kunaki's fault, so it must not use up a retry attempt.
		$order->shouldNotReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_ATTEMPTS, Mockery::any() );
		$order->shouldNotReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_EXHAUSTED, Mockery::any() );
		$order->shouldNotReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_NEEDS_SHIPPING, Mockery::any() );
		// A retryable failure clears any held state: the order is retrying.
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_exhausted' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_last_error' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();
		$order->shouldReceive( 'add_order_note' )->once();

		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();
		// Recording the order sends nothing; the retry cron does that.
		Functions\expect( 'wp_remote_post' )->never();

		$this->assertSame( 'sent', $this->fulfillment->record_missed_order( $order, false ) );
	}

	public function test_missed_order_that_waited_too_long_is_held_for_a_click() {
		$this->saves_land();
		$order = $this->create_missed_order( true );
		$order->shouldReceive( 'get_meta' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_ATTEMPTS )->andReturn( '' );
		$order->shouldReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_FAILED, Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_EXHAUSTED, 'yes' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_LAST_ERROR, Mockery::pattern( '/more than a day.*retry it to send it to Kunaki/' ) )->once();
		// Kept out of the retry cron's query, so it is never sent without a click.
		$order->shouldNotReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_ERROR, Mockery::any() );
		$order->shouldNotReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_ATTEMPTS, Mockery::any() );
		// It has shipping from checkout, so Retry has nothing to choose.
		$order->shouldNotReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_NEEDS_SHIPPING, Mockery::any() );
		$order->shouldReceive( 'delete_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_ERROR )->once();
		$order->shouldReceive( 'save_meta_data' )->once();
		$order->shouldReceive( 'add_order_note' )->once();

		// No alert of its own: the scan raises one for all the orders it holds.
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();
		Functions\expect( 'wp_remote_post' )->never();

		$this->assertSame( 'held', $this->fulfillment->record_missed_order( $order, true ) );
	}

	/**
	 * @dataProvider waited_too_long_or_not
	 */
	public function test_missed_order_without_kunaki_shipping_is_always_held( $waited_too_long ) {
		$this->saves_land();
		// Placed while the plugin was inactive: the customer picked another shipping method.
		$order = $this->create_missed_order( false );
		$order->shouldReceive( 'get_meta' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_ATTEMPTS )->andReturn( '' );
		// The message says what Retry will do, and the flag records that it has.
		$order->shouldReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_NEEDS_SHIPPING, 'yes' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_LAST_ERROR, Mockery::pattern( '/no Kunaki shipping option.*cheapest Kunaki shipping option/' ) )->once();
		$order->shouldReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_FAILED, Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_EXHAUSTED, 'yes' )->once();
		$order->shouldNotReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_ERROR, Mockery::any() );
		// Nothing is chosen here: that needs a click.
		$order->shouldNotReceive( 'update_meta_data' )->with( Kunaki_Order_Fulfillment::META_CHOSEN_SHIPPING, Mockery::any() );
		$order->shouldReceive( 'delete_meta_data' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_ERROR )->once();
		$order->shouldReceive( 'save_meta_data' )->once();
		$order->shouldReceive( 'add_order_note' )->once();

		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();
		Functions\expect( 'wp_remote_post' )->never();

		$this->assertSame( 'held', $this->fulfillment->record_missed_order( $order, $waited_too_long ) );
	}

	public function waited_too_long_or_not() {
		return array(
			'paid an hour ago' => array( false ),
			'paid days ago'    => array( true ),
		);
	}

	// --- A permanent failure stays permanent when its save fails ---

	public function test_marker_for_an_order_with_no_shipping_choice_also_carries_the_flag() {
		$order = $this->create_submittable_order();
		Functions\expect( 'get_post_meta' )->with( 42, '_kunaki_product_id', true )->andReturn( 'PXZZ111111' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );
		$order->shouldReceive( 'get_shipping_methods' )->andReturn( array() );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_chosen_shipping' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '' );
		// Set on the order in memory just before the save that fails.
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_needs_shipping', 'yes' )->once();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_needs_shipping' )->andReturn( 'yes' );
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save_meta_data' )->once()->andThrow( new \RuntimeException( 'DB down' ) );
		$order->shouldReceive( 'add_order_note' )->zeroOrMoreTimes();
		$rows = $this->mock_wpdb_with_rows();

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertArrayHasKey( '_kunaki_failed_100', $rows->rows );
		$this->assertStringStartsWith(
			Kunaki_Order_Fulfillment::PERMANENT_NEEDS_SHIPPING_MARKER_PREFIX . 'No matching Kunaki shipping',
			$rows->rows['_kunaki_failed_100']
		);
	}

	public function test_marker_for_a_permanent_failure_records_that_it_was_permanent() {
		// Held for its age. It has shipping from checkout, so Retry has nothing to choose.
		$order = $this->create_missed_order( true );
		$order->shouldReceive( 'get_meta' )->with( Kunaki_Order_Fulfillment::META_FULFILLMENT_ATTEMPTS )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( Kunaki_Order_Fulfillment::META_NEEDS_SHIPPING )->andReturn( '' );
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save_meta_data' )->once()->andThrow( new \RuntimeException( 'DB down' ) );
		$order->shouldReceive( 'add_order_note' )->zeroOrMoreTimes();
		$rows = $this->mock_wpdb_with_rows();

		$this->assertSame( 'held', $this->fulfillment->record_missed_order( $order, true ) );

		// Also that the scan has reported it, so restoring it raises no alert.
		$this->assertStringStartsWith(
			Kunaki_Order_Fulfillment::PERMANENT_MARKER_PREFIX . Kunaki_Order_Fulfillment::NO_ALERT_MARKER_PREFIX . 'This order was paid while the Kunaki plugin was inactive',
			$rows->rows['_kunaki_failed_100']
		);
	}

	/**
	 * @dataProvider markers_for_orders_the_scan_held
	 */
	public function test_recover_marker_for_an_order_the_scan_held_raises_no_alert( $prefix, $flagged ) {
		$this->saves_land();
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_exhausted', 'yes' )->once();
		// Neither prefix is part of the message the admin reads.
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_last_error', 'Held for review' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_failed_at', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_needs_shipping', 'yes' )->times( $flagged ? 1 : 0 );
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_error' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		$marker = (object) array(
			'option_name'  => '_kunaki_failed_100',
			'option_value' => $prefix . Kunaki_Order_Fulfillment::NO_ALERT_MARKER_PREFIX . 'Held for review',
		);

		$wpdb = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function () { return 'prepared_query'; } );
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( function ( $text ) { return $text; } );
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn( array( $marker ) );
		// Then the scan for sends that died while they waited for Kunaki, which finds none.
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn( array() );
		$wpdb->shouldReceive( 'delete' )
			->with( 'wp_options', array( 'option_name' => '_kunaki_failed_100' ) )->once();
		$GLOBALS['wpdb'] = $wpdb;

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );
		Functions\expect( 'wc_get_orders' )->once()->andReturn( array() );
		Functions\expect( 'get_option' )->with( 'kunaki_wc_max_retries', 3 )->andReturn( '3' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		// The scan's one alert already covers this order.
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->retry_failed_orders();
	}

	public function markers_for_orders_the_scan_held() {
		return array(
			'held for its age'           => array( Kunaki_Order_Fulfillment::PERMANENT_MARKER_PREFIX, false ),
			'held for a shipping choice' => array( Kunaki_Order_Fulfillment::PERMANENT_NEEDS_SHIPPING_MARKER_PREFIX, true ),
		);
	}

	public function test_retryable_failure_marker_holds_the_bare_message() {
		$order = $this->create_full_order_mock( 'PXZZ111111' );
		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( new \WP_Error( 'timeout', 'Connection timed out' ) );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '' );
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		// A retryable failure clears any held state: the order is retrying.
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_exhausted' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_last_error' )->once();
		$order->shouldReceive( 'save_meta_data' )->once()->andThrow( new \RuntimeException( 'DB down' ) );
		$order->shouldReceive( 'add_order_note' )->zeroOrMoreTimes();
		$rows = $this->mock_wpdb_with_rows();

		$this->fulfillment->handle_order_processing( 100, $order );

		// Unchanged from before, so markers written by older versions still mean the same.
		$this->assertSame( 'Connection timed out', $rows->rows['_kunaki_failed_100'] );
	}

	/**
	 * The failure that uses the last attempt holds the order, but if that
	 * isn't saved, the order isn't out of retries: its marker brings it back
	 * as retrying, and the retry cron sends it again. Marked permanent, it
	 * would come back held, with a permanent_failure alert and no
	 * retries-exhausted note.
	 */
	public function test_marker_for_a_failure_that_uses_the_last_attempt_holds_the_bare_message() {
		$order = $this->create_full_order_mock( 'PXZZ111111' );
		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( new \WP_Error( 'timeout', 'Connection timed out' ) );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_fulfillment_attempts' )->andReturn( '2' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_needs_shipping' )->andReturn( '' );
		// Held in memory, as the save that fails would have saved it.
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_exhausted', 'yes' )->once();
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save_meta_data' )->once()->andThrow( new \RuntimeException( 'DB down' ) );
		$order->shouldReceive( 'add_order_note' )->zeroOrMoreTimes();
		$rows = $this->mock_wpdb_with_rows();

		$this->fulfillment->handle_order_processing( 100, $order );

		$this->assertSame( 'Connection timed out', $rows->rows['_kunaki_failed_100'] );
	}

	public function test_recover_permanent_marker_restores_the_order_as_held() {
		$this->saves_land();
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_exhausted', 'yes' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_last_error', 'Held for review' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_failed_at', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_error' )->once();
		// Restored as retryable, the retry cron would send an order that is waiting for a click.
		$order->shouldNotReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_error', Mockery::any() );
		$order->shouldNotReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_attempts', Mockery::any() );
		// It had shipping from checkout: nothing for Retry to choose.
		$order->shouldNotReceive( 'update_meta_data' )->with( '_kunaki_needs_shipping', Mockery::any() );
		$order->shouldReceive( 'save_meta_data' )->once();

		$marker = (object) array(
			'option_name'  => '_kunaki_failed_100',
			'option_value' => Kunaki_Order_Fulfillment::PERMANENT_MARKER_PREFIX . 'Held for review',
		);

		$wpdb = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function () { return 'prepared_query'; } );
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( function ( $text ) { return $text; } );
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn( array( $marker ) );
		// Then the scan for sends that died while they waited for Kunaki, which finds none.
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn( array() );
		$wpdb->shouldReceive( 'delete' )
			->with( 'wp_options', array( 'option_name' => '_kunaki_failed_100' ) )->once();
		$GLOBALS['wpdb'] = $wpdb;

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );
		Functions\expect( 'wc_get_orders' )->once()->andReturn( array() );
		Functions\expect( 'get_option' )->with( 'kunaki_wc_max_retries', 3 )->andReturn( '3' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		// The alert was held back when the save failed, so it is due now.
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )
			->once()->with( 100, 'permanent_failure', 'Held for review' );

		$this->fulfillment->retry_failed_orders();
	}

	public function test_recover_marker_that_carries_the_shipping_flag_restores_the_flag() {
		$this->saves_land();
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_exhausted', 'yes' )->once();
		// The prefix is not part of the message the admin reads.
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_last_error', 'Retry it to send it with the cheapest option' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_failed_at', Mockery::type( 'string' ) )->once();
		// Without this the first Retry would only repeat the message's promise.
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_needs_shipping', 'yes' )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_fulfillment_error' )->once();
		$order->shouldNotReceive( 'update_meta_data' )->with( '_kunaki_fulfillment_error', Mockery::any() );
		$order->shouldReceive( 'save_meta_data' )->once();

		$marker = (object) array(
			'option_name'  => '_kunaki_failed_100',
			'option_value' => Kunaki_Order_Fulfillment::PERMANENT_NEEDS_SHIPPING_MARKER_PREFIX . 'Retry it to send it with the cheapest option',
		);

		$wpdb = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function () { return 'prepared_query'; } );
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( function ( $text ) { return $text; } );
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn( array( $marker ) );
		// Then the scan for sends that died while they waited for Kunaki, which finds none.
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn( array() );
		$wpdb->shouldReceive( 'delete' )
			->with( 'wp_options', array( 'option_name' => '_kunaki_failed_100' ) )->once();
		$GLOBALS['wpdb'] = $wpdb;

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );
		Functions\expect( 'wc_get_orders' )->once()->andReturn( array() );
		Functions\expect( 'get_option' )->with( 'kunaki_wc_max_retries', 3 )->andReturn( '3' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		Actions\expectDone( 'kunaki_wc_order_needs_attention' )
			->once()->with( 100, 'permanent_failure', 'Retry it to send it with the cheapest option' );

		$this->fulfillment->retry_failed_orders();
	}

	public function test_recover_permanent_marker_save_throws_leaves_marker_and_does_not_alert() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'delete_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save_meta_data' )->once()->andThrow( new \RuntimeException( 'DB down' ) );

		$marker = (object) array(
			'option_name'  => '_kunaki_failed_100',
			'option_value' => Kunaki_Order_Fulfillment::PERMANENT_MARKER_PREFIX . 'Held for review',
		);

		$wpdb = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function () { return 'prepared_query'; } );
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( function ( $text ) { return $text; } );
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn( array( $marker ) );
		// Then the scan for sends that died while they waited for Kunaki, which finds none.
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn( array() );
		// Left for the next run.
		$wpdb->shouldNotReceive( 'delete' );
		$GLOBALS['wpdb'] = $wpdb;

		Functions\expect( 'wc_get_order' )->with( 100 )->andReturn( $order );
		Functions\expect( 'wc_get_orders' )->once()->andReturn( array() );
		Functions\expect( 'get_option' )->with( 'kunaki_wc_max_retries', 3 )->andReturn( '3' );
		Functions\expect( 'get_option' )->zeroOrMoreTimes()->andReturn( 'no' );

		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->retry_failed_orders();
	}

	/**
	 * @dataProvider held_orders
	 */
	public function test_held_order_whose_save_fails_is_restored_as_it_was_recorded( $kunaki_line, $message_part, $flagged ) {
		// The order keeps its meta here, so the test follows it through a save
		// that fails, the durable marker, and the retry cron restoring it.
		$saved   = array();
		$pending = array();
		$save_ok = false;

		$order = $this->create_missed_order( $kunaki_line, false );
		// Like a real order: changes are visible on the object at once, and
		// reach the database only when a save works.
		$order->shouldReceive( 'get_meta' )->andReturnUsing( function ( $key ) use ( &$saved, &$pending ) {
			if ( array_key_exists( $key, $pending ) ) {
				return null === $pending[ $key ] ? '' : $pending[ $key ];
			}
			return isset( $saved[ $key ] ) ? $saved[ $key ] : '';
		} );
		$order->shouldReceive( 'update_meta_data' )->andReturnUsing( function ( $key, $value ) use ( &$pending ) {
			$pending[ $key ] = $value;
		} );
		$order->shouldReceive( 'delete_meta_data' )->andReturnUsing( function ( $key ) use ( &$pending ) {
			$pending[ $key ] = null;
		} );
		$order->shouldReceive( 'save_meta_data' )->andReturnUsing( function () use ( &$saved, &$pending, &$save_ok ) {
			if ( ! $save_ok ) {
				throw new \RuntimeException( 'DB down' );
			}
			foreach ( $pending as $key => $value ) {
				if ( null === $value ) {
					unset( $saved[ $key ] );
				} else {
					$saved[ $key ] = $value;
				}
			}
			$pending = array();
		} );
		$order->shouldReceive( 'add_order_note' )->zeroOrMoreTimes();

		$rows = $this->mock_wpdb_with_rows();
		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'get_option' )->alias( function ( $key, $default = '' ) {
			return 'kunaki_wc_max_retries' === $key ? 3 : $default;
		} );
		// The retry cron only loads orders that have a retryable error.
		Functions\when( 'wc_get_orders' )->alias( function () use ( &$saved, $order ) {
			return isset( $saved['_kunaki_fulfillment_error'] ) ? array( $order ) : array();
		} );
		Functions\expect( 'wp_remote_post' )->never();

		// The scan holds the order, but its record can't be saved.
		$this->assertSame( 'held', $this->fulfillment->record_missed_order( $order, true ) );
		$this->assertSame( array(), $saved );
		$this->assertArrayHasKey( '_kunaki_failed_100', $rows->rows );

		// The retry cron runs in a later request: nothing unsaved survives, and
		// the database is back.
		$pending = array();
		$save_ok = true;
		// The scan counted it among the orders it held, so it raises no alert of its own.
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->fulfillment->retry_failed_orders();

		// Restored as held, not as something the cron may send.
		$this->assertSame( 'yes', $saved['_kunaki_fulfillment_exhausted'] );
		$this->assertMatchesRegularExpression( $message_part, $saved['_kunaki_fulfillment_last_error'] );
		// The marker's prefixes are not part of the message the admin reads.
		$this->assertStringStartsWith( 'This order was paid', $saved['_kunaki_fulfillment_last_error'] );
		$this->assertArrayNotHasKey( '_kunaki_fulfillment_error', $saved );
		$this->assertArrayNotHasKey( '_kunaki_failed_100', $rows->rows );
		// And with the flag its message relies on, so the first Retry does what it says.
		$this->assertSame( $flagged, isset( $saved['_kunaki_needs_shipping'] ) );
	}

	public function held_orders() {
		return array(
			'held for its age'           => array( true, '/more than a day/', false ),
			'held for a shipping choice' => array( false, '/cheapest/', true ),
		);
	}

	/**
	 * An order with no Kunaki record, as the catch-up scan finds it.
	 *
	 * @param bool $kunaki_line Whether it has a Kunaki shipping line from checkout.
	 * @param bool $stub_meta   Whether to answer the meta reads here (false when the test keeps its own meta).
	 */
	private function create_missed_order( $kunaki_line, $stub_meta = true, $quantity = 1, $refunded = 0 ) {
		// One line of discs. WooCommerce gives a refunded quantity as a negative number.
		$item = Mockery::mock( 'WC_Order_Item_Product' );
		$item->shouldReceive( 'get_product_id' )->andReturn( 42 );
		$item->shouldReceive( 'get_variation_id' )->andReturn( 0 );
		$item->shouldReceive( 'get_quantity' )->andReturn( $quantity );
		$item->shouldReceive( 'get_id' )->andReturn( 7 );
		Functions\when( 'get_post_meta' )->justReturn( 'PXZZ111111' );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_items' )->andReturn( array( $item ) );
		$order->shouldReceive( 'get_qty_refunded_for_item' )->with( 7 )->andReturn( $refunded );
		if ( $kunaki_line ) {
			$this->setup_shipping_methods_on_order( $order );
		} else {
			$other = Mockery::mock( 'WC_Order_Item_Shipping' );
			$other->shouldReceive( 'get_method_id' )->andReturn( 'flat_rate' );
			$order->shouldReceive( 'get_shipping_methods' )->andReturn( array( $other ) );
			if ( $stub_meta ) {
				$order->shouldReceive( 'get_meta' )->with( Kunaki_Order_Fulfillment::META_CHOSEN_SHIPPING )->andReturn( '' );
			}
		}
		return $order;
	}

	/**
	 * A wpdb whose option rows are kept in memory, so a test can read the
	 * durable markers the code writes with raw SQL.
	 *
	 * @return \stdClass Its `rows` property maps option names to values.
	 */
	private function mock_wpdb_with_rows() {
		$state       = new \stdClass();
		$state->rows = array();

		$wpdb          = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function ( $query, ...$args ) {
			return array( 'query' => $query, 'args' => $args );
		} );
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( function ( $text ) { return $text; } );
		$wpdb->shouldReceive( 'get_var' )->andReturn( null );
		$wpdb->shouldReceive( 'query' )->andReturnUsing( function ( $prepared ) use ( $state ) {
			if ( 0 === strpos( $prepared['query'], 'INSERT IGNORE' ) ) {
				if ( isset( $state->rows[ $prepared['args'][0] ] ) ) {
					return 0;
				}
				$state->rows[ $prepared['args'][0] ] = $prepared['args'][1];
			}
			return 1;
		} );
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing( function ( $prepared ) use ( $state ) {
			$prefix = rtrim( $prepared['args'][0], '%' );
			$found  = array();
			foreach ( $state->rows as $name => $value ) {
				if ( 0 === strpos( $name, $prefix ) ) {
					$found[] = (object) array( 'option_name' => $name, 'option_value' => $value );
				}
			}
			return $found;
		} );
		$wpdb->shouldReceive( 'delete' )->andReturnUsing( function ( $table, $where ) use ( $state ) {
			unset( $state->rows[ $where['option_name'] ] );
			return 1;
		} );
		$GLOBALS['wpdb'] = $wpdb;

		return $state;
	}

	/**
	 * A wpdb that keeps wp_options rows and answers reads from them, like the
	 * real table: what one step writes, the next reads.
	 *
	 * @param array $rows Rows to start with: option name => value.
	 * @return object `rows`; `log` ('insert:name', 'delete:name', plus 'request'
	 *                from ready_to_send()); `refuse` (names whose insert fails);
	 *                `refuse_once` (names whose first insert fails);
	 *                `on_insert` (called with each name inserted); `sending_at_request`.
	 */
	private function mock_wpdb_send_rows( array $rows = array() ) {
		$db                     = new \stdClass();
		$db->rows               = $rows;
		$db->log                = array();
		$db->refuse             = array();
		$db->refuse_once        = array();
		$db->on_insert          = null;
		$db->sending_at_request = null;
		$db->marker_searches    = array();

		$wpdb          = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function ( $query, ...$args ) {
			return array( 'query' => $query, 'args' => $args );
		} );
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( function ( $text ) { return $text; } );
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing( function ( $prepared ) use ( $db ) {
			// The search for another order's durable marker that holds a Kunaki
			// order ID: rows named like the first argument, other than the one
			// named in the second, whose value is the third.
			if ( false !== strpos( $prepared['query'], ' LIKE ' ) ) {
				list( $like, $own, $value ) = $prepared['args'];
				$db->marker_searches[]      = $prepared['args'];
				foreach ( $db->rows as $name => $row ) {
					if ( 0 === strpos( $name, rtrim( $like, '%' ) ) && $name !== $own && (string) $row === (string) $value ) {
						return $name;
					}
				}
				return null;
			}
			$name = $prepared['args'][0];
			return isset( $db->rows[ $name ] ) ? $db->rows[ $name ] : null;
		} );
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing( function ( $prepared ) use ( $db ) {
			$prefix = rtrim( $prepared['args'][0], '%' );
			$found  = array();
			foreach ( $db->rows as $name => $value ) {
				if ( 0 === strpos( $name, $prefix ) ) {
					$found[] = (object) array( 'option_name' => $name, 'option_value' => $value );
				}
			}
			return $found;
		} );
		$wpdb->shouldReceive( 'query' )->andReturnUsing( function ( $prepared ) use ( $db ) {
			list( $name, $value ) = $prepared['args'];
			if ( 0 === strpos( $prepared['query'], 'INSERT IGNORE' ) ) {
				if ( isset( $db->rows[ $name ] ) || in_array( $name, $db->refuse, true ) ) {
					return 0;
				}
				$once = array_search( $name, $db->refuse_once, true );
				if ( false !== $once ) {
					unset( $db->refuse_once[ $once ] );
					return 0;
				}
				$db->rows[ $name ] = $value;
				$db->log[]         = 'insert:' . $name;
				if ( $db->on_insert ) {
					call_user_func( $db->on_insert, $name );
				}
				return 1;
			}
			// The expired-lock delete.
			if ( isset( $db->rows[ $name ] ) && (int) $db->rows[ $name ] < (int) $value ) {
				unset( $db->rows[ $name ] );
				$db->log[] = 'delete:' . $name;
				return 1;
			}
			return 0;
		} );
		$wpdb->shouldReceive( 'delete' )->andReturnUsing( function ( $table, $where ) use ( $db ) {
			$name = $where['option_name'];
			if ( ! isset( $db->rows[ $name ] ) ) {
				return 0;
			}
			// A delete that names the value too only deletes a row that has it.
			if ( isset( $where['option_value'] ) && (string) $where['option_value'] !== (string) $db->rows[ $name ] ) {
				return 0;
			}
			unset( $db->rows[ $name ] );
			$db->log[] = 'delete:' . $name;
			return 1;
		} );
		$GLOBALS['wpdb'] = $wpdb;

		return $db;
	}

	private function mock_wpdb_lock( $acquired = true ) {
		$wpdb = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function () { return 'prepared_query'; } );
		$wpdb->shouldReceive( 'query' )->andReturn( $acquired ? 1 : 0 );
		$wpdb->shouldReceive( 'get_var' )->andReturn( null );
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() );
		$wpdb->shouldReceive( 'delete' )->andReturn( true );
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( function ( $text ) { return $text; } );

		$GLOBALS['wpdb'] = $wpdb;
	}

	/**
	 * A wpdb that hands out the lock (or not) and holds a durable submitted
	 * marker for order 100.
	 *
	 * @param string $marker   The marker's value: the Kunaki order ID.
	 * @param bool   $acquired Whether the lock is free.
	 * @return object `log` (ArrayObject: 'lock', 'marker') and `deleted` (option names).
	 */
	private function mock_wpdb_marker( $marker, $acquired = true ) {
		$db          = new \stdClass();
		$db->log     = new \ArrayObject();
		$db->deleted = array();

		$wpdb          = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function ( $query ) { return $query; } );
		$wpdb->shouldReceive( 'query' )->andReturnUsing( function ( $query ) use ( $db, $acquired ) {
			if ( 0 === strpos( $query, 'INSERT IGNORE' ) ) {
				$db->log[] = 'lock';
				return $acquired ? 1 : 0;
			}
			return 0;
		} );
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing( function () use ( $db, $marker ) {
			$db->log[] = 'marker';
			return $marker;
		} );
		$wpdb->shouldReceive( 'delete' )->andReturnUsing( function ( $table, $where ) use ( $db ) {
			$db->deleted[] = $where['option_name'];
			return 1;
		} );
		$GLOBALS['wpdb'] = $wpdb;

		return $db;
	}

	/**
	 * A wpdb with no durable failure markers to recover.
	 *
	 * @param string|null $lock_expiry The value of order 100's submission lock, or null when nobody holds it.
	 */
	private function mock_wpdb_recovery( $lock_expiry = null ) {
		$wpdb = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function ( $query, ...$args ) {
			return array( 'query' => $query, 'args' => $args );
		} );
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( function ( $text ) { return $text; } );
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() );
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing( function ( $prepared ) use ( $lock_expiry ) {
			return array( '_kunaki_lock_100' ) === $prepared['args'] ? $lock_expiry : null;
		} );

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

	/**
	 * The writes of these meta keys don't land, though nothing throws: what a
	 * database error does to WooCommerce's save() and save_meta_data(). A
	 * read-back that asks for any of them is answered no.
	 *
	 * @param string ...$keys Meta keys.
	 */
	private function writes_lost( ...$keys ) {
		FulfillmentWithReadBack::$read_back = function ( $order_id, array $expected ) use ( $keys ) {
			return ! array_intersect( $keys, array_keys( $expected ) );
		};
	}
}
