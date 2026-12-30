<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\History;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Mail\TransportInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/** Correlates calls made by Email Studio after its existing provider authentication. */
class EmailStudio
{
    public const LINK = 'kramkit_smtp_studio_link';
    public const RECEIPT = 'kramkit_smtp_studio_receipt';
    private const PREFIX = 'kramkit_email_templates/delivery/';
    private ?TransportInterface $active = null;
    private \WeakMap $deliveries;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config,
        private readonly EncryptorInterface $encryptor,
        private readonly Policy $policy,
        private readonly LoggerInterface $logger
    ) {
        $this->deliveries = new \WeakMap();
    }

    public function withTransport(TransportInterface $transport, callable $send): mixed
    {
        $previous = $this->active;
        $this->active = $transport;
        try {
            return $send();
        } finally {
            unset($this->deliveries[$transport]);
            $this->active = $previous;
        }
    }

    public function register(array $deliveryIds, #[\SensitiveParameter] array $rows): void
    {
        if ($this->active === null || $deliveryIds === []) {
            return;
        }

        $byStore = [];
        foreach ($deliveryIds as $index => $id) {
            if (isset($rows[$index]['store_id'])) {
                $byStore[(int) $rows[$index]['store_id']][] = (int) $id;
            }
        }
        $this->deliveries[$this->active] = $byStore;
    }

    public function deliveryIds(TransportInterface $transport, int $storeId): array
    {
        return $this->deliveries[$transport][$storeId] ?? [];
    }

    public function observeReceipt(
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $email,
        string $status,
        string $provider
    ): void {
        if (!in_array($status, ['delivered', 'bounced'], true)
            || !in_array($provider, ['postmark', 'ses', 'sendgrid', 'mailgun'], true)
            || !preg_match('/^[a-f0-9]{64}$/D', $token)
            || strlen($email) > 320
        ) {
            return;
        }

        try {
            $this->appendReceipt($token, $email, $status, $provider);
        } catch (DuplicateException) {
            // A repeated or concurrent receipt has already been recorded.
        } catch (\Throwable) {
            try {
                $this->logger->warning('SMTP history could not record an Email Studio receipt.');
            } catch (\Throwable) {
                // History must not change the callback response.
            }
        }
    }

    private function appendReceipt(
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $email,
        string $status,
        string $provider
    ): void {
        $now = time();
        $days = (int) $this->config->getValue(self::PREFIX . 'retention');
        $studioCutoff = $now - max(1, min(90, $days ?: 30)) * 86400;
        $at = strrpos($email, '@');
        if ($at === false || $at === 0 || $at === strlen($email) - 1) {
            return;
        }
        $domain = mb_strtolower(substr($email, $at + 1), 'UTF-8');
        $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) : false;
        $canonical = substr($email, 0, $at + 1) . ($ascii ?: $domain);

        $db = $this->resource->getConnection();
        $source = $this->resource->getTableName('kramkit_email_delivery');
        $select = $db->select()->from($source, ['delivery_id', 'store_id', 'expires_at', 'created_at'])
            ->where('provider_ref = ?', $this->encryptor->hash('kramkit:mail:token:' . $token))
            ->where('recipient_hash = ?', $this->encryptor->hash('kramkit:mail:recipient:' . $canonical))
            ->where('provider_status = ?', $status)
            ->where($provider === 'postmark' ? '(provider = ? OR provider IS NULL)' : 'provider = ?', $provider)
            ->where('expires_at > ?', $now)
            ->where('created_at >= ?', max($studioCutoff, $now - $this->policy->retention()))
            ->limit(2);
        $matches = $db->fetchAll($select);
        if (count($matches) !== 1) {
            $this->logger->info('SMTP history could not match an Email Studio receipt to one current delivery.');
            return;
        }

        $match = $matches[0];
        $storeId = (int) $match['store_id'];
        if (!$this->policy->enabled($storeId) || !$this->acceptsStudioReceipts($provider, $storeId)) {
            return;
        }

        $db->insert($this->resource->getTableName(self::RECEIPT), [
            'studio_delivery_id' => $match['delivery_id'],
            'store_id' => $storeId,
            'provider' => $provider,
            'status' => $status,
            'observed_at' => $now,
            'related_at' => $match['created_at'],
            'expires_at' => min((int) $match['expires_at'], (int) $match['created_at'] + $this->policy->retention()),
        ]);
    }

    private function acceptsStudioReceipts(string $provider, int $storeId): bool
    {
        if (!$this->config->isSetFlag(self::PREFIX . 'enabled', ScopeInterface::SCOPE_STORE, $storeId)) {
            return false;
        }

        $configured = (string) $this->config->getValue(self::PREFIX . 'provider', ScopeInterface::SCOPE_STORE, $storeId);
        if ($configured === '' || $configured === 'legacy') {
            return $provider === 'postmark'
                && $this->config->isSetFlag(self::PREFIX . 'postmark', ScopeInterface::SCOPE_STORE, $storeId);
        }
        return $provider === $configured;
    }
}
