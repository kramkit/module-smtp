# Verification for 1.0.0-rc.2

Use the applicable security patches for Magento Open Source and its Symfony dependencies. The new Composer constraints allow the patched Symfony Mailer and Mime 6.4 series used by Magento Open Source 2.4.8-p5 and the patched 7.4 series used by Magento Open Source 2.4.9. Keep Composer security checks enabled. Use the [Adobe platform requirements](https://experienceleague.adobe.com/en/docs/commerce-operations/installation-guide/system-requirements) when choosing the runtime.

## Earlier 1.0.0-rc.1 evaluation

The earlier evaluation build targeted Magento Open Source 2.4.9 and Symfony Mailer and Mime 7.4.27. Use the [Adobe platform requirements](https://experienceleague.adobe.com/en/docs/commerce-operations/installation-guide/system-requirements) when choosing an application environment. PHP 8.5.3 was used for the main integration checks. A supplementary run on PHP 8.4.18 does not extend the platform support matrix. The isolated installation used MySQL 8.4 and an existing OpenSearch 2.12 service. Repeat the complete acceptance on the supported OpenSearch 3 stack before production.

## Reproduce the automated checks

Run the following in an isolated Magento root with development dependencies. For Composer installations, use `vendor/kramkit/module-smtp` for the module path. The wire tests need Bash, OpenSSL CLI and Python 3. They create a temporary certificate authority and an IPv4 loopback listener. No mailbox or provider credentials are used.

```sh
module=app/code/KramKit/Smtp
php vendor/bin/phpunit --no-configuration --do-not-cache-result \
  --bootstrap app/bootstrap.php "$module/Test/Unit"
bash "$module/Test/Integration/run-relay.sh" "$PWD"
bin/magento kramkit:smtp:check --json
```

For concurrency tests, use PHP CLI with PCNTL and an isolated, socket-only MySQL instance containing empty `oauth_proof` and `queue_proof` schemas. The harnesses assume a private temporary socket under /tmp with a disposable local root account and no password. They create and remove their own tables. Never point these commands at a shared database. Follow the separate [history database instructions](History.md) for the five simulated role profiles.

```sh
php "$module/Test/Integration/oauth-db.php" "$PWD" /tmp/private-mysql/mysql.sock
php "$module/Test/Integration/outbox-stress.php" "$PWD" /tmp/private-mysql/mysql.sock queue_proof
```

## Observed locally

- The unit suite passed 80 tests and 277 assertions on each PHP runtime. All 14 XML files passed their Magento schemas. Composer validation ran in strict mode.
- Seventeen SMTP scenarios covered STARTTLS, implicit TLS, PLAIN, LOGIN, XOAUTH2 for both provider profiles, missing TLS or AUTH, untrusted certificates, bad credentials, temporary greeting and authentication failures, explicit recipient rejection and lost acknowledgement. The probe had no MAIL, RCPT or DATA. Wire checks covered Bcc removal, separate envelopes, MIME alternatives, attachments and custom metadata.
- Magento rendered synthetic messages for two websites with separate store views, Unicode and right-to-left text, delayed send after changing stores, Reply-To, Cc, Bcc and a custom envelope sender. Both ambient and source mail switches suppressed submission. Sink mode removed original addresses and content. A connection failure produced one standby acceptance with a shared reference. An authentication failure ended without resubmission.
- The Admin review covered profile creation, a masked password, keyboard focus, inherited routes, a no-message probe, preview cancellation, one confirmed test, the audit and OAuth status. A restricted reader could view one store's bounce history. Order lookup, export, purge and other SMTP tools were absent. The Magento authorization service also denied the corresponding resources.
- A real Magento worker loaded and rendered orders, invoices, shipments and credit memos. Account confirmation, reset, newsletter and contact services used their synchronous paths. Injected 451, 550 and final-reply loss produced a pending retry, terminal failure and uncertain state respectively. The retry succeeded after recovery. A second worker run left the uncertain event alone. Direct invocation of the cron entry points processed one pending order exactly once and removed an expired test entry. Repeated Magento notification calls for owned sales documents caused no second SMTP submission.
- Four competing workers processed 10,000 synthetic events against MySQL. The synthetic receiver recorded 9,768 acceptances. The remaining events were 127 dead, 104 uncertain and one expired. No duplicate acceptance, automatic replay of uncertain work or store and recipient mismatch was observed. The stress harness tests state transitions and contention, separate from the TLS wire suite.
- Provider fixtures covered tenant and nonce binding, PKCE, state reuse, encrypted credentials, key rotation, one refresh shared by two workers, revocation and recovery. With Email Studio 2.2.0 installed, a local submission retained the provider header and matched one delivery row. A simulated delivery and two identical bounces produced two distinct receipt observations on the original submission.
- Magento schema upgrade, DI compilation, XML schema checks, en_US Admin static deployment and the operational drain and rollback procedure were exercised on a disposable application. Verify both default and store-specific overrides when returning to a managed route.

## Before production

Use real authorized Google Workspace and Microsoft 365 tenants, including disabled SMTP policy and recovery, and verify each advertised provider's sender restrictions, received message and event authentication. Validate lifecycle operations against a supported complete platform stack and secure reverse proxy. Run an independent security assessment, a timed human support and setup trial, and a full storefront, REST, Admin and scheduled cron acceptance. Direct service tests cover application behavior without asserting every HTTP entry point. Adobe Commerce, Cloud, older mail libraries and other transport replacements need their own tests. Admin history is deliberately unavailable with Magento_AdminGws enabled. This build carries no public stable or inbox-placement claim.
