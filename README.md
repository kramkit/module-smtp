# KramKit SMTP & Email Delivery

**1.0.0-rc.2 · Composer compatibility candidate for Magento Open Source**

Choose a relay per store view, check the connection without sending mail and trace a missing order confirmation. An optional sales outbox can recover when the relay reports a temporary failure. A lost final reply requires a provider check before any new submission.

Read [verification and limitations](docs/Verification.md) and the [changelog](CHANGELOG.md). This build is for evaluation. Routing and the sales outbox start off. Magento keeps its usual transport under the default live policy. Set an isolation policy before restoring any production data.

| Task | Guide |
|---|---|
| Configure passwords, authorized tests and staging | [Providers and environment policy](docs/Setup.md) |
| Connect a Google or Microsoft mailbox | [OAuth](docs/OAuth.md) |
| Diagnose an order, export evidence and manage retention | [Delivery history](docs/History.md) |
| Pause, drain or reconcile a sales event | [Sales outbox](docs/Outbox.md) |

## Install on an isolated test store

1. Confirm the dependencies in `composer.json` against the installed application. Use a disposable Magento instance with outbound mail restricted to test relays. Check other transport plugins, environmental mail restrictions and the existing Magento route before enabling this module.
2. Install with `composer require kramkit/module-smtp:1.0.0-rc.2`. For archive installation, use `app/code/KramKit/Smtp/` and confirm that `registration.php` is directly inside this directory.
3. Run the following commands from the Magento root using the filesystem owner. Compile and deploy static content as appropriate for the installation mode.

```sh
bin/magento module:enable KramKit_Smtp
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f --area adminhtml en_US
bin/magento cache:clean config compiled_config layout block_html
bin/magento kramkit:smtp:check
```

Use the Magento-supported runtime for your exact release. The candidate uses Symfony Mailer and Mime 6.4.53 or 7.4.27 and later compatible patches, OpenSSL, cURL, JSON and mbstring. Match the Symfony line to your Magento release and keep Composer security checks enabled. Magento cron runs outbox processing and bounded cleanup. Use shared database locks and sessions in multi-node installations. The schema adds twelve tables. Keep Magento encryption keys and the database backup in protected storage.

For an upgrade from 0.1.0-alpha.1, back up the database, configuration and keys. Preserve existing deployment profiles. Replace the module directory, run the installation commands and restart long-running consumers. Recheck inherited scopes before resuming sends. History records minimal evidence by default for managed submissions. Recipient search and sales linking require explicit opt-in. Review privileges for each new Admin tool.

## Define a relay

Add a top-level entry to the array returned by `app/etc/env.php`. Merge it with the existing deployment configuration. Use a verified SMTP hostname, your actual store codes and deployment-managed secrets. The following placeholder hosts cannot deliver email.

```php
'kramkit_smtp' => [
    'profiles' => [
        'orders' => [
            'host' => 'smtp.example.test',
            'port' => 587,
            'security' => 'starttls',
            'auth' => 'plain',
            'username' => '#env(ORDERS_SMTP_USERNAME)',
            'password' => '#env(ORDERS_SMTP_PASSWORD)',
            'stores' => ['default'],
            'timeout' => 10,
        ],
        'reserve' => [
            'host' => 'reserve.example.test',
            'port' => 465,
            'security' => 'implicit',
            'auth' => 'login',
            'username' => '#env(RESERVE_SMTP_USERNAME)',
            'password' => '#env(RESERVE_SMTP_PASSWORD)',
            'stores' => ['default'],
            'timeout' => 10,
        ],
    ],
],
```

- Use a short profile name starting with a lowercase letter. Only lowercase letters, digits, hyphens and underscores are accepted, up to 48 characters. The name appears in Admin and CLI. Never put secrets or email addresses in it.
- Make secrets available to PHP-FPM, CLI and any worker that sends mail. Restart long-running workers through your deployment process after a change. Keep env.php private. Manage secret values outside version control and use a separate identity for each route.
- Choose `starttls` for mandatory STARTTLS or `implicit` for TLS from the first byte. The connection verifies the certificate and peer name using PHP's trust store. Only TLS 1.2 and 1.3 are allowed. Ports run from 1 to 65535. Timeout is a socket timeout of 1–60 seconds, with a default of 10. Total send time can be longer.
- Both `plain` and `login` require TLS and a successful SMTP authentication reply. Use only credentials the provider supports for SMTP. For OAuth, configure a [Google Workspace or Microsoft 365 profile](docs/OAuth.md).
- Each profile must explicitly list every allowed store view code. Add `admin` only if the profile should serve messages originating in the Admin store. The primary and standby must use different host/port pairs. Omit the reserve profile when it is unnecessary. Confirm that both providers authorize the sender and return path, and can receive the same customer data.

## Check before enabling

1. Under **Stores → Configuration → KramKit → SMTP & Email Delivery**, save a primary profile for one view. Keep routing disabled during setup. Choose a distinct standby only if both can handle the same sender and recipient data.
2. Open **Stores → Settings → SMTP Routes**. Review inheritance, the ambient mail switch and any transport conflicts. A default rule also affects the Admin store and new views that inherit it. Configuration saves, CLI file locks and application imports validate the affected enabled routes. Check direct edits to a deployment file with the offline command.
3. Grant **Configure SMTP and Email Delivery** and the separate **Check Saved SMTP Connections** permission. Run **Check connection** on a saved view. A per-store lock and 30-second cache cooldown protect Admin probes. The first CLI command below checks all views offline. The next authenticates at each relay without an envelope. The last explicitly requests DNS lookups for one sender.

```sh
bin/magento kramkit:smtp:check --json
bin/magento kramkit:smtp:check --store=default --connect --json
bin/magento kramkit:smtp:check --store=default --dns --identity=sales --selector=mail --json
```

Exit 0 indicates valid requested route checks. An inactive empty route is reported as unconfigured. Exit 1 indicates a failed check, unavailable settings or policy restriction. Exit 2 indicates an invalid option. DNS observations are informational. Check the sender, return path and provider policies independently.

4. Preview a synthetic message to a deployment-approved address if required. The [setup guide](docs/Setup.md) explains test permissions and limits. Enable routing for the verified view, confirm a synthetic transaction and check **SMTP Delivery History**. Check other views before widening the scope.

## What happens on failure

Magento's current-store **Disable Email Communications** guard remains in place. When routing is enabled, KramKit also checks the template's store. Either switch can suppress a send. For direct transports without template options, the current Magento store applies. A send blocked by core before this module runs has no module log entry. A disabled KramKit route delegates to Magento under the live policy.

A configured standby may be tried once if the primary fails before the first SMTP greeting completes, including a socket error, a failed implicit TLS connection or a temporary greeting rejection. The standby independently requires TLS and authentication. STARTTLS negotiation failure, sign-in failure, a permanent rejection or any failure after message submission begins ends the current submission without switching providers. An enabled route never falls back to native mail. Invalid standby settings fail the entire route before connecting.

| Log status | Action |
|---|---|
| `invalid_route`, `invalid_message` | Check saved profiles, allowed stores, environment secrets, sender and return path |
| `connection_failed`, `negotiation_failed` | Review DNS, network access, port, trust chain and required TLS mode |
| `authentication_failed` | Verify permitted authentication mechanisms and credentials |
| `temporary_failure`, `rejected` | Review the numeric SMTP code and stage at the provider |
| `submission_failed` | Inspect the envelope and provider availability |
| `uncertain` | Reconcile the submission with the provider before any new attempt |
| `accepted` | The SMTP relay returned a final 250. Look for a provider event to establish later delivery |

Failures and standby use go to the Magento logger. Successful primary submissions are optional in the Magento log. History has its own recording setting. Search for `SMTP submission` and the random `submission_id`. KramKit reserves `X-KramKit-Submission-Id` and replaces any prior value on the cloned email with the generated reference. Other provider headers remain intact. Providers may strip or omit custom headers. The module records no recipient, subject, body, attachment, raw server reply or password in these diagnostic fields. Configure retention and access on the Magento log destination. Other installed software may log separately.

## Boundaries and rollback

This module intercepts Magento's mail transport. Plugins that replace or bypass it, direct provider API calls and independent jobs need their own isolation and retry controls. Verify competing mail plugins before enabling a route. Block customer mail at the network boundary on clones. A caller can retry a failed synchronous request independently. SMTP acceptance cannot establish inbox placement or exactly-once delivery.

1. Stop new outbox captures with **Draining**, keep the worker and existing routes available, and review all pending, in-flight and uncertain events. Reconcile the provider's evidence with the outbox before taking further action. Switch the outbox off when safe. See [rollback controls](docs/Outbox.md).
2. Verify the previous Magento transport at an authorized test destination. Disable KramKit routing at every overridden scope, clear the configuration cache, restart consumers and verify the effective routes and native path. Record each store override so a later reactivation restores the intended settings at every level.
3. Preserve the event ownership tables, application fence and required keys until the rollback and review are complete. Disconnect OAuth grants before removing profiles. If removing the module, maintain independent staging protection, disable it in maintenance, rebuild DI and static assets, and verify the original path before resuming operations. Never restore an older queue snapshot over later provider acceptances.

Licensed under the [MIT License](LICENSE).
