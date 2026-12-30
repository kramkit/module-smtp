# Changelog

## 1.0.0-rc.2 · 2026-12-30

Compatibility candidate for Magento Open Source 2.4.8-p5.

- Admit Magento 2.4.8 mail components and patched Symfony Mailer and Mime 6.4 alongside the 7.4 line.
- Require verified TLS before sending authentication commands or a message on both Symfony lines. Preserve TLS certificate checks and temporary SMTP failure handling.
- Keep the production acceptance checks for live providers and merchant workflows open.

## 1.0.0-rc.1 · 2026-12-28

Local release candidate. Public release and live provider acceptance remain pending.

- Inspect inherited routes, validate affected store views and manage encrypted credential revisions with separate Admin permissions.
- Protect clones with deployment-controlled blocking and a content-free sink. Preview, rate-limit and audit authorized test messages.
- Add SMTP provider presets, explicit DNS observations, Google Workspace and Microsoft 365 OAuth flows with serialized refresh.
- Add scoped delivery history, order and recipient lookup, saved views, restricted CSV export, expiry and optional Email Studio receipt correlation.
- Add a reference-only outbox for four eligible sales events. Preserve native queue ownership, reconcile uncertain handoffs and apply quotas, backoff, circuit breaking and independent application alerts.
- Reserve X-KramKit-Submission-Id for the current attempt. Add twelve declarative tables and three cron jobs. Read the upgrade and rollback steps before changing environments.

## 0.1.0-alpha.1 · 2026-12-28

First local evaluation build for Magento Open Source 2.4.9.

- Route template email by the originating store, with deployment-controlled credentials and an optional standby.
- Require verified TLS and SMTP authentication. Preserve the message, provider headers and scoped return path.
- Inspect routes offline and test saved connections through Admin or CLI without submitting mail.
- Report redacted diagnostic stages and distinguish missing acceptance from explicit rejection.
- Add PHPUnit policy tests and a loopback SMTP integration suite.

Public release, live provider acceptance and the wider compatibility matrix remain open.
