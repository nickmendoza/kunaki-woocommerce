<?php

namespace Kunaki\Tests\Unit;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mockery;
use Kunaki_Order_Status_Sync;
use Kunaki_Order_Fulfillment;
use WP_Error;

class OrderStatusSyncTest extends KunakiTestCase {

	/** @var Kunaki_Order_Status_Sync */
	private $sync;

	/** @var int[] IDs passed to wc_get_order(). */
	private $loaded_ids = array();

	protected function set_up() {
		parent::set_up();
		$this->sync = new Kunaki_Order_Status_Sync();

		Functions\when( 'wc_get_logger' )->justReturn(
			Mockery::mock( 'WC_Logger' )->shouldIgnoreMissing()
		);
		Functions\when( 'get_option' )->alias( function ( $key, $default = '' ) {
			return 'kunaki_wc_debug_log' === $key ? 'no' : $default;
		} );

		$this->mock_wpdb_lock();
	}

	protected function tear_down() {
		unset( $GLOBALS['wpdb'] );
		parent::tear_down();
	}

	public function test_no_pending_orders() {
		// Orders with notes pending, then orders in flight: neither has any.
		Functions\expect( 'wc_get_orders' )->twice()->andReturn( array() );
		Functions\expect( 'wc_get_order' )->never();
		Functions\expect( 'wp_remote_post' )->never();
		$this->sync->sync_all_pending_orders();
	}

	public function test_shipped_completes_all_kunaki_order() {
		$order = $this->create_order_mock( 'KUN123', 'PROCESSING' );

		$this->mock_api_status( 'KUN123', 'SHIPPED', 'USPS', '9400111' );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_order_status', 'SHIPPED' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_shipped_at', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_tracking_type', 'USPS' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_tracking_id', '9400111' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_sync_note_pending', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_all_items' )->andReturn( 'yes' );
		$order->shouldReceive( 'set_status' )->with( 'completed', Mockery::type( 'string' ) )->once();
		// save() must happen before the customer note with tracking is sent.
		$order->shouldReceive( 'save' )->once()->ordered();
		$order->shouldReceive( 'add_order_note' )->with( Mockery::pattern( '/USPS.*9400111/' ), true )->once()->ordered();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		$this->sync->sync_all_pending_orders();
	}

	public function test_shipped_no_tracking() {
		$order = $this->create_order_mock( 'KUN123', '' );

		$this->mock_api_status( 'KUN123', 'SHIPPED', 'NA', 'NA' );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_order_status', 'SHIPPED' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_shipped_at', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_sync_note_pending', Mockery::type( 'string' ) )->once();
		$order->shouldNotReceive( 'update_meta_data' )->with( '_kunaki_tracking_type', Mockery::any() );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_all_items' )->andReturn( 'yes' );
		$order->shouldReceive( 'set_status' )->with( 'completed', Mockery::type( 'string' ) )->once();
		// save() must happen before the customer note is sent.
		$order->shouldReceive( 'save' )->once()->ordered();
		$order->shouldReceive( 'add_order_note' )->with( Mockery::pattern( '/No tracking/' ), true )->once()->ordered();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		$this->sync->sync_all_pending_orders();
	}

	/**
	 * @dataProvider tracking_that_is_a_carrier_and_a_code
	 */
	public function test_shipped_with_a_carrier_and_a_code_emails_them( $type, $id ) {
		$order = $this->create_order_mock( 'KUN123', 'PROCESSING' );

		$this->mock_api_status( 'KUN123', 'SHIPPED', $type, $id );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_tracking_type', $type )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_tracking_id', $id )->once();
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_all_items' )->andReturn( 'yes' );
		$order->shouldReceive( 'set_status' )->with( 'completed', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'save' )->once();
		// The one note: nothing is said to the admin about leaving anything out.
		$order->shouldReceive( 'add_order_note' )->with( "Kunaki order shipped! Carrier: {$type}, Tracking: {$id}", true )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		$this->sync->sync_all_pending_orders();
	}

	public static function tracking_that_is_a_carrier_and_a_code() {
		return array(
			'UPS'                     => array( 'UPS', '1Z999AA10123456784' ),
			"Kunaki's documented one" => array( 'Fedex', 'XIU897Z9876' ),
			'spaces in the code'      => array( 'USPS', '9400 1118 9922 3100 0012 34' ),
			'hyphens'                 => array( 'USPS First-Class Mail', 'AB-123-456' ),
			'longest code allowed'    => array( 'UPS', str_repeat( '9', 64 ) ),
			'longest carrier allowed' => array( str_repeat( 'U', 64 ), '1Z999AA10123456784' ),
		);
	}

	/**
	 * @dataProvider no_carrier_named
	 */
	public function test_shipped_with_no_carrier_named_emails_the_code_alone( $type ) {
		$id    = '9400111899223100001234';
		$order = $this->create_order_mock( 'KUN123', 'PROCESSING' );

		$this->mock_api_status( 'KUN123', 'SHIPPED', $type, $id );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_tracking_type', $type )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_tracking_id', $id )->once();
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_all_items' )->andReturn( 'yes' );
		$order->shouldReceive( 'set_status' )->with( 'completed', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'save' )->once();
		// The one note: nothing was left out, so the admin is told nothing.
		$order->shouldReceive( 'add_order_note' )->with( "Kunaki order shipped! Tracking: {$id}", true )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		$this->sync->sync_all_pending_orders();
	}

	public static function no_carrier_named() {
		return array(
			'nothing sent'           => array( '' ),
			"Kunaki's word for none" => array( 'NA' ),
		);
	}

	/**
	 * WooCommerce prints a customer note into the email as it is, and makes a
	 * link of any web or email address in it.
	 *
	 * @dataProvider tracking_that_is_not_a_carrier_and_a_code
	 */
	public function test_shipped_with_unexpected_tracking_keeps_it_out_of_the_customer_email( $type, $id, $stored_id = null ) {
		$order = $this->create_order_mock( 'KUN123', 'PROCESSING' );

		$this->mock_api_status( 'KUN123', 'SHIPPED', $type, $id );
		$this->mock_wc_get_orders( array( $order ) );

		// Kept on the order, where it is shown as text, for the admin to pass on.
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_tracking_type', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_tracking_id', null === $stored_id ? $id : $stored_id )->once();
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_all_items' )->andReturn( 'yes' );
		$order->shouldReceive( 'set_status' )->with( 'completed', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'save' )->once();
		// Only these two notes. Any other, such as one carrying the tracking, fails the test.
		$order->shouldReceive( 'add_order_note' )->with( 'Kunaki order shipped! (No tracking number available)', true )->once();
		$order->shouldReceive( 'add_order_note' )->with( Mockery::pattern( '/were not a carrier name and a tracking code.*left out of the customer\'s email.*shown under Kunaki Fulfillment/' ), false )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		$this->sync->sync_all_pending_orders();
	}

	public static function tracking_that_is_not_a_carrier_and_a_code() {
		return array(
			'a web address'            => array( 'UPS', 'https://evil.example/track' ),
			'a www address'            => array( 'UPS', 'www.evil.example' ),
			'an email address'         => array( 'UPS', 'track@evil.example' ),
			'an address in both'       => array( 'see evil.example', 'https://evil.example/track' ),
			'one character too long'   => array( 'UPS', str_repeat( '9', 65 ) ),
			'a line break in the code' => array( 'UPS', "1Z999\n1Z888" ),
			// What is left of markup once the API client has made it plain text.
			'markup around an address' => array( 'UPS', '9400&lt;b&gt;&lt;/b&gt; https://evil.example/track', '9400 https://evil.example/track' ),
		);
	}

	/**
	 * A carrier's name can hold punctuation and still be a carrier's name. The
	 * customer needs the code more than the name, so the name alone is left out.
	 *
	 * @dataProvider carriers_that_are_not_emailed
	 */
	public function test_shipped_with_an_unexpected_carrier_still_emails_the_code( $type, $stored_type = null ) {
		$id    = '1Z999AA10123456784';
		$order = $this->create_order_mock( 'KUN123', 'PROCESSING' );

		$this->mock_api_status( 'KUN123', 'SHIPPED', $type, $id );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_tracking_type', null === $stored_type ? $type : $stored_type )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_tracking_id', $id )->once();
		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_all_items' )->andReturn( 'yes' );
		$order->shouldReceive( 'set_status' )->with( 'completed', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'save' )->once();
		// Only these two notes. Any other, such as one carrying the carrier, fails the test.
		$order->shouldReceive( 'add_order_note' )->with( "Kunaki order shipped! Tracking: {$id}", true )->once();
		$order->shouldReceive( 'add_order_note' )->with( Mockery::pattern( '/carrier.*left out of the note to the customer.*tracking code is in that note.*shown under Kunaki Fulfillment/' ), false )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		$this->sync->sync_all_pending_orders();
	}

	public static function carriers_that_are_not_emailed() {
		return array(
			'dots'                     => array( 'U.S. Postal Service' ),
			'brackets'                 => array( 'FedEx (SmartPost)' ),
			'a web address'            => array( 'see evil.example' ),
			'an email address'         => array( 'track@evil.example' ),
			'an @ and no dot'          => array( 'UPS@Home' ),
			'one character too long'   => array( str_repeat( 'U', 65 ) ),
			// What is left of markup once the API client has made it plain text.
			'markup around an address' => array( 'USPS&lt;b&gt;&lt;/b&gt; https://evil.example/track', 'USPS https://evil.example/track' ),
		);
	}

	public function test_shipped_mixed_cart_stays_processing() {
		$order = $this->create_order_mock( 'KUN123', '' );

		$this->mock_api_status( 'KUN123', 'SHIPPED', 'USPS', '9400111' );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_all_items' )->andReturn( 'no' );
		$order->shouldNotReceive( 'set_status' );
		// save() must happen before the customer email is sent.
		$order->shouldReceive( 'save' )->once()->ordered();
		$order->shouldReceive( 'add_order_note' )->with( Mockery::any(), true )->once()->ordered();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		$this->sync->sync_all_pending_orders();
	}

	public function test_declined_goes_on_hold() {
		$order = $this->create_order_mock( 'KUN123', '' );

		$this->mock_api_status( 'KUN123', 'DECLINED', '', '' );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_order_status', 'DECLINED' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_sync_note_pending', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'set_status' )->with( 'on-hold', Mockery::any() )->once();
		// save() must happen before notes are added.
		$order->shouldReceive( 'save' )->once()->ordered();
		$order->shouldReceive( 'add_order_note' )->with( Mockery::pattern( '/DECLINED/' ), false )->once()->ordered();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->once()->with( 100, 'declined', 'KUN123' );

		$this->sync->sync_all_pending_orders();
	}

	public function test_declined_listener_that_throws_does_not_stop_the_notes() {
		$order = $this->create_order_mock( 'KUN123', '' );

		$this->mock_api_status( 'KUN123', 'DECLINED', '', '' );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'set_status' )->with( 'on-hold', Mockery::any() )->once();
		$order->shouldReceive( 'save' )->once();
		// The note is still added and the pending flag cleared in this run.
		$order->shouldReceive( 'add_order_note' )->with( Mockery::pattern( '/DECLINED/' ), false )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->once()->whenHappen( function () {
			throw new \RuntimeException( 'listener blew up' );
		} );

		$this->sync->sync_all_pending_orders();
	}

	public function test_declined_that_was_not_saved_does_not_alert() {
		$order = $this->create_order_mock( 'KUN123', '' );

		$this->mock_api_status( 'KUN123', 'DECLINED', '', '' );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'set_status' )->zeroOrMoreTimes();
		$order->shouldReceive( 'save' )->once()->andThrow( new \RuntimeException( 'DB down' ) );
		$order->shouldNotReceive( 'add_order_note' );

		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->sync->sync_all_pending_orders();
	}

	/**
	 * @dataProvider intermediate_statuses
	 */
	public function test_intermediate_status_adds_note( $status ) {
		$order = $this->create_order_mock( 'KUN123', '' );

		$this->mock_api_status( 'KUN123', $status, '', '' );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_order_status', $status )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_sync_note_pending', Mockery::type( 'string' ) )->once();
		$order->shouldNotReceive( 'set_status' );
		// save() must happen before notes are added.
		$order->shouldReceive( 'save' )->once()->ordered();
		$order->shouldReceive( 'add_order_note' )->with( Mockery::pattern( "/{$status}/" ), false )->once()->ordered();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		// Only a decline needs a person.
		Actions\expectDone( 'kunaki_wc_order_needs_attention' )->never();

		$this->sync->sync_all_pending_orders();
	}

	public function intermediate_statuses() {
		return array(
			'processing' => array( 'PROCESSING' ),
			'approved'   => array( 'APPROVED' ),
		);
	}

	public function test_pending_status_adds_note_with_billing_url() {
		$order = $this->create_order_mock( 'KUN123', '' );

		$this->mock_api_status( 'KUN123', 'PENDING', '', '' );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_order_status', 'PENDING' )->once();
		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_sync_note_pending', Mockery::type( 'string' ) )->once();
		$order->shouldNotReceive( 'set_status' );
		$order->shouldReceive( 'save' )->once()->ordered();
		$order->shouldReceive( 'add_order_note' )
			->with( Mockery::on( function ( $note ) {
				return false !== strpos( $note, 'PENDING' )
					&& false !== strpos( $note, 'https://kunaki.com/accounting/XMLBilling.ASP' );
			} ), false )
			->once()->ordered();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		$this->sync->sync_all_pending_orders();
	}

	/**
	 * @dataProvider unknown_statuses
	 */
	public function test_unknown_status_updates_meta_without_notes( $status ) {
		$order = $this->create_order_mock( 'KUN123', '' );

		$this->mock_api_status( 'KUN123', $status, '', '' );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldReceive( 'update_meta_data' )->with( '_kunaki_order_status', $status )->once();
		$order->shouldNotReceive( 'update_meta_data' )->with( '_kunaki_sync_note_pending', Mockery::any() );
		$order->shouldNotReceive( 'set_status' );
		$order->shouldReceive( 'save' )->once();
		$order->shouldNotReceive( 'add_order_note' );

		$this->sync->sync_all_pending_orders();
	}

	public function unknown_statuses() {
		return array(
			'backordered' => array( 'BACKORDERED' ),
			'cancelled'   => array( 'CANCELLED' ),
			'unknown'     => array( 'UNKNOWN_FUTURE_STATUS' ),
		);
	}

	public function test_unchanged_status_is_skipped() {
		$order = $this->create_order_mock( 'KUN123', 'PROCESSING' );

		$this->mock_api_status( 'KUN123', 'PROCESSING', '', '' );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldNotReceive( 'update_meta_data' );
		$order->shouldNotReceive( 'add_order_note' );
		$order->shouldNotReceive( 'save' );

		$this->sync->sync_all_pending_orders();
	}

	public function test_api_error_is_handled() {
		$order = $this->create_order_mock( 'KUN123', '' );

		Functions\expect( 'wp_remote_post' )->once()
			->andReturn( new WP_Error( 'timeout', 'Timeout' ) );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldNotReceive( 'update_meta_data' );
		$order->shouldNotReceive( 'save' );

		$this->sync->sync_all_pending_orders();
	}

	public function test_sync_lock_not_acquired_skips_order() {
		// Override the default mock — lock acquisition fails.
		$this->mock_wpdb_lock( false );

		$order = $this->create_order_mock( 'KUN123', '' );
		$this->mock_wc_get_orders( array( $order ) );

		// API should never be called.
		Functions\expect( 'wp_remote_post' )->never();
		$order->shouldNotReceive( 'update_meta_data' );
		$order->shouldNotReceive( 'save' );

		$this->sync->sync_all_pending_orders();
	}

	public function test_all_items_fallback_iterates_products() {
		$order = $this->create_order_mock( 'KUN123', '' );

		$this->mock_api_status( 'KUN123', 'SHIPPED', 'USPS', '9400111' );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		// No snapshot stored — triggers the fallback iteration.
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_all_items' )->andReturn( '' );

		$item1 = Mockery::mock( 'WC_Order_Item_Product' );
		$item1->shouldReceive( 'get_product_id' )->andReturn( 42 );
		$item1->shouldReceive( 'get_variation_id' )->andReturn( 0 );
		$item2 = Mockery::mock( 'WC_Order_Item_Product' );
		$item2->shouldReceive( 'get_product_id' )->andReturn( 43 );
		$item2->shouldReceive( 'get_variation_id' )->andReturn( 0 );
		$order->shouldReceive( 'get_items' )->andReturn( array( $item1, $item2 ) );

		// Both are Kunaki products — should auto-complete.
		Functions\when( 'get_post_meta' )->alias( function ( $id, $key, $single ) {
			return '_kunaki_product_id' === $key ? 'PXZZ111111' : '';
		} );

		$order->shouldReceive( 'set_status' )->with( 'completed', Mockery::any() )->once();
		$order->shouldReceive( 'save' )->once()->ordered();
		$order->shouldReceive( 'add_order_note' )->with( Mockery::pattern( '/USPS.*9400111/' ), true )->once()->ordered();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		$this->sync->sync_all_pending_orders();
	}

	public function test_all_items_fallback_non_kunaki_stays_processing() {
		$order = $this->create_order_mock( 'KUN123', '' );

		$this->mock_api_status( 'KUN123', 'SHIPPED', 'USPS', '9400111' );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_all_items' )->andReturn( '' );

		$item1 = Mockery::mock( 'WC_Order_Item_Product' );
		$item1->shouldReceive( 'get_product_id' )->andReturn( 42 );
		$item1->shouldReceive( 'get_variation_id' )->andReturn( 0 );
		$item2 = Mockery::mock( 'WC_Order_Item_Product' );
		$item2->shouldReceive( 'get_product_id' )->andReturn( 43 );
		$item2->shouldReceive( 'get_variation_id' )->andReturn( 0 );
		$order->shouldReceive( 'get_items' )->andReturn( array( $item1, $item2 ) );

		// Product 43 is NOT a Kunaki product — mixed cart.
		Functions\when( 'get_post_meta' )->alias( function ( $id, $key, $single ) {
			return ( '_kunaki_product_id' === $key && 42 === $id ) ? 'PXZZ111111' : '';
		} );

		$order->shouldNotReceive( 'set_status' );
		$order->shouldReceive( 'save' )->once()->ordered();
		$order->shouldReceive( 'add_order_note' )->with( Mockery::any(), true )->once()->ordered();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		$this->sync->sync_all_pending_orders();
	}

	public function test_save_throw_does_not_send_notes() {
		$order = $this->create_order_mock( 'KUN123', 'PROCESSING' );

		$this->mock_api_status( 'KUN123', 'SHIPPED', 'USPS', '9400111' );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_all_items' )->andReturn( 'yes' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_sync_note_pending' )->andReturn( '' );
		$order->shouldReceive( 'set_status' )->withAnyArgs()->zeroOrMoreTimes();
		$order->shouldReceive( 'save' )->once()->andThrow( new \RuntimeException( 'DB down' ) );

		// Notes must NOT be sent when save() fails.
		$order->shouldNotReceive( 'add_order_note' );

		$this->sync->sync_all_pending_orders();
	}

	public function test_pending_note_recovered_on_next_sync() {
		$pending = wp_json_encode( array(
			array( 'text' => 'Kunaki order shipped! Carrier: USPS, Tracking: 9400111', 'is_customer' => true ),
		) );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )
			->with( Kunaki_Order_Fulfillment::META_KUNAKI_ORDER_ID )
			->andReturn( 'KUN123' );
		$order->shouldReceive( 'get_meta' )
			->with( '_kunaki_sync_note_pending' )
			->andReturn( $pending );

		$this->mock_wc_get_orders( array( $order ) );

		// Should send the pending note and clear the flag.
		$order->shouldReceive( 'add_order_note' )
			->with( Mockery::pattern( '/USPS.*9400111/' ), true )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		// API should NOT be called — recovery returns early.
		Functions\expect( 'wp_remote_post' )->never();

		$this->sync->sync_all_pending_orders();
	}

	public function test_sync_exception_does_not_halt_batch() {
		// First order — will throw during API call.
		$order1 = Mockery::mock( 'WC_Order' );
		$order1->shouldReceive( 'get_id' )->andReturn( 100 );
		$order1->shouldReceive( 'get_meta' )
			->with( Kunaki_Order_Fulfillment::META_KUNAKI_ORDER_ID )
			->andReturn( 'KUN100' );
		$order1->shouldReceive( 'get_meta' )
			->with( '_kunaki_order_status' )->andReturn( '' );
		$order1->shouldReceive( 'get_meta' )
			->with( '_kunaki_sync_note_pending' )->andReturn( '' );

		// Second order — should still be processed.
		$order2 = Mockery::mock( 'WC_Order' );
		$order2->shouldReceive( 'get_id' )->andReturn( 200 );
		$order2->shouldReceive( 'get_meta' )
			->with( Kunaki_Order_Fulfillment::META_KUNAKI_ORDER_ID )
			->andReturn( 'KUN200' );
		$order2->shouldReceive( 'get_meta' )
			->with( '_kunaki_order_status' )->andReturn( 'PROCESSING' );
		$order2->shouldReceive( 'get_meta' )
			->with( '_kunaki_sync_note_pending' )->andReturn( '' );

		$this->mock_wc_get_orders( array( $order1, $order2 ) );

		// First API call throws, second returns unchanged status (PROCESSING).
		$call_count = 0;
		Functions\expect( 'wp_remote_post' )->twice()
			->andReturnUsing( function () use ( &$call_count ) {
				$call_count++;
				if ( 1 === $call_count ) {
					throw new \RuntimeException( 'Network failure' );
				}
				$xml = '<Response><ErrorCode>0</ErrorCode><OrderId>KUN200</OrderId>'
					. '<OrderStatus>PROCESSING</OrderStatus><TrackingType>NA</TrackingType>'
					. '<TrackingId>NA</TrackingId></Response>';
				return array( 'body' => $xml );
			} );
		Functions\expect( 'wp_remote_retrieve_response_code' )->zeroOrMoreTimes()->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->zeroOrMoreTimes()
			->andReturn( '<Response><ErrorCode>0</ErrorCode><OrderId>KUN200</OrderId>'
				. '<OrderStatus>PROCESSING</OrderStatus><TrackingType>NA</TrackingType>'
				. '<TrackingId>NA</TrackingId></Response>' );

		// Second order skips (unchanged status), but the point is it was reached.
		$order2->shouldNotReceive( 'save' );

		$this->sync->sync_all_pending_orders();
	}

	public function test_send_pending_notes_save_meta_throws_is_swallowed() {
		$pending = wp_json_encode( array(
			array( 'text' => 'Kunaki order shipped! Carrier: USPS, Tracking: 9400111', 'is_customer' => true ),
		) );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )
			->with( Kunaki_Order_Fulfillment::META_KUNAKI_ORDER_ID )
			->andReturn( 'KUN123' );
		$order->shouldReceive( 'get_meta' )
			->with( '_kunaki_sync_note_pending' )
			->andReturn( $pending );

		$this->mock_wc_get_orders( array( $order ) );

		// Notes should be sent even though save_meta_data will fail.
		$order->shouldReceive( 'add_order_note' )
			->with( Mockery::pattern( '/USPS.*9400111/' ), true )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once()
			->andThrow( new \RuntimeException( 'DB down' ) );

		// API should NOT be called — recovery returns early.
		Functions\expect( 'wp_remote_post' )->never();

		// Should complete without exception (documented tradeoff: possible duplicate on next run).
		$this->sync->sync_all_pending_orders();
		$this->addToAssertionCount( 1 );
	}

	public function test_all_items_are_kunaki_empty_items_returns_true() {
		$order = $this->create_order_mock( 'KUN123', '' );

		$this->mock_api_status( 'KUN123', 'SHIPPED', 'USPS', '9400111' );
		$this->mock_wc_get_orders( array( $order ) );

		$order->shouldReceive( 'update_meta_data' )->withAnyArgs()->zeroOrMoreTimes();
		// No snapshot stored — triggers the fallback iteration.
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_all_items' )->andReturn( '' );
		// Empty items list — loop never executes, returns true.
		$order->shouldReceive( 'get_items' )->andReturn( array() );

		// Should auto-complete (all_items_are_kunaki returns true for empty items).
		$order->shouldReceive( 'set_status' )->with( 'completed', Mockery::type( 'string' ) )->once();
		$order->shouldReceive( 'save' )->once()->ordered();
		$order->shouldReceive( 'add_order_note' )->with( Mockery::any(), true )->once()->ordered();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		$this->sync->sync_all_pending_orders();
	}

	public function test_sync_queries_all_order_ids() {
		$captured = $this->capture_order_queries( array() );

		$this->sync->sync_all_pending_orders();

		$in_flight = $this->query_for( $captured, Kunaki_Order_Fulfillment::META_KUNAKI_ORDER_ID );
		$this->assertSame( -1, $in_flight['limit'] );
		$this->assertSame( 'ids', $in_flight['return'] );
		$this->assertSame( 'ASC', $in_flight['order'] );
		$this->assertSame( array( 'processing' ), $in_flight['status'] );
	}

	/**
	 * The save that writes the pending notes also moves a shipped all-disc
	 * order to completed, and a declined one to on-hold: the query that finds
	 * them must not be limited to processing.
	 */
	public function test_pending_notes_are_looked_for_whatever_the_order_status() {
		$captured = $this->capture_order_queries( array() );

		$this->sync->get_pending_order_ids();

		$pending = $this->query_for( $captured, '_kunaki_sync_note_pending' );
		$this->assertArrayNotHasKey( 'status', $pending, 'No status: WooCommerce then queries every order status but trash.' );
		$this->assertSame( 'EXISTS', $pending['meta_compare'] );
		$this->assertSame( -1, $pending['limit'] );
		$this->assertSame( 'ids', $pending['return'] );
	}

	/**
	 * A shipped all-disc order completed by a sync that died before its notes:
	 * no order is in flight, and the next sync still sends the tracking note,
	 * without asking Kunaki.
	 */
	public function test_a_completed_order_with_notes_pending_gets_them_with_no_order_in_flight() {
		$pending = wp_json_encode( array(
			array( 'text' => 'Kunaki order shipped! Carrier: USPS, Tracking: 9400111', 'is_customer' => true ),
		) );
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 7 );
		$order->shouldReceive( 'get_meta' )->with( Kunaki_Order_Fulfillment::META_KUNAKI_ORDER_ID )->andReturn( 'KUN123' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_sync_note_pending' )->andReturn( $pending );

		Functions\expect( 'wc_get_orders' )->andReturnUsing( function ( $args ) {
			return '_kunaki_sync_note_pending' === ( $args['meta_key'] ?? '' ) ? array( 7 ) : array();
		} );
		Functions\when( 'wc_get_order' )->alias( function ( $id ) use ( $order ) {
			return 7 === $id ? $order : false;
		} );

		$order->shouldReceive( 'add_order_note' )->with( Mockery::pattern( '/USPS.*9400111/' ), true )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();
		Functions\expect( 'wp_remote_post' )->never();

		$this->assertSame( array( 'checked' => 1, 'updated' => 0 ), $this->sync->sync_all_pending_orders() );
	}

	/**
	 * Notes pending go before the orders that ask Kunaki for their status, so
	 * the batch limit can't hold them back.
	 */
	public function test_orders_with_notes_pending_come_first() {
		$this->mock_wc_get_orders(
			array( $this->create_order_mock( 'KUN1', 'PROCESSING' ), $this->create_order_mock( 'KUN2', 'PROCESSING' ), null ),
			array(),
			array( 3 )
		);

		$this->assertSame( array( 3, 1, 2 ), $this->sync->get_pending_order_ids() );
	}

	public function test_sync_respects_custom_limit() {
		$orders = array(
			$this->create_order_mock( 'KUN1', 'PROCESSING' ),
			$this->create_order_mock( 'KUN2', 'PROCESSING' ),
			$this->create_order_mock( 'KUN3', 'PROCESSING' ),
		);
		$this->mock_wc_get_orders( $orders );
		$this->mock_api_unchanged( 'PROCESSING', 2 );

		$this->sync->sync_all_pending_orders( 2 );
	}

	public function test_sync_default_limit_is_50() {
		$orders = array();
		for ( $i = 0; $i < 51; $i++ ) {
			$orders[] = $this->create_order_mock( 'KUN' . $i, 'PROCESSING' );
		}
		$this->mock_wc_get_orders( $orders );
		$this->mock_api_unchanged( 'PROCESSING', 50 );

		$this->sync->sync_all_pending_orders();
	}

	/**
	 * Orders at a final Kunaki status (e.g. shipped mixed carts still in
	 * processing) must be skipped without an API call and must not use up
	 * batch slots, or they would starve newer orders.
	 */
	public function test_sync_excludes_final_status_orders_without_loading_them() {
		$fresh = $this->create_order_mock( 'KUN3', 'PROCESSING' );

		$this->mock_wc_get_orders( array( null, null, $fresh ), array( 1, 2 ) );
		// Limit of 1: the slot must go to the non-final order.
		$this->mock_api_unchanged( 'PROCESSING', 1 );

		$this->sync->sync_all_pending_orders( 1 );

		$this->assertSame( array( 3 ), $this->loaded_ids );
	}

	public function test_final_status_query_covers_shipped_and_declined() {
		$captured = $this->capture_order_queries( array( 1 ) );

		$this->sync->get_pending_order_ids();

		$finished = $this->query_for( $captured, '_kunaki_order_status' );
		$this->assertSame( array( 'SHIPPED', 'DECLINED' ), $finished['meta_value'] );
		$this->assertSame( 'IN', $finished['meta_compare'] );
		$this->assertSame( 'ids', $finished['return'] );
		$this->assertSame( array( 'processing' ), $finished['status'] );
	}

	public function test_sync_does_not_skip_final_status_with_pending_notes() {
		$pending = wp_json_encode( array(
			array( 'text' => 'Kunaki order shipped! Carrier: USPS, Tracking: 9400111', 'is_customer' => true ),
		) );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )->with( Kunaki_Order_Fulfillment::META_KUNAKI_ORDER_ID )->andReturn( 'KUN123' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_order_status' )->andReturn( 'SHIPPED' );
		$order->shouldReceive( 'get_meta' )->with( '_kunaki_sync_note_pending' )->andReturn( $pending );

		$this->mock_wc_get_orders( array( $order ), array( 1 ), array( 1 ) );

		$order->shouldReceive( 'add_order_note' )->with( Mockery::pattern( '/USPS.*9400111/' ), true )->once();
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();
		Functions\expect( 'wp_remote_post' )->never();

		$this->sync->sync_all_pending_orders();
	}

	public function test_sync_reports_checked_and_updated_counts() {
		$changed   = $this->create_order_mock( 'KUN1', 'PENDING' );
		$unchanged = $this->create_order_mock( 'KUN2', 'PROCESSING' );
		$changed->shouldReceive( 'update_meta_data' );
		$changed->shouldReceive( 'save' )->once();
		$changed->shouldReceive( 'add_order_note' )->once();
		$changed->shouldReceive( 'delete_meta_data' );
		$changed->shouldReceive( 'save_meta_data' );

		$this->mock_wc_get_orders( array( $changed, $unchanged ) );
		$this->mock_api_unchanged( 'PROCESSING', 2 );

		$this->assertSame( array( 'checked' => 2, 'updated' => 1 ), $this->sync->sync_all_pending_orders() );
	}

	public function test_sync_sends_probe_once_cooldown_has_passed() {
		$order = $this->create_order_mock( 'KUN111', 'PROCESSING' );
		$this->mock_wc_get_orders( array( $order ) );

		$open_state = wp_json_encode( array(
			'state'           => 'open',
			'failure_count'   => 5,
			'last_failure_at' => time() - 600,
			'opened_at'       => time() - 600,
		) );
		Functions\when( 'get_option' )->alias( function ( $key, $default = '' ) use ( $open_state ) {
			if ( 'kunaki_wc_circuit_breaker' === $key ) {
				return $open_state;
			}
			return 'kunaki_wc_debug_log' === $key ? 'no' : $default;
		} );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'update_option' )->justReturn( true );
		$GLOBALS['wpdb']->shouldReceive( 'update' )->once()->andReturn( 1 );

		// Without this probe, a store with no checkout traffic never recovers.
		$this->mock_api_unchanged( 'PROCESSING', 1 );

		$this->sync->sync_all_pending_orders();
	}

	public function test_credentials_invalid_sync_bails_early() {
		// Override get_option to return 'yes' for the decrypt_failed flag.
		Functions\when( 'get_option' )->alias( function ( $key, $default = '' ) {
			if ( 'kunaki_wc_decrypt_failed' === $key ) {
				return 'yes';
			}
			return 'kunaki_wc_debug_log' === $key ? 'no' : $default;
		} );

		// wc_get_orders should never be called — bail before the query.
		Functions\expect( 'wc_get_orders' )->never();

		$this->sync->sync_all_pending_orders();
		$this->addToAssertionCount( 1 );
	}

	public function test_sync_loop_breaks_when_circuit_opens() {
		$order1 = $this->create_order_mock( 'KUN111', 'PENDING' );
		$order2 = $this->create_order_mock( 'KUN222', 'PENDING' );

		$this->mock_wc_get_orders( array( $order1, $order2 ) );

		$open_state = wp_json_encode( array(
			'state'           => 'open',
			'failure_count'   => 5,
			'last_failure_at' => time() - 60,
			'opened_at'       => time() - 60,
		) );

		// Override get_option to return circuit-open state.
		Functions\when( 'get_option' )->alias( function ( $key, $default = '' ) use ( $open_state ) {
			if ( 'kunaki_wc_circuit_breaker' === $key ) {
				return $open_state;
			}
			return 'kunaki_wc_debug_log' === $key ? 'no' : $default;
		} );

		// API should never be called — circuit is open, loop breaks immediately.
		Functions\expect( 'wp_remote_post' )->never();

		$this->sync->sync_all_pending_orders();
		$this->addToAssertionCount( 1 );
	}

	public function test_corrupt_pending_note_json_does_not_crash() {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )
			->with( Kunaki_Order_Fulfillment::META_KUNAKI_ORDER_ID )
			->andReturn( 'KUN123' );
		$order->shouldReceive( 'get_meta' )
			->with( '_kunaki_sync_note_pending' )
			->andReturn( '{corrupt json!!!' );

		$this->mock_wc_get_orders( array( $order ) );

		// Should not send any notes (JSON is unparseable).
		$order->shouldNotReceive( 'add_order_note' );

		// Should still clean up the pending flag.
		$order->shouldReceive( 'delete_meta_data' )->with( '_kunaki_sync_note_pending' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();

		// API should NOT be called — recovery path returns early.
		Functions\expect( 'wp_remote_post' )->never();

		$this->sync->sync_all_pending_orders();
		$this->addToAssertionCount( 1 );
	}

	public function test_cron_fires_with_zero_accepted_args() {
		Functions\expect( 'add_action' )->once()
			->with( 'kunaki_wc_sync_order_status', Mockery::any(), 10, 0 );

		$this->sync->init();
	}

	// --- Helpers ---

	private function create_order_mock( $kunaki_order_id, $previous_status = '' ) {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 100 );
		$order->shouldReceive( 'get_meta' )
			->with( Kunaki_Order_Fulfillment::META_KUNAKI_ORDER_ID )
			->andReturn( $kunaki_order_id );
		$order->shouldReceive( 'get_meta' )
			->with( '_kunaki_order_status' )
			->andReturn( $previous_status );
		$order->shouldReceive( 'get_meta' )
			->with( '_kunaki_sync_note_pending' )
			->andReturn( '' );

		return $order;
	}

	/**
	 * Sync queries order IDs, then loads each with wc_get_order().
	 * IDs are positional (1-based) so mocks can share a get_id() value.
	 */
	/**
	 * @param array $orders        Order mocks, keyed by position (order ID = position + 1).
	 * @param int[] $finished      IDs the SHIPPED/DECLINED query returns.
	 * @param int[] $pending_notes IDs the pending-notes query returns.
	 */
	/**
	 * Record each wc_get_orders() query, answering each with $ids.
	 *
	 * @param int[] $ids What every query returns.
	 * @return \ArrayObject The queries' arguments, in order.
	 */
	private function capture_order_queries( $ids ) {
		$captured = new \ArrayObject();
		Functions\expect( 'wc_get_orders' )->andReturnUsing( function ( $args ) use ( $captured, $ids ) {
			$captured[] = $args;
			return $ids;
		} );
		Functions\when( 'wc_get_order' )->justReturn( false );
		return $captured;
	}

	/**
	 * The one captured query on this meta key.
	 *
	 * @param \ArrayObject $captured From capture_order_queries().
	 * @param string       $meta_key Meta key.
	 * @return array
	 */
	private function query_for( $captured, $meta_key ) {
		$found = array_values( array_filter( $captured->getArrayCopy(), function ( $args ) use ( $meta_key ) {
			return $meta_key === ( $args['meta_key'] ?? '' );
		} ) );
		$this->assertCount( 1, $found, "One query on $meta_key." );
		return $found[0];
	}

	private function mock_wc_get_orders( $orders, $finished = array(), $pending_notes = array() ) {
		$ids = empty( $orders ) ? array() : range( 1, count( $orders ) );
		Functions\expect( 'wc_get_orders' )->atLeast()->once()->andReturnUsing( function ( $args ) use ( $ids, $finished, $pending_notes ) {
			if ( isset( $args['meta_value'] ) ) {
				return $finished;
			}
			return '_kunaki_sync_note_pending' === ( $args['meta_key'] ?? '' ) ? $pending_notes : $ids;
		} );
		Functions\when( 'wc_get_order' )->alias( function ( $id ) use ( $orders ) {
			$this->loaded_ids[] = $id;
			return $orders[ $id - 1 ] ?? false;
		} );
	}

	private function mock_api_status( $order_id, $status, $tracking_type, $tracking_id ) {
		$xml = "<Response>
			<ErrorCode>0</ErrorCode>
			<OrderId>{$order_id}</OrderId>
			<OrderStatus>{$status}</OrderStatus>
			<TrackingType>{$tracking_type}</TrackingType>
			<TrackingId>{$tracking_id}</TrackingId>
		</Response>";

		Functions\expect( 'wp_remote_post' )->once()->andReturn( array( 'body' => $xml ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->once()->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->once()->andReturn( $xml );
	}

	private function mock_api_unchanged( $status, $times ) {
		$xml = "<Response><ErrorCode>0</ErrorCode><OrderId>X</OrderId><OrderStatus>{$status}</OrderStatus>"
			. '<TrackingType>NA</TrackingType><TrackingId>NA</TrackingId></Response>';
		Functions\expect( 'wp_remote_post' )->times( $times )->andReturn( array( 'body' => $xml ) );
		Functions\expect( 'wp_remote_retrieve_response_code' )->times( $times )->andReturn( 200 );
		Functions\expect( 'wp_remote_retrieve_body' )->times( $times )->andReturn( $xml );
	}

	private function mock_wpdb_lock( $acquired = true ) {
		$wpdb = Mockery::mock( 'wpdb' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function () { return 'prepared_query'; } );
		$wpdb->shouldReceive( 'query' )->andReturn( $acquired ? 1 : 0 );
		$wpdb->shouldReceive( 'delete' )->andReturn( true );

		$GLOBALS['wpdb'] = $wpdb;
	}
}
