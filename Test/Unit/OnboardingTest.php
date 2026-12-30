<?php
declare(strict_types=1);

namespace KramKit\Smtp\Test\Unit;

use KramKit\Smtp\Model\Config\ManagedProfiles;
use KramKit\Smtp\Model\Config\Profile;
use KramKit\Smtp\Model\Config\Profiles;
use KramKit\Smtp\Model\Config\RouteError;
use KramKit\Smtp\Model\Config\Routing;
use KramKit\Smtp\Model\Guard\Environment;
use KramKit\Smtp\Model\Oauth\Configuration;
use KramKit\Smtp\Model\Oauth\OAuthError;
use KramKit\Smtp\Model\Oauth\Tokens;
use KramKit\Smtp\Model\Onboarding\DnsRecords;
use KramKit\Smtp\Model\Onboarding\Recipes;
use KramKit\Smtp\Model\Onboarding\SenderChecks;
use KramKit\Smtp\Model\Smtp\Relay;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OnboardingTest extends TestCase
{
    private function settings(array $values): DeploymentConfig
    {
        $config = $this->createStub(DeploymentConfig::class);
        $config->method('get')->willReturnCallback(static fn ($path, $default = null) => $values[$path] ?? $default);
        return $config;
    }

    public function testSinkStartsWithAnEmptyMessageAndAnExactRecipient(): void
    {
        $policy = new Environment($this->settings([
            'kramkit_smtp/policy' => 'sink',
            'kramkit_smtp/sink_sender' => 'tester@example.test',
            'kramkit_smtp/sink_recipient' => 'sandbox@example.test',
        ]), $this->createStub(Profiles::class));
        $message = $policy->sinkMessage('fixture');
        self::assertSame('sink', $policy->mode());
        self::assertSame('sandbox@example.test', $message->getTo()[0]->getAddress());
        self::assertSame([], $message->getBcc());
        self::assertSame([], $message->getCc());
        self::assertSame([], $message->getAttachments());
        self::assertStringContainsString('fixture', $message->getTextBody());
    }

    public function testUnknownDeploymentPolicyBlocks(): void
    {
        $config = $this->settings(['kramkit_smtp/policy' => 'typo']);
        self::assertSame('block', (new Environment($config, $this->createStub(Profiles::class)))->mode());
    }

    public function testCustomEndpointsRequireDeploymentApproval(): void
    {
        $recipes = new Recipes($this->settings(['kramkit_smtp/custom_hosts' => ['allowed.example.test']]));
        $custom = ['recipe' => 'custom', 'port' => 587, 'security' => 'starttls', 'auth' => 'login'];
        $recipes->validate(['host' => 'allowed.example.test'] + $custom);
        $this->expectException(LocalizedException::class);
        $recipes->validate(['host' => 'other.example.test'] + $custom);
    }

    public function testProviderRecipesAreBoundToTheirEndpoints(): void
    {
        $recipes = new Recipes($this->settings([]));
        foreach ($recipes->all() as $name => [$label, $host]) {
            if ($name !== 'custom') {
                $data = ['recipe' => $name, 'host' => $host, 'port' => 587, 'security' => 'starttls',
                    'auth' => 'plain', 'username' => 'apikey'];
                $recipes->validate($data);
                self::assertNotEmpty($label);
            }
        }
        $this->expectException(LocalizedException::class);
        $recipes->validate(['host' => 'other.example.test'] + $data);
    }

    public function testProfileRejectsPasswordMixedWithClientIdentifier(): void
    {
        $config = $this->settings([
            'kramkit_smtp/profiles/main/stores' => ['default'],
            'kramkit_smtp/profiles/main/auth' => 'plain',
            'kramkit_smtp/profiles/main/client_id' => 'app',
        ]);
        $this->expectException(RouteError::class);
        $this->expectExceptionMessage('mixed_credentials');
        (new Profiles($config, $this->createStub(ManagedProfiles::class), new Configuration($config)))
            ->get('main', 'default');
    }

    public function testDnsDistinguishesSenderAndEnvelopeWithoutDisclosingAddresses(): void
    {
        $routing = $this->createStub(Routing::class);
        $routing->method('value')->willReturnMap([
            ['trans_email/ident_sales/email', 2, 'private@Shop.example.test'],
            ['system/smtp/set_return_path', 2, '2'],
            ['system/smtp/return_path_email', 2, 'returns@bounce.example.test'],
        ]);
        $dns = $this->createMock(DnsRecords::class);
        $dns->expects(self::exactly(3))->method('txt')->willReturnMap([
            ['bounce.example.test', ['v=spf1 -all', 'v=spf1 ~all']],
            ['_dmarc.shop.example.test', ['v=DMARC1; p=reject']],
            ['mail._domainkey.shop.example.test', ['v=DKIM1; k=rsa; p=']],
        ]);
        $answer = (new SenderChecks($routing, $dns))->inspect(2, 'sales', 'mail');
        self::assertSame('different', $answer['domain_comparison']);
        self::assertSame('multiple', $answer['spf']);
        self::assertSame('observed', $answer['dmarc']);
        self::assertSame('revoked', $answer['dkim']);
        self::assertSame('unverified', $answer['provider_authorization']);
        self::assertStringNotContainsString('@', json_encode($answer, JSON_THROW_ON_ERROR));
    }

    public function testFailedDnsResolutionDoesNotMeanAbsent(): void
    {
        $routing = $this->createStub(Routing::class);
        $routing->method('value')->willReturn('sender@example.test');
        $dns = $this->createStub(DnsRecords::class);
        $dns->method('txt')->willReturnOnConsecutiveCalls(null, []);
        $answer = (new SenderChecks($routing, $dns))->inspect(1, 'general', null);
        self::assertSame('resolver_error', $answer['spf']);
        self::assertSame('not_observed', $answer['dmarc']);
        self::assertSame('selector_required', $answer['dkim']);
    }

    public function testInvalidSelectorNeverReachesResolver(): void
    {
        $dns = $this->createMock(DnsRecords::class);
        $dns->expects(self::never())->method('txt');
        $this->expectException(\InvalidArgumentException::class);
        (new SenderChecks($this->createStub(Routing::class), $dns))->inspect(2, 'general', 'mail..');
    }

    public function testStructuredLogsCannotSerializeOAuthCredentials(): void
    {
        $account = new \KramKit\Smtp\Model\Oauth\Account(
            'main', 'google', 'mail@example.test', 'client', 'synthetic-secret', 'domain.example.test'
        );
        $grant = new \KramKit\Smtp\Model\Oauth\Grant('synthetic-access', 'synthetic-refresh', 12345);
        self::assertSame('[{"provider":"google"},{"expires_at":12345}]', json_encode([$account, $grant], JSON_THROW_ON_ERROR));
    }

    public static function outages(): array
    {
        return [
            ['busy', 'temporary_failure'], ['provider_unavailable', 'temporary_failure'],
            ['reauthorize', 'authentication_failed'], ['provider_configuration', 'authentication_failed'],
        ];
    }

    #[DataProvider('outages')]
    public function testRefreshFailuresPrecedeSmtp(string $reason, string $expected): void
    {
        $tokens = $this->createStub(Tokens::class);
        $tokens->method('access')->willThrowException(new OAuthError($reason));
        $profile = new Profile('smtp.gmail.com', 587, 'starttls', 'google', 'mail@example.test', '', 3, 'fixture');
        $result = (new Relay($tokens))->run($profile);
        self::assertSame($expected, $result->status);
        self::assertSame('oauth', $result->stage);
        self::assertFalse($result->canUseStandby());
    }
}
