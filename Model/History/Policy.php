<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\History;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Policy
{
    private const PREFIX = 'kramkit_smtp/history/';

    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    public function enabled(int $storeId): bool
    {
        return $this->flag('enabled', $storeId);
    }

    public function linksSales(int $storeId): bool
    {
        return $this->flag('link_sales', $storeId);
    }

    public function indexesRecipients(int $storeId): bool
    {
        return $this->flag('recipient_lookup', $storeId);
    }

    public function retention(): int
    {
        $days = filter_var($this->config->getValue(self::PREFIX . 'retention_days'), FILTER_VALIDATE_INT);
        return ($days === false ? 30 : max(1, min(90, $days))) * 86400;
    }

    private function flag(string $field, int $storeId): bool
    {
        return $this->config->isSetFlag(self::PREFIX . $field, ScopeInterface::SCOPE_STORE, $storeId);
    }
}
