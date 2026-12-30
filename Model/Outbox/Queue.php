<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Outbox;

use KramKit\Smtp\Model\Smtp\Result;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

class Queue
{
    public const EVENT_TABLE = 'kramkit_smtp_outbox';
    public const ATTEMPT_TABLE = 'kramkit_smtp_outbox_attempt';
    public const CONTROL_TABLE = 'kramkit_smtp_outbox_control';
    public const PROVIDER_TABLE = 'kramkit_smtp_outbox_provider';
    public const MODES = ['running', 'paused', 'draining', 'off'];
    private const LEASE = 600;
    private const EXPIRY = 86400;
    private const MAX_FAILURES = 8;

    public function __construct(private readonly ResourceConnection $resources, private readonly Clock $clock)
    {
    }

    public function sharesSalesConnection(): bool
    {
        return $this->db() === $this->resources->getConnection('sales');
    }

    public function owned(EventKind $kind, int $salesId, bool $lock = false): bool
    {
        $db = $this->db();
        return (bool) $db->fetchOne(
            $db->select()->from($this->table(self::EVENT_TABLE), 'event_id')
                ->where('kind = ?', $kind->value)->where('sales_id = ?', $salesId)->forUpdate($lock)
        );
    }

    public function capture(EventKind $kind, int $salesId, int $orderId, int $store, string $proof): bool
    {
        return $this->atomic(function (AdapterInterface $db) use ($kind, $salesId, $orderId, $store, $proof): bool {
            if (!in_array($this->lockedMode($db), ['running', 'paused'], true)) {
                return $this->owned($kind, $salesId);
            }

            $salesTable = $this->resources->getTableName($kind->table());
            $columns = ['store_id', 'send_email', 'email_sent', 'created_at'];
            if ($kind !== EventKind::Order) {
                $columns[] = 'order_id';
            }
            $sales = $db->fetchRow(
                $db->select()->from($salesTable, $columns)->where('entity_id = ?', $salesId)->forUpdate()
            );
            if ($this->owned($kind, $salesId, true)) {
                return true;
            }
            $now = $this->clock->now();
            if (!$sales || (int) $sales['store_id'] !== $store || $sales['send_email'] !== null
                || $sales['email_sent'] !== null || strtotime($sales['created_at'] . ' UTC') < $now - 900
                || (int) ($sales['order_id'] ?? $salesId) !== $orderId
            ) {
                return false;
            }

            $db->insert($this->table(self::EVENT_TABLE), [
                'kind' => $kind->value, 'sales_id' => $salesId, 'order_id' => $orderId, 'store_id' => $store,
                'recipient_proof' => $proof, 'state' => 'pending', 'reason' => 'queued',
                'available_at' => $now, 'expires_at' => $now + self::EXPIRY, 'updated_at' => $now,
            ]);
            $db->update($salesTable, ['send_email' => 0], ['entity_id = ?' => $salesId]);
            return true;
        }, true);
    }

    public function nativeAllowed(EventKind $kind, int $salesId): bool
    {
        return $this->atomic(function (AdapterInterface $db) use ($kind, $salesId): bool {
            $salesTable = $this->resources->getTableName($kind->table());
            $db->fetchOne($db->select()->from($salesTable, 'entity_id')->where('entity_id = ?', $salesId)->forUpdate());
            if ($this->owned($kind, $salesId, true)) {
                return false;
            }
            // Reserve the source for Magento before a native synchronous submission.
            $db->update($salesTable, ['send_email' => 0], [
                'entity_id = ?' => $salesId, 'send_email IS NULL', 'email_sent IS NULL',
            ]);
            return true;
        }, true);
    }

    public function claim(): ?array
    {
        $db = $this->db();
        if (!in_array($this->mode(), ['running', 'draining'], true)) {
            return null;
        }

        $table = $this->table(self::EVENT_TABLE);
        $now = $this->clock->now();
        $candidates = $db->fetchCol(
            $db->select()->from($table, 'event_id')->where('state = ?', 'pending')
                ->where('available_at <= ?', $now)->where('expires_at > ?', $now)
                ->order(['available_at ASC', 'event_id ASC'])->limit(32)
        );
        foreach ($candidates as $id) {
            $token = bin2hex(random_bytes(20));
            if ($db->update($table, [
                'state' => 'leased', 'lease_token' => $token, 'lease_until' => $now + self::LEASE,
                'reason' => 'rendering', 'updated_at' => $now,
            ], ['event_id = ?' => $id, 'state = ?' => 'pending', 'available_at <= ?' => $now,
                'expires_at > ?' => $now])
            ) {
                return $db->fetchRow(
                    $db->select()->from($table)->where('event_id = ?', $id)
                        ->where('lease_token = ?', $token)->where('state = ?', 'leased')
                ) ?: null;
            }
        }
        return null;
    }

    public function beforeRelay(int $eventId, string $token, string $role, string $provider, int $limit): bool
    {
        return $this->atomic(function (AdapterInterface $db) use ($eventId, $token, $role, $provider, $limit): bool {
            $mode = $this->lockedMode($db);
            $event = $this->lockEvent($db, $eventId, $token, 'leased');
            $now = $this->clock->now();
            if (!$event || (int) $event['lease_until'] <= $now) {
                return false;
            }
            if ((int) $event['expires_at'] <= $now) {
                $this->state($db, $eventId, 'expired', 'render_expired');
                return false;
            }
            if (!in_array($mode, ['running', 'draining'], true)) {
                $this->state($db, $eventId, 'pending', 'operator_paused', $now + 10);
                return false;
            }

            $providerTable = $this->table(self::PROVIDER_TABLE);
            $db->insertOnDuplicate($providerTable, ['provider_key' => $provider], ['provider_key']);
            $quota = $db->fetchRow(
                $db->select()->from($providerTable)->where('provider_key = ?', $provider)->forUpdate()
            );
            $window = intdiv($now, 60) * 60;
            $used = (int) $quota['window_start'] === $window ? (int) $quota['used'] : 0;
            if ((int) $quota['open_until'] > $now) {
                $this->defer($db, $event, 'circuit_open', (int) $quota['open_until']);
                return false;
            }
            if ($used >= $limit) {
                $this->defer($db, $event, 'provider_quota', $window + 60);
                return false;
            }

            $probe = (int) $quota['open_until'] > 0;
            $db->update($providerTable, [
                'window_start' => $window, 'used' => $used + 1,
                'open_until' => $probe ? $now + self::LEASE : 0,
            ], ['provider_key = ?' => $provider]);
            $db->insert($this->table(self::ATTEMPT_TABLE), [
                'event_id' => $eventId, 'submission_id' => $token, 'relay_role' => $role,
                'provider_key' => $provider, 'probe' => (int) $probe,
                'status' => 'handoff', 'stage' => 'handoff', 'started_at' => $now,
            ]);
            $db->update($this->table(self::EVENT_TABLE), [
                'state' => 'handoff', 'reason' => 'relay_handoff', 'updated_at' => $now,
                'lease_until' => $now + self::LEASE,
            ], ['event_id = ?' => $eventId]);
            return true;
        });
    }

    public function afterRelay(
        int $eventId,
        string $token,
        string $role,
        string $provider,
        Result $result
    ): bool {
        return $this->atomic(function (AdapterInterface $db) use ($eventId, $token, $role, $provider, $result): bool {
            if ($result->status === 'accepted') {
                $this->lockAcceptanceSource($db, $eventId);
            }
            $event = $this->lockEvent($db, $eventId, $token, 'handoff');
            if (!$event) {
                return false;
            }

            $attemptTable = $this->table(self::ATTEMPT_TABLE);
            $attempt = $db->fetchRow(
                $db->select()->from($attemptTable)->where('event_id = ?', $eventId)
                    ->where('submission_id = ?', $token)->where('relay_role = ?', $role)
                    ->where('provider_key = ?', $provider)->where('status = ?', 'handoff')
            );
            if (!$attempt) {
                return false;
            }

            $now = $this->clock->now();
            $db->update($attemptTable, [
                'status' => $result->status, 'stage' => $result->stage, 'smtp_code' => $result->code,
                'finished_at' => $now,
            ], ['attempt_id = ?' => $attempt['attempt_id']]);
            $this->updateProvider($db, $attempt, $result, $now);

            if ($result->status === 'accepted') {
                $this->state($db, $eventId, 'accepted', 'relay_accepted');
                $this->markSalesAccepted($db, $event);
            } elseif ($result->status === 'uncertain') {
                $this->state($db, $eventId, 'uncertain', 'relay_uncertain');
            } elseif ($role === 'primary' && $result->canUseStandby()) {
                // The primary did not submit an envelope. A configured standby can still be tried.
                $db->update($this->table(self::EVENT_TABLE), [
                    'state' => 'leased', 'reason' => $result->status, 'updated_at' => $now,
                ], ['event_id = ?' => $eventId]);
            } elseif (in_array($result->status, ['connection_failed', 'temporary_failure'], true)) {
                $this->retry($db, $event, $result->status);
            } else {
                $this->state($db, $eventId, 'dead', $result->status);
            }
            return true;
        });
    }

    public function complete(array $lease, ?string $reason): void
    {
        $this->atomic(function (AdapterInterface $db) use ($lease, $reason): void {
            $id = (int) $lease['event_id'];
            $event = $this->lockEvent($db, $id, $lease['lease_token'], 'leased');
            if (!$event) {
                return;
            }
            if (in_array($event['reason'], ['connection_failed', 'temporary_failure'], true)) {
                $this->retry($db, $event, $event['reason']);
                return;
            }
            $this->state($db, $id, 'dead', $reason ?? 'no_relay_handoff');
        });
    }

    public function maintain(int $limit = 100): void
    {
        $db = $this->db();
        $table = $this->table(self::EVENT_TABLE);
        $now = $this->clock->now();
        $stale = $db->fetchCol(
            $db->select()->from($table, 'event_id')->where('state IN (?)', ['leased', 'handoff'])
                ->where('lease_until <= ?', $now)->order('lease_until ASC')->limit($limit)
        );
        foreach ($stale as $id) {
            $this->atomic(function (AdapterInterface $db) use ($id, $now): void {
                $event = $this->lockEvent($db, (int) $id);
                if (!$event || !in_array($event['state'], ['leased', 'handoff'], true)
                    || (int) $event['lease_until'] > $now
                ) {
                    return;
                }
                if ($event['state'] === 'handoff') {
                    $db->update($this->table(self::ATTEMPT_TABLE), [
                        'status' => 'uncertain', 'stage' => 'worker_interrupted', 'finished_at' => $now,
                    ], ['event_id = ?' => $id, 'submission_id = ?' => $event['lease_token'], 'status = ?' => 'handoff']);
                    $this->state($db, (int) $id, 'uncertain', 'worker_interrupted');
                } else {
                    $this->defer($db, $event, 'render_interrupted', $now);
                }
            });
        }

        $expired = $db->fetchCol(
            $db->select()->from($table, 'event_id')->where('state = ?', 'pending')
                ->where('expires_at <= ?', $now)->order('expires_at ASC')->limit($limit)
        );
        if ($expired) {
            $db->update($table, [
                'state' => 'expired', 'reason' => 'render_expired', 'updated_at' => $now, 'recipient_proof' => null,
            ], ['event_id IN (?)' => $expired, 'state = ?' => 'pending', 'expires_at <= ?' => $now]);
        }
        $this->maintainAttempts($db, $now, $limit);
    }

    private function maintainAttempts(AdapterInterface $db, int $now, int $limit): void
    {
        $attempts = $this->table(self::ATTEMPT_TABLE);
        $events = $this->table(self::EVENT_TABLE);
        $end = $now - 30 * 86400;
        $ids = $db->fetchCol(
            $db->select()->from(['a' => $attempts], 'attempt_id')
                ->joinInner(['e' => $events], 'e.event_id = a.event_id', [])
                ->where('a.finished_at < ?', $end)->where('e.state <> ?', 'uncertain')
                ->order('a.finished_at ASC')->limit($limit)
        );
        if ($ids) {
            $db->delete($attempts, ['attempt_id IN (?)' => $ids]);
        }
    }

    public function mode(): string
    {
        $db = $this->db();
        return (string) ($db->fetchOne(
            $db->select()->from($this->table(self::CONTROL_TABLE), 'mode')->where('control_id = ?', 1)
        ) ?: 'running');
    }

    public function setMode(string $mode): void
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new \InvalidArgumentException('Unknown outbox mode.');
        }
        $this->db()->insertOnDuplicate($this->table(self::CONTROL_TABLE), ['control_id' => 1, 'mode' => $mode], ['mode']);
    }

    public function counts(): array
    {
        $db = $this->db();
        return $db->fetchPairs($db->select()->from($this->table(self::EVENT_TABLE), [
            'state', 'total' => new \Zend_Db_Expr('COUNT(*)'),
        ])->group('state')->order('state ASC'));
    }

    public function recent(?string $state = null, int $limit = 25): array
    {
        $db = $this->db();
        $select = $db->select()->from($this->table(self::EVENT_TABLE), [
            'event_id', 'kind', 'store_id', 'state', 'reason', 'failures', 'available_at', 'expires_at', 'updated_at',
        ])->order('event_id DESC')->limit(max(1, min(100, $limit)));
        if ($state !== null) {
            $select->where('state = ?', $state);
        }
        return $db->fetchAll($select);
    }

    public function recentEvent(int $eventId): array
    {
        $db = $this->db();
        return $db->fetchRow($db->select()->from($this->table(self::EVENT_TABLE), [
            'event_id', 'kind', 'store_id', 'state', 'reason', 'failures', 'available_at', 'expires_at', 'updated_at',
        ])->where('event_id = ?', $eventId)) ?: [];
    }

    public function attempts(int $eventId): array
    {
        $db = $this->db();
        return $db->fetchAll(
            $db->select()->from($this->table(self::ATTEMPT_TABLE), [
                'submission_id', 'relay_role', 'status', 'stage', 'smtp_code', 'started_at', 'finished_at',
            ])->where('event_id = ?', $eventId)->order('attempt_id DESC')->limit(20)
        );
    }

    public function review(int $eventId, string $action): bool
    {
        return $this->atomic(function (AdapterInterface $db) use ($eventId, $action): bool {
            if ($action === 'confirm-accepted') {
                $this->lockAcceptanceSource($db, $eventId);
            }
            $event = $this->lockEvent($db, $eventId);
            if (!$event) {
                return false;
            }
            $change = match ($action) {
                'cancel' => in_array($event['state'], ['dead', 'pending'], true)
                    ? ['cancelled', 'operator_cancelled'] : null,
                'confirm-accepted' => $event['state'] === 'uncertain'
                    ? ['accepted', 'provider_confirmed'] : null,
                'confirm-not-accepted' => $event['state'] === 'uncertain'
                    ? ['dead', 'provider_not_accepted'] : null,
                default => null,
            };
            if ($change === null) {
                return false;
            }

            $this->state($db, $eventId, ...$change);
            if ($action === 'confirm-accepted') {
                $this->markSalesAccepted($db, $event);
            }
            return true;
        });
    }

    public function unreportedAlerts(): array
    {
        $db = $this->db();
        return $db->fetchAll(
            $db->select()->from($this->table(self::EVENT_TABLE), ['event_id', 'state', 'reason', 'updated_at'])
                ->where('state IN (?)', ['uncertain', 'dead', 'expired'])->where('alerted_at IS NULL')
                ->order('event_id ASC')->limit(100)
        );
    }

    public function alertReported(array $alert): void
    {
        $this->db()->update($this->table(self::EVENT_TABLE), ['alerted_at' => $this->clock->now()], [
            'event_id = ?' => $alert['event_id'], 'state = ?' => $alert['state'],
            'reason = ?' => $alert['reason'], 'updated_at = ?' => $alert['updated_at'],
        ]);
    }

    private function retry(AdapterInterface $db, array $event, string $reason, int $notBefore = 0): void
    {
        $failures = (int) $event['failures'] + 1;
        $id = (int) $event['event_id'];
        $delay = min(3600, 45 * (2 ** min(7, $failures - 1)));
        $next = max($notBefore, $this->clock->now() + $delay + random_int(0, max(1, intdiv($delay, 4))));

        if ($failures >= self::MAX_FAILURES) {
            $this->state($db, $id, 'dead', 'retry_limit', failures: $failures);
        } elseif ($next >= (int) $event['expires_at']) {
            $this->state($db, $id, 'expired', 'render_expired', failures: $failures);
        } else {
            $this->state($db, $id, 'pending', $reason, $next, $failures);
        }
    }

    private function defer(AdapterInterface $db, array $event, string $reason, int $available): void
    {
        $next = $available + random_int(1, 12);
        if (in_array($event['reason'], ['connection_failed', 'temporary_failure'], true)) {
            $this->retry($db, $event, $reason, $next);
            return;
        }
        if ($next >= (int) $event['expires_at']) {
            $this->state($db, (int) $event['event_id'], 'expired', 'render_expired');
            return;
        }
        $this->state($db, (int) $event['event_id'], 'pending', $reason, $next);
    }

    private function state(
        AdapterInterface $db,
        int $id,
        string $state,
        string $reason,
        ?int $available = null,
        ?int $failures = null
    ): void {
        $fields = [
            'state' => $state, 'reason' => $reason, 'updated_at' => $this->clock->now(),
            'alerted_at' => null, 'lease_token' => null, 'lease_until' => null,
        ];
        if ($state !== 'pending') {
            $fields['recipient_proof'] = null;
        }
        if ($available !== null) {
            $fields['available_at'] = $available;
        }
        if ($failures !== null) {
            $fields['failures'] = $failures;
        }
        $db->update($this->table(self::EVENT_TABLE), $fields, ['event_id = ?' => $id]);
    }

    private function updateProvider(AdapterInterface $db, array $attempt, Result $result, int $now): void
    {
        $table = $this->table(self::PROVIDER_TABLE);
        $key = $attempt['provider_key'];
        $row = $db->fetchRow($db->select()->from($table)->where('provider_key = ?', $key)->forUpdate());
        if (!$row) {
            return;
        }

        $providerFailure = $result->code === 421 || $result->stage === 'connection'
            || in_array($result->status, ['authentication_failed', 'negotiation_failed', 'uncertain'], true);
        if ($providerFailure) {
            $failures = min(5, (int) $row['failures'] + 1);
            $db->update($table, [
                'failures' => $failures, 'open_until' => $failures >= 5 ? $now + 300 : 0,
            ], ['provider_key = ?' => $key]);
        } elseif ((int) $row['open_until'] === 0 || (int) $attempt['probe'] === 1) {
            $db->update($table, ['failures' => 0, 'open_until' => 0], ['provider_key = ?' => $key]);
        }
    }

    private function lockAcceptanceSource(AdapterInterface $db, int $eventId): void
    {
        // Capture locks the sales source before its event. Use the same order for acceptance.
        $source = $db->fetchRow(
            $db->select()->from($this->table(self::EVENT_TABLE), ['kind', 'sales_id'])
                ->where('event_id = ?', $eventId)
        );
        if ($source) {
            $kind = EventKind::from($source['kind']);
            $db->fetchOne(
                $db->select()->from($this->resources->getTableName($kind->table()), 'entity_id')
                    ->where('entity_id = ?', $source['sales_id'])->forUpdate()
            );
        }
    }

    private function markSalesAccepted(AdapterInterface $db, array $event): void
    {
        $kind = EventKind::from($event['kind']);
        $where = ['entity_id = ?' => $event['sales_id'], 'store_id = ?' => $event['store_id'], 'send_email = ?' => 0];
        if ($kind !== EventKind::Order) {
            $where['order_id = ?'] = $event['order_id'];
        }
        $db->update($this->resources->getTableName($kind->table()), ['email_sent' => 1], $where);
    }

    private function lockedMode(AdapterInterface $db): string
    {
        $table = $this->table(self::CONTROL_TABLE);
        $db->insertOnDuplicate($table, ['control_id' => 1, 'mode' => 'running'], ['control_id']);
        return (string) $db->fetchOne($db->select()->from($table, 'mode')->where('control_id = ?', 1)->forUpdate());
    }

    private function lockEvent(AdapterInterface $db, int $id, ?string $token = null, ?string $state = null): ?array
    {
        $select = $db->select()->from($this->table(self::EVENT_TABLE))->where('event_id = ?', $id)->forUpdate();
        if ($token !== null) {
            $select->where('lease_token = ?', $token)->where('state = ?', $state);
        }
        return $db->fetchRow($select) ?: null;
    }

    private function atomic(callable $operation, bool $joinSalesTransaction = false): mixed
    {
        $db = $this->db();
        if ($db->getTransactionLevel() > 0) {
            if (!$joinSalesTransaction) {
                throw new \LogicException('Outbox worker requires an independent database transaction.');
            }
            return $operation($db);
        }

        $db->beginTransaction();
        try {
            $result = $operation($db);
            $db->commit();
            return $result;
        } catch (\Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }
    }

    private function db(): AdapterInterface
    {
        return $this->resources->getConnection();
    }

    private function table(string $table): string
    {
        return $this->resources->getTableName($table);
    }
}
