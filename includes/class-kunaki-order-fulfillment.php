<?php
defined( 'ABSPATH' ) || exit;

class Kunaki_Order_Fulfillment {

	const META_KUNAKI_ORDER_ID      = '_kunaki_order_id';
	const META_KUNAKI_SUBMITTED     = '_kunaki_submitted';
	const META_FULFILLMENT_ERROR     = '_kunaki_fulfillment_error';
	const META_FULFILLMENT_FAILED    = '_kunaki_fulfillment_failed_at';
	const META_FULFILLMENT_ATTEMPTS  = '_kunaki_fulfillment_attempts';
	const META_FULFILLMENT_EXHAUSTED = '_kunaki_fulfillment_exhausted';
	const META_FULFILLMENT_LAST_ERROR = '_kunaki_fulfillment_last_error';
	const META_KUNAKI_STATUS         = '_kunaki_order_status';

	const META_ADDRESS_HASH          = '_kunaki_address_hash';

	/** The Kunaki shipping option chosen at Retry for an order that has none from checkout. */
	const META_CHOSEN_SHIPPING       = '_kunaki_chosen_shipping';

	/** 'yes' once the order's stored message says Retry will use the cheapest option. Never cleared. */
	const META_NEEDS_SHIPPING        = '_kunaki_needs_shipping';

	/** Starts the value of a durable failure marker when the failure was permanent. */
	const PERMANENT_MARKER_PREFIX    = '[kunaki-permanent] ';

	/** The same, for an order that was also flagged META_NEEDS_SHIPPING. */
	const PERMANENT_NEEDS_SHIPPING_MARKER_PREFIX = '[kunaki-permanent-needs-shipping] ';

	/** Follows either prefix above when restoring the order must not raise an alert of its own. */
	const NO_ALERT_MARKER_PREFIX = '[kunaki-no-alert] ';

	// A wp_options row per automatic send, holding when it started. Written just
	// before the Kunaki request and deleted once its result is saved, so one
	// that outlives the send's lock means the send died while it waited for
	// Kunaki. Order data, like the other durable markers: it stops a duplicate.
	const SENDING_MARKER_PREFIX = '_kunaki_sending_';

	// What record_failure() managed to save: the failure on the order itself,
	// only its durable marker (which the retry cron restores), or nothing.
	private const RECORDED_ON_ORDER  = 'order';
	private const RECORDED_AS_BACKUP = 'backup';
	private const NOT_RECORDED       = '';

	// The error code record_failure() is given for a send that failed as the
	// circuit breaker's probe: it uses none of the order's attempts.
	private const PROBE_FAILED = 'kunaki_probe_failed';

	const SUBMIT_ACTION = 'kunaki_wc_submit_order';
	const ACTION_GROUP  = 'kunaki-woocommerce';

	/** How long an order's submission lock lasts. A send killed while holding it blocks others this long. */
	const LOCK_TTL = 5 * MINUTE_IN_SECONDS;

	public function init() {
		add_action( 'woocommerce_order_status_processing', array( $this, 'queue_order_submission' ), 10, 1 );
		add_action( self::SUBMIT_ACTION, array( $this, 'run_queued_submission' ), 10, 1 );
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( $this, 'display_kunaki_order_info' ) );
		add_action( 'kunaki_wc_retry_failed_orders', array( $this, 'retry_failed_orders' ) );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'note_cancelled_after_submission' ), 10, 1 );
		add_action( 'woocommerce_order_status_refunded', array( $this, 'note_cancelled_after_submission' ), 10, 1 );
		add_action( 'woocommerce_order_partially_refunded', array( $this, 'note_partially_refunded_after_submission' ), 10, 1 );
	}

	/**
	 * Queue a background Kunaki submission when an order moves to "processing".
	 *
	 * This hook fires inside checkout and payment-gateway webhooks. Calling the
	 * Kunaki API here (30s timeout) would stall checkout and can make gateways
	 * time out and resend the webhook, so the submission runs via Action
	 * Scheduler instead. Falls back to submitting inline if Action Scheduler
	 * isn't available.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public function queue_order_submission( $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return;
		}

		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			$this->handle_order_processing( $order_id );
			return;
		}

		$args = array( 'order_id' => $order_id );

		// One pending submission per order is enough — handle_order_processing()
		// is idempotent, but there's no point queuing duplicates on repeated
		// status transitions.
		if ( function_exists( 'as_next_scheduled_action' ) && as_next_scheduled_action( self::SUBMIT_ACTION, $args, self::ACTION_GROUP ) ) {
			return;
		}

		as_enqueue_async_action( self::SUBMIT_ACTION, $args, self::ACTION_GROUP );
		Kunaki_Logger::debug( 'Queued Kunaki submission.', array( 'order_id' => $order_id ) );
	}

	/**
	 * Hand queued submissions over to the retry queue before deactivation.
	 *
	 * With the plugin inactive, Action Scheduler would run these jobs with no
	 * callback and discard them, leaving the orders unsent with nothing to show
	 * for it. Recording a failure instead lists them on the Failures page and
	 * lets the retry cron send them after reactivation.
	 */
	public function park_queued_submissions() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		$actions = as_get_scheduled_actions( array(
			'hook'     => self::SUBMIT_ACTION,
			'group'    => self::ACTION_GROUP,
			'status'   => 'pending',
			'per_page' => -1,
		) );

		foreach ( $actions as $action ) {
			try {
				$args  = $action->get_args();
				$order = wc_get_order( absint( $args['order_id'] ?? 0 ) );
				if ( $order && 'processing' === $order->get_status() && 'yes' !== $order->get_meta( self::META_KUNAKI_SUBMITTED ) ) {
					$this->record_failure(
						$order,
						__( 'The Kunaki plugin was deactivated before this order was sent. It is retried if the plugin is active again within a day. After a longer break it waits for you to click Retry.', 'kunaki-woocommerce' ),
						'kunaki_plugin_deactivated'
					);
				}
			} catch ( \Throwable $e ) {
				// Never block deactivation over a single order.
				Kunaki_Logger::error( 'Could not hand over queued submission.', array( 'error' => $e->getMessage() ) );
			}
		}

		// Hook only: passed a group as well, this would only cancel jobs with no args.
		as_unschedule_all_actions( self::SUBMIT_ACTION );
	}

	/**
	 * Record an order that was paid while the plugin was inactive.
	 *
	 * Nothing is sent from here. A recent order that has a Kunaki shipping
	 * choice becomes a retryable failure, which the retry cron sends. Anything
	 * else is held as a permanent failure until someone clicks Retry: an order
	 * that waited too long may have been fulfilled by hand, and an order with
	 * no Kunaki shipping choice needs someone to accept the cheapest option.
	 *
	 * A held order raises no alert of its own. After a long break there can be
	 * many, so the scan that calls this raises one alert for all of them.
	 *
	 * @param WC_Order $order           WooCommerce order with no Kunaki record.
	 * @param bool     $waited_too_long Whether it was paid too long ago to send without a person.
	 * @return string 'sent' if it was handed to the retry cron, 'held' if it waits for a click,
	 *                '' if it has no discs to send (none on it, or all refunded) and was left alone.
	 */
	public function record_missed_order( $order, $waited_too_long ) {
		list( $kunaki_products ) = $this->get_kunaki_products( $order );
		if ( empty( $kunaki_products ) ) {
			return '';
		}

		if ( '' === $this->get_shipping_description( $order ) ) {
			// The message says what Retry will do; the flag records that it has.
			$order->update_meta_data( self::META_NEEDS_SHIPPING, 'yes' );
			$this->record_failure(
				$order,
				__( 'This order was paid while the Kunaki plugin was inactive and has no Kunaki shipping option, so it was not sent automatically. If it has not been fulfilled another way, retry it to send it with the cheapest Kunaki shipping option for its address.', 'kunaki-woocommerce' ),
				'',
				true,
				false
			);
			return 'held';
		}

		if ( $waited_too_long ) {
			$this->record_failure(
				$order,
				__( 'This order was paid while the Kunaki plugin was inactive and had waited more than a day, so it was not sent automatically. If it has not been fulfilled another way, retry it to send it to Kunaki.', 'kunaki-woocommerce' ),
				'',
				true,
				false
			);
			return 'held';
		}

		$this->record_failure(
			$order,
			__( 'This order was paid while the Kunaki plugin was inactive. It will be sent to Kunaki automatically.', 'kunaki-woocommerce' ),
			'kunaki_plugin_deactivated'
		);
		return 'sent';
	}

	/**
	 * Action Scheduler callback: submit a queued order.
	 *
	 * An uncaught exception would leave the order with no failure meta, so the
	 * retry cron would never find it. Record it as a failure instead so it is
	 * retried and visible on the Failures page. Not when the send's record is
	 * still there, or the order is held: the retry cron holds it then, or has.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public function run_queued_submission( $order_id ) {
		// The order may have been cancelled, refunded, or put on hold between
		// queuing and now — only submit orders that are still processing.
		$queued_order = wc_get_order( absint( $order_id ) );
		if ( ! $queued_order || 'processing' !== $queued_order->get_status() ) {
			Kunaki_Logger::info( 'Order no longer processing — skipping queued submission.', array( 'order_id' => $order_id ) );
			return;
		}

		try {
			$this->handle_order_processing( absint( $order_id ) );
		} catch ( \Throwable $e ) {
			Kunaki_Logger::error( 'Queued submission threw.', array( 'order_id' => $order_id, 'error' => $e->getMessage() ) );

			// If it threw after the send was recorded, whether Kunaki got the
			// order is unknown. The record stays, and the next retry cron run
			// holds the order. The lock is released by now, so the cron may
			// already have: a failure recorded here would make the order
			// retrying again, and the cron would send it.
			global $wpdb;
			$sending = $wpdb->get_var( $wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				self::SENDING_MARKER_PREFIX . absint( $order_id )
			) );
			if ( $sending ) {
				Kunaki_Logger::info( 'The send was recorded before it threw. The retry cron holds the order.', array( 'order_id' => $order_id ) );
				return;
			}

			// Read after the record, past the cache: a hold is saved before its
			// record is deleted, so one made since is seen here. A held order is
			// listed already, and waits for a person.
			$order = self::read_order_from_db( absint( $order_id ) );
			if ( $order
				&& 'yes' !== $order->get_meta( self::META_KUNAKI_SUBMITTED )
				&& 'yes' !== $order->get_meta( self::META_FULFILLMENT_EXHAUSTED ) ) {
				$this->record_failure( $order, $e->getMessage() );
			}
		}
	}

	/**
	 * Handle order transition to "processing" status.
	 *
	 * @param int           $order_id   WooCommerce order ID.
	 * @param WC_Order|null $order      WooCommerce order object.
	 * @param bool          $hold_saved Whether the caller is Retry, with the order saved held for this send already.
	 *                                  Then no send record is written (the hold is the record), and a held order
	 *                                  is sent. Any other caller leaves a held order as it is.
	 */
	public function handle_order_processing( $order_id, $order = null, $hold_saved = false ) {
		if ( is_null( $order ) ) {
			$order = wc_get_order( $order_id );
		}

		if ( ! $order ) {
			return;
		}

		// Prevent double-submission.
		if ( 'yes' === $order->get_meta( self::META_KUNAKI_SUBMITTED ) ) {
			Kunaki_Logger::info( 'Already submitted to Kunaki, skipping.', array( 'order_id' => $order_id ) );
			return;
		}

		global $wpdb;

		$lock_option = '_kunaki_lock_' . $order_id;
		if ( ! self::acquire_lock( $order_id ) ) {
			Kunaki_Logger::debug( 'Could not acquire lock, another process is submitting.', array( 'order_id' => $order_id ) );
			return;
		}

		$retain_lock    = false;
		$sending_option = self::SENDING_MARKER_PREFIX . $order_id;
		$sending_marked = false;
		$outcome_saved  = false;

		try {

		// Re-check after acquiring lock in case another process submitted before we locked.
		// Read from the database, not from this process's cache: the retry cron
		// loads its whole batch first, so its copy of this order can predate a
		// Retry that sent it and released the lock.
		$order = self::read_order_from_db( $order_id );
		if ( ! $order || 'yes' === $order->get_meta( self::META_KUNAKI_SUBMITTED ) ) {
			return;
		}

		// Fallback check: durable marker written when save_meta_data() also failed.
		// Under the lock, like the re-check above: a process that sent the order
		// writes it before releasing the lock, so it is there by now if at all.
		$fallback_option = '_kunaki_submitted_' . $order_id;
		$fallback_value  = $wpdb->get_var( $wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
			$fallback_option
		) );
		if ( $fallback_value ) {
			$this->restore_submitted_marker( $order, $fallback_value );
			return;
		}

		// An earlier send left its record: it died while it waited for Kunaki, so
		// it isn't known whether Kunaki has the order. Held, not sent again. Read
		// under the lock: a live sender holds it until it has deleted its record.
		$started = $wpdb->get_var( $wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
			$sending_option
		) );
		if ( $started ) {
			Kunaki_Logger::error( 'An earlier send of this order died while it waited for Kunaki. Holding it.', array( 'order_id' => $order_id, 'started' => $started ) );
			$this->hold_interrupted_send( $order, (int) $started );
			return;
		}

		// Collect Kunaki products from the order.
		list( $kunaki_products, $has_non_kunaki, $refunded_out ) = $this->get_kunaki_products( $order );

		if ( empty( $kunaki_products ) ) {
			Kunaki_Logger::debug( 'No Kunaki products found, skipping.', array( 'order_id' => $order_id ) );
			if ( $refunded_out ) {
				$this->clear_failure_of_refunded_order( $order );
			}
			return;
		}

		// A held order waits for a person, whatever held it: every hold writes
		// this flag. Only Retry sends one, and by then the hold is its own. A
		// status change back to Processing queues the order like any other, and
		// for the holds made because Kunaki may have it already, a send would be
		// the double order the hold is there to stop. Checked here:
		// - after the backup "sent" record and the send record, which send
		//   nothing: an order Kunaki has is still marked sent, or held again;
		// - after the no-products check, so a held order whose discs were all
		//   refunded still leaves the failure lists;
		// - before the shipping check, so an order held for its shipping isn't
		//   failed, and alerted, again on every status change.
		if ( ! $hold_saved && 'yes' === $order->get_meta( self::META_FULFILLMENT_EXHAUSTED ) ) {
			Kunaki_Logger::info( 'Order is held, waiting for a person. Not sent.', array( 'order_id' => $order_id ) );
			try {
				$order->add_order_note(
					__( 'This order was not sent to Kunaki: it is held, waiting for you. Its Kunaki Fulfillment box says why. Retry it there to send it, or, if Kunaki already has it, enter its Kunaki order ID there.', 'kunaki-woocommerce' ),
					false
				);
			} catch ( \Throwable $_ ) {
				// Nothing was sent or changed. The note is best effort.
			}
			return;
		}

		// The shipping option selected at checkout, or the one an admin accepted
		// by clicking Retry. Nothing here ever chooses one.
		$shipping_description = $this->get_shipping_description( $order );

		if ( empty( $shipping_description ) ) {
			Kunaki_Logger::error( 'No Kunaki shipping description found.', array( 'order_id' => $order_id ) );
			// The message says what Retry will do, and the flag records that it
			// has: prepare_for_retry() only chooses shipping for a flagged order.
			$order->update_meta_data( self::META_NEEDS_SHIPPING, 'yes' );
			$this->record_failure(
				$order,
				__( 'No matching Kunaki shipping method found on this order. Retry it to send it with the cheapest Kunaki shipping option for its address.', 'kunaki-woocommerce' ),
				'',
				true
			);
			return;
		}

		// Build shipping address.
		$country_code = $order->get_shipping_country();
		$country_name = Kunaki_API_Client::get_country_name( $country_code );
		if ( '' === $country_name ) {
			$country_name = $country_code;
		}

		// Kunaki only accepts state/province for US and CA.
		$state = in_array( $country_code, array( 'US', 'CA' ), true )
			? $order->get_shipping_state()
			: '';

		$address = array(
			'name'      => trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ),
			'company'   => $order->get_shipping_company(),
			'address_1' => $order->get_shipping_address_1(),
			'address_2' => $order->get_shipping_address_2(),
			'city'      => $order->get_shipping_city(),
			'state'     => $state,
			'postcode'  => $order->get_shipping_postcode(),
			'country'   => $country_name,
		);

		// Bail if credentials are known-bad (e.g. after salt rotation).
		if ( 'yes' === get_option( 'kunaki_wc_decrypt_failed' ) ) {
			Kunaki_Logger::error( 'Credentials invalid — skipping submission.', array( 'order_id' => $order_id ) );
			$this->record_failure(
				$order,
				__( 'Kunaki password could not be decrypted. Please re-enter your password in Kunaki settings.', 'kunaki-woocommerce' ),
				'kunaki_credentials_invalid'
			);
			return;
		}

		// Record that this send started. The lock expires, so if this process
		// dies while it waits for Kunaki, the record is what says so: the next
		// process to meet it holds the order instead of sending it again.
		// Retry's hold, saved before the lock, is its own record.
		if ( ! $hold_saved ) {
			$sending_marked = (bool) $wpdb->query( $wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$sending_option,
				(string) time()
			) );
			if ( ! $sending_marked ) {
				Kunaki_Logger::error( 'Could not record the start of the send. Not sending.', array( 'order_id' => $order_id ) );
				$this->record_failure(
					$order,
					__( 'The start of this send could not be recorded, so the order was not sent. It is retried automatically.', 'kunaki-woocommerce' )
				);
				return;
			}
		}

		// Submit to Kunaki.
		$api    = new Kunaki_API_Client();
		$result = $api->submit_order( $address, $shipping_description, array_values( $kunaki_products ) );

		if ( is_wp_error( $result ) ) {
			Kunaki_Logger::error( 'Kunaki submission failed.', array( 'order_id' => $order_id, 'error' => $result->get_error_message() ) );
			// The circuit breaker's probe, failed: Kunaki is still down. It
			// uses none of this order's attempts, like a send the open circuit
			// turned away. Counted, each retry run of an outage used one of
			// some order's, until every waiting order was held. The failures
			// that tripped the breaker did count, and so does a probe Kunaki
			// answered.
			$error_code = $result->get_error_code();
			if ( $api->last_request_was_probe() && in_array( $error_code, Kunaki_Circuit_Breaker::TRIPPABLE_ERROR_CODES, true ) ) {
				$error_code = self::PROBE_FAILED;
			}
			// Only counted as saved when something was: otherwise the send's
			// record stays, and the next retry cron run holds the order.
			$outcome_saved = self::NOT_RECORDED !== $this->record_failure( $order, $result->get_error_message(), $error_code );
			if ( ! $outcome_saved ) {
				Kunaki_Logger::error( "Kunaki's answer could not be recorded. The send record stays, so the retry cron holds the order.", array( 'order_id' => $order_id ) );
			}
			return;
		}

		// Kunaki answered success, so it has most likely made the order, but
		// there is no ID to look it up by. Sent again, it could be made and
		// billed twice: held instead, like a send that died. The hold deletes
		// the send's record once it is saved; if it isn't, the record stays and
		// the next process to meet it holds the order then.
		if ( '' === $result ) {
			Kunaki_Logger::error( 'Kunaki returned success but no Order ID. Holding it.', array( 'order_id' => $order_id ) );
			$this->hold_send_of_unknown_outcome(
				$order,
				__( "Kunaki answered that it accepted this order but sent no Kunaki order ID, so it is not known whether Kunaki has it. It won't be sent again automatically. Check your Kunaki account. If Kunaki has the order, don't retry: it would be made and billed twice. Enter its Kunaki order ID on the order page instead, and its tracking will sync. If Kunaki doesn't have it, retry.", 'kunaki-woocommerce' )
			);
			return;
		}

		// Kunaki has the order. Its ID goes into the durable marker first, before
		// the order is saved, the way record_kunaki_order_id() does: from here
		// on, a process that dies leaves the ID where every sender looks under
		// the lock, so the order is marked sent from it instead of being sent
		// again. Under the lock no marker is there yet (the check above restores
		// one and returns), so an insert that writes nothing has failed. The
		// saves may still work, so that is only fatal if one of them fails too.
		$marker_written = (bool) $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			$fallback_option,
			$result
		) );

		// Then the ID, on its own, read back. Only then is the order marked
		// sent: saved together, a lost write of the ID left the order marked
		// sent with no ID, which no sender, status sync or Kunaki box looks at
		// again. Checked in the database, not taken from the save: WooCommerce
		// carries on when a write fails without throwing. Tried twice, setting
		// the ID again each time: WooCommerce writes a row whose insert was
		// lost on the next save.
		$order->update_meta_data( '_kunaki_all_items', $has_non_kunaki ? 'no' : 'yes' );
		$order->update_meta_data( Kunaki_Delivery_Estimator::META_SUBMITTED_AT, gmdate( 'c' ) );
		$order->update_meta_data( self::META_ADDRESS_HASH, self::get_address_hash( $order ) );
		$saved_as_sent = false;
		$save_error    = 'The Kunaki order ID was not in the database after saving.';
		$id_saved      = false;
		for ( $try = 0; $try < 2 && ! $id_saved; $try++ ) {
			try {
				$order->update_meta_data( self::META_KUNAKI_ORDER_ID, $result );
				$order->save_meta_data();
				$id_saved = static::saved_as( $order_id, array( self::META_KUNAKI_ORDER_ID => $result ) );
			} catch ( \Throwable $e ) {
				$save_error = $e->getMessage();
			}
		}

		if ( $id_saved ) {
			$order->update_meta_data( self::META_KUNAKI_SUBMITTED, 'yes' );

			// Clear any failure meta from previous attempts.
			$order->delete_meta_data( self::META_FULFILLMENT_ERROR );
			$order->delete_meta_data( self::META_FULFILLMENT_FAILED );
			$order->delete_meta_data( self::META_FULFILLMENT_ATTEMPTS );
			$order->delete_meta_data( self::META_FULFILLMENT_EXHAUSTED );
			$order->delete_meta_data( self::META_FULFILLMENT_LAST_ERROR );

			$sent_as = array( self::META_KUNAKI_SUBMITTED => 'yes', self::META_KUNAKI_ORDER_ID => $result );
			try {
				$order->save();
				if ( ! static::saved_as( $order_id, $sent_as ) ) {
					throw new \RuntimeException( 'The order was saved without being marked sent.' );
				}
				$saved_as_sent = true;
			} catch ( \Throwable $e ) {
				// A listener on the order's save can throw every time. Its meta
				// alone may still save.
				$save_error = $e->getMessage();
				$order->update_meta_data( self::META_KUNAKI_ORDER_ID, $result );
				$order->update_meta_data( self::META_KUNAKI_SUBMITTED, 'yes' );
				try {
					$order->save_meta_data();
					$saved_as_sent = static::saved_as( $order_id, $sent_as );
				} catch ( \Throwable $_ ) {
					// Left to the marker, below.
				}
				if ( $saved_as_sent ) {
					Kunaki_Logger::error( "The order's save failed after Kunaki accepted it. Its meta was saved on its own, so it is marked sent.", array( 'order_id' => $order_id, 'kunaki_order_id' => $result, 'error' => $save_error ) );
				}
			}
		}

		if ( ! $saved_as_sent ) {
			// Not saved as sent. The marker holds Kunaki's ID, and the send's
			// record stays: the next retry cron run finds both under the lock and
			// marks the order sent from the marker, never sending it again. So
			// does the next send, or Retry (whose hold is its record).
			if ( ! $marker_written ) {
				$marker_written = (bool) $wpdb->query( $wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
					$fallback_option,
					$result
				) );
			}
			if ( ! $marker_written ) {
				// Nothing persisted — keep the lock so the order can't be
				// resubmitted until it expires and someone intervenes.
				// Kunaki has the order, and this log is the only place its ID
				// is kept: the order is held as an interrupted send once the
				// lock expires, and the admin looks it up at Kunaki and
				// records it on the order (record_kunaki_order_id()).
				Kunaki_Logger::error( 'CATASTROPHIC — Could not write durable marker. Lock retained.', array( 'order_id' => $order_id, 'kunaki_order_id' => $result ) );
				$retain_lock = true;
				return;
			}
			Kunaki_Logger::error( 'CRITICAL — Kunaki order created but save failed. Its Kunaki order ID is in its durable marker, which marks it sent instead of sending it again: the next retry cron run does, for an automatic send, or the next Retry or status change.', array(
				'order_id'        => $order_id,
				'kunaki_order_id' => $result,
				'error'           => $save_error,
			) );
			return;
		}

		$outcome_saved = true;

		// The order now holds what the marker written above held. A failure's
		// marker from an earlier attempt goes too.
		$wpdb->delete( $wpdb->options, array( 'option_name' => $fallback_option ) );
		$wpdb->delete( $wpdb->options, array( 'option_name' => '_kunaki_failed_' . $order_id ) );

		try {
			$order->add_order_note(
				sprintf(
					/* translators: %s: Kunaki order ID */
					__( 'Order submitted to Kunaki successfully. Kunaki Order ID: %s', 'kunaki-woocommerce' ),
					$result
				),
				false
			);
		} catch ( \Throwable $_ ) {
			// Order is already submitted and meta persisted — note is best effort.
		}

		Kunaki_Logger::info( 'Submitted to Kunaki.', array( 'order_id' => $order_id, 'kunaki_order_id' => $result ) );

		} finally {
			// Kept unless the order was saved as sent or its failure was
			// recorded: the next retry cron run finds it, and marks the order
			// sent from its durable marker if there is one, or holds it. Kept
			// too when something threw in between: whether Kunaki got the
			// order is unknown then.
			if ( $sending_marked && $outcome_saved ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $sending_option ) );
			}
			if ( ! $retain_lock ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $lock_option ) );
			}
		}
	}

	/**
	 * Mark an order sent, from the durable marker its send left.
	 *
	 * A send writes the marker as soon as Kunaki answers with an order ID,
	 * before it saves anything on the order, and deletes it once the order is
	 * saved as sent. A marker still there means the send died or its saves
	 * failed, so the order may have none of what the send saves with the ID:
	 * that is set here too, where the order doesn't have it.
	 *
	 * Called under the order's lock, with the order read under it. The
	 * marker, and the send's record if it is still there, are only deleted
	 * once the order is saved: if it isn't, the next process to take the lock
	 * tries again.
	 *
	 * @param WC_Order $order           WooCommerce order.
	 * @param string   $kunaki_order_id The marker's value: the Kunaki order ID.
	 * @return bool Whether the order is now saved as sent.
	 */
	private function restore_submitted_marker( $order, $kunaki_order_id ) {
		Kunaki_Logger::info( 'Found fallback submitted marker, restoring meta.', array( 'order_id' => $order->get_id(), 'kunaki_order_id' => $kunaki_order_id ) );
		$this->set_what_the_send_saves( $order );
		if ( ! $this->save_as_sent( $order, $kunaki_order_id ) ) {
			return false;
		}
		try {
			$order->add_order_note(
				sprintf(
					/* translators: %s: Kunaki order ID */
					__( 'Order submitted to Kunaki successfully. Kunaki Order ID: %s (recovered from fallback marker)', 'kunaki-woocommerce' ),
					$kunaki_order_id
				),
				false
			);
		} catch ( \Throwable $_ ) {
			// The order is saved as sent. The note is best effort.
		}
		return true;
	}

	/**
	 * Set what a send saves with Kunaki's order ID, for an order marked sent
	 * from its durable marker instead.
	 *
	 * Only the keys the order doesn't have: a send that died part way through
	 * its save may have saved some, and those are its own values. The rest are
	 * as close to the send's as can be known now:
	 * - whether every item is a Kunaki disc, from the order's items now, for
	 *   auto-complete;
	 * - the address hash, from the order's address now, for the warning that
	 *   the address changed after the order was sent;
	 * - when it was sent, from the send's record, which holds the time the
	 *   send started and is only deleted once the order is saved. A Retry
	 *   writes no record, and nothing else on the order says when it sent it,
	 *   so then it is left out, as Record ID leaves it out. The delivery
	 *   estimate skips an order without it.
	 *
	 * They are saved with the Kunaki order ID, in save_as_sent()'s first save.
	 * Not checked: what stops a second send is the ID and "sent".
	 *
	 * @param WC_Order $order WooCommerce order, read under the lock.
	 */
	private function set_what_the_send_saves( $order ) {
		global $wpdb;

		if ( '' === (string) $order->get_meta( '_kunaki_all_items' ) ) {
			list( , $has_non_kunaki ) = $this->get_kunaki_products( $order );
			$order->update_meta_data( '_kunaki_all_items', $has_non_kunaki ? 'no' : 'yes' );
		}
		if ( '' === (string) $order->get_meta( self::META_ADDRESS_HASH ) ) {
			$order->update_meta_data( self::META_ADDRESS_HASH, self::get_address_hash( $order ) );
		}
		if ( '' === (string) $order->get_meta( Kunaki_Delivery_Estimator::META_SUBMITTED_AT ) ) {
			$started = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				self::SENDING_MARKER_PREFIX . $order->get_id()
			) );
			if ( $started > 0 ) {
				$order->update_meta_data( Kunaki_Delivery_Estimator::META_SUBMITTED_AT, gmdate( 'c', $started ) );
			}
		}
	}

	/**
	 * Save an order as sent, under the Kunaki order ID its durable marker holds.
	 *
	 * Called under the order's lock. The ID is saved first, on its own, and
	 * read back from the database. Only then is the order marked sent, and
	 * that save is read back too. An order marked sent without its ID is one
	 * nothing looks at again: no sender, no status sync, and no Kunaki box on
	 * its page, so the ID in its marker would never be read.
	 *
	 * The marker, the send's record if there is one, and a failure's durable
	 * marker if one is left are only deleted once the order is known to be
	 * saved: until then the marker is what stops any sender from sending the
	 * order.
	 *
	 * @param WC_Order $order           WooCommerce order.
	 * @param string   $kunaki_order_id The Kunaki order ID, as the marker has it.
	 * @return bool Whether the order is in the database as sent.
	 */
	private function save_as_sent( $order, $kunaki_order_id ) {
		global $wpdb;
		$order_id = $order->get_id();

		$order->update_meta_data( self::META_KUNAKI_ORDER_ID, $kunaki_order_id );
		try {
			$order->save_meta_data();
			if ( ! static::saved_as( $order_id, array( self::META_KUNAKI_ORDER_ID => $kunaki_order_id ) ) ) {
				throw new \RuntimeException( 'The Kunaki order ID was not in the database after saving.' );
			}
		} catch ( \Throwable $_ ) {
			// Not marked sent, so the order is as it was: held or retrying, with
			// its marker. The next attempt starts here again.
			return false;
		}

		$order->update_meta_data( self::META_KUNAKI_SUBMITTED, 'yes' );
		$order->delete_meta_data( self::META_FULFILLMENT_ERROR );
		$order->delete_meta_data( self::META_FULFILLMENT_FAILED );
		$order->delete_meta_data( self::META_FULFILLMENT_ATTEMPTS );
		$order->delete_meta_data( self::META_FULFILLMENT_EXHAUSTED );
		$order->delete_meta_data( self::META_FULFILLMENT_LAST_ERROR );
		try {
			$order->save();
			if ( ! static::saved_as( $order_id, array( self::META_KUNAKI_SUBMITTED => 'yes', self::META_KUNAKI_ORDER_ID => $kunaki_order_id ) ) ) {
				throw new \RuntimeException( 'The restored order was saved without its Kunaki order ID.' );
			}
		} catch ( \Throwable $_ ) {
			// Still can't save, or the save didn't land — leave the marker for the next attempt.
			return false;
		}
		$wpdb->delete( $wpdb->options, array( 'option_name' => '_kunaki_submitted_' . $order_id ) );
		// The send that wrote the marker may have kept its record: it is sent, so that goes too.
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::SENDING_MARKER_PREFIX . $order_id ) );
		// So does a failure still on record. The retry cron would restore it
		// onto an order that is sent.
		$wpdb->delete( $wpdb->options, array( 'option_name' => '_kunaki_failed_' . $order_id ) );
		return true;
	}

	/**
	 * Record the Kunaki order ID of an order that Kunaki already has.
	 *
	 * For an order whose send failed or was held, when the admin has found it in
	 * their Kunaki account: a send that died, a success answer with no order
	 * ID, a request that timed out after Kunaki took it. Kunaki is asked for
	 * the ID's status first, and nothing is changed unless it answers with one.
	 * The order is then marked sent, so status sync takes it from there and no
	 * sender ever sends it.
	 *
	 * The lock is held from before the order is read until it is saved, the
	 * request to Kunaki included: the retry cron and Retry leave a locked order
	 * alone, so none of them can send it while the ID is being checked.
	 *
	 * The ID goes into the order's durable submitted marker before the order is
	 * saved, the way a send records an order Kunaki accepted and couldn't be
	 * saved. If the save is lost, or this process dies, the marker is what the
	 * next sender finds under the lock: it marks the order sent instead of
	 * sending it.
	 *
	 * Kunaki's status isn't saved. Status sync skips an order whose stored
	 * status is the one Kunaki reports, so an order that has already shipped
	 * would never get its tracking email.
	 *
	 * Any order status is accepted. Requiring "processing" would have an admin
	 * move a held order there first, and that status change sends it.
	 *
	 * @param int    $order_id        WooCommerce order ID.
	 * @param string $kunaki_order_id The Kunaki order ID, as the admin typed it.
	 * @param string $kunaki_status   Set to the status Kunaki reported for the ID, once the order is saved as sent.
	 *                                Empty when Kunaki wasn't asked: the ID was in the order's durable marker already.
	 * @return true|WP_Error True once the order is saved as sent. Otherwise why nothing was recorded.
	 */
	public function record_kunaki_order_id( $order_id, $kunaki_order_id, &$kunaki_status = '' ) {
		$order_id        = absint( $order_id );
		$kunaki_order_id = trim( (string) $kunaki_order_id );
		$kunaki_status   = '';
		$reported        = '';

		// Kunaki's docs show digits. Letters and hyphens too, because nothing
		// else here assumes a format. '0' is turned away: the order's Kunaki
		// box and status sync both read it as no ID at all.
		if ( '0' === $kunaki_order_id || 1 !== preg_match( '/\A[A-Za-z0-9-]{1,64}\z/', $kunaki_order_id ) ) {
			return new \WP_Error(
				'invalid_kunaki_id',
				__( 'Enter the Kunaki order ID as it is shown in your Kunaki account. It can only have letters, digits and hyphens.', 'kunaki-woocommerce' )
			);
		}

		if ( ! self::acquire_lock( $order_id ) ) {
			return new \WP_Error(
				'in_progress',
				// Not only a send: another Record ID request holds the lock too.
				__( 'Another request started work on this order in the last 5 minutes and has not finished: a send to Kunaki, or a Kunaki order ID being checked. Nothing was changed. Reload the page in a few minutes to see where it stands.', 'kunaki-woocommerce' )
			);
		}

		global $wpdb;
		$marker_option = '_kunaki_submitted_' . $order_id;

		try {
			// Read under the lock, past the cache: a send may have ended since
			// the page was loaded.
			$order = self::read_order_from_db( $order_id );
			if ( ! $order ) {
				return new \WP_Error( 'invalid_order', __( 'Order not found.', 'kunaki-woocommerce' ) );
			}

			if ( 'yes' === $order->get_meta( self::META_KUNAKI_SUBMITTED ) ) {
				return new \WP_Error(
					'already_submitted',
					sprintf(
						/* translators: %s: Kunaki order ID */
						__( 'This order is already recorded as sent to Kunaki, with Kunaki order ID %s. Reload the page to see it.', 'kunaki-woocommerce' ),
						(string) $order->get_meta( self::META_KUNAKI_ORDER_ID )
					)
				);
			}

			// A marker that is there already is Kunaki's own answer to a send, or
			// an ID this method confirmed when its save was lost.
			$on_record = (string) $wpdb->get_var( $wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				$marker_option
			) );

			if ( '' !== $on_record && $on_record !== $kunaki_order_id ) {
				// The ID on record wins over the one typed.
				if ( ! $this->restore_submitted_marker( $order, $on_record ) ) {
					return new \WP_Error( 'save_failed', __( 'The order could not be saved. Click Record ID again.', 'kunaki-woocommerce' ) );
				}
				return new \WP_Error(
					'already_submitted',
					sprintf(
						/* translators: %s: Kunaki order ID */
						__( 'This order already had Kunaki order ID %s on record, from a send or from an earlier Record ID. That ID was kept, and the order is now recorded as sent. Reload the page to see it.', 'kunaki-woocommerce' ),
						$on_record
					)
				);
			}

			if ( '' === $on_record ) {
				// Only an order with a failed or held send on record. That leaves
				// out a refund, and an order the plugin has never tried to send.
				if ( ! in_array( self::get_failure_state( $order ), array( 'retrying', 'exhausted' ), true ) ) {
					return new \WP_Error(
						'not_failed',
						__( 'This order has no failed send to Kunaki on record, so there is no Kunaki order ID to record for it.', 'kunaki-woocommerce' )
					);
				}

				// A typing mistake that lands on another order's ID would email that
				// order's tracking code to this order's customer. An order in the
				// trash counts: it can be restored. WooCommerce leaves the trash out
				// unless it is asked for.
				$others = wc_get_orders( array(
					'status'     => array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) ),
					'meta_key'   => self::META_KUNAKI_ORDER_ID,
					'meta_value' => $kunaki_order_id,
					'exclude'    => array( $order_id ),
					'limit'      => 1,
				) );
				// The number of the order that has the ID. Null while none is known to.
				$used_by = empty( $others ) ? null : (string) $others[0]->get_order_number();

				// So does an order Kunaki accepted that couldn't be saved: its ID is
				// only in its durable marker until it is.
				if ( null === $used_by ) {
					$other_marker = (string) $wpdb->get_var( $wpdb->prepare(
						"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name <> %s AND option_value = %s LIMIT 1",
						$wpdb->esc_like( '_kunaki_submitted_' ) . '%',
						$marker_option,
						$kunaki_order_id
					) );
					if ( '' !== $other_marker ) {
						$other_id = (int) substr( $other_marker, strlen( '_kunaki_submitted_' ) );
						$other    = wc_get_order( $other_id );
						// A marker can outlive its order. The ID was still that order's.
						$used_by = $other ? (string) $other->get_order_number() : (string) $other_id;
					}
				}

				if ( null !== $used_by ) {
					return new \WP_Error(
						'id_in_use',
						sprintf(
							/* translators: 1: Kunaki order ID, 2: WooCommerce order number */
							__( 'Kunaki order ID %1$s is already recorded on order #%2$s, so nothing was changed. Check the ID.', 'kunaki-woocommerce' ),
							$kunaki_order_id,
							$used_by
						)
					);
				}

				// Building the client reads the password, and that read is what
				// flags one that can't be decrypted. So the flag is checked after
				// it: nothing is asked with a password Kunaki would turn away.
				$api = new Kunaki_API_Client();
				if ( 'yes' === get_option( 'kunaki_wc_decrypt_failed' ) ) {
					return new \WP_Error(
						'kunaki_credentials_invalid',
						__( 'The Kunaki password could not be decrypted, so Kunaki was not asked about this ID and nothing was changed. Re-enter your password in the Kunaki settings, then record the ID.', 'kunaki-woocommerce' )
					);
				}

				$answer = $api->get_order_status( $kunaki_order_id );

				if ( is_wp_error( $answer ) ) {
					return new \WP_Error(
						'not_confirmed',
						sprintf(
							/* translators: 1: Kunaki order ID, 2: what Kunaki or the request answered */
							__( 'Kunaki did not confirm order ID %1$s, so nothing was changed. The answer was: %2$s', 'kunaki-woocommerce' ),
							$kunaki_order_id,
							$answer->get_error_message()
						)
					);
				}

				// Kunaki names the order it reports on. One that names no status,
				// or another order, hasn't confirmed this ID.
				if ( '' === $answer['status'] || ( '' !== $answer['order_id'] && $answer['order_id'] !== $kunaki_order_id ) ) {
					return new \WP_Error(
						'not_confirmed',
						sprintf(
							/* translators: %s: Kunaki order ID */
							__( 'Kunaki did not confirm order ID %s, so nothing was changed.', 'kunaki-woocommerce' ),
							$kunaki_order_id
						)
					);
				}

				// Kunaki won't make a declined order. Recorded, this one would be
				// put on hold by the next sync, to be moved back and resubmitted.
				if ( 'DECLINED' === $answer['status'] ) {
					return new \WP_Error(
						'declined',
						sprintf(
							/* translators: %s: Kunaki order ID */
							__( 'Kunaki declined its order %s, so it will not be made. Nothing was changed. Retry this order to send it to Kunaki again.', 'kunaki-woocommerce' ),
							$kunaki_order_id
						)
					);
				}

				// Before the order is touched. Read back rather than trusting the
				// insert's count: without the marker, a lost save below would leave
				// an order Kunaki has with nothing to stop it being sent.
				$wpdb->query( $wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
					$marker_option,
					$kunaki_order_id
				) );
				$on_record = (string) $wpdb->get_var( $wpdb->prepare(
					"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
					$marker_option
				) );
				if ( $on_record !== $kunaki_order_id ) {
					return new \WP_Error( 'save_failed', __( 'The order could not be saved. Click Record ID again.', 'kunaki-woocommerce' ) );
				}

				$reported = $answer['status'];
			}

			// What a send writes with the ID, as far as it can be known now. Not
			// when it was sent: that isn't known, and the delivery estimate
			// leaves out an order without it.
			list( , $has_non_kunaki ) = $this->get_kunaki_products( $order );
			$order->update_meta_data( '_kunaki_all_items', $has_non_kunaki ? 'no' : 'yes' );
			$order->update_meta_data( self::META_ADDRESS_HASH, self::get_address_hash( $order ) );

			if ( ! $this->save_as_sent( $order, $kunaki_order_id ) ) {
				// The marker stays. Another click, or the next sender, saves the order from it.
				Kunaki_Logger::error( 'A Kunaki order ID was confirmed but the order could not be saved. Its durable marker is kept.', array( 'order_id' => $order_id, 'kunaki_order_id' => $kunaki_order_id ) );
				return new \WP_Error( 'save_failed', __( 'The order could not be saved. Click Record ID again.', 'kunaki-woocommerce' ) );
			}

			try {
				// The third argument puts the admin's name on the note.
				$order->add_order_note(
					sprintf(
						/* translators: %s: Kunaki order ID */
						__( 'Kunaki order ID %s was entered by hand and confirmed with Kunaki. This order is now recorded as sent to Kunaki.', 'kunaki-woocommerce' ),
						$kunaki_order_id
					),
					false,
					true
				);
			} catch ( \Throwable $_ ) {
				// The order is saved as sent. The note is best effort.
			}

			Kunaki_Logger::info( 'Kunaki order ID recorded by hand.', array( 'order_id' => $order_id, 'kunaki_order_id' => $kunaki_order_id ) );

			$kunaki_status = $reported;
			return true;
		} finally {
			$wpdb->delete( $wpdb->options, array( 'option_name' => '_kunaki_lock_' . $order_id ) );
		}
	}

	/**
	 * Hold an order whose earlier send died while it waited for Kunaki.
	 *
	 * Called under the order's lock, by the next process to find the send's
	 * record. It isn't known whether Kunaki has the order, so it waits for a
	 * person, and the alert says what to check. The record is only deleted once
	 * the hold is saved: if it isn't, the next process to meet it holds the
	 * order again, and alerts then.
	 *
	 * @param WC_Order $order   WooCommerce order.
	 * @param int      $started When the send started (Unix time).
	 */
	private function hold_interrupted_send( $order, $started ) {
		$this->hold_send_of_unknown_outcome(
			$order,
			sprintf(
				/* translators: %s: date and time the send started, in the site's timezone */
				__( "An automatic send of this order to Kunaki started at %s and stopped before Kunaki's answer was recorded, so it is not known whether Kunaki received it. It won't be sent again automatically. Check your Kunaki account. If Kunaki has the order, don't retry: it would be made and billed twice. Enter its Kunaki order ID on the order page instead, and its tracking will sync. If Kunaki doesn't have it, retry.", 'kunaki-woocommerce' ),
				wp_date( 'Y-m-d H:i', $started )
			)
		);
	}

	/**
	 * Hold an order that Kunaki may or may not have, and alert.
	 *
	 * Called under the order's lock: for a send that died while it waited for
	 * Kunaki, and for a success answer that came without an order ID. The
	 * send's record is only deleted once the hold is saved: if it isn't, the
	 * next process to meet the record holds the order again, and alerts then.
	 *
	 * @param WC_Order $order   WooCommerce order.
	 * @param string   $message The order's message: what happened, and what to check.
	 */
	private function hold_send_of_unknown_outcome( $order, $message ) {
		if ( self::RECORDED_ON_ORDER !== $this->record_failure( $order, $message, '', true, false ) ) {
			return;
		}
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::SENDING_MARKER_PREFIX . $order->get_id() ) );
		self::notify_needs_attention( $order->get_id(), 'interrupted_send', $message );
	}

	/**
	 * Load an order from the database, past this process's cache.
	 *
	 * Another process (an admin's Retry, the queued submission) may have saved
	 * the order since this one loaded it. WooCommerce clears the same caches on
	 * every order save: the orders group holds its meta (and, under HPOS, whole
	 * orders), and the post caches hold what legacy storage reads.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return WC_Order|false
	 */
	public static function read_order_from_db( $order_id ) {
		WC_Cache_Helper::invalidate_cache_group( 'orders' );
		clean_post_cache( $order_id );
		return wc_get_order( $order_id );
	}

	/**
	 * Whether the order in the database has these meta values.
	 *
	 * WooCommerce doesn't report a write that $wpdb failed: save() and
	 * save_meta_data() return as if it worked. So a save that must not be
	 * lost is checked here, past the cache. A false "no" is harmless: the
	 * caller keeps its backup record, and the next run restores from it.
	 *
	 * Protected for the unit tests, whose order mocks can't be read back.
	 *
	 * @param int   $order_id WooCommerce order ID.
	 * @param array $expected Meta key => value.
	 * @return bool
	 */
	protected static function saved_as( $order_id, array $expected ) {
		$fresh = self::read_order_from_db( $order_id );
		if ( ! $fresh ) {
			return false;
		}
		foreach ( $expected as $key => $value ) {
			if ( (string) $value !== (string) $fresh->get_meta( $key ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Take the order's submission lock, if no other process holds it.
	 *
	 * A single row in wp_options, with the expiry time as its value. The
	 * caller deletes it when done.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return bool Whether this process now holds the lock.
	 */
	private static function acquire_lock( $order_id ) {
		global $wpdb;
		$lock_option = '_kunaki_lock_' . $order_id;

		// Atomically delete any expired lock (no SELECT-then-DELETE race).
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %s",
			$lock_option,
			(string) time()
		) );

		// Atomic acquire — INSERT IGNORE on a single row, only one process wins.
		return (bool) $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			$lock_option,
			(string) ( time() + self::LOCK_TTL )
		) );
	}

	/**
	 * Whether another process holds the order's submission lock.
	 *
	 * An expired lock doesn't count: handle_order_processing() clears it and
	 * takes the order.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return bool
	 */
	public static function submission_in_progress( $order_id ) {
		global $wpdb;
		$expiry = $wpdb->get_var( $wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
			'_kunaki_lock_' . $order_id
		) );
		return null !== $expiry && (int) $expiry >= time();
	}

	/**
	 * Record a structured failure on the order.
	 *
	 * @param WC_Order $order         WooCommerce order.
	 * @param string   $error_message Human-readable error description.
	 * @param string   $error_code    WP_Error code (used to skip counting circuit-open rejections), or PROBE_FAILED.
	 * @param bool     $permanent     Whether the error is permanent (immediately mark exhausted, skip retry).
	 * @param bool     $alert         Whether a permanent failure raises its own alert. False when the caller reports it another way.
	 * @return string What was saved: RECORDED_ON_ORDER when the order's meta is in the database,
	 *                RECORDED_AS_BACKUP when only the durable marker is (the retry cron restores it),
	 *                NOT_RECORDED when neither is.
	 */
	private function record_failure( $order, $error_message, $error_code = '', $permanent = false, $alert = true ) {
		$skip_increment = $permanent || in_array( $error_code, array( 'kunaki_circuit_open', self::PROBE_FAILED, 'kunaki_credentials_invalid', 'kunaki_plugin_deactivated' ), true );

		$attempts = (int) $order->get_meta( self::META_FULFILLMENT_ATTEMPTS );
		$order->update_meta_data( self::META_FULFILLMENT_FAILED, gmdate( 'c' ) );
		if ( ! $skip_increment ) {
			$attempts++;
			$order->update_meta_data( self::META_FULFILLMENT_ATTEMPTS, $attempts );
		}

		// The failure that uses up the last attempt holds the order now. Left
		// retrying, it would say "Retrying automatically" until the next cron
		// run, up to a whole sync interval, with its alert waiting as long.
		$exhausted = ! $skip_increment && $attempts >= self::max_retries();

		if ( $permanent || $exhausted ) {
			// Permanent failures go straight to "needs attention". The message is
			// kept under LAST_ERROR (not ERROR) so the order stays out of the
			// retry cron's ERROR EXISTS query and can't starve retryable orders.
			$order->update_meta_data( self::META_FULFILLMENT_EXHAUSTED, 'yes' );
			$order->update_meta_data( self::META_FULFILLMENT_LAST_ERROR, $error_message );
			$order->delete_meta_data( self::META_FULFILLMENT_ERROR );
		} else {
			// Retrying automatically, whatever the order was before: a held
			// order whose Retry failed again, for one.
			$order->update_meta_data( self::META_FULFILLMENT_ERROR, $error_message );
			$order->delete_meta_data( self::META_FULFILLMENT_EXHAUSTED );
			$order->delete_meta_data( self::META_FULFILLMENT_LAST_ERROR );
		}
		$saved    = true;
		$recorded = self::RECORDED_ON_ORDER;
		try {
			$order->save_meta_data();
			// Checked by what the retry cron and the Failures page look for: a
			// lost write of that one key hides the order from both.
			$expected = ( $permanent || $exhausted )
				? array( self::META_FULFILLMENT_EXHAUSTED => 'yes', self::META_FULFILLMENT_LAST_ERROR => $error_message )
				: array( self::META_FULFILLMENT_ERROR => $error_message );
			if ( ! static::saved_as( $order->get_id(), $expected ) ) {
				throw new \RuntimeException( 'The failure was not in the database after saving.' );
			}
		} catch ( \Throwable $e ) {
			$saved = false;
			// Durable marker so retry_failed_orders() can still find this order.
			// The prefix keeps a permanent failure permanent when it is restored;
			// without it the order would come back as retryable and be resent.
			// It also carries the "Retry will choose shipping" flag, which was
			// set on the order just before this and lost with the failed save.
			$marker_prefix = '';
			if ( $permanent ) {
				$marker_prefix = 'yes' === $order->get_meta( self::META_NEEDS_SHIPPING )
					? self::PERMANENT_NEEDS_SHIPPING_MARKER_PREFIX
					: self::PERMANENT_MARKER_PREFIX;
				if ( ! $alert ) {
					// Already reported by the caller, so restoring it must not
					// raise the alert that is held back below.
					$marker_prefix .= self::NO_ALERT_MARKER_PREFIX;
				}
			}
			global $wpdb;
			$marker_option = '_kunaki_failed_' . $order->get_id();
			$wpdb->query( $wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$marker_option,
				$marker_prefix . $error_message
			) );
			// Read back rather than trusting the insert's count: a marker an
			// earlier failure left is there too, and the retry cron restores it.
			$marker_found = null !== $wpdb->get_var( $wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				$marker_option
			) );
			$recorded     = $marker_found ? self::RECORDED_AS_BACKUP : self::NOT_RECORDED;
			Kunaki_Logger::error(
				$marker_found ? 'Failed to persist failure meta. Wrote durable failure marker.' : 'Failed to persist failure meta, and the durable failure marker could not be written either.',
				array(
					'order_id' => $order->get_id(),
					'error'    => $e->getMessage(),
				)
			);
		}

		try {
			$order->add_order_note(
				sprintf(
					/* translators: %s: error message */
					__( 'Kunaki fulfillment failed: %s', 'kunaki-woocommerce' ),
					$error_message
				),
				false
			);
		} catch ( \Throwable $_ ) {
			// Note didn't persist — not worth leaking the caller's lock.
		}

		// Only once the exhausted state is saved. If it wasn't, the durable
		// marker brings the order back as retrying, so it isn't out of retries
		// yet: its eventual exhaustion notes and alerts then.
		if ( ! $saved ) {
			return $recorded;
		}
		if ( $exhausted ) {
			$this->note_retries_exhausted( $order );
		}
		if ( $permanent && $alert ) {
			self::notify_needs_attention( $order->get_id(), 'permanent_failure', $error_message );
		} elseif ( $exhausted ) {
			self::notify_needs_attention( $order->get_id(), 'retries_exhausted', $error_message );
		}
		return self::RECORDED_ON_ORDER;
	}

	/**
	 * The most attempts an order gets before it waits for a person.
	 *
	 * @return int
	 */
	private static function max_retries() {
		$max_retries = absint( get_option( 'kunaki_wc_max_retries', 3 ) );
		return $max_retries < 1 ? 3 : $max_retries;
	}

	/**
	 * Note on the order, and in the log, that it has used up its attempts.
	 *
	 * @param WC_Order $order WooCommerce order.
	 */
	private function note_retries_exhausted( $order ) {
		$max_retries = self::max_retries();
		try {
			$order->add_order_note(
				sprintf(
					/* translators: %d: max retry count */
					__( 'Kunaki fulfillment: all %d automatic retries exhausted. Manual intervention required.', 'kunaki-woocommerce' ),
					$max_retries
				),
				false
			);
		} catch ( \Throwable $_ ) {
			// Best effort — log entry below is the fallback.
		}
		Kunaki_Logger::info( 'Max retries exhausted. Requires manual intervention.', array( 'order_id' => $order->get_id(), 'max_retries' => $max_retries ) );
	}

	/**
	 * Tell listeners an order needs a person before it can be fulfilled.
	 *
	 * A listener that throws must not get out: it would stop the retry run or
	 * status sync that found the order, and the orders after it.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $reason   'retries_exhausted', 'permanent_failure', 'declined' or 'interrupted_send'.
	 * @param string $message  The error, or for 'declined' the Kunaki order ID.
	 */
	public static function notify_needs_attention( $order_id, $reason, $message ) {
		try {
			/**
			 * Fires when an order needs a person before it can be fulfilled.
			 *
			 * @param int    $order_id Order ID.
			 * @param string $reason   'retries_exhausted', 'permanent_failure', 'declined' or 'interrupted_send'.
			 * @param string $message  The error, or for 'declined' the Kunaki order ID.
			 */
			do_action( 'kunaki_wc_order_needs_attention', $order_id, $reason, $message );
		} catch ( \Throwable $e ) {
			Kunaki_Logger::error( 'A listener on kunaki_wc_order_needs_attention threw.', array( 'order_id' => $order_id, 'error' => $e->getMessage() ) );
		}
	}

	/**
	 * Retry order submission to Kunaki.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function prepare_for_retry( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new \WP_Error( 'invalid_order', __( 'Order not found.', 'kunaki-woocommerce' ) );
		}

		if ( 'processing' !== $order->get_status() ) {
			return new \WP_Error( 'invalid_status', __( 'Order must be in processing status to retry.', 'kunaki-woocommerce' ) );
		}

		$declined = 'DECLINED' === $order->get_meta( self::META_KUNAKI_STATUS );
		if ( ! $declined && 'yes' === $order->get_meta( self::META_KUNAKI_SUBMITTED ) ) {
			return new \WP_Error( 'already_submitted', __( 'Order already submitted to Kunaki.', 'kunaki-woocommerce' ) );
		}

		// Another process is sending it: a second click, a Retry that was killed
		// within the lock's 5 minutes, or the retry cron. Or a Kunaki order ID is
		// being checked for it (record_kunaki_order_id()), which holds the same
		// lock. Nothing may be written here: the hold below would overwrite the
		// start time of the Retry that may have reached Kunaki, and a copy loaded
		// before it could not clear it.
		if ( self::submission_in_progress( $order_id ) ) {
			return new \WP_Error(
				'in_progress',
				__( 'Another request started work on this order in the last 5 minutes and has not finished: a send to Kunaki, or a Kunaki order ID being checked. Nothing was sent. Reload the page in a few minutes to see where it stands.', 'kunaki-woocommerce' )
			);
		}

		// An order can wait days before this click, and its discs may have been
		// refunded in that time. With none left there is nothing to send: say
		// so, and take it off the failure lists. Before the declined order's
		// details are cleared below, which this must not save.
		list( $kunaki_products, , $refunded_out ) = $this->get_kunaki_products( $order );
		if ( $refunded_out ) {
			$this->clear_failure_of_refunded_order( $order );
			return new \WP_Error(
				'nothing_to_send',
				__( 'Every Kunaki disc on this order has been refunded, so there is nothing to send to Kunaki.', 'kunaki-woocommerce' )
			);
		}

		// No item has a Kunaki Product ID now: the product was deleted, or its ID
		// removed, since the order failed. Sending would return without a result,
		// leaving the hold below saying the Retry was interrupted. Held with the
		// real reason instead. No alert: the admin is reading this answer.
		if ( empty( $kunaki_products ) ) {
			$message = __( 'None of the products on this order has a Kunaki Product ID, so there is nothing to send to Kunaki. Add the Kunaki Product ID to the product, then retry.', 'kunaki-woocommerce' );
			$this->record_failure( $order, $message, '', true, false );
			return new \WP_Error( 'no_kunaki_products', $message );
		}

		// An order with no Kunaki shipping choice, whose stored message has said
		// what Retry will do: this click accepts the cheapest option. It is looked
		// up before anything on the order changes, so a failed lookup leaves the
		// order and its failure record exactly as they were.
		$chosen = null;
		if ( 'yes' === $order->get_meta( self::META_NEEDS_SHIPPING ) && '' === $this->get_shipping_description( $order, false ) ) {
			$chosen = $this->choose_cheapest_shipping( $order, $kunaki_products );
			if ( is_wp_error( $chosen ) ) {
				return $chosen;
			}
			$order->update_meta_data( self::META_CHOSEN_SHIPPING, $chosen['description'] );
		}

		$declined_order_id = '';
		if ( $declined ) {
			// Kunaki declined the previous submission. The admin has moved the
			// order back to processing and explicitly asked to retry, so clear
			// the old Kunaki order and submit a new one. What the declined send
			// saved with its ID goes too: an order marked sent from its backup
			// record keeps a key it finds, as the new send's own.
			$declined_order_id = (string) $order->get_meta( self::META_KUNAKI_ORDER_ID );
			foreach ( array(
				self::META_KUNAKI_ORDER_ID,
				self::META_KUNAKI_SUBMITTED,
				self::META_KUNAKI_STATUS,
				'_kunaki_tracking_type',
				'_kunaki_tracking_id',
				'_kunaki_all_items',
				self::META_ADDRESS_HASH,
				'_kunaki_sync_note_pending',
				Kunaki_Delivery_Estimator::META_SUBMITTED_AT,
				Kunaki_Delivery_Estimator::META_SHIPPED_AT,
			) as $key ) {
				$order->delete_meta_data( $key );
			}
		}

		// Reset the retry budget, so a failure here starts a fresh run of
		// automatic retries. Until this attempt records its result, the order
		// is held with a message saying a Retry was started. If the request
		// dies first (a worker the host kills, a fatal error, a restart), that
		// is what is left: listed on the Failures page, and not sent again
		// automatically, because Kunaki may already have received it. Every
		// recorded result replaces this. Automatic sends record themselves in
		// a _kunaki_sending_ row instead (handle_order_processing()); this hold
		// is Retry's record, so none is written for it.
		$order->update_meta_data( self::META_FULFILLMENT_EXHAUSTED, 'yes' );
		$order->update_meta_data( self::META_FULFILLMENT_LAST_ERROR, sprintf(
			/* translators: %s: date and time the Retry was started, in the site's timezone */
			__( "A Retry of this order was started at %s and has not recorded a result. If that was more than a few minutes ago, the Retry was interrupted and it is not known whether Kunaki received the order. Check your Kunaki account. If Kunaki has the order, don't retry: it would be made and billed twice. Enter its Kunaki order ID on the order page instead, and its tracking will sync. If Kunaki doesn't have it, retry.", 'kunaki-woocommerce' ),
			wp_date( 'Y-m-d H:i' )
		) );
		$order->update_meta_data( self::META_FULFILLMENT_FAILED, gmdate( 'c' ) );
		$order->delete_meta_data( self::META_FULFILLMENT_ERROR );
		$order->delete_meta_data( self::META_FULFILLMENT_ATTEMPTS );
		try {
			$order->save();
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'save_failed', __( 'Failed to reset retry budget.', 'kunaki-woocommerce' ) );
		}

		// Every send writes the order's durable submitted marker before it saves
		// the order, and deletes it once the order is saved as sent. A delete
		// that was lost leaves the declined order's ID there, and the send below
		// would mark the order sent from it instead of sending a new order.
		// Only a marker that holds the declined ID goes: one with another ID is
		// Kunaki's answer to a later send, and is what stops it being sent twice.
		if ( '' !== $declined_order_id ) {
			global $wpdb;
			$wpdb->delete( $wpdb->options, array(
				'option_name'  => '_kunaki_submitted_' . $order_id,
				'option_value' => $declined_order_id,
			) );
		}

		if ( '' !== $declined_order_id ) {
			try {
				$order->add_order_note(
					sprintf(
						/* translators: %s: previous Kunaki order ID */
						__( 'Resubmitting to Kunaki. Previous Kunaki order %s was declined.', 'kunaki-woocommerce' ),
						$declined_order_id
					),
					false
				);
			} catch ( \Throwable $_ ) {
				// Best effort — the resubmission note below carries the new ID.
			}
		}

		if ( null !== $chosen ) {
			try {
				// Escaped: both are as Kunaki sent them, and WooCommerce prints an
				// order note with links and images left in.
				$order->add_order_note(
					sprintf(
						/* translators: 1: shipping option name, 2: delivery time, 3: price */
						__( 'No Kunaki shipping option was chosen for this order at checkout. Sending it with the cheapest Kunaki option for its address: %1$s (%2$s), Kunaki price %3$s.', 'kunaki-woocommerce' ),
						esc_html( $chosen['description'] ),
						esc_html( $chosen['delivery_time'] ),
						number_format( (float) $chosen['price'], 2, '.', '' )
					),
					false
				);
			} catch ( \Throwable $_ ) {
				// Best effort — the choice itself is saved on the order.
			}
		}

		$this->handle_order_processing( $order_id, $order, true );

		// Re-fetch to check result.
		$order = wc_get_order( $order_id );
		if ( $order && 'yes' === $order->get_meta( self::META_KUNAKI_SUBMITTED ) ) {
			return true;
		}

		// A permanent failure keeps its message under LAST_ERROR, not ERROR.
		return new \WP_Error(
			'retry_failed',
			$order ? self::get_failure_message( $order ) : __( 'Retry failed.', 'kunaki-woocommerce' )
		);
	}

	/**
	 * Restore failure meta for orders whose save_meta_data() failed in record_failure().
	 *
	 * These orders have a durable `_kunaki_failed_{order_id}` marker in wp_options
	 * but no META_FULFILLMENT_ERROR on the order itself.
	 */
	private function recover_orphaned_failures() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( '_kunaki_failed_' ) . '%'
		) );

		if ( empty( $rows ) ) {
			return;
		}

		foreach ( $rows as $row ) {
			$order_id = (int) str_replace( '_kunaki_failed_', '', $row->option_name );
			$order    = wc_get_order( $order_id );
			if ( ! $order ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $row->option_name ) );
				continue;
			}

			$message        = (string) $row->option_value;
			$needs_shipping = 0 === strpos( $message, self::PERMANENT_NEEDS_SHIPPING_MARKER_PREFIX );
			$permanent      = $needs_shipping || 0 === strpos( $message, self::PERMANENT_MARKER_PREFIX );
			$alert          = true;

			if ( $permanent ) {
				// Restore it as it was recorded: waiting for a person. Restored as
				// a retryable failure, the retry cron would send it.
				$message = substr( $message, strlen( $needs_shipping ? self::PERMANENT_NEEDS_SHIPPING_MARKER_PREFIX : self::PERMANENT_MARKER_PREFIX ) );
				if ( 0 === strpos( $message, self::NO_ALERT_MARKER_PREFIX ) ) {
					// Held by the catch-up scan, which has reported it already.
					$alert   = false;
					$message = substr( $message, strlen( self::NO_ALERT_MARKER_PREFIX ) );
				}
				$order->update_meta_data( self::META_FULFILLMENT_EXHAUSTED, 'yes' );
				$order->update_meta_data( self::META_FULFILLMENT_LAST_ERROR, $message );
				$order->delete_meta_data( self::META_FULFILLMENT_ERROR );
				$order->update_meta_data( self::META_FULFILLMENT_FAILED, gmdate( 'c' ) );
				if ( $needs_shipping ) {
					// The message says Retry will choose shipping. Without the
					// flag, the first Retry would only repeat that promise.
					$order->update_meta_data( self::META_NEEDS_SHIPPING, 'yes' );
				}
			} else {
				// Restored as retrying, the way record_failure() meant to save it.
				// Its save failed, so a hold the order had (a Retry's, for one) is
				// still there: clear it, or the retry cron would skip the order.
				$order->update_meta_data( self::META_FULFILLMENT_ERROR, $message );
				$order->delete_meta_data( self::META_FULFILLMENT_EXHAUSTED );
				$order->delete_meta_data( self::META_FULFILLMENT_LAST_ERROR );
				$order->update_meta_data( self::META_FULFILLMENT_FAILED, gmdate( 'c' ) );
				$attempts = (int) $order->get_meta( self::META_FULFILLMENT_ATTEMPTS );
				$order->update_meta_data( self::META_FULFILLMENT_ATTEMPTS, max( $attempts, 1 ) );
			}
			$expected = $permanent
				? array( self::META_FULFILLMENT_EXHAUSTED => 'yes', self::META_FULFILLMENT_LAST_ERROR => $message )
				: array( self::META_FULFILLMENT_ERROR => $message );
			try {
				$order->save_meta_data();
				if ( ! static::saved_as( $order_id, $expected ) ) {
					throw new \RuntimeException( 'The restored failure was not in the database after saving.' );
				}
			} catch ( \Throwable $_ ) {
				// Still can't save, or the save didn't land — leave the marker for the next run.
				continue;
			}
			$wpdb->delete( $wpdb->options, array( 'option_name' => $row->option_name ) );
			Kunaki_Logger::info( 'Recovered orphaned failure marker.', array( 'order_id' => $order_id, 'permanent' => $permanent ) );

			// record_failure() held the alert back because the save had failed.
			if ( $permanent && $alert ) {
				self::notify_needs_attention( $order_id, 'permanent_failure', $message );
			}
		}
	}

	/**
	 * Hold the orders whose automatic send died while it waited for Kunaki.
	 *
	 * Their send record outlived the send. The batch below would reach only the
	 * retrying ones, and handle_order_processing() holds those too when it
	 * meets the record; a new order with no failure meta would never be looked
	 * at again. So every record is checked here, whatever the order's status:
	 * one that isn't processing is held as well, so it says what happened if
	 * it is reopened (the alert only reports processing orders).
	 *
	 * This never sends. It takes the order's lock itself instead of calling
	 * handle_order_processing(): a sender that finished between the read below
	 * and the lock would leave a retrying order that the call would then send,
	 * outside the backoff and the circuit breaker.
	 */
	private function recover_interrupted_sends() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( self::SENDING_MARKER_PREFIX ) . '%'
		) );

		if ( empty( $rows ) ) {
			return;
		}

		foreach ( $rows as $row ) {
			$order_id = (int) substr( $row->option_name, strlen( self::SENDING_MARKER_PREFIX ) );
			if ( ! wc_get_order( $order_id ) ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $row->option_name ) );
				continue;
			}

			// A live sender holds the lock until it has deleted its record.
			if ( ! self::acquire_lock( $order_id ) ) {
				continue;
			}

			try {
				// Both read again under the lock: the send may have ended since.
				$started = $wpdb->get_var( $wpdb->prepare(
					"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
					$row->option_name
				) );
				$order   = self::read_order_from_db( $order_id );
				if ( ! $started || ! $order ) {
					continue;
				}
				if ( 'yes' === $order->get_meta( self::META_KUNAKI_SUBMITTED ) ) {
					$wpdb->delete( $wpdb->options, array( 'option_name' => $row->option_name ) );
					continue;
				}
				// Kunaki accepted the order and its durable marker was written,
				// but the record wasn't deleted after it. Sent, not held: the
				// marker has its Kunaki ID. If the order can't be saved, both
				// rows stay, and the next run or send restores it.
				$kunaki_order_id = $wpdb->get_var( $wpdb->prepare(
					"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
					'_kunaki_submitted_' . $order_id
				) );
				if ( $kunaki_order_id ) {
					$this->restore_submitted_marker( $order, $kunaki_order_id );
					continue;
				}
				Kunaki_Logger::error( 'A send of this order died while it waited for Kunaki. Holding it.', array( 'order_id' => $order_id, 'started' => $started ) );
				$this->hold_interrupted_send( $order, (int) $started );
			} catch ( \Throwable $e ) {
				Kunaki_Logger::error( 'Could not hold an order whose send died.', array( 'order_id' => $order_id, 'error' => $e->getMessage() ) );
			} finally {
				$wpdb->delete( $wpdb->options, array( 'option_name' => '_kunaki_lock_' . $order_id ) );
			}
		}
	}

	/**
	 * Cron handler: retry orders that failed submission and haven't exceeded max retries.
	 */
	public function retry_failed_orders() {
		$max_retries = self::max_retries();

		Kunaki_Logger::info( 'Starting failed order retry.', array( 'max_retries' => $max_retries ) );

		// Recover any orders orphaned by a save_meta_data() failure in record_failure().
		$this->recover_orphaned_failures();

		// Hold orders whose send died while it waited for Kunaki. Before the
		// credentials check: it asks Kunaki nothing.
		$this->recover_interrupted_sends();

		// Bail if credentials are known-bad — retrying would just burn time.
		if ( 'yes' === get_option( 'kunaki_wc_decrypt_failed' ) ) {
			Kunaki_Logger::info( 'Credentials invalid — skipping retry batch.' );
			return;
		}

		$orders = wc_get_orders( array(
			'status'       => array( 'processing' ),
			'meta_key'     => self::META_FULFILLMENT_ERROR,
			'meta_compare' => 'EXISTS',
			'limit'   => 50,
			'orderby' => 'date',
			'order'   => 'ASC',
		) );

		// Filter in PHP — HPOS NOT EXISTS meta queries can return false positives.
		// The status is checked again for the fresh copy below: the order may
		// have been cancelled since the batch loaded.
		$needs_retry = function ( $order ) {
			return 'processing' === $order->get_status()
				&& 'yes' !== $order->get_meta( self::META_KUNAKI_SUBMITTED )
				&& 'yes' !== $order->get_meta( self::META_FULFILLMENT_EXHAUSTED );
		};
		$orders = array_filter( $orders, $needs_retry );

		if ( empty( $orders ) ) {
			Kunaki_Logger::debug( 'No failed orders to retry.' );
			return;
		}

		$retried = 0;
		$cb      = new Kunaki_Circuit_Breaker();

		// Not 0 if the plugin last came back from a day or more inactive.
		$long_gap_ended_at = Kunaki_Catch_Up::long_gap_ended_at();

		foreach ( $orders as $order ) {
			// Decide on the order as it is now. Each order before it can take a
			// Kunaki request, and in that time an admin's Retry can send this one
			// or reset its retries; the copy loaded with the batch would then
			// mark a sent order as needing attention.
			$order = self::read_order_from_db( $order->get_id() );
			if ( ! $order || ! $needs_retry( $order ) ) {
				continue;
			}

			// Another process is sending it right now (a queued submission, say),
			// and its result isn't saved yet. A Retry's own hold already keeps
			// the order out above. Next run decides on what the send left.
			if ( self::submission_in_progress( $order->get_id() ) ) {
				continue;
			}

			$attempts = (int) $order->get_meta( self::META_FULFILLMENT_ATTEMPTS );
			if ( $attempts >= $max_retries ) {
				// record_failure() holds an order on the failure that uses its last
				// attempt. This is for one it couldn't: the max attempts setting was
				// lowered, the order was restored from its durable marker, or it was
				// left retrying by version 1.5.1 or older.
				//
				// Move the message to LAST_ERROR so the admin can still see it,
				// while the order drops out of the ERROR EXISTS retry query.
				$last_error = (string) $order->get_meta( self::META_FULFILLMENT_ERROR );
				$order->update_meta_data( self::META_FULFILLMENT_EXHAUSTED, 'yes' );
				$order->update_meta_data( self::META_FULFILLMENT_LAST_ERROR, $last_error );
				$order->delete_meta_data( self::META_FULFILLMENT_ERROR );
				$saved = true;
				try {
					$order->save();
				} catch ( \Throwable $_ ) {
					// Will be caught again next cron run, which alerts then.
					$saved = false;
				}
				$this->note_retries_exhausted( $order );
				if ( $saved ) {
					self::notify_needs_attention( $order->get_id(), 'retries_exhausted', $last_error );
				}
				continue;
			}

			// This order was already waiting when the plugin went inactive, and
			// the plugin stayed inactive for a day or more with nothing retrying
			// it. It may have been fulfilled by hand in that time, like a missed
			// order that old, so it waits for a click. Checked here, where the
			// order would otherwise be sent, so nothing can send it first.
			//
			// Strictly before the reactivation. A failure recorded in that very
			// second can only be one from after it: the catch-up scan handing
			// over a missed order for sending, when the cron runs straight away.
			if ( $long_gap_ended_at > 0 ) {
				$last_failed_at = strtotime( (string) $order->get_meta( self::META_FULFILLMENT_FAILED ) );
				if ( $last_failed_at && $last_failed_at < $long_gap_ended_at ) {
					$this->record_failure(
						$order,
						__( 'This order was waiting to be sent when the Kunaki plugin was deactivated, and the plugin stayed inactive for a day or more, so it was not sent automatically. If it has not been fulfilled another way, retry it to send it to Kunaki.', 'kunaki-woocommerce' ),
						'',
						true,
						false
					);
					// In the wp-admin notice, and in the one alert for this tick.
					Kunaki_Catch_Up::count_held_order();
					Kunaki_Logger::info( 'Held an order that waited while the plugin was inactive.', array( 'order_id' => $order->get_id() ) );
					continue;
				}
			}

			if ( ! $cb->allows_request() ) {
				Kunaki_Logger::info( 'Circuit breaker is open — stopping retry batch.' );
				break;
			}

			// Linear backoff: wait $attempts * 15 minutes since the last failure.
			$failed_at = $order->get_meta( self::META_FULFILLMENT_FAILED );
			if ( $failed_at ) {
				$elapsed = time() - strtotime( $failed_at );
				$backoff = $attempts * 15 * MINUTE_IN_SECONDS;
				if ( $elapsed < $backoff ) {
					continue;
				}
			}

			$order_id = $order->get_id();
			Kunaki_Logger::info( 'Retrying submission.', array( 'order_id' => $order_id, 'attempt' => $attempts, 'max_retries' => $max_retries ) );

			try {
				$this->handle_order_processing( $order_id, $order );
			} catch ( \Throwable $e ) {
				Kunaki_Logger::error( 'Retry failed.', array( 'order_id' => $order_id, 'error' => $e->getMessage() ) );
			}

			$retried++;
		}

		Kunaki_Logger::info( 'Retry complete.', array( 'orders_retried' => $retried ) );
	}

	/**
	 * Extract the Kunaki shipping description from the WooCommerce order.
	 *
	 * The option the customer chose at checkout wins. An order without one
	 * (placed while the plugin was inactive, or created by hand) can carry a
	 * choice an admin accepted by clicking Retry.
	 *
	 * @param WC_Order $order          WooCommerce order.
	 * @param bool     $include_chosen Whether a choice stored at Retry counts.
	 * @return string Shipping description or empty string.
	 */
	private function get_shipping_description( $order, $include_chosen = true ) {
		foreach ( $order->get_shipping_methods() as $shipping_item ) {
			if ( 'kunaki_shipping' === $shipping_item->get_method_id() ) {
				$description = $shipping_item->get_meta( 'kunaki_shipping_description' );
				if ( ! empty( $description ) ) {
					return $description;
				}
			}
		}

		return $include_chosen ? (string) $order->get_meta( self::META_CHOSEN_SHIPPING ) : '';
	}

	/**
	 * Collect the Kunaki products on an order, with quantities summed per Kunaki ID.
	 *
	 * Refunded quantities are left out. Kunaki manufactures and bills whatever
	 * it is sent, and an order can wait days between payment and submission
	 * (a failure, or the plugin being inactive), which is when discs get
	 * refunded. A refund that only lowers a line's amount, with no quantity,
	 * does not change what is sent.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return array The products keyed by Kunaki ID, then whether the order has
	 *               other items too, then whether it has Kunaki items of which
	 *               every one has been refunded.
	 */
	private function get_kunaki_products( $order ) {
		$kunaki_products = array();
		$has_non_kunaki  = false;
		$has_kunaki_item = false;

		foreach ( $order->get_items() as $item ) {
			$kunaki_id = Kunaki_Product_Meta::get_kunaki_id_for_item( $item->get_product_id(), $item->get_variation_id() );

			if ( empty( $kunaki_id ) ) {
				$has_non_kunaki = true;
				continue;
			}

			$has_kunaki_item = true;

			// WooCommerce gives the refunded quantity of a line as a negative number.
			$quantity = (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item( $item->get_id() );
			if ( $quantity < 1 ) {
				continue;
			}

			if ( isset( $kunaki_products[ $kunaki_id ] ) ) {
				$kunaki_products[ $kunaki_id ]['quantity'] += $quantity;
			} else {
				$kunaki_products[ $kunaki_id ] = array(
					'product_id' => $kunaki_id,
					'quantity'   => $quantity,
				);
			}
		}

		return array( $kunaki_products, $has_non_kunaki, $has_kunaki_item && empty( $kunaki_products ) );
	}

	/**
	 * Take an order whose discs have all been refunded off the failure lists.
	 *
	 * Nothing will ever be sent for it. Left as it was, it would stay under
	 * "Retrying automatically" for good: each retry would find nothing to send
	 * and leave the record alone.
	 *
	 * @param WC_Order $order WooCommerce order with no discs left to send.
	 */
	private function clear_failure_of_refunded_order( $order ) {
		$had_record = false;
		foreach ( array(
			self::META_FULFILLMENT_ERROR,
			self::META_FULFILLMENT_FAILED,
			self::META_FULFILLMENT_ATTEMPTS,
			self::META_FULFILLMENT_EXHAUSTED,
			self::META_FULFILLMENT_LAST_ERROR,
		) as $key ) {
			if ( '' !== (string) $order->get_meta( $key ) ) {
				$had_record = true;
				$order->delete_meta_data( $key );
			}
		}

		if ( ! $had_record ) {
			return;
		}

		try {
			$order->save_meta_data();
		} catch ( \Throwable $e ) {
			// Still listed. The next retry or click tries again.
			Kunaki_Logger::error( 'Could not clear the failure record of a refunded order.', array( 'order_id' => $order->get_id(), 'error' => $e->getMessage() ) );
			return;
		}

		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => '_kunaki_failed_' . $order->get_id() ) );

		try {
			$order->add_order_note(
				__( 'Every Kunaki disc on this order has been refunded, so nothing will be sent to Kunaki.', 'kunaki-woocommerce' ),
				false
			);
		} catch ( \Throwable $_ ) {
			// Best effort. The record itself is cleared.
		}
	}

	/**
	 * Ask Kunaki for the shipping options for an order and pick the cheapest.
	 *
	 * Only prepare_for_retry() calls this: choosing shipping needs a person's
	 * click, because the order is manufactured and billed with whatever is sent.
	 *
	 * @param WC_Order $order           WooCommerce order.
	 * @param array    $kunaki_products Products from get_kunaki_products().
	 * @return array|WP_Error The option (description, delivery_time, price), or why none could be chosen.
	 */
	private function choose_cheapest_shipping( $order, array $kunaki_products ) {
		$country_code = (string) $order->get_shipping_country();
		if ( ! Kunaki_API_Client::is_supported_country( $country_code ) ) {
			return new \WP_Error(
				'kunaki_no_shipping_options',
				// Not "Kunaki doesn't ship there": the store may have taken the
				// country off with the kunaki_wc_supported_countries filter.
				__( "Discs can't be shipped to this order's country, so it can't be sent to Kunaki.", 'kunaki-woocommerce' )
			);
		}

		$country = Kunaki_API_Client::get_country_name( $country_code );
		if ( '' === $country ) {
			$country = $country_code;
		}

		// Kunaki only accepts state/province for US and CA.
		$state = in_array( $country_code, array( 'US', 'CA' ), true )
			? (string) $order->get_shipping_state()
			: '';

		$api     = new Kunaki_API_Client();
		$options = $api->get_shipping_options( $country, $state, (string) $order->get_shipping_postcode(), array_values( $kunaki_products ) );

		if ( is_wp_error( $options ) ) {
			return $options;
		}

		$cheapest = null;
		foreach ( $options as $option ) {
			if ( '' === (string) $option['description'] ) {
				continue;
			}
			// Strictly cheaper, so the first of two equal prices is kept.
			if ( null === $cheapest || $option['price'] < $cheapest['price'] ) {
				$cheapest = $option;
			}
		}

		if ( null === $cheapest ) {
			return new \WP_Error(
				'kunaki_no_shipping_options',
				__( "Kunaki returned no shipping options for this order's address. Check the address, then retry.", 'kunaki-woocommerce' )
			);
		}

		return $cheapest;
	}

	/**
	 * Fingerprint of the shipping address, stored at submission so later edits
	 * can be detected (Kunaki keeps the address it was sent).
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return string
	 */
	public static function get_address_hash( $order ) {
		return md5( (string) wp_json_encode( array(
			$order->get_shipping_first_name(),
			$order->get_shipping_last_name(),
			$order->get_shipping_company(),
			$order->get_shipping_address_1(),
			$order->get_shipping_address_2(),
			$order->get_shipping_city(),
			$order->get_shipping_state(),
			$order->get_shipping_postcode(),
			$order->get_shipping_country(),
		) ) );
	}

	/**
	 * Whether Kunaki may still manufacture/ship this order, so admin changes
	 * in WooCommerce (cancel, refund, address edit) need to be made at Kunaki too.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return bool
	 */
	private static function is_pending_at_kunaki( $order ) {
		return 'yes' === $order->get_meta( self::META_KUNAKI_SUBMITTED )
			&& ! in_array( $order->get_meta( self::META_KUNAKI_STATUS ), array( 'SHIPPED', 'DECLINED' ), true );
	}

	/**
	 * Add an admin note when an order already sent to Kunaki is cancelled or refunded.
	 *
	 * Kunaki's API has no cancel call, so the admin must cancel it with Kunaki.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public function note_cancelled_after_submission( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::is_pending_at_kunaki( $order ) ) {
			return;
		}
		$order->add_order_note( sprintf(
			/* translators: %s: Kunaki order ID */
			__( 'Warning: this order was already sent to Kunaki (Kunaki Order ID %s). Kunaki will still manufacture, ship, and bill it unless you cancel it with Kunaki directly.', 'kunaki-woocommerce' ),
			$order->get_meta( self::META_KUNAKI_ORDER_ID )
		), false );
	}

	/**
	 * Add an admin note when an order already sent to Kunaki is partially refunded.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public function note_partially_refunded_after_submission( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::is_pending_at_kunaki( $order ) ) {
			return;
		}
		$order->add_order_note( sprintf(
			/* translators: %s: Kunaki order ID */
			__( 'Note: this order was already sent to Kunaki (Kunaki Order ID %s). The refund does not change what Kunaki ships — adjust the order with Kunaki directly if needed.', 'kunaki-woocommerce' ),
			$order->get_meta( self::META_KUNAKI_ORDER_ID )
		), false );
	}

	/**
	 * Classify an order's Kunaki failure state for admin display.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return string|null 'declined', 'exhausted', 'retrying', or null if not failed.
	 */
	public static function get_failure_state( $order ) {
		if ( 'DECLINED' === $order->get_meta( self::META_KUNAKI_STATUS ) ) {
			return 'declined';
		}
		if ( 'yes' === $order->get_meta( self::META_KUNAKI_SUBMITTED ) ) {
			return null;
		}
		if ( 'yes' === $order->get_meta( self::META_FULFILLMENT_EXHAUSTED ) ) {
			return 'exhausted';
		}
		if ( '' !== (string) $order->get_meta( self::META_FULFILLMENT_ERROR ) ) {
			return 'retrying';
		}
		return null;
	}

	/**
	 * Get the most relevant failure message for an order.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return string
	 */
	public static function get_failure_message( $order ) {
		$error = (string) $order->get_meta( self::META_FULFILLMENT_ERROR );
		if ( '' === $error ) {
			$error = (string) $order->get_meta( self::META_FULFILLMENT_LAST_ERROR );
		}
		return $error;
	}

	/**
	 * Render the Retry button (or guidance when the order isn't retryable yet).
	 *
	 * @param WC_Order $order    WooCommerce order.
	 * @param string   $label    Button label.
	 */
	public static function render_retry_control( $order, $label ) {
		if ( 'processing' !== $order->get_status() ) {
			if ( 'on-hold' === $order->get_status() && 'DECLINED' === $order->get_meta( self::META_KUNAKI_STATUS ) ) {
				echo '<p class="description">' . esc_html__( 'Change the order status to Processing to resubmit it to Kunaki.', 'kunaki-woocommerce' ) . '</p>';
			}
			return;
		}
		echo '<button type="button" class="button kunaki-retry-button" data-order-id="'
			. esc_attr( (string) $order->get_id() ) . '">'
			. esc_html( $label ) . '</button>';
		echo ' <span class="kunaki-retry-spinner spinner"></span>';
		echo '<span class="kunaki-retry-result"></span>';
	}

	/**
	 * Display Kunaki order info on the admin order edit page.
	 *
	 * @param WC_Order $order WooCommerce order.
	 */
	public function display_kunaki_order_info( $order ) {
		$kunaki_order_id = $order->get_meta( self::META_KUNAKI_ORDER_ID );
		$failure_state   = self::get_failure_state( $order );

		if ( empty( $kunaki_order_id ) && null === $failure_state ) {
			return;
		}

		echo '<div class="kunaki-order-info">';
		echo '<h3>' . esc_html__( 'Kunaki Fulfillment', 'kunaki-woocommerce' ) . '</h3>';

		if ( ! empty( $kunaki_order_id ) ) {
			echo '<p><strong>' . esc_html__( 'Kunaki Order ID:', 'kunaki-woocommerce' ) . '</strong> ' . esc_html( $kunaki_order_id ) . '</p>';

			$status = $order->get_meta( self::META_KUNAKI_STATUS );
			if ( ! empty( $status ) ) {
				echo '<p><strong>' . esc_html__( 'Kunaki Status:', 'kunaki-woocommerce' ) . '</strong> ' . esc_html( $status ) . '</p>';
				if ( 'PENDING' === $status ) {
					echo '<p class="description">' . wp_kses_post( sprintf(
						/* translators: %s: Kunaki billing URL */
						__( 'Order may be awaiting payment. <a href="%s" target="_blank">Check Kunaki billing</a>.', 'kunaki-woocommerce' ),
						'https://kunaki.com/accounting/XMLBilling.ASP'
					) ) . '</p>';
				}
			}

			$tracking_id   = $order->get_meta( '_kunaki_tracking_id' );
			$tracking_type = $order->get_meta( '_kunaki_tracking_type' );
			if ( ! empty( $tracking_id ) && 'NA' !== $tracking_id ) {
				echo '<p><strong>' . esc_html__( 'Tracking:', 'kunaki-woocommerce' ) . '</strong> ';
				// Kunaki may name no carrier, or say 'NA' for none.
				if ( '' !== $tracking_type && 'NA' !== $tracking_type ) {
					echo esc_html( $tracking_type ) . ' &ndash; ';
				}
				echo esc_html( $tracking_id );
				echo '</p>';
			}

			if ( self::is_pending_at_kunaki( $order ) ) {
				// Status sync only polls processing orders, so this order's Kunaki
				// status is never refreshed after cancellation. Word the warning so
				// it stays true after the admin cancels it with Kunaki.
				if ( in_array( $order->get_status(), array( 'cancelled', 'refunded' ), true ) ) {
					echo '<p class="kunaki-error">' . esc_html__( 'This order was cancelled or refunded in WooCommerce after it was sent to Kunaki. Unless it was also cancelled with Kunaki directly, Kunaki will still manufacture and ship it.', 'kunaki-woocommerce' ) . '</p>';
				}
				$sent_hash = (string) $order->get_meta( self::META_ADDRESS_HASH );
				if ( '' !== $sent_hash && self::get_address_hash( $order ) !== $sent_hash ) {
					echo '<p class="kunaki-error">' . esc_html__( 'The shipping address was changed after this order was sent to Kunaki. Kunaki will ship to the original address unless you update it with Kunaki directly.', 'kunaki-woocommerce' ) . '</p>';
				}
			}

			if ( 'declined' === $failure_state ) {
				echo '<p class="kunaki-error">' . esc_html__( 'Kunaki declined this order. Retrying creates a new Kunaki order.', 'kunaki-woocommerce' ) . '</p>';
				self::render_retry_control( $order, __( 'Resubmit to Kunaki', 'kunaki-woocommerce' ) );
			}
		} else {
			$error     = self::get_failure_message( $order );
			$attempts  = (int) $order->get_meta( self::META_FULFILLMENT_ATTEMPTS );
			$failed_at = $order->get_meta( self::META_FULFILLMENT_FAILED );

			$status_label = 'exhausted' === $failure_state
				? __( 'Failed — automatic retries stopped, manual retry required', 'kunaki-woocommerce' )
				: __( 'Failed — will retry automatically', 'kunaki-woocommerce' );

			echo '<p class="kunaki-error"><strong>' . esc_html__( 'Status:', 'kunaki-woocommerce' ) . '</strong> '
				. esc_html( $status_label ) . '</p>';
			if ( '' !== $error ) {
				echo '<p><strong>' . esc_html__( 'Error:', 'kunaki-woocommerce' ) . '</strong> '
					. esc_html( $error ) . '</p>';
			}
			echo '<p><strong>' . esc_html__( 'Attempts:', 'kunaki-woocommerce' ) . '</strong> '
				. esc_html( (string) $attempts ) . '</p>';
			if ( $failed_at ) {
				echo '<p><strong>' . esc_html__( 'Last attempt:', 'kunaki-woocommerce' ) . '</strong> '
					. esc_html( $failed_at ) . '</p>';
			}
			self::render_retry_control( $order, __( 'Retry Submission', 'kunaki-woocommerce' ) );
			if ( in_array( $failure_state, array( 'retrying', 'exhausted' ), true ) ) {
				self::render_record_control( $order );
			}
		}

		echo '</div>';
	}

	/**
	 * Render the field for the Kunaki order ID of an order Kunaki already has.
	 *
	 * Shown whatever the order's status: see record_kunaki_order_id(). The
	 * field has no name, so it is never posted with the order's own form, and
	 * the button is not a submit button.
	 *
	 * @param WC_Order $order WooCommerce order with a failed or held send.
	 */
	private static function render_record_control( $order ) {
		$field_id = 'kunaki-record-id-' . $order->get_id();

		echo '<div class="kunaki-record">';
		echo '<p><label for="' . esc_attr( $field_id ) . '"><strong>'
			. esc_html__( 'Does Kunaki already have this order?', 'kunaki-woocommerce' ) . '</strong></label></p>';
		echo '<p class="description">'
			. esc_html__( "Don't retry it: it would be made and billed twice. Enter its Kunaki order ID instead, and its status and tracking will sync.", 'kunaki-woocommerce' )
			. '</p>';
		echo '<p class="kunaki-record-fields">';
		echo '<input type="text" id="' . esc_attr( $field_id ) . '" class="kunaki-record-id" autocomplete="off" placeholder="'
			. esc_attr__( 'Kunaki order ID', 'kunaki-woocommerce' ) . '" />';
		echo ' <button type="button" class="button kunaki-record-button" data-order-id="'
			. esc_attr( (string) $order->get_id() ) . '">'
			. esc_html__( 'Record ID', 'kunaki-woocommerce' ) . '</button>';
		echo ' <span class="kunaki-record-spinner spinner"></span>';
		echo '</p>';
		echo '<span class="kunaki-record-result" role="status"></span>';
		echo '</div>';
	}
}
