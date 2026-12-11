# Real-install checks

Unit tests mock WooCommerce, so they can't catch behaviour that only shows up on a real install. For example, WooCommerce ignores `meta_query` on order queries unless HPOS is enabled, and that passed every unit test. These checks run the plugin on a real WordPress and WooCommerce, under both HPOS and legacy order storage.

## Run

Needs Docker and Python 3, and `composer install` run in the repo first: the update checker's library is copied in from `vendor/`.

```sh
tests/e2e/run.sh
```

It takes a few minutes. It builds fresh containers, installs the plugin from your checkout, runs every scenario, prints the pass and fail counts, and deletes the containers. The exit code is non-zero if any check fails.

The full output goes to `tests/e2e/out.txt`, and WP-CLI's stderr to `tests/e2e/err-full.txt`. Both are git-ignored.

CI runs it too, as the `e2e` job in `.github/workflows/ci.yml`, on every pull request to `main` and every push to `main`. When it fails, both files are attached to the run as the `e2e-output` artifact. If it fails where a local run passes, look for the cause in the scenario (shared state, timing) before re-running.

The Docker images in `docker-compose.yml` use floating tags on purpose, so a new WordPress or WP-CLI shows up here early. CI pulls the latest each run, while a local run uses whatever images Docker has cached, so a failure on a pull request that didn't touch the harness may come from a new image. Check with `docker compose pull`, then run it again locally. That is how WP-CLI 3 and WordPress 7.2 showed up (see the comments in `setup.sh` and `php-cli.ini`). WooCommerce stays pinned in `setup.sh`.

## What's real and what's faked

- **Real:** WordPress, WooCommerce (pinned in `setup.sh`), MariaDB, Action Scheduler, the Store API, the block cart and checkout pages, and the admin screens.
- **Faked:** Kunaki's API. `kunaki-mock.php` is a must-use plugin that intercepts requests to kunaki.com. So these checks never place a real Kunaki order. Test that by hand in Kunaki's Test mode before a release.
- **Faked:** GitHub, which the update checker asks for the latest release. The same must-use plugin answers every request to github.com, so the checks never use the network. They show which release is offered as an update, and install one through WordPress's older update screen (`update.php?action=upgrade-plugin`): `setup.sh` builds `wp-content/e2e-zips/update.zip` from the installed copy, labelled 99.0.0, and the mock serves it as the release ZIP. The real GitHub download is still worth one update by hand before a release that changes the update checker.

All passwords and emails in these files are throwaway values for the disposable containers.

## Files

| File | What it does |
|---|---|
| `run.sh` | Starts the containers, runs setup and the checks, and cleans up |
| `docker-compose.yml` | WordPress, WP-CLI and MariaDB. Mounts the repo read-only at `/src` |
| `setup.sh` | Installs WordPress and WooCommerce, copies the plugin in, and creates the test products |
| `kunaki-mock.php` | Fakes Kunaki's API. The `mock_kunaki_mode` option set to `down` simulates an outage, `mock_kunaki_status` sets the order status it reports, and `mock_kunaki_two_rates` adds a dearer shipping rate ahead of the usual one. Also fakes GitHub: it is unreachable unless `mock_github_release` holds the latest release to report, and `mock_github_log` lists the URLs that were asked for. The release ZIP downloads as the file named in `mock_github_zip`, and is missing while that is empty. It also serves the main plugin file as it is at the release's tag, with the tag's version in its header unless the release says otherwise (`header`) |
| `s.php` | Server-side scenarios, run with `wp eval-file` |
| `run.py` | Runs the scenarios under both storage modes, and drives the Store API, block pages and admin over HTTP |

## Notes

- Run the whole thing on a fresh environment, which `run.sh` always does. The last step uninstalls the plugin and deletes product IDs, so rerunning scenarios afterwards gives false failures.
- WordPress is served on `127.0.0.1:18088` while the checks run.
- The container has no mail server. The alert checks capture mail with the `pre_wp_mail` filter and Slack posts with `pre_http_request`, so nothing is sent. The `sendmail: can't connect` line in the output comes from WooCommerce's own order emails and is harmless.
- `mk()` in `s.php` gives an order a Kunaki shipping line unless its fourth argument is `false`. An order placed while the plugin is inactive has none, so the catch-up scenarios build some that way.
- `mkq()` builds an order from product quantities and works out its totals, which `refund_line()` needs: WooCommerce won't refund more than an order's total. `mk()` leaves the total at zero.
- The catch-up scan isn't finished until it has looked once more, five minutes after reactivation. The scenarios don't wait: they move the stored window ten minutes into the past and run the cron hook again.
- To switch order storage, use `wp wc hpos enable` and `wp wc hpos disable`. `wp option update` doesn't switch it. Run `wp wc hpos sync` before either one: `disable` refuses while orders are pending sync. Pass `--ignore-plugin-compatibility` to `enable` only. WP-CLI rejects it on `disable` as an unknown parameter, and the site stays on HPOS. `run.py` checks the storage mode after each switch and counts a FAIL if it didn't change. To confirm a run covered both modes, look for `[legacy]` and `[hpos]` lines in `out.txt`.
- `setup.sh` copies the update checker's library into the plugin, as the release ZIP has it. The reinstall near the end copies the plugin without it, which is what a git clone looks like: the plugin must still activate, with no update check.
- The update checker asks GitHub at most every 12 hours. The `updates` scenario turns that limit off with the library's `puc_check_now-kunaki-woocommerce` filter.
- The update checker goes by the version in the main plugin file's header at the release's tag, and by the tag only when it can't fetch that file. The `updates` scenario shows both ways the two can disagree, and the fallback. That is why the release workflow refuses a tag that isn't the header's version.
- `damaged_library()` takes one file at a time out of the installed update library: each class the checker builds every time it is built (`Kunaki_Updater::PARTS`). wp-admin must still load, with no checker hooked in and the row saying it could not start. It then checks the list itself, in a WP-CLI process where the plugin wasn't loaded: building the checker must load no file of the library that `load_library()` hadn't loaded first, apart from the trigger it only builds under WP-CLI. If the library is updated and that fails, the list needs the class it names.
- `update_screen()` updates the plugin on WordPress's older update screen, as a logged-in admin, under both storage modes. That screen switches the plugin off and back on without either hook. Once with the reactivation iframe loaded (the window is recorded, and the scan finds nothing to send, hold or alert about), once without (the plugin is left inactive, and an order paid then is sent after reactivation). Each run offers a newer tag, because the ZIP installs 99.0.0 each time, and copies this checkout back afterwards. The upgrade link's nonce belongs to the browser session, so it is read from the Plugins page.
- The `double_retry` scenario needs two processes with separate memory: the retry cron, and an admin's Retry on an order in its batch. It runs the retry cron itself and starts the Retry as a second `wp` process from inside it, with `shell_exec()`, when the cron clears an expired lock on that order: after the cron has read the order for its decisions, just before it takes the lock. The order must then be sent once. The cron saves nothing before reaching the order (the order ahead of it is skipped for backoff), because any order save clears WooCommerce's order cache in that process and would hide a stale read.
- The `retry_exhausted_race` scenario starts the Retry as the cron reads the long-break option, once, after its batch has loaded and before it goes through it. The order has used all its retries, and the Retry resets them and sends it. The cron must not then mark it exhausted. The mock's request log is read from the database, because the second process wrote it.
- The `retry_in_flight` scenario turns that around: it runs the Retry itself and starts the retry cron as the second process when the Retry's order request reaches the mock, so the Retry holds the lock and is waiting on Kunaki. The plugin is back from a long break and the order failed before it, which is what the cron would hold. It must leave the order alone, and the order must end up sent and not held.
- The `cancelled_mid_batch` scenario cancels the order in a second process as the cron reads the long-break option, after its batch has loaded. The order keeps its failure message, and the cron must not send it.
- The `retry_killed` scenario clicks Retry in a second `wp` process, started with `shell_exec()`, and kills it with `SIGKILL` from a `pre_http_request` filter, the way a host stops a worker: no shutdown code runs. At priority 1 the kill comes before the mock sees the order; at `PHP_INT_MAX` it comes after the mock has answered and logged it. A killed Retry leaves its order's lock for 5 minutes, so the scenario deletes the lock rows before running the retry cron.
- The `send_killed` scenario does the same to the automatic senders: the retry cron, and the queued submission of a retrying order or a new one, killed after the mock has answered (Kunaki has the order) or before it saw the request. Each order must be held and listed at the next retry cron run, with one alert email ("Check Kunaki for order #…") that says what to do either way, and never sent again automatically. It also covers a Retry in the gap before that cron run (held, then sent by the next Retry), the alert job put off while the order is locked, an order cancelled after its send died (held, no alert), and a success answer from Kunaki with no order ID (the mock's `no_id` mode: held at once, with the same alert). Alerts are switched on for it and put back afterwards.
- The `save_lost` scenario makes one kind of order meta write fail the way a database error does: a `query` filter returns `''` for it, so `$wpdb` returns false and WooCommerce's `save()` and `save_meta_data()` carry on as if it had worked. The filter is armed only once the mock has answered the order request, so only the writes after Kunaki's answer fail. It covers a failure Kunaki returned (the message lost, or everything including the backup record lost), a success with no order ID whose hold is lost, a sent order whose "sent" write is lost every time or once, and a restore from the backup sent record whose save is lost. Each order must end up listed, held with one alert, or known to be sent, and moving an order to On hold and back to Processing must not send it again. Each check also asserts the fault fired.
- A send from the scenario's own process can rewrite the mock's request log after `delete_option( 'mock_kunaki_log' )`. In WordPress 7.1, `delete_option()` marks the option missing in that process's cache (`notoptions`), so the mock there reads an empty log and writes back one entry over what the second processes logged. `send_killed` clears `mock_kunaki_log` and `notoptions` from the options cache before each send of its own. `retry_killed`'s last check fails this way when that scenario is run on its own.
- `updates_admin()` reads the plugin's row on the real Plugins page, as the admin that `admin()` logged in, and follows the row's own "Check for updates" link while the faked GitHub reports a release with no ZIP. The row is read once more after the reinstall without the library, where it has to say that this copy shows no update notices.
