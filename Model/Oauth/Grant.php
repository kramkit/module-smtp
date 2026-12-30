<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Oauth;

final readonly class Grant implements \JsonSerializable
{
    public function __construct(
        #[\SensitiveParameter] public string $access,
        #[\SensitiveParameter] public string $refresh,
        public int $expiresAt
    ) {
    }

    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    public function __debugInfo(): array
    {
        return ['expires_at' => $this->expiresAt];
    }
}
