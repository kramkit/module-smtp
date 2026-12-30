<?php
declare(strict_types=1);

namespace KramKit\Smtp\Plugin;

use KramKit\Smtp\Model\Outbox\Submission;
use Magento\Sales\Model\Order\Email\SenderBuilder;

class OutboxSenderBuilder
{
    public function __construct(private readonly Submission $submission)
    {
    }

    public function aroundSend(SenderBuilder $subject, callable $proceed): void
    {
        if ($this->submission->active()) {
            $this->submission->build($proceed);
            return;
        }
        $proceed();
    }
}
