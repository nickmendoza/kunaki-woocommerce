<?php
defined( 'ABSPATH' ) || exit;

/**
 * Picks up orders that were paid while the plugin was inactive.
 *
 * With the plugin inactive nothing listens for an order reaching Processing,
 * so the order is never queued and leaves no trace. The deactivation and
 * activation hooks record the gap. A one-time scan on the retry cron then
 * hands every disc order paid in it to the normal failure record: the retry
 * cron sends the ones that are safe to send, and the rest wait under
 * "Action needed" for someone to click Retry. The scan never calls Kunaki.
 */
class Kunaki_Catch_Up {

	/** The inactive window and the scan's progress through it. */
	const OPTION = 'kunaki_wc_catch_up';

	/** How many orders the scan has held since the Failures page was last opened. */
	const NOTICE_OPTION = 'kunaki_wc_catch_up_notice';

	/**
	 * How many held orders listeners have not been told about yet. Kept apart
	 * from the notice count so a run that dies after holding orders still
	 * reports them on the next tick.
	 */
	const UNREPORTED_OPTION = 'kunaki_wc_catch_up_unreported';

	/**
	 * The last time the plugin was inactive for a day or more: when it went
	 * inactive and when it came back ('off' and 'on'). The window option above
	 * is deleted when its scan finishes; this stays, for orders that were
	 * already waiting for a retry when the plugin went inactive. A shorter
	 * break is not recorded here, so it can't replace a long one whose waiting
	 * orders the retry cron has not held yet.
	 */
	const LAST_GAP_OPTION = 'kunaki_wc_catch_up_last_gap';

	/** Uninstall removes every option starting with _kunaki_lock_. */
	const LOCK = '_kunaki_lock_catch_up';

	/** The scan never looks further back than this, however long the plugin was off. */
	const MAX_LOOKBACK = 30 * DAY_IN_SECONDS;

	/** An order paid longer ago than this is held, not sent: it may have been fulfilled by hand. */
	const AUTO_SEND_MAX_WAIT = DAY_IN_SECONDS;

	/**
	 * The furthest past reactivation the scan looks. WordPress runs the
	 * activation hook before it saves the plugin as active, so a checkout
	 * already under way can be paid moments later by a request that never
	 * loaded the plugin. The scan never looks past the moment it runs, so it
	 * is not finished until a pass has started after this much time.
	 */
	const ACTIVATION_GRACE = 5 * MINUTE_IN_SECONDS;

	/**
	 * How far before the deactivation the scan looks. A request that was
	 * already running can set an order's paid date just before the plugin goes
	 * inactive and queue its submission just after the queued ones were handed
	 * over, which leaves the order with no record and a paid date outside the
	 * gap. Anything in this margin that does have a record is skipped.
	 */
	const DEACTIVATION_GRACE = 5 * MINUTE_IN_SECONDS;

	/** Orders checked per cron tick. */
	const BATCH_SIZE = 200;

	/** How many cron ticks in a row the scan goes back to an order it could not check. */
	const MAX_TRIES = 3;

	public function init() {
		// Before retry_failed_orders() (priority 10), so orders handed over for
		// automatic sending go out in the same cron run.
		add_action( 'kunaki_wc_retry_failed_orders', array( $this, 'run' ), 5 );
		// Last on the hook, so one report covers everything this tick held.
		add_action( 'kunaki_wc_retry_failed_orders', array( $this, 'report_held_orders' ), 15 );
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
	}

	/**
	 * Deactivation hook: remember when the plugin went inactive.
	 *
	 * Only touches options. WooCommerce, Action Scheduler and the plugin's
	 * other classes may not be loaded when this runs.
	 */
	public static function mark_deactivated() {
		$state = get_option( self::OPTION );

		// A start that is already recorded belongs to a scan that never
		// finished. Keep it so the next activation scans that whole gap again;
		// orders already handed over are skipped by their record.
		$from = is_array( $state ) && ! empty( $state['from'] ) ? (int) $state['from'] : time();

		// 'off' is this deactivation, whatever 'from' was kept from: it measures
		// how long the plugin is inactive this time.
		update_option( self::OPTION, array( 'from' => $from, 'off' => time() ), false );

		// Deactivation cancels every queued alert, whether or not it had been
		// sent. Held orders nobody has looked at are reported again on the
		// first retry cron run after reactivation.
		$unseen = (int) get_option( self::NOTICE_OPTION, 0 );
		if ( $unseen > 0 ) {
			update_option( self::UNREPORTED_OPTION, $unseen, false );
		}
	}

	/**
	 * Activation hook: close the window and leave a scan pending.
	 *
	 * Only touches options, for the same reason as mark_deactivated().
	 */
	public static function mark_activated() {
		$state = get_option( self::OPTION );

		// No record of a deactivation (first install, or deactivated by a
		// version that didn't record it): nothing to catch up on.
		if ( ! is_array( $state ) || empty( $state['from'] ) ) {
			return;
		}

		$now = time();

		// Only when coming back from a deactivation. If this hook runs again
		// with a scan already pending, the plugin was not inactive in between.
		if ( empty( $state['to'] ) ) {
			$off = ! empty( $state['off'] ) ? (int) $state['off'] : (int) $state['from'];

			// Only a break of a day or more is recorded. A short one right after
			// it (off and on again before the retry cron has run) must not
			// replace it: the orders that waited through the long break would
			// be sent instead of held.
			if ( self::is_long_gap( $off, $now ) ) {
				update_option( self::LAST_GAP_OPTION, array( 'off' => $off, 'on' => $now ), false );
			}
		}

		update_option(
			self::OPTION,
			array(
				'from'   => (int) $state['from'],
				'to'     => $now,
				'cursor' => 0,
				'sent'   => 0,
				'held'   => 0,
			),
			false
		);
	}

	/**
	 * Record the plugin going inactive or coming back when no hook says so.
	 *
	 * Hooked to update_option_active_plugins. WordPress's older update screen
	 * (Plugin_Upgrader::upgrade()) switches the plugin off before replacing its
	 * files and back on afterwards, both silently, so neither the deactivation
	 * nor the activation hook runs. The switch-off runs in the version being
	 * updated from, and the reactivation in the version being updated to.
	 *
	 * On a normal deactivation or activation the hook has already run in the
	 * same request, and running the mark_* method again leaves the same state.
	 *
	 * Only the window is recorded. Queued submissions and alerts are left as
	 * they are, unlike in the deactivation hook. A queued submission still
	 * blocks the scan and is sent after reactivation, and one that failed
	 * while the plugin was inactive is found by the scan. If held orders were
	 * waiting to be looked at, they are reported again after reactivation,
	 * as after any deactivation. If an alert about them was still queued,
	 * that means two alerts, which is accepted.
	 *
	 * A network-activated copy on multisite is listed in active_sitewide_plugins,
	 * which this doesn't watch.
	 *
	 * @param mixed $old Active plugins before the change.
	 * @param mixed $new Active plugins after it.
	 */
	public static function track_active_plugins( $old, $new ) {
		$is = false;
		try {
			$was = in_array( KUNAKI_WC_PLUGIN_BASENAME, (array) $old, true );
			$is  = in_array( KUNAKI_WC_PLUGIN_BASENAME, (array) $new, true );

			if ( $was && ! $is ) {
				self::mark_deactivated();
			} elseif ( ! $was && $is ) {
				self::mark_activated();
			}
		} catch ( \Throwable $e ) {
			// This runs inside WordPress's update and activation code, where the
			// plugin's logger may not be loaded.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only in debug mode.
				error_log( 'Kunaki WooCommerce: could not record the plugin being switched ' . ( $is ? 'on' : 'off' ) . ' silently. ' . $e->getMessage() );
			}
		}
	}

	/**
	 * When the plugin last came back from being inactive for a day or more.
	 *
	 * An order that was already waiting for an automatic retry at that moment
	 * waited the whole time with nothing retrying it. Like a missed order that
	 * old, it may have been fulfilled by hand, so the retry cron holds it for a
	 * person instead of sending it.
	 *
	 * @return int Unix time of that reactivation, or 0 if the plugin has not
	 *             been inactive that long, or it was never recorded.
	 */
	public static function long_gap_ended_at() {
		$gap = get_option( self::LAST_GAP_OPTION );
		if ( ! is_array( $gap ) || empty( $gap['off'] ) || empty( $gap['on'] ) ) {
			return 0;
		}

		// Checked on the way out as well as on the way in: what is stored may
		// not have come from mark_activated().
		$on = (int) $gap['on'];
		return self::is_long_gap( (int) $gap['off'], $on ) ? $on : 0;
	}

	/**
	 * Whether the plugin was inactive long enough that an order waiting through
	 * it may have been fulfilled by hand.
	 *
	 * @param int $off Unix time the plugin went inactive.
	 * @param int $on  Unix time it came back.
	 * @return bool
	 */
	private static function is_long_gap( $off, $on ) {
		return $on - $off >= self::AUTO_SEND_MAX_WAIT;
	}

	/**
	 * Cron handler: check one batch of the orders paid in the inactive window.
	 *
	 * Nothing may be thrown from here: retry_failed_orders() runs next on the
	 * same hook and an exception would stop it.
	 */
	public function run() {
		try {
			if ( ! $this->is_pending( get_option( self::OPTION ) ) ) {
				return;
			}

			if ( ! $this->acquire_lock() ) {
				return;
			}

			try {
				// Read it again, from the database, now that no other run can
				// be part-way through a batch.
				wp_cache_delete( self::OPTION, 'options' );
				$state = get_option( self::OPTION );
				if ( $this->is_pending( $state ) ) {
					$this->scan( $state );
				}
			} finally {
				$this->release_lock();
			}
		} catch ( \Throwable $e ) {
			Kunaki_Logger::error( 'Catch-up scan failed.', array( 'error' => $e->getMessage() ) );
		}
	}

	/**
	 * Whether the option describes a closed window that still has to be scanned.
	 *
	 * @param mixed $state Value of the option.
	 * @return bool
	 */
	private function is_pending( $state ) {
		return is_array( $state ) && ! empty( $state['from'] ) && ! empty( $state['to'] );
	}

	/**
	 * Check the next batch of orders and save how far the scan has got.
	 *
	 * @param array $state The pending window, as stored in the option.
	 */
	private function scan( array $state ) {
		$to     = (int) $state['to'];
		$from   = max( (int) $state['from'] - self::DEACTIVATION_GRACE, $to - self::MAX_LOOKBACK );
		$until  = min( time(), $to + self::ACTIVATION_GRACE );
		$cursor = (int) ( $state['cursor'] ?? 0 );
		$tries  = (int) ( $state['tries'] ?? 0 );

		// The first pass covers the whole window. A later pass only has to
		// cover what was paid since the pass before it began.
		$floor = isset( $state['floor'] ) ? (int) $state['floor'] : $from;

		// How far past reactivation this pass could see when it began. It stays
		// the same for every batch of the pass: a later batch sees further, but
		// only for IDs above the cursor. Missing part-way through a pass, it
		// counts as no reach at all, so another pass follows.
		$reach = $cursor > 0 ? (int) ( $state['reach'] ?? 0 ) : $until;

		// IDs only, and no meta arguments: whether an order has a Kunaki record
		// is checked in PHP, where it behaves the same under both order storages.
		$ids = wc_get_orders( array(
			'status'    => 'processing',
			'date_paid' => $floor . '...' . $until,
			'limit'     => -1,
			'return'    => 'ids',
			'orderby'   => 'ID',
			'order'     => 'ASC',
		) );

		// Oldest first. Only an order placed before the deactivation can have a
		// Kunaki shipping choice, so the ones that can be sent automatically have
		// the lowest IDs and are reached first.
		$ids = array_map( 'absint', (array) $ids );
		sort( $ids );
		$ids = array_values( array_filter( $ids, function ( $id ) use ( $cursor ) {
			return $id > $cursor;
		} ) );

		$batch       = array_slice( $ids, 0, self::BATCH_SIZE );
		$fulfillment = new Kunaki_Order_Fulfillment();
		$sent        = 0;
		$held        = 0;
		$unchecked   = array();

		foreach ( $batch as $order_id ) {
			try {
				$outcome = $this->check_order( $order_id, $fulfillment );
			} catch ( \Throwable $e ) {
				// One bad order must not stop the rest.
				Kunaki_Logger::error( 'Catch-up scan could not check an order.', array( 'order_id' => $order_id, 'error' => $e->getMessage() ) );
				$unchecked[] = $order_id;
				$outcome     = '';
			}

			if ( 'held' === $outcome ) {
				$held++;
				// Counted straight away, so a batch that dies part-way has still
				// told the admin about the orders it held. report_held_orders()
				// tells listeners, on this tick or the next one that gets there.
				self::count_held_order();
			} elseif ( 'sent' === $outcome ) {
				$sent++;
			}

			$cursor = $order_id;
		}

		if ( $sent + $held > 0 ) {
			delete_transient( Kunaki_Dashboard_Widget::TRANSIENT_KEY );
		}

		// Read the option from the database, not this request's cached copy. If
		// the plugin was deactivated or reactivated while this batch ran, the
		// option now describes a different window and must be left alone.
		wp_cache_delete( self::OPTION, 'options' );
		$current = get_option( self::OPTION );
		if ( ! is_array( $current ) || (int) ( $current['to'] ?? 0 ) !== $to ) {
			return;
		}

		$sent += (int) ( $state['sent'] ?? 0 );
		$held += (int) ( $state['held'] ?? 0 );

		$progress = array(
			'from'   => (int) $state['from'],
			'to'     => $to,
			'cursor' => $cursor,
			'sent'   => $sent,
			'held'   => $held,
			'tries'  => 0,
			'reach'  => $reach,
		);
		if ( isset( $state['floor'] ) ) {
			$progress['floor'] = (int) $state['floor'];
		}

		if ( $unchecked ) {
			if ( $tries + 1 < self::MAX_TRIES ) {
				// An order that could not be checked may be one that was missed,
				// and the error is most likely temporary. Start the next tick
				// from it. Orders after it that were handled just now are
				// skipped then by their record.
				$progress['cursor'] = $unchecked[0] - 1;
				$progress['tries']  = $tries + 1;
				update_option( self::OPTION, $progress, false );
				return;
			}
			// Still failing after several ticks. Move on, so one bad order
			// can't keep the scan from ever finishing.
			Kunaki_Logger::error( 'Catch-up scan gave up on orders it could not check.', array( 'order_ids' => $unchecked ) );
		}

		if ( count( $ids ) > count( $batch ) ) {
			update_option( self::OPTION, $progress, false );
			return;
		}

		if ( $reach < $to + self::ACTIVATION_GRACE ) {
			// This pass began while a request that started before reactivation
			// could still pay an order. Go round once more for what has been
			// paid since. From the first ID: such an order can have a lower ID
			// than the ones already checked.
			$progress['cursor'] = 0;
			$progress['floor']  = max( $reach, $from );
			unset( $progress['reach'] );
			update_option( self::OPTION, $progress, false );
			return;
		}

		delete_option( self::OPTION );
		Kunaki_Logger::info( 'Catch-up scan finished.', array(
			'from' => gmdate( 'c', $from ),
			'to'   => gmdate( 'c', $to ),
			'sent' => $sent,
			'held' => $held,
		) );
	}

	/**
	 * Count an order that now waits for a person: in the wp-admin notice, and
	 * as one that listeners have not been told about yet.
	 */
	public static function count_held_order() {
		update_option( self::NOTICE_OPTION, (int) get_option( self::NOTICE_OPTION, 0 ) + 1 );
		update_option( self::UNREPORTED_OPTION, (int) get_option( self::UNREPORTED_OPTION, 0 ) + 1, false );
	}

	/**
	 * Cron handler: tell listeners about held orders they have not heard of.
	 *
	 * Once per tick, not once per order: after a long break there can be many,
	 * and each is listed on the Failures page. It reports what is owed, not
	 * what this tick did, so orders held by a run that died before it got here
	 * are reported by the next one.
	 */
	public function report_held_orders() {
		try {
			$count = (int) get_option( self::UNREPORTED_OPTION, 0 );
			if ( $count < 1 ) {
				return;
			}

			// Cleared first. A listener that ends the request would otherwise be
			// called again on every tick, and stop the retry cron each time.
			delete_option( self::UNREPORTED_OPTION );

			/**
			 * Fires when orders have been held for someone to review.
			 *
			 * @param int $count How many held orders have not been reported before.
			 */
			do_action( 'kunaki_wc_catch_up_orders_held', $count );
		} catch ( \Throwable $e ) {
			Kunaki_Logger::error( 'A listener on kunaki_wc_catch_up_orders_held threw.', array( 'error' => $e->getMessage() ) );
		}
	}

	/**
	 * Hand one order to the failure record if it was missed.
	 *
	 * @param int                      $order_id    WooCommerce order ID.
	 * @param Kunaki_Order_Fulfillment $fulfillment Fulfillment instance.
	 * @return string 'sent', 'held', or '' if the order was left alone.
	 */
	private function check_order( $order_id, Kunaki_Order_Fulfillment $fulfillment ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			// WooCommerce catches its own errors while loading an order and
			// returns false, so a failed read looks like a missing order. The
			// paid-date query has just returned this ID. Thrown, it is tried
			// again on the next ticks like any other order that can't be checked.
			throw new \RuntimeException( 'WooCommerce could not load the order.' );
		}

		if ( 'processing' !== $order->get_status() ) {
			return '';
		}

		if ( $this->has_kunaki_record( $order ) ) {
			return '';
		}

		$paid = $order->get_date_paid();
		if ( ! $paid ) {
			return '';
		}

		// Measured now, not at reactivation: a scan that runs late holds more
		// orders, never fewer.
		$waited_too_long = ( time() - $paid->getTimestamp() ) >= self::AUTO_SEND_MAX_WAIT;

		// '' if the order has no discs to send: none on it, or all refunded.
		return $fulfillment->record_missed_order( $order, $waited_too_long );
	}

	/**
	 * Whether the plugin has ever touched this order, or is about to.
	 *
	 * An order with any trace is left to the code that made it. Only an order
	 * with none at all can have been missed.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return bool
	 */
	private function has_kunaki_record( $order ) {
		$meta_keys = array(
			Kunaki_Order_Fulfillment::META_KUNAKI_SUBMITTED,
			Kunaki_Order_Fulfillment::META_KUNAKI_ORDER_ID,
			Kunaki_Order_Fulfillment::META_FULFILLMENT_ERROR,
			Kunaki_Order_Fulfillment::META_FULFILLMENT_FAILED,
			Kunaki_Order_Fulfillment::META_FULFILLMENT_EXHAUSTED,
			Kunaki_Order_Fulfillment::META_FULFILLMENT_LAST_ERROR,
			Kunaki_Order_Fulfillment::META_KUNAKI_STATUS,
		);
		foreach ( $meta_keys as $meta_key ) {
			if ( '' !== (string) $order->get_meta( $meta_key ) ) {
				return true;
			}
		}

		// Durable markers, the record of a send and the submission lock live in
		// wp_options. A send record left by a send that died means the retry
		// cron holds the order: it may be at Kunaki already.
		global $wpdb;
		$order_id = $order->get_id();
		$rows     = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name IN (%s, %s, %s, %s)",
			'_kunaki_submitted_' . $order_id,
			'_kunaki_failed_' . $order_id,
			Kunaki_Order_Fulfillment::SENDING_MARKER_PREFIX . $order_id,
			'_kunaki_lock_' . $order_id
		) );
		if ( $rows > 0 ) {
			return true;
		}

		// A submission that is queued or running.
		return function_exists( 'as_next_scheduled_action' )
			&& (bool) as_next_scheduled_action(
				Kunaki_Order_Fulfillment::SUBMIT_ACTION,
				array( 'order_id' => $order_id ),
				Kunaki_Order_Fulfillment::ACTION_GROUP
			);
	}

	/**
	 * Take the scan lock, so two cron runs can't check the same batch.
	 *
	 * Same single-row pattern as the per-order submission lock.
	 *
	 * @return bool Whether the lock was acquired.
	 */
	private function acquire_lock() {
		global $wpdb;

		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %s",
			self::LOCK,
			(string) time()
		) );

		return (bool) $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			self::LOCK,
			(string) ( time() + 5 * MINUTE_IN_SECONDS )
		) );
	}

	private function release_lock() {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK ) );
	}

	/**
	 * Tell the admin that the scan held orders for them.
	 *
	 * Alerts are off by default, so without this a held order could sit unseen.
	 * The alert, when alerts are on, reports this same count.
	 */
	public function render_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$count = (int) get_option( self::NOTICE_OPTION, 0 );
		if ( $count < 1 ) {
			return;
		}

		echo '<div class="notice notice-warning"><p>';
		echo wp_kses_post( sprintf(
			/* translators: 1: number of orders, 2: URL of the Kunaki Failures page */
			_n(
				'<strong>Kunaki WooCommerce:</strong> %1$d disc order was not sent to Kunaki automatically because the plugin had been inactive. <a href="%2$s">Review it</a>',
				'<strong>Kunaki WooCommerce:</strong> %1$d disc orders were not sent to Kunaki automatically because the plugin had been inactive. <a href="%2$s">Review them</a>',
				$count,
				'kunaki-woocommerce'
			),
			$count,
			esc_url( admin_url( 'admin.php?page=kunaki-failed-orders' ) )
		) );
		echo '</p></div>';
	}

	/**
	 * Stop showing the notice. Called when the Failures page is opened.
	 *
	 * Someone has now seen the held orders, so there is nothing left to tell
	 * listeners about either.
	 */
	public static function clear_notice() {
		delete_option( self::NOTICE_OPTION );
		delete_option( self::UNREPORTED_OPTION );
	}
}
