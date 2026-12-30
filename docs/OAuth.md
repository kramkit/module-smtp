# Google Workspace and Microsoft 365 SMTP OAuth

Use one dedicated, licensed mailbox and a confidential web application registration for each deployment. The Admin manages consent. The deployment controls the mailbox, tenant, application credentials, permitted store views and transport policy.

## Configure a deployment profile

Merge profiles into the existing `kramkit_smtp` section of `app/etc/env.php`. The values below are examples. Inject the real application secrets through the deployment secret manager or protected environment configuration. Limit access to `env.php` and keep it out of version control.

```php
'kramkit_smtp' => [
    'profiles' => [
        'workspace' => [
            'auth' => 'google',
            'host' => 'smtp.gmail.com', 'port' => 587, 'security' => 'starttls',
            'username' => 'smtp@example.com',
            'client_id' => 'example.apps.googleusercontent.com',
            'client_secret' => '#env(KRAMKIT_SMTP_GOOGLE_SECRET)',
            'stores' => ['en_us'],
        ],
        'exchange' => [
            'auth' => 'microsoft',
            'host' => 'smtp.office365.com', 'port' => 587, 'security' => 'starttls',
            'username' => 'smtp@example.com',
            'tenant' => '12345678-1234-1234-1234-123456789abc',
            'client_id' => '23456789-2345-2345-2345-23456789abcd',
            'client_secret' => '#env(KRAMKIT_SMTP_MICROSOFT_SECRET)',
            'stores' => ['en_us'],
        ],
    ],
],
```

| Provider | Submission endpoint | Delegated scopes |
| --- | --- | --- |
| Google Workspace | `smtp.gmail.com:587`, STARTTLS | `https://mail.google.com/`, `openid`, `email` |
| Microsoft 365 Exchange Online | `smtp.office365.com:587`, STARTTLS | `https://outlook.office.com/SMTP.Send`, `openid`, `profile`, `offline_access` |

Both transports require XOAUTH2 over verified TLS. Google requires the full Gmail scope for SMTP. The application uses that grant for SMTP submission. Exchange Online uses delegated SMTP.Send. Personal Microsoft accounts, shared mailbox delegation and Microsoft sovereign clouds are outside this configuration. Installations with multiple Magento nodes must share the grant database, encryption keys, Admin session storage and a cluster-wide Magento lock provider such as the database lock provider.

## Register and connect

1. Assign **Manage SMTP OAuth Connections** to the Admin role responsible for connecting or revoking mailboxes. In **Stores → Settings → SMTP OAuth Connections**, copy the displayed HTTPS redirect URI exactly. Register the full URI with its trailing slash. The Admin session must allow a top-level cross-site GET return using its session cookie. Open the correct canonical HTTPS Admin URL and complete the flow in the same browser session within ten minutes.
2. For Google, create a **Web application** OAuth client in Google Cloud, add the redirect URI, and configure consent for the dedicated mailbox. Set `username` to the primary Workspace sign-in email. Use `hosted_domain` only if the Workspace hosted domain reported by Google differs from the email domain. The module checks both the verified email and the hosted domain. See [Google’s web server flow](https://developers.google.com/identity/protocols/oauth2/web-server) and [Gmail’s SMTP scope](https://developers.google.com/workspace/gmail/imap/xoauth2-protocol).
3. For Microsoft, register a single-tenant **Web** app in Microsoft Entra ID, add the redirect URI and the Exchange Online delegated **SMTP.Send** permission, and grant consent under your organization’s policy. Use the directory tenant GUID, application client ID and **secret value**. Set `username` to the sign-in UPN of the Exchange Online mailbox. This configuration expects the same value to work as the SMTP authentication username. See [Exchange Online OAuth](https://learn.microsoft.com/en-us/exchange/client-developer/legacy-protocols/how-to-authenticate-an-imap-pop-smtp-application-by-using-oauth).
4. Click **Connect** for the profile and authorize the configured account. Assign the saved profile to the permitted store views and run the saved connection check. The connection check verifies TLS and SMTP authentication without sending an envelope. Verify permitted sender addresses separately.

Restrict callback query recording at the reverse proxy, web access log and application tracing layers. The providers put a short-lived authorization code in the browser’s callback query. Magento redeems it over TLS and immediately redirects to the Admin status page with cache and referrer suppression. The grant, application secret, signing credentials and provider response body are excluded from the module’s URLs, UI and diagnostics.

The callback accepts a code bound to the authenticated Admin session. Identity claims come directly from the fixed provider token endpoint over certificate-verified HTTPS. The implementation relies on that connection for issuer authentication under [OpenID Connect Core, section 3.1.3.7](https://openid.net/specs/openid-connect-core-1_0.html#IDTokenValidation). It checks issuer, audience, time window, nonce, account and tenant. It performs no independent signature verification and accepts no ID token from a browser. Include this trust boundary in the independent review before production use.

## Expiry and recovery

- **Connected** means Magento has a stored grant. The UTC expiry is for the current access token. List inspection reads metadata only. The first real connection when expiry is near refreshes under the profile lock. A temporary outage delays refresh retries for 30 seconds and permits using the current token while it has enough time remaining.
- **Reconnect required** means the saved grant has changed, expired at the provider or lost consent. Review the application permissions and reconnect using the same mailbox. A failed reauthorization leaves a previously working grant in place.
- **Review provider application credentials and permissions** means the provider rejected the application settings. Replace the deployment client secret when rotating it for the same application, then recheck after the refresh cooldown. Set a new client ID or tenant only when you are ready to reconnect.
- **Authentication fails with a connected grant** can indicate disabled SMTP AUTH, mailbox licensing, or a provider access policy. Review the Google Workspace app policy or the Exchange Online organization and mailbox settings alongside consent. Ask the tenant administrator to retain their required account security posture and use an approved submission route where SMTP AUTH is unavailable. [Exchange Online SMTP AUTH settings](https://learn.microsoft.com/en-us/exchange/clients-and-mobile-in-exchange-online/authenticated-client-smtp-submission)
- A grant that cannot be decrypted requires the matching Magento encryption keys or new consent. When rotating the Magento key, keep the old keys available until grants have refreshed and been encrypted with the current key. Recover affected grants by reconnecting if the old keys are unavailable. Clones should use a blocked or sink deployment policy and separate OAuth applications.
- **Disconnect** deletes the active local credentials. For Google, Magento also requests revocation of the stored refresh token. Verify the grant in the Google account’s third-party connections if remote revocation cannot be confirmed. Google can revoke grants for other profiles that reuse the same OAuth app and account. For Microsoft, revoke the app’s delegated consent through Microsoft Entra or My Apps. Exchange Online can continue to honor already-issued access tokens until expiration or a provider policy takes effect. [Google revocation](https://developers.google.com/identity/protocols/oauth2/web-server#tokenrevoke) · [Microsoft Entra consent removal](https://learn.microsoft.com/en-us/entra/identity/enterprise-apps/manage-application-permissions)
- Disconnect a profile and revoke the provider consent before removing its deployment entry. Protect database backups containing encrypted grants and recover production credentials only on the intended deployment.

## Sandbox acceptance

Verify both providers with authorized sandbox applications and dedicated mailboxes before production use. Record initial connection, authentication-only SMTP probe, concurrent access-token refresh, grant revocation, provider SMTP AUTH policy, client secret rotation, Magento key rotation and a successful recovery. Repeat with the OAuth Admin permission removed and with an expired, replayed or mismatched callback. Confirm that the merchant’s access log and diagnostic configuration omit authorization callback queries and that the module emits no token or client secret in output.
