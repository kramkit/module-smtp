# Provider setup and isolated environments

## Profiles and permissions

Grant **Configure SMTP and Email Delivery** to operators who may assign profiles across stores. Grant **Manage Encrypted SMTP Profiles for All Stores** only to trusted credential administrators. Keep production credentials out of test environments, browser logs, terminal history and source control.

Open **Stores → Settings → SMTP Profiles**. Use a name such as `admin_orders`, revision 0 for a new record, a provider recipe, the requested SMTP credentials and the permitted store views. Use the displayed revision when replacing a record. Enter the complete settings and password each time. The server encrypts them together with the key and revision. It rejects stale revisions and reused passwords on endpoint changes. Reassign active routes before removing a permitted view or changing an endpoint. A deployment profile takes precedence over a matching database name. Reserve the `admin_` prefix for the editor.

For custom endpoints, list exact hostnames in `kramkit_smtp/custom_hosts` in `app/etc/env.php` and restrict network egress independently. The editor allows STARTTLS on 587 or 2525 and implicit TLS on 465. Curated recipes use STARTTLS on 587. Confirm the provider permits the selected authentication method, region, sender and envelope address. See the [deployment example](../README.md) for password profiles and [OAuth](OAuth.md) for delegated consent.

| Recipe | Credentials and endpoint |
|---|---|
| [Amazon SES](https://docs.aws.amazon.com/general/latest/gr/ses.html) | Choose a listed region and its regional SMTP credentials. Check sandbox restrictions and sender verification. Use an approved custom endpoint for other supported regions. |
| [Postmark](https://postmarkapp.com/support/article/811-what-are-the-smtp-details-api-tokens-i-should-be-using) | Use the transactional stream SMTP access key and secret at smtp.postmarkapp.com. |
| [Twilio SendGrid](https://www.twilio.com/docs/sendgrid/for-developers/sending-email/integrating-with-the-smtp-api) | Use the literal username apikey and a restricted mail-send key at smtp.sendgrid.net. |
| [Mailgun](https://documentation.mailgun.com/docs/mailgun/user-manual/sending-messages/send-smtp) | Use the sending domain's SMTP credentials in its [assigned region](https://documentation.mailgun.com/docs/mailgun/api-reference/api-overview). US, EU and AU presets are available. |
| [Brevo](https://help.brevo.com/hc/en-us/articles/7924908994450-Send-transactional-emails-using-Brevo-SMTP) | Use the SMTP login and SMTP key at smtp-relay.brevo.com. |
| [Mailjet](https://documentation.mailjet.com/hc/en-us/articles/37251169295003--Quick-Start-with-Mailjet) | Use the API key and secret at in-v3.mailjet.com. |

These settings describe provider contracts. Verify each account and sender in its own authorized environment.

## Clone protection

Set a top-level `kramkit_smtp` deployment section before the first web request, cron job or queue consumer. Use `policy` set to `block` on a clone that must make no SMTP connection. Unknown policies also block. Omitting the policy selects `live`. Cloud environments identified by `MAGENTO_CLOUD_ENVIRONMENT` need explicit boolean `cloud_egress` approval for live managed SMTP. An unmanaged native route still needs the hosting platform's own restrictions. OAuth changes, probes and authorized test submissions require live policy.

For an isolated test mailbox, merge these keys inside the existing `kramkit_smtp` array. Define `sandbox` as a deployment profile permitted for each tested view, including Admin when needed. Keep production profiles and OAuth applications out of the clone.

```php
'policy' => 'sink',
'sink_profile' => 'sandbox',
'sink_sender' => 'tester@example.test',
'sink_recipient' => 'inbox@example.test',
'custom_hosts' => ['smtp.example.test'],
```

The sink creates an independent text-only notice with a random reference and one destination. Original recipients, Cc, Bcc, headers, content, links and attachments are discarded. Blocking or sinking raises a mail exception for the caller. Monitor any independent job that retries failures. Magento's core mail switch can suppress even the notice. Workers perform no new SMTP handoffs when deployment policy blocks live delivery. Keep direct provider clients, operating system mailers and network ACLs isolated separately.

## Authorized test mail

Under a live policy, define `test_recipients` inside `kramkit_smtp`, for example `['default' => ['qa@example.test']]`. Substitute an approved mailbox. Operators need both configuration and **Submit Approved SMTP Test Messages**. Under **SMTP Routes**, choose an address, preview the sender, content and endpoint, then confirm once within five minutes. Cancellation, reusing a confirmation and changing the preview do not submit a message. A test uses the selected primary even before route activation. It honors both core disable switches.

The database records the operator, store, timestamp, random reference and result. A shared lock limits reservations to three per minute across the installation. The last ten personal results are visible. Cleanup expires audit entries after 30 days in hourly batches of up to 1,000. A pending result after an interruption requires provider reconciliation.

## Sender observations

The optional CLI DNS check queries the system resolver for the requested identity only. Valid identities are `general`, `sales`, `support`, `custom1` and `custom2`. A selector is optional. The output contains domains and states. Local parts and TXT values are excluded.

- [SPF](https://datatracker.ietf.org/doc/rfc7208/) checks for an SPF policy marker at the configured envelope domain. A forwarding hop can change the evaluated sender or address.
- [DKIM](https://www.rfc-editor.org/rfc/rfc6376.html) checks the supplied selector at the From domain and reports empty key records. The relay may sign with a different domain or selector.
- [DMARC](https://www.rfc-editor.org/rfc/rfc9989.html) checks the direct From domain. Parent policy discovery, relaxed organizational alignment, full record syntax and actual message authentication need separate verification.

A resolver error, multiple matching records and an absent answer are separate results. Exact domain equality is a configuration observation. Check the provider's verified identities and inspect an authorized received message for final authentication results.
