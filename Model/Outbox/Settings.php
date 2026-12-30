<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Outbox;

use KramKit\Smtp\Model\Config\Routing;
use KramKit\Smtp\Model\Guard\Environment;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Settings
{
    private const PREFIX = 'kramkit_smtp/outbox/';

    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly Routing $routing,
        private readonly Environment $environment
    ) {
    }

    public function live(): bool
    {
        return $this->environment->mode() === 'live';
    }

    public function enabled(int $store): bool
    {
        return $this->live()
            && $this->config->isSetFlag(self::PREFIX . 'enabled', ScopeInterface::SCOPE_STORE, $store);
    }

    public function eligible(int $store, EventKind $kind, bool $guest): bool
    {
        if ($store < 1 || !$this->live() || !$this->routing->enabled($store) || $this->routing->disabled($store)) {
            return false;
        }

        $prefix = 'sales_email/' . $kind->value . '/';
        return $this->config->isSetFlag($prefix . 'enabled', ScopeInterface::SCOPE_STORE, $store)
            && trim((string) $this->config->getValue($prefix . 'copy_to', ScopeInterface::SCOPE_STORE, $store)) === ''
            && $this->config->getValue(
                $prefix . ($guest ? 'guest_template' : 'template'),
                ScopeInterface::SCOPE_STORE,
                $store
            ) === $kind->template($guest);
    }

    public function providerLimit(): int
    {
        return max(1, min(10000, (int) ($this->config->getValue(self::PREFIX . 'provider_limit') ?: 60)));
    }
}
