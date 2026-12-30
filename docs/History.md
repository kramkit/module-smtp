# SMTP delivery history

Open **Stores → Settings → SMTP Delivery History** to review retained transport evidence. Start with the store view and either the opaque submission reference or the order number. Each observation shows the UTC time, originating store, template class, relay role, transport result, stage, SMTP reply code where available, elapsed time and a suggested next action.

History records observations from the managed SMTP route and observed suppression decisions. A successful SMTP response confirms handoff to the receiving server. A provider receipt may later confirm delivery or a bounce for at least one recipient. The receiving server and provider can report different stages of the same submission. Reconcile uncertain acceptance with the provider before resending.

**No send observed** means the selected order has no matching transport observation within the retained history. Magento may still report it as pending when the order has its send flag set and its sent flag is unset. **Suppressed** means the transport observed a policy decision. A disabled original route, an older expired observation or a message sent outside the managed transport can leave no row.

## Configure retention and Admin access

Under **Stores → Configuration → KramKit → SMTP History**, set a retention period from 1 to 90 days. The default is 30 days. Configure history recording, sales-order linking, and exact-recipient lookup at default, website or store-view scope. Existing observations stay available until expiry when recording is turned off. Shortening retention hides older observations immediately. Cron processes up to four batches of 500 transport observations and 500 receipts per batch, every 15 minutes. **Clear expired observations** processes one batch in the current role's permitted stores. Recipient digests and Studio links are deleted with their transport observation.

Assign the lookup permission separately from export, retention and recovery. Include the Stores and Settings parent menu permissions so a restricted role can reach History. Keep unrelated children denied. Export and manual purge also require lookup. Retention configuration is a global operations responsibility. Grant it to roles authorized to configure all applicable scopes. Eligible export shows up to the latest 1,000 matching observations. The CSV contains only the displayed transport metadata and provider evidence, and excludes sales identifiers, addresses, address digests, body, headers, sensitive links and attachments.

Magento Open Source supports resource permissions for Admin roles. To limit SMTP history by store view as well, add a role-ID map to `app/etc/env.php` alongside the module's existing deployment settings. The map applies to lookup, receipt evidence, exports, order resolution and manual expiry cleanup.

```php
'kramkit_smtp' => [
    'history_admin_stores' => [
        4 => ['north_en', 'north_fr'],
        7 => ['south_en'],
        10 => ['admin', 'north_en', 'north_fr', 'south_en'],
    ],
],
```

When the map is present, explicitly list every allowed store-view code for each role, including administrator roles that need access. Missing roles receive no history scope. Without the map, Magento Open Source history permission covers all store views. Installations with Adobe Commerce Advanced Admin Permissions currently receive no history scope. Keep the Admin panel closed to those roles until the Commerce authorization contract has been integrated and verified. The module continues recording, expiring and purging history under cron.

Sales-order linking is off by default. Enable it for the relevant store views and grant both **Magento_Sales::sales_order** and **Magento_Sales::actions_view** to the roles that need order lookup. The application checks privileges and the order's originating store on each request, even when a role or saved view has changed. Sales context comes from Magento's typed order, invoice, shipment and credit memo objects while building the message. The only sales value in the transport record is the optional order entity ID. Exact order searches also show up to twenty recent sales outbox events within the retention window, including queued events awaiting their first transport observation.

Exact-recipient lookup is off by default. The search requires one permitted store view with lookup enabled. The digest uses the active Magento encryption key and originating store, normalizes the domain and preserves the local part. Recipient addresses in To, Cc and Bcc are never stored by SMTP History. A search submits the address in a form POST and keeps the digest for the current Admin session. Clear the filters when finished. Key rotation makes prior recipient digests unsearchable through the new key. Views are private to each Admin account and retain store, status, template class and UTC date range.

## Optional Email Studio correlation

Email Studio can be absent. When installed and enabled, its existing delivery recorder owns the original delivery rows. SMTP History correlates their opaque IDs to the original transport object and exact originating store. Provider headers, callback authentication, provider configuration and send ownership stay with the existing integrations. SMTP History neither registers webhooks nor sends mail from the history page.

A verified provider event can add a receipt after SMTP completion. Delivery and bounce are distinct observations, and repeated callbacks for the same delivery and outcome produce one receipt. A bounce takes precedence in the submission's suggested next action while the original SMTP acknowledgement and any earlier delivery receipt remain visible. When multiple relay roles share a submission, receipts display on the latest transport observation. A receipt with a verified Studio delivery but without a transport link appears in the permitted store's unlinked receipt list. A callback that cannot resolve to a single eligible Studio delivery is excluded from scoped history and logged without its identifiers.

## Verification

`Test/Unit/HistoryTest.php` covers input normalization, store-bound digests, actual To/Cc/Bcc handling, sanitized evidence, builder reuse and failure isolation. Run it using the module's Composer autoload and a compatible Magento PHPUnit runner.

`Test/Integration/history-db.php` checks five synthetic role profiles against real MySQL queries, including cross-store denial, order authorization, pending order flags, receipt supersession and deduplication, unmatched receipts, privacy, scoped expiry, saved views and cursor pagination. Use a disposable Magento root connected to a dedicated `history_proof` or `*_history_test` schema. Prepare the module and Email Studio declarative tables and a sales-order fixture table. If using Magento's full sales schema, seed valid store IDs 81 and 82 in the test database. The probe inserts fixtures inside a transaction and rolls them back.

```sh
php Test/Integration/history-db.php /path/to/disposable-magento history_proof
```

Machine timings measure application checks. A timed human support exercise and authenticated Admin acceptance should be recorded separately.
