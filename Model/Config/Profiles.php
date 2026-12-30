<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Config;

use InvalidArgumentException;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Data\OptionSourceInterface;

class Profiles implements OptionSourceInterface
{
    private const ROOT = 'kramkit_smtp/profiles';

    public function __construct(
        private readonly DeploymentConfig $deployment,
        private readonly ManagedProfiles $managed,
        private readonly \KramKit\Smtp\Model\Oauth\Configuration $oauth
    ) {
    }

    public function toOptionArray(): array
    {
        $options = [['value' => '', 'label' => __('None')]];
        foreach (array_keys((array) $this->deployment->get(self::ROOT, []) + $this->managed->summaries()) as $key) {
            if (is_string($key) && $this->validKey($key)) {
                $options[] = ['value' => $key, 'label' => $key];
            }
        }
        return $options;
    }

    public function get(string $key, string $storeCode, string $role = 'primary'): Profile
    {
        if (!$this->validKey($key)) {
            throw new RouteError($role, 'missing_profile');
        }
        $path = self::ROOT . '/' . $key . '/';
        if (str_starts_with($key, 'admin_') && $this->deployment->get(self::ROOT . '/' . $key) === null) {
            return $this->managed->resolve($key, $storeCode, $role);
        }
        $stores = $this->deployment->get($path . 'stores');
        if (!is_array($stores) || !in_array($storeCode, $stores, true)) {
            throw new RouteError($role, 'store_denied');
        }

        // Read individual values so Magento resolves deployment environment references.
        $username = $this->deployment->get($path . 'username');
        $password = $this->deployment->get($path . 'password');
        $auth = $this->deployment->get($path . 'auth');
        $oauthKey = null;
        if (in_array($auth, ['google', 'microsoft'], true)) {
            if ($password !== null && $password !== '') {
                throw new RouteError($role, 'mixed_credentials');
            }
            try {
                $this->oauth->get($key);
            } catch (\Throwable) {
                throw new RouteError($role, 'oauth_configuration');
            }
            $password = '';
            $oauthKey = $key;
        } elseif ($this->deployment->get($path . 'client_secret') !== null
            || $this->deployment->get($path . 'client_id') !== null
        ) {
            throw new RouteError($role, 'mixed_credentials');
        }
        if (!is_string($username) || trim($username) === '' || !is_string($password) || ($password === '' && $oauthKey === null)) {
            throw new RouteError($role, 'missing_secret');
        }
        try {
            return new Profile(
                $this->deployment->get($path . 'host'),
                $this->number($this->deployment->get($path . 'port')),
                $this->deployment->get($path . 'security'),
                $auth,
                $username,
                $password,
                $this->number($this->deployment->get($path . 'timeout', 10)),
                $oauthKey
            );
        } catch (InvalidArgumentException | \TypeError) {
            throw new RouteError($role, 'invalid_settings');
        }
    }

    private function validKey(string $key): bool
    {
        return preg_match('/^[a-z][a-z0-9_-]{0,47}$/D', $key) === 1;
    }

    private function number(mixed $value): int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]{0,4}$/D', (string) $value)) {
            throw new InvalidArgumentException('Invalid port or timeout.');
        }
        return (int) $value;
    }
}
