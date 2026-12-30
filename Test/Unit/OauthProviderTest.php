<?php
declare(strict_types=1);

namespace KramKit\Smtp\Test\Unit;

use KramKit\Smtp\Model\Oauth\Account;
use KramKit\Smtp\Model\Oauth\Google;
use KramKit\Smtp\Model\Oauth\HttpClient;
use KramKit\Smtp\Model\Oauth\Microsoft;
use KramKit\Smtp\Model\Oauth\OAuthError;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OauthProviderTest extends TestCase
{
    private const TENANT = '12345678-1234-1234-1234-123456789abc';
    private const REDIRECT = 'https://admin.example.com/admin/kramkit_smtp/oauth/callback/';
    private const NOW = 1800000000;

    public function testGoogleExchangesCodeAndChecksOfflineGrant(): void
    {
        $account = new Account('workspace', 'google', 'mail@example.com', 'app-id', 'canary-secret', 'example.com');
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('post')->with('https://oauth2.googleapis.com/token', [
            'grant_type' => 'authorization_code',
            'redirect_uri' => self::REDIRECT,
            'code' => 'code',
            'code_verifier' => 'verifier',
            'client_id' => 'app-id',
            'client_secret' => 'canary-secret',
        ])->willReturn([200, $this->grant('https://mail.google.com/')]);
        $provider = new Google($http, $this->clock());
        $url = $provider->authorizationUrl($account, self::REDIRECT, 'test-state', 'test-nonce', 'verifier');
        self::assertSame('accounts.google.com', parse_url($url, PHP_URL_HOST));
        self::assertStringNotContainsString('canary-secret', $url);
        self::assertStringNotContainsString('mail%40example.com', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        self::assertSame('code', $params['response_type']);
        self::assertSame('offline', $params['access_type']);
        self::assertSame('consent', $params['prompt']);
        self::assertSame('S256', $params['code_challenge_method']);
        self::assertSame(self::base64Url(hash('sha256', 'verifier', true)), $params['code_challenge']);
        self::assertSame('openid email https://mail.google.com/', $params['scope']);
        self::assertSame('test-state', $params['state']);
        self::assertSame(self::REDIRECT, $params['redirect_uri']);
        $grant = $provider->exchange($account, self::REDIRECT, 'code', 'verifier', 'test-nonce');
        self::assertSame('canary-access', $grant->access);
        self::assertSame('canary-refresh', $grant->refresh);
        self::assertSame(self::NOW + 3600, $grant->expiresAt);
    }

    #[DataProvider('badGoogleIdentity')]
    public function testGoogleRejectsInvalidIdentity(array $claims): void
    {
        $http = $this->createStub(HttpClient::class);
        $http->method('post')->willReturn([200, $this->grant('https://mail.google.com/', $claims)]);
        $provider = new Google($http, $this->clock());
        $account = new Account('workspace', 'google', 'mail@example.com', 'app-id', 'canary-secret', 'example.com');
        $this->assertReason('identity', fn () => $provider->exchange($account, self::REDIRECT, 'code', 'verifier', 'test-nonce'));
    }

    public static function badGoogleIdentity(): array
    {
        return [
            'nonce' => [['nonce' => 'wrong-nonce']],
            'issuer' => [['iss' => 'https://login.example.com']],
            'tenant' => [['hd' => 'other.example']],
            'mailbox' => [['email' => 'other@example.com']],
            'unverified mailbox' => [['email_verified' => false]],
            'audience' => [['aud' => ['app-id', 'other-app']]],
            'authorized party' => [['azp' => 'other-app']],
            'expired' => [['exp' => self::NOW]],
            'future' => [['iat' => self::NOW + 61]],
            'mismatched access token' => [['at_hash' => 'wrong-hash']],
        ];
    }

    public function testMicrosoftPinsTenantAndDelegatesOnlySmtp(): void
    {
        $http = $this->createMock(HttpClient::class);
        $endpoint = 'https://login.microsoftonline.com/' . self::TENANT . '/oauth2/v2.0/';
        $http->expects(self::exactly(2))->method('post')->willReturnCallback(function ($url, $form) use ($endpoint) {
            self::assertSame($endpoint . 'token', $url);
            if ($form['grant_type'] === 'authorization_code') {
                self::assertSame(
                    'openid profile offline_access https://outlook.office.com/SMTP.Send',
                    $form['scope']
                );
                return [200, $this->grant('https://outlook.office.com/SMTP.Send', [
                    'iss' => 'https://login.microsoftonline.com/' . self::TENANT . '/v2.0',
                    'tid' => self::TENANT,
                    'preferred_username' => 'Mail@Example.com',
                ], 'none')];
            }
            self::assertSame('https://outlook.office.com/SMTP.Send', $form['scope']);
            self::assertSame('canary-refresh', $form['refresh_token']);
            return [200, json_encode([
                'access_token' => 'canary-fresh',
                'token_type' => 'bearer',
                'scope' => rawurlencode('https://outlook.office.com/SMTP.Send'),
                'expires_in' => '3600',
            ], JSON_THROW_ON_ERROR)];
        });
        $provider = new Microsoft($http, $this->clock());
        $account = new Account('exchange', 'microsoft', 'mail@example.com', 'app-id', 'canary-secret', self::TENANT);
        self::assertStringStartsWith(
            $endpoint . 'authorize?',
            $provider->authorizationUrl($account, self::REDIRECT, 'test-state', 'test-nonce', 'verifier')
        );
        $grant = $provider->exchange($account, self::REDIRECT, 'code', 'verifier', 'test-nonce');
        $refreshed = $provider->refresh($account, $grant->refresh);
        self::assertSame('canary-fresh', $refreshed->access);
        self::assertSame($grant->refresh, $refreshed->refresh);
        self::assertFalse($provider->revoke($grant->refresh));
    }

    public function testMicrosoftRejectsWrongTenantEvenWithCorrectUsername(): void
    {
        $http = $this->createStub(HttpClient::class);
        $http->method('post')->willReturn([200, $this->grant('https://outlook.office.com/SMTP.Send', [
            'iss' => 'https://login.microsoftonline.com/' . self::TENANT . '/v2.0',
            'tid' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
            'preferred_username' => 'mail@example.com',
        ])]);
        $provider = new Microsoft($http, $this->clock());
        $account = new Account('exchange', 'microsoft', 'mail@example.com', 'app-id', 'canary-secret', self::TENANT);
        $this->assertReason('identity', fn () => $provider->exchange($account, self::REDIRECT, 'code', 'verifier', 'test-nonce'));
    }

    #[DataProvider('badResponses')]
    public function testProviderErrorsUseRedactedCategories(int $status, array $response, string $reason): void
    {
        $http = $this->createStub(HttpClient::class);
        $http->method('post')->willReturn([$status, json_encode($response, JSON_THROW_ON_ERROR)]);
        $provider = new Google($http, $this->clock());
        $account = new Account('workspace', 'google', 'mail@example.com', 'app-id', 'canary-secret', 'example.com');
        $this->assertReason($reason, fn () => $provider->exchange($account, self::REDIRECT, 'code', 'verifier', 'test-nonce'));
    }

    public static function badResponses(): array
    {
        $response = ['access_token' => 'canary-access', 'expires_in' => 3600, 'token_type' => 'Bearer'];
        return [
            'error descriptions excluded' => [400, ['error' => 'invalid_grant', 'error_description' => 'canary-secret'], 'reauthorize'],
            'bad client' => [401, ['error' => 'invalid_client'], 'provider_configuration'],
            'retryable outage' => [503, ['error' => 'invalid_grant'], 'provider_unavailable'],
            'missing offline consent' => [200, $response, 'missing_refresh'],
            'scope stripped' => [200, $response + ['refresh_token' => 'canary-refresh', 'scope' => 'openid'], 'reauthorize'],
            'bad bearer' => [200, ['access_token' => "broken\x01token"] + $response, 'provider_unavailable'],
        ];
    }

    private function assertReason(string $reason, callable $work): void
    {
        try {
            $work();
            self::fail('Expected the provider response to be rejected.');
        } catch (OAuthError $error) {
            self::assertSame($reason, $error->reason);
            self::assertStringNotContainsString('canary-', (string) $error);
        }
    }

    private function grant(string $scope, array $overrides = [], string $algorithm = 'RS256'): string
    {
        $claims = $overrides + [
            'iss' => 'https://accounts.google.com',
            'aud' => 'app-id',
            'exp' => self::NOW + 3600,
            'iat' => self::NOW,
            'sub' => 'test-subject',
            'nonce' => 'test-nonce',
            'hd' => 'example.com',
            'email' => 'mail@example.com',
            'email_verified' => true,
        ];
        $jwt = self::base64Url(json_encode(['alg' => $algorithm], JSON_THROW_ON_ERROR)) . '.'
            . self::base64Url(json_encode($claims, JSON_THROW_ON_ERROR)) . '.'
            . ($algorithm === 'none' ? '' : 'fake-signature');
        return json_encode([
            'access_token' => 'canary-access',
            'refresh_token' => 'canary-refresh',
            'token_type' => 'Bearer',
            'scope' => $scope,
            'expires_in' => 3600,
            'id_token' => $jwt,
        ], JSON_THROW_ON_ERROR);
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function clock(): DateTime
    {
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(self::NOW);
        return $clock;
    }
}
