# Kunaki WooCommerce

[![CI](https://github.com/nickmendoza/kunaki-woocommerce/actions/workflows/ci.yml/badge.svg)](https://github.com/nickmendoza/kunaki-woocommerce/actions/workflows/ci.yml)

Reliable [Kunaki](https://kunaki.com) disc fulfillment for WooCommerce -- live shipping rates, idempotent order submission, and concurrency-safe tracking synchronization.

## Why This Plugin Exists

Kunaki manufactures and ships CDs, DVDs, and Blu-ray discs on demand. Their integration surface is a stateless XML API with no webhooks, no order deduplication, and no delivery callbacks. Every order submitted is manufactured. There is no undo. In production stores, even a single duplicate submission represents real manufacturing cost and customer confusion.

This creates a set of problems that naive implementations get wrong:

- **Double submissions.** WooCommerce fires `woocommerce_order_status_processing` on every transition to "processing." Payment gateways, admin actions, and webhook retries can all trigger it concurrently. Without locking, the same order gets manufactured twice.
- **Lost tracking numbers.** Kunaki provides tracking data only through status polling. Without a reliable sync loop, customers never receive shipping confirmation.
- **Duplicate emails.** If the status sync runs concurrently (overlapping cron executions), the same tracking note gets added twice, sending the customer two identical emails.
- **Mixed carts.** Orders containing both Kunaki and non-Kunaki products need partial fulfillment -- only the disc items go to Kunaki, and the order should not auto-complete until the store owner handles the rest.

This plugin addresses these concerns through atomic locking, idempotent submission, save-before-notify ordering, and per-order concurrency control.

## Features

- **Live Shipping Rates** -- Real-time Kunaki shipping options and prices at checkout, cached via transients. During a Kunaki outage, carts with discs say rates are temporarily unavailable instead of showing WooCommerce's generic "no shipping options" message.
- **Classic and Block Checkout** -- Works with both the classic cart and checkout pages and the WooCommerce cart and checkout blocks.
- **Idempotent Order Submission** -- Orders are submitted to Kunaki exactly once, protected by atomic locks and multi-layer duplicate prevention.
- **Order Tracking** -- Cron-based polling syncs Kunaki status and emails customers their tracking number.
- **Product Linking** -- Link any WooCommerce product or individual variation to a Kunaki disc via its 10-character Product ID. Variations without their own ID use the parent product's.
- **Mixed Cart Handling** -- Splits checkout into separate shipments for Kunaki and non-Kunaki products, each with its own shipping method selection. Submits only Kunaki items to Kunaki; defers order completion when non-Kunaki items are present.
- **Retry Queue** -- Admin page listing failed submissions with error details, attempt counts, and one-click retry buttons. Per-order retry on the order edit page.
- **Record a Kunaki Order ID** -- When an order failed or was held here but Kunaki turns out to have it, enter its Kunaki order ID on the order edit page. The plugin checks the ID with Kunaki, marks the order as sent, and tracking works as usual.
- **HPOS and Legacy Storage** -- Works with WooCommerce High-Performance Order Storage and with legacy post-based order storage.
- **Automatic Retry** -- Failed submissions are retried automatically via cron with linear backoff and a configurable attempt limit.
- **Catch-Up After Deactivation** -- Orders paid while the plugin was inactive are found when it is activated again. Recent ones are sent. Older ones, and ones with no Kunaki shipping choice, wait under "Action needed" for one Retry click.
- **API Circuit Breaker** -- Detects sustained Kunaki API failures and temporarily halts outbound requests, preserving retry budgets and surfacing an admin notice. Automatically probes for recovery.
- **Structured Logging** -- JSON-formatted log entries with contextual fields (order ID, error details) for machine-parseable log aggregation.
- **WP-CLI Support** -- `wp kunaki sync` command for on-demand bulk status sync with `--dry-run` and `--limit` options.
- **Predictive Delivery Estimates** -- Displays estimated delivery date ranges at checkout based on historical manufacturing times and parsed transit durations.
- **Email and Slack Alerts** -- Optional alerts when an order needs you (it failed every retry, can't be sent until something is fixed, or Kunaki declined it), when orders paid while the plugin was inactive are waiting for you, when Kunaki's API goes down and comes back, and when the saved Kunaki password can't be read. Off by default.
- **Dashboard Widget** -- At-a-glance Kunaki order summary on the WordPress dashboard: fulfilling, action needed, and retrying counts with circuit breaker status and average manufacturing time.
- **Credential Encryption** -- Passwords encrypted at rest with AES-256-GCM.

## Requirements

- WordPress 5.8+
- WooCommerce 6.0+
- PHP 7.4+ with OpenSSL extension

## Installation

1. Download `kunaki-woocommerce-x.x.x.zip` from the [latest GitHub release](https://github.com/nickmendoza/kunaki-woocommerce/releases/latest) (under **Assets**, not the auto-generated "Source code" archives).
2. In WordPress, go to **Plugins > Add New > Upload Plugin** and upload the ZIP.
3. Activate the plugin.
4. Navigate to **WooCommerce > Settings > Kunaki** and enter your Kunaki publisher email and password. Set mode to **Test** for development or **Live** for production.
5. Under **WooCommerce > Settings > Shipping > Shipping Zones**, add "Kunaki Shipping" as a shipping method to the appropriate zone(s).
6. Edit any WooCommerce product and enter its Kunaki Product ID in the General tab.

### Updating

From version 1.5.0, a new release shows up in WordPress like any other plugin update: on **Dashboard > Updates** and on the **Plugins** page, where the plugin's row also has a **Check for updates** link. The plugin asks GitHub for the latest release about twice a day. Only a release that carries the built ZIP is offered, never GitHub's "Source code" archives. A tag that isn't a plain version number, such as `v1.5.0-rc1`, is published as a pre-release, and pre-releases are never offered.

The plugin asks GitHub without an account, and GitHub answers 60 such requests an hour from one IP address. A check takes three. On shared hosting, where many sites can share an address, a check is sometimes refused: **Check for updates** then shows a GitHub API error, and a later check works once the hour is up. Nothing is wrong with the site when that happens.

Version 1.4.0 and older can't do this, so the update to 1.5.0 is installed by hand, once:

1. Download the new `kunaki-woocommerce-x.x.x.zip` from the [latest GitHub release](https://github.com/nickmendoza/kunaki-woocommerce/releases/latest).
2. In WordPress, go to **Plugins > Add New > Upload Plugin** and upload it.
3. When WordPress says the plugin is already installed, choose **Replace current with uploaded**.

Settings, order data, and product links are kept either way. Don't delete the plugin to update it: deleting runs the uninstall cleanup, which removes your settings, and also order and product data if **Remove Data on Uninstall** is on.

After an update, check on the **Plugins** page that the plugin is still active. **Update now** on the Plugins page and **Update Plugins** on Dashboard > Updates keep it switched on while its files are replaced. WordPress's older update screen doesn't: it switches the plugin off first and back on at the end, without telling the plugin either time. That screen is what the update button in the **View details** window leads to when the window was opened from Dashboard > Updates, and what **Update now** leads to with JavaScript off. If it is closed early, or the update fails part-way, the plugin stays off. From 1.5.1 on, the plugin records when that screen switches it off, so orders paid before you switch it back on are found as after any deactivation. There are two exceptions. The update **to** 1.5.1 isn't recorded, because 1.5.0 doesn't record it. A copy that is network-activated on a multisite network isn't recorded either.

Update notices come with the release ZIP. A copy installed from a git clone, or from one of the "Source code" archives, works as usual but is never told about a new version, because it lacks the library that checks. Its row on the Plugins page says so. The row also says so, with the reason, if the update checker is there and could not start: with part of its library missing from the plugin's folder, for one. Installing the release ZIP again, by the three steps above, replaces a damaged copy.

### Screenshots

**Settings** -- Configure credentials, mode, sync interval, and debug logging under WooCommerce > Settings > Kunaki.

![Kunaki Settings](assets/screenshots/settings.png)

**Shipping Zone** -- Add Kunaki Shipping as a method in any WooCommerce shipping zone for live rates at checkout.

![Kunaki Shipping Zone](assets/screenshots/shipping.png)

**Product Linking** -- Enter the 10-character Kunaki Product ID on any product's General tab.

![Kunaki Product ID](assets/screenshots/simple-product.png)

### Settings

| Setting | Description |
|---------|-------------|
| Kunaki Email | Your Kunaki publisher account email |
| Password | Your Kunaki account password (encrypted at rest, never shown after saving; leave blank to keep the saved one) |
| Mode | `Test` (no real orders manufactured) or `Live` (production) |
| Sync Interval | How often to poll Kunaki for status updates (default: 15 min, range: 5--1440 min) |
| Max Retry Attempts | Maximum total attempts for a failed submission before requiring manual intervention (default: 3, range: 1--10) |
| Debug Logging | Log API requests/responses to WooCommerce > Status > Logs. The Kunaki login and the customer's name, company, street address and city are left out of the logged requests |
| Failure Threshold | Number of consecutive API failures before the circuit breaker trips (default: 5, range: 2--20) |
| Cooldown Period | Minutes to wait before allowing a probe request after the circuit trips (default: 5, range: 1--60 min) |
| Remove Data on Uninstall | Also delete Kunaki order IDs, tracking details, and product IDs when the plugin is deleted (default: off, so order history is kept) |
| Enable Alerts | Send email and Slack alerts (default: off). See [Alerts](#alerts) |
| Email Alerts / Alert Email Address | Send alerts by email (default: on, once alerts are enabled). A blank address uses the site admin email |
| Slack Alerts / Slack Webhook URL | Post alerts to a Slack incoming webhook (default: off). Only `https://hooks.slack.com/` URLs are saved, and the settings page warns you if the URL is refused or missing |

### Shipping Countries

Kunaki only ships to the 45 [countries on its list](https://kunaki.com/XMLService.htm). When a cart with discs has a shipping address anywhere else, the cart and checkout say *"Sorry, discs can't be shipped to <country>"* and tell the customer to remove the discs or use another address. WooCommerce won't let them check out with the discs. Products that aren't discs can still be bought and shipped as usual. The plugin doesn't call Kunaki for these countries, so the customer isn't kept waiting.

"Yugoslavia" is on Kunaki's list, but Serbia and Montenegro are treated as unsupported, because it's unknown whether Kunaki delivers there under that name.

To ship discs to fewer countries than Kunaki does, take codes off the list with the `kunaki_wc_supported_countries` filter, which gets the ISO codes of the countries on Kunaki's list:

```php
add_filter( 'kunaki_wc_supported_countries', function ( $countries ) {
	return array_diff( $countries, array( 'AU', 'NZ' ) );
} );
```

Customers there then get the same message. Adding a country only helps once Kunaki ships to it, because Kunaki returns no shipping options for a country it doesn't serve.

If your store only sells discs, you can also limit **WooCommerce > Settings > General > Shipping location(s)** to these countries, so customers can't choose another shipping address at all. Prefer this to limiting selling locations, which also limits billing addresses and would stop someone abroad sending discs to a supported country.

## Architecture Overview

The plugin is organized into sixteen single-responsibility components, coordinated by a singleton orchestrator. No component performs direct SQL outside controlled locking primitives.

```
kunaki-woocommerce.php                   Bootstrap, constants, encryption filter, cron setup
includes/
  class-kunaki-woocommerce.php           Orchestrator: loads components, registers hooks
  class-kunaki-api-client.php            Stateless XML API client (shipping, orders, status)
  class-kunaki-shipping-method.php       WC_Shipping_Method: live rates with transient caching
  class-kunaki-order-fulfillment.php     Event-driven order submission with atomic locking
  class-kunaki-order-status-sync.php     Cron-based status polling with per-order locks
  class-kunaki-retry-queue.php           Failed order admin page with manual retry
  class-kunaki-catch-up.php              Finds orders paid while the plugin was inactive
  class-kunaki-alerts.php                Email and Slack alerts for outages and orders that need a person
  class-kunaki-updater.php               Update notices in wp-admin from GitHub releases
  class-kunaki-product-meta.php          Product editor field, validation, admin column
  class-kunaki-settings.php              WooCommerce settings tab
  class-kunaki-circuit-breaker.php       API circuit breaker with state machine
  class-kunaki-delivery-estimator.php    Predictive delivery date estimates from historical data
  class-kunaki-dashboard-widget.php      Dashboard widget (order summary counts)
  class-kunaki-cli-command.php           WP-CLI commands (bulk status sync)
  class-kunaki-logger.php                Structured JSON log wrapper with debug gating
  encryption.php                         AES-256-GCM encrypt/decrypt helpers
uninstall.php                            Cleanup on plugin deletion (order and product data only if opted in)
```

### Event-Driven Order Submission

Order submission is triggered by the `woocommerce_order_status_processing` hook. Because that hook fires inside checkout and payment-gateway webhooks, it only queues a background `kunaki_wc_submit_order` action via Action Scheduler (bundled with WooCommerce); the Kunaki API call happens outside the payment request. The fulfillment handler collects Kunaki-linked line items, resolves the shipping description stored at checkout, maps the shipping address to Kunaki's format, and submits via the API client. The API client is stateless and injectable -- it reads credentials from `wp_options` by default but accepts constructor overrides for testing.

Quantities leave out what has been refunded. An order can wait between payment and submission (a failure being retried, or the plugin being inactive), and Kunaki manufactures and bills whatever it is sent. A disc line refunded in full is not sent at all. If every disc on an order has been refunded, nothing is sent: an order that was listed as failed is taken off the Failures page with an order note saying why, and clicking Retry on it says the same. Only refunded quantities count. A refund that lowers a line's amount without a quantity does not change what is sent. Once an order has been sent, a refund changes nothing at Kunaki, and an order note says so.

### Cron-Based Status Polling

A WP-Cron event (`kunaki_wc_sync_order_status`) runs on a configurable interval (default: 15 minutes, range: 5--1440). It queries WooCommerce orders in "processing" status that have a stored Kunaki Order ID, skipping those Kunaki has already marked SHIPPED or DECLINED, polls the Kunaki API for each, and handles status transitions: SHIPPED triggers tracking delivery (see [Text From Kunaki](#text-from-kunaki) for tracking details that aren't a carrier and a code) and optional auto-completion, DECLINED moves the order to on-hold, and intermediate statuses (PROCESSING, APPROVED, PENDING) log admin notes.

### Resubmitting Declined Orders

A declined order is never resubmitted automatically. To try again, an admin moves it back to "processing" and clicks retry on the order page or the Failures page. This clears the old Kunaki order details and submits a **new** Kunaki order, which is manufactured and billed separately. The old Kunaki Order ID is kept in an order note. It also deletes a durable submitted marker left with the declined order's Kunaki Order ID (one whose delete was lost when the order was first saved as sent), which would otherwise mark the order sent again under the declined ID instead of sending a new order. A marker with any other Kunaki Order ID is kept: it is Kunaki's answer to a later send, and the order is marked sent from it.

### Performance Considerations

- Status polling queries only orders in "processing" status with a stored Kunaki Order ID -- not the full order table. Orders already shipped or declined are excluded without loading them, so they can't crowd out newer orders.
- Locks are short-lived and self-cleaning; expired locks are pruned atomically before each acquisition attempt.
- Shipping rates are cached via transients (30-minute TTL) to minimize outbound API calls during checkout.

### Separation of Concerns

The API client knows nothing about WooCommerce orders. The status sync knows nothing about order submission. The fulfillment handler owns both event-driven submission and cron-based retry, but knows nothing about status polling. Each component is independently testable and interacts only through order meta and the API client interface.

## Reliability and Concurrency Guarantees

### Atomic Locking

Both order submission and status sync acquire per-order locks using `INSERT IGNORE` into `wp_options`. This is a single atomic SQL statement -- only one process wins the insert. Locks carry an expiry timestamp. Before acquiring, expired locks are cleaned up with a `DELETE WHERE option_value < NOW()` query (also atomic, no SELECT-then-DELETE race).

- Submission locks expire after 5 minutes.
- Sync locks expire after 2 minutes.

### Idempotent Submission

Order submission is protected by four layers:

1. **Meta check** -- `_kunaki_submitted = yes` in order meta skips immediately.
2. **Fallback marker check** -- When Kunaki accepts an order, its Kunaki Order ID goes into a durable marker in `wp_options` before the order is saved, and the marker is deleted once the order is saved as sent. If the save fails, or the process dies first, the marker is still there: on the next trigger it is detected, meta is restored, and the order is not resubmitted. The restore also sets what a send saves with the ID, where the order doesn't have it yet: whether every item on it is a Kunaki disc (which decides auto-complete) and the shipping address it was sent to (for the "address changed" warning), from the order as it is then, and when it was sent, from the send's record when there is one. A Retry writes no send record, so an order restored after a Retry has no send time and is left out of the delivery estimate, as an order whose ID was entered by hand is.
3. **Atomic lock** -- `INSERT IGNORE` ensures only one concurrent process proceeds.
4. **Post-lock re-check** -- After acquiring the lock, the order and its durable marker are read again from the database, past WooCommerce's order cache, to catch any submission another process completed between the initial check and lock acquisition.

### Failure Recovery

WooCommerce doesn't report a database write that failed: `$order->save()` and `$order->save_meta_data()` return as if it had worked. So after each save that must not be lost (an order marked sent, a failure recorded, a durable marker restored), the plugin reads the order back from the database, past the cache, and treats a save that didn't land like one that threw.

When the Kunaki API accepts an order, the plugin first writes a durable marker (`_kunaki_submitted_{order_id}`) directly to `wp_options` via `INSERT IGNORE`, storing the Kunaki Order ID. Then it saves the Kunaki Order ID on the order, on its own, and reads it back, trying twice. Only then does it mark the order sent, and reads that back too: if `$order->save()` throws or doesn't land, it attempts `$order->save_meta_data()` as a narrower fallback. Once the order reads back as sent, the marker and the send record are deleted. Until then both stay: if a save fails or the process dies, the next retry cron run finds them and marks the order sent from the marker, as does any send of that order before then, or a Retry. Nothing sends it again. The marker survives lock expiration. If the marker can't be written and a save fails too, the lock is deliberately retained to block further attempts until manual intervention. When an order is later marked sent from its marker, the Kunaki order ID is saved and read back first, and only then is the order marked sent: an order marked sent without its ID is one nothing looks at again, so the ID in its marker would never be read.

### Automatic Retry

When the Kunaki API returns an error or the HTTP request fails, the plugin records structured failure metadata on the order (error message, timestamp, attempt count) and releases the lock. A separate WP-Cron event (`kunaki_wc_retry_failed_orders`) runs on the same interval as the status sync and retries eligible orders automatically.

- **Linear backoff** -- Each retry waits `attempts * 15 minutes` since the last failure before retrying.
- **Configurable limit** -- The failure that uses up the configured max attempts (default: 3) marks the order exhausted there and then, with an order note and, if alerts are on, an alert. A failure that doesn't use an attempt (an open circuit, including a send turned away after a failed probe, an unreadable password) never does.
- **Permanent failure detection** -- Errors that will never self-resolve (e.g., missing Kunaki shipping method on the order) are immediately marked as exhausted without consuming retry attempts.
- **Shipping chosen at Retry** -- An order with no Kunaki shipping choice (placed while the plugin was inactive, or created by hand) is never sent automatically, and its message says that Retry will use the cheapest option Kunaki offers for its address. Clicking Retry looks the options up, sends the order with the cheapest, and records the option, its delivery time and its price in an order note. If the lookup fails, nothing is sent, the reason is shown next to the button, and the order stays listed. An order that failed this way under an earlier version shows the new message on the first click and is sent on the second. Nothing automatic ever chooses shipping.
- **A held order waits for Retry** -- An order under "Action needed" (out of retries, failed permanently, or held because Kunaki may already have it) is sent only by Retry. Moving it to another status and back to Processing queues it like any order, but the queued submission leaves it as it is and adds a private order note saying it was not sent and why. Earlier versions sent it.
- **Decided on the order as it is now** -- The retry cron loads its batch once, so before acting on each order it reads that order again from the database. An order that a Retry has sent since, that another process is sending at that moment, or that is no longer in "processing" is left alone.
- **Retry while the order is being sent** -- If a send of the order started in the last 5 minutes (a second click, or the retry cron) and hasn't recorded a result yet, or a Kunaki order ID is being checked for the order, Retry changes and sends nothing, and says so.
- **Interrupted send** -- A send that dies while it waits for Kunaki (a worker the host kills, a fatal error, a restart) is never sent again automatically, not even by a status change back to Processing, because Kunaki may already have the order and would make and bill it twice. Until a Retry records its result, the order is held under "Action needed" with a message saying when the Retry was started. The retry cron and the queued submission after payment record each send in `wp_options` instead, and delete the record once the result is saved. A record left behind means the send died: the next retry cron run (or any send of that order before it) holds the order with a message saying when the send started, and, if alerts are on, sends an alert. The message and the alert say what to do: check your Kunaki account; if Kunaki has the order, don't retry, but enter its Kunaki order ID on the order page (see "Kunaki already has the order"); if it doesn't, retry. A new order whose first send dies is listed this way too; earlier versions left it with no record at all. A success answer from Kunaki with no order ID is held the same way, straight away: Kunaki has most likely made the order, and there is no ID to look it up by. A send that dies after Kunaki answered with an order ID isn't held: that ID went into the order's durable submitted marker first, so the next run marks the order sent instead. A send that times out waiting for Kunaki is still retried. A Retry that fails in a way that can be retried goes back to automatic retries with a fresh budget.
- **Kunaki already has the order** -- The Kunaki Fulfillment box of an order whose send failed, or is held, has a field for its Kunaki order ID, for when you find the order in your Kunaki account. Type the ID and click **Record ID**. The plugin asks Kunaki about that ID first and changes nothing unless Kunaki answers with a status for it. An ID Kunaki doesn't know, one Kunaki declined, and one another order already has are refused, with the reason shown beside the button. Another order has an ID when it is recorded on that order, whatever its status and in the trash too, or when it is still only in that order's durable submitted marker. Kunaki isn't asked at all while the saved password can't be decrypted (see "Credential validation"). Once recorded, the order is marked as sent under that ID: nothing sends it again, and status sync, the tracking email and auto-complete work as for any sent order. Recording works whatever the order's status, though tracking is only checked while the order is Processing. Moving a held order to another status and back to Processing doesn't send it (see "A held order waits for Retry"): it stays held until you click Retry or record its ID. The check and the save happen under the order's submission lock, so the retry cron and Retry leave the order alone meanwhile. The ID is written to the order's durable submitted marker before the order is saved, so a save that is lost can't lead to a second send: click **Record ID** again, or the next send of that order marks it sent instead of sending it. The ID is saved on the order before the order is marked as sent. If that save is the one that is lost, the order stays as it was, held or retrying, with the field still on its page. Kunaki's answer says only that the ID exists, not whose order it is, so check the ID against your Kunaki account. The answer beside the button names the ID that was recorded and the status Kunaki reports for it: a status you don't expect of this order is the sign of a wrong ID. An order note records the ID and who entered it.
- **A wrong Kunaki order ID was recorded** -- The order page can't change an ID once it is recorded. Change it with WP-CLI, with the WooCommerce order's ID in place of `123` and the right Kunaki order ID in place of `567129`:

  ```bash
  wp eval '$order = wc_get_order( 123 ); $order->update_meta_data( "_kunaki_order_id", "567129" ); foreach ( array( "_kunaki_order_status", "_kunaki_tracking_type", "_kunaki_tracking_id" ) as $key ) { $order->delete_meta_data( $key ); } $order->save();'
  ```

  The order stays marked as sent throughout, so nothing sends it to Kunaki. The command also clears the wrong order's status and tracking details, so the next status sync reads the right order's. If the wrong order had already shipped, the customer was emailed its tracking code, and an order with only discs on it was completed. Tell the customer, and move the order back to Processing: it is marked as sent, so the move sends nothing, and the next sync emails the right code. The command doesn't ask Kunaki about the new ID or check it against your other orders, so check it against your Kunaki account first.
- **Marked sent with no Kunaki order ID (earlier versions)** -- In earlier versions, an order whose Kunaki order ID the database failed to save, while it saved the rest, could be marked sent with no ID. Such an order has no Kunaki box and isn't on the Failures page, and status sync never checks it, so its customer gets no tracking email. Its ID is in its durable submitted marker. To list such orders, with each one's Kunaki order ID:

  ```bash
  wp eval 'global $wpdb; foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( "_kunaki_submitted_" ) . "%" ) ) as $row ) { $order = wc_get_order( (int) substr( $row->option_name, 18 ) ); if ( $order && "yes" === $order->get_meta( "_kunaki_submitted" ) && "" === $order->get_meta( "_kunaki_order_id" ) ) { echo $order->get_id() . " " . $row->option_value . "\n"; } }'
  ```

  For each one, set the ID with the command under "A wrong Kunaki order ID was recorded", then delete the marker, with the order's ID in place of `123`: `wp option delete _kunaki_submitted_123`. Status sync checks it from then on, while it is Processing. The ID is also in a log line, "CRITICAL — Kunaki order created but save failed", if the log is still kept: WooCommerce deletes logs after 30 days by default.
- **No Kunaki Product ID left** -- Retry on an order where no item has a Kunaki Product ID any more (the product was deleted or its ID removed) sends nothing and holds the order with that reason.
- **Credential validation** -- If the stored password cannot be decrypted (e.g., after salt rotation), submission, retry, status sync, and recording a Kunaki order ID all bail early without making API calls or burning retry budgets. The waiting orders are sent once the password is saved again. With alerts on, you get one alert when this starts (see [Alerts](#alerts)).
- **Durable failure markers** -- If failure metadata fails to persist (e.g., database instability), a `_kunaki_failed_{order_id}` marker is written to `wp_options`. If that can't be written either, an automatic send keeps its send record, so the next retry cron run holds the order with an alert instead of losing it. A marker is only deleted once the order it restores is saved, or once the order is saved as sent (by a send, or from its durable submitted marker): restored after that, the failure would land on a sent order. The retry cron recovers these orphaned markers at the start of each run, then holds the orders whose `_kunaki_sending_{order_id}` send record outlived the send (see "Interrupted send"). A marker for a permanent failure is restored as permanent, with what its message promises about Retry intact, so an order that is waiting for a person is not retried.
- **Idempotent** -- Retries go through the same `handle_order_processing` path with its full locking and deduplication guarantees.

### Catching Up After Deactivation

While the plugin is inactive nothing listens for an order reaching Processing, so an order paid in that time is never queued and leaves no trace. The plugin records when it is deactivated and when it is activated again. The next retry cron run, about a minute after activation, scans the Processing orders paid in between, looking back at most 30 days. The scan reaches five minutes either side of the gap: back, for an order paid just as the plugin went inactive whose submission was queued too late to be handed over, and forward, for a checkout that was already under way at reactivation. A second, much smaller pass on a later cron run covers what was paid in those five minutes after the first pass began, and the scan is finished after that. An order is picked up only if it contains a Kunaki product and has no Kunaki record at all: no order meta, no durable marker, no lock and no queued submission.

| The order found | What happens |
|---|---|
| Has a Kunaki shipping choice and was paid under 24 hours ago | Sent automatically by the retry cron, without using up a retry attempt |
| Has a Kunaki shipping choice and was paid 24 hours ago or more | Held under "Action needed" until you click Retry, in case you already fulfilled it by hand |
| Has no Kunaki shipping choice (placed while the plugin was inactive) | Always held. Retry sends it with the cheapest Kunaki option for its address (see [Automatic Retry](#automatic-retry)) |

An order that was already waiting for an automatic retry when the plugin was deactivated is treated the same way. That covers an order whose submission was still queued and was handed over at deactivation, and one part-way through its retries. If the plugin was inactive for less than 24 hours, the retry cron sends it as before. If it was inactive for 24 hours or more, the retry cron holds it under "Action needed" instead, in case you fulfilled it by hand in the meantime. This goes by how long the plugin was inactive, not by how long the order has waited: an order waiting on a Kunaki outage or an unreadable password is still sent when that clears, and a short deactivation in the middle doesn't change that. A long one isn't forgotten either: if the plugin is switched off and on again soon after coming back from 24 hours or more inactive, or deleted and reinstalled, the orders that waited through the long break are still held.

When orders are held, a notice in wp-admin says how many and links to the Failures page. With alerts on, you also get one alert for the orders a cron run holds, however many there are. It gives the same count and the same link. The alert is owed until it has been raised: if the cron run dies before it gets that far, the next run raises it, and if the plugin is deactivated before it goes out, it is raised again after reactivation for any held orders nobody has looked at.

The scan never calls Kunaki. It writes the same failure record as any other unsent order, so submission still goes through `handle_order_processing` with its lock and duplicate checks, and running the scan twice changes nothing.

Limits:

- With no record of a deactivation, nothing is scanned, and waiting orders are retried however long the plugin was inactive. That covers a first install, the first update from 1.4.0 done by deactivating first, and a plugin that went inactive without WordPress running its deactivation hook (its files removed by hand).
- An order that returned to Processing during the gap but was first paid before it is not found, because the scan goes by paid date.
- A customer who paid another shipping method for faster delivery gets Kunaki's cheapest option when you click Retry. To send it another way, place that order with Kunaki yourself. Kunaki bills its own shipping price whatever the customer paid.
- Moving a held order out of Processing and back sends it if it has a Kunaki shipping choice, as it would any other unsent order.
- An order whose discs were all refunded while the plugin was inactive is not picked up.
- An order handed over for automatic sending waits like any other if Kunaki is unreachable or the password can't be read, and is sent when that clears.
- An order the scan can't read is tried again on the next two cron runs. If it still can't be read it is skipped, with an error in the log that names it. That includes an order WooCommerce itself fails to load.
- A request that began before reactivation and pays an order more than five minutes after it is not covered.
- The Failures page lists the newest 50 orders. After a long break with more held orders than that, older ones appear as those are cleared. The dashboard widget's count is complete.

### API Circuit Breaker

When the Kunaki API suffers sustained outages, the circuit breaker prevents the plugin from hammering the endpoint with requests that will time out. It tracks consecutive infrastructure failures (HTTP errors, non-200 status codes, XML parse errors) across all API callers — order submission, status sync, and shipping rate lookups.

- **Closed** (normal): all requests proceed. A counter tracks consecutive failures.
- **Open** (tripped): after the configured failure threshold (default: 5), all API calls return immediately with a `WP_Error`. Cron handlers (retry queue, status sync) stop their batch loops until the cooldown has passed, avoiding pointless lock churn. An admin notice alerts the store owner.
- **Half-open** (probe): after the cooldown period (default: 5 minutes), one request is allowed through. Cron handlers send it too, so a store with no checkout traffic still recovers. An atomic claim ensures concurrent requests can't all probe at once. If it succeeds, the circuit closes. If it fails, the circuit re-opens for another cooldown period. An order is never the probe (see below).

API business logic errors (Kunaki `ErrorCode != 0`) do not count toward the threshold — they indicate the API is responding, not that it's down.

When the circuit is open, order submission failures do not increment the retry attempt counter, preserving the retry budget for when the API recovers.

An order is never the probe. A failed order send can't tell "Kunaki is down" from "Kunaki turns this order down", so when a probe is due, the plugin first asks Kunaki for shipping rates of an example product (`PX00LRNY2H`, the one in Kunaki's API documentation, to a fixed US address: nothing of the store's, no credentials), and sends the order only if Kunaki answered:

- **Kunaki still down:** the lookup fails, the circuit re-opens, and the order is not sent. An order that was already retrying is left exactly as it was: same attempts, same error, same last attempt time, no new note. An order not yet retrying (a new one, or one you clicked Retry on) is told why: "Kunaki is still not answering (…), so this order was not sent. It is retried automatically once Kunaki answers."
- **Kunaki back:** any answer to the lookup closes the circuit, even an error (an unknown product is answered too), and the order is sent. If Kunaki then fails that one order, the failure counts like any other, so an order Kunaki keeps failing on its own is held with its alert after its attempts, and the orders behind it go out.
- **The recovery alert:** the lookup closes the circuit quietly. It shows Kunaki answers rate lookups, not that it takes orders. The recovery is announced once another request succeeds after it: an order sent, a status check, or a customer's rate lookup. So Kunaki answering lookups while it still fails every order doesn't read as a recovery.
- **How long it waits:** the lookup goes out in place of the order, so it is given as long to answer: 30 seconds, not the 10 a customer's rate lookup gets. A Kunaki that is too slow for a cart but still takes orders doesn't fail the probe. One send can therefore take up to 60 seconds when a probe is due, which is also how long a Retry click can wait then.

Earlier versions sent an order as the probe: during an outage it used one of its attempts on every retry run until it was held.

### Alerts

Failed orders and outages show up in WordPress admin, but nobody sees them there overnight. With **Enable Alerts** on, the plugin sends an email, a Slack message, or both when:

- **An order runs out of retries.** It still wasn't accepted after the configured number of attempts.
- **An order fails in a way retrying won't fix**, such as having no Kunaki shipping method. It needs a person straight away.
- **It isn't known whether Kunaki has an order.** A send of it died while it waited for Kunaki, or Kunaki answered success without an order ID. It isn't sent again automatically. The alert, "Check Kunaki for order #…", says what to do if Kunaki has it and if it doesn't. For a send that died, it goes out at the first retry cron run after the send's 5-minute lock has expired; for an answer without an ID, straight away.
- **Kunaki declines an order.** The order is moved to on-hold. Resubmitting it creates a new Kunaki order, which is billed separately.
- **Orders paid while the plugin was inactive are waiting for you.** One alert covers every order a catch-up scan run holds, so a long break doesn't send one per order. It says how many are waiting and links to the Failures page. It isn't sent if someone has opened that page first, and if it can't be delivered it's sent again an hour later, up to three times.
- **Kunaki's API goes down** (the circuit breaker trips), and again **when it recovers**.
- **The saved Kunaki password can't be read**, usually because the WordPress security salts changed. No orders are sent until it's entered again. They wait without using up retries, so none of the alerts above would fire.

Each order alert names the order, says what went wrong, and links to it. Alerts are sent in the background through Action Scheduler, so checkout never waits on email or Slack. If an alert can't be queued, it's sent straight away instead of being lost.

An unstable API doesn't flood you. There is one outage alert per outage, however often the circuit trips and re-trips. The recovery alert waits 15 minutes and is only sent if the API is still up then. It is only queued once a request other than the plugin's own probe has succeeded: Kunaki answering the probe's rate lookup while it still fails every order isn't a recovery. For the same reason, a queued recovery alert isn't sent if the circuit has tripped again in those 15 minutes and only the probe's lookup has closed it since: it is still the same outage, and the recovery is reported once a request succeeds. If an outage lasts more than a day, you get a reminder. If an outage alert can't be delivered, it's sent again at the next failed check. That includes an alert that fails before it is sent, because another plugin's code throws while the message is put together. If an order or password alert can't be delivered, it's sent again an hour later, up to three times. An alert that is still queued when someone deals with the problem isn't sent: the order was retried, cancelled or refunded, or the password was saved again. An order alert that falls due while the order is being sent waits until the send is over, then goes out only if the order still needs you and no newer failure has raised its own alert.

For other integrations, the plugin fires public actions after each change is saved: `kunaki_wc_order_needs_attention( $order_id, $reason, $message )`, where `$reason` is `retries_exhausted`, `permanent_failure`, `declined` or `interrupted_send` (it isn't known whether Kunaki has the order: a send died while it waited for Kunaki, or Kunaki answered success without an order ID), plus `kunaki_wc_circuit_breaker_opened`, `kunaki_wc_circuit_breaker_closed`, `kunaki_wc_password_decrypt_failed` and `kunaki_wc_catch_up_orders_held( $count )`. The last fires at the end of a retry cron run when orders have been held that it hasn't reported yet, with that number as `$count`; an order held that way doesn't fire `kunaki_wc_order_needs_attention`. An exception thrown by a listener is caught and logged, so it can't interrupt fulfillment.

### Email Duplication Prevention

The status sync saves all meta and status changes via `$order->save()` before adding any customer-facing order notes. If `save()` fails, no notes are persisted and the next cron run retries from a clean state. To handle the crash window between a successful `save()` and `add_order_note()`, pending notes are stored in order meta atomically with the status change. If the process dies after save but before the note is sent, the next cron run detects the pending note, delivers it, and clears the flag. It looks for pending notes whatever the order's status: the save that writes them also completes a shipped order with only discs on it, or puts a declined one on hold, and WooCommerce sends the Completed email from inside that save. Those orders are checked first in each run, since sending their notes doesn't call Kunaki.

All critical state transitions are deterministic and replay-safe.

## Security Considerations

### Encryption at Rest

The Kunaki password is encrypted using AES-256-GCM before storage in `wp_options`. The encryption key is derived from WordPress's `AUTH_SALT` via SHA-256. Each encryption generates a fresh 12-byte random nonce. The stored value is `base64(nonce || tag || ciphertext)`.

If decryption fails (typically after salt rotation during site migration), the plugin sets a persistent flag, displays an admin notice prompting the user to re-enter their password, and fires `kunaki_wc_password_decrypt_failed` once, which sends an alert if alerts are on. The flag clears itself if the password can be decrypted again, for example after the previous salts are restored.

The password is encrypted by a `pre_update_option` filter whenever the option is saved. Nothing decrypts it as the option is read: `get_option( 'kunaki_wc_password' )` and `wp option get kunaki_wc_password` return the stored, encrypted value, and only the plugin's own `kunaki_wc_get_password()` returns the password. So whatever reads options without knowing about this one (a REST route, an export, another plugin) gets nothing it can use. A value that is saved back as it was read, by an options import or WordPress's all-options screen, is left as it is and not encrypted a second time. That holds for this site's own value only. An encrypted value exported from another site, or from before a change of salts, can't be told from a long password: it is saved as a new password, with a warning in the WooCommerce log, and Kunaki will reject it until the password is entered again. No plaintext password is stored in the database at any point after initial save.

### Credential Handling

- Credentials appear in API payloads only for authenticated operations (order submission and status polling). Shipping rate lookups are unauthenticated.
- All API request/response logging automatically redacts `<UserId>` and `<Password>` XML elements before writing to the WooCommerce log.
- The settings page never sends the saved password to the browser. The field is always blank, and submitting it blank keeps the saved password.
- The saved password and the Slack webhook URL are not listed in WooCommerce's REST API. WooCommerce lists every settings page there (`/wc/v3/settings/kunaki`, and the same under `/wc/v2` and `/wc-analytics`) with each option's saved value, for anyone who may manage WooCommerce and for any API key of theirs, a read-only key included. The plugin takes both off that list, so they can't be read or set there. Set them on the settings page, or with `wp option update`, which encrypts the password the same way.
- WooCommerce before 11.1.1 has one more route, `/wc-admin/options`, which returns any option by name to an administrator and to any API key of theirs, a read-only key included. Asked for the password, it returns the encrypted value, which is no use without the site's keys. It does return the Slack webhook URL, which is stored as it is. From 11.1.1 the route refuses both.

### Text From Kunaki

What Kunaki's API returns is not trusted to be plain text. Error messages, order IDs, statuses and tracking details have any markup removed as they are read, before they are stored or shown.

A tracking code and its carrier go into the customer's shipping email only when they are made of letters, digits, spaces and hyphens, up to 64 characters each. WooCommerce prints a customer note into its email as it is, and makes a link of any web or email address in it. If only the carrier's name doesn't fit that (`U.S. Postal Service` has dots), or Kunaki names no carrier (it sends nothing, or `NA`), the code is emailed on its own. If the code doesn't, neither is emailed, and the customer is still told the order shipped. Either way what Kunaki sent is kept on the order, the code and any carrier are shown as text in its Kunaki Fulfillment box, and an order note tells you if anything was left out.

A shipping option's name and delivery time are kept exactly as Kunaki sent them, because the name is sent back with the order and has to match. WooCommerce removes markup from both where it shows them, and the plugin escapes both in its own order note, the one that names the option a Retry chose.

## Testing Strategy

The test suite runs entirely outside WordPress. No WordPress installation, no database, no WooCommerce runtime. All WordPress and WooCommerce functions are stubbed using [Brain Monkey](https://github.com/Brain-WP/BrainMonkey), and object dependencies are mocked with [Mockery](https://github.com/mockery/mockery).

This isolation strategy means tests execute in seconds, run in CI without infrastructure, and validate plugin logic without conflating it with WordPress behavior.

921 unit tests cover:

| Area | What's Validated |
|------|-----------------|
| API Client | XML request construction, response parsing, HTTP error handling, HTML-wrapped response extraction, credential injection, the supported-country list and its filter, markup removed from the text Kunaki returns while a shipping option's name is kept as sent, the saved password decrypted for the request, an order never sent as the circuit breaker's probe: the rate lookup sent first when one is due (nothing of the order's in it, no password), the order sent after it whether Kunaki answered with rates or an error, nothing sent while another process has the probe, and an order turned away after a failed lookup told the lookup's error, the probe's lookup given as long to answer as the order, and a customer's rate lookup still given the shorter time |
| Order Fulfillment | Duplicate submission prevention across all four layers, atomic lock acquisition and release, a re-check after the lock that reads the order and its durable marker past WooCommerce's cache, a retry cron that decides on each order as it is now rather than as its batch loaded it (still processing, and not being sent by another process at that moment), meta storage, mixed cart detection, fallback marker recovery, reading the order back after each save that must not be lost (a write the database lost without an error is handled like one that threw), failure meta recording and cleanup, auto-retry with backoff, exhaustion handling, orphaned failure recovery (a permanent failure stays permanent), the record of each automatic send (written just before the request, deleted only once its result is saved) and holding an order whose send died, whoever meets the record first (marking it sent instead when its durable submitted marker is there, and never undoing the hold from a queued submission that threw), retry logic, the three outcomes for an order paid while the plugin was inactive, holding an order that was already waiting when the plugin went inactive for a day or more, leaving refunded discs out of what is sent, and taking an order with nothing left to send off the failure lists, and recording the Kunaki order ID of an order Kunaki already has: asking Kunaki about it under the order's lock, refusing an ID that isn't confirmed, was declined or belongs to another order without changing anything, writing the durable marker before the order is saved and keeping it when that save is lost, a second click that then records it without asking again, an ID already on record from a send winning over the one typed, leaving Kunaki's status for status sync to save, the field in the order's Kunaki box (no name, not a submit button, shown whatever the order's status), asking Kunaki nothing while the saved password can't be decrypted (the first read of it included, and without stopping an ID that is already in the durable marker), handing back the status Kunaki reported once the order is saved, deleting a failure's durable marker with the others whenever an order is saved as sent, saving the Kunaki order ID and reading it back before the order is marked sent (so a lost write of the ID leaves the order held, and a second click records it), refusing an ID that an order in the trash has, or that is only in another order's durable marker, an order note that can't be added never undoing a restore, and reading the order past the cache under the lock, and a send that Kunaki accepted writing its durable submitted marker before the order is saved, saving and reading back the Kunaki order ID before marking the order sent (a lost write of it leaves the order unsent, with its ID in the marker), and keeping the send record until the order reads back as sent, so the next retry cron run, a status change or Retry marks it sent from the marker without sending it again (including when the marker's first insert fails and its second, after a lost save, works: the lock is released and nothing is logged as catastrophic), and resubmitting a declined order past a durable submitted marker left with the declined ID (a new Kunaki order is sent), while a marker with another ID is kept and the order marked sent from it, and an order marked sent from its durable submitted marker getting what a send saves with the ID where it doesn't have it (whether every item is a disc and the address hash, from the order as it is, and the send time from the send record, none without one), keeping a key its send saved, and no send time on Record ID's own path, even with a send record left, and a Resubmit of a declined order clearing the declined send's address hash, so an order marked sent from its durable submitted marker after it has the address as it is now, an order already retrying that the open circuit turns away left exactly as it was (no attempt, no hold on its last attempt, its error, last attempt time and notes unchanged), an order not yet retrying or a Retry told why when Kunaki is still down, an unreadable password still replacing a retrying order's message, and an order Kunaki fails after the probe's lookup using its last attempt and held with its alert |
| Order Status Sync | SHIPPED/DECLINED/PENDING transitions, tracking info extraction, a tracking code that isn't one kept out of the customer's email, a code emailed on its own when the carrier's name can't be or there is none, auto-completion logic for pure-Kunaki vs. mixed orders, save-before-notify ordering, notes left pending found whatever the order's status and checked first |
| Shipping Method | Rate calculation, Kunaki product filtering, transient cache hit/miss, state/province handling for US/CA vs. international, country name resolution |
| Product Meta | 10-character alphanumeric validation, capability checks, admin column rendering, safe handling of absent POST fields |
| Logger | Debug gating based on settings, log level routing, structured JSON context, invalid UTF-8 fallback |
| Retry Queue | AJAX handler permission and input validation, `prepare_for_retry` guard clauses, admin page hook registration, choosing the cheapest Kunaki shipping at Retry for an order that has none, with Kunaki's name and delivery time for it escaped in the order note, leaving the order untouched when that lookup fails, Retry on an order whose discs were all refunded or whose products have no Kunaki ID, an order held with a message while its Retry is under way, so one that is interrupted stays listed, a Retry that writes and sends nothing while another send of the order, or a check of its Kunaki order ID, holds its lock, Retry on a declined order whose products have no Kunaki ID left, and holding an order on the failure that uses its last attempt (not on one that uses no attempt, and with no alert or exhausted note until that is saved), and the Record ID request: its own nonce, the capability check, a bad order ID, what was typed passed on as it is instead of cleaned up, the reason passed back when nothing was recorded, and an answer that names the ID as it was recorded and the status Kunaki reports for it (no status when Kunaki wasn't asked again) and says whether tracking will be checked |
| Catch-Up Scan | Recording the inactive window, the paid-date query with its 30-day cap and its five minutes either side, the second pass after reactivation, the 24-hour rule measured when the scan runs, holding orders with no Kunaki shipping choice, every reason an order is left alone, an order WooCommerce can't load, batching, the lock, a window that changes mid-scan, the admin notice, one report per cron run for the orders it holds (also when the run that held them never got to report), that the activation and deactivation hooks record the window, recording it when WordPress's older update screen switches the plugin off and on without either hook, and that a short break after a long one leaves the long one on record |
| Alerts | Master and channel switches, background queueing, one alert per outage however the API flaps, delayed recovery alert, no recovery alert (and the outage still flagged) while only the circuit breaker's probe lookup has closed the circuit, resending an order or password alert that wasn't delivered, treating an alert that throws while it is built as not delivered, dropping an alert for an order that was cancelled or refunded, putting off an order alert while the order is being sent and checking it again once the send is over (not sent if a newer failure since raised its own alert), the unreadable-password alert, one alert for all the orders a catch-up scan holds, the message for each order case (an interrupted send's says what to do whether or not Kunaki has the order), error text capping, admin email fallback, Slack URL allowlist, and that each event only fires after its change is saved, and an interrupted send's alert saying to enter the Kunaki order ID instead of completing the order by hand |
| Circuit Breaker | State transitions (closed/open/half_open), threshold and cooldown configuration, error classification (infrastructure vs. business logic), probe recovery, `probe_due()` (claims nothing, false while another probe is in flight), the probe lookup closing the circuit without reporting a recovery until another request succeeds (once, after failures too, not on a second lookup, not when another request had already closed it, and cleared by a trip), admin state reporting |
| CLI Command | Dry-run listing, limit enforcement, sync dispatch, empty-queue handling |
| Delivery Estimator | Transit day parsing, business-to-calendar conversion, percentile statistics, transient caching, date range formatting, end-to-end estimate generation |
| Dashboard Widget | Hook registration, capability gating, zero/mixed-state count rendering, leaving a sent order out of "Action needed", circuit breaker warning display, manufacturing time stats, URL generation |
| Settings | Settings field definitions, sanitization callbacks, defaults and range enforcement, the password and the Slack webhook URL kept off the list WooCommerce offers through its REST API |
| Shipping Packages | Mixed cart splitting, per-package rate filtering, destination preservation, package naming, contents_cost recalculation, multi-package splitting, unsupported-country and outage messages on classic and block checkout |
| Order Queries | Every order query works under legacy storage as well as HPOS (no `meta_query`, which WooCommerce ignores without HPOS) |
| Bootstrap | Shipping method registration, hook registration, singleton orchestrator, admin asset loading per screen, a nonce of its own for each admin action |
| Uninstall | Order history, product links and the record of when the plugin was inactive kept by default, locks, cached rates and what the update checker stored always removed, all data removed when the store opts in |
| Updater | Building the update library's checker for this repository from the library version in `vendor/` (not a newer one another plugin has loaded), finding that library beside the plugin file and naming its two classes in the order they are built, loading what the checker is made of, and what it builds every time, before it is built, so that a library with one of those missing is turned down while nothing is hooked into WordPress yet (and one that only lacks its optional debug panel is not), offering only a release that carries the built ZIP (never a source archive, a tag or a branch), setting both limits before the checker exists so that one which fails part-way is limited too, a ZIP name that matches what the release workflow builds, doing nothing when the library is missing, a library that throws never taking the plugin down, the note on the Plugins page when update notices are off and why, what "Check for updates" says when the newest release has no ZIP, that the installed library is the pinned version and has the classes, methods and names the plugin relies on, and that the main file starts it whether or not WooCommerce is active and after its own deactivation hook |
| Release Check | The check a release ZIP has to pass before it is published: refused when its version isn't the tag's (the plugin header and `KUNAKI_WC_VERSION` have to agree with each other, in a pull request too, and with the tag at a release), without the updater file, without the update library (what `git archive` or a build that leaves `vendor/` out would produce), with any PHP file of that library missing, changed or added compared with the copy Composer installed, or with the library at any commit but the one that was read and tested; that a library at another commit, at one Composer didn't record, or with changed code is refused before any of it runs; that the library is loaded through the plugin's own code, so a plugin that has stopped finding or loading it, or that asks it for a part it doesn't have, is refused as well; that the library Composer installs today is the commit that was read; that the release workflow runs the check on the ZIP it built, with the tag, before publishing it; and that it publishes a tag that isn't a plain version number as a pre-release, which stores are never offered |
| Workflows | Every GitHub workflow in `.github/workflows/`, one that is added later included, read as text and, for the build, run: every action pinned to a full commit ID with its release named beside it, and a release running only commits that CI runs too (a pull request never runs the release workflow); CI's jobs given a token that can only read the repository, and no workflow but the release given one that can write (the release's only to the repository's contents); the release checkout not keeping the token that can write; the release ZIP, built by the workflow's own build step, leaving out a `specs/` folder at the top while keeping one of that name inside `vendor/`; and that a step these tests run is read to its end, past any blank line in it |
| Encryption | AES-256-GCM round-trip, invalid/corrupt input handling, salt rotation detection, that listeners are told once and can't break reading the password, reading the saved password decrypted, leaving a value alone when it is saved back as it was read (while still encrypting a new password that only looks encrypted), and a warning in the log when a saved value looks encrypted and this site can't read it |

```bash
composer install
composer test
```

Run a specific test file or filter by name:

```bash
composer test -- tests/Unit/APIClientTest.php
composer test -- --filter "shipped"
```

### Real-install checks

Mocks can't catch everything. For example, WooCommerce ignores `meta_query` on order queries unless HPOS is enabled, and that passed every unit test. `tests/e2e/` runs the plugin on a real WordPress and WooCommerce in Docker, under both HPOS and legacy order storage, with Kunaki's API faked:

```bash
tests/e2e/run.sh
```

It needs Docker, Python 3 and Google Chrome or Chromium, and takes a few minutes. CI also runs it on every pull request to `main`. See [tests/e2e/README.md](tests/e2e/README.md) for what it covers.

## Roadmap

These are planned or under consideration. No guarantees on timeline.

- **Webhook receiver** -- If Kunaki adds push notifications for status changes, replace polling with a webhook endpoint to eliminate sync latency.

## Contributing

Contributions are welcome. Please open an issue before submitting a pull request for non-trivial changes.

```bash
composer install
composer test
```

All pull requests must pass the existing test suite. New features should include corresponding tests.

## License

This program is free software: you can redistribute it and/or modify it under the terms of the GNU General Public License as published by the Free Software Foundation, either version 2 of the License, or (at your option) any later version.

See the [GNU General Public License v2.0](https://www.gnu.org/licenses/gpl-2.0.html) for the full text.

## Disclaimer

This software is provided "as is" without warranty of any kind, express or implied. Use at your own risk. This project is not affiliated with, endorsed by, or sponsored by Kunaki, WordPress, or WooCommerce.
