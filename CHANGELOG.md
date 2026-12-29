# Change history

## 1.3.0 · 2026-12-30

* Open [Checkout Impact](docs/CheckoutImpact.md) from the supporting event for a checkout finding. Follow the current store hierarchy, distinguish an explicit override from inheritance and compare the stored value with Magento’s scoped configuration. Browse 25 store views at a time and follow a setting-specific storefront check.
* Compare the current row with the original event even after a later edit or a return to inheritance. Disabled views, unavailable scopes and unsupported values are labeled separately.
* Batch compatible changes to multiple store views during an individual product save. Retain one event per changed scope and the actor captured before the save.
* Check for empty product links with one read during eligible Admin saves. Existing links, cached link data and unsupported collection customizations keep the standard Magento path.

## 1.2.0 · 2026-12-29

* Investigate [checkout configuration changes](docs/Evidence.md#detection-rules) with the exact storage scope, supporting event and suggested storefront checks. The rule covers guest checkout, shipping availability and charges, minimum orders and three payment method switches. Optional inbox and email notifications use existing recipient policies.
* Use [Export Filtered CSV](docs/Investigation.md#export-a-filtered-journal) to download up to 1,000 matching journal entries. The export requires a separate permission and a recorded receipt. An export finding can be reviewed independently of the CSV.
* Batch single-event findings and queue notifications against the actual finding IDs. Replaying a processed signal does not queue duplicate alerts.
* Reduce transient allocations for product snapshots and unchanged records. Resolve attribute metadata once per bulk snapshot. Keep the original storage values, transaction and inventory writes.
* See [upgrade instructions](README.md#installation) before updating Admin assets, role permissions and workers.

## 1.1.0 · 2026-12-29

* Opt in to email alerts for new findings. The worker checks current Admin access, limits messages per recipient and exposes uncertain handoffs for manual review. See [email delivery](docs/Evidence.md).
* Review website overrides for Flat Rate and Free Shipping availability, guest checkout, minimum order validation and the minimum order amount. Each target has its own revision guard and requires a second authorized administrator. Existing shipping price and threshold plans retain their format.
* Reduce repeated attribute metadata work on tracked product saves. The native repository still selects the current set membership. See [capture coverage](docs/Capture.md).
* Run the schema upgrade, refresh the Admin assets and restart scheduled workers. The new email queue and counters require the updated database schema. See [upgrade instructions](README.md#installation).

## 1.0.1 · 2026-12-29

* Fixed **Check for Newer Changes** on native Admin edit forms. The client now sends GET explicitly to the read-only endpoint, overriding the Magento Admin AJAX default of POST. URL key checks and record permissions still apply.
* Refresh the deployed Admin JavaScript and static asset version on every node. Reload open editors after preserving any unsaved work. There is no schema change.

## 1.0.0 · 2026-12-29

* Compare the selected field’s before and after values across request or record history. Missing rows, stored NULLs, empty strings and zero remain distinct.
* Batch child journal writes for native product mass attribute changes. Each changed product and scope keeps its own event in the catalog transaction.
* Check notice quotas for all configured recipients with one grouped query per run.
* Defer to native inventory reads when custom resolvers, storage classes or collection plugins are present.
* See [verification and release limits](docs/Verification.md) for the local compatibility checks and deployment boundaries.

## 1.0.0-rc.5 · 2026-12-29

* Show the age of the oldest work and the last successful scheduled job for detection, delivery and receipt verification in Activity Health. Use `--max-pending-age` for machine-readable alerts, including missing or stalled enabled jobs.
* Preserve receipt integrity errors until recovery. Report unreadable pending timestamps and check the original event time across both queue formats.
* Keep processing staged signals after the last journal marker. Evaluate each rule separately at batch boundaries and reclaim expired rows in bounded transactions while protecting pending evidence.
* Reuse the locked native product type read during compatible inventory updates, share EAV field metadata within a request and read source quantities directly. Keep stock writes and journal inserts in the original transaction.
* Index unread notices by recipient. Follow the [upgrade instructions](README.md#installation) and check the worker schedule after deployment.

## 1.0.0-rc.4 · 2026-12-29

* Open the exact field history for the current record and scope directly from an event.
* Reuse Magento's locked default-source lookup during product synchronization. Preserve the native stock write and compare its stored outcome. Verify product and configuration transactions before capture.
* Capture the optional redacted delivery payload in the journal insert. Workers process both existing outbox entries and new journal entries, with retention protection until delivery.
* Added `kramkit:activity:health --require-drained` for deployment checks. It reports blockers as JSON and returns a failure status for outstanding work or incomplete receipt verification.
* Added a separate `--drain-delivery` action to finish authorized pending transfers and verify the configured sink after forwarding is turned off.
* Pause writers and workers, upgrade the schema and rebuild dependency injection. Review the [deployment instructions](README.md#installation) and [restore procedure](docs/Operations.md) before the upgrade.

## 1.0.0-rc.3 · 2026-12-29

* Filter record and request history by exact changed field, Admin ID, channel and inclusive UTC bounds. Filtered pages preserve the source, criteria and visibility rules.
* Added an independent optional revision guard for the website Free Shipping minimum order amount. Existing Flat Rate reviews keep their original fingerprint. A second reviewer can decline a pending correction with a linked receipt.
* Matched an unchanged default-source synchronization to the product's locked snapshots. The native inventory write still runs and the journal compares stored values after the write.
* Forwarded receipts in bounded groups with a durable prefix and recovery after an interrupted acknowledgement. Each full verification pass follows a fixed target, even if new receipts continue to arrive.
* Run the schema upgrade, rebuild interceptors, deploy the Admin stylesheet and restart long-running consumers. Review the [upgrade steps](README.md#installation) and [guard commands](docs/Corrections.md) before enabling a correction target.

## 1.0.0-rc.2 · 2026-12-29

* Added paged request and scoped record timelines. The first page includes the selected event. The same journal and personal-details permissions apply.
* Added a read-only website price investigation for simple and virtual products. Review current storage, inheritance, base currencies and guest index rows with the native Catalog Products permission.
* Added an explicit check for newer retained activity on supported record pages. It leaves the edit form intact and does not poll in the background.
* Reduced repeated product query construction, grouped inventory reads by exact source and SKU, and reused the current product snapshot in event details.
* Reduced repeated repricing signal lookups and batched expiry. Each detection cron job can process up to twenty 500-row transactions while the two-second budget permits. Retry and notice policies remain in effect.
* No new database tables, triggers or permissions are needed from RC1. Refresh Admin static assets and restart long-running consumers. See [verification and remaining limits](docs/Verification.md).

## 1.0.0-rc.1 · 2026-12-29

* Added field history for account permissions, integrations, CMS, categories, order state, credit memos, sales rules and inventory sources. Added native record links and lookup by exact current or previous SKU.
* Recorded initiator, executor, channel, correlation and parent events for supported API, CLI, mass, import and worker paths. Added a typed adapter interface for integrations.
* Added findings, supporting evidence, per-recipient Admin inbox limits, reviewed CSV downloads and optional delivery of redacted receipts to a separately managed volume.
* Added active sessions and password-confirmed termination. Added optional website flat-rate corrections with an independent approver and a database revision guard.
* Added capture diagnostics, native scope and currency snapshots, configurable retention, holds, address expiry and a rollback self-test. Automatic event deletion, address capture, forwarding and correction tracking require explicit configuration.
* Added separate permissions for personal fields, policy, findings, exports, session access, termination, proposals and approval. Review role assignments after upgrading.
* Preserved earlier events as legacy history. No scope label, network metadata or correction eligibility is backfilled. See [operations](docs/Operations.md).

## 0.1.0-alpha.1 · 2026-12-29

* Added a read-only Magento Admin journal with a dedicated permission, UTC filters, SKU search, changed fields and related events.
* Captured backend credential outcomes, completed explicit logout and selected product and configuration changes.
* Added storage-level comparisons across time and scope, including later corrections and removed overrides.
* Added regression checks for exact values, rejected credential privacy, request correlation and database failure handling.
