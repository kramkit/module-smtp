<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Oauth;

final readonly class Account implements \JsonSerializable
{
    public function __construct(
        public string $key,
        public string $provider,
        #[\SensitiveParameter] public string $username,
        public string $clientId,
        #[\SensitiveParameter] public string $clientSecret,
        public string $tenant
    ) {
    }

    public function binding(): string
    {
        return hash('sha256', implode("\0", [$this->key, $this->provider, strtolower($this->username), $this->clientId, $this->tenant]));
    }

    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    public function __debugInfo(): array
    {
        return ['provider' => $this->provider];
    }
}
