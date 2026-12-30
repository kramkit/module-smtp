<?php
declare(strict_types=1);

namespace KramKit\Smtp\Plugin;

use KramKit\Smtp\Model\Outbox\EventKind;
use KramKit\Smtp\Model\Outbox\Queue;
use KramKit\Smtp\Model\Outbox\Submission;
use Magento\Framework\Model\AbstractModel;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Shipment;
use Magento\Sales\Model\ResourceModel\EntityAbstract;

class OutboxSalesFlags
{
    public function __construct(private readonly Queue $queue, private readonly Submission $submission)
    {
    }

    public function aroundSaveAttribute(EntityAbstract $subject, callable $proceed, AbstractModel $entity, $attribute)
    {
        $fields = (array) $attribute;
        if (!array_intersect($fields, ['send_email', 'email_sent'])
            || !($entity instanceof Order || $entity instanceof Invoice || $entity instanceof Shipment
                || $entity instanceof Creditmemo)
        ) {
            return $proceed($entity, $attribute);
        }

        $ownRender = $this->submission->ownEntity($entity);
        if (!$ownRender && !$this->queue->owned(EventKind::fromEntity($entity), (int) $entity->getId())) {
            return $proceed($entity, $attribute);
        }
        $entity->setSendEmail(false);
        $fields = array_diff($fields, ['send_email', 'email_sent']);
        return $fields ? $proceed($entity, array_values($fields)) : $subject;
    }
}
