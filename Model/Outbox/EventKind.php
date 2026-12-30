<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Outbox;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Shipment;

enum EventKind: string
{
    case Order = 'order';
    case Invoice = 'invoice';
    case Shipment = 'shipment';
    case Creditmemo = 'creditmemo';

    public static function fromEntity(Order|Invoice|Shipment|Creditmemo $entity): self
    {
        return match (true) {
            $entity instanceof Order => self::Order,
            $entity instanceof Invoice => self::Invoice,
            $entity instanceof Shipment => self::Shipment,
            $entity instanceof Creditmemo => self::Creditmemo,
        };
    }

    public function table(): string
    {
        return 'sales_' . $this->value;
    }

    public function template(bool $guest): string
    {
        return 'sales_email_' . $this->value . ($guest ? '_guest_template' : '_template');
    }
}
