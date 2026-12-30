<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Oauth;

use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;

class Tokens
{
    private const REFRESH_MARGIN = 120;
    private const RETRY_DELAY = 30;
    private const MIN_ACCESS_LIFETIME = 10;

    public function __construct(
        private readonly Configuration $configuration,
        private readonly Storage $storage,
        private readonly Google $google,
        private readonly Microsoft $microsoft,
        private readonly LockManagerInterface $locks,
        private readonly DateTime $clock
    ) {
    }

    /** Only an SMTP connection attempt should request a bearer credential. */
    public function access(string $key): string
    {
        $account = $this->configuration->get($key);
        $row = $this->connected($account);
        $now = $this->clock->gmtTimestamp();
        if ((int) $row['expires_at'] > $now + self::REFRESH_MARGIN) {
            return $this->storage->decrypt($account, $row)->access;
        }
        return $this->withLock($account->key, function () use ($account): string {
            // Another worker may have refreshed, disconnected or replaced this grant.
            $row = $this->connected($account);
            $grant = $this->storage->decrypt($account, $row);
            $now = $this->clock->gmtTimestamp();
            if ($grant->expiresAt > $now + self::REFRESH_MARGIN) {
                return $grant->access;
            }
            if ((int) $row['retry_after'] > $now) {
                return $this->onRefreshDelay($grant, $row['failure'] ?? 'provider_unavailable');
            }
            try {
                $refreshed = $this->provider($account)->refresh($account, $grant->refresh);
            } catch (OAuthError $failure) {
                if ($failure->reason === 'reauthorize') {
                    $this->storage->clear($account->key, $account->binding(), 'reauthorize');
                    throw $failure;
                }
                $this->storage->delay($account->key, $this->clock->gmtTimestamp() + self::RETRY_DELAY, $failure->reason);
                return $this->onRefreshDelay($grant, $failure->reason);
            }
            $this->storage->save($account, $row['generation'], $refreshed);
            return $refreshed->access;
        });
    }

    /** Inspection returns metadata only and leaves the OAuth provider and ciphertext untouched. */
    public function status(string $key): array
    {
        try {
            $account = $this->configuration->get($key);
            $row = $this->storage->read($key, true);
            if ($row === null || $row['status'] === 'disconnected') {
                return ['status' => 'disconnected', 'expires_at' => null];
            }
            if ($row['binding'] !== $account->binding()) {
                return ['status' => 'reauthorize', 'expires_at' => null];
            }
            if ($row['status'] !== 'connected') {
                return ['status' => $row['status'], 'expires_at' => null];
            }
            $expires = (int) $row['expires_at'];
            $now = $this->clock->gmtTimestamp();
            $status = match (true) {
                (int) $row['retry_after'] > $now => $row['failure'] === 'provider_configuration'
                    ? 'provider_configuration'
                    : 'refresh_delayed',
                $expires <= $now => 'expired',
                $expires <= $now + self::REFRESH_MARGIN => 'refresh_due',
                default => 'connected',
            };
            return ['status' => $status, 'expires_at' => $expires];
        } catch (OAuthError $failure) {
            return ['status' => $failure->reason, 'expires_at' => null];
        }
    }

    public function generation(Account $account): ?string
    {
        return $this->storage->read($account->key, true)['generation'] ?? null;
    }

    public function provider(Account $account): Provider
    {
        return $account->provider === 'google' ? $this->google : $this->microsoft;
    }

    public function authorize(
        Account $account,
        ?string $generation,
        string $redirect,
        #[\SensitiveParameter] string $code,
        #[\SensitiveParameter] string $verifier,
        #[\SensitiveParameter] string $nonce
    ): void {
        $this->withLock($account->key, function () use ($account, $generation, $redirect, $code, $verifier, $nonce): void {
            if ($this->generation($account) !== $generation) {
                throw new OAuthError('state');
            }
            $grant = $this->provider($account)->exchange($account, $redirect, $code, $verifier, $nonce);
            $this->storage->save($account, bin2hex(random_bytes(16)), $grant);
        });
    }

    /** Return true only when the provider also confirmed revocation. */
    public function disconnect(string $key): bool
    {
        $provider = $this->configuration->provider($key);
        if ($provider === null) {
            throw new OAuthError('configuration');
        }
        try {
            $account = $this->configuration->get($key);
        } catch (OAuthError) {
            $account = null;
        }
        return $this->withLock($key, function () use ($key, $provider, $account): bool {
            $row = $this->storage->read($key);
            // Commit local disconnection even if the remote endpoint is unavailable or the old token is unreadable.
            $this->storage->clear($key, $account?->binding() ?? '', 'disconnected');
            if ($provider !== 'google' || $account === null || $row === null
                || $row['binding'] !== $account->binding() || $row['status'] !== 'connected'
            ) {
                return false;
            }
            try {
                return $this->provider($account)->revoke($this->storage->decrypt($account, $row)->refresh);
            } catch (OAuthError) {
                return false;
            }
        });
    }

    private function connected(Account $account): array
    {
        $row = $this->storage->read($account->key);
        if ($row === null || $row['binding'] !== $account->binding() || $row['status'] !== 'connected') {
            throw new OAuthError('reauthorize');
        }
        return $row;
    }

    private function onRefreshDelay(#[\SensitiveParameter] Grant $grant, string $reason): string
    {
        if ($reason === 'provider_unavailable' && $grant->expiresAt > $this->clock->gmtTimestamp() + self::MIN_ACCESS_LIFETIME) {
            return $grant->access;
        }
        throw new OAuthError($reason === 'provider_configuration' ? $reason : 'provider_unavailable');
    }

    private function withLock(string $key, #[\SensitiveParameter] callable $work): mixed
    {
        $lock = 'kk_smtp_oauth_' . substr(hash('sha256', $key), 0, 32);
        try {
            if (!$this->locks->lock($lock, 10)) {
                throw new OAuthError('busy');
            }
        } catch (\Throwable) {
            throw new OAuthError('busy');
        }
        try {
            return $work();
        } catch (OAuthError $failure) {
            throw $failure;
        } catch (\Throwable) {
            throw new OAuthError('storage');
        } finally {
            try {
                $this->locks->unlock($lock);
            } catch (\Throwable) {
                // Keep the operation's result if the lock backend disconnects during cleanup.
            }
        }
    }
}
