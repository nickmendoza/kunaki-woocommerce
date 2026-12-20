<?php
defined( 'ABSPATH' ) || exit;

class Kunaki_Order_Status_Sync {

	public function init() {
		add_action( 'kunaki_wc_sync_order_status', array( $this, 'sync_all_pending_orders' ), 10, 0 );
	}

	/**
	 * Query Kunaki for status updates on all submitted but not yet completed orders.
	 *
	 * @param int $limit Maximum orders to process per batch. Default 50.
	 * @return array{checked: int, updated: int} Orders checked, and how many changed status.
	 */
	public function sync_all_pending_orders( $limit = 50 ) {
		$result = array( 'checked' => 0, 'updated' => 0 );

		Kunaki_Logger::info( 'Starting order status sync.' );

		// Bail if credentials are known-bad — status checks require authentication.
		if ( 'yes' === get_option( 'kunaki_wc_decrypt_failed' ) ) {
			Kunaki_Logger::info( 'Credentials invalid — skipping status sync.' );
			return $result;
		}

		$order_ids = $this->get_pending_order_ids();

		if ( empty( $order_ids ) ) {
			Kunaki_Logger::debug( 'No pending orders to sync.' );
			return $result;
		}

		$api = new Kunaki_API_Client();
		$cb  = new Kunaki_Circuit_Breaker();

		foreach ( $order_ids as $order_id ) {
			if ( $limit > 0 && $result['checked'] >= $limit ) {
				break;
			}
			if ( ! $cb->allows_request() ) {
				Kunaki_Logger::info( 'Circuit breaker is open — stopping sync batch.' );
				break;
			}
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				continue;
			}
			try {
				if ( $this->sync_single_order( $order, $api ) ) {
					$result['updated']++;
				}
			} catch ( \Throwable $e ) {
				Kunaki_Logger::error( 'Sync failed.', array( 'order_id' => $order_id, 'error' => $e->getMessage() ) );
			}
			$result['checked']++;
		}

		Kunaki_Logger::info( 'Order status sync complete.', array( 'orders_checked' => $result['checked'], 'orders_updated' => $result['updated'] ) );

		return $result;
	}

	/**
	 * Get IDs of orders that still need polling: first those with notes still
	 * pending from an interrupted sync, then the rest oldest first.
	 *
	 * Pending notes are looked for whatever the order's status. The save that
	 * writes them also moves a shipped order with only discs on it to
	 * "completed", and a declined one to "on-hold", so after a process that
	 * died there the order is no longer "processing". They go first because
	 * sending them asks Kunaki nothing, so the batch limit can't hold them back.
	 *
	 * Mixed-cart orders stay "processing" after shipping until an admin completes
	 * them. SHIPPED and DECLINED never change afterwards, so these are excluded
	 * here without loading each order, and can't take up the batch limit and
	 * starve newer orders.
	 *
	 * Finished orders are subtracted in PHP because NOT EXISTS meta queries can
	 * return false positives under HPOS, and a new order has no status meta yet.
	 * Queries use meta_key/meta_value because WooCommerce silently ignores
	 * meta_query on order queries unless HPOS is enabled.
	 *
	 * @return int[]
	 */
	public function get_pending_order_ids() {
		$base = array(
			'limit'  => -1,
			'return' => 'ids',
		);

		// No status: WooCommerce then queries every order status but trash.
		/** @var int[] $pending_notes */
		$pending_notes = wc_get_orders( $base + array(
			'meta_key'     => '_kunaki_sync_note_pending',
			'meta_compare' => 'EXISTS',
		) );

		$base['status'] = array( 'processing' );

		/** @var int[] $order_ids */
		$order_ids = wc_get_orders( $base + array(
			'meta_key'     => Kunaki_Order_Fulfillment::META_KUNAKI_ORDER_ID,
			'meta_compare' => 'EXISTS',
			'orderby'      => 'date',
			'order'        => 'ASC',
		) );

		if ( ! empty( $order_ids ) ) {
			/** @var int[] $finished */
			$finished = wc_get_orders( $base + array(
				'meta_key'     => Kunaki_Order_Fulfillment::META_KUNAKI_STATUS,
				'meta_value'   => array( 'SHIPPED', 'DECLINED' ),
				'meta_compare' => 'IN',
			) );
			$order_ids = array_diff( $order_ids, $finished );
		}

		return array_values( array_unique( array_merge( $pending_notes, $order_ids ) ) );
	}

	/**
	 * Sync a single order's status with Kunaki.
	 *
	 * Uses a per-order lock to prevent concurrent cron executions from
	 * double-processing the same order (which could send duplicate emails).
	 *
	 * @param WC_Order          $order WooCommerce order.
	 * @param Kunaki_API_Client $api   API client instance.
	 * @return bool Whether the order's Kunaki status changed.
	 */
	private function sync_single_order( $order, $api ) {
		$order_id        = $order->get_id();
		$kunaki_order_id = $order->get_meta( Kunaki_Order_Fulfillment::META_KUNAKI_ORDER_ID );

		if ( empty( $kunaki_order_id ) ) {
			return false;
		}

		// Acquire per-order lock to prevent concurrent sync processing.
		global $wpdb;
		$lock_option = '_kunaki_sync_lock_' . $order_id;
		$lock_expiry = time() + 2 * MINUTE_IN_SECONDS;

		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %s",
			$lock_option,
			(string) time()
		) );

		$acquired = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			$lock_option,
			(string) $lock_expiry
		) );

		if ( ! $acquired ) {
			Kunaki_Logger::debug( 'Could not acquire sync lock.', array( 'order_id' => $order_id ) );
			return false;
		}

		try {
			return $this->process_sync( $order, $api, $kunaki_order_id );
		} finally {
			$wpdb->delete( $wpdb->options, array( 'option_name' => $lock_option ) );
		}
	}

	/**
	 * Process the actual status sync for a single order.
	 *
	 * Meta and status changes are saved before customer-facing notes are added.
	 * This ensures that if save() fails, nothing is persisted and the next cron
	 * run retries from scratch. Customer emails are only sent after a successful
	 * save, preventing both stuck orders and duplicate notifications.
	 *
	 * @param WC_Order          $order            WooCommerce order.
	 * @param Kunaki_API_Client $api              API client instance.
	 * @param string            $kunaki_order_id  Kunaki order ID.
	 * @return bool Whether the order's Kunaki status changed.
	 */
	private function process_sync( $order, $api, $kunaki_order_id ) {
		$order_id = $order->get_id();

		// Recover notes from a previous crash between save() and add_order_note().
		$pending = $order->get_meta( '_kunaki_sync_note_pending' );
		if ( '' !== $pending ) {
			$this->send_pending_notes( $order );
			return false;
		}

		$result = $api->get_order_status( $kunaki_order_id );

		if ( is_wp_error( $result ) ) {
			Kunaki_Logger::error( 'Failed to get Kunaki status.', array( 'order_id' => $order_id, 'error' => $result->get_error_message() ) );
			return false;
		}

		$kunaki_status = $result['status'];
		$tracking_type = $result['tracking_type'];
		$tracking_id   = $result['tracking_id'];

		$previous_status = $order->get_meta( '_kunaki_order_status' );

		// Skip if status hasn't changed.
		if ( $previous_status === $kunaki_status ) {
			return false;
		}

		$order->update_meta_data( '_kunaki_order_status', $kunaki_status );

		Kunaki_Logger::info( 'Kunaki status changed.', array( 'order_id' => $order_id, 'from' => $previous_status, 'to' => $kunaki_status ) );

		// Defer all order notes until after save() succeeds. If save() fails,
		// no meta is persisted and the next cron run retries cleanly — without
		// duplicate notes or duplicate customer emails.
		$customer_note = '';
		$admin_note    = '';

		switch ( $kunaki_status ) {
			case 'SHIPPED':
				$order->update_meta_data( Kunaki_Delivery_Estimator::META_SHIPPED_AT, gmdate( 'c' ) );

				$customer_note = __( 'Kunaki order shipped! (No tracking number available)', 'kunaki-woocommerce' );

				if ( 'NA' !== $tracking_id && ! empty( $tracking_id ) ) {
					// Kept either way. The order's Kunaki box shows them as text.
					$order->update_meta_data( '_kunaki_tracking_type', $tracking_type );
					$order->update_meta_data( '_kunaki_tracking_id', $tracking_id );

					// 'NA' is what Kunaki documents for no trackable carrier.
					$has_carrier = '' !== $tracking_type && 'NA' !== $tracking_type;

					if ( ! self::tracking_code_is_plain( $tracking_id ) ) {
						// Not emailed. The admin can pass them on once they have
						// looked at them.
						$admin_note = __( "Kunaki's tracking details for this order were not a carrier name and a tracking code, so they were left out of the customer's email. They are shown under Kunaki Fulfillment on this order.", 'kunaki-woocommerce' );
					} elseif ( ! $has_carrier || ! self::carrier_is_plain( $tracking_type ) ) {
						// The code is what the customer needs, so it is emailed
						// without the carrier.
						$customer_note = sprintf(
							/* translators: %s: tracking number */
							__( 'Kunaki order shipped! Tracking: %s', 'kunaki-woocommerce' ),
							$tracking_id
						);
						// Says what is in the note, not that it was emailed: the
						// store may have that email turned off.
						if ( $has_carrier ) {
							$admin_note = __( "Kunaki's name for this order's carrier can't be emailed as it is, so it was left out of the note to the customer. The tracking code is in that note. The name and the code are both shown under Kunaki Fulfillment on this order.", 'kunaki-woocommerce' );
						}
					} else {
						$customer_note = sprintf(
							/* translators: 1: carrier name, 2: tracking number */
							__( 'Kunaki order shipped! Carrier: %1$s, Tracking: %2$s', 'kunaki-woocommerce' ),
							$tracking_type,
							$tracking_id
						);
					}
				}

				// Transition to completed if all items are Kunaki products.
				// The customer note with tracking is sent separately after
				// save() because set_status() notes are admin-only and not
				// included in the "Completed Order" email template.
				if ( $this->all_items_are_kunaki( $order ) ) {
					$order->set_status( 'completed', __( 'Kunaki fulfillment complete.', 'kunaki-woocommerce' ) );
				}
				break;

			case 'DECLINED':
				$admin_note = __( 'Kunaki order was DECLINED. Please check your Kunaki account for details.', 'kunaki-woocommerce' );
				$order->set_status( 'on-hold', __( 'Kunaki order declined.', 'kunaki-woocommerce' ) );
				break;

			case 'PROCESSING':
			case 'APPROVED':
				$admin_note = sprintf(
					/* translators: %s: Kunaki order status */
					__( 'Kunaki order status update: %s', 'kunaki-woocommerce' ),
					$kunaki_status
				);
				break;

			case 'PENDING':
				$admin_note = sprintf(
					/* translators: 1: Kunaki order status, 2: Kunaki billing URL */
					__( 'Kunaki order status update: %1$s — if this persists, check your <a href="%2$s" target="_blank">Kunaki XML billing page</a> for unpaid orders.', 'kunaki-woocommerce' ),
					$kunaki_status,
					'https://kunaki.com/accounting/XMLBilling.ASP'
				);
				break;
		}

		// Store pending notes in meta so they survive a crash between save()
		// and add_order_note(). The next cron run recovers them.
		$notes     = array();
		$notes_json = '';
		if ( '' !== $admin_note ) {
			$notes[] = array( 'text' => $admin_note, 'is_customer' => false );
		}
		if ( '' !== $customer_note ) {
			$notes[] = array( 'text' => $customer_note, 'is_customer' => true );
		}
		if ( ! empty( $notes ) ) {
			$notes_json = wp_json_encode( $notes );
			$order->update_meta_data( '_kunaki_sync_note_pending', $notes_json );
		}

		// Persist all meta and status changes before adding notes.
		try {
			$order->save();
		} catch ( \Throwable $e ) {
			Kunaki_Logger::error( 'save() failed during sync.', array( 'order_id' => $order_id, 'error' => $e->getMessage() ) );
			// Pending notes meta remains in memory (unsaved); next cron run will
			// re-detect the status change, rebuild notes, and retry the save.
			return false;
		}

		// Before the notes: if sending them dies, the next run only resends the
		// notes and never sees the status change again, so this would be lost.
		if ( 'DECLINED' === $kunaki_status ) {
			Kunaki_Order_Fulfillment::notify_needs_attention( $order_id, 'declined', (string) $kunaki_order_id );
		}

		// Now safe — meta is persisted, so the next cron run won't retry.
		$this->send_pending_notes( $order, $notes_json );

		return true;
	}

	/**
	 * Whether Kunaki's tracking ID is a tracking code and nothing else.
	 *
	 * It goes into a customer note, and WooCommerce prints a customer note into
	 * its email as it is, making a link of any web or email address in it. So
	 * only letters, digits, spaces and hyphens pass: enough for what Kunaki
	 * documents ("XIU897Z9876"), and nothing that can be read as markup or as
	 * an address.
	 *
	 * @param string $tracking_id Tracking code.
	 * @return bool
	 */
	private static function tracking_code_is_plain( $tracking_id ) {
		return 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9 -]{0,63}\z/', (string) $tracking_id );
	}

	/**
	 * Whether Kunaki's tracking type can go into the customer's email as a
	 * carrier name. The same characters as a tracking code, for the same reason.
	 *
	 * A real name can fail this ("U.S. Postal Service"): a dot is also what
	 * makes a web address. The code is then emailed without it.
	 *
	 * @param string $tracking_type Carrier name. An empty one is not a name.
	 * @return bool
	 */
	private static function carrier_is_plain( $tracking_type ) {
		return 1 === preg_match( '/\A[A-Za-z0-9 -]{1,64}\z/', (string) $tracking_type );
	}

	/**
	 * Send pending order notes and clear the pending flag.
	 *
	 * @param WC_Order    $order        WooCommerce order.
	 * @param string|null $pending_json JSON-encoded notes array. Reads from meta if null.
	 */
	private function send_pending_notes( $order, $pending_json = null ) {
		if ( null === $pending_json ) {
			$pending_json = $order->get_meta( '_kunaki_sync_note_pending' );
		}
		if ( '' === $pending_json ) {
			return;
		}

		$notes = json_decode( $pending_json, true );
		if ( is_array( $notes ) ) {
			foreach ( $notes as $note ) {
				$order->add_order_note( $note['text'], $note['is_customer'] );
			}
		}

		$order->delete_meta_data( '_kunaki_sync_note_pending' );
		try {
			$order->save_meta_data();
		} catch ( \Throwable $_ ) {
			// Worst case: note is sent again on next cron run — better than lost.
		}
	}

	/**
	 * Check if all line items in the order are Kunaki products.
	 *
	 * Uses a snapshot stored at fulfillment time so that deleting or
	 * modifying products after order placement doesn't break auto-complete.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return bool
	 */
	private function all_items_are_kunaki( $order ) {
		$stored = $order->get_meta( '_kunaki_all_items' );
		if ( '' !== $stored ) {
			return 'yes' === $stored;
		}

		// Fallback for orders submitted before the snapshot was stored.
		foreach ( $order->get_items() as $item ) {
			if ( '' === Kunaki_Product_Meta::get_kunaki_id_for_item( $item->get_product_id(), $item->get_variation_id() ) ) {
				return false;
			}
		}
		return true;
	}
}
