# KramKit Admin Activity Log

> [Guided demo](https://kramkit.com/extensions/admin-activity-log/#demo) · [Screenshots](https://kramkit.com/extensions/admin-activity-log/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/admin-activity-log/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=admin-activity-log)

Version 1.3.0 · Magento Open Source

Investigate a price, configuration or permission change in **System → Tools → Admin Activity Log**. Open **View** to compare what was stored before the change, what the operator wrote and what is stored now. Choose **History for Regular price** beside a price change to compare the before and after values across changes to that record and scope. Filter history by exact field, Admin ID, channel and UTC time range, see related actions and check which account or process initiated a supported operation.

| Merchant task | Start here |
|---|---|
| Find a price change, a removed override or an access change | [Investigation example](#investigation-example) and [capture coverage](docs/Capture.md) |
| Follow a long operation or check for newer changes while editing | [Request and record history](docs/Investigation.md) |
| Compare a price change with current store overrides and guest indexes | [Website price investigation](docs/PriceImpact.md) |
| Check capture health, privacy and retention | [Operations](docs/Operations.md) |
| Export the matching journal rows for a support request | [Filtered CSV](docs/Investigation.md#export-a-filtered-journal) |
| Check what changed when guest checkout, shipping or payment settings change | [Checkout findings](docs/Evidence.md#detection-rules) |
| See which store views inherit a checkout setting and compare Magento’s current value | [Checkout Impact](docs/CheckoutImpact.md) |
| Receive a finding by email, investigate it or export selected evidence | [Findings and evidence](docs/Evidence.md) |
| End another active session or request a reviewed shipping, checkout or order minimum correction | [Corrections and sessions](docs/Corrections.md) |

## Installation

Use an isolated copy first. Target Magento Open Source 2.4.8-p5 or 2.4.9 with the standard product schema, a single default MySQL connection and the Magento modules listed in [composer.json](composer.json). Local tests used PHP 8.4. The package assumes Magento's standard inventory, import, integration, security, asynchronous operations and Web API modules are present. Check your Magento release's PHP and dependency requirements separately.

Back up the application and database. Install from [Packagist](https://packagist.org/packages/kramkit/module-admin-activity-log) in the Magento root.

```sh
composer require kramkit/module-admin-activity-log:^1.3
```

For a manual installation, place a single copy at `app/code/KramKit/AdminActivityLog` and verify the dependencies in the manifest. Keep only one installation method active. Run these commands from the Magento root during deployment.

```sh
bin/magento module:enable KramKit_AdminActivityLog
bin/magento setup:upgrade
bin/magento setup:db:status
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f --area adminhtml en_US
bin/magento cache:clean
bin/magento kramkit:activity:health --self-test
```

For upgrades from **1.2.x**, run the deployment commands above, refresh the Admin assets and restart long-running workers. There is no new database table or new permission in 1.3.0. Open an existing checkout event as a journal reviewer to verify [Checkout Impact](docs/CheckoutImpact.md). It uses today's store structure and does not rescan history or change settings.

For upgrades from **1.1.x**, refresh the Admin static assets, including `js/export-journal.js`, rebuild dependency injection and restart workers. Run the normal upgrade commands to refresh permissions. There is no new database table in 1.2.0. Grant **Export Filtered Activity Journal** only to reviewers who need downloads. Review existing inbox and email recipients before rollout. With detection enabled, new checkout setting changes and journal downloads can generate notifications. Existing history is not rescanned.

For upgrades from **1.0.x**, pause writers and scheduled workers, update the package within the allowed range and run the deployment commands above. This release adds a finding email queue and path-specific revision counters. Existing shipping guards stay in place. The five new [correction targets](docs/Corrections.md) require separate installation. Email is off until explicitly configured. If upgrading from 1.0.0, refresh the Admin assets on every node and run the [two-session check](docs/Investigation.md#check-for-intervening-edits).

For an upgrade from RC4 or earlier, pause writers and scheduled workers and allow for an index build on the notice table during `setup:upgrade`. The new index supports unread notices for each recipient. Recompile and refresh caches. On a disposable copy check [queue ages and worker health](docs/Operations.md) with `bin/magento kramkit:activity:health --max-pending-age=300` after the enabled jobs have run successfully. A new installation can report missing cron history before the first run. Choose an age limit that fits the installation.

For upgrades from RC3 or earlier, pause writers and workers, run the schema upgrade and rebuild dependency injection. RC4 adds a pending flag, a redacted payload and an index to the journal. Allow time and space for the index build on a large journal. Check both queue formats in [Activity Health](docs/Operations.md) and verify [receipt delivery](docs/Evidence.md) before resuming normal operation. Preserve the existing sink and worker state. Older workers cannot deliver new pending journal rows. Before reverting, run `bin/magento kramkit:activity:health --require-drained` with writers paused and follow the [restore procedure](docs/Operations.md).

For upgrades from RC2, run the schema upgrade to add the independent Free Shipping revision table. Existing Flat Rate guard definitions and pending reviews are preserved. Rebuild generated interceptors, refresh the installation's own configuration and plugin caches and restart workers. A stale plugin list can leave the previous inventory read pattern in effect. A newly submitted review requires an explicit decision. Reload review pages left open during deployment.

For an upgrade from RC1, also refresh the module's deployed Admin assets, including `css/activity.css` and `js/check-updates.js`. Standard static deployment can reuse older files. Check the deployed stylesheet and script on every Admin locale before testing. Existing journal rows keep their IDs.

Restart affected long-running consumers and confirm that default-group cron is running. Follow your normal production deployment procedure for maintenance, compiled code, static assets and additional merchant locales. For upgrades read the [change history](CHANGELOG.md) and [restore procedure](docs/Operations.md). Prior journal entries are preserved with retention group **legacy**. No older changes are imported from Magento's existing business tables.

### Permissions and defaults

Assign only the necessary permissions in **System → Permissions → User Roles**. Sign in again after changes. Journal access spans all websites and store views and includes selected business values, numeric actor IDs and permission deltas. Reviewers need authorization to see those records. The personal-details permission additionally reveals usernames and available network, initiator and session details. Policy values can include numeric Admin recipient IDs. The journal does not implement per-website access partitions.

* **View Admin Activity Log** opens the grid, event details, health and linked history. Add **View Personal Activity Details** only for authorized investigators.
* **Manage Activity Policies and Holds** controls global policy and authorizes hold changes with journal access. Configuration also requires access to Magento's configuration area.
* **Export Filtered Activity Journal** requires journal access. It permits a filtered CSV of up to 1,000 matches across pages. Personal columns require the separate personal details permission. Every successful download has an export receipt.
* **Review Activity Findings** requires journal access. **Export Activity Cases** additionally authorizes selected fields and scope. The generic grid CSV and XML actions are disabled for this listing.
* **View Admin Sessions** is separate from **Terminate Admin Sessions**. Termination requires both and a current local password.
* **Request Configuration Corrections** and **Approve Configuration Corrections** require the native configuration permission for that setting. Give requesters journal access to select a source. One person cannot approve their own request.

Configure **Stores → Configuration → Advanced → Admin Activity Log**. Detection starts enabled with no inbox recipients. Finding email, IP collection, forwarding and automatic event deletion start disabled. Resolved findings have a separate lifetime. The seven [configuration correction guards](docs/Corrections.md) require separate opt-in installation. There is no general undo operation.

## Investigation example

1. Save a simple product at 23.95. Change its price to 17.25 and disable it. In another save change its price to 29.00.
2. Filter by the exact SKU and enter `price` under **Changed Fields**. Open the earlier update. The price reads 23.95 → 17.25 → 29.00 at database precision. **Different** flags drift. **Matches** means only that the current stored value agrees with the recorded result.
3. Open the next update from **Recent History for This Record and Scope**. The detail lists up to ten recent neighboring events and ten related events. Choose **Open Full Request Timeline** or **Open Record and Scope History** for longer histories. On supported native edit pages expand **Recent activity across scopes** for the five latest events.
4. Save a website override for Flat Rate shipping equal to its inherited default, change it and choose **Use Default**. Filter by `carriers/flatrate/price`. The first event distinguishes an explicit row from inheritance. Removal shows **No stored row**. A numerical zero remains an explicit value.
5. On a price event, choose **Check Website Prices** to compare current store overrides and guest index values by website. Review catalog rules, inventory, tax and the storefront before drawing conclusions about any customer's checkout price.
6. Before saving an edit, use **Check for Newer Changes** on a supported native record page. Open any newer event in a separate tab to review it without losing unsaved work. A model change alone cannot establish the displayed price.

SKU lookup matches the captured SKU or the previous SKU on its rename event. Follow the entity ID for the complete available history. SKU, entity type, entity ID or path, scope and correlation use equality under the installation's database collation. Other text filters support substrings. UTC timestamps use event ID as a tie-breaker. A queue worker may finish later than its initiating request.

## Capture coverage

| Source in the Admin area | Stored evidence |
|---|---|
| Backend credential acceptance | Magento account ID and username when a User is available. This event can precede MFA. |
| Backend credential rejection | Time, event type, outcome and random request identifier. The submitted identifier and exception are discarded. |
| Explicit sign-out | The prior account after the logout controller completes with a signed-out backend session. |
| Product model save or delete | ID, SKU at capture, storage scope and changes to `sku`, `price`, `special_price`, `status` and `visibility`. A rename shows both SKUs in the detail. |
| Configuration value model save or delete | Exact path and scope, followed by the physical change for one of the numerical settings below. |

The reader accepts numerical strings, an empty string or stored NULL on these specific paths. Values outside that contract cause a sanitized capture diagnostic.

| Section | Supported paths |
|---|---|
| Admin security | `admin/security/session_lifetime`, `admin/security/lockout_failures`, `admin/security/lockout_threshold`, `admin/security/password_lifetime` |
| Catalog and checkout | `catalog/price/scope`, `cataloginventory/options/show_out_of_stock`, `checkout/options/guest_checkout` |
| Payment method switches | `payment/checkmo/active`, `payment/banktransfer/active`, `payment/cashondelivery/active` |
| Shipping | `carriers/flatrate/active`, `carriers/flatrate/price`, `carriers/freeshipping/active`, `carriers/freeshipping/free_shipping_subtotal` |
| Order limits | `sales/minimum_order/active`, `sales/minimum_order/amount` |
| Secure URL switches | `web/secure/use_in_frontend`, `web/secure/use_in_adminhtml` |

**Storage scope.** `default/0` represents default storage. `websites/N` and `stores/N` identify physical website and store-view rows. A website price write can produce separate rows for multiple views. Source quantities use `source/code`. Available website and store names and base currencies are sampled during capture. A deleted record can retain history even if a current row or label no longer exists. A deleted scope cannot be used to create a new correction.

**Additional coverage.** See [capture and extension contract](docs/Capture.md) for supported entities, model hooks, scheduled work, imports and limitations. Field-level data is deliberately bounded. Request bodies, attempted login identifiers, passwords, API tokens and CMS content are excluded. SKU, username, identifiers, scope labels and business values can still be sensitive. Limit access to the database, backups and downloaded cases.

**Failure behavior.** Journal writes for supported transactional changes use the business connection. Locking reads can increase contention. Connection failures, deadlocks and lock waits on the business-write path can propagate to Magento. Other errors can leave gaps and generate sanitized diagnostics. Compare the journal with primary storage and independently retained evidence. A privileged database operator can change the local history.

## Verification

See [verification and release limits](docs/Verification.md). The [128 MiB test results](docs/Verification.md#128-mib-buffer-pool-results) distinguish local Unix socket and TCP runs, including interrupted attempts. Run the focused tests from a Magento development checkout.

```sh
vendor/bin/phpunit --bootstrap app/bootstrap.php --no-configuration --do-not-cache-result app/code/KramKit/AdminActivityLog/Test/Unit
```

The [integration tests](Test/Integration/JournalTest.php) require a bootstrapped Magento application, installed module schema and a disposable test database. Set `KRAMKIT_ACTIVITY_INTEGRATION=1` only in that test environment. Tests that need committed writes clean up their own fixtures. The [verification guide](docs/Verification.md) describes the additional opt-in for database triggers.
