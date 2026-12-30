<?php
declare(strict_types=1);

use KramKit\Smtp\Model\History\AdminAccess;
use KramKit\Smtp\Model\History\EmailStudio;
use KramKit\Smtp\Model\History\FilterState;
use KramKit\Smtp\Model\History\Orders;
use KramKit\Smtp\Model\History\Policy;
use KramKit\Smtp\Model\History\RecipientKey;
use KramKit\Smtp\Model\History\Repository;
use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\Backend\Model\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager;
use Magento\Store\Model\StoreManager;
use Psr\Log\NullLogger;

if (PHP_SAPI !== 'cli' || $argc !== 3 || !is_file($argv[1] . '/app/bootstrap.php')
    || !preg_match('/^(?:history_proof|[a-zA-Z0-9_]+_history_test)$/D', $argv[2])) {
    fwrite(STDERR, "Usage: php history-db.php DISPOSABLE_MAGENTO_ROOT DEDICATED_HISTORY_TEST_DB\n");
    exit(2);
}

require $argv[1] . '/app/bootstrap.php';
$module = dirname(__DIR__, 2);
spl_autoload_register(static function (string $class) use ($module): void {
    $prefix = 'KramKit\\Smtp\\';
    if (str_starts_with($class, $prefix)) {
        $file = $module . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
}, true, true);

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();

function checkHistory(bool $condition, string $failure): void
{
    if (!$condition) {
        throw new RuntimeException($failure);
    }
}

checkHistory($db->fetchOne('SELECT DATABASE()') === $argv[2], 'The connection is outside the dedicated history test database.');
$fixtureTables = [
    'kramkit_smtp_attempt', 'kramkit_smtp_attempt_recipient', 'kramkit_smtp_studio_link',
    'kramkit_smtp_studio_receipt', 'kramkit_smtp_history_view', 'kramkit_email_delivery', 'sales_order',
];
foreach ($fixtureTables as $table) {
    checkHistory($db->isTableExists($resource->getTableName($table)), 'Missing fixture table ' . $table);
}

$config = new class implements ScopeConfigInterface {
    public function getValue($path = null, $scopeType = self::SCOPE_TYPE_DEFAULT, $scopeCode = null)
    {
        return match ($path) {
            'kramkit_smtp/history/retention_days', 'kramkit_email_templates/delivery/retention' => '30',
            'kramkit_email_templates/delivery/provider' => 'postmark',
            default => null,
        };
    }

    public function isSetFlag($path, $scopeType = self::SCOPE_TYPE_DEFAULT, $scopeCode = null)
    {
        return in_array($path, [
            'kramkit_smtp/history/enabled', 'kramkit_smtp/history/link_sales', 'kramkit_smtp/history/recipient_lookup',
            'kramkit_email_templates/delivery/enabled',
        ], true);
    }
};
$policy = new Policy($config);
$history = new Repository($resource, $policy);
$encryptor = $om->get(EncryptorInterface::class);
$recipients = new RecipientKey($encryptor);
$studio = new EmailStudio($resource, $config, $encryptor, $policy, new NullLogger());
$stores = new class extends StoreManager {
    public function __construct()
    {
    }

    public function getStores($withDefault = false, $codeKey = false)
    {
        $stores = [];
        foreach ([81 => 'north', 82 => 'south'] as $id => $code) {
            $stores[$id] = new class($id, $code) {
                public function __construct(private readonly int $id, private readonly string $code)
                {
                }

                public function getId(): int
                {
                    return $this->id;
                }

                public function getCode(): string
                {
                    return $this->code;
                }

                public function getName(): string
                {
                    return ucfirst($this->code);
                }
            };
        }
        return $stores;
    }
};
$deployment = new class extends DeploymentConfig {
    public function __construct()
    {
    }

    public function getConfigData($key = null)
    {
        return ['history_admin_stores' => [1 => ['north'], 2 => ['south'], 3 => ['north', 'south'], 4 => ['north']]];
    }
};
$modules = new class extends Manager {
    public function __construct()
    {
    }

    public function isEnabled($moduleName)
    {
        return $moduleName === 'Magento_Sales';
    }
};
$orders = new Orders($resource, $modules);
$now = time();
$fixturePrefix = bin2hex(random_bytes(8));
$orderNumber = 'TEST-' . $fixturePrefix;
$studioRef = bin2hex(random_bytes(32));
$fixtureEmail = 'recipient@example.test';
$otherEmail = 'other@example.test';
$db->beginTransaction();

try {
    $db->insert($resource->getTableName('sales_order'), [
        'store_id' => 81, 'increment_id' => $orderNumber, 'send_email' => 1, 'email_sent' => null,
    ]);
    $orderId = (int) $db->lastInsertId($resource->getTableName('sales_order'));
    $db->insert($resource->getTableName('kramkit_email_delivery'), [
        'store_id' => 81, 'template_code' => 'sales_email_order_template', 'source' => 'sales_email_order_template',
        'recipient_mask' => 'r***@e***', 'recipient_hash' => $encryptor->hash('kramkit:mail:recipient:' . $fixtureEmail),
        'status' => 'submitted', 'provider' => 'postmark', 'provider_status' => 'delivered',
        'provider_ref' => $encryptor->hash('kramkit:mail:token:' . $studioRef), 'created_at' => $now,
        'expires_at' => $now + 86400,
    ]);
    $source = $resource->getTableName('kramkit_email_delivery');
    $studioId = (int) $db->lastInsertId($source);

    $row = static function (int $i, int $storeId, string $status, string $stage, int $timestamp, ?int $relatedOrder = null)
        use ($fixturePrefix): array {
        return [
            'submission_id' => $fixturePrefix . str_pad(dechex($i), 8, '0', STR_PAD_LEFT),
            'store_id' => $storeId, 'status' => $status, 'stage' => $stage, 'template_class' => 'order',
            'relay_role' => 'primary', 'smtp_code' => $status === 'rejected' ? 550 : null, 'elapsed_ms' => 25,
            'observed_at' => $timestamp, 'expires_at' => $timestamp + 86400, 'order_id' => $relatedOrder,
        ];
    };
    $history->append($row(1, 81, 'accepted', 'confirmation', $now), [$recipients->digest(81, $fixtureEmail)], [$studioId]);
    $history->append($row(2, 81, 'suppressed', 'disabled', $now), [], []);
    $history->append($row(3, 82, 'uncertain', 'confirmation', $now), [$recipients->digest(82, $fixtureEmail)], []);
    $history->append($row(4, 82, 'rejected', 'recipient', $now), [$recipients->digest(82, $otherEmail)], []);
    $history->append($row(5, 81, 'connection_failed', 'connection', $now - 172800), [], []);
    $history->append($row(6, 82, 'connection_failed', 'connection', $now - 172800), [], []);

    $failed = $row(7, 81, 'accepted', 'confirmation', $now);
    $duplicate = $recipients->digest(81, $fixtureEmail);
    try {
        $history->append($failed, [$duplicate, $duplicate], []);
        throw new RuntimeException('Expected atomic observation insertion to reject a duplicate recipient digest.');
    } catch (\Magento\Framework\DB\Adapter\DuplicateException) {
        checkHistory($db->getTransactionLevel() === 1, 'SMTP history disturbed the enclosing Magento transaction.');
        checkHistory($history->listing([81], ['submission_id' => $failed['submission_id']], null, false)['rows'] === [],
            'A failed history write left a partial observation.');
    }

    $studio->observeReceipt($studioRef, $otherEmail, 'delivered', 'postmark');
    $studio->observeReceipt($studioRef, $fixtureEmail, 'delivered', 'postmark');
    $studio->observeReceipt($studioRef, $fixtureEmail, 'delivered', 'postmark');
    $db->update($source, ['provider_status' => 'bounced'], ['delivery_id = ?' => $studioId]);
    $studio->observeReceipt($studioRef, $fixtureEmail, 'bounced', 'postmark');
    $studio->observeReceipt($studioRef, $fixtureEmail, 'bounced', 'postmark');
    $studio->observeReceipt($studioRef, $fixtureEmail, 'delivered', 'postmark');

    $profiles = [
        ['North support', 1, ['history'], [81], ['accepted', 'suppressed']],
        ['South sales support', 2, ['history', 'sales'], [82], ['rejected', 'uncertain']],
        ['Cross-store privacy', 3, ['history', 'export', 'retention'], [81, 82], ['accepted', 'rejected', 'suppressed', 'uncertain']],
        ['North sales support', 4, ['history', 'sales'], [81], ['accepted', 'suppressed']],
        ['Unmapped supervisor', 5, ['history', 'sales', 'export', 'retention'], [], []],
    ];
    $started = hrtime(true);
    foreach ($profiles as [$name, $roleId, $grants, $allowed, $statuses]) {
        $start = hrtime(true);
        $auth = new class($roleId) extends AuthSession {
            public function __construct(private readonly int $roleId)
            {
            }

            public function getUser(): object
            {
                return new class($this->roleId) {
                    public function __construct(private readonly int $id)
                    {
                    }

                    public function getId(): int
                    {
                        return $this->id;
                    }

                    public function getRole(): object
                    {
                        return $this;
                    }
                };
            }
        };
        $authorization = new class($grants) implements AuthorizationInterface {
            public function __construct(private readonly array $grants)
            {
            }

            public function isAllowed($resource, $privilege = null)
            {
                $grant = match ($resource) {
                    'Magento_Sales::sales_order', 'Magento_Sales::actions_view' => 'sales',
                    default => substr(strrchr($resource, ':') ?: '', 1),
                };
                return in_array($grant, $this->grants, true);
            }
        };
        $access = new AdminAccess($auth, $deployment, $authorization, $stores, $modules);
        $session = new class extends Session {
            private array $values = [];

            public function __construct()
            {
            }

            public function setData($key, $value = null): void
            {
                $this->values[$key] = $value;
            }

            public function getData($key = '', $clear = false)
            {
                return $this->values[$key] ?? null;
            }
        };
        $filters = new FilterState($session, $access, $policy, $recipients, $orders, $history);
        $state = $filters->current();
        checkHistory(array_keys($state['stores']) === $allowed, $name . ' has incorrect store access.');
        $listing = $history->listing(array_keys($state['stores']), $state['filters'], null, $access->seesOrders());
        $observed = array_column($listing['rows'], 'status');
        sort($observed);
        checkHistory($observed === $statuses, $name . ' received incorrect transport evidence.');
        checkHistory($access->may('export') === in_array('export', $grants, true), $name . ' has incorrect export permissions.');
        checkHistory($access->may('retention') === in_array('retention', $grants, true), $name . ' has incorrect retention permissions.');

        foreach ($listing['rows'] as $attempt) {
            if ($attempt['status'] === 'accepted') {
                $callbacks = array_column($attempt['receipts'], 'status');
                sort($callbacks);
                checkHistory($callbacks === ['bounced', 'delivered'], $name . ' has missing or repeated provider evidence.');
            }
            $exposed = json_encode($attempt, JSON_THROW_ON_ERROR);
            checkHistory(!str_contains($exposed, $fixtureEmail) && !str_contains($exposed, $studioRef), 'Private evidence leaked.');
        }

        $orderAllowed = in_array(81, $allowed, true) && in_array('sales', $grants, true);
        try {
            $filters->apply(['store_id' => '81', 'order_number' => $orderNumber]);
            checkHistory($orderAllowed, $name . ' accessed an order outside its role.');
            $current = $filters->current();
            checkHistory((int) $current['order']['send_email'] === 1 && $current['order']['email_sent'] === null,
                $name . ' could not inspect the pending order state.');
            checkHistory($history->listing($allowed, $current['filters'], null, true)['rows'] === [],
                $name . ' expected an order with no observed transport attempt.');
        } catch (LocalizedException $error) {
            checkHistory(!$orderAllowed, $name . ' could not access a permitted order.');
        }

        if ($allowed !== []) {
            $storeId = $allowed[0];
            $filters->apply(['store_id' => (string) $storeId, 'recipient' => $fixtureEmail]);
            $current = $filters->current();
            $matches = $history->listing($allowed, $current['filters'], null, false)['rows'];
            checkHistory(count($matches) === 1 && (int) $matches[0]['store_id'] === $storeId,
                $name . ' did not get an exact scoped recipient match.');
            $filters->saveView('Exact fixture');
            $filters->loadView('Exact fixture');
            checkHistory(!isset($filters->current()['filters']['recipient_key']), $name . ' saved the recipient filter.');
        }
        if (count($allowed) < 2) {
            $forbidden = in_array(81, $allowed, true) ? 82 : 81;
            try {
                $filters->apply(['store_id' => (string) $forbidden]);
                throw new RuntimeException($name . ' could select a forbidden store.');
            } catch (LocalizedException) {
                // Passing a store ID directly still goes through role-based authorization.
            }
        }
        printf("%s: passed in %.2f ms (machine execution)\n", $name, (hrtime(true) - $start) / 1e6);
    }

    $bounced = $history->listing([81], ['status' => 'bounced'], null, false);
    checkHistory(count($bounced['rows']) === 1 && $bounced['rows'][0]['status'] === 'accepted',
        'The provider bounce filter lost the original SMTP acknowledgement.');
    $standby = $row(1, 81, 'accepted', 'confirmation', $now);
    $standby['relay_role'] = 'standby';
    $history->append($standby, [], [$studioId]);
    $chain = $history->listing([81], ['submission_id' => $standby['submission_id']], null, false);
    checkHistory(count($chain['rows']) === 2 && $chain['rows'][0]['relay_role'] === 'standby'
        && count($chain['rows'][0]['receipts']) === 2 && $chain['rows'][1]['receipts'] === []
        && $chain['rows'][1]['studio_linked'], 'Receipts should appear on the latest attempt while preserving the previous attempt.');

    $unlinkedRef = bin2hex(random_bytes(32));
    $db->insert($source, [
        'store_id' => 82, 'template_code' => 'sales_email_order_template', 'source' => 'sales_email_order_template',
        'recipient_mask' => 'o***@e***', 'recipient_hash' => $encryptor->hash('kramkit:mail:recipient:' . $otherEmail),
        'status' => 'submitted', 'provider' => 'postmark', 'provider_status' => 'bounced',
        'provider_ref' => $encryptor->hash('kramkit:mail:token:' . $unlinkedRef), 'created_at' => $now,
        'expires_at' => $now + 86400,
    ]);
    $studio->observeReceipt($unlinkedRef, $otherEmail, 'bounced', 'postmark');
    checkHistory($history->listing([81], [], null, false)['unlinked'] === []
        && count($history->listing([82], [], null, false)['unlinked']) === 1,
        'An unlinked receipt should be visible only in its originating store view.');

    $purged = $history->purge([81]);
    checkHistory($purged['attempts'] === 1, 'Scoped purge failed to bound cleanup to expired North observations.');
    $remaining = (int) $db->fetchOne($db->select()->from($resource->getTableName('kramkit_smtp_attempt'), ['COUNT(*)'])
        ->where('submission_id = ?', $row(6, 82, 'connection_failed', 'connection', $now)['submission_id']));
    checkHistory($remaining === 1, 'Scoped purge modified another store.');
    for ($i = 10; $i < 37; $i++) {
        $history->append($row($i, 81, 'accepted', 'confirmation', $now), [], []);
    }
    $page = $history->listing([81], [], null, false);
    $older = $history->listing([81], [], $page['next'], false);
    checkHistory(count($page['rows']) === 25 && $page['next'] !== null && count($older['rows']) === 5,
        'Cursor paging did not return each observation exactly once.');
    printf("Five synthetic role profiles, provider evidence, privacy, expiry, and pagination passed in %.2f ms.\n",
        (hrtime(true) - $started) / 1e6);
} finally {
    $db->rollBack();
}
