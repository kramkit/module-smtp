<?php
declare(strict_types=1);

namespace KramKit\Smtp\Plugin;

use KramKit\Smtp\Model\Config\Routing;
use KramKit\Smtp\Model\Delivery;
use Magento\Email\Model\Transport;
use Magento\Framework\Exception\MailException;

class RouteMessage
{
    public function __construct(
        private readonly TemplateScope $scope,
        private readonly Routing $routing,
        private readonly Delivery $delivery
    ) {
    }

    public function aroundSendMessage(Transport $subject, callable $proceed): void
    {
        try {
            $store = $this->scope->store($subject);
            $id = (int) $store->getId();
            $enabled = $this->routing->enabled($id);
        } catch (\Throwable) {
            throw new MailException(__('The email store could not be resolved.'));
        }
        if (!$enabled) {
            $proceed();
            return;
        }
        if (!$this->routing->disabled($id)) {
            $this->delivery->submit($subject, $store);
        }
    }
}
