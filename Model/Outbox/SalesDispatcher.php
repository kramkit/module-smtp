<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Outbox;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\CreditmemoInterfaceFactory;
use Magento\Sales\Api\Data\InvoiceInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentInterfaceFactory;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\Order\Email\Sender\CreditmemoSender;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Email\Sender\ShipmentSender;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\ResourceModel\Order\Creditmemo as CreditmemoResource;
use Magento\Sales\Model\ResourceModel\Order\Invoice as InvoiceResource;
use Magento\Sales\Model\ResourceModel\Order\Shipment as ShipmentResource;
use Magento\Store\Model\StoreManagerInterface;

class SalesDispatcher implements DispatcherInterface
{
    public function __construct(
        private readonly Queue $queue,
        private readonly Settings $settings,
        private readonly RecipientProof $recipient,
        private readonly Submission $submission,
        private readonly State $state,
        private readonly StoreManagerInterface $stores,
        private readonly OrderFactory $orders,
        private readonly OrderResource $orderResource,
        private readonly InvoiceInterfaceFactory $invoices,
        private readonly InvoiceResource $invoiceResource,
        private readonly ShipmentInterfaceFactory $shipments,
        private readonly ShipmentResource $shipmentResource,
        private readonly CreditmemoInterfaceFactory $creditmemos,
        private readonly CreditmemoResource $creditmemoResource,
        private readonly OrderSender $orderSender,
        private readonly InvoiceSender $invoiceSender,
        private readonly ShipmentSender $shipmentSender,
        private readonly CreditmemoSender $creditmemoSender
    ) {
    }

    public function dispatch(array $event): ?string
    {
        if (!$this->queue->sharesSalesConnection()) {
            return 'sales_connection_changed';
        }

        $kind = EventKind::from($event['kind']);
        $store = (int) $event['store_id'];
        $orderId = (int) $event['order_id'];
        $entityId = (int) $event['sales_id'];
        try {
            $origin = $this->stores->getStore($store);
        } catch (NoSuchEntityException) {
            return 'store_unavailable';
        }
        if ($store < 1 || (int) $origin->getId() !== $store || !$origin->isActive()) {
            return 'store_unavailable';
        }

        $order = $this->orders->create();
        $this->orderResource->load($order, $orderId);
        if ((int) $order->getId() !== $orderId || (int) $order->getStoreId() !== $store) {
            return 'sales_scope_changed';
        }

        $guest = (bool) $order->getCustomerIsGuest();
        if (!$this->settings->eligible($store, $kind, $guest)) {
            return 'configuration_changed';
        }
        try {
            $proof = $this->recipient->sign($kind, $entityId, $orderId, $store, (string) $order->getCustomerEmail());
        } catch (\Throwable) {
            return 'recipient_changed';
        }
        if (!hash_equals((string) $event['recipient_proof'], $proof)) {
            return 'recipient_changed';
        }

        [$entity, $sender] = match ($kind) {
            EventKind::Order => [$order, $this->orderSender],
            EventKind::Invoice => [$this->invoices->create(), $this->invoiceSender],
            EventKind::Shipment => [$this->shipments->create(), $this->shipmentSender],
            EventKind::Creditmemo => [$this->creditmemos->create(), $this->creditmemoSender],
        };
        if ($kind !== EventKind::Order) {
            $resource = match ($kind) {
                EventKind::Invoice => $this->invoiceResource,
                EventKind::Shipment => $this->shipmentResource,
                EventKind::Creditmemo => $this->creditmemoResource,
            };
            $resource->load($entity, $entityId);
            if ((int) $entity->getOrderId() !== $orderId) {
                return 'sales_scope_changed';
            }
            $entity->setOrder($order);
        }
        if ((int) $entity->getId() !== $entityId || (int) $entity->getStoreId() !== $store) {
            return 'sales_scope_changed';
        }
        if ($entity->getEmailSent() !== null || $entity->getSendEmail() === null || (bool) $entity->getSendEmail()) {
            return 'sales_flag_changed';
        }

        $previous = $this->stores->getStore()->getId();
        $this->stores->setCurrentStore($store);
        try {
            return $this->submission->run($event, $entity, $kind->template($guest), function () use ($sender, $entity): void {
                $this->state->emulateAreaCode(Area::AREA_FRONTEND, fn () => $sender->send($entity, true));
            });
        } finally {
            $this->stores->setCurrentStore($previous);
        }
    }
}
