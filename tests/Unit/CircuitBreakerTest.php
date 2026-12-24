<?php

namespace Kunaki\Tests\Unit;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mockery;
use Kunaki_Circuit_Breaker;
use WP_Error;

class CircuitBreakerTest extends KunakiTestCase {

	/** @var array State to return from get_option for circuit breaker key. */
	private $option_store = array();

	/** @var array Captured update_option calls. */
	private $updated_options = array();

	/** @var array Captured delete_option calls. */
	private $deleted_options = array();

	protected function set_up() {
		parent::set_up();
		$this->option_store    = array();
		$this->updated_options = array();
		$this->deleted_options = array();
		$this->wire_mocks();
	}

	// ── State management ──────────────────────────────────────────────

	public function test_default_state_is_closed() {
		$cb    = new Kunaki_Circuit_Breaker();
		$state = $cb->get_state();

		$this->assertSame( 'closed', $state['state'] );
		$this->assertSame( 0, $state['failure_count'] );
	}

	public function test_get_state_parses_stored_json() {
		$this->set_circuit_state( 'open', 5, time() - 100 );

		$cb    = new Kunaki_Circuit_Breaker();
		$state = $cb->get_state();

		$this->assertSame( 'open', $state['state'] );
		$this->assertSame( 5, $state['failure_count'] );
	}

	public function test_get_state_handles_corrupt_json() {
		$this->option_store[ Kunaki_Circuit_Breaker::OPTION_KEY ] = 'not json{{{';

		$cb    = new Kunaki_Circuit_Breaker();
		$state = $cb->get_state();

		$this->assertSame( 'closed', $state['state'] );
		$this->assertSame( 0, $state['failure_count'] );
	}

	// ── pre_request() ─────────────────────────────────────────────────

	public function test_pre_request_allows_when_closed() {
		$cb = new Kunaki_Circuit_Breaker();
		$this->assertTrue( $cb->pre_request() );
	}

	public function test_pre_request_blocks_when_open_within_cooldown() {
		$this->set_circuit_state( 'open', 5, time() - 60 ); // 60s ago, cooldown 5min

		$cb     = new Kunaki_Circuit_Breaker();
		$result = $cb->pre_request();

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'kunaki_circuit_open', $result->get_error_code() );
	}

	public function test_pre_request_transitions_open_to_half_open_after_cooldown() {
		$this->set_circuit_state( 'open', 5, time() - 400 ); // 400s ago, cooldown 300s

		$cb = new Kunaki_Circuit_Breaker();
		$this->assertTrue( $cb->pre_request() );

		$this->assertNotEmpty( $this->updated_options );
		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'half_open', $saved['state'] );
	}

	public function test_pre_request_claims_abandoned_probe() {
		$this->set_circuit_state( 'half_open', 5, time() - 400, time() - Kunaki_Circuit_Breaker::PROBE_TIMEOUT - 1 );

		$cb = new Kunaki_Circuit_Breaker();
		$this->assertTrue( $cb->pre_request() );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertEqualsWithDelta( time(), $saved['probe_at'], 2 );
	}

	public function test_pre_request_blocks_while_another_probe_is_in_flight() {
		$this->set_circuit_state( 'half_open', 5, time() - 400, time() - 5 );

		$cb     = new Kunaki_Circuit_Breaker();
		$result = $cb->pre_request();

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'kunaki_circuit_open', $result->get_error_code() );
	}

	public function test_only_one_of_two_concurrent_callers_gets_the_probe() {
		$this->set_circuit_state( 'open', 5, time() - 400 );
		$stale_read = $this->option_store[ Kunaki_Circuit_Breaker::OPTION_KEY ];

		$first = new Kunaki_Circuit_Breaker();
		$this->assertTrue( $first->pre_request() );

		// The second process read the option before the first one's update landed.
		$store = &$this->option_store;
		Functions\when( 'get_option' )->alias( function ( $key, $default = '' ) use ( &$store, $stale_read ) {
			if ( Kunaki_Circuit_Breaker::OPTION_KEY === $key ) {
				return $stale_read;
			}
			return $store[ $key ] ?? $default;
		} );

		$second = new Kunaki_Circuit_Breaker();
		$this->assertInstanceOf( WP_Error::class, $second->pre_request() );
	}

	public function test_allows_request_does_not_claim_the_probe() {
		$cb = new Kunaki_Circuit_Breaker();
		$this->assertTrue( $cb->allows_request() );

		$this->set_circuit_state( 'open', 5, time() - 60 );
		$this->assertFalse( $cb->allows_request() );

		$this->set_circuit_state( 'open', 5, time() - 400 );
		$this->assertTrue( $cb->allows_request() );
		$this->assertArrayNotHasKey( Kunaki_Circuit_Breaker::OPTION_KEY, $this->updated_options );

		$this->set_circuit_state( 'half_open', 5, time() - 400, time() - 5 );
		$this->assertFalse( $cb->allows_request() );
	}

	public function test_probe_due_only_once_the_cooldown_is_over_and_no_probe_is_in_flight() {
		$cb = new Kunaki_Circuit_Breaker();
		$this->assertFalse( $cb->probe_due(), 'Closed: nothing to probe.' );

		$this->set_circuit_state( 'open', 5, time() - 60 );
		$this->assertFalse( $cb->probe_due(), 'Open, cooldown not over.' );

		$this->set_circuit_state( 'open', 5, time() - 400 );
		$this->assertTrue( $cb->probe_due(), 'Open, cooldown over.' );
		$this->assertArrayNotHasKey( Kunaki_Circuit_Breaker::OPTION_KEY, $this->updated_options, 'Asking claims nothing.' );

		$this->set_circuit_state( 'half_open', 5, time() - 400, time() - 10 );
		$this->assertFalse( $cb->probe_due(), "Another process's probe is in flight." );

		$this->set_circuit_state( 'half_open', 5, time() - 400, time() - 120 );
		$this->assertTrue( $cb->probe_due(), 'A probe that never reported is given up after PROBE_TIMEOUT.' );
	}

	public function test_pre_request_uses_configured_cooldown() {
		// 10 min cooldown, opened 8 min ago → still blocked
		$this->option_store['kunaki_wc_circuit_cooldown'] = 10;
		$this->set_circuit_state( 'open', 5, time() - 480 );

		$cb     = new Kunaki_Circuit_Breaker();
		$result = $cb->pre_request();

		$this->assertInstanceOf( WP_Error::class, $result );
	}

	public function test_pre_request_invalid_cooldown_defaults_to_five() {
		// cooldown = 0 → falls back to 5 min, opened 6 min ago → should transition
		$this->option_store['kunaki_wc_circuit_cooldown'] = 0;
		$this->set_circuit_state( 'open', 5, time() - 360 );

		$cb = new Kunaki_Circuit_Breaker();
		$this->assertTrue( $cb->pre_request() );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'half_open', $saved['state'] );
	}

	// ── post_request() success ────────────────────────────────────────

	public function test_success_skips_write_when_already_clean() {
		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( simplexml_load_string( '<R><ErrorCode>0</ErrorCode></R>' ) );

		$this->assertArrayNotHasKey( Kunaki_Circuit_Breaker::OPTION_KEY, $this->updated_options );
	}

	public function test_success_resets_failure_count_when_closed() {
		$this->set_circuit_state( 'closed', 3 );

		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( simplexml_load_string( '<R><ErrorCode>0</ErrorCode></R>' ) );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'closed', $saved['state'] );
		$this->assertSame( 0, $saved['failure_count'] );
	}

	public function test_success_closes_circuit_from_half_open() {
		$this->set_circuit_state( 'half_open', 5, time() - 400 );
		Actions\expectDone( 'kunaki_wc_circuit_breaker_closed' )->once();

		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( simplexml_load_string( '<R><ErrorCode>0</ErrorCode></R>' ) );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'closed', $saved['state'] );
		$this->assertSame( 0, $saved['failure_count'] );
	}

	public function test_late_success_while_open_closes_circuit_and_reports_it() {
		// A request that started before the trip succeeds afterwards.
		$this->set_circuit_state( 'open', 5, time() - 10 );
		Actions\expectDone( 'kunaki_wc_circuit_breaker_closed' )->once();

		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( simplexml_load_string( '<R><ErrorCode>0</ErrorCode></R>' ) );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'closed', $saved['state'] );
	}

	public function test_success_while_closed_reports_nothing() {
		$this->set_circuit_state( 'closed', 2 );
		Actions\expectDone( 'kunaki_wc_circuit_breaker_closed' )->never();

		( new Kunaki_Circuit_Breaker() )->post_request( simplexml_load_string( '<R><ErrorCode>0</ErrorCode></R>' ) );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * The probe lookup proves Kunaki answers rate lookups, not that it takes
	 * orders. It closes the circuit without reporting a recovery: in a partial
	 * outage, a reported one sent "Kunaki API recovered" next to the "could not
	 * be sent" alerts.
	 */
	public function test_the_probe_lookup_closes_the_circuit_without_reporting_it() {
		$this->set_circuit_state( 'half_open', 5, time() - 400, time() - 5 );
		Actions\expectDone( 'kunaki_wc_circuit_breaker_closed' )->never();

		( new Kunaki_Circuit_Breaker() )->post_request( simplexml_load_string( '<R><ErrorCode>0</ErrorCode></R>' ), true );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'closed', $saved['state'] );
		$this->assertSame( 0, $saved['failure_count'] );
		$this->assertTrue( $saved['unconfirmed'] );
	}

	public function test_the_next_success_after_the_probe_lookup_reports_the_recovery_once() {
		$this->set_unconfirmed_close( 0 );
		Actions\expectDone( 'kunaki_wc_circuit_breaker_closed' )->once();

		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( simplexml_load_string( '<R><ErrorCode>0</ErrorCode></R>' ) );
		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'closed', $saved['state'] );
		$this->assertArrayNotHasKey( 'unconfirmed', $saved );

		$this->updated_options = array();
		$cb->post_request( simplexml_load_string( '<R><ErrorCode>0</ErrorCode></R>' ) );
		$this->assertArrayNotHasKey( Kunaki_Circuit_Breaker::OPTION_KEY, $this->updated_options, 'A third success writes and reports nothing.' );
	}

	public function test_a_success_after_failures_since_the_probe_lookup_reports_the_recovery() {
		// The lookup closed the circuit, one order failed on its own, then another was sent.
		$this->set_unconfirmed_close( 1 );
		Actions\expectDone( 'kunaki_wc_circuit_breaker_closed' )->once();

		( new Kunaki_Circuit_Breaker() )->post_request( simplexml_load_string( '<R><ErrorCode>0</ErrorCode></R>' ) );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 0, $saved['failure_count'] );
		$this->assertArrayNotHasKey( 'unconfirmed', $saved );
	}

	public function test_another_probe_lookup_does_not_report_the_recovery() {
		$this->set_unconfirmed_close( 0 );
		Actions\expectDone( 'kunaki_wc_circuit_breaker_closed' )->never();

		( new Kunaki_Circuit_Breaker() )->post_request( simplexml_load_string( '<R><ErrorCode>0</ErrorCode></R>' ), true );

		$this->assertArrayNotHasKey( Kunaki_Circuit_Breaker::OPTION_KEY, $this->updated_options );
	}

	public function test_a_probe_lookup_that_finds_the_circuit_closed_leaves_it_confirmed() {
		// Another request closed and reported it while the lookup was in flight; then a failure.
		$this->set_circuit_state( 'closed', 1 );
		Actions\expectDone( 'kunaki_wc_circuit_breaker_closed' )->never();

		( new Kunaki_Circuit_Breaker() )->post_request( simplexml_load_string( '<R><ErrorCode>0</ErrorCode></R>' ), true );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 0, $saved['failure_count'] );
		$this->assertArrayNotHasKey( 'unconfirmed', $saved );
	}

	public function test_a_trip_after_the_probe_lookup_starts_a_new_wait_for_a_real_success() {
		$this->set_unconfirmed_close( 4 ); // Will become 5 = threshold.
		Actions\expectDone( 'kunaki_wc_circuit_breaker_opened' )->once();

		( new Kunaki_Circuit_Breaker() )->post_request( new WP_Error( 'kunaki_http_error', 'HTTP 500' ) );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'open', $saved['state'] );
		$this->assertArrayNotHasKey( 'unconfirmed', $saved );
	}

	public function test_a_failed_probe_lookup_reopens_the_circuit() {
		$this->set_circuit_state( 'half_open', 5, time() - 400, time() - 5 );

		( new Kunaki_Circuit_Breaker() )->post_request( new WP_Error( 'http_request_failed', 'cURL error 28' ), true );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'open', $saved['state'] );
		$this->assertGreaterThan( time() - 5, $saved['opened_at'] );
	}

	public function test_closed_listener_that_throws_does_not_escape_the_request() {
		$this->set_circuit_state( 'half_open', 5, time() - 400 );
		Actions\expectDone( 'kunaki_wc_circuit_breaker_closed' )->once()->whenHappen( function () {
			throw new \RuntimeException( 'listener blew up' );
		} );

		( new Kunaki_Circuit_Breaker() )->post_request( simplexml_load_string( '<R><ErrorCode>0</ErrorCode></R>' ) );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'closed', $saved['state'] );
	}

	public function test_opened_listener_that_throws_does_not_escape_the_request() {
		$this->set_circuit_state( 'closed', 4 ); // Will become 5 = threshold
		Actions\expectDone( 'kunaki_wc_circuit_breaker_opened' )->once()->whenHappen( function () {
			throw new \RuntimeException( 'listener blew up' );
		} );

		( new Kunaki_Circuit_Breaker() )->post_request( new WP_Error( 'kunaki_http_error', 'HTTP 500' ) );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'open', $saved['state'] );
	}

	// ── post_request() failure ────────────────────────────────────────

	public function test_failure_increments_count_below_threshold() {
		$this->set_circuit_state( 'closed', 2 );
		Actions\expectDone( 'kunaki_wc_circuit_breaker_opened' )->never();

		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( new WP_Error( 'http_request_failed', 'Timeout' ) );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'closed', $saved['state'] );
		$this->assertSame( 3, $saved['failure_count'] );
	}

	public function test_failure_trips_circuit_at_threshold() {
		$this->set_circuit_state( 'closed', 4 ); // Will become 5 = threshold
		Actions\expectDone( 'kunaki_wc_circuit_breaker_opened' )->once();

		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( new WP_Error( 'kunaki_http_error', 'HTTP 500' ) );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'open', $saved['state'] );
		$this->assertSame( 5, $saved['failure_count'] );
		$this->assertGreaterThan( 0, $saved['opened_at'] );
	}

	public function test_failure_in_half_open_reopens_circuit() {
		$this->set_circuit_state( 'half_open', 5, time() - 400 );
		Actions\expectDone( 'kunaki_wc_circuit_breaker_opened' )->once();

		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( new WP_Error( 'kunaki_xml_error', 'Parse failed' ) );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'open', $saved['state'] );
	}

	public function test_api_business_error_does_not_trip_circuit() {
		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( new WP_Error( 'kunaki_api_error', 'Invalid Product', array( 'error_code' => 1 ) ) );

		$this->assertArrayNotHasKey( Kunaki_Circuit_Breaker::OPTION_KEY, $this->updated_options );
	}

	public function test_api_business_error_resets_failure_streak() {
		$this->set_circuit_state( 'closed', 3 );

		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( new WP_Error( 'kunaki_api_error', 'Bad request', array( 'error_code' => 2 ) ) );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'closed', $saved['state'] );
		$this->assertSame( 0, $saved['failure_count'] );
	}

	public function test_business_error_between_infra_failures_prevents_premature_trip() {
		// 4 infra failures, then a business error (API is alive), then 1 more infra failure.
		// Without the fix this would trip at failure_count=5. With the fix, the business
		// error resets the counter so the final failure only reaches 1.
		$this->set_circuit_state( 'closed', 4 );

		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( new WP_Error( 'kunaki_api_error', 'Invalid Product' ) );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 0, $saved['failure_count'] );

		// Now one more infra failure — should NOT trip (count goes to 1, threshold is 5).
		$cb->post_request( new WP_Error( 'http_request_failed', 'Timeout' ) );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'closed', $saved['state'] );
		$this->assertSame( 1, $saved['failure_count'] );
	}

	public function test_uses_configured_threshold() {
		$this->option_store['kunaki_wc_circuit_threshold'] = 10;
		$this->set_circuit_state( 'closed', 9 ); // Will become 10 = custom threshold

		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( new WP_Error( 'http_request_failed', 'Timeout' ) );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'open', $saved['state'] );
		$this->assertSame( 10, $saved['failure_count'] );
	}

	public function test_below_configured_threshold_stays_closed() {
		$this->option_store['kunaki_wc_circuit_threshold'] = 10;
		$this->set_circuit_state( 'closed', 7 ); // Will become 8, threshold is 10

		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( new WP_Error( 'http_request_failed', 'Timeout' ) );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'closed', $saved['state'] );
		$this->assertSame( 8, $saved['failure_count'] );
	}

	public function test_invalid_threshold_defaults_to_five() {
		$this->option_store['kunaki_wc_circuit_threshold'] = 0;
		$this->set_circuit_state( 'closed', 4 ); // Will become 5 = fallback threshold

		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( new WP_Error( 'http_request_failed', 'Timeout' ) );

		$saved = json_decode( $this->updated_options[ Kunaki_Circuit_Breaker::OPTION_KEY ], true );
		$this->assertSame( 'open', $saved['state'] );
	}

	// ── reset() ───────────────────────────────────────────────────────

	public function test_reset_deletes_option() {
		$cb = new Kunaki_Circuit_Breaker();
		$cb->reset();

		$this->assertContains( Kunaki_Circuit_Breaker::OPTION_KEY, $this->deleted_options );
	}

	// ── Error classification ──────────────────────────────────────────

	public function test_http_request_failed_is_trippable() {
		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( new WP_Error( 'http_request_failed', 'Timeout' ) );

		$this->assertArrayHasKey( Kunaki_Circuit_Breaker::OPTION_KEY, $this->updated_options );
	}

	public function test_kunaki_http_error_is_trippable() {
		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( new WP_Error( 'kunaki_http_error', 'HTTP 503' ) );

		$this->assertArrayHasKey( Kunaki_Circuit_Breaker::OPTION_KEY, $this->updated_options );
	}

	public function test_kunaki_xml_error_is_trippable() {
		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( new WP_Error( 'kunaki_xml_error', 'Parse failed' ) );

		$this->assertArrayHasKey( Kunaki_Circuit_Breaker::OPTION_KEY, $this->updated_options );
	}

	public function test_kunaki_api_error_is_not_trippable() {
		$cb = new Kunaki_Circuit_Breaker();
		$cb->post_request( new WP_Error( 'kunaki_api_error', 'Invalid Product' ) );

		$this->assertArrayNotHasKey( Kunaki_Circuit_Breaker::OPTION_KEY, $this->updated_options );
	}

	// ── Helpers ───────────────────────────────────────────────────────

	private function wire_mocks() {
		$store   = &$this->option_store;
		$updated = &$this->updated_options;
		$deleted = &$this->deleted_options;

		Functions\when( 'get_option' )->alias( function ( $key, $default = '' ) use ( &$store ) {
			if ( 'kunaki_wc_debug_log' === $key ) {
				return 'no';
			}
			if ( array_key_exists( $key, $store ) ) {
				return $store[ $key ];
			}
			return $default;
		} );

		Functions\when( 'update_option' )->alias( function ( $key, $value ) use ( &$updated, &$store ) {
			$updated[ $key ] = $value;
			$store[ $key ]   = $value;
			return true;
		} );

		Functions\when( 'delete_option' )->alias( function ( $key ) use ( &$deleted, &$store ) {
			$deleted[] = $key;
			unset( $store[ $key ] );
			return true;
		} );

		Functions\when( 'wc_get_logger' )->justReturn(
			Mockery::mock( 'WC_Logger' )->shouldIgnoreMissing()
		);
		Functions\when( 'wp_cache_delete' )->justReturn( true );

		// Behaves like MySQL: only updates the row if the WHERE value still matches.
		$GLOBALS['wpdb'] = new class( $store, $updated ) {
			public $options = 'wp_options';
			private $store;
			private $updated;

			public function __construct( array &$store, array &$updated ) {
				$this->store   = &$store;
				$this->updated = &$updated;
			}

			public function update( $table, $data, $where ) {
				$key = $where['option_name'];
				if ( ( $this->store[ $key ] ?? null ) !== $where['option_value'] ) {
					return 0;
				}
				$this->store[ $key ]   = $data['option_value'];
				$this->updated[ $key ] = $data['option_value'];
				return 1;
			}
		};
	}

	protected function tear_down() {
		unset( $GLOBALS['wpdb'] );
		parent::tear_down();
	}

	/**
	 * Closed by the probe lookup, no recovery reported yet, with $failure_count failures since.
	 */
	private function set_unconfirmed_close( $failure_count ) {
		$this->option_store[ Kunaki_Circuit_Breaker::OPTION_KEY ] = wp_json_encode( array(
			'state'           => 'closed',
			'failure_count'   => $failure_count,
			'last_failure_at' => time() - 400,
			'opened_at'       => time() - 400,
			'probe_at'        => time() - 5,
			'unconfirmed'     => true,
		) );
	}

	private function set_circuit_state( $state, $failure_count, $opened_at = 0, $probe_at = 0 ) {
		$this->option_store[ Kunaki_Circuit_Breaker::OPTION_KEY ] = wp_json_encode( array(
			'state'           => $state,
			'failure_count'   => $failure_count,
			'last_failure_at' => $opened_at ?: 0,
			'opened_at'       => $opened_at ?: 0,
			'probe_at'        => $probe_at,
		) );
	}
}
