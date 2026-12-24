<?php
defined( 'ABSPATH' ) || exit;

/**
 * Email and Slack alerts for problems that need a person: Kunaki API outages,
 * a saved password that can't be read, and orders that can't be fulfilled
 * without someone acting on them.
 *
 * Other code fires public actions after the state change is saved. This class
 * listens to them, queues a small background job, and builds the message when
 * the job runs, so customer-facing requests never wait on email or Slack.
 */
class Kunaki_Alerts {

	const OPT_ENABLED       = 'kunaki_wc_alerts_enabled';
	const OPT_EMAIL_ENABLED = 'kunaki_wc_alert_email_enabled';
	const OPT_EMAIL_ADDRESS = 'kunaki_wc_alert_email_address';
	const OPT_SLACK_ENABLED = 'kunaki_wc_alert_slack_enabled';
	const OPT_SLACK_WEBHOOK = 'kunaki_wc_alert_slack_webhook';

	const SEND_ACTION  = 'kunaki_wc_send_alert';
	const ACTION_GROUP = 'kunaki-woocommerce';

	const EVENT_CIRCUIT_OPENED = 'circuit_opened';
	const EVENT_CIRCUIT_CLOSED = 'circuit_closed';
	const EVENT_ORDER          = 'order_needs_attention';
	const EVENT_PASSWORD       = 'password_unreadable';
	const EVENT_CATCH_UP       = 'catch_up_orders_held';

	const REASON_RETRIES_EXHAUSTED = 'retries_exhausted';
	const REASON_PERMANENT_FAILURE = 'permanent_failure';
	const REASON_DECLINED          = 'declined';
	// It isn't known whether Kunaki has the order: a send died while it waited
	// for Kunaki, or Kunaki answered success without an order ID.
	const REASON_INTERRUPTED       = 'interrupted_send';

	// One outage alert per outage, however often the circuit flaps. This row is
	// written with INSERT IGNORE when the outage alert is queued, so only one
	// concurrent request wins. It's deleted when the recovery alert is sent, when
	// the API recovers while alerts are off, or straight away if the outage
	// alert couldn't be delivered, so the next failed check tries again. Its
	// value is when it was set; after a day it counts as stale.
	const OUTAGE_FLAG       = 'kunaki_wc_alert_outage_open';
	const OUTAGE_FLAG_STALE = DAY_IN_SECONDS;

	// Recovery is only reported once the API has stayed up this long.
	const RECOVERY_DELAY = 15 * MINUTE_IN_SECONDS;

	// An order, password or catch-up alert that reached nobody is sent again this
	// much later, at most this many times. Nothing else would bring it back: each
	// is raised once.
	const RESEND_DELAY = HOUR_IN_SECONDS;
	const MAX_RESENDS  = 3;

	// Only Slack incoming webhooks on this host are allowed, both when the URL
	// is saved and when a message is sent.
	const SLACK_WEBHOOK_HOST = 'hooks.slack.com';

	// Cap error text from Kunaki before putting it in an email or Slack message.
	const MAX_ERROR_CHARS = 500;

	const SEVERITY_DANGER = 'danger';
	const SEVERITY_GOOD   = 'good';

	/** @var bool True while dispatch() sends an alert in the process that raised it, not as a queued job. */
	private $sending_now = false;

	public function init() {
		add_action( 'kunaki_wc_circuit_breaker_opened', array( $this, 'handle_circuit_opened' ), 10, 0 );
		add_action( 'kunaki_wc_circuit_breaker_closed', array( $this, 'handle_circuit_closed' ), 10, 0 );
		add_action( 'kunaki_wc_order_needs_attention', array( $this, 'handle_order_needs_attention' ), 10, 2 );
		add_action( 'kunaki_wc_password_decrypt_failed', array( $this, 'handle_password_decrypt_failed' ), 10, 0 );
		add_action( 'kunaki_wc_catch_up_orders_held', array( $this, 'handle_catch_up_orders_held' ), 10, 0 );
		add_action( self::SEND_ACTION, array( $this, 'execute_send' ), 10, 5 );
	}

	/**
	 * Sanitize a Slack webhook URL before it's saved. Anything that isn't an
	 * https URL on hooks.slack.com is stored as ''. Registered on
	 * sanitize_option, which add_option() and update_option() both run, so
	 * WP-CLI and imports are checked too.
	 *
	 * Deliberately no DNS lookup (as wp_http_validate_url() does): this runs on
	 * every save of the settings page, and a DNS hiccup would wipe a working URL.
	 *
	 * @param mixed $value Value being saved.
	 * @return string
	 */
	public static function validate_webhook_option( $value ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		return self::is_slack_webhook( $value ) ? esc_url_raw( $value ) : '';
	}

	private static function is_slack_webhook( $url ) {
		$parts = wp_parse_url( $url );
		return is_array( $parts )
			&& isset( $parts['scheme'], $parts['host'] )
			&& 'https' === strtolower( $parts['scheme'] )
			&& self::SLACK_WEBHOOK_HOST === strtolower( $parts['host'] )
			&& ! isset( $parts['user'] ) && ! isset( $parts['pass'] )
			&& ( ! isset( $parts['port'] ) || 443 === (int) $parts['port'] );
	}

	public function handle_circuit_opened() {
		// Only the first trip of an outage alerts. A failed recovery check, or
		// a trip soon after a recovery that wasn't reported yet, is the same outage.
		if ( ! $this->alerts_enabled() || ! $this->claim_outage_flag() ) {
			return;
		}

		// If this can't be queued it's sent now, and an alert that reaches
		// nobody releases the flag, so the next failed check alerts again.
		$this->dispatch( self::EVENT_CIRCUIT_OPENED );
	}

	public function handle_circuit_closed() {
		if ( ! $this->alerts_enabled() ) {
			// Nobody will be told about this recovery, so forget the outage.
			// Left set, the flag would silence the next outage for up to a day.
			$this->release_outage_flag();
			return;
		}

		// Nothing to report if no outage alert went out.
		if ( ! $this->outage_flag_exists() ) {
			return;
		}

		// Check again later, and only report recovery if the API is still up.
		if ( function_exists( 'as_schedule_single_action' ) ) {
			try {
				$queued = as_schedule_single_action( time() + self::RECOVERY_DELAY, self::SEND_ACTION, array( self::EVENT_CIRCUIT_CLOSED, 0, '' ), self::ACTION_GROUP );
			} catch ( \Throwable $e ) {
				$queued = $this->not_queued( $e );
			}
			if ( $queued ) {
				return;
			}
		}
		$this->execute_send( self::EVENT_CIRCUIT_CLOSED );
	}

	/**
	 * @param int    $order_id Order ID.
	 * @param string $reason   One of the REASON_* constants.
	 */
	public function handle_order_needs_attention( $order_id, $reason ) {
		$order_id = (int) $order_id;
		if ( $order_id <= 0 || ! in_array( $reason, array( self::REASON_RETRIES_EXHAUSTED, self::REASON_PERMANENT_FAILURE, self::REASON_DECLINED, self::REASON_INTERRUPTED ), true ) ) {
			return;
		}
		$this->dispatch( self::EVENT_ORDER, $order_id, (string) $reason );
	}

	/**
	 * The saved password can't be decrypted, so no order can be sent to Kunaki.
	 * Those orders wait without using up retries, so they never raise an order
	 * alert, and the API itself is up, so there's no outage alert either.
	 */
	public function handle_password_decrypt_failed() {
		$this->dispatch( self::EVENT_PASSWORD );
	}

	/**
	 * A catch-up scan run held orders that were paid while the plugin was
	 * inactive. They get one alert between them, not one each: after a long
	 * break there can be many, and nothing is wrong with any of them. Each is
	 * only waiting for someone to click Retry.
	 */
	public function handle_catch_up_orders_held() {
		$this->dispatch( self::EVENT_CATCH_UP );
	}

	/**
	 * Queue an alert, or send it now if Action Scheduler isn't available.
	 *
	 * @param string $event    One of the EVENT_* constants.
	 * @param int    $order_id Order ID, for order events.
	 * @param string $reason   Reason, for order events.
	 */
	private function dispatch( $event, $order_id = 0, $reason = '' ) {
		if ( ! $this->alerts_enabled() ) {
			return;
		}

		// A list, not keys: Action Scheduler passes the args positionally.
		$args = array( $event, (int) $order_id, (string) $reason );

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			try {
				$queued = as_enqueue_async_action( self::SEND_ACTION, $args, self::ACTION_GROUP );
			} catch ( \Throwable $e ) {
				$queued = $this->not_queued( $e );
			}
			if ( $queued ) {
				return;
			}
			Kunaki_Logger::info( 'Alert could not be queued. Sending it now.', array( 'event' => $event ) );
		}

		$this->sending_now = true;
		try {
			$this->execute_send( ...$args );
		} finally {
			$this->sending_now = false;
		}
	}

	/**
	 * Build and send an alert. Runs as a background job.
	 *
	 * @param string      $event           One of the EVENT_* constants.
	 * @param int         $order_id        Order ID, for order events.
	 * @param string      $reason          Reason, for order events.
	 * @param int         $resends         How many times this alert has already been sent again.
	 * @param string|null $failure_put_off For an order alert put off while its order was being sent: the order's
	 *                                     failure record when it was first put off (failure_record()). Null if it wasn't.
	 */
	public function execute_send( $event, $order_id = 0, $reason = '', $resends = 0, $failure_put_off = null ) {
		if ( null !== $failure_put_off ) {
			$failure_put_off = (string) $failure_put_off;
		}

		// The admin may have turned alerts off since this was queued.
		if ( ! $this->alerts_enabled() ) {
			Kunaki_Logger::debug( 'Alert skipped: alerts were turned off after it was queued.', array( 'event' => $event ) );
			if ( self::EVENT_CIRCUIT_OPENED === $event || self::EVENT_CIRCUIT_CLOSED === $event ) {
				// Nobody is told about this outage or its recovery, so forget it.
				// Left set, the flag would silence the next outage for up to a day.
				$this->release_outage_flag();
			}
			return;
		}

		if ( self::EVENT_CIRCUIT_CLOSED === $event ) {
			// Down again since the recovery: the outage alert still stands.
			$state = ( new Kunaki_Circuit_Breaker() )->get_state();
			if ( 'closed' !== $state['state'] ) {
				return;
			}
			// Down again since, and closed now only by the breaker's probe
			// lookup, which shows that Kunaki answers rate lookups, not that it
			// takes orders. Not a recovery yet, and the outage stays flagged:
			// the request that confirms the close fires the closed action
			// again, and that queues a check of its own.
			if ( ! empty( $state['unconfirmed'] ) ) {
				return;
			}
			// Several recoveries may each have queued a check; only one reports.
			if ( ! $this->release_outage_flag() ) {
				return;
			}
		}

		$delivered = false;

		// Anything that throws from here on counts as not delivered, wherever it
		// comes from: a filter on a wp-admin URL or on the order while the
		// message is built, a mail plugin, a filter on the Slack request. Left
		// uncaught, it would skip the handling below for an alert that reached
		// nobody, and an outage would stay flagged as reported.
		try {
			if ( self::EVENT_ORDER === $event && $this->check_order_again_after_send( (int) $order_id, (string) $reason, (int) $resends, $failure_put_off ) ) {
				return;
			}

			$message = $this->build_message( (string) $event, (int) $order_id, (string) $reason, $failure_put_off );
			if ( null === $message ) {
				Kunaki_Logger::info( 'Alert not sent: the problem was dealt with before it could be sent, or the order no longer exists.', array( 'event' => $event, 'order_id' => $order_id ) );
				return;
			}

			// Each send has its own catch, so one that throws doesn't skip the
			// other channel.
			if ( 'yes' === get_option( self::OPT_EMAIL_ENABLED, 'yes' ) ) {
				try {
					$delivered = $this->send_email( $this->site_tag() . ' ' . $message['title'], $message['body'] );
				} catch ( \Throwable $e ) {
					Kunaki_Logger::error( 'Alert email threw while sending.', array( 'error' => $e->getMessage() ) );
				}
			}

			if ( 'yes' === get_option( self::OPT_SLACK_ENABLED, 'no' ) ) {
				try {
					$delivered = $this->send_slack( $message['title'], $message['body'], $message['fields'], $message['severity'] ) || $delivered;
				} catch ( \Throwable $e ) {
					Kunaki_Logger::error( 'Alert Slack threw while sending.', array( 'error' => $e->getMessage() ) );
				}
			}
		} catch ( \Throwable $e ) {
			Kunaki_Logger::error( 'Alert threw while it was being built or sent.', array( 'event' => $event, 'error' => $e->getMessage() ) );
		}

		// An outage alert that reached nobody mustn't count as sent. Without
		// this, the flag would silence the rest of the outage. Released, the
		// next failed check (one cooldown later) alerts again.
		if ( ! $delivered && self::EVENT_CIRCUIT_OPENED === $event ) {
			$this->release_outage_flag();
			Kunaki_Logger::error( 'Outage alert was not delivered. It will be sent again at the next failed check.' );
		}

		if ( ! $delivered && in_array( $event, array( self::EVENT_ORDER, self::EVENT_PASSWORD, self::EVENT_CATCH_UP ), true ) ) {
			$this->resend_later( (string) $event, (int) $order_id, (string) $reason, (int) $resends );
		}
	}

	/**
	 * Put off an order alert while the order is being sent.
	 *
	 * A Retry holds the order with a "started, no result yet" message until the
	 * send ends, so a message built now would report that. Once the send's lock
	 * can no longer be held, the job runs again, and whatever the send recorded
	 * decides whether there is still anything to report. It is put off, not
	 * dropped: a send can end without an alert of its own while the order stays
	 * held (killed, or finding no Kunaki product on it). The job carries the
	 * order's failure record as it was when first put off, so it isn't sent
	 * after a newer failure that raised an alert of its own.
	 *
	 * Not for an alert sent now by the process that raised it: that describes
	 * what it has just recorded, maybe while it holds the order's lock itself.
	 *
	 * @param int         $order_id        Order ID.
	 * @param string      $reason          One of the REASON_* constants.
	 * @param int         $resends         How many times this alert has already been sent again. Kept as it is.
	 * @param string|null $failure_put_off The order's failure record when it was first put off, if it has been. Kept as it is.
	 * @return bool True if the alert was put off. False to build and send it now.
	 */
	private function check_order_again_after_send( $order_id, $reason, $resends, $failure_put_off ) {
		if ( $this->sending_now || ! Kunaki_Order_Fulfillment::submission_in_progress( $order_id ) ) {
			return false;
		}

		if ( null === $failure_put_off ) {
			// Read past this process's cache: the sender saved the order just now,
			// a Retry its hold just before taking the lock. Whatever the send
			// records from here on changes this.
			$order = Kunaki_Order_Fulfillment::read_order_from_db( $order_id );
			if ( ! $order ) {
				return false;
			}
			$failure_put_off = self::failure_record( $order );
		}

		$context = array( 'order_id' => $order_id, 'reason' => $reason );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			try {
				$queued = as_schedule_single_action( time() + Kunaki_Order_Fulfillment::LOCK_TTL, self::SEND_ACTION, array( self::EVENT_ORDER, $order_id, $reason, $resends, $failure_put_off ), self::ACTION_GROUP );
			} catch ( \Throwable $e ) {
				$queued = $this->not_queued( $e );
			}
			if ( $queued ) {
				Kunaki_Logger::info( 'Order alert put off: the order is being sent. It is checked again once the send is over.', $context );
				return true;
			}
		}

		// Better a message that says a Retry has no result yet than no alert.
		Kunaki_Logger::info( 'Order alert could not be put off while the order is being sent. Sending it now.', $context );
		return false;
	}

	/**
	 * Queue an order, password or catch-up alert that reached nobody to be sent again later.
	 *
	 * The job checks again that the alert is still needed, so a problem someone
	 * has dealt with in the meantime isn't alerted.
	 *
	 * @param string $event    EVENT_ORDER, EVENT_PASSWORD or EVENT_CATCH_UP.
	 * @param int    $order_id Order ID, for order alerts.
	 * @param string $reason   One of the REASON_* constants, for order alerts.
	 * @param int    $resends  How many times this alert has already been sent again.
	 */
	private function resend_later( $event, $order_id, $reason, $resends ) {
		$context = array( 'event' => $event, 'order_id' => $order_id );

		if ( $resends < self::MAX_RESENDS && function_exists( 'as_schedule_single_action' ) ) {
			try {
				$queued = as_schedule_single_action( time() + self::RESEND_DELAY, self::SEND_ACTION, array( $event, $order_id, $reason, $resends + 1 ), self::ACTION_GROUP );
			} catch ( \Throwable $e ) {
				$queued = $this->not_queued( $e );
			}
			if ( $queued ) {
				Kunaki_Logger::error( 'Alert was not delivered. It will be sent again later.', $context + array( 'resend' => $resends + 1 ) );
				return;
			}
		}
		Kunaki_Logger::error( 'Alert was not delivered, and will not be sent again.', $context );
	}

	/**
	 * Action Scheduler threw while queueing a job. That counts as "not queued",
	 * which every caller already handles: it sends the alert now, or logs that
	 * it was dropped.
	 *
	 * Older Action Scheduler (3.4.0, for one) lets an error from its store
	 * through as an exception. Newer versions (4.1.0) catch it and return 0.
	 *
	 * @param \Throwable $e What was thrown.
	 * @return int 0, as Action Scheduler returns when it queues nothing.
	 */
	private function not_queued( \Throwable $e ) {
		Kunaki_Logger::error( 'Action Scheduler threw while queueing an alert job.', array( 'error' => $e->getMessage() ) );
		return 0;
	}

	/**
	 * @return array{title: string, body: string, fields: array, severity: string}|null
	 */
	private function build_message( $event, $order_id, $reason, $failure_put_off = null ) {
		switch ( $event ) {
			case self::EVENT_CIRCUIT_OPENED:
				$cooldown = absint( get_option( 'kunaki_wc_circuit_cooldown', 5 ) );
				$cooldown = $cooldown < 1 ? 5 : $cooldown;
				return array(
					'title'    => __( 'Kunaki API outage detected', 'kunaki-woocommerce' ),
					'body'     => sprintf(
						/* translators: 1: cooldown minutes, 2: logs URL */
						__( "Kunaki's API has stopped responding, so the plugin has paused order submission, status updates and shipping rates. Carts with discs show that shipping rates are temporarily unavailable.\n\nThe plugin checks again every %1\$d minutes and resumes on its own when Kunaki responds. Orders aren't lost: they're retried once the API is back.\n\nErrors: %2\$s", 'kunaki-woocommerce' ),
						$cooldown,
						admin_url( 'admin.php?page=wc-status&tab=logs' )
					),
					'fields'   => array(
						array( 'title' => __( 'Check again every (minutes)', 'kunaki-woocommerce' ), 'value' => (string) $cooldown, 'short' => true ),
					),
					'severity' => self::SEVERITY_DANGER,
				);

			case self::EVENT_CIRCUIT_CLOSED:
				return array(
					'title'    => __( 'Kunaki API recovered', 'kunaki-woocommerce' ),
					'body'     => __( "Kunaki's API is responding again. Order submission, status updates and shipping rates have resumed, and queued retries will run on the next scheduled check.", 'kunaki-woocommerce' ),
					'fields'   => array(),
					'severity' => self::SEVERITY_GOOD,
				);

			case self::EVENT_ORDER:
				return $this->build_order_message( $order_id, $reason, $failure_put_off );

			case self::EVENT_PASSWORD:
				// Saved again, or readable again, before this job ran. Nothing to
				// report then. kunaki_wc_decrypt_password() keeps this flag.
				if ( 'yes' !== get_option( 'kunaki_wc_decrypt_failed' ) ) {
					return null;
				}
				return array(
					'title'    => __( 'Kunaki password can\'t be read', 'kunaki-woocommerce' ),
					'body'     => sprintf(
						/* translators: %s: settings URL */
						__( "The saved Kunaki password couldn't be decrypted. This usually means the WordPress security salts have changed. Until the password is entered again, no orders are sent to Kunaki and order statuses aren't updated.\n\nOrders aren't lost: the ones waiting are sent once the password is saved.\n\nEnter the password again: %s", 'kunaki-woocommerce' ),
						admin_url( 'admin.php?page=wc-settings&tab=kunaki' )
					),
					'fields'   => array(),
					'severity' => self::SEVERITY_DANGER,
				);

			case self::EVENT_CATCH_UP:
				// The count the wp-admin notice shows: orders held since the
				// Failures page was last opened. Opened before this job ran,
				// someone has seen them and there is nothing to report.
				$count = (int) get_option( Kunaki_Catch_Up::NOTICE_OPTION, 0 );
				if ( $count < 1 ) {
					return null;
				}
				return array(
					'title'    => sprintf(
						/* translators: %d: number of orders */
						_n( '%d order is waiting to be sent to Kunaki', '%d orders are waiting to be sent to Kunaki', $count, 'kunaki-woocommerce' ),
						$count
					),
					'body'     => sprintf(
						/* translators: 1: number of orders, 2: URL of the Kunaki Failures page */
						_n(
							"%1\$d disc order was not sent to Kunaki automatically because the Kunaki plugin had been inactive.\n\nNothing is wrong with it. It is listed with the reason it is waiting. If it has not been fulfilled another way, click Retry to send it: %2\$s",
							"%1\$d disc orders were not sent to Kunaki automatically because the Kunaki plugin had been inactive.\n\nNothing is wrong with them. Each is listed with the reason it is waiting. If an order has not been fulfilled another way, click Retry to send it: %2\$s",
							$count,
							'kunaki-woocommerce'
						),
						$count,
						admin_url( 'admin.php?page=kunaki-failed-orders' )
					),
					'fields'   => array(
						array( 'title' => __( 'Orders waiting', 'kunaki-woocommerce' ), 'value' => (string) $count, 'short' => true ),
					),
					'severity' => self::SEVERITY_DANGER,
				);
		}
		return null;
	}

	private function build_order_message( $order_id, $reason, $failure_put_off = null ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			return null;
		}

		// The admin may have dealt with it before this job ran: by retrying it,
		// which also clears the details below, or by cancelling or refunding it,
		// which leaves nothing to retry. Nothing to report then. The statuses
		// are the ones the dashboard counts under "Action needed".
		$still_needed = self::REASON_DECLINED === $reason
			? 'DECLINED' === $order->get_meta( Kunaki_Order_Fulfillment::META_KUNAKI_STATUS ) && $order->has_status( array( 'processing', 'on-hold' ) )
			: 'yes' === $order->get_meta( Kunaki_Order_Fulfillment::META_FULFILLMENT_EXHAUSTED ) && $order->has_status( 'processing' );
		if ( ! $still_needed ) {
			return null;
		}

		// Put off while the order was being sent, and a failure has been recorded
		// since: one that held the order raised its own alert (or, like the
		// catch-up's hold, was reported another way), so this would be older
		// news under an earlier reason. A Retry's hold, saved just before its
		// send took the lock, is part of the record it was put off with.
		if ( null !== $failure_put_off && self::failure_record( $order ) !== $failure_put_off ) {
			return null;
		}

		$number = $order->get_order_number();
		$url    = $order->get_edit_order_url();
		$error  = $this->sanitize_error_text( (string) $order->get_meta( Kunaki_Order_Fulfillment::META_FULFILLMENT_LAST_ERROR ) );
		$error  = '' === $error ? __( '(not recorded)', 'kunaki-woocommerce' ) : $error;

		switch ( $reason ) {
			case self::REASON_RETRIES_EXHAUSTED:
				$attempts = (int) $order->get_meta( Kunaki_Order_Fulfillment::META_FULFILLMENT_ATTEMPTS );
				$title    = sprintf( /* translators: %s: order number */ __( 'Order #%s could not be sent to Kunaki', 'kunaki-woocommerce' ), $number );
				$body     = sprintf(
					/* translators: 1: order number, 2: attempt count, 3: error, 4: order URL */
					__( "Order #%1\$s still wasn't accepted by Kunaki after %2\$d attempts, and won't be retried automatically.\n\nLast error: %3\$s\n\nFix the problem, then retry from the order page: %4\$s", 'kunaki-woocommerce' ),
					$number,
					$attempts,
					$error,
					$url
				);
				$fields = array(
					array( 'title' => __( 'Attempts', 'kunaki-woocommerce' ), 'value' => (string) $attempts, 'short' => true ),
					array( 'title' => __( 'Last error', 'kunaki-woocommerce' ), 'value' => $error, 'short' => false ),
				);
				break;

			case self::REASON_PERMANENT_FAILURE:
				$title  = sprintf( /* translators: %s: order number */ __( 'Order #%s can\'t be sent to Kunaki', 'kunaki-woocommerce' ), $number );
				$body   = sprintf(
					/* translators: 1: order number, 2: error, 3: order URL */
					__( "Order #%1\$s can't be sent to Kunaki until the problem below is fixed. It won't be retried automatically.\n\nError: %2\$s\n\nFix the problem, then retry from the order page: %3\$s", 'kunaki-woocommerce' ),
					$number,
					$error,
					$url
				);
				$fields = array(
					array( 'title' => __( 'Error', 'kunaki-woocommerce' ), 'value' => $error, 'short' => false ),
				);
				break;

			case self::REASON_INTERRUPTED:
				// Not the permanent failure's "fix the problem, then retry": there is
				// no problem to fix, and a Retry of an order Kunaki already has
				// makes and bills it twice. The order's message gives the time.
				$title  = sprintf( /* translators: %s: order number */ __( 'Check Kunaki for order #%s', 'kunaki-woocommerce' ), $number );
				$body   = sprintf(
					/* translators: 1: order number, 2: order URL */
					__( "Order #%1\$s was sent to Kunaki, but no Kunaki order ID was recorded for it: the send stopped before Kunaki's answer was recorded, or Kunaki answered without one. It is not known whether Kunaki received it, so it won't be sent again automatically.\n\nCheck your Kunaki account for this order.\n- If Kunaki has it, don't retry: it would be made and billed twice. Enter its Kunaki order ID on the order page instead, and its tracking will sync.\n- If Kunaki doesn't have it, retry from the order page.\n\nOrder: %2\$s", 'kunaki-woocommerce' ),
					$number,
					$url
				);
				$fields = array();
				break;

			case self::REASON_DECLINED:
				$kunaki_id = $this->sanitize_error_text( (string) $order->get_meta( Kunaki_Order_Fulfillment::META_KUNAKI_ORDER_ID ) );
				$title     = sprintf( /* translators: %s: order number */ __( 'Kunaki declined order #%s', 'kunaki-woocommerce' ), $number );
				$body      = sprintf(
					/* translators: 1: order number, 2: Kunaki order ID, 3: order URL */
					__( "Kunaki declined order #%1\$s (Kunaki order %2\$s), and it's now on hold. Check your Kunaki account for the reason.\n\nTo try again, move the order back to Processing and retry it. That submits a new Kunaki order, which is manufactured and billed separately.\n\nOrder: %3\$s", 'kunaki-woocommerce' ),
					$number,
					$kunaki_id,
					$url
				);
				$fields = array(
					array( 'title' => __( 'Kunaki order', 'kunaki-woocommerce' ), 'value' => $kunaki_id, 'short' => true ),
				);
				break;

			default:
				return null;
		}

		array_unshift( $fields, array( 'title' => __( 'Order', 'kunaki-woocommerce' ), 'value' => '#' . $number, 'short' => true ) );

		return array(
			'title'    => $title,
			'body'     => $body,
			'fields'   => $fields,
			'severity' => self::SEVERITY_DANGER,
		);
	}

	/**
	 * The order's failure record as it is now: when the last failure was
	 * recorded, and its message. Not the time alone, which is stored to the
	 * second: Kunaki can turn an order down within the second the alert was
	 * put off, or the second a Retry saved its hold. Hashed, so an error's text
	 * isn't copied into Action Scheduler's job arguments.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function failure_record( $order ) {
		return md5( (string) $order->get_meta( Kunaki_Order_Fulfillment::META_FULFILLMENT_FAILED ) . "\n" . (string) $order->get_meta( Kunaki_Order_Fulfillment::META_FULFILLMENT_LAST_ERROR ) );
	}

	private function alerts_enabled() {
		return 'yes' === get_option( self::OPT_ENABLED, 'no' );
	}

	/**
	 * Atomically set the outage flag. Only one concurrent request wins the
	 * INSERT IGNORE. A stale flag (left by an outage that never recovered while
	 * alerts were on) is deleted first, so it can't silence alerts for good.
	 *
	 * @return bool Whether this request set the flag.
	 */
	private function claim_outage_flag() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value <= %s",
			self::OUTAGE_FLAG,
			(string) ( time() - self::OUTAGE_FLAG_STALE )
		) );

		return (bool) $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			self::OUTAGE_FLAG,
			(string) time()
		) );
	}

	private function outage_flag_exists() {
		global $wpdb;
		// Read the table directly: the row is written with raw SQL, so the options cache doesn't know it.
		return null !== $wpdb->get_var( $wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
			self::OUTAGE_FLAG
		) );
	}

	/**
	 * @return bool Whether this request deleted the flag.
	 */
	private function release_outage_flag() {
		global $wpdb;
		return (bool) $wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name = %s",
			self::OUTAGE_FLAG
		) );
	}

	private function send_email( $subject, $body ) {
		$to = $this->recipient_email();
		if ( '' === $to ) {
			Kunaki_Logger::error( 'Alert email skipped: no recipient configured.' );
			return false;
		}

		if ( wp_mail( $to, $subject, $body ) ) {
			Kunaki_Logger::info( 'Alert email sent.', array( 'recipient' => $to ) );
			return true;
		}

		Kunaki_Logger::error( 'Alert email failed to send.', array( 'recipient' => $to ) );

		// Try the site admin once, so a typo in the alert address doesn't
		// silently stop every alert.
		$admin_email = (string) get_option( 'admin_email', '' );
		if ( is_email( $admin_email ) && $admin_email !== $to ) {
			if ( wp_mail( $admin_email, $subject, $body ) ) {
				Kunaki_Logger::info( 'Alert email sent to the site admin instead.', array( 'recipient' => $admin_email ) );
				return true;
			}
			Kunaki_Logger::error( 'Alert email to the site admin also failed.', array( 'recipient' => $admin_email ) );
		}

		return false;
	}

	private function send_slack( $title, $body, $fields, $severity ) {
		$webhook = (string) get_option( self::OPT_SLACK_WEBHOOK, '' );
		if ( '' === $webhook ) {
			Kunaki_Logger::error( 'Alert Slack skipped: no webhook URL configured.' );
			return false;
		}

		// Checked again here in case the option was written without the save filter.
		if ( ! self::is_slack_webhook( $webhook ) ) {
			Kunaki_Logger::error( 'Alert Slack blocked: the webhook URL is not an https URL on ' . self::SLACK_WEBHOOK_HOST . '.' );
			return false;
		}

		// Slack reads <...> as links and mentions (<!channel>), so error text
		// from Kunaki or order data must be escaped.
		$title  = self::slack_escape( $title );
		$body   = self::slack_escape( $body );
		$fields = array_map( function ( $field ) {
			$field['title'] = self::slack_escape( (string) $field['title'] );
			$field['value'] = self::slack_escape( (string) $field['value'] );
			return $field;
		}, $fields );

		$response = wp_remote_post( $webhook, array(
			'timeout'     => 5,
			'redirection' => 0,
			'headers'     => array( 'Content-Type' => 'application/json' ),
			'body'        => wp_json_encode( array(
				'text'        => $title,
				'attachments' => array(
					array(
						'color'  => $severity,
						'title'  => $title,
						'text'   => $body,
						'fields' => array_values( $fields ),
						'footer' => 'Kunaki WooCommerce: ' . self::slack_escape( (string) get_bloginfo( 'name' ) ),
						'ts'     => time(),
					),
				),
			) ),
		) );

		if ( is_wp_error( $response ) ) {
			Kunaki_Logger::error( 'Alert Slack request failed.', array( 'error' => $response->get_error_message() ) );
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			Kunaki_Logger::error( 'Alert Slack returned an error status.', array( 'status' => $code ) );
			return false;
		}

		Kunaki_Logger::info( 'Alert Slack posted.' );
		return true;
	}

	private static function slack_escape( $text ) {
		return str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), $text );
	}

	private function recipient_email() {
		$configured = trim( (string) get_option( self::OPT_EMAIL_ADDRESS, '' ) );
		if ( '' !== $configured && is_email( $configured ) ) {
			return $configured;
		}
		$fallback = (string) get_option( 'admin_email', '' );
		return is_email( $fallback ) ? $fallback : '';
	}

	private function site_tag() {
		$name = trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		return '[' . ( '' === $name ? 'Kunaki WooCommerce' : $name ) . ']';
	}

	/**
	 * Strip control characters (keeping newlines and tabs) and cap the length.
	 *
	 * @param string $text Text from Kunaki or order meta.
	 * @return string
	 */
	private function sanitize_error_text( $text ) {
		// With /u, invalid UTF-8 makes preg_replace return null, so fall back to bytes.
		$stripped = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text );
		if ( null === $stripped ) {
			$stripped = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text );
		}

		if ( function_exists( 'mb_strlen' ) && mb_strlen( $stripped ) > self::MAX_ERROR_CHARS ) {
			return mb_substr( $stripped, 0, self::MAX_ERROR_CHARS ) . '…';
		}
		if ( strlen( $stripped ) > self::MAX_ERROR_CHARS ) {
			return substr( $stripped, 0, self::MAX_ERROR_CHARS ) . '…';
		}
		return $stripped;
	}
}
