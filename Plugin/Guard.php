<?php
declare(strict_types=1);

namespace KramKit\Smtp\Plugin;

use KramKit\Smtp\Model\Config\Routing;
use KramKit\Smtp\Model\Guard\Environment;
use KramKit\Smtp\Model\History\Recorder;
use KramKit\Smtp\Model\Outbox\Submission;
use KramKit\Smtp\Model\Smtp\Relay;
use KramKit\Smtp\Model\Smtp\Result;
use Magento\Email\Model\Transport;
use Magento\Framework\Exception\MailException;
use Magento\Framework\Mail\TransportInterface;
use Magento\Store\Model\StoreManagerInterface;

/** Run before other mail plugins so imported configuration cannot bypass a deployment guard. */
class Guard
{
    public function __construct(
        private readonly Environment $environment,
        private readonly TemplateScope $scope,
        private readonly StoreManagerInterface $stores,
        private readonly Routing $routing,
        private readonly Relay $relay,
        private readonly Recorder $history,
        private readonly Submission $submission
    ) {
    }

    public function aroundSendMessage(TransportInterface $subject, callable $proceed): void
    {
        $policy = $this->environment->mode();
        $store = $this->scope->store($subject);
        $id = (int) $store->getId();
        $owned = $this->submission->active();
        $managed = $this->routing->enabled($id);
        if (($policy === 'live' || $policy === 'cloud') && !$managed && !$owned) {
            $proceed();
            return;
        }
        $disabled = $this->routing->disabled($id)
            || $this->routing->disabled((int) $this->stores->getStore()->getId());
        if (!$disabled && $policy === 'live' && $managed && $subject instanceof Transport) {
            $proceed();
            return;
        }

        $reference = bin2hex(random_bytes(12));
        $reason = $disabled ? 'disabled' : 'environment';
        $sinkResult = null;
        if (!$owned && !$disabled && $policy === 'sink') {
            try {
                $sinkResult = $this->relay->run(
                    $this->environment->sinkProfile((string) $store->getCode()),
                    $this->environment->sinkMessage($reference)
                );
            } catch (\Throwable) {
                $sinkResult = new Result('invalid_route', 'preflight');
            }
            $reason = 'sink';
        }
        try {
            $this->history->record($id, $reference, 'none', new Result('suppressed', $reason), 0, $subject);
            if ($sinkResult !== null) {
                $this->history->record($id, $reference, 'sink', $sinkResult, 0);
            }
        } catch (\Throwable) {
            // Isolation must hold even if the history store is unavailable.
        }
        if ($owned || !$disabled) {
            throw new MailException($sinkResult?->status === 'accepted'
                ? __('Customer email was suppressed. A content-free notice reached the test relay.')
                : __('Customer email was suppressed by the deployment or store policy.'));
        }
    }
}
