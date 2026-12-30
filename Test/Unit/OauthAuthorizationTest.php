<?php
declare(strict_types=1);

namespace KramKit\Smtp\Test\Unit;

use KramKit\Smtp\Model\Oauth\Account;
use KramKit\Smtp\Model\Oauth\Authorization;
use KramKit\Smtp\Model\Oauth\CallbackUrl;
use KramKit\Smtp\Model\Oauth\Configuration;
use KramKit\Smtp\Model\Oauth\Google;
use KramKit\Smtp\Model\Oauth\HttpClient;
use KramKit\Smtp\Model\Oauth\OAuthError;
use KramKit\Smtp\Model\Oauth\Tokens;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\DataObject;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OauthAuthorizationTest extends TestCase
{
    private const RETURN_URL = 'https://admin.example.com/control/kramkit_smtp/oauth/callback/';
    private int $now = 1800000000;
    private string $callback = self::RETURN_URL;
    private string $sessionId = 'admin-session';
    private int $adminId = 93;
    private string $mailbox = 'mail@example.com';

    public function testValidAttemptConsumedAndPkceAndNonceBoundToExchange(): void
    {
        $tokens = $this->createMock(Tokens::class);
        $flow = $this->flow($tokens);
        parse_str((string) parse_url($flow->start('workspace'), PHP_URL_QUERY), $query);
        $tokens->expects(self::once())->method('authorize')->willReturnCallback(
            static function (Account $account, $generation, $redirect, $code, $verifier, $nonce) use ($query): void {
                self::assertSame('workspace', $account->key);
                self::assertSame('grant-generation', $generation);
                self::assertSame(self::RETURN_URL, $redirect);
                self::assertSame('response-code', $code);
                self::assertSame($query['nonce'], $nonce);
                self::assertSame($query['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='));
            }
        );
        $this->reject($flow, str_repeat('0', 64), 'state');
        $flow->complete($query['state'], 'response-code', false);
        $this->reject($flow, $query['state'], 'state');
    }

    #[DataProvider('invalidAttempts')]
    public function testChangedSessionRedirectOrAccountFails(string $change): void
    {
        $tokens = $this->createMock(Tokens::class);
        $tokens->expects(self::never())->method('authorize');
        $flow = $this->flow($tokens);
        parse_str((string) parse_url($flow->start('workspace'), PHP_URL_QUERY), $query);
        match ($change) {
            'admin' => $this->adminId = 96,
            'session' => $this->sessionId = 'other-session',
            'URL' => $this->callback = 'https://different.example.com/control/kramkit_smtp/oauth/callback/',
            'time' => $this->now += 600,
            'account' => $this->mailbox = 'other@example.com',
        };
        $this->reject($flow, $query['state'], 'state');
    }

    public static function invalidAttempts(): array
    {
        return [['admin'], ['session'], ['URL'], ['time'], ['account']];
    }

    public function testProviderDenialConsumesOnlyMatchingAttempt(): void
    {
        $tokens = $this->createMock(Tokens::class);
        $tokens->expects(self::never())->method('authorize');
        $flow = $this->flow($tokens);
        parse_str((string) parse_url($flow->start('workspace'), PHP_URL_QUERY), $query);
        $this->reject($flow, $query['state'], 'denied', true);
        $this->reject($flow, $query['state'], 'state');
    }

    private function flow(Tokens $tokens): Authorization
    {
        $session = $this->createStub(Session::class);
        $pending = null;
        $session->method('getSessionId')->willReturnCallback(fn () => $this->sessionId);
        $session->method('getData')->willReturnCallback(static function () use (&$pending) {
            return $pending;
        });
        $session->method('__call')->willReturnCallback(function ($method, $arguments) use (&$pending) {
            return match ($method) {
                'getUser' => new DataObject(['id' => $this->adminId]),
                'setData' => $pending = $arguments[1],
                'unsetData' => $pending = null,
            };
        });
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturnCallback(fn ($key) => new Account(
            $key,
            'google',
            $this->mailbox,
            'app',
            'secret',
            'example.com'
        ));
        $url = $this->createStub(CallbackUrl::class);
        $url->method('get')->willReturnCallback(fn () => $this->callback);
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturnCallback(fn () => $this->now);
        $tokens->method('provider')->willReturn(new Google($this->createStub(HttpClient::class), $clock));
        $tokens->method('generation')->willReturn('grant-generation');
        return new Authorization($session, $configuration, $url, $tokens, $clock);
    }

    private function reject(Authorization $flow, string $state, string $reason, bool $denied = false): void
    {
        try {
            $flow->complete($state, 'response-code', $denied);
            self::fail('Expected authorization to be rejected.');
        } catch (OAuthError $error) {
            self::assertSame($reason, $error->reason);
            self::assertStringNotContainsString('response-code', (string) $error);
        }
    }
}
