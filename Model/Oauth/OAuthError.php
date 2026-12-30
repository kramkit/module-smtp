<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Oauth;

use RuntimeException;

final class OAuthError extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('SMTP OAuth operation could not be completed.');
    }
}
