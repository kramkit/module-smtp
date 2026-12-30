<?php
declare(strict_types=1);

use KramKit\Smtp\Model\Outbox\Clock;
use KramKit\Smtp\Model\Outbox\DispatcherInterface;
use KramKit\Smtp\Model\Outbox\EventKind;
use KramKit\Smtp\Model\Outbox\Queue;
use KramKit\Smtp\Model\Outbox\RecipientProof;
use KramKit\Smtp\Model\Outbox\Settings;
use KramKit\Smtp\Model\Outbox\Worker;
use KramKit\Smtp\Model\Smtp\Result;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Encryption\KeyValidator;
use Magento\Framework\Math\Random;
use Magento\Framework\Model\ResourceModel\Type\Db\ConnectionFactory;
use Psr\Log\NullLogger;

[$script, $root, $socket, $schema] = array_pad($argv, 4, null);
if (!$root || !is_file($root . '/app/bootstrap.php') || !preg_match('/^queue_proof(?:_[a-z0-9]+)?$/D', $schema ?? '')
    || !str_starts_with($socket ?? '', '/tmp/') || @filetype($socket) !== 'socket' || !function_exists('pcntl_fork')
) {
    fwrite(STDERR, "Usage: php outbox-stress.php DISPOSABLE_MAGENTO_ROOT /tmp/PRIVATE_MYSQL_SOCKET queue_proof\n");
    exit(2);
}

require $root . '/app/bootstrap.php';
$loader = require $root . '/vendor/autoload.php';
$loader->addPsr4('KramKit\\Smtp\\', dirname(__DIR__, 2));
$manager = Bootstrap::create(BP, [])->getObjectManager();
$adapterFactory = $manager->get(ConnectionFactory::class);

final class ProofResources extends ResourceConnection
{
    public function __construct(private readonly AdapterInterface $adapter)
    {
    }

    public function getConnection($resourceName = self::DEFAULT_CONNECTION): AdapterInterface
    {
        return $this->adapter;
    }

    public function getTableName($modelEntity, $connectionName = self::DEFAULT_CONNECTION): string
    {
        return (string) $modelEntity;
    }
}

final class ProofClock extends Clock
{
    public function __construct(public int $time)
    {
    }

    public function now(): int
    {
        return $this->time;
    }
}

final class ProofSettings extends Settings
{
    public function __construct()
    {
    }

    public function live(): bool
    {
        return true;
    }
}

function adapter(ConnectionFactory $factory, string $socket, string $schema): AdapterInterface
{
    return $factory->create([
        'host' => $socket, 'dbname' => $schema, 'username' => 'root', 'password' => '',
        'model' => 'mysql4', 'engine' => 'innodb', 'active' => '1',
    ]);
}

function proof(): RecipientProof
{
    $deployment = new class extends DeploymentConfig {
        public function __construct()
        {
        }

        public function get($key = null, $defaultValue = null)
        {
            return $key === 'crypt/key' ? str_repeat('Q', 32) : $defaultValue;
        }
    };
    return new RecipientProof(new Encryptor(new Random(), $deployment, new KeyValidator()));
}

function expect(bool $condition, string $check): void
{
    if (!$condition) {
        throw new RuntimeException($check);
    }
}

/** The fake receiver deliberately accepts duplicate rows so assertions can detect them. */
final class ProofDispatcher implements DispatcherInterface
{
    public function __construct(
        private readonly AdapterInterface $db,
        private readonly Queue $queue,
        private readonly RecipientProof $proof
    ) {
    }

    public function dispatch(array $event): ?string
    {
        $source = $this->db->fetchRow(
            $this->db->select()->from('sales_order')->where('entity_id = ?', (int) $event['sales_id'])
        );
        if ((int) $source['store_id'] !== (int) $event['store_id']) {
            return 'sales_scope_changed';
        }
        $id = (int) $event['event_id'];
        $ref = $event['lease_token'];
        $signed = $this->proof->sign(
            EventKind::Order,
            (int) $event['sales_id'],
            (int) $event['order_id'],
            (int) $event['store_id'],
            $source['recipient']
        );
        if (!hash_equals($event['recipient_proof'], $signed)) {
            return 'recipient_changed';
        }

        $provider = hash('sha256', $source['endpoint']);
        if (!$this->queue->beforeRelay($id, $ref, 'primary', $provider, (int) $source['provider_limit'])) {
            return null;
        }
        $result = match (true) {
            $source['scenario'] === 'lost_ack' => new Result('uncertain', 'confirmation'),
            $source['scenario'] === '550' => new Result('rejected', 'recipient', 550),
            $source['scenario'] === 'outage', $source['scenario'] === 'long_outage'
                => new Result('connection_failed', 'connection'),
            $source['scenario'] === '421' && (int) $event['failures'] === 0
                => new Result('temporary_failure', 'connection', 421),
            $source['scenario'] === '451' && (int) $event['failures'] === 0
                => new Result('temporary_failure', 'recipient', 451),
            default => new Result('accepted', 'confirmation', 250),
        };
        if (in_array($result->status, ['accepted', 'uncertain'], true)) {
            $this->accept($event, $source);
        }
        expect($this->queue->afterRelay($id, $ref, 'primary', $provider, $result), 'Current lease can record its outcome');
        return null;
    }

    public function accept(array $event, array $source): void
    {
        $this->db->insert('proof_receipt', [
            'event_id' => $event['event_id'], 'store_id' => $source['store_id'],
            'recipient' => $source['recipient'], 'revision' => $source['revision'],
        ]);
    }
}

function rivals(ConnectionFactory $factory, string $socket, string $schema, int $now): void
{
    $children = [];
    for ($index = 0; $index < 4; ++$index) {
        $pid = pcntl_fork();
        expect($pid >= 0, 'Worker process started');
        if ($pid === 0) {
            try {
                $db = adapter($factory, $socket, $schema);
                $queue = new Queue(new ProofResources($db), new ProofClock($now));
                $worker = new Worker($queue, new ProofDispatcher($db, $queue, proof()), new ProofSettings(), new NullLogger());
                while ($worker->run(80) > 0) {
                }
                exit(0);
            } catch (Throwable $error) {
                fwrite(STDERR, $error->getMessage() . "\n");
                exit(1);
            }
        }
        $children[] = $pid;
    }

    $ok = true;
    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
        $ok = $ok && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0;
    }
    expect($ok, 'All rival workers completed normally');
}

function stateOf(AdapterInterface $db, int $id): string
{
    return (string) $db->fetchOne(
        $db->select()->from(Queue::EVENT_TABLE, 'state')->where('sales_id = ?', $id)
    );
}

function capture(AdapterInterface $db, Queue $queue, int $index, int $now, string $scenario, ?string $provider = null): void
{
    $store = $index % 2 + 1;
    $address = 'shopper-' . $index . '@store-' . $store . '.example.test';
    $db->insert('sales_order', [
        'entity_id' => $index, 'store_id' => $store, 'recipient' => $address,
        'created_at' => gmdate('Y-m-d H:i:s', $now), 'scenario' => $scenario,
        'endpoint' => $provider ?? 'relay-' . ($index % 73),
    ]);
    $signature = proof()->sign(EventKind::Order, $index, $index, $store, $address);
    expect($queue->capture(EventKind::Order, $index, $index, $store, $signature), 'Fresh event acquired');
    expect($queue->capture(EventKind::Order, $index, $index, $store, $signature), 'Repeated event reused ownership');
}

/** Use the actual module schema and add two isolated fixture tables. */
function fixtureSchema(string $file): array
{
    $xml = simplexml_load_file($file);
    $queries = [];
    foreach ($xml->table as $table) {
        $name = (string) $table['name'];
        if (!in_array($name, [Queue::EVENT_TABLE, Queue::ATTEMPT_TABLE, Queue::CONTROL_TABLE, Queue::PROVIDER_TABLE], true)) {
            continue;
        }
        $parts = [];
        $ns = 'http://www.w3.org/2001/XMLSchema-instance';
        foreach ($table->column as $column) {
            $type = match ((string) $column->attributes($ns)['type']) {
                'varchar' => 'VARCHAR(' . (int) $column['length'] . ')',
                'smallint' => 'SMALLINT',
                'int' => 'INT',
                'bigint' => 'BIGINT',
            };
            $parts[] = $column['name'] . ' ' . $type
                . ((string) $column['unsigned'] === 'true' ? ' UNSIGNED' : '')
                . ((string) $column['nullable'] === 'true' ? ' NULL' : ' NOT NULL')
                . (isset($column['default']) ? ' DEFAULT ' . (int) $column['default'] : '')
                . ((string) $column['identity'] === 'true' ? ' AUTO_INCREMENT' : '');
        }
        foreach ([$table->constraint, $table->index] as $keys) {
            foreach ($keys as $key) {
                $keyType = (string) $key->attributes($ns)['type'];
                $columns = [];
                foreach ($key->column as $column) {
                    $columns[] = (string) $column['name'];
                }
                $ref = (string) $key['referenceId'];
                $parts[] = match ($keyType) {
                    'primary' => 'PRIMARY KEY (' . implode(', ', $columns) . ')',
                    'unique' => 'UNIQUE KEY ' . $ref . ' (' . implode(', ', $columns) . ')',
                    'foreign' => 'CONSTRAINT ' . $ref . ' FOREIGN KEY (' . $key['column'] . ') REFERENCES '
                        . $key['referenceTable'] . ' (' . $key['referenceColumn'] . ') ON DELETE CASCADE',
                    default => 'KEY ' . $ref . ' (' . implode(', ', $columns) . ')',
                };
            }
        }
        $queries[$name] = "CREATE TABLE $name (" . implode(', ', $parts) . ') ENGINE=InnoDB';
    }
    expect(count($queries) === 4, 'Four production outbox tables');
    return $queries;
}

function controlCases(AdapterInterface $db, Queue $queue, ProofClock $clock, Worker $worker, ProofDispatcher $dispatcher): void
{
    capture($db, $queue, 1, $clock->now(), 'normal', 'stale-render');
    $lease = $queue->claim();
    expect($lease && (int) $lease['sales_id'] === 1, 'Interrupted renderer held a lease');
    $clock->time += 601;
    $queue->maintain();
    expect(!$queue->beforeRelay((int) $lease['event_id'], $lease['lease_token'], 'primary', hash('sha256', 'old'), 100),
        'Expired renderer was fenced before SMTP');

    capture($db, $queue, 2, $clock->now(), 'normal', 'lost-worker');
    $handoff = $queue->claim();
    expect($handoff && (int) $handoff['sales_id'] === 2, 'Claimed interrupted relay');
    expect($queue->beforeRelay((int) $handoff['event_id'], $handoff['lease_token'], 'primary', hash('sha256', 'lost'), 100),
        'Relay intent committed before simulated process interruption');
    $dispatcher->accept($handoff, ['store_id' => 1, 'recipient' => 'shopper-2@store-1.example.test', 'revision' => 1]);
    $clock->time += 601;
    $queue->maintain();
    expect(stateOf($db, 2) === 'uncertain', 'Interrupted relay isolated for review');
    expect(!$queue->review((int) $handoff['event_id'], 'cancel'), 'Uncertain event cannot be cancelled without reconciliation');

    $accepted = $queue->claim();
    expect($accepted && (int) $accepted['sales_id'] === 1, 'Expired renderer was claimed by a fresh worker');
    $dispatcher->dispatch($accepted);
    // Stop before Worker::complete and without any native Magento flag write.
    expect(stateOf($db, 1) === 'accepted' && (int) $db->fetchOne('SELECT email_sent FROM sales_order WHERE entity_id=1') === 1,
        'Accepted delivery and its native email flag survived an immediate worker stop');

    capture($db, $queue, 3, $clock->now(), 'normal');
    $db->update('sales_order', ['store_id' => 1], ['entity_id = ?' => 3]);
    capture($db, $queue, 4, $clock->now(), 'normal');
    $db->update('sales_order', ['recipient' => 'different@store-1.example.test'], ['entity_id = ?' => 4]);
    capture($db, $queue, 5, $clock->now(), 'long_outage', 'long-outage');
    $queue->setMode('paused');
    expect($worker->run() === 0, 'Paused worker cannot claim events');
    $queue->setMode('draining');
    expect($worker->run() === 3, 'Draining processed existing events');
    expect(stateOf($db, 3) === 'dead' && stateOf($db, 4) === 'dead', 'Changed store and recipient blocked');
    expect(stateOf($db, 5) === 'pending', 'Long outage recorded known failure before backoff');
    $clock->time += 86401;
    $queue->maintain();
    expect(stateOf($db, 5) === 'expired', 'Long outage expired without another attempt');

    $queue->setMode('running');
    for ($id = 6; $id <= 11; ++$id) {
        capture($db, $queue, $id, $clock->now(), $id === 11 ? 'normal' : 'outage', 'circuit-test');
    }
    $worker->run();
    expect(stateOf($db, 11) === 'pending', 'Connection outage opened circuit before the next handoff');
    expect(count($queue->attempts(11)) === 0, 'Open circuit does not hand off');
    $db->update('sales_order', ['scenario' => 'normal', 'revision' => 2], ['endpoint = ?' => 'circuit-test']);
    $clock->time += 360;
    $worker->run();
    expect(stateOf($db, 11) === 'accepted', 'Current route resumed after outage and simulated credential rotation');
    expect((int) $db->fetchOne('SELECT COUNT(*) FROM proof_receipt WHERE revision = 2') === 6,
        'All resumed events used the rotated fixture');

    capture($db, $queue, 12, $clock->now(), 'normal', 'quota-test');
    capture($db, $queue, 13, $clock->now(), 'normal', 'quota-test');
    $db->update('sales_order', ['provider_limit' => 1], ['endpoint = ?' => 'quota-test']);
    $worker->run();
    expect(stateOf($db, 12) === 'accepted' && stateOf($db, 13) === 'pending', 'Quota shared across both stores');
    $clock->time += 75;
    $worker->run();
    expect(stateOf($db, 13) === 'accepted', 'Next quota window resumed pending submission');
}

$dsn = 'mysql:unix_socket=' . $socket . ';dbname=' . $schema;
$raw = new PDO($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($raw->query('SHOW TABLES')->fetch()) {
    fwrite(STDERR, "The proof database must be empty.\n");
    exit(2);
}

$created = [];
try {
    foreach (fixtureSchema(dirname(__DIR__, 2) . '/etc/db_schema.xml') + [
        'sales_order' => 'CREATE TABLE sales_order (
            entity_id INT PRIMARY KEY, store_id SMALLINT NOT NULL, send_email SMALLINT NULL,
            email_sent SMALLINT NULL, created_at DATETIME NOT NULL, recipient VARCHAR(100) NOT NULL,
            scenario VARCHAR(16) NOT NULL, endpoint VARCHAR(80) NOT NULL,
            provider_limit INT NOT NULL DEFAULT 10000, revision INT NOT NULL DEFAULT 1
        ) ENGINE=InnoDB',
        'proof_receipt' => 'CREATE TABLE proof_receipt (
            event_id BIGINT NOT NULL, store_id SMALLINT NOT NULL, recipient VARCHAR(100) NOT NULL,
            revision INT NOT NULL
        ) ENGINE=InnoDB',
    ] as $table => $sql) {
        $raw->exec($sql);
        $created[] = $table;
    }

    $clock = new ProofClock(time());
    $db = adapter($adapterFactory, $socket, $schema);
    $queue = new Queue(new ProofResources($db), $clock);
    $dispatcher = new ProofDispatcher($db, $queue, proof());
    $worker = new Worker($queue, $dispatcher, new ProofSettings(), new NullLogger());
    controlCases($db, $queue, $clock, $worker, $dispatcher);

    for ($id = 14; $id <= 10000; ++$id) {
        $scenario = match (true) {
            $id % 97 === 0 => 'lost_ack',
            $id % 79 === 0 => '550',
            $id % 59 === 0 => '421',
            $id % 53 === 0 => '451',
            default => 'normal',
        };
        capture($db, $queue, $id, $clock->now(), $scenario);
    }
    unset($worker, $dispatcher, $queue, $db);
    $raw = null;

    rivals($adapterFactory, $socket, $schema, $clock->now());
    $clock->time += 700;
    rivals($adapterFactory, $socket, $schema, $clock->now());
    $db = adapter($adapterFactory, $socket, $schema);
    $queue = new Queue(new ProofResources($db), $clock);
    $counts = array_map('intval', $queue->counts());

    expect(array_sum($counts) === 10000, 'Every event retained one explainable state');
    expect(!array_intersect(array_keys($counts), ['pending', 'leased', 'handoff']), 'No ambiguous in-process rows remain');
    expect((int) $db->fetchOne('SELECT COUNT(*) FROM (SELECT event_id FROM proof_receipt GROUP BY event_id HAVING COUNT(*) > 1) d') === 0,
        'Zero duplicate provider acceptances');
    expect((int) $db->fetchOne("SELECT COUNT(*) FROM (SELECT e.event_id FROM kramkit_smtp_outbox e JOIN kramkit_smtp_outbox_attempt a ON a.event_id = e.event_id WHERE e.state = 'uncertain' GROUP BY e.event_id HAVING COUNT(*) > 1) d") === 0,
        'Zero automatic replays of uncertain events after queue restarts');
    expect((int) $db->fetchOne('SELECT COUNT(*) FROM proof_receipt r JOIN kramkit_smtp_outbox e ON r.event_id=e.event_id JOIN sales_order s ON e.sales_id=s.entity_id WHERE r.store_id<>e.store_id OR r.recipient<>s.recipient') === 0,
        'Zero submissions to a different store or recipient');
    expect((int) $db->fetchOne('SELECT COUNT(*) FROM kramkit_smtp_outbox_attempt WHERE smtp_code=421') > 0
        && (int) $db->fetchOne('SELECT COUNT(*) FROM kramkit_smtp_outbox_attempt WHERE smtp_code=451') > 0
        && (int) $db->fetchOne('SELECT COUNT(*) FROM kramkit_smtp_outbox_attempt WHERE smtp_code=550') > 0,
        '421, 451, and 550 results recorded');
    expect((int) $db->fetchOne('SELECT COUNT(*) FROM kramkit_smtp_outbox WHERE recipient_proof IS NOT NULL') === 0,
        'Terminal events retained no recipient proof');
    expect((int) $db->fetchOne("SELECT COUNT(*) FROM kramkit_smtp_outbox e JOIN sales_order s ON e.sales_id = s.entity_id WHERE e.state = 'accepted' AND (s.email_sent IS NULL OR s.email_sent <> 1 OR s.send_email <> 0)") === 0,
        'Accepted events atomically stored native email status without returning ownership to Magento cron');
    expect((int) $db->fetchOne("SELECT COUNT(*) FROM kramkit_smtp_outbox WHERE state IN ('dead','uncertain','expired') AND alerted_at IS NULL") === 0,
        'Independent application alert recorded for each review state');
    expect((int) $db->fetchOne("SELECT COUNT(*) FROM kramkit_smtp_outbox e JOIN sales_order s ON e.sales_id = s.entity_id WHERE s.scenario IN ('421','451') AND e.state <> 'accepted'") === 0,
        'All known temporary failures were retried to acceptance');

    echo 'Outbox proof passed with 10,000 events and four competing workers. ' . json_encode($counts) . "\n";
} finally {
    $raw ??= new PDO($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    foreach (array_reverse($created) as $table) {
        $raw->exec('DROP TABLE ' . $table);
    }
}
