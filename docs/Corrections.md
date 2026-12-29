# Reviewed corrections and Admin sessions

## Set up correction tracking

Reviewed corrections cover the website settings below. Each guard is optional and must be active when Magento records the source event. Flat Rate price and Free Shipping minimum order amount keep their existing guards, counters and reviews during an upgrade. The five new guards start disabled.

| Target | Setting | Path | Native Magento permission |
|---|---|---|---|
| `flat-rate` (default) | Flat Rate price | `carriers/flatrate/price` | Delivery Methods Section |
| `free-shipping` | Free Shipping minimum order amount | `carriers/freeshipping/free_shipping_subtotal` | Delivery Methods Section |
| `flat-rate-enabled` | Flat Rate availability | `carriers/flatrate/active` | Delivery Methods Section |
| `free-shipping-enabled` | Free Shipping availability | `carriers/freeshipping/active` | Delivery Methods Section |
| `guest-checkout` | Allow Guest Checkout | `checkout/options/guest_checkout` | Checkout Section |
| `minimum-order-enabled` | Minimum Order Amount validation | `sales/minimum_order/active` | Sales Section |
| `minimum-order-amount` | Minimum Order Amount | `sales/minimum_order/amount` | Sales Section |

Run these commands from the Magento root. The Flat Rate price target remains the default when `--target` is omitted. Replace `guest-checkout` with the target you want to activate or remove.

```bash
bin/magento kramkit:activity:correction-guard status
bin/magento kramkit:activity:correction-guard install --target=guest-checkout --confirm
bin/magento kramkit:activity:correction-guard status --target=guest-checkout
bin/magento kramkit:activity:correction-guard remove --target=guest-checkout --confirm
```

Schedule trigger installation during a database maintenance window. The configured Magento database account must be able to create, drop and inspect its triggers. MySQL replication and trigger definer settings determine which privileges are needed. The command targets the configured database and prefixed `core_config_data` table. Its three triggers record only revision counters for the selected path. Status `installed` requires all three managed definitions and the current activation marker. Installing one guard leaves the other targets' counters and reviews intact.

After removal, check for status `missing` for the selected target. Removal and reinstallation invalidate that target's existing correction plans. Remove all installed guards before dropping the module tables or restoring incompatible database snapshots. Review conflicting trigger definitions with the database owner before any remediation. If installation stops partway, verify the database state before retrying. Correction requests are unavailable while a guard is incomplete.

## Request and approve a correction

1. Open a supported event in Admin Activity Log and select **Review Correction**. The review shows the recorded change, current website override, default value and proposed website value. It shows when Magento inherits the default or when no minimum is configured.
2. Choose a reason and request approval. Magento records the reason code and review, and the plan expires after 15 minutes.
3. A different administrator opens **Reviewed Corrections**, reviews the archived values, and selects **Approve and Apply Correction**. The requester needs **Request Configuration Corrections** and the native permission in the table. The approver needs **Approve Configuration Corrections** and the same native permission. Approval rechecks both accounts and their grants.
4. To decline a pending plan, choose **Reject Without Changing Configuration**. A different authorized reviewer can also reject a stale plan before expiry. This closes only the selected plan and records a linked rejection. Repeating the same decision by the same reviewer returns the original receipt.
5. For an approval, open the correction receipt. The ledger links it to the source and records the committed physical change. Web requests that lost a response can be retried with the same plan by the same approver. A completed plan returns the existing receipt and refreshes Magento's configuration cache.

The correction restores the exact prior website override or removes the override to restore inheritance. An explicit **No** remains an override, as does a zero price or zero free-shipping minimum. Supported amounts use 1 to 12 digits before the decimal point and up to 6 digits after it. Magento requires the Sales minimum order amount to be positive. Supported flags are Magento's stored `0` and `1` values. Store views with their own override keep it. Blank or malformed values, deployment-managed settings, and events outside website scope are ineligible.

The source revision must still match the row at proposal and approval. Approval also checks the reviewed default revision and value. Ordinary inserts, updates and deletes through Magento or directly through SQL advance revision counters in the same database transaction, including when a later write restores the old value. The correction, approval and receipt commit together. A database administrator who can replace triggers, restore tables or alter the ledger also controls the guard's trust boundary. Use independently stored evidence for investigations involving that access.

Review storefront behavior after approval. Carrier availability can change delivery choices, guest checkout can change whether shoppers need an account, and a minimum order rule can change which carts reach checkout. Changes apply to subsequent configuration reads. For any further edit, use Magento's normal configuration workflow.

## Review and end active Admin sessions

**Active Admin Sessions** shows Magento's live session records using the configured Admin session lifetime. The list represents Magento security records, which can persist until expiry and do not certify that a browser is open or MFA has completed. The personal-details permission controls whether other Admin account IDs are displayed. The session record ID is a database reference. Credentials, session secrets and network addresses are outside this view.

The termination permission is separate from the session view permission. Select **Terminate** on another active record, review the record ID, and enter your current Admin password. Magento's Admin authentication and MFA rules apply to the page. The step-up verifies local credentials without broadcasting the password to authentication observers and applies Magento's lockout policy to a failed password. External identity-only accounts without a verifiable local Admin password cannot use this action. Use normal sign-out for your current session.

A successful termination marks the target session through Magento Security's session status and records an activity receipt in the same transaction. Magento rejects that session on its next normally protected request. An operation already running in the target request can finish.
