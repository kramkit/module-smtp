<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Onboarding;

use KramKit\Smtp\Model\Config\Routing;
use KramKit\Smtp\Model\Guard\Environment;
use KramKit\Smtp\Model\History\Recorder;
use KramKit\Smtp\Model\Smtp\Relay;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use KramKit\Smtp\Model\OperatorError;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Mime\Email;

class TestDelivery
{
    private const TABLE = 'kramkit_smtp_test_audit';
    private const LOCK = 'kramkit_smtp_test_delivery';

    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Routing $routing,
        private readonly Environment $environment,
        private readonly DeploymentConfig $deployment,
        private readonly ResourceConnection $resources,
        private readonly LockManagerInterface $locks,
        private readonly Relay $relay,
        private readonly Recorder $history
    ) {
    }

    public function recipients(string $store): array
    {
        $addresses = $this->deployment->get('kramkit_smtp/test_recipients/' . $store, []);
        return array_values(array_unique(array_filter((array) $addresses, static fn ($item) =>
            is_string($item) && filter_var($item, FILTER_VALIDATE_EMAIL) && !preg_match('/[\x00-\x1f\x7f]/', $item)
        )));
    }

    public function preview(string $code, string $to): array
    {
        $store = $this->stores->getStores(true, true)[$code] ?? null;
        if (!$store || !in_array($to, $this->recipients($code), true) || $this->environment->mode() !== 'live'
            || $this->routing->disabled((int) $store->getId())
            || $this->routing->disabled((int) $this->stores->getStore()->getId())
        ) {
            throw new OperatorError(__('Test delivery is unavailable for this store or address.'));
        }
        $id = (int) $store->getId();
        $from = $this->routing->value('trans_email/ident_general/email', $id);
        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
            throw new OperatorError(__('Set a valid General Contact email address.'));
        }
        $profile = $this->routing->route($store)['primary'];
        return [
            'store' => $code, 'from' => $from, 'to' => $to, 'profile' => $this->routing->selection($id)['primary'],
            'endpoint' => $profile->host . ':' . $profile->port, 'subject' => (string) __('SMTP delivery check'),
            'body' => (string) __('This is an authorized test for store %1. No customer information is included.', $code),
        ];
    }

    public function send(array $approved, int $actor): string
    {
        $current = $this->preview($approved['store'], $approved['to']);
        if ($current !== $approved || $actor <= 0) {
            throw new OperatorError(__('Settings changed. Preview the test again.'));
        }
        $store = $this->stores->getStore($current['store']);
        $id = (int) $store->getId();
        $profile = $this->routing->route($store)['primary'];
        if ($current['endpoint'] !== $profile->host . ':' . $profile->port) {
            throw new OperatorError(__('The endpoint changed. Preview the test again.'));
        }
        $message = (new Email())->from($current['from'])->to($current['to'])
            ->subject($current['subject'])->text($current['body']);
        $ref = bin2hex(random_bytes(12));
        $message->getHeaders()->addTextHeader('X-KramKit-Submission-Id', $ref);
        $db = $this->resources->getConnection();
        $table = $this->resources->getTableName(self::TABLE);
        if (!$this->locks->lock(self::LOCK, 0)) {
            throw new OperatorError(__('Another test is being reserved. Wait before trying again.'));
        }
        try {
            if ((int) $db->fetchOne($db->select()->from($table, 'COUNT(*)')->where('created_at > ?', time() - 60)) >= 3) {
                throw new OperatorError(__('The limit is three tests per minute across all stores.'));
            }
            $db->insert($table, ['reference' => $ref, 'admin_id' => $actor, 'store_id' => $id,
                'status' => 'pending', 'created_at' => time()]);
        } finally {
            $this->locks->unlock(self::LOCK);
        }
        $start = hrtime(true);
        $result = $this->relay->run($profile, $message);
        $this->history->record($id, $ref, 'test', $result, (int) ((hrtime(true) - $start) / 1000000));
        $db->update($table, ['status' => $result->status], ['reference = ?' => $ref]);
        return $result->status;
    }

    public function recent(int $actor): array
    {
        $db = $this->resources->getConnection();
        return $db->fetchAll($db->select()->from($this->resources->getTableName(self::TABLE))
            ->where('admin_id = ?', $actor)->where('created_at > ?', time() - 2592000)
            ->order('created_at DESC')->limit(10));
    }

    public function prune(): void
    {
        $db = $this->resources->getConnection();
        $table = $db->quoteIdentifier($this->resources->getTableName(self::TABLE));
        $db->query("DELETE FROM $table WHERE created_at <= ? LIMIT 1000", [time() - 2592000]);
    }
}
