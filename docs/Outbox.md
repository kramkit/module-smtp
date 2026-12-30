# Sales email outbox

The outbox is off by default. Turn it on per store view under **Stores → Configuration → KramKit → SMTP & Email Delivery → Sales Email Outbox**. Use a KramKit SMTP route permitted by the deployment's live email policy. The standard Magento worker and the KramKit cron job can run concurrently. Give operators access to **Stores → SMTP Outbox** through the **Manage SMTP Outbox for All Stores** permission. This permission covers the installation.

## Eligible notifications

The initial order, invoice, shipment, and credit memo senders can queue an event when all of the following apply:

- The sales entity was saved in the previous 15 minutes and its native email flags are unset. The source, order, and store are available on the same Magento database connection.
- Both the corresponding sales email and KramKit routing are enabled for that store. The store uses the standard registered or guest Magento template with an empty copy-recipient setting.
- The sender uses one customer address and a saved order reference. The fresh render must use the same store, sales entity, template, and customer address. Outbox permits cover a single customer recipient and messages without attachments.

Magento keeps ownership of emails already in its queue and other notifications, including comments, account confirmation, password resets, contact forms, newsletters, customized sales templates, and the specialized invoice, shipment, and credit memo service notification entry points. Validate theme overrides and event observers before opting in to the four supported notifications. Include any required changes to customer notices and data handling in that review.

## Delivery and expiry

KramKit records the event type, sales and order IDs, store ID, and a keyed proof of the original customer address. The proof binds the address to that sales event and store. A worker reloads the references and renders through Magento with the current template, store, and relay credentials. A changed store or address, removed source, changed eligibility, or Magento encryption key rotation can require operator review. Queue rows contain no address, rendered content, credentials, or authorization links.

The capture transaction writes the event ownership and the Magento mail flag together. Magento's asynchronous worker excludes these events, and KramKit's fence remains in place through mode changes. For an unchanged source, the worker commits the SMTP acknowledgement and Magento’s sent flag in one transaction. The native queue flag stays off. A crash before this commit leaves a handoff for reconciliation.

Each claim has a 10-minute lease. Before the worker hands off to a relay, it records a submission ID and the handoff in the database. A stopped renderer can be reclaimed after its lease. An expired handoff lease or missing SMTP confirmation puts the event in **Uncertain**. Retain the ID from the attempt and use provider activity to determine what happened. SMTP can confirm acceptance by the relay. Delivery to a recipient's inbox is a separate event.

The outbox retries connection failures and SMTP temporary failures that show non-acceptance. Its delays increase from 45 seconds to 1 hour with additional random jitter. It stops after eight known failures or 24 hours from capture, whichever comes first. Permanent rejection and an invalid configuration go to **Dead**. Recipient mismatches and render failures also go to review. The rate limit is shared across all outbox traffic to each SMTP hostname and port. Five consecutive connection, provider throttle, authentication, negotiation, or uncertain failures open a circuit for five minutes. After the cooldown, one attempt tests the endpoint.

Terminal events release their recipient proof. Outbox ownership markers remain to prevent recapture of a previously owned entity. Attempt history expires after 30 days once an event is outside uncertain review. Cron applies bounded cleanup. Configure monitoring for the Magento application log message `SMTP outbox event requires review`. This alert uses application logging and works independently of the delivery relays.

## Operator controls

| Mode | New eligible events | Existing events |
| --- | --- | --- |
| Running | Enter the outbox | Workers process due events |
| Paused | Enter the outbox | Workers stop before new handoffs |
| Draining | Follow the standard Magento path | Workers finish the existing queue |
| Off | Follow the standard Magento path | Workers stop before new handoffs |

A relay handoff already underway can complete after a mode change. Event expiry continues in every mode. For rollback, drain the queue and address review entries before switching off the outbox. Preserve the ownership tables and application fence while any captured events need review. Use **Pause** if the provider must receive no new outbox handoffs while you investigate.

Inspect an event before cancelling it or confirming the provider outcome. For **Uncertain**, find the attempt's submission ID in the provider's logs or event system and verify that the original relay process is finished. Provider confirmation of acceptance closes the event as accepted. Verified non-acceptance closes the event for review. An unresolved attempt stays uncertain. The outbox issues no replay from any of these review actions.

From the Magento root, use the same operations through the CLI.

```sh
bin/magento kramkit:smtp:outbox status
bin/magento kramkit:smtp:outbox list uncertain
bin/magento kramkit:smtp:outbox attempts 42
bin/magento kramkit:smtp:outbox mode paused
bin/magento kramkit:smtp:outbox mode draining
bin/magento kramkit:smtp:outbox work 25
bin/magento kramkit:smtp:outbox review 42 confirm-accepted --provider-confirmed
bin/magento kramkit:smtp:outbox mode off
```

## Stress proof

Run from this module's root with PHP CLI, PCNTL, a disposable Magento installation, a private local MySQL socket, and an empty proof schema named `queue_proof` or `queue_proof_SUFFIX`. This test creates synthetic tables in the proof schema and drops them on completion. It exercises the production claim, worker, retry, quota, expiry, and reconciliation code with a synthetic receiver.

```sh
php Test/Integration/outbox-stress.php /path/to/disposable/magento /tmp/private-mysql/mysql.sock queue_proof
```
