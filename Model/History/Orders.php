<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\History;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager;

class Orders
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Manager $modules
    ) {
    }

    public function lookup(int $store, string $number): ?array
    {
        if (!$this->modules->isEnabled('Magento_Sales')) {
            return null;
        }

        $db = $this->resource->getConnection('sales');
        $row = $db->fetchRow($db->select()->from($this->resource->getTableName('sales_order'), [
            'entity_id', 'store_id', 'increment_id', 'send_email', 'email_sent',
        ])->where('store_id = ?', $store)->where('increment_id = ?', $number)->limit(1));
        return $row ?: null;
    }

    /** Only called after authorization and an exact store and order match. */
    public function outbox(int $store, int $order, int $retention): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchAll($db->select()
            ->from($this->resource->getTableName('kramkit_smtp_outbox'), ['kind', 'state', 'updated_at'])
            ->where('store_id = ?', $store)
            ->where('order_id = ?', $order)
            ->where('updated_at > ?', time() - $retention)
            ->order('event_id DESC')->limit(20));
    }

    public function names(array $references, array $allowedStores): array
    {
        if ($references === [] || $allowedStores === [] || !$this->modules->isEnabled('Magento_Sales')) {
            return [];
        }

        $db = $this->resource->getConnection('sales');
        $rows = $db->fetchAll($db->select()->from($this->resource->getTableName('sales_order'), [
            'entity_id', 'store_id', 'increment_id',
        ])->where('store_id IN (?)', $allowedStores)->where('entity_id IN (?)', array_keys($references)));
        $result = [];
        foreach ($rows as $row) {
            $id = (int) $row['entity_id'];
            if ($references[$id] === (int) $row['store_id']) {
                $result[$id] = (string) $row['increment_id'];
            }
        }
        return $result;
    }
}
