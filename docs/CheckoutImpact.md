# Checkout impact

Open **System > Tools > Activity Findings**, select a **Checkout configuration changed** finding, and open a supporting event. The event’s **Checkout Impact** section is also available when opening the same event from the Activity Log. Viewing the event requires **View Admin Activity Log**. Access to Magento configuration and correction actions follows their existing permissions.

The section compares the captured event’s after-state with the current row at the recorded scope. It then shows the checkout setting for each current storefront view in that scope. A Default event covers all storefront views. A website event covers that website’s views. A store-view event covers that view alone. The table labels disabled views and shows 25 views per page in ID order. Use **Previous** and **Next** beneath the table.

**Stored Source** identifies the nearest physical row by store view, website, then Default. A lower-scope row takes precedence in this database comparison, even when it contains an unsupported value. A deleted row allows the comparison to look at the next parent. A stored zero remains explicit for Yes/No settings, Flat Rate price, and the Free Shipping threshold. Minimum Order Amount requires a positive amount.

**Magento Scoped Value** comes from Magento’s store-scoped configuration service. The report validates values before showing them. The configured value may come from module defaults or deployment configuration, and the service can reflect Magento’s configuration cache. A difference is a reason to check the active configuration, scope, and cache state. The report leaves checkout configuration and caches unchanged. If Magento and the current store tables disagree about a store view’s identity or website, the report marks that scope mismatch and omits the scoped value for that view.

Review the event history if the current row differs from the recorded result. Follow the suggested checkout check in the intended storefront with a representative cart. Confirm the merchant’s intended result before resolving the finding. Shipping and payment eligibility and minimum-order validation can also depend on cart contents, addresses, totals, taxes, and extensions.

| Setting in the event | Storefront check |
| --- | --- |
| Allow Guest Checkout | Continue checkout while signed out. |
| Flat Rate availability | Check delivery options with an eligible address. |
| Flat Rate price | Check the delivery charge on a representative cart and address. |
| Free Shipping availability | Check delivery options with an eligible cart and address. |
| Free Shipping minimum order amount | Compare carts just below and above the threshold. |
| Check / Money Order availability | Check payment options with an eligible cart and billing address. |
| Bank Transfer Payment availability | Check payment options with an eligible cart and billing address. |
| Cash On Delivery Payment availability | Check payment options with an eligible cart and billing address. |
| Minimum Order Amount validation | Try proceeding with a cart below the intended minimum. |
| Minimum Order Amount | Try carts just below and above the minimum, with Minimum Order Amount validation enabled. |

## Acceptance checks

1. In an isolated Magento installation, use two websites with three store views total. On the first website, create one inheriting view and one with **Allow Guest Checkout** explicitly set to **No**. Set Allow Guest Checkout to **No** at Default and then save **Yes** on the first website. Open the supporting website event from the corresponding finding. Verify that the inheriting view shows the explicit website row and Yes, the overridden view shows its explicit zero and No, and the other website’s view is absent. A Default event includes all three views, with the appropriate lower-scope rows.
2. Select **Use Website** for the overridden store view and save. Open the delete event. Verify that this view alone appears, the current row at the captured scope is absent, and the website row supplies the stored comparison. Reopen the original event for the overridden view and verify that its after-state differs from the current row. The recorded transition stays visible. Open the same event after deleting the view in the fixture and verify that the report explains the missing scope.
3. Set a website Flat Rate charge to a decimal such as `12.50`. Compare the stored and resolved values for an inheriting view and confirm that equivalent decimal formats agree. In the isolated fixture, introduce a validated deployment override or hold a known stale config cache long enough to see a genuine difference. Verify the stored and resolved values and that the page opens without changing configuration. Verify that unsupported values never appear in the impact section.
4. Verify a checkout event as an administrator with the event-view permission and without configuration-edit permission. Verify access to the event is denied without the view permission. An unrelated config event has no Checkout Impact section.
5. With more than 25 views in the event’s scope, navigate both directions and verify stable ID order and the absence of unrelated views. Open a page beyond the end of the current views and use **First Page** to return to the table.
