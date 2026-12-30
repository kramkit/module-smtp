<?php
declare(strict_types=1);

namespace KramKit\Smtp\Plugin;

use KramKit\Smtp\Model\Outbox\Submission;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;

class OutboxTransportBuilder
{
    private \WeakMap $templates;

    public function __construct(private readonly Submission $submission)
    {
        $this->templates = new \WeakMap();
    }

    public function beforeSetTemplateIdentifier(TransportBuilder $subject, $templateIdentifier): void
    {
        if ($this->submission->active()) {
            $this->templates[$subject] = $templateIdentifier;
        }
    }

    public function aroundGetTransport(TransportBuilder $subject, callable $proceed): TransportInterface
    {
        $template = $this->templates[$subject] ?? null;
        unset($this->templates[$subject]);
        $transport = $proceed();
        $this->submission->registerTransport($transport, $template);
        return $transport;
    }
}
