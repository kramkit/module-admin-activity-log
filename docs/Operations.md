# Monitoring and retention

## First review

Open **System → Tools → Activity Health and Coverage**. Compare the latest event ID and UTC time with a known change. The coverage table explains which hooks can observe a change. A quiet journal may reflect a quiet shop, an unsupported adapter or an outage. A self-test verifies storage and rollback for one synthetic event. It cannot prove that every adapter is attached.

Run the following commands from the Magento root.

```sh
bin/magento kramkit:activity:health
bin/magento kramkit:activity:health --self-test
```

The first command is read-only. The second allocates an event ID and rolls its transaction back. Gaps in IDs can result from rolled-back actions. A passing test returns exit code zero. Review worker status and backlog even if the test passes. Watch the application error log independently. A failed database can prevent both an event and its diagnostic counter from being saved.

### Monitor queue delay and scheduled workers

Activity Health shows the total pending count and the age of the oldest pending event for each queue, including work left after turning off capture. Delivery includes the journal and the legacy outbox. Detection includes the journal and signals awaiting evaluation. Each queue is counted in one database statement so a committed signal transfer cannot disappear between reads. Age is measured from the original event time in UTC, including the time recorded in legacy delivery projections.

Use a whole number of seconds to check both queues against a monitoring limit. The limit is inclusive and accepts zero. A `null` oldest age with a positive count means the oldest age is unavailable. Check for unreadable legacy timestamps and future event times, even if another queue entry has a valid older time.

```sh
bin/magento kramkit:activity:health --max-pending-age=120
```

Exit code 0 means both queues are within the age limit and the enabled evidence workers pass the heartbeat and recorded state checks. Exit code 1 includes reasons in `pending_age_blockers`, for example `pending_detection_age_exceeded`, `verification_heartbeat_stalled` or `forwarding_integrity_error`. An unavailable age on a nonempty queue also fails the check. A recorded integrity error blocks the check even after forwarding is disabled. Exit code 2 rejects an invalid limit or a combination with `--apply`, `--self-test` or `--drain-delivery`. Pair the option with `--require-drained` when you also need empty queues and completed receipt verification.

The scheduled heartbeat uses the latest successful completion recorded by Magento for each job in the default cron group. Detection, enabled finding email and delivery become overdue after five minutes and verification after fifteen minutes. Verification has its own heartbeat, so successful delivery cannot hide missed verification runs. A missing completion or a completion in the future fails the check for the corresponding enabled job. Keep Magento's successful cron history long enough to retain those records. The heartbeat confirms a scheduler run. Check the worker state, receipt sequences and sink independently when investigating delivery or verification.

### Check a deployment window

Pause new writes, leave the current workers running, and wait for the detector, forwarding and verification schedules. With forwarding enabled, keep the same sink connected. Then run this read-only check.

```sh
bin/magento kramkit:activity:health --require-drained
```

Exit code 0 means both journal queues are empty, each enabled worker has initialized, existing workers report ready and the last verified sequence equals the last delivered sequence. A disabled worker with a backlog or unfinished verification still blocks this check. Exit code 1 includes machine-readable reasons in `drain_blockers`. Inspect the worker status, restore storage if needed and let the current workers finish. Exit code 2 rejects combining this option with `--apply`. Add `--self-test` to include the rolled-back write test and a `self_test` boolean in the same JSON object. A failed self-test also returns 1.

Turning forwarding off can itself produce a final queued configuration event. Scheduled forwarding and verification stop when the option is off. Where policy permits delivery of previously queued projections, leave intake off, confirm the original sink and run this standalone maintenance action.

```sh
bin/magento kramkit:activity:health --drain-delivery
```

This explicitly authorizes one bounded delivery pass and one verification pass against the configured sink. It does not change the setting, capture new projections or apply retention. Review `drain_blockers` after each pass. If work remains, resolve errors and repeat until both delivery and verification have caught up. Detection still uses its normal schedule. Do not run the command when policy prohibits further transfers. In that case preserve the queue and the current schema. Combining the maintenance action with another health option returns 2.

The read-only check uses recorded state at the time of the command. It does not lock out writers, probe the mount, re-read files, prove cron freshness or check notification delivery. After an outage, confirm that a fresh verification pass completed on the intended mount before switching versions. Review the diagnostic counters separately.

The diagnostics show cumulative incident counts and the latest occurrence in UTC. Check `capture_error` for missing evidence and `retention_failure` for delayed cleanup. `excluded_config_path` counts model writes outside the allowlist without storing the path or its content. A transaction or asynchronous status reported as unavailable indicates an observation boundary. Rule detection and delivery run every minute in the default cron group, receipt verification every five minutes and retention every fifteen minutes. Check cron execution and queue growth over time. A worker timestamp alone does not prove that recent events were delivered.

## Set a policy

Use **Stores → Configuration → Advanced → Admin Activity Log** at default scope. Enable automatic deletion only after reviewing the next eligible batch, backup policy, alert backlog and required holds. Global policy changes through Magento configuration value models are themselves journaled as configuration events in the governance group. For an inherited setting, review the effective configuration separately. A deployment file, direct SQL write or resource-level configuration writer may bypass that history.

| Group | Default days | Examples |
|---|---:|---|
| Authentication | 90 | Credential events, sign-out and session termination |
| Catalog | 180 | Products, categories and source items |
| Configuration | 365 | Supported store configuration values |
| Business | 180 | Orders, credit memos, CMS records, sales rules and operations |
| Governance | 730 | Permissions, policy edits, holds, evidence and correction events |
| Legacy | 730 | Existing events created before retention groups were introduced |

Intervals accept 1 to 3650 days. Each run considers events strictly older than the UTC cutoff. The preview reports up to 250 eligible rows per group. A full batch can mean more work remains. One invocation with `--apply` processes at most those limits, applying the current opt-in settings. Repeat after checking the reported counts. If interrupted, rerun after inspecting the failed cron job. The worker serializes each batch through its database state row.

```sh
bin/magento kramkit:activity:health --apply
```

**Place Retention Hold** on an event to protect it from event removal. **Release Retention Hold** makes it eligible again. Both actions create receipts in the journal. Holds apply only to the selected event. Place separate holds on relevant related events. Pending outbox rows, queued detection markers, detection signals, case links and correction source and receipt references also preserve events. A resolved finding retains links until its own cleanup. Correction plans and their referenced evidence have no automatic expiry from storage. The approval window is separate. Include this persistent data when budgeting space. Independent receipts, backups and downloaded exports have separate lifecycles.

## Optional network metadata

Address capture is disabled initially. If enabled, the module reads the immediate peer for supported Admin, REST and GraphQL events. A rejected credential event excludes the attempted identifier, address and exception. Set the trusted proxy list only when those proxies reliably replace or append the actual peer. Configure exact peer addresses in the existing deployment array in `app/etc/env.php`. Merge with other module settings such as the evidence directory.

```php
'kramkit' => [
    'activity' => [
        'trusted_proxies' => ['192.0.2.40', '2001:db8::2'],
    ],
],
```

The resolver walks the forwarded list from the trusted edge toward the client and stops at the first untrusted address. A malformed or missing chain at a trusted edge produces no address. CIDR matching is unsupported. The example addresses are reserved for documentation.

Lifetime is fixed at capture, 7 days by default and 1 to 365 days configurable. Changing the setting affects future captures. Event details hide expired addresses. Scheduled cleanup clears expired addresses even when automatic event deletion is off or the event is held. Turning capture off does not immediately erase existing addresses. Session references in the journal are numeric database row IDs. Session cookies and tokens are excluded.

## Upgrade, restore and investigate a gap

1. Take a consistent application and database backup and preserve independent receipts. Record health, worker cursors and held events. Ensure the new code is present on all web and worker nodes.
2. Deploy through the store's normal upgrade procedure. Clean configuration, compiled configuration, reflection and layout caches through Magento and restart long-running consumers. Recompile dependency injection in production mode. Check that a privilege grant and removal each produce the expected event.
3. On a restored isolated copy, keep outbound delivery stopped until the database cursor is reconciled to the independently held stream. Preserve all evidence of discrepancies. A restored database can reuse IDs or lag a sink. Never overwrite an existing receipt to force the cursor forward.
4. Check the status of each configured guard, compare correction receipts with the source and live values, and run the storage self-test. Verify timestamps, permissions and a known product change. A restored old revision can invalidate an approval assumption. Retire pre-restore approvals by reinstalling each affected guard in the maintenance window before resuming corrections.
5. Before reverting to RC3 or earlier, pause new writes and keep the current forwarding worker available to drain both queues. Confirm a zero backlog and check the verification cursor against the last committed receipt. Preserve a consistent database backup and the independent stream. If the mount is unavailable, keep the current schema and pending rows intact until delivery can resume. An older worker cannot process pending evidence in the journal.
6. Before a downgrade to 1.0.x, disable finding email, reconcile pending and uncertain handoffs with the mail operator, and remove the five guards added in 1.1 using the [guard commands](Corrections.md). Remove the Free Shipping threshold guard before returning to RC2. Remove every guard before returning to code without correction support. Use the current version for removal and restore the matching database and application together. Retain audit data according to the store's policy. Do not apply an older declarative schema over the only copy of the journal.

See [reviewed corrections](Corrections.md) and [evidence delivery](Evidence.md) for the command sequence and independent storage requirements.
