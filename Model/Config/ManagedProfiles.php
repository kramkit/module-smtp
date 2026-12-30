<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Config;

use KramKit\Smtp\Model\Onboarding\Recipes;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use KramKit\Smtp\Model\OperatorError;
use Magento\Store\Model\StoreManagerInterface;

class ManagedProfiles
{
    private const TABLE = 'kramkit_smtp_profile';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly EncryptorInterface $encryptor,
        private readonly DeploymentConfig $deployment,
        private readonly StoreManagerInterface $stores,
        private readonly Recipes $recipes
    ) {
    }

    public function summaries(): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        if (!$db->isTableExists($table)) {
            return [];
        }
        return $db->fetchAssoc($db->select()->from($table, ['profile_key', 'revision', 'updated_at'])
            ->order('profile_key ASC'));
    }

    public function resolve(string $key, string $store, string $role): Profile
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from($this->resource->getTableName(self::TABLE))
            ->where('profile_key = ?', $key));
        if (!$row) {
            throw new RouteError($role, 'missing_profile');
        }
        try {
            $data = json_decode($this->encryptor->decrypt($row['envelope']), true, 16, JSON_THROW_ON_ERROR);
            if ($data['key'] !== $key || $data['revision'] !== (int) $row['revision']) {
                throw new \UnexpectedValueException();
            }
            $this->recipes->validate($data);
            $profile = $this->profile($data);
        } catch (\Throwable) {
            throw new RouteError($role, 'invalid_settings');
        }
        if (!in_array($store, $data['stores'], true)) {
            throw new RouteError($role, 'store_denied');
        }
        return $profile;
    }

    public function save(#[\SensitiveParameter] array $input, int $actor): void
    {
        $key = (string) ($input['key'] ?? '');
        if (!preg_match('/^admin_[a-z][a-z0-9_-]{0,41}$/D', $key)
            || $this->deployment->get('kramkit_smtp/profiles/' . $key) !== null
            || !preg_match('/^(0|[1-9][0-9]{0,8})$/D', (string) ($input['revision'] ?? ''))
        ) {
            throw new OperatorError(__('Use an available admin_ name and the current revision number.'));
        }
        $version = (int) $input['revision'];
        $allowed = array_values(array_unique((array) ($input['stores'] ?? [])));
        $stores = $this->stores->getStores(true, true);
        if (!$allowed || array_diff($allowed, array_keys($stores))) {
            throw new OperatorError(__('Choose at least one valid store view.'));
        }
        $recipe = (string) ($input['recipe'] ?? '');
        $host = $recipe === 'custom' ? (string) ($input['host'] ?? '') : ($this->recipes->all()[$recipe][1] ?? '');
        $port = $recipe === 'custom' ? (int) ($input['port'] ?? 0) : 587;
        $data = [
            'key' => $key, 'revision' => $version + 1, 'stores' => $allowed, 'recipe' => $recipe,
            'host' => $host, 'port' => $port, 'security' => $port === 465 ? 'implicit' : 'starttls',
            'auth' => (string) ($input['auth'] ?? ''), 'username' => (string) ($input['username'] ?? ''),
            'password' => (string) ($input['password'] ?? ''),
        ];
        if (preg_match('/^\**$/D', $data['password']) || strlen($data['password']) > 4096
            || strlen($data['username']) > 320 || $actor <= 0
        ) {
            throw new OperatorError(__('Enter fresh SMTP credentials for each revision.'));
        }
        $this->recipes->validate($data);
        try {
            $this->profile($data);
            $values = [
                'revision' => $version + 1, 'updated_by' => $actor,
                'envelope' => $this->encryptor->encrypt(json_encode($data, JSON_THROW_ON_ERROR)),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ];
            $db = $this->resource->getConnection();
            $table = $this->resource->getTableName(self::TABLE);
            if ($version === 0) {
                $db->insert($table, ['profile_key' => $key] + $values);
            } else {
                $prior = $db->fetchOne($db->select()->from($table, 'envelope')
                    ->where('profile_key = ?', $key)->where('revision = ?', $version));
                $old = json_decode($this->encryptor->decrypt((string) $prior), true, 16, JSON_THROW_ON_ERROR);
                if (($old['host'] !== $host || $old['port'] !== $port)
                    && hash_equals($old['password'], $data['password'])
                ) {
                    throw new OperatorError(__('Changing the endpoint requires a different secret.'));
                }
                foreach ($this->stores->getStores(true) as $store) {
                    $config = $store->getConfig('kramkit_smtp/routing');
                    if (is_array($config) && !empty($config['enabled'])
                        && in_array($key, [$config['primary'] ?? '', $config['standby'] ?? ''], true)
                        && (!in_array($store->getCode(), $allowed, true)
                            || $old['host'] !== $host || $old['port'] !== $port)
                    ) {
                        throw new OperatorError(__('Reassign the active route for %1 first.', $store->getCode()));
                    }
                }
                if ($db->update($table, $values, ['profile_key = ?' => $key, 'revision = ?' => $version]) !== 1) {
                    throw new \RuntimeException();
                }
            }
        } catch (OperatorError $error) {
            throw $error;
        } catch (\Throwable) {
            throw new OperatorError(__('Could not save this profile. Check the credentials and current revision.'));
        }
    }

    private function profile(#[\SensitiveParameter] array $data): Profile
    {
        return new Profile($data['host'], $data['port'], $data['security'], $data['auth'],
            $data['username'], $data['password'], 10);
    }
}
