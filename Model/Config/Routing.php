<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Config;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;

class Routing
{
    private const PREFIX = 'kramkit_smtp/routing/';

    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly Profiles $profiles
    ) {
    }

    public function enabled(int $store): bool
    {
        return $this->config->isSetFlag(self::PREFIX . 'enabled', ScopeInterface::SCOPE_STORE, $store);
    }

    public function disabled(int $store): bool
    {
        return $this->config->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE, $store);
    }

    public function logSuccess(int $store): bool
    {
        return $this->config->isSetFlag(self::PREFIX . 'log_success', ScopeInterface::SCOPE_STORE, $store);
    }

    public function selection(int $store): array
    {
        $primary = $this->value(self::PREFIX . 'primary', $store);
        $standby = $this->value(self::PREFIX . 'standby', $store);
        $selection = ['primary' => $primary];
        if ($standby !== '') {
            $selection['standby'] = $standby;
        }
        return $selection;
    }

    /** @return array{primary: Profile, standby?: Profile} */
    public function route(StoreInterface $store): array
    {
        return $this->resolve($store, $this->selection((int) $store->getId()));
    }

    public function resolve(StoreInterface $store, array $selection): array
    {
        $route = [];
        foreach ($selection as $role => $name) {
            $route[$role] = $this->profiles->get($name, (string) $store->getCode(), $role);
        }
        if (isset($route['standby'])
            && strcasecmp($route['primary']->host, $route['standby']->host) === 0
            && $route['primary']->port === $route['standby']->port
        ) {
            throw new RouteError('standby', 'duplicate_endpoint');
        }
        return $route;
    }

    public function value(string $path, int $store): string
    {
        return (string) $this->config->getValue($path, ScopeInterface::SCOPE_STORE, $store);
    }
}
