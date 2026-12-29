# Verification and release limits

Local qualification · 1.3.0 · 30 December 2026

Run destructive checks only on a disposable Magento installation with synthetic records and disabled outbound mail. Preserve an untouched backup before testing the optional database guard. Release qualification used isolated installations. No merchant pilot or independent usability trial was conducted.

## Reproducible checks

1. Install the previous build on a prefixed database and record a price change. Upgrade and confirm that the historical ID, retention group and stored values survive. Rows from versions that predate retention groups should be assigned to legacy. On a separate installation perform a fresh install. Follow the setup and health commands in the [installation guide](../README.md).
2. Run the unit tests and the opt-in integration tests. The integration suite uses the first website of the default store view and expects it to inherit its flat-rate price. It exercises explicit zero, no-op, edit, deletion, excluded values, initiator versus executor, metadata, hold receipts and rollback. The native product test also needs Magento's standard default inventory source and a default product attribute set that accepts a simple product. The delivery tests require a writable, private operating system temporary directory outside the Magento tree and support for temporary database tables. The example below assumes the working directory is a disposable Magento development root with a configured integration database.
3. Perform the product and configuration exercise in the README. Use a second store view with another currency and locale. Check the physical row, native regular price and reindexed price, then use the default and repeat. Rename the SKU and verify previous and new SKU lookup. Never infer a cached storefront result from a raw price row.
4. Use a dashboard-only reviewer and a journal-only reviewer. Check the grid response, hidden-column filters, detail projection, history and export authorization. Run the permission, CMS, inventory and operation scenarios in the [capture guide](Capture.md).
5. Exercise a current and stale approval with two separate Admin accounts. Include an intervening direct write followed by restoration to the same amount. Confirm that no stale receipt is created and that replaying the successful approval returns the original receipt. Confirm that password failure does not terminate the session.
6. Send a group of ten synthetic price updates by one initiator. With the hourly recipient limit set to one, trigger another independent finding. Confirm one delivery and a delayed notification. Test an unavailable evidence mount, replay, a missing receipt, a restored receipt and a spreadsheet-like SKU on export.
7. On a copy, create 257 expired events in one otherwise empty group and one held event. Check preview, deletion of 250 then seven, independent address expiry, release and removal. Verify that an event exactly at the cutoff remains. Confirm the links between an applied correction and both source and receipt after restoring a consistent snapshot.

```sh
KRAMKIT_ACTIVITY_INTEGRATION=1 vendor/bin/phpunit -c dev/tests/integration/phpunit.xml app/code/KramKit/AdminActivityLog/Test/Integration
```

The Magento test runner must bootstrap the module on the isolated database. Some distributions ship a sample runner configuration that must first be copied and configured. For a custom integration bootstrap, pass its path with `--bootstrap` and select `--no-configuration`. Never opt into these tests on a live shop.

## 1.3.0 verification

On both supported versions, verify that a stored 1.2.0 price event survives upgrade byte for byte. Run the [Checkout Impact checks](CheckoutImpact.md#acceptance-checks), including a removed override, a stale historical view, pagination, an unrelated website and explicit zero. Exercise preloaded, persisted and newly removed product links in the same transaction. Delete a product with three local prices on a disposable copy and roll back. Check the saved actor and each price, then confirm that no deletion events remain.

Both prefixed fixtures passed 200 PHP tests each, four JavaScript tests each, dependency injection compilation, Admin static deployment, 38 XML validations and the journal self-test. A 1,000-product price update produced six journal inserts including its parent operations. In a separate same-record test on each platform, four overlapping writers committed 80 changes and rolled back 20. Exactly 80 transitions remained. A four-scope deletion wrote four events in two inserts and the outer rollback removed them.

### Price saves over local TCP

The local production-mode test used Magento Open Source, PHP 8.4.18 with CLI OPcache and no JIT, and one MySQL 8.4.8 server. Both sides connected over IPv4 loopback TCP. The InnoDB buffer pool was 128 MiB. Isolation was REPEATABLE READ with log flushing at commit. Each pair started with matching data and counters across ten product and inventory tables, including 600 existing products. Detection was on. Email and external forwarding were off. Indexers ran on schedule.

The workload alternated the global EUR price of newly stocked simple products without product links. Timings cover the native save through commit and exclude the preceding force reload. Each profile ran three groups of three 500-pair series. Each group started at a one-minute host load of at most 9 on eight cores. The parallel profile used two writers on different products per installation at the same time. Checks covered the persisted price, stock, write counts, actor and recorded history.

| Version | Writers per side | Control p95, ms | Module p95, ms | Pooled change | Highest 500-pair change |
|---|---:|---:|---:|---:|---:|
| 2.4.8-p5 | 1 | 11.418 | 10.466 | -8.34% | -7.16% |
| 2.4.8-p5 | 2 | 21.151 | 19.279 | -8.85% | -4.18% |
| 2.4.9 | 1 | 14.650 | 13.730 | -6.28% | +1.26% |
| 2.4.9 | 2 | 24.031 | 22.302 | -7.19% | -2.93% |

All 36 completed series, 12 groups of 1,500 pairs and four pools of 4,500 pairs were below +5%. The comparison uses the ratio of nearest-rank p95 times minus one. The highest series was +1.2621% and its margin to the threshold was 0.451 ms. All 18,000 pairs used three fewer SQL profiler entries on the instrumented side.

One additional 2.4.9 parallel group stopped on MySQL 1213 on the instrumented side. Two concurrent native inserts of NULL date values for different products contended on the datetime index. A fresh group of 1,500 pairs replaced the interrupted group. No individual timed save was retried. This remains a concurrency risk. Monitor lock waits on the store’s actual schema. Existing links, third-party collection changes, remote database latency, HTTP traffic and background delivery need their own measurements. These local results do not predict a merchant’s p95 or establish a comparative market ranking.

## 1.2.0 verification

* Follow the 1.1.0 guard and delivery checks below. Upgrade from 1.1.0 with a prefixed database. Verify an existing price change by ID and compare its stored JSON byte for byte.
* Exercise [Export Filtered CSV](Investigation.md#export-a-filtered-journal) as a reviewer with export permission and without personal access. Confirm that identity columns and hidden filters are unavailable. Repeat with full access. Compare the exact SKU, numeric and date filters with the grid. Check a spreadsheet-like SKU and a result spanning multiple pages. Try zero, 1,000 and 1,001 matches, no filter and a role without export. Only successful exports should leave a receipt with filter names, identity-column status and a row count.
* Save a website guest-checkout override, then save the same value again. Run detection, verify one finding, compare the website ID with the source and follow the setting-specific guidance. Test email with a local SMTP receiver. Confirm that the message has a finding reference and no raw configuration, operator name or session key. Run delivery twice and verify one handoff.
* Run the single-event integration test with 500 signals, including duplicate and previously recorded triggers. Compare actual finding IDs, links and both queues, then replay. Check that windows for unsuccessful sign-ins and repricing still group overlapping evidence.
* Set an explicit zero in a 1,000-product price update. Repeating zero should generate only the operation records. Roll back the entire batch and verify the catalog and journal. Exercise concurrent writes to one product with successful commits and deliberate rollbacks.

### 128 MiB buffer pool results

Each control and candidate pair used matching Magento Open Source installations with ten catalog and inventory table checksums verified at the start of the comparison. The final local run used production mode, PHP 8.4.18 with OPcache and no JIT, and one MySQL 8.4.8 server via a local Unix socket. The InnoDB buffer pool was 128 MiB, with REPEATABLE READ and log flushing at commit. Detection was enabled. Email and forwarding were disabled for timing. The workload changed a stocked simple product's global EUR price with scheduled indexers. Timers cover the native save through commit, excluding the preceding reload. Each block checks stored prices, stock, write counts, actor and journal history.

| Version | Writers per side | Control p95, ms | Module p95, ms | Pooled change | Highest 500-pair change |
|---|---:|---:|---:|---:|---:|
| 2.4.8-p5 | 1 | 7.503 | 7.357 | -1.95% | -0.02% |
| 2.4.8-p5 | 2 | 19.591 | 19.316 | -1.40% | -0.05% |
| 2.4.9 | 1 | 8.965 | 8.714 | -2.79% | +0.93% |
| 2.4.9 | 2 | 18.312 | 18.041 | -1.48% | +0.79% |

All 36 completed 500-pair series, 12 groups of 1,500 and four pooled comparisons of 4,500 passed a strict 5% threshold. The highest group was +1.16%. Each comparison divides the module's nearest-rank p95 by the control p95 and subtracts one. All 18,000 matched pairs had one fewer SQL profiler entry on the candidate.

The result is specific to this setup. Local TCP with OPcache in production mode passed 35 of 36 series with a peak of +5.25%. A matched default-mode CLI test without OPcache also passed 35 of 36, peaking at +11.63%. Host activity varied across runs. A control-only comparison once reached +15.05%. These tests cannot establish a causal advantage for socket transport or predict performance on a merchant workload.

Concurrent native inserts of null date attributes occasionally deadlocked on Magento 2.4.9, including on the unmodified control. One control interruption in the socket run required a new full group of 1,500 pairs. No individual timed saves were retried. Earlier attempts also included an interruption with the module enabled. Monitor lock waits and test the store's own product attributes, extensions, write concurrency and database transport before rollout.

## 1.1.0 verification

On an isolated test database, also set `KRAMKIT_ACTIVITY_CORRECTION_INTEGRATION=1` to exercise database triggers and committed approval. Start without any of the five new guards installed. Run without an outer transaction. The test creates and removes a temporary website, synthetic administrators, per-path guards and configuration changes. Confirm that no temporary routes, users or triggers remain. Never enable these tests on a merchant database.

* Compare the returned attribute objects and order with the original repository, then alter membership inside a transaction and roll back. Confirm that changed collection handlers use the standard path.
* Use the native email template with the injected test transport. Confirm disabled behavior, separate quotas, role removal, preparation retry and uncertain handoff without duplicate dispatch. Real inbox placement depends on the store's mail relay.
* Exercise each added website setting with both native and module permissions. Attempt self-approval, revoke access after a request, change a value away and back, and force a failed receipt. Check that successful writes have one receipt and that the rejected plans cannot overwrite current data.

The final local run covered 18,000 paired native saves of a stocked simple product with a global EUR price. Both Open Source versions used PHP 8.4.18 and one dedicated MySQL 8.4.8 server with a 256 MiB buffer pool, REPEATABLE READ and a log flush at commit. Detection was on, forwarding and email were off. The serial tests alternated which side saved first. Parallel tests used two writers per side on separate products. Nine 500-pair series ran per profile, with three groups of three series. Each series and each group had a p95 change strictly below 5%. The percentage compares the nearest-rank p95 with the module to the p95 without it.

| Version | Writers per installation | Control p95, ms | Module p95, ms | Highest change in a single series |
|---|---:|---:|---:|---:|
| 2.4.8-p5 | 1 | 16.489 | 15.927 | +3.54% |
| 2.4.8-p5 | 2 | 18.846 | 18.527 | +2.13% |
| 2.4.9 | 1 | 10.795 | 10.544 | −1.77% |
| 2.4.9 | 2 | 23.312 | 22.993 | +4.90% |

The p95 times pool all 4,500 pairs per row. The tightest individual series had only 0.017 ms of margin. An earlier build on a busier host with a 128 MiB database buffer missed the limit in three of 36 series. Host load and database conditions affect these results. The worker’s median paired peak allocation was 2 MiB higher with the module. Test actual product types, traffic and extensions locally. Browser rendering, authentication, background processing and mail latency are outside this measurement.

Both installations also exercised Magento’s SMTP transport against an isolated local receiver. Running the email job twice produced one message with a link to the recorded finding. Delivery to a merchant mailbox requires a working relay.

## 1.0.1 editor verification

Run `node --test Test/Js/check-updates.test.js` from the module root with Node.js 20 or later. The client test supplies the Admin POST default and checks the read-only request, repeat check, rendering and failure recovery. Node.js is only needed for this development test.

After deploying static content, perform the [two-session editor check](Investigation.md#check-for-intervening-edits). Confirm that the URL still passes native validation and that repeated checks retain the original reference. The patch changes the Admin request method only. The price-save results below refer to the unchanged PHP implementation in 1.0.0.

## 1.0.0 checks

The upgrade from RC5 ran on Magento Open Source 2.4.8-p5 with unprefixed tables and 2.4.9 with prefixed tables. Both used PHP 8.4.18, en_US, a separate module-free control and scheduled product indexing. The full opt-in run on each build passed 122 tests, including database-backed checks. Each installation passed 37 XML schema checks, database status, compilation, Admin asset comparison and the health self-test.

* For a native mass price edit, create 1,000 simple products and alternate prices. Verify the actor, SKU, previous and new DECIMAL values and parent reference for every event. Both releases stored 1,000 product events plus a start and completion. The number of inserts into the journal fell from 1,002 in RC5 to six in 1.0.0. Reapplying the same price recorded only two operation events. Rolling back the outer transaction left no fixtures or audit rows.
* For one product shared by four processes, all four writes overlapped in each of 25 waves on both versions. The journal matched all 80 successful transitions per version. The 20 rolled-back writes per version were absent.
* With shared finding IDs across 32 selected recipients and one excluded recipient, each selected recipient reached exactly the configured quota of two recent notices. Older deliveries did not consume the quota. A second pass left the same rows and timestamps.
* The field history tests check the exact scope, both timeline modes, missing and malformed values, and the absence of raw change payloads from the result. Unfiltered pages select only the change summary.

### Price-save timing

Warm the native product model, change only the regular price, include the synchronous default inventory update and verify the recorded value, actor and detection marker after every block. Time the save only. Keep the module-free installation on the same host with matching configuration. The parallel profile uses two writers per installation on distinct products. The serial profile alternates the two installations. Use nearest-rank p95 for each side, divide module p95 by control p95 and subtract one. Keep all results, including missed targets.

Some 500-pair series and at least one 1,500-pair group exceeded 5% additional p95 latency. These local results do not establish a consistent overhead ceiling. Repeat with representative data and extensions before sizing a deployment. The timings exclude HTTP, browser rendering and asynchronous processing.

## RC5 results and boundaries

The isolated Open Source 2.4.8-p5 and 2.4.9 installations used PHP 8.4.18, separate databases and compiled dependency injection. Both were upgraded from RC4. The first installation used unprefixed tables and the second used prefixed tables. The opted-in suite passed 110 tests with 4,998 and 5,059 assertions respectively. It covers decimal stock projection, missing sources, inventory lookup fallbacks, events with multiple signals on the same batch boundary, cleanup with a live backlog, receipt recovery and the queue health command.

* Load 12,000 synthetic repricing markers in four groups and 12,000 expired signals. Check that a cleanup batch can reclaim 500 rows while all new markers are pending. Both installations processed the backlog in two direct calls to the scheduled worker and produced four findings with 40 linked events. An enclosing rollback removed the synthetic rows. These calls do not measure durable commit time.
* Populate 20,000 notices for a synthetic recipient, with just 12 unread. Compare the normal query with the recipient index ignored. The 12 ordered results matched. The index reduced the database session's handler reads across 25 repetitions from 500,325 to 625 on each installation. Database plans and timings depend on the installation.
* Exercise the Admin health view and CLI first with a missing schedule, then with overdue and current jobs. Test mixed delivery queues, a malformed legacy timestamp and a future event behind an older valid entry. The age check must fail for an unknown age with pending work. Keep the drain and age checks separate from any command that modifies data.
* In four independent processes, load the same stocked product before each of 25 simultaneous releases. Give each actor and wave a unique price and roll back one in five writes per actor. Verify the persisted price, each immediate predecessor, the attribution and the absence of an event for the final no-op.
* On two isolated installations per version, compare a module-free control with this candidate. Timings cover warmed native simple product price saves, default inventory synchronization, detection enabled and forwarding disabled. Verify every physical write, scope, actor, correlation and journal change before using a timing. Test serial alternating pairs and two independent workers per installation. Compare nearest-rank p95 separately for each group of 500 measured changes per installation. Report failures even when larger pooled samples pass. Treat results on shared hardware as local measurements.

The final local run covered 4,500 measured pairs on each installation pair per profile. Relative p95 was +2.27% in parallel and +4.77% in serial on 2.4.8-p5, and +3.23% in parallel and +2.61% in serial on 2.4.9. Only 26 of 36 separate 500-pair series met the strict target. The largest individual increase was +25.89%. Peak allocated PHP memory in the warmed worker was 2 MiB higher. Each matching save used one fewer SQL profiler entry than its corresponding control in this configuration. Do not rely on a stable performance bound. Repeat the qualification on a reserved host and the intended merchant workload.

On each version, all 25 conflicting-write waves overlapped. The journal contained exactly the 80 committed price transitions with the correct predecessor and actor. No rolled-back write or no-op produced a price event. The default group scheduler observer executed the four configured module jobs successfully with forwarding disabled. Real external delivery and independent evidence custody require a separate deployment check.

## RC4 results and boundaries

The prefixed Magento Open Source 2.4.9 installation was upgraded from RC3 on PHP 8.4.18. Compilation, schema status, the storage self-test, 37 XML validations and the opted-in suite of 98 tests with 4,873 assertions passed. The deployed en_US Admin assets matched the source files. The suite includes a native simple product fixture, queue recovery and command exit status checks.

* With a concurrent writer and an older consistent snapshot, the journal captured the committed quantity of 55.25 before an explicit change to 82. Rolling back the outer write also removed its event. A fixture-only trigger turned an intended 82 into 81.25 on disk. The journal captured the unexpected physical difference. A separate check covered fractional quantity, batch updates, source deletion, no-op and SKU rename.
* The Admin event controller rendered an exact price-history link. The link contained a source event ID, record mode and field filter. Unchanged fields and a missing scope did not produce links.
* The deployment check failed with queued detection work. After 5,016 detector markers were processed, 15 local receipts were delivered and verified and both queues were empty, the combined check and storage self-test passed. A missing mount marker preserved queued work. A replay did not duplicate receipts. Turning off forwarding then queued the configuration event itself. The read-only check failed with one outstanding event. Explicit delivery verified receipt 16 and cleared the backlog while forwarding remained off. This was a separate local directory, with no independent custody or remote network.
* Three consecutive series compared 500 measured native saves each with a separate module-free installation. Each series comprised five fresh stocked simple products, eight warmups and 100 measured price changes per product per installation. Alternate the run order on both installations in balanced pairs. Reload before each timed save, keep the SQL profiler and default detection enabled on the instrumented build and leave optional forwarding off. Verify price, stock, initiator, scope, currency and the exact event count after every block. Count the native inventory write on every save. Use nearest-rank p95 for each series separately.

| Series | Control p95, ms | RC4 p95, ms | Relative p95 | Relative median |
|---|---:|---:|---:|---:|
| 1 | 90.954 | 87.927 | −3.33% | +1.96% |
| 2 | 101.256 | 99.398 | −1.83% | +1.78% |
| 3 | 137.887 | 126.589 | −8.19% | +3.70% |

All three series met the local target of less than 5% added p95 time. Across all 1,500 pairs the p95 difference was +0.77% and the median difference was +2.11%. Both installations used 44 or 45 SQL statements. The busy shared host produced substantial tail variation, including individual 100-save blocks above the target. These observations do not predict other stores or guarantee faster saves. Repeat under representative load on reserved hardware, including optional forwarding if used.

## RC3 results and boundaries

The local RC3 qualification used synthetic records and disabled outbound mail. Full automated checks ran on a prefixed Magento Open Source 2.4.9 installation with PHP 8.4.18. A separate unprefixed 2.4.8-p5 installation with Inventory 1.2.8-p5 exercised the upgrade, compilation, health and selected business workflows before final single-item preparation, identity lookup and visual refinements. Repeat the complete artifact on the intended deployment before production use.

* The suite passed 78 tests and 4,642 assertions with the opt-in integration database. All 37 XML files validated against the installed Magento schemas. Database status, dependency injection compilation and the rollback self-test passed. Deployed en_US Admin CSS and JavaScript matched the source files.
* A pending RC2 Flat Rate approval survived upgrade on both installations. The new Free Shipping target began disabled. With its own guard installed, creating, changing and removing a website override preserved inheritance and explicit zero. A write followed by restoration of the same amount invalidated the earlier review. Removing and reinstalling the guard also invalidated old reviews.
* On 2.4.9, verify simultaneous approvals from separate processes and competing approval and rejection requests with the same plan. The tests observed one linked receipt and one final state per plan. A rejected plan left configuration unchanged. The Admin form required an explicit decision and a valid form key.
* The filtered timeline remained scoped through 25-row pages. Checks covered similarly named fields, case differences, a Unicode field containing a comma, UTC bounds, an empty result and safe output. A sanitized render of the controller output was visually reviewed on desktop and at 390 pixels. The mobile table scrolls horizontally.
* A stocked product price-only save used three additional SQL statements including the journal insert, down from five. The native inventory write still ran. A second database connection tested stale snapshot handling. A fixture-only trigger altered the actual stored quantity during a nominal price-only write. A separate source event captured the difference. No such trigger is installed by the module.
* Two final trials of 500 measured saves per installation recorded p95 of 69.071 ms versus 69.653 ms on the control, then 37.067 ms versus 34.885 ms on the control. The second difference was +6.26%. Median latency rose in both trials. The target of less than 5% additional p95 cost remains unconfirmed under repeatable load.
* Two direct calls forwarded 1,000 synthetic receipts on a local directory outside Magento. A failed acknowledgement left a durable prefix. Recovery retained its order and delivered a late lower event ID once. Altered and missing receipts blocked delivery until restoration and verification. The local filesystem cannot establish independently administered storage durability or remote throughput.

For installation-specific acceptance, repeat these checks with the actual cron schedule, store views, identity provider, extensions and evidence storage. Independent operator timing and an approved merchant pilot remain outstanding.

## Earlier RC2 results and boundaries

The RC2 test used isolated Magento Open Source 2.4.9 with PHP 8.4.18, a prefixed MySQL schema and three independent installations. The candidate upgraded from RC1. The earlier 2.4.8-p5 results below apply to RC1. RC2 did not repeat the full compatibility run for that version.

* The compiled candidate passed 50 tests with 307 assertions, 37 Magento XML validations, database status and the health self-test. The check used a custom Admin area bootstrap and the opt-in integration database. The deployed en_US module CSS and JavaScript matched the source files.
* The same-request timeline returned exactly 63 distinct events across both page directions. A separate scope check excluded sibling records and other store views. We exercised four native roles with neither grant, journal only, catalog only and both grants. Restricted timelines retained numeric actor IDs and omitted names, initiators, addresses, session references and values.
* A two-website product showed 19.80 EUR and 25.36 GBP for the guest index. A temporary store-row removal inside a transaction exposed inheritance and a mismatched index. The report retained the original transition. A missing global setting, absent guest index row and deleted product were also exercised. A current simple-product example does not validate every catalog type or index dimension.
* The record check returned the expected five newest IDs on a busy record and one after a fresh single edit. Mobile review used sanitized server-rendered Admin blocks and deployed assets in a 390-pixel frame. The price labels remained paired, the highlighted source and actor were readable, and the timeline scrolled with the keyboard. The button rendered the controller's stored response in the preview without navigation. The live authenticated controller was tested separately.
* Both concurrent product editors loaded 31.79. The locked journal transitions were 31.79 → 44 → 51. A separate rolled-back save left both price and journal unchanged. Twenty-four sources with two possible SKUs each produced exactly 240 selected changes over ten writes, with two locking reads per write. An unchanged replay added none.
* Six burst tests checked 500 markers, rollback, retry, ten linked supporting events and one case per group. A synthetic queue of 100,000 matching markers cleared in ten consecutive invocations of the cron handler. Scheduler delay and varied rules can lengthen this interval.
* On the stocked product trial with two websites configured, 500 warmed saves per installation measured p95 of 17.561 ms with RC2, 17.576 ms with RC1 and 15.933 ms on the control. The 10.21% difference from the control exceeds the 5% release target. Profile the intended deployment before enabling the module in a merchant environment.

## Earlier RC1 results and boundaries

The primary fixture used Magento Open Source 2.4.9 with a table prefix, PHP 8.4.18, MySQL 8.4.8 and OpenSearch 2.12.0. A second fixture used the upstream 2.4.8-p5 source tag with its locked dependencies and no database prefix. Fresh Composer resolution for the older version was blocked by dependency advisories. The locked fixture establishes functional observations only. Review the current Magento release and dependency advisories before deployment.

* Both installations passed dependency injection compilation, schema status, 35 XML validations and the rollback health self-test. The 2.4.9 installation also deployed the en_US Admin assets. Both exercised a restricted journal role and dashboard-only role, source inventory, asynchronous mass work, multi-website price indexing, import rollback, corrections and session termination. The second website used GBP and de_DE. The primary site used EUR and en_US.
* The local development checkout passed 34 tests with 171 assertions, including two integration tests. Real Magento controllers, application services and the grid renderer were exercised separately. Anonymous rejection and authenticated POSTs were checked through the native Admin flow with fixture OTP verification. The signed REST price update and authenticated GraphQL profile mutation produced separate actor and executor evidence without the supplied credential or body canaries.
* The Admin detail, health, findings and sessions pages were visually inspected in sanitized renders using Magento's styles. At 390 pixels the event values stacked and the focused change table scrolled with the keyboard. This check excludes live JavaScript interactions. The native grid and individual commands were checked through their own application entry points.
* An interrupted detection batch with 507 markers rolled back completely. Retrying evaluated all 507 once. A separate run checked receipt loss, retry, redaction, missing files, delivered notices, throttling and CSV formula treatment. Activity policy testing observed the exact UTC retention boundary, 250 plus seven event removal, release, and address expiry on a held event.
* Model-level checks covered CMS pages and blocks, category flags, order status, credit memo state, sales rules, role and integration grants and source inventory. The order and memo records were synthetic writes inside an outer rollback. No checkout, payment or refund was initiated.
* Two mass edit runs each changed 100,000 distinct product IDs using 200 native batches. All recorded the expected price transition. Repeating the last batch left one transition per ID. The import test used Magento CSV validation and import with a fresh validation state for processing. It checked one accepted price, one rejected row, repeated accepted data and an outer rollback. The fixture emitted a Magento import report date deprecation while operating without a normal upload history.
* The test restored the module tables to isolated copies, compared the rows and followed the correction links. It did not simulate loss of a complete merchant infrastructure. The evidence sink used a separate local directory. An independently managed storage account and immutable copies require a deployment-specific test.
* The candidate's four indexed selectors on a synthetic ten-million-event table had warm collection p95 times of 0.60 to 1.24 ms, including counts and up to 20 rows. A separate SKU substring count took 4.24 seconds. These are local collection timings without browser rendering.
* With compiled dependency injection, 500 alternating model saves on each side measured a p95 of 42.213 ms with the candidate and 38.704 ms on the control. Five extra queries and 9.07% additional p95 latency exceeded the target of less than 5%. The two installations shared a host. Profile the merchant workload separately before deployment.

Complete the merchant pilot, independent usability trial, mixed-load timing, external identity provider, emergency access, browser expiry and site-specific extension coexistence tests before rolling out to a merchant environment. Adobe Commerce staging, split databases, reservations written outside supported inventory hooks, arbitrary SQL, opaque custom importers and unobserved job internals remain outside these results.
