<?php
declare(strict_types=1);

namespace KramKit\Smtp\Plugin;

use KramKit\Smtp\Model\History\EmailStudio;
use Magento\Framework\Mail\TransportInterface;

class HistoryStudioSend
{
    public function __construct(private readonly EmailStudio $studio)
    {
    }

    public function aroundSend(
        object $subject,
        callable $proceed,
        TransportInterface $transport,
        callable $send
    ): mixed {
        return $this->studio->withTransport($transport, static fn () => $proceed($transport, $send));
    }
}
