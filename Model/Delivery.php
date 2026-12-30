<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model;

use KramKit\Smtp\Model\Config\Routing;
use KramKit\Smtp\Model\History\Recorder;
use KramKit\Smtp\Model\Outbox\Submission;
use KramKit\Smtp\Model\Smtp\Relay;
use KramKit\Smtp\Model\Smtp\Result;
use Magento\Framework\Exception\MailException;
use Magento\Framework\Mail\TransportInterface;
use Magento\Store\Api\Data\StoreInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Message;

class Delivery
{
    public function __construct(
        private readonly Routing $routing,
        private readonly Relay $relay,
        private readonly LoggerInterface $logger,
        private readonly Recorder $history,
        private readonly Submission $submission
    ) {
    }

    public function submit(TransportInterface $transport, StoreInterface $store): void
    {
        $id = (int) $store->getId();
        $owned = $this->submission->reference($transport, $id);
        $reference = $owned ?? bin2hex(random_bytes(12));
        try {
            $route = $this->routing->route($store);
            $logSuccess = $this->routing->logSuccess($id);
        } catch (\Throwable) {
            $failure = new Result('invalid_route', 'preflight');
            $this->submission->preflight($owned, $failure);
            $this->remember($transport, $id, $reference, 'none', $failure, 0);
            $this->record($id, $reference, 'none', $failure, 0);
            throw new MailException(__('Email submission failed. Check the saved SMTP route for this store.'));
        }
        try {
            $message = clone $transport->getMessage()->getSymfonyMessage();
            $this->applyReturnPath($message, $id);
            $message->ensureValidity();
            $message->getHeaders()->remove('X-KramKit-Submission-Id');
            $message->getHeaders()->addTextHeader('X-KramKit-Submission-Id', $reference);
        } catch (\Throwable) {
            $failure = new Result('invalid_message', 'preflight');
            $this->submission->preflight($owned, $failure);
            $this->remember($transport, $id, $reference, 'none', $failure, 0);
            $this->record($id, $reference, 'none', $failure, 0);
            throw new MailException(__('Email submission failed. Check the message and return path settings.'));
        }

        foreach ($route as $role => $profile) {
            if ($owned !== null) {
                $this->submission->beforeRelay($owned, $role, $profile);
            }
            $start = hrtime(true);
            $result = $this->relay->run($profile, $message);
            if ($owned !== null) {
                $this->submission->afterRelay($owned, $role, $profile, $result);
            }
            $elapsed = (int) ((hrtime(true) - $start) / 1000000);
            $this->remember($transport, $id, $reference, $role, $result, $elapsed);
            if ($logSuccess || $result->status !== 'accepted' || $role === 'standby') {
                $this->record($id, $reference, $role, $result, $elapsed);
            }
            if ($result->status === 'accepted') {
                return;
            }
            if ($result->status === 'uncertain') {
                throw new MailException(__('SMTP acceptance is unknown. Check the provider before resending.'));
            }
            if (!$result->canUseStandby()) {
                break;
            }
        }
        throw new MailException(__('Email submission failed. Check the SMTP diagnostics for this store.'));
    }

    private function remember(
        TransportInterface $transport,
        int $store,
        string $reference,
        string $role,
        Result $result,
        int $elapsed
    ): void {
        try {
            $this->history->record($store, $reference, $role, $result, $elapsed, $transport);
        } catch (\Throwable) {
            // An unavailable history table cannot invalidate an SMTP acknowledgement.
        }
    }

    private function applyReturnPath(Message $message, int $store): void
    {
        $headers = $message->getHeaders();
        $sender = match ($this->routing->value('system/smtp/set_return_path', $store)) {
            '1' => $headers->get('From')?->getAddresses()[0] ?? null,
            '2' => $this->routing->value('system/smtp/return_path_email', $store),
            default => null,
        };
        if ($sender !== null && $sender !== '') {
            $headers->remove('Sender');
            $headers->addMailboxHeader('Sender', $sender);
        }
    }

    private function record(int $store, string $reference, string $role, Result $result, int $elapsed): void
    {
        try {
            $this->logger->log($result->status === 'accepted' ? 'info' : 'warning', 'SMTP submission', [
                'store_id' => $store, 'relay' => $role, 'duration_ms' => $elapsed,
                'submission_id' => $reference,
            ] + $result->fields());
        } catch (\Throwable) {
            // Logging must not turn a successful submission into a retry.
        }
    }
}
