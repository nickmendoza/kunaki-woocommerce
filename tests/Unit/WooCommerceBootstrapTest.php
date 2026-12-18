<?php

namespace Kunaki\Tests\Unit;

use Brain\Monkey\Functions;
use Kunaki_WooCommerce;

class WooCommerceBootstrapTest extends KunakiTestCase {

	public function test_register_shipping_method_adds_kunaki() {
		$instance = $this->create_instance();
		$methods  = $instance->register_shipping_method( array() );

		$this->assertArrayHasKey( 'kunaki_shipping', $methods );
		$this->assertSame( 'WC_Shipping_Kunaki', $methods['kunaki_shipping'] );
	}

	public function test_register_shipping_method_preserves_existing() {
		$instance = $this->create_instance();
		$existing = array( 'flat_rate' => 'WC_Shipping_Flat_Rate' );
		$methods  = $instance->register_shipping_method( $existing );

		$this->assertArrayHasKey( 'flat_rate', $methods );
		$this->assertArrayHasKey( 'kunaki_shipping', $methods );
	}

	public function test_plugin_action_links_prepends_settings() {
		$instance = $this->create_instance();

		Functions\expect( 'admin_url' )
			->once()
			->with( 'admin.php?page=wc-settings&tab=kunaki' )
			->andReturn( 'https://example.com/wp-admin/admin.php?page=wc-settings&tab=kunaki' );

		$links  = array( '<a href="#">Deactivate</a>' );
		$result = $instance->plugin_action_links( $links );

		$this->assertCount( 2, $result );
		$this->assertStringContainsString( 'Settings', $result[0] );
		$this->assertStringContainsString( 'wc-settings&tab=kunaki', $result[0] );
	}

	public function test_registers_shipping_package_split_filter() {
		Functions\expect( 'add_filter' )
			->atLeast()
			->once()
			->with( 'woocommerce_cart_shipping_packages', \Mockery::type( 'array' ) )
			->andReturn( true );
		Functions\expect( 'add_filter' )
			->zeroOrMoreTimes()
			->andReturn( true );
		Functions\expect( 'add_action' )
			->zeroOrMoreTimes()
			->andReturn( true );

		$ref = new \ReflectionClass( Kunaki_WooCommerce::class );
		$prop = $ref->getProperty( 'instance' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, null );

		Kunaki_WooCommerce::instance();
	}

	public function test_wires_up_catch_up() {
		$actions = array();
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'add_action' )->alias( function ( $hook, $callback, $priority = 10 ) use ( &$actions ) {
			$actions[ $hook ][] = array( $callback, $priority );
			return true;
		} );

		$ref = new \ReflectionClass( Kunaki_WooCommerce::class );
		$prop = $ref->getProperty( 'instance' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, null );

		Kunaki_WooCommerce::instance();

		// The scan and the retry run share a cron hook. The scan has to come
		// first, so an order it hands over is sent in the same run. The report
		// of held orders comes last, so it covers everything the tick held.
		$scan   = null;
		$retry  = null;
		$report = null;
		foreach ( $actions['kunaki_wc_retry_failed_orders'] as list( $callback, $priority ) ) {
			if ( $callback[0] instanceof \Kunaki_Catch_Up && 'run' === $callback[1] ) {
				$scan = $priority;
			}
			if ( $callback[0] instanceof \Kunaki_Catch_Up && 'report_held_orders' === $callback[1] ) {
				$report = $priority;
			}
			if ( $callback[0] instanceof \Kunaki_Order_Fulfillment ) {
				$retry = $priority;
			}
		}
		$this->assertSame( 5, $scan );
		$this->assertSame( 10, $retry );
		$this->assertSame( 15, $report );
	}

	public function test_wires_up_alerts() {
		$actions = array();
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'add_action' )->alias( function ( $hook, $callback ) use ( &$actions ) {
			$actions[ $hook ][] = $callback;
			return true;
		} );

		$ref = new \ReflectionClass( Kunaki_WooCommerce::class );
		$prop = $ref->getProperty( 'instance' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, null );

		Kunaki_WooCommerce::instance();

		$this->assertArrayHasKey( 'kunaki_wc_order_needs_attention', $actions );
		$this->assertInstanceOf( \Kunaki_Alerts::class, $actions['kunaki_wc_order_needs_attention'][0][0] );
		$this->assertArrayHasKey( 'kunaki_wc_send_alert', $actions );
	}

	public function test_instance_returns_singleton() {
		$a = $this->create_instance();
		$b = Kunaki_WooCommerce::instance();

		$this->assertSame( $a, $b );
	}

	public function test_enqueue_assets_null_screen_returns_early() {
		$instance = $this->create_instance();

		Functions\when( 'get_current_screen' )->justReturn( null );
		Functions\expect( 'wp_enqueue_style' )->never();
		Functions\expect( 'wp_enqueue_script' )->never();

		$instance->enqueue_admin_assets( '' );
	}

	public function test_enqueue_assets_css_only_screen() {
		$instance = $this->create_instance();

		$screen     = new \stdClass();
		$screen->id = 'product';
		Functions\when( 'get_current_screen' )->justReturn( $screen );
		Functions\when( 'wc_get_page_screen_id' )->justReturn( '__none__' );

		Functions\expect( 'wp_enqueue_style' )->once()
			->with( 'kunaki-admin', \Mockery::type( 'string' ), \Mockery::type( 'array' ), KUNAKI_WC_VERSION );
		Functions\expect( 'wp_enqueue_script' )->never();

		$instance->enqueue_admin_assets( '' );
	}

	public function test_enqueue_assets_retry_screen() {
		$instance = $this->create_instance();

		$screen     = new \stdClass();
		$screen->id = 'shop_order';
		Functions\when( 'get_current_screen' )->justReturn( $screen );
		Functions\when( 'wc_get_page_screen_id' )->justReturn( '__none__' );
		Functions\when( 'wp_create_nonce' )->justReturn( 'test_nonce' );

		Functions\expect( 'wp_enqueue_style' )->once();
		Functions\expect( 'wp_enqueue_script' )->once()
			->with( 'kunaki-retry', \Mockery::type( 'string' ), \Mockery::type( 'array' ), KUNAKI_WC_VERSION, true );
		Functions\expect( 'wp_localize_script' )->once()
			->with( 'kunaki-retry', 'kunakiRetry', \Mockery::on( function ( $data ) {
				return isset( $data['nonce'] ) && isset( $data['i18n'] );
			} ) );

		$instance->enqueue_admin_assets( '' );
	}

	public function test_retry_script_gets_a_nonce_of_its_own_for_each_action() {
		$instance = $this->create_instance();

		$screen     = new \stdClass();
		$screen->id = 'shop_order';
		Functions\when( 'get_current_screen' )->justReturn( $screen );
		Functions\when( 'wc_get_page_screen_id' )->justReturn( '__none__' );
		Functions\when( 'wp_create_nonce' )->alias( function ( $action ) {
			return 'nonce-for-' . $action;
		} );
		Functions\when( 'wp_enqueue_style' )->justReturn();
		Functions\when( 'wp_enqueue_script' )->justReturn();

		$sent = null;
		Functions\expect( 'wp_localize_script' )->once()->andReturnUsing( function ( $handle, $name, $data ) use ( &$sent ) {
			$sent = $data;
		} );

		$instance->enqueue_admin_assets( '' );

		$this->assertSame( 'nonce-for-kunaki_retry_order', $sent['nonce'] );
		$this->assertSame( 'nonce-for-kunaki_record_order_id', $sent['recordNonce'] );
	}

	public function test_enqueue_assets_hpos_screen() {
		$instance = $this->create_instance();

		$screen     = new \stdClass();
		$screen->id = 'woocommerce_page_wc-orders';
		Functions\when( 'get_current_screen' )->justReturn( $screen );
		Functions\when( 'wc_get_page_screen_id' )->justReturn( 'woocommerce_page_wc-orders' );
		Functions\when( 'wp_create_nonce' )->justReturn( 'test_nonce' );

		Functions\expect( 'wp_enqueue_style' )->once();
		Functions\expect( 'wp_enqueue_script' )->once();
		Functions\expect( 'wp_localize_script' )->once();

		$instance->enqueue_admin_assets( '' );
	}

	public function test_enqueue_assets_unrelated_screen() {
		$instance = $this->create_instance();

		$screen     = new \stdClass();
		$screen->id = 'edit-post';
		Functions\when( 'get_current_screen' )->justReturn( $screen );
		Functions\when( 'wc_get_page_screen_id' )->justReturn( '__none__' );

		Functions\expect( 'wp_enqueue_style' )->never();
		Functions\expect( 'wp_enqueue_script' )->never();

		$instance->enqueue_admin_assets( '' );
	}

	public function test_enqueue_assets_dashboard_screen() {
		$instance = $this->create_instance();

		$screen     = new \stdClass();
		$screen->id = 'dashboard';
		Functions\when( 'get_current_screen' )->justReturn( $screen );
		Functions\when( 'wc_get_page_screen_id' )->justReturn( '__none__' );

		Functions\expect( 'wp_enqueue_style' )->once()
			->with( 'kunaki-admin', \Mockery::type( 'string' ), \Mockery::type( 'array' ), KUNAKI_WC_VERSION );
		Functions\expect( 'wp_enqueue_script' )->never();

		$instance->enqueue_admin_assets( '' );
	}

	private function create_instance() {
		// Stub hooks used during construction.
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'add_filter' )->justReturn( true );

		// Reset singleton for a clean test.
		$ref = new \ReflectionClass( Kunaki_WooCommerce::class );
		$prop = $ref->getProperty( 'instance' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, null );

		return Kunaki_WooCommerce::instance();
	}
}
