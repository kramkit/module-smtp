<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Oauth;

class Microsoft extends Provider
{
    protected function endpoint(Account $account, string $operation): string
    {
        return 'https://login.microsoftonline.com/' . $account->tenant . '/oauth2/v2.0/' . $operation;
    }

    protected function mailScope(): string
    {
        return 'https://outlook.office.com/SMTP.Send';
    }

    protected function scopes(): array
    {
        return ['openid', 'profile', 'offline_access', $this->mailScope()];
    }

    protected function issueParameters(): array
    {
        return ['response_mode' => 'query', 'prompt' => 'select_account'];
    }

    protected function tokenParameters(bool $refresh): array
    {
        return ['scope' => $refresh ? $this->mailScope() : implode(' ', $this->scopes())];
    }

    protected function validIdentity(Account $account, #[\SensitiveParameter] array $claims): bool
    {
        return ($claims['iss'] ?? null) === 'https://login.microsoftonline.com/' . $account->tenant . '/v2.0'
            && ($claims['tid'] ?? null) === $account->tenant
            && is_string($claims['preferred_username'] ?? null)
            && strcasecmp($claims['preferred_username'], $account->username) === 0;
    }
}
