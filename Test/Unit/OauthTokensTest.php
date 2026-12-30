<?php
declare(strict_types=1);

namespace KramKit\Smtp\Test\Unit;

use KramKit\Smtp\Model\Oauth\Account;
use KramKit\Smtp\Model\Oauth\Configuration;
use KramKit\Smtp\Model\Oauth\Google;
use KramKit\Smtp\Model\Oauth\Grant;
use KramKit\Smtp\Model\Oauth\Microsoft;
use KramKit\Smtp\Model\Oauth\OAuthError;
use KramKit\Smtp\Model\Oauth\Storage;
use KramKit\Smtp\Model\Oauth\Tokens;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\TestCase;

final class OauthTokensTest extends TestCase
{
    private const NOW = 1800000000;
    private Account $account;

    protected function setUp(): void
    {
        $this->account = new Account('workspace', 'google', 'mail@example.com', 'app', 'secret', 'example.com');
    }

    public function testRefreshRereadsAfterWaitingForAnotherWorker(): void
    {
        $storage = $this->createMock(Storage::class);
        $older = $this->connected(self::NOW);
        $newer = $this->connected(self::NOW + 3600);
        $storage->expects(self::exactly(2))->method('read')->willReturn($older, $newer);
        $storage->expects(self::once())->method('decrypt')->with($this->account, $newer)
            ->willReturn(new Grant('fresh-access', 'rotated-refresh', $newer['expires_at']));
        $storage->expects(self::never())->method('save');
        $google = $this->createMock(Google::class);
        $google->expects(self::never())->method('refresh');
        $tokens = $this->tokens($storage, $google, $this->lock());
        self::assertSame('fresh-access', $tokens->access('workspace'));
    }

    public function testRefreshOverwritesTheOldGrantWithTheRotatedToken(): void
    {
        $storage = $this->createMock(Storage::class);
        $row = $this->connected(self::NOW);
        $storage->method('read')->willReturn($row);
        $storage->method('decrypt')->willReturn(new Grant('expired-access', 'old-refresh', self::NOW));
        $updated = new Grant('fresh-access', 'rotated-refresh', self::NOW + 3600);
        $storage->expects(self::once())->method('save')->with($this->account, $row['generation'], $updated);
        $google = $this->createMock(Google::class);
        $google->expects(self::once())->method('refresh')->with($this->account, 'old-refresh')->willReturn($updated);
        $tokens = $this->tokens($storage, $google, $this->lock());
        self::assertSame('fresh-access', $tokens->access('workspace'));
    }

    public function testTransientRefreshUsesStillValidAccessTokenAndSetsCooldown(): void
    {
        $storage = $this->createMock(Storage::class);
        $row = $this->connected(self::NOW + 90);
        $storage->method('read')->willReturn($row);
        $storage->method('decrypt')->willReturn(new Grant('still-valid-access', 'refresh', $row['expires_at']));
        $storage->expects(self::once())->method('delay')->with('workspace', self::NOW + 30, 'provider_unavailable');
        $storage->expects(self::never())->method('clear');
        $google = $this->createStub(Google::class);
        $google->method('refresh')->willThrowException(new OAuthError('provider_unavailable'));
        $tokens = $this->tokens($storage, $google, $this->lock());
        self::assertSame('still-valid-access', $tokens->access('workspace'));
    }

    public function testCooldownRejectsExpiredTokenWithoutRetryingProvider(): void
    {
        $storage = $this->createStub(Storage::class);
        $row = $this->connected(self::NOW - 1);
        $row['retry_after'] = self::NOW + 30;
        $row['failure'] = 'provider_unavailable';
        $storage->method('read')->willReturn($row);
        $storage->method('decrypt')->willReturn(new Grant('expired-access', 'refresh', $row['expires_at']));
        $google = $this->createMock(Google::class);
        $google->expects(self::never())->method('refresh');
        $tokens = $this->tokens($storage, $google, $this->lock());
        $this->reject(fn () => $tokens->access('workspace'), 'provider_unavailable');
    }

    public function testRevokedConsentRemovesLocalGrantEvenWhenAccessTokenHasTimeRemaining(): void
    {
        $storage = $this->createMock(Storage::class);
        $row = $this->connected(self::NOW + 90);
        $storage->method('read')->willReturn($row);
        $storage->method('decrypt')->willReturn(new Grant('still-valid-access', 'refresh', $row['expires_at']));
        $storage->expects(self::once())->method('clear')->with('workspace', $this->account->binding(), 'reauthorize');
        $google = $this->createStub(Google::class);
        $google->method('refresh')->willThrowException(new OAuthError('reauthorize'));
        $tokens = $this->tokens($storage, $google, $this->lock());
        $this->reject(fn () => $tokens->access('workspace'), 'reauthorize');
    }

    public function testStatusReadsMetadataOnly(): void
    {
        $storage = $this->createMock(Storage::class);
        $storage->expects(self::once())->method('read')->with('workspace', true)->willReturn($this->connected(self::NOW));
        $storage->expects(self::never())->method('decrypt');
        $google = $this->createMock(Google::class);
        $google->expects(self::never())->method('refresh');
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::never())->method('lock');
        self::assertSame(['status' => 'expired', 'expires_at' => self::NOW], $this->tokens($storage, $google, $locks)->status('workspace'));
    }

    public function testDisconnectPersistsBeforeRemoteRevocationAndInvalidatesPendingAuthorization(): void
    {
        $storage = $this->createMock(Storage::class);
        $row = $this->connected(self::NOW + 3600);
        $storage->method('read')->willReturn($row);
        $storage->method('decrypt')->willReturn(new Grant('access', 'refresh', $row['expires_at']));
        $cleared = false;
        $storage->expects(self::once())->method('clear')->willReturnCallback(function ($key, $binding, $status) use (&$cleared): void {
            self::assertSame(['workspace', $this->account->binding(), 'disconnected'], [$key, $binding, $status]);
            $cleared = true;
        });
        $google = $this->createMock(Google::class);
        $google->expects(self::once())->method('revoke')->willReturnCallback(function ($refresh) use (&$cleared): bool {
            self::assertTrue($cleared);
            self::assertSame('refresh', $refresh);
            throw new OAuthError('provider_unavailable');
        });
        $google->expects(self::never())->method('exchange');
        $tokens = $this->tokens($storage, $google, $this->lock(2));
        self::assertFalse($tokens->disconnect('workspace'));
        $this->reject(fn () => $tokens->authorize($this->account, 'old-generation', 'redirect', 'code', 'verifier', 'nonce'), 'state');
    }

    public function testBindingMismatchPreventsAnyUseOfTheSavedGrant(): void
    {
        $storage = $this->createMock(Storage::class);
        $row = $this->connected(self::NOW + 3600);
        $row['binding'] = 'old-client-binding';
        $storage->method('read')->willReturn($row);
        $storage->expects(self::never())->method('decrypt');
        $tokens = $this->tokens($storage, $this->createStub(Google::class), $this->createStub(LockManagerInterface::class));
        $this->reject(fn () => $tokens->access('workspace'), 'reauthorize');
        self::assertSame(['status' => 'reauthorize', 'expires_at' => null], $tokens->status('workspace'));
    }

    private function connected(int $expires): array
    {
        return [
            'binding' => $this->account->binding(),
            'status' => 'connected',
            'generation' => 'generation',
            'expires_at' => $expires,
            'retry_after' => 0,
            'failure' => null,
        ];
    }

    private function lock(int $times = 1): LockManagerInterface
    {
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::exactly($times))->method('lock')->willReturn(true);
        $locks->expects(self::exactly($times))->method('unlock')->willReturn(true);
        return $locks;
    }

    private function tokens(Storage $storage, Google $google, LockManagerInterface $locks): Tokens
    {
        $config = $this->createStub(Configuration::class);
        $config->method('provider')->willReturn('google');
        $config->method('get')->willReturn($this->account);
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(self::NOW);
        return new Tokens($config, $storage, $google, $this->createStub(Microsoft::class), $locks, $clock);
    }

    private function reject(callable $run, string $reason): void
    {
        try {
            $run();
            self::fail('Expected the operation to fail.');
        } catch (OAuthError $error) {
            self::assertSame($reason, $error->reason);
        }
    }
}
