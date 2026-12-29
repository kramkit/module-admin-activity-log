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
| Checkout configuration changed | A supported checkout, shipping, payment or minimum-order setting is added, changed, removed or changed by an approved correction. | The committed configuration event for that setting and storage scope. |
| Repeated sign-in failures | At least five captured credential rejections across the installation within ten minutes. | Five rejection events. |
| Activity evidence exported | An authorized Admin successfully generates a case or journal CSV. | The successful export audit event. |

Detection evaluates committed signals. Credential rejection is a native authentication observation. The sign-in pattern is installation-wide. A failed login has no recorded account identity. Price events without a verified actor or integration are grouped by execution channel. These findings require human review of the linked events.

Overlapping windows for the same rule and signal group share a case. Each individual signal can open its case only once. Within a batch, signals from the same rule and group at the same recorded time share a window check. New cases retain the matching journal events that met the rule threshold.

### Investigate a checkout change

Each captured physical change opens its own finding with a link to the supporting journal event. The finding identifies the exact setting and its storage scope, including Default Config, the website or the store view. The rule covers changes recorded after installation or upgrade. It does not rescan journal history or replace older queued rules.

| Setting | Tracked paths |
| --- | --- |
| Allow Guest Checkout | `checkout/options/guest_checkout` |
| Flat Rate availability and price | `carriers/flatrate/active`, `carriers/flatrate/price` |
| Free Shipping availability and minimum order amount | `carriers/freeshipping/active`, `carriers/freeshipping/free_shipping_subtotal` |
| Check / Money Order, Bank Transfer Payment, Cash On Delivery Payment availability | `payment/checkmo/active`, `payment/banktransfer/active`, `payment/cashondelivery/active` |
| Minimum Order Amount validation and amount | `sales/minimum_order/active`, `sales/minimum_order/amount` |

1. Open the supporting event. Compare the recorded values with current storage and check later history for an authorized change or a completed correction. If an override was removed, check the value inherited at that scope.
2. Follow the checkout check in the finding. For example, a Free Shipping minimum change calls for checking eligible carts on both sides of the intended threshold. Verify the applicable storefront and use a representative cart or address. The finding records configuration activity. Actual checkout availability also depends on eligibility, other settings and extensions.
3. Resolve the finding after verifying an intended result. If a change still needs correction, use **Review Correction** from the source event when available and follow the [approval process](Corrections.md). An approved correction that changes the stored setting creates a new finding with the correction receipt as evidence.

### Detection worker and inbox

The scheduled worker runs every minute. It can process up to 20 consecutive transactions while journal markers or staged signals are waiting. A batch boundary can split two rules for the same event. Each rule remains pending until its own evaluation. The worker checks a two-second budget after each commit. Database waits can extend a run. Notices run once after the batches. A queue of 100,000 markers needs at least 200 transactions or ten full cron runs when no new markers arrive. Monitor the pending count, oldest event and actual cron completion in [Activity Health](Operations.md). Late commits remain eligible even after a larger event ID has been evaluated.

Cleanup then runs in up to 40 separate transactions with a one-second budget checked between commits. Each transaction can remove up to 500 evaluated signals and 500 expired resolved findings. Signal cleanup keeps at least 24 hours of evaluations and protects the preceding day for the oldest pending marker or signal. This allows cleanup during a sustained backlog. The [coverage matrix](Capture.md) describes the observed operations.

In **Stores → Configuration → Advanced → Admin Activity Log → Detection and Evidence**, configure up to 32 active Admin user IDs as inbox recipients. Each recipient needs journal and findings access. A finding queues one in-Admin alert per eligible recipient. The delivery worker applies the configured rolling hourly limit separately to each recipient and leaves excess alerts pending. The inbox offers a **Mark as Read** action. Each finding and recipient pair retains a single delivery record across retries. The default limit is ten per recipient per hour. The default recipient list is empty. Open cases retain their evidence references. The case cleanup period starts at resolution and defaults to 180 days.

## Email finding summaries

Email is off by default. Before enabling it, verify Magento transactional mail, the **General Contact** sender identity and the absolute HTTPS URL for the Admin. Magento uses the configured custom Admin URL when enabled and the default secure web base URL otherwise. Keep the site’s normal Admin sign-in and URL key settings.

In **Stores → Configuration → Advanced → Admin Activity Log → Detection and Evidence**, enter up to 32 active Admin user IDs in **Email recipients**, enable **Email new findings** and save the configuration. Each recipient needs **View Admin Activity Log** and **Review Activity Findings**. The list is independent of the Admin inbox. Each new finding queues at most one email per listed active account. Earlier findings remain available in Admin.

The message includes the finding ID, the rule category and a link to Magento Admin. The link uses no session or secret key. It opens the case through the recipient’s current Admin session and permissions. If Magento opens its sign-in page, finish signing in and reopen the link. Before handing off mail, the worker checks the current address and permissions on the account and confirms the finding is still open. Actors, target identifiers, evidence and changed values stay in the journal.

The `kramkit_activity_email` job runs every minute and processes up to 20 queued notices per run with a two-second budget checked between notices. An individual mail handoff can extend that run. The configured **Notifications per recipient per hour** applies separately to email and the Admin inbox. The email quota uses a rolling hour and includes uncertain mail handoffs. Quota-delayed email stays pending for up to 24 hours. The worker suppresses pending email when it observes that delivery is disabled or the recipient has been removed. Keep Magento cron running after opting out so it can process the pending queue.

Check **System → Tools → Activity Health and Coverage → Finding Email** for queued age and status counts. `bin/magento kramkit:activity:health` reports the same aggregate data and the email cron heartbeat. These counts contain no recipient addresses.

| Status | Meaning and operator action |
| --- | --- |
| Pending | Waiting for a worker, an available quota slot or a preparation retry. Preparation errors retry after five and ten minutes. |
| Handoff In Progress | The worker committed the handoff marker. An unfinished marker becomes uncertain after 15 minutes. |
| Handed to Mail Transport | Magento’s configured mail transport returned successfully. Check approved relay records for delivery confirmation if needed. |
| Handoff Uncertain | The mail transport failed or the worker stopped after marking the handoff. The relay may already have accepted the email. The worker does not resend it. |
| Preparation Failed | Three attempts to prepare or validate the message failed before handoff. Check Magento mail settings, the sender and the HTTPS Admin URL. |
| Suppressed | The feature or recipient is no longer eligible, the account lacks a usable address, or the case is unavailable or resolved. |
| Expired | The email was still pending 24 hours after queuing. |

Terminal statuses remain in the worker queue for up to 30 days plus any bounded cleanup backlog. These rows contain finding and Admin user IDs, timestamps and delivery state. If a finding is pruned sooner, its email handoff still counts for the remainder of its quota window. The email worker never sends when started inside a database transaction. For isolated testing, opt into the Magento integration suite described in [Verification](Verification.md#reproducible-checks). The finding email test uses Magento’s actual template and a local fake transport.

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
