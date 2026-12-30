<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\History;

use KramKit\Smtp\Model\Smtp\Result;
use KramKit\Smtp\Plugin\HistoryTemplate;
use Magento\Framework\Mail\Address;
use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Framework\Mail\TransportInterface;
use Psr\Log\LoggerInterface;

class Recorder
{
    public const ROLES = ['primary', 'standby', 'none', 'native', 'sink', 'test'];
    public const STATUSES = [
        'accepted', 'suppressed', 'uncertain', 'temporary_failure', 'rejected', 'authentication_failed',
        'negotiation_failed', 'connection_failed', 'submission_failed', 'invalid_route', 'invalid_message',
        'invalid_store', 'pending', 'failed', 'blocked',
    ];
    public const STAGES = [
        'preflight', 'connection', 'negotiation', 'authentication', 'envelope', 'recipient', 'body', 'confirmation',
        'accepted', 'disabled', 'environment', 'sink', 'native', 'data', 'mail_from', 'rcpt_to', 'complete',
        'sender', 'oauth', 'ready', 'configuration',
    ];
    public const CLASSES = [
        'order', 'invoice', 'shipment', 'creditmemo', 'account', 'contact', 'newsletter', 'custom', 'transactional',
        'unknown',
    ];

    public function __construct(
        private readonly Policy $policy,
        private readonly Repository $repository,
        private readonly HistoryTemplate $templates,
        private readonly RecipientKey $recipientKey,
        private readonly EmailStudio $studio,
        private readonly LoggerInterface $logger
    ) {
    }

    public function record(
        int $storeId,
        string $submissionId,
        string $role,
        Result $result,
        int $elapsedMs,
        ?TransportInterface $transport = null
    ): void {
        try {
            if (!$this->policy->enabled($storeId) || !preg_match('/^[a-f0-9]{24,64}$/D', $submissionId)) {
                return;
            }

            $context = $transport ? $this->templates->context($transport) : new TemplateContext();
            $orderId = $context->orderStoreId === $storeId && $this->policy->linksSales($storeId)
                ? $context->orderId : null;
            $now = time();
            $this->repository->append([
                'store_id' => $storeId,
                'submission_id' => $submissionId,
                'order_id' => $orderId,
                'template_class' => in_array($context->templateClass, self::CLASSES, true)
                    ? $context->templateClass : 'unknown',
                'relay_role' => in_array($role, self::ROLES, true) ? $role : 'none',
                'status' => in_array($result->status, self::STATUSES, true) ? $result->status : 'failed',
                'stage' => in_array($result->stage, self::STAGES, true) ? $result->stage : 'preflight',
                'smtp_code' => $result->code >= 200 && $result->code <= 599 ? $result->code : null,
                'elapsed_ms' => max(0, min(3600000, $elapsedMs)),
                'observed_at' => $now,
                'expires_at' => $now + $this->policy->retention(),
            ], $this->recipients($transport, $storeId, $role), $transport ? $this->studio->deliveryIds($transport, $storeId) : []);
        } catch (\Throwable) {
            try {
                $this->logger->warning('SMTP history could not record a transport observation.');
            } catch (\Throwable) {
                // A history failure must never change the mail outcome.
            }
        }
    }

    private function recipients(?TransportInterface $transport, int $storeId, string $role): array
    {
        if ($transport === null || $role === 'test' || !$this->policy->indexesRecipients($storeId)) {
            return [];
        }
        try {
            $message = $transport->getMessage();
            if (!$message instanceof EmailMessageInterface) {
                return [];
            }

            $digests = [];
            foreach ([$message->getTo(), $message->getCc(), $message->getBcc()] as $addresses) {
                foreach ($addresses ?? [] as $address) {
                    $digest = $address instanceof Address ? $this->recipientKey->digest($storeId, $address->getEmail()) : null;
                    if ($digest !== null) {
                        $digests[$digest] = $digest;
                    }
                    if (count($digests) >= 1000) {
                        break 2;
                    }
                }
            }
            return array_values($digests);
        } catch (\Throwable) {
            return [];
        }
    }
}
