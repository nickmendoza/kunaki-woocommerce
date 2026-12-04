<?php

namespace Kunaki\Tests\Unit;

use Brain\Monkey\Functions;

class UninstallTest extends KunakiTestCase {

	/** @var string[] Values passed to DELETE queries via prepare(). */
	private $deleted_keys = array();

	/** @var string[] Site options, site transients and cron hooks removed, each with its kind in front. */
	private $removed = array();

	protected function set_up() {
		parent::set_up();
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', true );
		}
		$this->deleted_keys = array();

		$keys = &$this->deleted_keys;
		$GLOBALS['wpdb'] = new class( $keys ) {
			public $options  = 'wp_options';
			public $postmeta = 'wp_postmeta';
			public $prefix   = 'wp_';
			private $keys;

			public function __construct( array &$keys ) {
				$this->keys = &$keys;
			}
			public function prepare( $query, $value ) {
				if ( 0 === strpos( $query, 'DELETE' ) ) {
					$this->keys[] = $value;
				}
				return $query;
			}
			public function esc_like( $text ) {
				return $text;
			}
			public function query( $query ) {
				return 1;
			}
			public function get_var( $query ) {
				return 'wp_wc_orders_meta';
			}
		};

		$this->removed = array();
		$removed       = &$this->removed;
		Functions\when( 'wp_clear_scheduled_hook' )->alias( function ( $hook ) use ( &$removed ) {
			$removed[] = 'cron:' . $hook;
			return 0;
		} );
		Functions\when( 'delete_site_option' )->alias( function ( $key ) use ( &$removed ) {
			$removed[] = 'site_option:' . $key;
			return true;
		} );
		Functions\when( 'delete_site_transient' )->alias( function ( $key ) use ( &$removed ) {
			$removed[] = 'site_transient:' . $key;
			return true;
		} );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'as_unschedule_all_actions' )->justReturn( 1 );
		Functions\when( 'esc_sql' )->returnArg();
	}

	protected function tear_down() {
		unset( $GLOBALS['wpdb'] );
		parent::tear_down();
	}

	public function test_order_history_and_product_links_kept_by_default() {
		$deleted = $this->uninstall( 'no' );

		$this->assertNotContains( '_kunaki_order_id', $this->deleted_keys );
		$this->assertNotContains( '_kunaki_tracking_id', $this->deleted_keys );
		$this->assertNotContains( '_kunaki_product_id', $this->deleted_keys );
		$this->assertNotContains( '_kunaki_submitted_%', $this->deleted_keys );
		// A send that died leaves this, so the order is held, not sent again.
		$this->assertNotContains( '_kunaki_sending_%', $this->deleted_keys );
		// The shipping an admin accepted at Retry is part of the order's history.
		$this->assertNotContains( '_kunaki_chosen_shipping', $this->deleted_keys );
		$this->assertNotContains( '_kunaki_needs_shipping', $this->deleted_keys );
		// Kept so a delete and reinstall still picks up orders paid in between.
		$this->assertNotContains( 'kunaki_wc_catch_up', $deleted );
		// And still holds the orders that waited through a day or more inactive.
		// A quick delete and reinstall doesn't write this record again.
		$this->assertNotContains( 'kunaki_wc_catch_up_last_gap', $deleted );
	}

	public function test_temporary_data_is_always_removed() {
		$this->uninstall( 'no' );

		$this->assertContains( '_kunaki_lock_%', $this->deleted_keys );
		$this->assertContains( '_transient_kunaki_ship_%', $this->deleted_keys );
	}

	public function test_all_data_removed_when_store_opted_in() {
		$deleted = $this->uninstall( 'yes' );

		$this->assertContains( '_kunaki_order_id', $this->deleted_keys );
		$this->assertContains( '_kunaki_tracking_id', $this->deleted_keys );
		$this->assertContains( '_kunaki_product_id', $this->deleted_keys );
		$this->assertContains( '_kunaki_submitted_%', $this->deleted_keys );
		$this->assertContains( '_kunaki_sending_%', $this->deleted_keys );
		$this->assertContains( '_kunaki_chosen_shipping', $this->deleted_keys );
		$this->assertContains( '_kunaki_needs_shipping', $this->deleted_keys );
		$this->assertContains( 'kunaki_wc_catch_up', $deleted );
		$this->assertContains( 'kunaki_wc_catch_up_last_gap', $deleted );
	}

	public function test_catch_up_notice_is_always_removed() {
		// A display count and what is left to report from it, not order data.
		$deleted = $this->uninstall( 'no' );
		$this->assertContains( 'kunaki_wc_catch_up_notice', $deleted );
		$this->assertContains( 'kunaki_wc_catch_up_unreported', $deleted );
	}

	/**
	 * @dataProvider data_choices
	 */
	public function test_what_the_update_checker_stored_is_always_removed( $delete_data ) {
		// When it last asked GitHub and what it found: a cache, not order data.
		// The names are the library's own, for the slug the plugin gives it.
		$this->uninstall( $delete_data );

		$this->assertContains( 'site_option:external_updates-' . \Kunaki_Updater::SLUG, $this->removed );
		$this->assertContains( 'site_transient:puc_manual_check_errors-' . \Kunaki_Updater::SLUG, $this->removed );
		// The library removes this at deactivation. Uninstall covers a deactivation hook that never ran.
		$this->assertContains( 'cron:puc_cron_check_updates-' . \Kunaki_Updater::SLUG, $this->removed );
	}

	public function data_choices() {
		return array(
			'order data kept'    => array( 'no' ),
			'order data removed' => array( 'yes' ),
		);
	}

	public function test_alert_settings_and_queued_alerts_are_always_removed() {
		$unscheduled = array();
		Functions\when( 'as_unschedule_all_actions' )->alias( function ( $hook ) use ( &$unscheduled ) {
			$unscheduled[] = func_get_args();
			return 1;
		} );

		$deleted = $this->uninstall( 'no' );

		foreach ( array(
			'kunaki_wc_alerts_enabled',
			'kunaki_wc_alert_email_enabled',
			'kunaki_wc_alert_email_address',
			'kunaki_wc_alert_slack_enabled',
			'kunaki_wc_alert_slack_webhook',
			'kunaki_wc_alert_outage_open',
		) as $option ) {
			$this->assertContains( $option, $deleted );
		}
		// Hook only, so jobs with arguments are cancelled too.
		$this->assertContains( array( 'kunaki_wc_send_alert' ), $unscheduled );
	}

	private function uninstall( $delete_data ) {
		$deleted = array();
		// Like the real thing: reads see what's left after earlier deletes.
		Functions\when( 'delete_option' )->alias( function ( $key ) use ( &$deleted ) {
			$deleted[] = $key;
			return true;
		} );
		Functions\when( 'get_option' )->alias( function ( $key, $default = false ) use ( $delete_data, &$deleted ) {
			return 'kunaki_wc_delete_data_on_uninstall' === $key && ! in_array( $key, $deleted, true ) ? $delete_data : $default;
		} );

		include dirname( __DIR__, 2 ) . '/uninstall.php';

		$this->assertContains( 'kunaki_wc_password', $deleted );
		$this->assertContains( 'kunaki_wc_delete_data_on_uninstall', $deleted );
		return $deleted;
	}
}
