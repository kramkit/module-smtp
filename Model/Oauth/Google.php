<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Oauth;

class Google extends Provider
{
    protected function endpoint(Account $account, string $operation): string
    {
        return $operation === 'authorize'
            ? 'https://accounts.google.com/o/oauth2/v2/auth'
            : 'https://oauth2.googleapis.com/token';
    }

    protected function mailScope(): string
    {
        return 'https://mail.google.com/';
    }

    protected function scopes(): array
    {
        return ['openid', 'email', $this->mailScope()];
    }

    protected function issueParameters(): array
    {
        return ['access_type' => 'offline', 'prompt' => 'consent'];
    }

    protected function validIdentity(Account $account, #[\SensitiveParameter] array $claims): bool
    {
        return in_array($claims['iss'] ?? null, ['https://accounts.google.com', 'accounts.google.com'], true)
            && is_string($claims['hd'] ?? null) && strtolower($claims['hd']) === $account->tenant
            && ($claims['email_verified'] ?? null) === true
            && is_string($claims['email'] ?? null) && strcasecmp($claims['email'], $account->username) === 0;
    }

    public function revoke(#[\SensitiveParameter] string $refresh): bool
    {
        [$status] = $this->http->post('https://oauth2.googleapis.com/revoke', ['token' => $refresh]);
        return $status === 200;
    }
}
