<?php
declare(strict_types=1);

namespace KramKit\Smtp\Plugin;

use KramKit\Smtp\Model\Outbox\EventKind;
use KramKit\Smtp\Model\Outbox\Queue;
use KramKit\Smtp\Model\Outbox\Settings;
use KramKit\Smtp\Model\Outbox\Submission;
use Magento\Sales\Api\Data\CreditmemoInterface;
use Magento\Sales\Api\Data\InvoiceInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\ShipmentInterface;
use Magento\Sales\Model\Order\Email\Sender;

class OutboxSalesApi
{
    public function __construct(
        private readonly Queue $queue,
        private readonly Settings $settings,
        private readonly Submission $submission
    ) {
    }

    public function aroundSend(
        Sender $subject,
        callable $proceed,
        OrderInterface $order,
        InvoiceInterface|ShipmentInterface|CreditmemoInterface $entity,
        ...$options
    ): bool {
        if ($this->submission->active()) {
            return false;
        }
        $kind = match (true) {
            $entity instanceof InvoiceInterface => EventKind::Invoice,
            $entity instanceof ShipmentInterface => EventKind::Shipment,
            $entity instanceof CreditmemoInterface => EventKind::Creditmemo,
        };
        $id = (int) $entity->getEntityId();
        if ($id > 0 && $this->queue->sharesSalesConnection()
            && ($this->queue->owned($kind, $id)
                || ($this->settings->enabled((int) $order->getStoreId()) && !$this->queue->nativeAllowed($kind, $id)))
        ) {
            return false;
        }
        return (bool) $proceed($order, $entity, ...$options);
    }
}
