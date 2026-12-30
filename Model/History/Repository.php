<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\History;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Zend_Db_Expr;

class Repository
{
    private const ATTEMPT = 'kramkit_smtp_attempt';
    private const RECIPIENT = 'kramkit_smtp_attempt_recipient';
    private const VIEW = 'kramkit_smtp_history_view';
    private const PAGE_SIZE = 25;
    public const EXPORT_LIMIT = 1000;

    public function __construct(private readonly ResourceConnection $resource, private readonly Policy $policy)
    {
    }

    public function append(array $row, array $recipientKeys, array $studioDeliveryIds): void
    {
        $db = $this->resource->getConnection();
        $nested = $db->getTransactionLevel() > 0;
        if ($nested) {
            $db->query('SAVEPOINT kramkit_smtp_history');
        } else {
            $db->beginTransaction();
        }
        try {
            $attempt = $this->table(self::ATTEMPT);
            $db->insert($attempt, $row);
            $id = (int) $db->lastInsertId($attempt);
            if ($recipientKeys) {
                $db->insertMultiple($this->table(self::RECIPIENT),
                    array_map(static fn (string $key): array => ['attempt_id' => $id, 'recipient_key' => $key], $recipientKeys));
            }
            if ($studioDeliveryIds) {
                $db->insertMultiple($this->table(EmailStudio::LINK),
                    array_map(static fn (int $deliveryId): array => [
                        'attempt_id' => $id, 'store_id' => $row['store_id'], 'studio_delivery_id' => $deliveryId,
                    ], $studioDeliveryIds));
            }
            if ($nested) {
                $db->query('RELEASE SAVEPOINT kramkit_smtp_history');
            } else {
                $db->commit();
            }
        } catch (\Throwable $error) {
            if ($nested) {
                $db->query('ROLLBACK TO SAVEPOINT kramkit_smtp_history');
                $db->query('RELEASE SAVEPOINT kramkit_smtp_history');
            } else {
                $db->rollBack();
            }
            throw $error;
        }
    }

    public function listing(array $stores, array $filters, ?int $before, bool $maySeeOrders, bool $export = false): array
    {
        if ($stores === []) {
            return ['rows' => [], 'next' => null, 'unlinked' => []];
        }

        $db = $this->resource->getConnection();
        $limit = $export ? self::EXPORT_LIMIT : self::PAGE_SIZE;
        $now = time();
        $cutoff = $now - $this->policy->retention();
        $columns = ['attempt_id', 'store_id', 'submission_id', 'template_class', 'relay_role', 'status',
            'stage', 'smtp_code', 'elapsed_ms', 'observed_at'];
        if ($maySeeOrders && !$export) {
            $columns[] = 'order_id';
        }

        $select = $db->select()->from(['a' => $this->table(self::ATTEMPT)], $columns)
            ->where('a.store_id IN (?)', $stores)->where('a.observed_at >= ?', $cutoff)
            ->where('a.expires_at > ?', $now)->limit($limit + 1)->order('a.attempt_id DESC');
        if ($before !== null) {
            $select->where('a.attempt_id < ?', $before);
        }

        foreach (['submission_id', 'template_class', 'order_id', 'store_id'] as $field) {
            if (isset($filters[$field])) {
                $select->where('a.' . $field . ' = ?', $filters[$field]);
            }
        }
        foreach (['from' => '>=', 'until' => '<'] as $key => $operator) {
            if (isset($filters[$key])) {
                $select->where('a.observed_at ' . $operator . ' ?', $filters[$key]);
            }
        }
        if (isset($filters['recipient_key'])) {
            $select->joinInner(['rk' => $this->table(self::RECIPIENT)], 'a.attempt_id = rk.attempt_id', [])
                ->where('rk.recipient_key = ?', $filters['recipient_key']);
        }
        if (isset($filters['status'])) {
            if (in_array($filters['status'], ['bounced', 'delivered'], true)) {
                $receipt = $this->latestLink($this->receiptSelect($db, $cutoff, $now, ['studio_delivery_id']))
                    ->where('sl.attempt_id = a.attempt_id')->where('r.status = ?', $filters['status']);
                $select->where('EXISTS (' . $receipt . ')');
            } else {
                $select->where('a.status = ?', $filters['status']);
            }
        }

        $fetched = $db->fetchAll($select);
        $rows = array_slice($fetched, 0, $limit);
        $ids = array_column($rows, 'attempt_id');
        $evidence = $this->evidence($db, $ids, $cutoff, $now);
        $linked = $ids === [] ? [] : $db->fetchCol($db->select()
            ->from($this->table(EmailStudio::LINK), ['attempt_id'])->distinct()->where('attempt_id IN (?)', $ids));
        $linked = array_fill_keys($linked, true);
        foreach ($rows as &$row) {
            $row['receipts'] = $evidence[(int) $row['attempt_id']] ?? [];
            $row['studio_linked'] = isset($linked[(int) $row['attempt_id']]);
        }
        unset($row);

        return [
            'rows' => $rows,
            'next' => count($fetched) > $limit ? (int) $rows[$limit - 1]['attempt_id'] : null,
            'unlinked' => $filters === [] && $before === null && !$export
                ? $this->unlinkedReceipts($db, $stores, $cutoff, $now) : [],
        ];
    }

    public function saveView(int $userId, string $name, array $filters): void
    {
        $this->resource->getConnection()->insertOnDuplicate($this->table(self::VIEW), [
            'user_id' => $userId, 'view_name' => $name, 'filters' => json_encode($filters, JSON_THROW_ON_ERROR),
        ], ['filters']);
    }

    public function views(int $userId): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchAll($db->select()->from($this->table(self::VIEW), ['view_name', 'filters'])
            ->where('user_id = ?', $userId)->order('view_name ASC')->limit(30));
    }

    public function removeView(int $userId, string $name): void
    {
        $this->resource->getConnection()->delete($this->table(self::VIEW), [
            'user_id = ?' => $userId, 'view_name = ?' => $name,
        ]);
    }

    public function purge(?array $stores = null): array
    {
        if ($stores === []) {
            return ['attempts' => 0, 'receipts' => 0];
        }

        $db = $this->resource->getConnection();
        $now = time();
        $cutoff = $now - $this->policy->retention();
        return [
            'attempts' => $this->purgeBatch($db, self::ATTEMPT, 'attempt_id', 'observed_at', $cutoff, $now, $stores),
            'receipts' => $this->purgeBatch($db, EmailStudio::RECEIPT, 'receipt_id', 'related_at', $cutoff, $now, $stores),
        ];
    }

    private function purgeBatch(
        AdapterInterface $db,
        string $table,
        string $id,
        string $origin,
        int $cutoff,
        int $now,
        ?array $stores
    ): int {
        $table = $this->table($table);
        $expired = '(' . $db->quoteInto('expires_at <= ?', $now)
            . ' OR ' . $db->quoteInto($origin . ' < ?', $cutoff) . ')';
        $select = $db->select()->from($table, [$id])->where($expired)->order('expires_at ASC')->limit(500);
        if ($stores !== null) {
            $select->where('store_id IN (?)', $stores);
        }
        $ids = $db->fetchCol($select);
        return $ids === [] ? 0 : $db->delete($table, [$id . ' IN (?)' => $ids, $expired]);
    }

    private function evidence(AdapterInterface $db, array $attemptIds, int $cutoff, int $now): array
    {
        if ($attemptIds === []) {
            return [];
        }

        $select = $this->latestLink($this->receiptSelect($db, $cutoff, $now, [
            'provider', 'status', 'observed_at' => new Zend_Db_Expr('MIN(r.observed_at)'),
            'sequence' => new Zend_Db_Expr('MIN(r.receipt_id)'),
        ]))->columns(['attempt_id'], 'sl')->where('sl.attempt_id IN (?)', $attemptIds)
            ->group(['sl.attempt_id', 'r.provider', 'r.status'])->order(['observed_at ASC', 'sequence ASC']);
        $result = [];
        foreach ($db->fetchAll($select) as $receipt) {
            $result[(int) $receipt['attempt_id']][] = $receipt;
        }
        return $result;
    }

    private function unlinkedReceipts(AdapterInterface $db, array $stores, int $cutoff, int $now): array
    {
        $select = $this->receiptSelect($db, $cutoff, $now, ['store_id', 'provider', 'status', 'observed_at'])
            ->joinLeft(['s' => $this->table(EmailStudio::LINK)],
                's.store_id = r.store_id AND s.studio_delivery_id = r.studio_delivery_id', [])
            ->where('r.store_id IN (?)', $stores)->where('s.attempt_id IS NULL')
            ->order('r.receipt_id DESC')->limit(10);
        return $db->fetchAll($select);
    }

    /**
     * A receipt applies to the submission. A standby attempt can follow a primary connection failure.
     */
    private function latestLink(\Magento\Framework\DB\Select $select): \Magento\Framework\DB\Select
    {
        return $select->joinInner(['sl' => $this->table(EmailStudio::LINK)],
            'sl.store_id = r.store_id AND sl.studio_delivery_id = r.studio_delivery_id', [])
            ->joinLeft(['newer' => $this->table(EmailStudio::LINK)],
                'newer.store_id = sl.store_id AND newer.studio_delivery_id = sl.studio_delivery_id'
                    . ' AND newer.attempt_id > sl.attempt_id', [])
            ->where('newer.attempt_id IS NULL');
    }

    private function receiptSelect(AdapterInterface $db, int $cutoff, int $now, array $columns): \Magento\Framework\DB\Select
    {
        return $db->select()->from(['r' => $this->table(EmailStudio::RECEIPT)], $columns)
            ->where('r.related_at >= ?', $cutoff)->where('r.expires_at > ?', $now);
    }

    private function table(string $table): string
    {
        return $this->resource->getTableName($table);
    }
}
