<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\History;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Module\Manager;
use Magento\Store\Model\StoreManagerInterface;

class AdminAccess
{
    public function __construct(
        private readonly Session $auth,
        private readonly DeploymentConfig $deployment,
        private readonly AuthorizationInterface $authorization,
        private readonly StoreManagerInterface $stores,
        private readonly Manager $modules
    ) {
    }

    public function userId(): int
    {
        return (int) $this->auth->getUser()?->getId();
    }

    public function stores(): array
    {
        $user = $this->auth->getUser();
        if (!$user || !$this->may('history') || $this->modules->isEnabled('Magento_AdminGws')) {
            return [];
        }

        $settings = $this->deployment->getConfigData('kramkit_smtp');
        $restricted = is_array($settings) && array_key_exists('history_admin_stores', $settings);
        $scope = $settings['history_admin_stores'] ?? null;
        $role = (int) $user->getRole()->getId();
        $codes = is_array($scope) ? ($scope[$role] ?? []) : [];
        $allowed = [];
        foreach ($this->stores->getStores(true) as $store) {
            if (!$restricted || (is_array($codes) && in_array($store->getCode(), $codes, true))) {
                $allowed[(int) $store->getId()] = (string) $store->getName();
            }
        }
        return $allowed;
    }

    public function may(string $permission): bool
    {
        return $this->authorization->isAllowed('KramKit_Smtp::' . $permission);
    }

    public function seesOrders(): bool
    {
        return $this->authorization->isAllowed('Magento_Sales::sales_order')
            && $this->authorization->isAllowed('Magento_Sales::actions_view');
    }
}
