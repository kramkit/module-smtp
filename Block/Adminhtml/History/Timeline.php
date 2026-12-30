<?php
declare(strict_types=1);

namespace KramKit\Smtp\Block\Adminhtml\History;

use KramKit\Smtp\Model\History\AdminAccess;
use KramKit\Smtp\Model\History\FilterState;
use KramKit\Smtp\Model\History\Orders;
use KramKit\Smtp\Model\History\Policy;
use KramKit\Smtp\Model\History\Recorder;
use KramKit\Smtp\Model\History\Repository;
use Magento\Backend\Block\Template;
use KramKit\Smtp\Model\OperatorError;
use Magento\Framework\Phrase;

class Timeline extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly AdminAccess $access,
        private readonly FilterState $filters,
        private readonly Repository $repository,
        private readonly Orders $orders,
        private readonly Policy $policy,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function timeline(): array
    {
        try {
            $state = $this->filters->current();
            $cursor = filter_var($this->getRequest()->getParam('before'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $sales = $this->access->seesOrders();
            $list = $this->repository->listing(array_keys($state['stores']), $state['filters'], $cursor ?: null, $sales);
            $salesStores = array_filter(array_keys($state['stores']), fn (int $id): bool => $this->policy->linksSales($id));
            $references = [];
            foreach ($list['rows'] as $row) {
                if (!empty($row['order_id'])) {
                    $references[(int) $row['order_id']] = (int) $row['store_id'];
                }
            }

            $order = $state['order'];
            $events = $sales && $order && in_array((int) $order['store_id'], $salesStores, true)
                ? $this->orders->outbox((int) $order['store_id'], (int) $order['entity_id'], $this->policy->retention())
                : [];
            return $list + [
                'events' => $events,
                'older' => $cursor !== false,
                'orders' => $this->orders->names($references, $salesStores),
                'stores' => $state['stores'],
                'order' => $state['order'],
                'order_filtered' => count(array_diff(array_keys($state['filters']), ['order_id', 'store_id'])) > 0,
                'error' => null,
            ];
        } catch (OperatorError $error) {
            return $this->emptyTimeline($error->getMessage());
        } catch (\Throwable) {
            return $this->emptyTimeline((string) __('Delivery history is temporarily unavailable.'));
        }
    }

    public function settings(): array
    {
        $settings = $this->filters->settings();
        if (!$this->access->seesOrders()) {
            unset($settings['order_number']);
        }
        $storeId = isset($settings['store_id']) ? (int) $settings['store_id'] : null;
        if ($storeId !== null && !array_key_exists($storeId, $this->access->stores())) {
            return [];
        }
        if ($storeId !== null && !$this->policy->linksSales($storeId)) {
            unset($settings['order_number']);
        }
        return $settings;
    }

    public function views(): array
    {
        try {
            return $this->filters->views();
        } catch (\Throwable) {
            return [];
        }
    }

    public function mayExport(): bool
    {
        return $this->access->may('export');
    }

    public function mayPurge(): bool
    {
        return $this->access->may('retention');
    }

    public function showOrderLookup(): bool
    {
        if (!$this->access->seesOrders()) {
            return false;
        }
        foreach (array_keys($this->access->stores()) as $store) {
            if ($this->policy->linksSales($store)) {
                return true;
            }
        }
        return false;
    }

    public function showRecipientLookup(): bool
    {
        foreach (array_keys($this->access->stores()) as $store) {
            if ($this->policy->indexesRecipients($store)) {
                return true;
            }
        }
        return false;
    }

    public function outboxAdvice(string $state): Phrase
    {
        return match ($state) {
            'pending', 'leased' => __('Queued. Check the worker and wait for the next attempt.'),
            'handoff' => __('Submission in progress. Wait for confirmation.'),
            'uncertain' => __('Acceptance uncertain. Ask an operator to reconcile the provider record before resending.'),
            'dead', 'expired' => __('Automatic delivery stopped. Ask an operator to review the outbox.'),
            'accepted' => __('The relay accepted the message. Check any later provider events.'),
            'cancelled' => __('An operator cancelled this event. Check the reason before creating a new email.'),
            default => __('Ask an operator to review the outbox.'),
        };
    }

    public function label(string $value): Phrase
    {
        return match ($value) {
            'accepted' => __('Accepted by receiving server'),
            'suppressed' => __('Suppressed'),
            'uncertain' => __('Acceptance uncertain'),
            'temporary_failure' => __('Temporary SMTP failure'),
            'rejected' => __('Rejected by receiving server'),
            'authentication_failed' => __('Authentication failed'),
            'negotiation_failed' => __('TLS negotiation failed'),
            'connection_failed' => __('Connection failed'),
            'submission_failed', 'failed' => __('Submission failed'),
            'invalid_route' => __('Invalid route'),
            'invalid_message' => __('Invalid message'),
            'invalid_store' => __('Invalid store'),
            'pending' => __('Pending'),
            'blocked' => __('Blocked'),
            'delivered' => __('Provider reported delivery'),
            'bounced' => __('Provider reported a bounce'),
            'order' => __('Order'),
            'invoice' => __('Invoice'),
            'shipment' => __('Shipment'),
            'creditmemo' => __('Credit memo'),
            'account' => __('Account'),
            'contact' => __('Contact'),
            'newsletter' => __('Newsletter'),
            'custom' => __('Custom'),
            'transactional' => __('Transactional'),
            'primary' => __('Primary'),
            'standby' => __('Standby'),
            'none' => __('No relay'),
            'native' => __('Magento transport'),
            'sink' => __('Sink'),
            'test' => __('Authorized test'),
            'configuration' => __('Configuration'),
            'preflight' => __('Preflight'),
            'connection' => __('Connection'),
            'negotiation' => __('TLS negotiation'),
            'authentication' => __('Authentication'),
            'oauth' => __('OAuth'),
            'sender', 'mail_from' => __('Sender'),
            'recipient', 'rcpt_to' => __('Recipient'),
            'envelope' => __('Envelope'),
            'disabled' => __('Mail disabled'),
            'environment' => __('Environment policy'),
            'data', 'body' => __('Message data'),
            'confirmation' => __('Final SMTP reply'),
            'ready' => __('Ready'),
            'complete' => __('Complete'),
            default => __('Unknown'),
        };
    }

    public function statuses(): array
    {
        return [...Recorder::STATUSES, 'delivered', 'bounced'];
    }

    public function classes(): array
    {
        return Recorder::CLASSES;
    }

    public function outcome(array $row): string
    {
        $receipts = array_column($row['receipts'], 'status');
        if (in_array('bounced', $receipts, true)) {
            return 'bounced';
        }
        return in_array('delivered', $receipts, true) ? 'delivered' : (string) $row['status'];
    }

    public function nextAction(string $status): Phrase
    {
        return match ($status) {
            'accepted', 'delivered' => __('Check provider activity or ask the recipient to check quarantine. Avoid resending while delivery is unresolved.'),
            'uncertain' => __('Reconcile the submission with the provider before considering another send.'),
            'suppressed', 'blocked' => __('Confirm the store mail switch, environment policy, and any sink restriction.'),
            'pending' => __('Check the Magento Sales email job and wait for an observed submission.'),
            'bounced' => __('Confirm the address and investigate the provider’s bounce before authorizing any resend.'),
            'temporary_failure' => __('Check relay health and the SMTP reply. Follow your approved recovery process.'),
            'rejected' => __('Check the provider’s policy and the sending identity. Follow your approved recovery process.'),
            'authentication_failed' => __('Ask an operator to verify the saved relay credentials and authentication method.'),
            'negotiation_failed' => __('Ask an operator to inspect TLS, certificate trust, and the relay mode.'),
            'connection_failed' => __('Ask an operator to check the network path and saved relay endpoint.'),
            'invalid_route', 'invalid_store' => __('Review the effective route for the originating store view.'),
            'invalid_message' => __('Check the configured template, sender, and return path.'),
            default => __('Review the originating application and the relay evidence before deciding on recovery.'),
        };
    }

    public function providerName(string $provider): Phrase
    {
        return match ($provider) {
            'postmark' => __('Postmark'),
            'ses' => __('Amazon SES'),
            'sendgrid' => __('Twilio SendGrid'),
            'mailgun' => __('Mailgun'),
            default => __('Email Studio'),
        };
    }

    private function emptyTimeline(string $error): array
    {
        return [
            'rows' => [], 'next' => null, 'unlinked' => [], 'stores' => $this->access->stores(),
            'orders' => [], 'order' => null, 'older' => false, 'order_filtered' => false, 'error' => $error,
        ];
    }
}
