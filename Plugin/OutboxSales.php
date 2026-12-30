<?php
declare(strict_types=1);

namespace KramKit\Smtp\Plugin;

use KramKit\Smtp\Model\Outbox\EventKind;
use KramKit\Smtp\Model\Outbox\Queue;
use KramKit\Smtp\Model\Outbox\RecipientProof;
use KramKit\Smtp\Model\Outbox\Settings;
use KramKit\Smtp\Model\Outbox\Submission;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Email\Sender;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Shipment;

class OutboxSales
{
    public function __construct(
        private readonly Queue $queue,
        private readonly Settings $settings,
        private readonly RecipientProof $recipient,
        private readonly Submission $submission
    ) {
    }

    public function aroundSend(
        Sender $subject,
        callable $proceed,
        Order|Invoice|Shipment|Creditmemo $entity,
        $forceSyncMode = false
    ): bool {
        if ($this->submission->active()) {
            // The worker uses the same Magento senders with its own freshly loaded entity.
            return $forceSyncMode && $this->submission->ownEntity($entity) ? (bool) $proceed($entity, true) : false;
        }

        $kind = EventKind::fromEntity($entity);
        $id = (int) $entity->getId();
        if ($id < 1 || !$this->queue->sharesSalesConnection()) {
            return (bool) $proceed($entity, $forceSyncMode);
        }
        if ($this->queue->owned($kind, $id)) {
            return false;
        }

        $store = (int) $entity->getStoreId();
        if (!$this->settings->enabled($store)) {
            return (bool) $proceed($entity, $forceSyncMode);
        }
        if ($forceSyncMode || $entity->getEmailSent() !== null || $entity->getSendEmail() === false
            || (int) $entity->getSendEmail() === 1 || !in_array($this->queue->mode(), ['running', 'paused'], true)
        ) {
            return $this->sendNative($kind, $id, $proceed, $entity, $forceSyncMode);
        }

        $order = $kind === EventKind::Order ? $entity : $entity->getOrder();
        if (!$order instanceof Order || (int) $order->getId() < 1 || (int) $order->getStoreId() !== $store
            || !$this->settings->eligible($store, $kind, (bool) $order->getCustomerIsGuest())
        ) {
            return $this->sendNative($kind, $id, $proceed, $entity, $forceSyncMode);
        }

        $orderId = (int) $order->getId();
        try {
            $proof = $this->recipient->sign($kind, $id, $orderId, $store, (string) $order->getCustomerEmail());
        } catch (\Throwable) {
            return $this->sendNative($kind, $id, $proceed, $entity, $forceSyncMode);
        }
        if ($this->queue->capture($kind, $id, $orderId, $store, $proof)) {
            $entity->setSendEmail(false);
            return false;
        }
        return $this->sendNative($kind, $id, $proceed, $entity, $forceSyncMode);
    }

    private function sendNative(
        EventKind $kind,
        int $id,
        callable $proceed,
        Order|Invoice|Shipment|Creditmemo $entity,
        $forceSyncMode
    ): bool {
        return $this->queue->nativeAllowed($kind, $id) && (bool) $proceed($entity, $forceSyncMode);
    }
}
