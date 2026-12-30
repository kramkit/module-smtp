<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Oauth;

use Magento\Framework\App\DeploymentConfig;

class Configuration
{
    private const ROOT = 'kramkit_smtp/profiles';

    public function __construct(private readonly DeploymentConfig $deployment)
    {
    }

    /** @return array<string, string> Deployment profile names mapped to provider names. */
    public function profiles(): array
    {
        $profiles = [];
        foreach (array_keys((array) $this->deployment->get(self::ROOT, [])) as $key) {
            if (is_string($key) && ($provider = $this->provider($key)) !== null) {
                $profiles[$key] = $provider;
            }
        }
        return $profiles;
    }

    public function get(string $key): Account
    {
        $provider = $this->provider($key);
        if ($provider === null) {
            throw new OAuthError('configuration');
        }
        $path = self::ROOT . '/' . $key . '/';
        $username = $this->setting($path . 'username');
        $clientId = $this->setting($path . 'client_id');
        $clientSecret = $this->setting($path . 'client_secret');
        if (!filter_var($username, FILTER_VALIDATE_EMAIL)) {
            throw new OAuthError('configuration');
        }

        if ($provider === 'google') {
            $domain = substr($username, strrpos($username, '@') + 1);
            $tenant = strtolower($this->setting($path . 'hosted_domain', $domain));
            if (!filter_var($tenant, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                || !str_contains($tenant, '.')
                || !preg_match('/^[A-Za-z0-9_-]+\.apps\.googleusercontent\.com$/D', $clientId)
            ) {
                throw new OAuthError('configuration');
            }
        } else {
            $tenant = strtolower($this->setting($path . 'tenant'));
            $guid = '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/Di';
            if (!preg_match($guid, $tenant) || !preg_match($guid, $clientId)
                || $tenant === '9188040d-6c67-4c5b-b112-36a304b66dad'
            ) {
                throw new OAuthError('configuration');
            }
            $clientId = strtolower($clientId);
        }

        return new Account($key, $provider, $username, $clientId, $clientSecret, $tenant);
    }

    public function provider(string $key): ?string
    {
        if (!preg_match('/^[a-z][a-z0-9_-]{0,47}$/D', $key)) {
            return null;
        }
        $provider = $this->deployment->get(self::ROOT . '/' . $key . '/auth');
        return in_array($provider, ['google', 'microsoft'], true) ? $provider : null;
    }

    private function setting(string $path, ?string $default = null): string
    {
        // Read each setting separately so Magento resolves deployment environment references.
        $value = $this->deployment->get($path, $default);
        if (!is_string($value) || strlen($value) > 2048 || !preg_match('/^[!-~]+$/D', $value)
            || str_starts_with($value, '#env(')
        ) {
            throw new OAuthError('configuration');
        }
        return $value;
    }
}
