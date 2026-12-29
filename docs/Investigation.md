# Investigate a request or record in Admin

Open **System → Tools → Admin Activity Log** and select an event. Select **Open Full Request Timeline** to see the retained events with the same recorded request correlation. Follow a parent link to see the explicit parent, including a parent recorded under a different correlation. Open an event to inspect its recorded changes and the existing current-value comparison where available.

Select **Open Record and Scope History** to follow the same record across requests at the exact storage scope recorded on the source event. This view is available when the event has a record type, record ID and scope. History stays usable after the underlying record is deleted while its activity events remain available. Use the source link to return to the original event or switch back to the request.

In **Recorded Changes**, select **History for** a field to open the record and scope history filtered to that exact field. The source event remains the timeline reference. A field link appears only when record history is available and the field name can be used unchanged as a timeline filter.

Each view opens around the source event, identified in the table, and orders rows by event ID from newest to oldest. Occurrence times are UTC. Select **Older Events** or **Newer Events** to move through the retained rows, and **Return to Source Event in Timeline** to reorient. A page reference remains useful if the event at that boundary has expired. If retention removes the source itself, reopen the timeline from a surviving event.

Use **Timeline Filters** to find events by exact changed field name, numeric Admin ID, channel or UTC occurrence time. All selected filters must match. Field names are case-sensitive. A search for **price** excludes an event that changed **special_price** alone. Start and end times are optional and inclusive. If an end time specifies a minute without seconds, the filter includes the full minute.

Applying or clearing filters starts again around the original event ID. The source row appears when it matches. **Return to Results Around Source** reopens the anchored results with the current filters. Page controls and the switch between request and record history carry the applied filters. **Clear Filters** restores the full timeline around the source. An invalid input clears the filters and displays a validation message.

The **View Admin Activity Log** permission grants access to the timeline and captured numeric Admin IDs. **View Personal Activity Details** enables captured usernames, initiator references and additional record identifiers. The unfiltered timeline shows field names. Select an exact field to compare its **Before** and **After** values in each matching row. A missing row, a stored NULL, an empty string and the value zero have distinct displays. Opening the event shows its other captured changes. Only retained events contribute to the timeline. Adjacent entries can have gaps due to filters, expiry or writes outside the capture coverage.

## Export a filtered journal

On the **Admin Activity Log** listing, apply at least one grid filter, review the matching rows, and select **Export Filtered CSV**. The download uses the same filters and sort order across all pages and includes up to 1,000 matching entries. The exact SKU filter also matches a recorded previous SKU. For more than 1,000 matches, narrow the date window, SKU or other filters and try again. An empty result displays a message.

The action requires **View Admin Activity Log** and **Export Filtered Activity Journal**. **View Personal Activity Details** additionally grants the captured username and initiator columns. The UTF-8 CSV includes the permitted journal metadata, even for columns hidden by the current grid view. It excludes field values, stored network addresses and session references. Cells that resemble spreadsheet formulas are prefixed with an apostrophe.

The journal records a successful export as `evidence.journal_export` before issuing the download. Its detail shows the number of rows, the names of the applied filters and whether the file includes personal columns. Filter values and exported rows are excluded from the audit detail. When the audit write fails, the file is withheld.

## Check for intervening edits

In 1.0.0 the Admin AJAX default could cause **Activity is unavailable** even when the journal contained a newer entry. Upgrade to 1.0.1 and refresh the Admin assets. In two separate authorized sessions, open a product in one editor, change its special price in the other, then run the check in the first editor. Verify the linked event appears without discarding any unsaved input. If an error persists, review session validity, permissions and deployed assets before saving.

On a supported native Magento record page, choose **Check for Newer Changes**. The check uses the highest retained event ID seen when that record's history was rendered, or zero if the history was empty. The result lists at most the five newest entries with larger IDs across all scopes. It keeps the original reference when you repeat the check. Each link opens in a new tab so the current form stays open. The button makes one request per click. It does not poll a dormant session.

The Admin needs both journal access and native record permission. The response includes time, event ID, type, scope and changed field names. It omits usernames, initiators, network data and field values. The supported pages cover products, categories, Admin users and roles, integrations, CMS pages and blocks, orders, credit memos and sales rules.

This is a review aid. An open editor who has not saved, an untracked field, a removed event, or a transaction committing later with a lower allocated ID can escape the check. Another writer can commit after the check. It never locks, refreshes or overwrites the form. If the check is unavailable, inspect the record and the journal before saving.

## Acceptance checks

1. Open a request with more than 25 captured events and select an event near the middle. Check that up to 25 rows appear, the source is marked, both page controls cover the request without overlap when moving in one direction, and event and parent links open the intended detail.
2. Open the same record and scope history. Confirm the same source is present. Verify that separate requests for this exact record and scope appear, and writes at other scopes stay outside the view.
3. Repeat with a role that has **View Admin Activity Log** only. Verify the actor column uses numeric Admin IDs and that usernames, initiator references and additional record identifiers are absent. Repeat with the personal permission and check that captured actor names are visible. A role without view access must be denied at the timeline route.
4. On a product with an open edit form, save a separate price change from another session. Check for newer entries and inspect the link without discarding the first form. Repeat with only journal access and verify that the record check is denied.
5. Visit a stale page reference or open a link whose source event has been pruned. Verify recovery to the source timeline or the activity listing. Change the mode to an unknown value and confirm the view returns to the source event with a message.
6. Use an anchor that changed only **special_price** and select the **price** field. Verify that matching rows around the source appear and the source stays available through **Back to Event**. Combine the field filter with the actor, channel and UTC time filters. Check rows just inside and outside each boundary.
7. Page through matching results and switch between request and record history. Confirm that the filter controls retain their values and the view stays scoped. Clear the filters and verify that the anchor returns to the table. Try a reversed UTC range and check for a validation message.
8. Open a recorded change for a record with both **price** and **special_price** history. Follow each field link and confirm that the exact field filter and original record and scope are preserved. Verify that an event without a record scope has no field history links.
9. Filter the journal to a SKU with matching events across several pages, including an event that records a previous SKU. Export the list and compare event IDs and sort order. Check the resulting **evidence.journal_export** entry for the row count and filter names.
10. Test a role with view access alone, then add the journal export permission. Verify the first role has no export button and direct requests are denied. Verify the role with both permissions can download, while the username and initiator columns require the additional personal permission. Try an empty result, a filter with more than 1,000 matches, a GET request and a POST with an invalid form key. Verify each request returns without an attachment.

The default page uses an event-ID range on each side of the source. Each later page uses a matching range plus a one-row probe for the opposite page control. The same filter predicates apply to the ranges and probes, scoped by the stored request or record and scope. The application fetches up to 25 display rows and at most two lookahead rows per page after the source lookup. Links carry the source event ID, mode, filter values and optional event-ID cursor.

Field matching checks recorded JSON keys in the database. A row with only a historical field summary can match its complete recorded field names. The field comparison shows **Unavailable** for an incomplete or missing change. It displays only the selected field’s values.
