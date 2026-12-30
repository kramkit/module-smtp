<?php
declare(strict_types=1);

namespace KramKit\Smtp\Block\Adminhtml;

use KramKit\Smtp\Model\Config\ManagedProfiles;
use KramKit\Smtp\Model\Onboarding\Overview;
use KramKit\Smtp\Model\Onboarding\Recipes;
use KramKit\Smtp\Model\Onboarding\TestDelivery;
use Magento\Backend\Block\Template;
use Magento\Backend\Model\Auth\Session;

class Onboarding extends Template
{
    public function __construct(
        Template\Context $context,
        public readonly ManagedProfiles $profiles,
        public readonly Recipes $recipes,
        public readonly Overview $overview,
        public readonly TestDelivery $tests,
        private readonly Session $auth,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function stores(): array
    {
        return $this->_storeManager->getStores(true);
    }

    public function can(string $permission): bool
    {
        return $this->_authorization->isAllowed('KramKit_Smtp::' . $permission);
    }

    public function actor(): int
    {
        return (int) $this->auth->getUser()->getId();
    }

    public function preview(): ?array
    {
        $pending = $this->auth->getData('smtp_test_preview');
        return $pending && $pending['actor'] === $this->actor() && $pending['until'] > time() ? $pending : null;
    }
}
