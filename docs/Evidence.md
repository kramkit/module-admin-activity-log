# Activity findings and case evidence

Open **System → Tools → Activity Findings** to review cases and personal inbox alerts. Each case records a rule, an explanation, a UTC time window and links to its supporting journal events. Select a supporting event to inspect the recorded operation in the journal. Resolve a case after completing the review. The resolution is recorded as a separate journal event.

The findings page requires **View Admin Activity Log** and **Review Activity Findings**. **View Personal Activity Details** adds the recorded Admin name. **Export Activity Cases** adds the option to download case evidence. A role may export permitted case fields without receiving access to personal details.

## Detection rules

When detection is enabled, a matching event and its pending rule marker are stored together. The detection worker moves up to 500 markers into the signal table per transaction and evaluates up to 500 signals. The worker commits signal rows, cleared markers, findings and notice requests together. A failed batch remains eligible on retry. Turning detection off stops new markers. Previously queued work can still complete. Activity Health includes pending event markers and unevaluated signals. A large batch import can delay later findings, so monitor backlog and cron completion.

| Finding | When it opens | Supporting events |
| --- | --- | --- |
| Admin privileges expanded | A supported role or account gains a role or an allowed resource, or loses a recorded denied resource. | The committed role or account change. |
| Integration privileges expanded | A supported integration gains an allowed resource or loses a recorded denied resource. | The committed grant change. |
| Rapid repricing | At least ten captured product price or special-price changes for the same trusted Admin, integration or execution channel within five minutes. | Ten matching product events. |
| Security setting changed | A supported Admin security, authentication or HTTPS setting is changed or its override is removed. | The committed scoped configuration event. |
| Repeated sign-in failures | At least five captured credential rejections across the installation within ten minutes. | Five rejection events. |
| Case evidence exported | An authorized Admin successfully generates a case CSV. | The successful export audit event. |

Detection evaluates committed signals. Credential rejection is a native authentication observation. The sign-in pattern is installation-wide. A failed login has no recorded account identity. Price events without a verified actor or integration are grouped by execution channel. These findings require human review of the linked events.

Overlapping windows for the same rule and signal group share a case. Each individual signal can open its case only once. Within a batch, signals from the same rule and group at the same recorded time share a window check. New cases retain the matching journal events that met the rule threshold.

The scheduled worker runs every minute. It can process up to 20 consecutive transactions while journal markers or staged signals are waiting. A batch boundary can split two rules for the same event. Each rule remains pending until its own evaluation. The worker checks a two-second budget after each commit. Database waits can extend a run. Notices run once after the batches. A queue of 100,000 markers needs at least 200 transactions or ten full cron runs when no new markers arrive. Monitor the pending count, oldest event and actual cron completion in [Activity Health](Operations.md). Late commits remain eligible even after a larger event ID has been evaluated.

Cleanup then runs in up to 40 separate transactions with a one-second budget checked between commits. Each transaction can remove up to 500 evaluated signals and 500 expired resolved findings. Signal cleanup keeps at least 24 hours of evaluations and protects the preceding day for the oldest pending marker or signal. This allows cleanup during a sustained backlog. The [coverage matrix](Capture.md) describes the observed operations.

In **Stores → Configuration → Advanced → Admin Activity Log → Detection and Evidence**, configure up to 32 active Admin user IDs as inbox recipients. Each recipient needs journal and findings access. A finding queues one in-Admin alert per eligible recipient. The delivery worker applies the configured rolling hourly limit separately to each recipient and leaves excess alerts pending. The inbox offers a **Mark as Read** action. Each finding and recipient pair retains a single delivery record across retries. The default limit is ten per recipient per hour. The default recipient list is empty. Open cases retain their evidence references. The case cleanup period starts at resolution and defaults to 180 days.

## Export a case

1. Open the case and select **Export Case**.
2. Choose all scopes, an available storage scope or unscoped activity. Select the CSV columns you need.
3. Select **Download CSV**. Magento checks the permissions again for the download, and requires the Admin form key.

Exports preserve UTF-8 text and quote cells as needed. Formula-like spreadsheet values receive a leading apostrophe. Use the journal event view for the exact stored value. The journal records the case ID, selected fields, scope, row count and outcome. It records successful generation before releasing the response. A browser cancellation after generation can still leave a successful export audit event. An unavailable scope or evidence can cause a failed audit event. Keep downloaded CSV files in the approved storage location for the investigation.

## Forward redacted receipts to independent storage

The optional forwarder projects each new event to its journal ID, UTC time, recognized operation, outcome, channel and optional parent event ID. It omits usernames, account and integration identifiers, network and session metadata, correlation IDs, values, scopes, SKUs and target identifiers. Unrecognized operation names appear as `activity.event`. The resulting receipts are suitable for detecting discrepancies in the projected timeline. Use the Magento journal for the full investigation.

Provision a dedicated directory controlled by the evidence storage operator. Use a separately managed mount or equivalent independent filesystem with regular files, hard links and file and directory synchronization. Keep it outside the entire Magento installation and all web roots. Grant the Magento cron account the access it needs, and protect the directory and its parent path from untrusted changes. For a new directory, mode `0700` owned by the cron user is suitable. The storage operator should maintain snapshots or an immutable copy using credentials separate from Magento and the database. Keep the writable mount and snapshots within the approved environment.

In that directory, create a regular file named `.kramkit-evidence-sink` containing one line. Use a fresh random 32-character lowercase hexadecimal identifier for each installation and retain it across remounts and recoveries.

```text
kramkit-admin-activity-evidence-v1 47ad83bcd6f210054539ae4dbce4215f
```

Merge the directory setting into `app/etc/env.php` on every Magento node that runs forwarding. Use the identical mounted receipt directory for all workers sharing a journal database.

```php
'kramkit' => [
    'activity' => [
        'forward_directory' => '/mnt/evidence/store-a',
    ],
],
```

In Admin, enable **Forward redacted evidence**, verify Magento cron is running, then generate one supported event. On **Activity Health and Coverage**, check that the delivery cursor advances and the pending count drops. Look for the corresponding numerically named JSON receipt on the independent storage. The module starts with new events when forwarding is enabled. Provision each cloned fixture with its own sink if forwarding is required there.

The journal stores the pending redacted projection in the same INSERT as the event. It becomes eligible for delivery when the event commits. The worker adds the generated event ID and writes complete numbered receipts with atomic publication. It synchronizes each file and the directory and checks the stored receipt. It then clears the acknowledged projections and advances the database cursor together in batches of up to 50 receipts. Retention preserves events with pending evidence until acknowledgement. A receipt is linked to its predecessor using SHA-256. Receipt order is delivery order. Concurrent commits may produce journal IDs out of numerical order. If a worker stops after publishing but before committing acknowledgement, the next run reconciles each existing receipt against its original queued projection before sending new receipts.

Switching off forwarding suspends the scheduled worker. That configuration change can be the last queued event. To finish previously authorized transfers without switching intake on again, confirm the approved sink and follow the [standalone delivery procedure](Operations.md#check-a-deployment-window). The command has no destination override and honors the recorded stream identity.

When upgrading from 1.0.0-rc.3 or earlier, stop forwarding workers during deployment and restart them on the upgraded code after running the schema upgrade. Keep the same storage mount, marker and files. The worker resumes the existing stream, drains pending rows in the legacy outbox alongside new projections and removes each legacy row only after acknowledgement. Activity Health counts pending evidence from both sources.

### Service interruption and integrity checks

| Status | Meaning and operator action |
| --- | --- |
| `ready` | The delivery worker can use the configured sink. Check the pending count and the verification cursor to assess progress. |
| `sink_unavailable` | The sink is unavailable or its directory cannot be used. Restore the original mount and marker. Queued evidence is retried with the existing cursor. |
| `wrong_sink` | The mounted sink identifies a different stream. Restore the original stream and keep the other stream isolated. |
| `integrity_error` | A receipt is missing, changed or out of order, or its pending evidence is missing or invalid. Preserve the directory and database state. Restore the original receipt or queued projection from a trusted copy, then let the verification job complete a full pass before forwarding resumes. |

Before clearing an integrity error, verification checks the acknowledged chain and the first unacknowledged receipt against its queued projection. If that receipt has yet to be written, verification validates the next batch of queued projections. Delivery reports the recovery from storage access or synchronization failures when it successfully retries the sink.

Forwarding runs every minute and can process up to 1,000 receipts in 20 transactions per run. Verification runs every five minutes and can check up to 10,000 receipts in 10 transactions per run. The verifier saves its position and target between transactions. It starts again at the first receipt on the next run after a completed pass. Deleting or rearranging an older receipt becomes visible when the verifier reaches it. Both workers check a two-second budget between receipts and transactions. Database waits and filesystem operations already in progress can extend a run. Actual throughput depends on the storage and database. During recovery, monitor the pending delivery count, delivery sequence, verification sequence and cron duration.

Extended outages or event rates above delivery capacity increase the backlog. Allocate storage for the expected volume. Disabling forwarding pauses delivery and stops new intake while keeping pending evidence. Keep every numbered receipt in the active stream available to its verifier. Back up the marker, files, pending evidence and acknowledgement state together for restore drills.

Database administrators can modify the journal or suppress capture before a receipt is delivered. The separate storage operator can compare the independent receipts with what the database presents. The database cursor can detect changes to acknowledged files while its recorded digest is intact. Anyone with control of both writable storage and the database can change both sides, so preserve independently managed immutable snapshots if you need stronger assurance. Review adapter coverage to determine which write paths the module observes, and review the source event and its context before drawing conclusions about actor intent.
