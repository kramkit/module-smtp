<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Outbox;

use KramKit\Smtp\Model\Config\Profile;
use KramKit\Smtp\Model\Smtp\Result;
use Magento\Framework\Exception\MailException;
use Magento\Framework\Mail\TransportInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Shipment;
use Symfony\Component\Mime\Header\MailboxListHeader;
use Symfony\Component\Mime\Part\AbstractMultipartPart;
use Symfony\Component\Mime\Part\AbstractPart;
use Symfony\Component\Mime\Part\DataPart;

class Submission
{
    private ?array $event = null;
    private Order|Invoice|Shipment|Creditmemo|null $entity = null;
    private ?string $template = null;
    private ?string $reason = null;
    private bool $builderActive = false;
    private bool $referenced = false;
    private ?\WeakMap $transports = null;

    public function __construct(
        private readonly Queue $queue,
        private readonly Settings $settings,
        private readonly RecipientProof $recipient
    ) {
    }

    public function run(array $event, Order|Invoice|Shipment|Creditmemo $entity, string $template, callable $send): ?string
    {
        if ($this->active()) {
            throw new \LogicException('Outbox rendering is already active.');
        }

        $this->event = $event;
        $this->entity = $entity;
        $this->template = $template;
        $this->transports = new \WeakMap();
        try {
            $send();
            return $this->reason;
        } catch (\Throwable) {
            return $this->reason ?? 'render_failed';
        } finally {
            $this->event = null;
            $this->entity = null;
            $this->template = null;
            $this->reason = null;
            $this->transports = null;
            $this->builderActive = false;
            $this->referenced = false;
        }
    }

    public function active(): bool
    {
        return $this->event !== null;
    }

    public function ownEntity(Order|Invoice|Shipment|Creditmemo $entity): bool
    {
        return $entity === $this->entity;
    }

    public function build(callable $send): void
    {
        if ($this->builderActive) {
            throw new MailException(__('The queued sales email has an unexpected nested sender.'));
        }
        $this->builderActive = true;
        try {
            $send();
        } finally {
            $this->builderActive = false;
        }
    }

    public function registerTransport(TransportInterface $transport, mixed $template): void
    {
        if ($this->builderActive && $template === $this->template && $this->transports !== null) {
            $this->transports[$transport] = true;
        }
    }

    public function reference(TransportInterface $transport, int $storeId): ?string
    {
        if (!$this->active()) {
            return null;
        }
        $event = $this->event;
        try {
            if (!$this->builderActive || !$this->transports?->offsetExists($transport) || $this->referenced
                || $storeId !== (int) $event['store_id'] || !$this->settings->live()
            ) {
                throw new \UnexpectedValueException();
            }
            $message = $transport->getMessage()->getSymfonyMessage();
            $headers = $message->getHeaders();
            $to = $headers->get('To');
            $from = $headers->get('From');
            if (!$to instanceof MailboxListHeader || count($to->getAddresses()) !== 1
                || !$from instanceof MailboxListHeader || count($from->getAddresses()) !== 1
                || $headers->has('Cc') || $headers->has('Bcc') || $headers->has('Resent-To')
                || $headers->has('Resent-Cc') || $headers->has('Resent-Bcc')
                || $this->hasAttachment($message->getBody())
            ) {
                throw new \UnexpectedValueException();
            }

            $proof = $this->recipient->sign(
                EventKind::from($event['kind']),
                (int) $event['sales_id'],
                (int) $event['order_id'],
                $storeId,
                $to->getAddresses()[0]->getAddress()
            );
            if (!hash_equals($event['recipient_proof'], $proof)) {
                throw new \UnexpectedValueException();
            }
        } catch (\Throwable) {
            $this->reason = 'message_scope_changed';
            throw new MailException(__('The queued sales email failed its recipient or content checks.'));
        }

        $this->referenced = true;
        return $event['lease_token'];
    }

    public function beforeRelay(string $reference, string $role, Profile $profile): void
    {
        if (!$this->active()) {
            return;
        }
        if (!$this->referenced || $this->event['lease_token'] !== $reference
            || !in_array($role, ['primary', 'standby'], true) || !$this->settings->live()
            || !$this->queue->beforeRelay(
                (int) $this->event['event_id'],
                $reference,
                $role,
                $this->providerKey($profile),
                $this->settings->providerLimit()
            )
        ) {
            throw new MailException(__('The queued sales email has no active relay permit.'));
        }
    }

    public function afterRelay(string $reference, string $role, Profile $profile, Result $result): void
    {
        if ($this->active() && (!$this->referenced || $this->event['lease_token'] !== $reference
            || !$this->queue->afterRelay(
                (int) $this->event['event_id'],
                $reference,
                $role,
                $this->providerKey($profile),
                $result
            ))
        ) {
            throw new MailException(__('The queued sales email relay result requires review.'));
        }
    }

    public function preflight(?string $reference, Result $result): void
    {
        if ($this->active() && ($reference === null || $this->event['lease_token'] === $reference)) {
            $this->reason ??= in_array($result->status, ['invalid_route', 'invalid_message'], true)
                ? $result->status : 'relay_preflight_failed';
        }
    }

    private function providerKey(Profile $profile): string
    {
        return hash('sha256', strtolower($profile->host) . ':' . $profile->port);
    }

    private function hasAttachment(?AbstractPart $part): bool
    {
        if ($part instanceof DataPart) {
            return true;
        }
        if ($part instanceof AbstractMultipartPart) {
            foreach ($part->getParts() as $child) {
                if ($this->hasAttachment($child)) {
                    return true;
                }
            }
        }
        return false;
    }
}
