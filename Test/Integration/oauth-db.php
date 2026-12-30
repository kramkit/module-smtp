<?php
declare(strict_types=1);

use KramKit\Smtp\Model\Oauth\Configuration;
use KramKit\Smtp\Model\Oauth\Google;
use KramKit\Smtp\Model\Oauth\HttpClient;
use KramKit\Smtp\Model\Oauth\Microsoft;
use KramKit\Smtp\Model\Oauth\OAuthError;
use KramKit\Smtp\Model\Oauth\Storage;
use KramKit\Smtp\Model\Oauth\Tokens;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Logger\Quiet;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\SelectFactory;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Encryption\KeyValidator;
use Magento\Framework\Lock\Backend\Database;
use Magento\Framework\Math\Random;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Setup\Declaration\Schema\Dto\Factories\Table;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\Stdlib\StringUtils;

if (PHP_SAPI !== 'cli' || $argc !== 3 || !is_file($argv[1] . '/vendor/autoload.php')
    || !str_starts_with($argv[2], '/tmp/') || @filetype($argv[2]) !== 'socket' || !function_exists('pcntl_fork')
) {
    fwrite(STDERR, "Usage: php oauth-db.php DISPOSABLE_MAGENTO_ROOT /tmp/PRIVATE_MYSQL_SOCKET\n");
    exit(2);
}

$loader = require $argv[1] . '/vendor/autoload.php';
$loader->addPsr4('KramKit\\Smtp\\', dirname(__DIR__, 2), true);
define('SOCKET', $argv[2]);
const TABLE = 'kramkit_smtp_oauth_grant';
const OLD_KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const NEW_KEY = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
const START = 1800000000;
const CLIENT_ID = 'proof.apps.googleusercontent.com';
const TENANT = '12345678-1234-1234-1234-123456789abc';
const MICROSOFT_ID = '87654321-1234-1234-1234-123456789abc';
const REDIRECT = 'https://admin.example.com/admin/kramkit_smtp/oauth/callback/';

function proof(bool $condition, string $failure): void
{
    if (!$condition) {
        throw new RuntimeException($failure);
    }
}

function expectError(string $reason, callable $action): void
{
    try {
        $action();
    } catch (OAuthError $error) {
        proof($error->reason === $reason, 'Unexpected error category ' . $error->reason);
        proof(!str_contains((string) $error, 'fixture-'), 'Secret in exception or trace');
        return;
    }
    throw new RuntimeException('Expected an OAuth failure');
}

function stack(int $now, string $keys, string $mode, ?string $calls = null): array
{
    $config = new class ($keys) extends DeploymentConfig {
        public function __construct(private string $keys)
        {
        }

        public function get($key = null, $defaultValue = null)
        {
            return ([
                'crypt/key' => $this->keys,
                'kramkit_smtp/profiles/google_db/auth' => 'google',
                'kramkit_smtp/profiles/google_db/username' => 'mail@example.com',
                'kramkit_smtp/profiles/google_db/client_id' => CLIENT_ID,
                'kramkit_smtp/profiles/google_db/client_secret' => 'fixture-client-secret',
                'kramkit_smtp/profiles/microsoft_db/auth' => 'microsoft',
                'kramkit_smtp/profiles/microsoft_db/username' => 'mail@example.com',
                'kramkit_smtp/profiles/microsoft_db/tenant' => TENANT,
                'kramkit_smtp/profiles/microsoft_db/client_id' => MICROSOFT_ID,
                'kramkit_smtp/profiles/microsoft_db/client_secret' => 'fixture-client-secret',
            ])[$key] ?? $defaultValue;
        }

        public function isDbAvailable()
        {
            return true;
        }
    };

    $clock = new class ($now) extends DateTime {
        public function __construct(private int $now)
        {
        }

        public function gmtTimestamp($input = null)
        {
            return $this->now;
        }
    };

    $select = new SelectFactory(new Select\SelectRenderer([
        ['sort' => 200, 'part' => 'columns', 'renderer' => new Select\ColumnsRenderer(new Magento\Framework\DB\Platform\Quote())],
        ['sort' => 400, 'part' => 'from', 'renderer' => new Select\FromRenderer(new Magento\Framework\DB\Platform\Quote())],
        ['sort' => 500, 'part' => 'where', 'renderer' => new Select\WhereRenderer()],
    ]));
    $factories = (new ReflectionClass(Table::class))->newInstanceWithoutConstructor();
    $adapter = new Mysql(new StringUtils(), new Magento\Framework\Stdlib\DateTime(), new Quiet(), $select, [
        'host' => SOCKET,
        'username' => 'root',
        'password' => '',
        'dbname' => 'oauth_proof',
        'initStatements' => 'SET NAMES utf8mb4',
    ], new Json(), $factories);
    $resource = new class ($adapter) extends ResourceConnection {
        public function __construct(private Mysql $adapter)
        {
        }

        public function getConnection($resourceName = self::DEFAULT_CONNECTION)
        {
            return $this->adapter;
        }

        public function getTableName($modelEntity, $connectionName = self::DEFAULT_CONNECTION)
        {
            proof($modelEntity === TABLE, 'Unexpected table');
            return $modelEntity;
        }
    };
    $storage = new Storage($resource, new Encryptor(new Random(), $config, new KeyValidator()));
    $locks = new Database($resource, $config, 'oauth-proof');
    $deployment = new Configuration($config);
    $http = new class ($mode, $now, $calls) extends HttpClient {
        public function __construct(private string $mode, private int $now, private ?string $calls)
        {
        }

        public function post(string $url, #[SensitiveParameter] array $form): array
        {
            if ($this->calls !== null) {
                file_put_contents($this->calls, "request\n", FILE_APPEND | LOCK_EX);
            }
            if ($this->mode === 'revoked') {
                return [400, '{"error":"invalid_grant","error_description":"fixture-revocation-details"}'];
            }
            if ($url === 'https://oauth2.googleapis.com/revoke') {
                proof($form === ['token' => 'fixture-refresh-rotated'], 'Wrong stored token passed to Google revocation');
                return [200, ''];
            }
            $google = $url === 'https://oauth2.googleapis.com/token';
            proof($google || $url === 'https://login.microsoftonline.com/' . TENANT . '/oauth2/v2.0/token', 'Unexpected endpoint');
            proof(($form['client_secret'] ?? null) === 'fixture-client-secret', 'Missing client authentication');
            $scope = $google ? 'https://mail.google.com/' : 'https://outlook.office.com/SMTP.Send';
            if ($form['grant_type'] === 'refresh_token') {
                usleep(700000);
                proof($form['refresh_token'] === 'fixture-refresh-initial', 'Unexpected refresh token input');
                return [200, json_encode([
                    'access_token' => 'fixture-access-rotated',
                    'refresh_token' => 'fixture-refresh-rotated',
                    'token_type' => 'Bearer',
                    'scope' => $scope,
                    'expires_in' => 3600,
                ], JSON_THROW_ON_ERROR)];
            }
            proof($form['grant_type'] === 'authorization_code' && $form['redirect_uri'] === REDIRECT
                && $form['code_verifier'] === 'fixture-verifier' && $form['code'] === 'fixture-code', 'Bad code exchange binding');
            $claims = [
                'iss' => $google ? 'https://accounts.google.com' : 'https://login.microsoftonline.com/' . TENANT . '/v2.0',
                'aud' => $google ? CLIENT_ID : MICROSOFT_ID,
                'sub' => 'fixture-subject',
                'iat' => $this->now,
                'exp' => $this->now + 3600,
                'nonce' => $this->mode === 'bad_nonce' ? 'wrong-nonce' : 'fixture-nonce',
            ] + ($google ? [
                'email' => 'mail@example.com',
                'email_verified' => true,
                'hd' => 'example.com',
            ] : [
                'preferred_username' => 'mail@example.com',
                'tid' => $this->mode === 'bad_tenant' ? 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa' : TENANT,
            ]);
            $header = rtrim(strtr(base64_encode('{"alg":"RS256"}'), '+/', '-_'), '=');
            $payload = rtrim(strtr(base64_encode(json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
            return [200, json_encode([
                'access_token' => 'fixture-access-initial',
                'refresh_token' => 'fixture-refresh-initial',
                'expires_in' => 3600,
                'token_type' => 'Bearer',
                'scope' => $scope,
                'id_token' => $header . '.' . $payload . '.fixture',
            ], JSON_THROW_ON_ERROR)];
        }
    };
    return [new Tokens($deployment, $storage, new Google($http, $clock), new Microsoft($http, $clock), $locks, $clock),
        $deployment, $storage, $locks];
}

function connectGrant(Tokens $tokens, Configuration $deployment, string $profile): void
{
    $account = $deployment->get($profile);
    $tokens->authorize($account, $tokens->generation($account), REDIRECT, 'fixture-code', 'fixture-verifier', 'fixture-nonce');
}

$pdo = new PDO('mysql:dbname=oauth_proof;unix_socket=' . SOCKET, 'root', '');
if ($pdo->query('SHOW TABLES')->fetchColumn() !== false) {
    throw new RuntimeException('The oauth_proof database must be empty.');
}
$pdo->exec('CREATE TABLE ' . TABLE . ' (
    profile_key VARCHAR(48) PRIMARY KEY, binding VARCHAR(64) NOT NULL, generation VARCHAR(32) NOT NULL,
    status VARCHAR(16) NOT NULL, expires_at INT UNSIGNED NOT NULL, retry_after INT UNSIGNED NOT NULL,
    failure VARCHAR(24) NULL, payload TEXT NULL
) ENGINE=InnoDB');
$pdo = null;
$calls = tempnam(sys_get_temp_dir(), 'oauth-refresh-');
try {
    [$tokens, $deployment, $storage] = stack(START, OLD_KEY, 'bad_nonce');
    expectError('identity', fn () => connectGrant($tokens, $deployment, 'google_db'));
    proof($tokens->status('google_db')['status'] === 'disconnected', 'Invalid nonce saved a grant');
    [$tokens, $deployment, $storage] = stack(START, OLD_KEY, 'bad_tenant');
    expectError('identity', fn () => connectGrant($tokens, $deployment, 'microsoft_db'));
    proof($tokens->status('microsoft_db')['status'] === 'disconnected', 'Invalid tenant saved a grant');

    [$tokens, $deployment, $storage] = stack(START, OLD_KEY, 'valid');
    foreach (['google_db', 'microsoft_db'] as $profile) {
        connectGrant($tokens, $deployment, $profile);
        proof($tokens->status($profile) === ['status' => 'connected', 'expires_at' => START + 3600], 'Offline status mismatch');
        $row = $storage->read($profile);
        proof(!str_contains($row['payload'], 'fixture-'), 'Plaintext grant in database');
        proof(str_starts_with($row['payload'], '0:'), 'Wrong encryption key version');
        proof($tokens->access($profile) === 'fixture-access-initial', 'Incorrect initial access token');
    }
    [$tokens, $deployment, $storage] = stack(START, NEW_KEY, 'valid');
    expectError('storage', fn () => $tokens->access('google_db'));
    [$tokens, $deployment, $storage] = stack(START, OLD_KEY . ' ' . NEW_KEY, 'valid');
    proof($tokens->access('google_db') === 'fixture-access-initial', 'Existing key version was not preserved');
    unset($tokens, $deployment, $storage);

    $fork = static function () use ($calls): int {
        $pid = pcntl_fork();
        if ($pid === 0) {
            try {
                [$tokens] = stack(START + 3601, OLD_KEY . ' ' . NEW_KEY, 'valid', $calls);
                proof($tokens->access('google_db') === 'fixture-access-rotated', 'Worker did not return the refreshed token');
                exit(0);
            } catch (Throwable $error) {
                fwrite(STDERR, 'Worker failed: ' . $error->getMessage() . ' (' . ($error->reason ?? get_class($error)) . ")\n");
                exit(1);
            }
        }
        proof($pid > 0, 'Unable to fork test worker');
        return $pid;
    };
    $first = $fork();
    $deadline = microtime(true) + 5;
    do {
        clearstatcache();
        usleep(10000);
    } while (filesize($calls) === 0 && microtime(true) < $deadline);
    proof(filesize($calls) > 0, 'First worker did not reach the mocked token endpoint');
    [$observer, $deployment, $storage, $locks] = stack(START + 3601, OLD_KEY, 'valid');
    $lockName = 'kk_smtp_oauth_' . substr(hash('sha256', 'google_db'), 0, 32);
    proof($locks->isLocked($lockName), 'Refresh did not hold a Magento database lock');
    unset($observer, $deployment, $storage, $locks);
    $second = $fork();
    foreach ([$first, $second] as $pid) {
        pcntl_waitpid($pid, $status);
        proof(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, 'Refresh worker failed');
    }
    proof(file($calls) === ["request\n"], 'More than one concurrent refresh occurred');

    [$tokens, $deployment, $storage, $locks] = stack(START + 3601, OLD_KEY . ' ' . NEW_KEY, 'valid');
    $row = $storage->read('google_db');
    proof(!$locks->isLocked($lockName), 'Refresh lock remained held');
    proof(str_starts_with($row['payload'], '1:'), 'Refresh did not encrypt with the new key');
    proof($storage->decrypt($deployment->get('google_db'), $row)->refresh === 'fixture-refresh-rotated', 'Refresh rotation did not persist');
    proof($tokens->disconnect('google_db'), 'The Google fixture did not receive a revocation');
    proof($storage->read('google_db')['payload'] === null, 'Google token remained after disconnection');
    expectError('reauthorize', fn () => $tokens->access('google_db'));

    [$tokens, $deployment, $storage] = stack(START + 3601, OLD_KEY . ' ' . NEW_KEY, 'revoked');
    expectError('reauthorize', fn () => $tokens->access('microsoft_db'));
    proof($tokens->status('microsoft_db')['status'] === 'reauthorize', 'Revocation was not shown in status');
    proof($storage->read('microsoft_db')['payload'] === null, 'Microsoft token remained after invalid_grant');
    [$tokens, $deployment, $storage] = stack(START + 3601, OLD_KEY . ' ' . NEW_KEY, 'valid');
    connectGrant($tokens, $deployment, 'microsoft_db');
    proof($tokens->access('microsoft_db') === 'fixture-access-initial', 'New consent did not recover Microsoft SMTP access');
    proof($tokens->disconnect('microsoft_db') === false, 'Unexpected Microsoft remote revocation');
    proof($storage->read('microsoft_db')['payload'] === null, 'Microsoft token remained after local disconnection');
    echo "Both provider grants exercised. Wrong nonce and tenant rejected. Ciphertext and key rotation verified. Two workers, one refresh under Magento MySQL locking. Revocation, local disconnect and recovery passed.\n";
} finally {
    unlink($calls);
    (new PDO('mysql:dbname=oauth_proof;unix_socket=' . SOCKET, 'root', ''))->exec('DROP TABLE ' . TABLE);
}
