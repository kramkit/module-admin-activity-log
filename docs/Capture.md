# Capture coverage and extension contract

The Admin **Activity Health and Coverage** page shows the current journal status and supported Magento entry points. Use the event detail to distinguish a stored value, a missing physical row and an unavailable current record. An observed operation identifies an attempt. A successful model event describes a persisted field transition. Native async outcomes describe a saved Magento operation status.

## Product and inventory transactions

For a product or configuration save, the observer checks that the model uses the active default connection and transaction. An unsupported connection increments the capture diagnostic. A locking read captures stored values before the write, including the last committed value when a transaction has an older consistent snapshot.

A single product write can change several store views. The journal keeps a separate event per physical scope. Compatible rows share an insert within the product transaction, with up to 250 rows or 256 KiB of projected values per batch. Different column sets, including omitted labels, start separate batches. A change to just one scope uses the usual single insert.

For an existing product with an unchanged SKU in an Admin transaction, the standard linked-product provider can check all three native link types with one existence query. This happens at the provider read, after any prior link removals. An empty result populates Magento’s usual empty related, upsell and cross-sell lists. Existing links, preloaded lists, other products, custom type maps, different link fields and detected collection loading plugins use native loading. This does not add link content to the journal. Test link extensions and imports on a store copy, including adding and removing links during a price edit.

When the current product has an unchanged, locked SKU, the native attribute repository needs the attribute codes to resolve its list. For an exact unpaged product set lookup the module projects just that column from the repository's query. It keeps the joins, grouping and filters, uses Magento's own attribute objects and answers the matching count from this iteration. It reads the live membership again on every call. It does not cache product values or infer stored prices from the edit form.

A different collection or repository class, observed collection loads, other interception on the supported iteration and loading methods, a different selection or a nested request uses native loading. Test any extension that changes attribute collections, search criteria or attribute metadata with the actual store layout. Verify the set contents and order, product flags and prices at every store scope and the stored journal after rollback.

For an existing product with an unchanged SKU, Magento reads the default source during legacy stock synchronization. The module applies a row lock to the exact, unpaged lookup after the legacy stock read. A collection preference or an additional plugin on `getData` or `getSize` keeps the regular collection path. Only the single matching result can supply its own count and before-image. Reuse requires the same source object, stored SKU, source code, quantity and status. Magento runs the native write. The product after-read also checks the persisted source ID, SKU, status and decimal quantity. An unexpected change creates a source event even if the input looked unchanged.

During a matching legacy sync, the first native product type lookup can read the locked product identity after the write. The module shares the ID, SKU and type only within that synchronization, with the standard type resolver, an exact SKU match, a transaction and three empty InventoryCatalog request caches. The optimization requires the standard ID, SKU and type caches and resolvers. Replaced resolvers, extra execute plugins, custom storage or a different product keep Magento’s own lookup. Temporary mappings are released on return or failure. Existing cache entries take precedence. The final comparison reads physical source columns directly, including the stored decimal quantity. Check any customizations of InventoryCatalog lookup services and caches during qualification.

New sources, changed quantities or statuses, deletions, batches and writes outside the product save use separate inventory snapshots. A further source operation or nested product save closes a pending comparison first. A failed write clears temporary state. Check custom plugins that reorder events, change connections or write outside Magento's source resources on a copy before deployment.

### Mass attribute edits

The native product mass attribute action records one child event per changed product and physical scope. It groups consecutive rows with identical columns into inserts of up to 250 children, flushing before their combined projected values exceed 256 KiB. A single larger event is written separately. This threshold measures encoded field bytes before SQL quoting. The parent and terminal events stay separate. An unchanged replay has no product changes. An outer transaction rollback removes the product changes and journal rows together.

## Regression scenarios

| Fixture | Expected evidence | Exclusions |
| --- | --- | --- |
| Admin accepts credentials, rejects credentials or explicitly signs out | One event per matching native hook. Authenticated username and ID only on credential acceptance and completed explicit sign-out. | Early rejects without backend events, upstream identity-provider results, MFA completion, session expiry and forced sign-out. |
| Edit a tracked product price, then save the same price or roll back a different price | One update for the actual change per physical scope. Repeated value and rollback leave no product change event. | Names, descriptions, shopper pricing and secondary index state. |
| Add and remove a scoped configuration override | Separate events for physical creation and deletion. An untracked field contributes to the sanitized exclusion counter. | Credentials, arbitrary paths, untracked fields and values supplied by deployment configuration. |
| Add a role grant, save it again and remove an integration grant | Changed ACL resource lists with a stable role or integration ID. Repeated identical grants leave no change event. | Role names, identity fields, endpoints, credentials and custom permission strings absent from Magento's ACL resource declarations. |
| Save, update and delete a CMS page using synthetic text | Physical publication-status and store-assignment changes. A rolled-back update leaves no event. | Title, URL identifier and body. |
| Add a source item, edit quantity, then delete it | Quantity and status history using the native source-item ID, stored SKU and source scope. | Reservations and low-level stock deduction paths that bypass source-item save and delete resources. |
| Run a mass price edit and complete a native bulk operation | Changed product rows under a batch parent. A bulk worker links to the recorded scheduling request and reports its native status when available. | Raw message content, replay prevention imposed by the audit module, non-interceptable workers and missing Magento status rows. |
| Import a valid and invalid product batch | Separate validation and processing parents, finished-batch field changes and invalid row numbers reported by Magento. Separate HTTP requests have distinct correlations. | Raw CSV fields and errors. An import can partially commit and its snapshots can include overlapping external edits. |

Category history includes position, level, parent and known integer store overrides. CMS rows include publication and store assignments. Sales history includes order state, registered status, credit memo state and total, and selected sales rule settings and website assignments. It excludes customer names, addresses, comments, passwords, tokens, payment details, coupon codes and arbitrary conditions or actions. The journal can retain scope labels, SKUs and authenticated Admin usernames. Direct SQL and paths that bypass the listed hooks lie outside capture.

## Identity and correlation

Magento supplies Admin identity from its authenticated backend session and REST or GraphQL identity from the active authorization context. The journal stores an authenticated customer as `customer` without an ID. Native integration identity is a Magento integration ID. Headers, IP addresses and CLI arguments supply no actor identity. Anonymous frontend and guest API operations stay outside general entity capture.

The journal assigns an opaque correlation ID to the request, job or message. A bulk worker uses the scheduling evidence associated with the native bulk UUID when available. The worker remains the executor and its trusted initiator stays separate. General queue delivery and cron-cycle events are observations because individual job outcome handling can occur inside Magento. Workers that bypass the instrumented transport and bulk classes have no equivalent guarantee. Core CLI mutations with an eligible capture hook use the `cli` channel without implying an Admin identity. Commands that bypass those hooks have no entity history.

The default database transaction includes supported model and resource audit rows. The model skips unsupported connection layouts. Import writes span multiple Magento transactions. Correlation for native queue retries with a persisted operation key follows Magento's bulk parent. A completed result for the same persisted item is not added again unless its stored status changes. Operations that Magento treats as a new item receive a new item history.

## Third-party adapter

Use `KramKit\AdminActivityLog\Api\CaptureAdapterInterface` to declare a unique `ext_vendor_entity` type and up to five fixed fields classified as `boolean`, `integer` or `decimal`. Declare those fields in reviewed source. Omit personal data, tokens, system secrets, arbitrary text and identifiers controlled by request input. Numeric form alone does not make a value safe to record.

Call `KramKit\AdminActivityLog\Api\CaptureJournalInterface::record()` after the business write while the same default connection transaction and its record locks are still active. Use the durable integer entity ID and supply physical before and after snapshots grouped by `default/0`, `websites/<id>` or `stores/<id>`. Omit a key for a missing physical row and pass `null` for a stored SQL NULL. Let Magento handle commit, rollback and retry. Call the journal only once for each intended transition. The adapter must preserve validation and authorization in its original entry point.

For a synthetic extension that tracks a warehouse capacity flag, declare `['enabled' => 'boolean']` and write entity 21 at `stores/2` from `false` to `true`. Expect one `ext_vendor_capacity.updated` event in that scope. An identical save and a rolled-back save each contribute zero events. Input such as `PRIVATE_CANARY` is rejected without entering the journal or diagnostics. Include these cases in an extension's release fixture and verify mixed scope, retry, raw write and exclusion behavior on its supported Magento versions.
