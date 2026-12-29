# Reviewed corrections and Admin sessions

## Set up correction tracking

The reviewed correction workflow covers two website settings. Each has its own optional database guard. Only events recorded while the corresponding guard is active can be used.

| Target | Setting | Path |
|---|---|---|
| `flat-rate` (default) | Flat Rate price | `carriers/flatrate/price` |
| `free-shipping` | Free Shipping minimum order amount | `carriers/freeshipping/free_shipping_subtotal` |

An RC2 upgrade preserves Flat Rate reviews and activation. Adding the new table leaves the Free Shipping guard off. Installing one guard does not change the other guard's revision counters or invalidate its plans.

Choose the targets to enable. Run the corresponding commands from the Magento root.

```bash
bin/magento kramkit:activity:correction-guard status
bin/magento kramkit:activity:correction-guard install --confirm
bin/magento kramkit:activity:correction-guard status
bin/magento kramkit:activity:correction-guard status --target=free-shipping
bin/magento kramkit:activity:correction-guard install --target=free-shipping --confirm
bin/magento kramkit:activity:correction-guard status --target=free-shipping
```

Schedule trigger installation during a database maintenance window. The configured Magento database account must be able to create, drop and inspect its triggers. MySQL replication and trigger definer settings determine which privileges are needed. The command targets the configured database and prefixed `core_config_data` table. Its three triggers record only revision counters for the selected path. They do not retain configuration values, SQL statements or identities. Status `installed` requires all three managed definitions and the current activation marker.

To remove the guard, use `bin/magento kramkit:activity:correction-guard remove --confirm` for Flat Rate and `bin/magento kramkit:activity:correction-guard remove --target=free-shipping --confirm` for Free Shipping. For each selected target check for status `missing`. Removal and reinstallation invalidate previous correction plans. Remove all installed guards before dropping the module tables or restoring incompatible database snapshots. Review conflicting trigger definitions with the database owner before any remediation. If installation stops partway, verify the database state before retrying. Correction requests are unavailable while the guard is incomplete.

## Request and approve a correction

1. Open a supported event in Admin Activity Log and select **Review Correction**. The review shows the recorded change, physical website override, default value and proposed effective website amount. If no minimum is configured, the review shows that explicitly. It does not predict eligibility at checkout.
2. Choose a reason and request approval. Magento records the reason code and review, and the plan expires after 15 minutes.
3. A different administrator opens **Reviewed Corrections**, reviews the archived values, and selects **Approve and Apply Correction**. The requester needs **Request Configuration Corrections** and Magento shipping configuration permissions. The approver needs **Approve Configuration Corrections** and the same Magento write permission. Both grants are checked during approval.
4. To decline instead, choose **Reject Without Changing Configuration**. A different authorized reviewer can also reject a stale plan before expiry. This closes only the selected plan and records a linked rejection. It never changes shipping settings. A rejected plan cannot be approved. Repeating the same decision by the same reviewer returns the original receipt.
5. For an approval, open the correction receipt. The ledger links it to the source and records the committed physical change. Web requests that lost a response can be retried with the same plan by the same approver. A completed plan returns the existing receipt and refreshes Magento's configuration cache.

The workflow restores an explicit numeric override or removes the override to restore inheritance. An explicit amount of zero remains an override. Store views with their own override keep it. Existing overrides with null, blank, negative or unsupported numeric values are ineligible, as are deployment-managed values and unsupported scope or event types.

The source revision must still match the row at proposal and approval. Approval also checks the reviewed default revision and value. Ordinary inserts, updates and deletes through Magento or directly through SQL advance revision counters in the same database transaction, including when a later write restores the old value. The workflow applies one write and records one receipt transactionally. A database administrator who can replace triggers, restore tables or alter the ledger also controls the guard's trust boundary. Use independently stored evidence for investigations involving that access.

A correction does not recalculate prior quotes or orders. Review resulting storefront behavior separately. A correction receipt is ineligible as an automatic source. If the restored value needs a further change, use Magento's normal shipping configuration workflow.

## Review and end active Admin sessions

**Active Admin Sessions** shows Magento's live session records using the configured Admin session lifetime. The list represents Magento security records, which can persist until expiry and do not certify that a browser is open or MFA has completed. The personal-details permission controls whether other Admin account IDs are displayed. The session record ID is a database reference. Credentials, session secrets and network addresses are outside this view.

The termination permission is separate from the session view permission. Select **Terminate** on another active record, review the record ID, and enter your current Admin password. Magento's Admin authentication and MFA rules apply to the page. The step-up verifies local credentials without broadcasting the password to authentication observers and applies Magento's lockout policy to a failed password. External identity-only accounts without a verifiable local Admin password cannot use this action. Use normal sign-out for your current session.

A successful termination marks the target session through Magento Security's session status and records an activity receipt in the same transaction. Magento rejects that session on its next normally protected request. An operation already running in the target request can finish.
