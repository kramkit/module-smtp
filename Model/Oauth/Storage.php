<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Oauth;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;

class Storage
{
    private const TABLE = 'kramkit_smtp_oauth_grant';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    public function read(string $key, bool $metadataOnly = false): ?array
    {
        try {
            $db = $this->resource->getConnection();
            $columns = ['binding', 'generation', 'status', 'expires_at', 'retry_after', 'failure'];
            if (!$metadataOnly) {
                $columns[] = 'payload';
            }
            $row = $db->fetchRow($db->select()->from($this->resource->getTableName(self::TABLE), $columns)
                ->where('profile_key = ?', $key));
            return $row === false ? null : $row;
        } catch (\Throwable) {
            throw new OAuthError('storage');
        }
    }

    public function save(Account $account, string $generation, #[\SensitiveParameter] Grant $grant): void
    {
        try {
            $payload = $this->encryptor->encrypt(json_encode([
                'binding' => $account->binding(),
                'generation' => $generation,
                'access' => $grant->access,
                'refresh' => $grant->refresh,
                'expires_at' => $grant->expiresAt,
            ], JSON_THROW_ON_ERROR));
            if ($payload === '') {
                throw new OAuthError('storage');
            }
            $this->write($account->key, $account->binding(), $generation, 'connected', $grant->expiresAt, $payload);
        } catch (\Throwable) {
            throw new OAuthError('storage');
        }
    }

    public function clear(string $key, string $binding, string $status): void
    {
        $this->write($key, $binding, bin2hex(random_bytes(16)), $status, 0, null);
    }

    public function delay(string $key, int $until, string $failure): void
    {
        try {
            $this->resource->getConnection()->update(
                $this->resource->getTableName(self::TABLE),
                ['retry_after' => $until, 'failure' => $failure],
                ['profile_key = ?' => $key]
            );
        } catch (\Throwable) {
            throw new OAuthError('storage');
        }
    }

    public function decrypt(Account $account, #[\SensitiveParameter] array $row): Grant
    {
        try {
            $data = json_decode($this->encryptor->decrypt($row['payload']), true, 8, JSON_THROW_ON_ERROR);
            if (($data['binding'] ?? null) !== $account->binding()
                || ($data['generation'] ?? null) !== $row['generation']
                || ($data['expires_at'] ?? null) !== (int) $row['expires_at']
                || !is_string($data['access'] ?? null) || !is_string($data['refresh'] ?? null)
                || !preg_match('/^[!-~]+$/D', $data['access']) || !preg_match('/^[!-~]+$/D', $data['refresh'])
            ) {
                throw new OAuthError('storage');
            }
            return new Grant($data['access'], $data['refresh'], $data['expires_at']);
        } catch (\Throwable) {
            throw new OAuthError('storage');
        }
    }

    private function write(
        string $key,
        string $binding,
        string $generation,
        string $status,
        int $expiresAt,
        #[\SensitiveParameter] ?string $payload
    ): void {
        try {
            $this->resource->getConnection()->insertOnDuplicate($this->resource->getTableName(self::TABLE), [
                'profile_key' => $key,
                'binding' => $binding,
                'generation' => $generation,
                'status' => $status,
                'expires_at' => $expiresAt,
                'retry_after' => 0,
                'failure' => null,
                'payload' => $payload,
            ]);
        } catch (\Throwable) {
            throw new OAuthError('storage');
        }
    }
}
