<?php
declare(strict_types=1);

namespace KramKit\Smtp\Block\Adminhtml\Outbox;

use KramKit\Smtp\Model\Outbox\Queue;
use Magento\Backend\Block\Template;

class Overview extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Queue $queue,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function mode(): string
    {
        return $this->queue->mode();
    }

    public function counts(): array
    {
        return $this->queue->counts();
    }

    public function events(): array
    {
        if ($this->eventId()) {
            $event = $this->queue->recentEvent($this->eventId());
            return $event ? [$event] : [];
        }
        $state = $this->getRequest()->getParam('state');
        return $this->queue->recent(is_string($state) && $state !== '' ? $state : null);
    }

    public function eventId(): int
    {
        return max(0, (int) $this->getRequest()->getParam('event'));
    }

    public function attempts(): array
    {
        return $this->eventId() ? $this->queue->attempts($this->eventId()) : [];
    }

    public function formToken(): string
    {
        return $this->getFormKey();
    }
}
