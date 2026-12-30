<?php
declare(strict_types=1);

namespace KramKit\Smtp\Plugin;

use KramKit\Smtp\Model\History\TemplateContext;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Sales\Api\Data\CreditmemoInterface;
use Magento\Sales\Api\Data\InvoiceInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\ShipmentInterface;

class HistoryTemplate
{
    private \WeakMap $builders;
    private \WeakMap $transports;

    public function __construct()
    {
        $this->builders = new \WeakMap();
        $this->transports = new \WeakMap();
    }

    public function beforeSetTemplateIdentifier(TransportBuilder $subject, $templateIdentifier): void
    {
        $nextClass = match (true) {
            is_int($templateIdentifier), is_string($templateIdentifier) && ctype_digit($templateIdentifier) => 'custom',
            is_string($templateIdentifier) && str_starts_with($templateIdentifier, 'customer_') => 'account',
            $templateIdentifier === 'contact_email_email_template' => 'contact',
            is_string($templateIdentifier) && str_starts_with($templateIdentifier, 'newsletter_') => 'newsletter',
            default => 'transactional',
        };
        [, $sales] = $this->builders[$subject] ?? [null, null];
        $this->builders[$subject] = [$nextClass, $sales];
    }

    public function beforeSetTemplateVars(TransportBuilder $subject, #[\SensitiveParameter] $templateVars): void
    {
        [$class] = $this->builders[$subject] ?? ['unknown', null];
        try {
            $sales = is_array($templateVars) ? $this->salesContext($templateVars) : null;
        } catch (\Throwable) {
            $sales = null;
        }
        $this->builders[$subject] = [$class, $sales];
    }

    public function aroundGetTransport(TransportBuilder $subject, callable $proceed): TransportInterface
    {
        [$class, $sales] = $this->builders[$subject] ?? ['unknown', null];
        unset($this->builders[$subject]);
        $transport = $proceed();
        $this->transports[$transport] = $sales ?? new TemplateContext($class);
        return $transport;
    }

    public function context(TransportInterface $transport): TemplateContext
    {
        return $this->transports[$transport] ?? new TemplateContext();
    }

    private function salesContext(#[\SensitiveParameter] array $vars): ?TemplateContext
    {
        $order = $vars['order'] ?? null;
        if (!$order instanceof OrderInterface) {
            return null;
        }

        $orderId = $this->entityId($order->getEntityId());
        $storeId = $this->entityId($order->getStoreId());
        if (!$orderId || !$storeId || (isset($vars['order_id']) && $this->entityId($vars['order_id']) !== $orderId)) {
            return null;
        }

        foreach ([
            'invoice' => InvoiceInterface::class,
            'shipment' => ShipmentInterface::class,
            'creditmemo' => CreditmemoInterface::class,
        ] as $key => $expectedType) {
            if (!isset($vars[$key])) {
                continue;
            }
            $entity = $vars[$key];
            if (!$entity instanceof $expectedType || !$this->entityId($entity->getEntityId())
                || $this->entityId($entity->getOrderId()) !== $orderId
                || $this->entityId($entity->getStoreId()) !== $storeId
            ) {
                return null;
            }
            return new TemplateContext($key, $orderId, $storeId);
        }

        return new TemplateContext('order', $orderId, $storeId);
    }

    private function entityId(mixed $value): int
    {
        return (is_int($value) || is_string($value)) && ctype_digit((string) $value) ? (int) $value : 0;
    }
}
