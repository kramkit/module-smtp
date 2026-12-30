<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Config;

use InvalidArgumentException;

final readonly class Profile
{
    public function __construct(
        public string $host,
        public int $port,
        public string $security,
        public string $auth,
        #[\SensitiveParameter] private string $username,
        #[\SensitiveParameter] private string $password,
        public int $timeout,
        public ?string $oauthKey = null
    ) {
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || $port < 1 || $port > 65535
            || !in_array($security, ['starttls', 'implicit'], true)
            || !in_array($auth, ['plain', 'login', 'google', 'microsoft'], true)
            || (in_array($auth, ['google', 'microsoft'], true) !== ($oauthKey !== null))
            || ($oauthKey !== null && ($security !== 'starttls' || $port !== 587
                || $host !== ($auth === 'google' ? 'smtp.gmail.com' : 'smtp.office365.com')))
            || $timeout < 1 || $timeout > 60
            || trim($username) === '' || $username === '0' || ($password === '' && $oauthKey === null)
            || preg_match('/[\x00-\x1f\x7f]/', $username . $password)
            || str_starts_with($username, '#env(') || str_starts_with($password, '#env(')
        ) {
            throw new InvalidArgumentException('Invalid SMTP connection settings.');
        }
    }

    public function username(): string
    {
        return $this->username;
    }

    public function password(): string
    {
        return $this->password;
    }

    public function __debugInfo(): array
    {
        return ['security' => $this->security, 'auth' => $this->auth, 'port' => $this->port];
    }
}
