<?php
declare(strict_types=1);

namespace KramKit\Smtp\Block\Adminhtml;

use KramKit\Smtp\Model\Diagnostics;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

class Check extends Field
{
    public function __construct(
        Context $context,
        private readonly Diagnostics $diagnostics,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function render(AbstractElement $element)
    {
        $element->unsScope()->unsCanUseWebsiteValue()->unsCanUseDefaultValue();
        return parent::render($element);
    }

    protected function _getElementHtml(AbstractElement $element): string
    {
        $scope = $this->getRequest()->getParam('store');
        if (!$scope) {
            return $this->escapeHtml(__('Select a store view to inspect its saved route and check connections.'));
        }
        try {
            $store = $this->_storeManager->getStore($scope);
            $route = $this->diagnostics->inspect($store, false);
        } catch (\Throwable) {
            return $this->escapeHtml(__('Unable to read this store’s saved route.'));
        }
        $this->setData('route', $route);
        $this->setData('can_probe', $this->_authorization->isAllowed('KramKit_Smtp::probe'));
        return $this->setTemplate('KramKit_Smtp::check.phtml')->toHtml();
    }
}
