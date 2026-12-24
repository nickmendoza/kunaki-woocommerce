=== Kunaki WooCommerce ===
Contributors: mobilecodemedia
Tags: kunaki, woocommerce, fulfillment, cd, shipping
Requires at least: 5.8
Tested up to: 7.1
Stable tag: 1.7.0
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Integrates Kunaki CD/DVD manufacturing and fulfillment with WooCommerce — live shipping rates, automatic order submission, and tracking.

== Description ==

Kunaki WooCommerce connects your WooCommerce store to [Kunaki's](https://kunaki.com) on-demand disc manufacturing service. When a customer places an order containing a Kunaki-linked product, the plugin automatically submits it to Kunaki for manufacturing and shipping, then tracks the order and emails your customer their tracking number.

**Key Features:**

* **Live Shipping Rates** — Real-time Kunaki shipping options and prices displayed at checkout.
* **Automatic Order Submission** — Orders are submitted to Kunaki automatically when payment is received.
* **Order Tracking** — Polls Kunaki for status updates and emails customers their tracking number when shipped.
* **Product Linking** — Link any WooCommerce product to a Kunaki disc via its 10-character Product ID.
* **Mixed Cart Handling** — Handles orders with both Kunaki and non-Kunaki products, splitting them into separate shipments with independent shipping method selection.
* **Retry Queue** — Failed submissions are retried automatically with backoff. An admin page shows failed orders with error details and one-click retry.
* **API Circuit Breaker** — Detects sustained API outages and pauses requests to preserve retry budgets. Automatically recovers when the API comes back.
* **Email and Slack Alerts** — Optional alerts when an order needs you (it failed every retry, can't be sent until something is fixed, or Kunaki declined it), when orders paid while the plugin was inactive are waiting for you, when Kunaki's API goes down and comes back, and when the saved Kunaki password can't be read.
* **Catch-Up After Deactivation** — Orders paid while the plugin was inactive are found when you activate it again. Recent ones are sent. Older ones, and ones with no Kunaki shipping choice, wait under WooCommerce > Kunaki Failures for one Retry click.
* **Dashboard Widget** — At-a-glance order summary on the WordPress dashboard: fulfilling, action needed, and retrying counts.
* **Credential Encryption** — Your Kunaki password is encrypted at rest with AES-256-GCM.
* **WP-CLI Support** — `wp kunaki sync` for on-demand bulk status sync.
* **Delivery Estimates** — Shows estimated delivery dates at checkout, based on past manufacturing times.
* **Classic and Block Checkout** — Works with the classic cart and checkout pages and with the cart and checkout blocks.
* **HPOS and Legacy Storage** — Works with WooCommerce High-Performance Order Storage and with legacy order storage.

**Reliability:**

Kunaki has no order deduplication — every order submitted is manufactured, and there is no undo. This plugin uses atomic database locking and multi-layer duplicate prevention to ensure each order is submitted exactly once, even under concurrent cron executions or webhook retries.

**Third-Party Service: Kunaki**

This plugin connects to the [Kunaki](https://kunaki.com) API to submit orders for disc manufacturing, retrieve shipping rates, and check order status. The following data is sent to Kunaki's servers:

* Your Kunaki account credentials (email and password) for authenticated requests
* Customer shipping address for shipping rate quotes and order fulfillment
* Product IDs and quantities for order submission

No customer data is sent to Kunaki until an order is placed or shipping rates are requested at checkout. Shipping rate lookups do not require authentication and do not include customer identity.

Kunaki's website: [https://kunaki.com](https://kunaki.com)

**Third-Party Service: GitHub**

This plugin is distributed from GitHub. About twice a day, and when you open the Plugins or Updates screen, it asks GitHub's API for the plugin's latest release, so WordPress can offer the update. The request carries no account, order or customer data. Like any request WordPress makes, it shows GitHub your server's IP address and your site's URL. An update is downloaded from GitHub when you choose to install it.

GitHub's website: [https://github.com](https://github.com)

== Installation ==

1. Upload the `kunaki-woocommerce` folder to `/wp-content/plugins/`, or install directly through the WordPress plugin screen.
2. Activate the plugin.
3. Go to **WooCommerce > Settings > Kunaki** and enter your Kunaki publisher email and password. Set mode to **Test** for development or **Live** for production.
4. Under **WooCommerce > Settings > Shipping > Shipping Zones**, add "Kunaki Shipping" as a shipping method to the appropriate zone(s).
5. Edit any WooCommerce product and enter its Kunaki Product ID in the General tab.

== Frequently Asked Questions ==

= Do I need a Kunaki account? =

Yes. You need a [Kunaki](https://kunaki.com) publisher account with at least one product set up. The plugin uses your Kunaki credentials to submit orders and check status.

= What is Test mode? =

Test mode lets you verify your setup without manufacturing real discs. Orders are submitted to Kunaki's test endpoint. Make sure your payment gateway is also in test/sandbox mode when testing.

= How does shipping work? =

When you add "Kunaki Shipping" to a WooCommerce shipping zone, the plugin queries Kunaki's API at checkout for real-time shipping rates based on the customer's address and cart contents. Rates are cached for 30 minutes to keep checkout fast.

= What happens with mixed carts (Kunaki + non-Kunaki products)? =

The plugin splits the cart into separate shipping packages — one for Kunaki items (with Kunaki shipping rates) and one for everything else (with your regular shipping methods). Only Kunaki items are submitted to Kunaki. The order won't auto-complete until you handle the non-Kunaki portion.

= What if an order fails to submit? =

Failed orders are automatically retried with linear backoff (attempts × 15 minutes). After the configured maximum attempts (default: 3), the order is flagged for manual review. A flagged order is only sent when you click Retry: moving it to another status and back to Processing doesn't send it, and adds an order note saying so. You can also retry manually from the order edit page or the retry queue admin page. If an order failed or was held here but you find it in your Kunaki account, don't retry it: open the order, enter its Kunaki order ID in the Kunaki Fulfillment box and click Record ID. The plugin checks the ID with Kunaki, marks the order as sent, and tracking works as usual.

= What if Kunaki's API goes down? =

The built-in circuit breaker detects sustained failures and pauses all API calls. An admin notice alerts you. Once the API recovers, the circuit breaker automatically resumes normal operation and queued retries continue.

= What happens to orders paid while the plugin was deactivated? =

When you activate the plugin again, it looks for disc orders paid while it was off, going back at most 30 days. An order with a Kunaki shipping choice that was paid less than 24 hours ago is sent automatically. An older one waits under **WooCommerce > Kunaki Failures** until you click Retry, in case you already fulfilled it another way. An order with no Kunaki shipping choice (placed while the plugin was off) also waits. Clicking Retry sends it with the cheapest Kunaki shipping option for its address and records that choice in an order note. An order that was already waiting for an automatic retry when you deactivated the plugin is sent if the plugin was off for less than 24 hours, and waits for a Retry click if it was off for longer. A notice in wp-admin tells you how many orders are waiting. If alerts are on, one alert tells you too.

= Can I be told when an order fails? =

Yes. Under **WooCommerce > Settings > Kunaki > Alerts**, turn on alerts and choose email, Slack, or both. You'll get one message per order that needs you, one for all the orders found waiting after the plugin was inactive, one when Kunaki's API goes down and when it recovers, and one if the saved Kunaki password can't be read (for example after your site's security salts change). Alerts are off by default.

= How do I update the plugin? =

From version 1.5.0, updates appear in WordPress under **Dashboard > Updates** and on the **Plugins** page, like any other plugin. Version 1.4.0 and older are updated by hand, once: download the ZIP from the latest GitHub release, go to **Plugins > Add New > Upload Plugin**, upload it, and choose **Replace current with uploaded**. Your settings and order data are kept. Don't delete the plugin to update it. After an update, check on the **Plugins** page that the plugin is still active.

= Is my password stored securely? =

Yes. Your Kunaki password is encrypted using AES-256-GCM before being stored in the database. It is never stored in plaintext.

= Does this plugin work with HPOS? =

Yes. The plugin works with WooCommerce High-Performance Order Storage (custom order tables) and with legacy post-based order storage.

== Screenshots ==

1. **Settings** — Configure credentials, mode, sync interval, and debug logging under WooCommerce > Settings > Kunaki.
2. **Shipping Zone** — Add Kunaki Shipping as a method in any WooCommerce shipping zone for live rates at checkout.
3. **Product Linking** — Enter the 10-character Kunaki Product ID on any product's General tab.

== Changelog ==

= 1.7.0 =
* Feat: An order that failed or is held here, but that you find in your Kunaki account, can be given its Kunaki order ID on the order page: enter it in the Kunaki Fulfillment box and click Record ID. The plugin checks the ID with Kunaki, marks the order as sent under it, and tracking syncs as usual. An ID Kunaki doesn't confirm, one it declined, and one another order already has are refused, with the reason shown. The messages that told you to complete such an order by hand now say to enter its ID.
* Fix: A held order (under "Action needed") was sent to Kunaki again when its status was moved away from Processing and back. An order Kunaki already had was then made and billed twice. A held order is now only sent when you click Retry.
* Change: Moving a held order to another status and back to Processing sends nothing, and adds an order note saying so. If you resent held orders that way, click Retry instead.
* Fix: During a Kunaki outage, each automatic retry run could use up one attempt of a waiting order. A long outage ended with orders held and "could not be sent" alerts, after the outage alert had said they would be retried. The plugin now finds out whether Kunaki is back with a shipping rate lookup for an example product (nothing of your store's in it, and no password), not with an order. Until Kunaki answers, waiting orders are left exactly as they were.
* Change: The "Kunaki API recovered" alert waits until a request other than that lookup has succeeded: an order, a status check or a customer's rate lookup. Kunaki answering rate lookups while it still fails every order isn't reported as a recovery.
* Change: When that lookup is due, sending one order can take up to 60 seconds. So can a Retry click.
* Fix: An order Kunaki accepted could be marked as sent without its Kunaki order ID, when the database lost that one write. It then had no Kunaki box, wasn't on the Kunaki Failures page, and its tracking never synced. The ID is now saved and read back first, and the order is only marked as sent once it is there.
* Fix: A send or a Retry that was stopped just after Kunaki answered could end with the next Retry sending the order to Kunaki again. Kunaki's order ID is now recorded before anything else is saved, and the order is marked as sent from that record instead of being sent again.
* Fix: An order marked as sent from that record was missing details a normal send saves. Its page didn't warn that the address had changed after sending, it could be left Processing when Kunaki shipped it, and it was left out of the delivery estimate.
* Fix: If status sync was stopped just after it completed a shipped order, the customer never got the tracking note or its email. If it was stopped just after it put a declined order on hold, the order never got its "declined" note. The next sync now sends them, whatever the order's status.
* Fix: When Kunaki names no carrier for a tracking code (it sends `NA`), the customer's email and the order's Kunaki box show the code on its own, without "Carrier: NA" or a stray dash.
* Dev: `kunaki_wc_circuit_breaker_closed` doesn't fire when only the plugin's own rate lookup has closed the circuit. It fires once another request succeeds after it.

= 1.6.0 =
* Security: The saved Kunaki password could be read through WooCommerce's REST API by anyone who can manage WooCommerce, and with any API key of theirs, a read-only key included. It can't be read there any more, and it is now only decrypted where the plugin itself uses it. If someone who shouldn't have the password may have had such a key, change the password at Kunaki and save the new one in the settings.
* Security: The Slack webhook URL is no longer listed in WooCommerce's REST API either. Before WooCommerce 11.1.1, an administrator's API key can still read it another way, so keep WooCommerce up to date.
* Security: A tracking code and carrier name from Kunaki are only emailed to the customer when they are plain text (letters, digits, spaces and hyphens). If only the carrier's name isn't, the code is emailed without it. Whatever is left out is kept on the order, with a note telling you.
* Security: Kunaki's name for a shipping option is shown as plain text in the order note a Retry writes.
* Change: An automatic send that is interrupted while it waits for Kunaki (a process the host stopped, a fatal error, a server restart) is no longer sent again by itself, because Kunaki may already have the order and would make and bill it twice. The order is held on the Kunaki Failures page with a message saying what to check and, if alerts are on, a "Check Kunaki for order" alert.
* Change: An order that Kunaki says it accepted, but gives no order ID for, is held in the same way instead of being retried.
* Fix: A new order whose first send was interrupted was left with no record, so it wasn't listed and nobody was told. It is now listed and held.
* Fix: A new order Kunaki turned away could be left unlisted and never sent when the database lost the record of the failure.
* Fix: An order Kunaki accepted could be sent again after a status change, as a second billed order, when the database lost the record that it was sent.
* Fix: Saving WordPress's all-options screen no longer replaces the Kunaki password with its own encrypted form.
* Dev: `get_option( 'kunaki_wc_password' )` and `wp option get kunaki_wc_password` now return the encrypted value. Code that read the password that way has to call `kunaki_wc_get_password()`.
* Dev: The `kunaki_wc_order_needs_attention` action has a new reason, `interrupted_send`: it isn't known whether Kunaki has the order.

= 1.5.2 =
* Fix: An order could be sent to Kunaki twice, as two billed orders, when someone clicked Retry on it while the automatic retry was working through its list.
* Fix: The automatic retry could mark an order as needing you just after a Retry had sent it.
* Fix: A Retry that was interrupted (a request the host stopped, a fatal error, a server restart) left the order with no failure record, off the Kunaki Failures page, so it was never sent and nobody was told. It now stays listed, with a message saying when the Retry started and to check your Kunaki account before you retry it.
* Change: An order that was retrying automatically, and whose Retry is interrupted, now waits for a click instead of being retried automatically, because Kunaki may already have it.
* Change: Clicking Retry while the order is already being sent (a second click, or the automatic retry) sends nothing and says so.
* Fix: Retry on an order whose products no longer have a Kunaki Product ID says so, and keeps the order listed with that reason.
* Fix: An order whose last automatic attempt fails is marked as needing you straight away, with its alert, instead of showing "Retrying automatically" until the next retry run.
* Fix: An order alert that fell due while the order was being sent described the Retry in progress. It now waits until the send is over, and goes out only if the order still needs you.
* Dev: The `kunaki_wc_supported_countries` filter lets a store ship discs to fewer countries than Kunaki does.

= 1.5.1 =
* Fix: WordPress's older update screen switches the plugin off before an update and back on at the end, without telling the plugin either time. If the update was cut short, the plugin was left off with no record of when it went off, and orders paid before you switched it back on were never sent. The plugin now records it, and those orders are found like after any other deactivation. That screen is where the "View details" window's update button leads when the window was opened from Dashboard > Updates, and where "Update now" leads with JavaScript off.
* This fix protects updates from 1.5.1 onward. It doesn't cover the update to 1.5.1 itself, because 1.5.0 is the version running that update. After this one update, check on the Plugins page that the plugin is active.
* Not covered on a multisite network where the plugin is network-activated.

= 1.5.0 =
* Feat: Updates from GitHub appear in WordPress like any other plugin update, on Dashboard > Updates and on the Plugins page, with a "Check for updates" link. This is the last version you install by hand.
* Feat: Optional email and Slack alerts when an order needs you (it failed every retry, can't be sent until something is fixed, or Kunaki declined it), when Kunaki's API goes down and comes back, and when the saved Kunaki password can't be read. Off by default; turn them on under WooCommerce > Settings > Kunaki > Alerts.
* Feat: Orders paid while the plugin was inactive are found when you activate it again, going back at most 30 days. Ones paid in the last 24 hours with a Kunaki shipping choice are sent. Older ones, and ones with no Kunaki shipping choice, wait under WooCommerce > Kunaki Failures for one Retry click, and a notice (and an alert, if alerts are on) says how many.
* Feat: Retry on an order with no Kunaki shipping choice sends it with the cheapest Kunaki option for its address, and records that choice in an order note.
* Change: An order that was already waiting for an automatic retry when the plugin was deactivated is held for a Retry click if the plugin was off for a day or more, in case it was fulfilled another way.
* Fix: Discs refunded before an order is sent are no longer sent to Kunaki. An order with every disc refunded is taken off the failure lists instead of being retried forever.
* Tested up to WordPress 7.1 and WooCommerce 11.2.

= 1.4.0 =
* Feat: Predictive delivery estimates at checkout, based on past manufacturing times and transit days.
* Feat: Customers with discs going to a country Kunaki doesn't ship to now see "Sorry, discs can't be shipped to <country>" instead of WooCommerce's generic no-shipping message. The plugin no longer calls Kunaki for these countries.
* Feat: During a Kunaki outage, carts with discs say shipping rates are temporarily unavailable.
* Feat: Support for the WooCommerce cart and checkout blocks.
* Feat: Variations can have their own Kunaki Product ID, or use the parent's.
* Feat: Orders declined by Kunaki can be resubmitted with an explicit retry. This creates a new Kunaki order, so it never happens automatically.
* Change: Deleting the plugin now keeps order history and product links. A new "Remove Data on Uninstall" setting deletes them.
* Change: The saved password is never sent to the browser. The field is always blank, and leaving it blank keeps the saved password.
* Change: Order submission runs in the background through Action Scheduler, so checkout no longer waits on Kunaki.
* Fix: Order queries returned the wrong orders on legacy (non-HPOS) order storage, which skewed dashboard counts and retries.
* Fix: Shipping rates for Turkey and Vatican City.
* Fix: The circuit breaker could stay tripped on stores with no checkout traffic.
* Fix: Shipped and declined orders no longer crowd newer orders out of status sync.
* Fix: Addresses sent to Kunaki use English country names whatever the site language.
* Fix: The order page warns when an order is cancelled, refunded, or has its address changed while still pending at Kunaki.
* Tested up to WordPress 7.1 and WooCommerce 11.2.

= 1.3.4 =
* Fix: Add delete_site_transient stub for PHPStan compatibility.
* CI: Add release workflow for automated ZIP builds.

= 1.3.3 =
* Fix: Replace HPOS NOT EXISTS meta queries with PHP-side filtering for broader compatibility.
* Feat: Surface Kunaki XML billing info for PENDING orders.

= 1.3.2 =
* Feat: Add admin notice when Kunaki is in test mode.

= 1.3.1 =
* Fix: Harden retry handler, add server-side settings validation, warn on encrypt failure.

= 1.3.0 =
* Feat: Split shipping packages for Kunaki vs non-Kunaki products (mixed cart support).
* Fix: Recalculate contents_cost when splitting shipping packages.
* Fix: Remove legacy CBC fallback and clean up order/product meta on uninstall.

= 1.2.0 =
* Feat: API circuit breaker with automatic recovery.
* Feat: Dashboard widget with order summary counts.
* Fix: Short-circuit bad credentials, mark permanent failures exhausted, harden batch loops.
* Fix: Reset retry budget when admin manually retries an exhausted order.

== Upgrade Notice ==

= 1.7.0 =
Stops a held order being sent to Kunaki a second time when its status is moved back to Processing, and stops a Kunaki outage using up waiting orders' retries. Adds a way to record the Kunaki order ID of an order Kunaki already has.

= 1.6.0 =
Security update: the saved Kunaki password could be read through WooCommerce's REST API, even with a read-only API key. Also stops an order being sent to Kunaki twice when an automatic send is interrupted.

= 1.5.2 =
Fixes an order being sent to Kunaki twice when Retry was clicked during an automatic retry, and keeps the order of an interrupted Retry on the Kunaki Failures page.

= 1.5.1 =
Orders paid while WordPress's older update screen has the plugin switched off are now found. This doesn't cover the update to 1.5.1 itself: afterwards, check on the Plugins page that the plugin is active.

= 1.5.0 =
Install this one by hand (Plugins > Add New > Upload Plugin, then "Replace current with uploaded"). From then on, updates appear in WordPress. Adds email and Slack alerts, and catches up on orders paid while the plugin was inactive.

= 1.4.0 =
Deleting the plugin now keeps order history and product links unless you turn on "Remove Data on Uninstall". Adds block checkout support, delivery estimates, and a clear message for countries Kunaki doesn't ship to.

= 1.3.0 =
Adds mixed cart support — orders with both Kunaki and non-Kunaki products now get separate shipping packages at checkout.
