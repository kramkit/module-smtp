<?php
declare(strict_types=1);

namespace KramKit\Smtp\Test\Unit;

use KramKit\Smtp\Model\Config\Profile;
use KramKit\Smtp\Model\Config\Profiles;
use KramKit\Smtp\Model\Config\Routing;
use KramKit\Smtp\Model\Delivery;
use KramKit\Smtp\Model\Diagnostics;
use KramKit\Smtp\Model\Smtp\Relay;
use KramKit\Smtp\Model\Smtp\Result;
use KramKit\Smtp\Plugin\RouteMessage;
use KramKit\Smtp\Plugin\TemplateScope;
use Magento\Email\Model\Transport;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\MailException;
use Magento\Framework\Mail\EmailMessage;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Mime\Email;

final class RoutingTest extends TestCase
{
    private function store(): StoreInterface
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(3);
        $store->method('getCode')->willReturn('north');
        return $store;
    }

    private function profile(int $port = 587): Profile
    {
        return new Profile('smtp.example.test', $port, 'starttls', 'plain', 'operator', 'test-secret', 5);
    }

    private function environment(): \KramKit\Smtp\Model\Guard\Environment
    {
        $environment = $this->createStub(\KramKit\Smtp\Model\Guard\Environment::class);
        $environment->method('mode')->willReturn('live');
        return $environment;
    }

    private function routing(): Routing
    {
        $routing = $this->createStub(Routing::class);
        $routing->method('route')->willReturn(['primary' => $this->profile(), 'standby' => $this->profile(2525)]);
        $routing->method('selection')->willReturn(['primary' => 'main', 'standby' => 'backup']);
        $routing->method('logSuccess')->willReturn(true);
        return $routing;
    }

    private function delivery(Relay $relay, LoggerInterface $logger): Delivery
    {
        return new Delivery(
            $this->routing(),
            $relay,
            $logger,
            $this->createStub(\KramKit\Smtp\Model\History\Recorder::class),
            $this->createStub(\KramKit\Smtp\Model\Outbox\Submission::class)
        );
    }

    private function transport(): Transport
    {
        $message = $this->createStub(EmailMessage::class);
        $message->method('getSymfonyMessage')->willReturn(
            (new Email())->from('sender@example.test')->to('recipient@example.test')->text('Confidential')
        );
        $transport = $this->createStub(Transport::class);
        $transport->method('getMessage')->willReturn($message);
        return $transport;
    }

    public function testOfflineInspectionNeverConnectsOrPrintsSecrets(): void
    {
        $relay = $this->createMock(Relay::class);
        $relay->expects(self::never())->method('run');
        $report = (new Diagnostics($this->routing(), $relay, $this->environment()))->inspect($this->store(), false);
        self::assertSame('configured', $report['status']);
        self::assertSame('backup', $report['relays']['standby']['profile']);
        foreach (['test-secret', 'operator', 'smtp.example.test'] as $secret) {
            self::assertStringNotContainsString($secret, json_encode($report, JSON_THROW_ON_ERROR));
        }
    }

    public function testProbeChecksBothRelaysWithoutMessage(): void
    {
        $relay = $this->createMock(Relay::class);
        $relay->expects(self::exactly(2))->method('run')->willReturnCallback(
            static function (Profile $profile, ?\Symfony\Component\Mime\Message $message = null): Result {
                self::assertNull($message);
                return $profile->port === 587
                    ? new Result('authenticated', 'ready')
                    : new Result('authentication_failed', 'authentication', 535);
            }
        );
        $report = (new Diagnostics($this->routing(), $relay, $this->environment()))->inspect($this->store(), true);
        self::assertFalse($report['ok']);
        self::assertSame('authentication_failed', $report['relays']['standby']['status']);
    }

    public function testStandbyAfterConnectionFailureAndLoggingOutage(): void
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('log')->willThrowException(new \RuntimeException('Disk unavailable'));
        $relay = $this->createMock(Relay::class);
        $ports = [];
        $relay->expects(self::exactly(2))->method('run')->willReturnCallback(
            static function (Profile $profile) use (&$ports): Result {
                $ports[] = $profile->port;
                return $profile->port === 587
                    ? new Result('connection_failed', 'connection')
                    : new Result('accepted', 'confirmation', 250);
            }
        );
        ($this->delivery($relay, $logger))->submit($this->transport(), $this->store());
        self::assertSame([587, 2525], $ports);
    }

    public static function terminalResults(): array
    {
        return [
            ['authentication_failed', 'authentication', 535],
            ['negotiation_failed', 'negotiation', null],
            ['rejected', 'connection', 554],
            ['temporary_failure', 'recipient', 451],
            ['rejected', 'recipient', 550],
            ['uncertain', 'confirmation', null],
            ['submission_failed', 'sender', null],
        ];
    }

    #[DataProvider('terminalResults')]
    public function testNoFailoverOnTerminalResult(string $status, string $stage, ?int $code): void
    {
        $relay = $this->createMock(Relay::class);
        $relay->expects(self::once())->method('run')->willReturn(new Result($status, $stage, $code));
        $this->expectException(MailException::class);
        if ($status === 'uncertain') {
            $this->expectExceptionMessage('acceptance is unknown');
        }
        ($this->delivery($relay, new NullLogger()))->submit($this->transport(), $this->store());
    }

    public function testNoSecondSendAfterAcceptance(): void
    {
        $relay = $this->createMock(Relay::class);
        $relay->expects(self::once())->method('run')->willReturn(new Result('accepted', 'confirmation', 250));
        ($this->delivery($relay, new NullLogger()))->submit($this->transport(), $this->store());
    }

    public function testNativeTransportPassesThroughOnce(): void
    {
        $scope = $this->createStub(TemplateScope::class);
        $scope->method('store')->willReturn($this->store());
        $routing = $this->createStub(Routing::class);
        $routing->method('enabled')->willReturn(false);
        $delivery = $this->createMock(Delivery::class);
        $delivery->expects(self::never())->method('submit');
        $count = 0;
        (new RouteMessage($scope, $routing, $delivery))->aroundSendMessage(
            $this->transport(),
            static function () use (&$count): void { $count++; }
        );
        self::assertSame(1, $count);
    }

    public function testDisabledStoreSuppressesBothTransports(): void
    {
        $scope = $this->createStub(TemplateScope::class);
        $scope->method('store')->willReturn($this->store());
        $routing = $this->createStub(Routing::class);
        $routing->method('enabled')->willReturn(true);
        $routing->method('disabled')->willReturn(true);
        $delivery = $this->createMock(Delivery::class);
        $delivery->expects(self::never())->method('submit');
        (new RouteMessage($scope, $routing, $delivery))->aroundSendMessage(
            $this->transport(),
            static fn () => self::fail('Disabled store reached the native transport')
        );
    }

    public function testBuilderReusedAfterExceptionDoesNotLeakScope(): void
    {
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getStore')->with(null)->willReturn($this->store());
        $scope = new TemplateScope($stores);
        $builder = $this->createStub(TransportBuilder::class);
        $scope->beforeSetTemplateOptions($builder, ['store' => 7]);
        try {
            $scope->aroundGetTransport($builder, static fn () => throw new \LogicException('Template failure'));
            self::fail('Exception should propagate');
        } catch (\LogicException) {
            $transport = $scope->aroundGetTransport($builder, fn () => $this->transport());
            self::assertSame('north', $scope->store($transport)->getCode());
        }
    }

    public function testProfileCannotBeUsedOutsideItsStore(): void
    {
        $deployment = $this->createMock(DeploymentConfig::class);
        $deployment->expects(self::once())->method('get')->with('kramkit_smtp/profiles/main/stores')->willReturn(['south']);
        $this->expectException(\InvalidArgumentException::class);
        (new Profiles($deployment, $this->createStub(\KramKit\Smtp\Model\Config\ManagedProfiles::class),
            $this->createStub(\KramKit\Smtp\Model\Oauth\Configuration::class)))->get('main', 'north');
    }

    public function testRejectDuplicateEndpointsBeforeSending(): void
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn('main');
        $profiles = $this->createStub(Profiles::class);
        $profiles->method('get')->willReturn($this->profile());
        $this->expectException(\InvalidArgumentException::class);
        (new Routing($config, $profiles))->route($this->store());
    }

    public function testMissingStandbySecretProducesScopedRemediation(): void
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn(true);
        $config->method('getValue')->willReturnCallback(
            static fn (string $path) => str_ends_with($path, '/primary') ? 'main' : 'backup'
        );
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturnCallback(static function (string $path, mixed $default = null) {
            $values = [
                'stores' => ['north'], 'username' => 'operator', 'password' => 'test-secret',
                'host' => 'smtp.example.test', 'security' => 'starttls', 'port' => '587', 'auth' => 'plain',
            ];
            return str_ends_with($path, '/backup/password') ? '' : ($values[basename($path)] ?? $default);
        });
        $relay = $this->createMock(Relay::class);
        $relay->expects(self::never())->method('run');
        $diagnostics = new Diagnostics(new Routing($config, new Profiles($deployment, $this->createStub(\KramKit\Smtp\Model\Config\ManagedProfiles::class),
            $this->createStub(\KramKit\Smtp\Model\Oauth\Configuration::class))), $relay, $this->environment());
        $row = $diagnostics->inspect($this->store(), true);
        self::assertSame('standby', $row['role']);
        self::assertSame('missing_secret', $row['reason']);
        self::assertStringContainsString('Standby', $row['guidance']);
        self::assertStringNotContainsString('test-secret', json_encode($row, JSON_THROW_ON_ERROR));
    }

    public function testTraceLinksLogAndCloneWithoutExposingCustomerData(): void
    {
        $transport = $this->transport();
        $original = $transport->getMessage()->getSymfonyMessage();
        $original->getHeaders()->addTextHeader('X-PM-Metadata-kramkit-delivery', 'provider-token');
        $relay = $this->createMock(Relay::class);
        $reference = '';
        $relay->expects(self::once())->method('run')->willReturnCallback(
            static function (Profile $profile, \Symfony\Component\Mime\Message $message) use (&$reference): Result {
                $headers = $message->getHeaders();
                self::assertSame('provider-token', $headers->get('X-PM-Metadata-kramkit-delivery')->getBodyAsString());
                $reference = $headers->get('X-KramKit-Submission-Id')->getBodyAsString();
                return new Result('accepted', 'confirmation', 250);
            }
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('log')->willReturnCallback(
            static function ($level, $message, array $context) use (&$logged): void {
                $logged = $context;
            }
        );
        ($this->delivery($relay, $logger))->submit($transport, $this->store());
        self::assertMatchesRegularExpression('/^[a-f0-9]{24}$/', $reference);
        self::assertSame($reference, $logged['submission_id']);
        self::assertFalse($original->getHeaders()->has('X-KramKit-Submission-Id'));
        foreach (['@example.test', 'Confidential', 'provider-token', 'test-secret'] as $value) {
            self::assertStringNotContainsString($value, json_encode($logged, JSON_THROW_ON_ERROR));
        }
    }

    public function testProfileNeverPrintsCredentialsInDebugOrJson(): void
    {
        $profile = $this->profile();
        foreach (['operator', 'test-secret'] as $value) {
            self::assertStringNotContainsString($value, print_r($profile, true));
            self::assertStringNotContainsString($value, json_encode($profile, JSON_THROW_ON_ERROR));
        }
    }

    public static function invalidSettings(): array
    {
        return [
            ['host', 'ssl://example.test'], ['host', "mail.example.test\r\n"], ['port', 0], ['port', 65536],
            ['auth', 'none'], ['security', 'opportunistic'], ['username', ''], ['password', ''],
            ['password', '#env(UNKNOWN)'], ['timeout', 0], ['timeout', 61],
        ];
    }

    #[DataProvider('invalidSettings')]
    public function testInvalidProfile(string $field, string|int $value): void
    {
        $data = [
            'host' => 'smtp.example.test', 'port' => 587, 'security' => 'starttls', 'auth' => 'plain',
            'username' => 'operator', 'password' => 'test-secret', 'timeout' => 5,
        ];
        $data[$field] = $value;
        $this->expectException(\InvalidArgumentException::class);
        new Profile(...$data);
    }
}
