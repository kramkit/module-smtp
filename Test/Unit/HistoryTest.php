<?php
declare(strict_types=1);

namespace KramKit\Smtp\Test\Unit;

use KramKit\Smtp\Model\History\EmailStudio;
use KramKit\Smtp\Model\History\Policy;
use KramKit\Smtp\Model\History\RecipientKey;
use KramKit\Smtp\Model\History\Recorder;
use KramKit\Smtp\Model\History\Repository;
use KramKit\Smtp\Model\Smtp\Result;
use KramKit\Smtp\Plugin\HistoryTemplate;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Mail\Address;
use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Sales\Api\Data\OrderInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class HistoryTest extends TestCase
{
    public function testRecipientSearchUsesExactLocalPartAndScopedCanonicalDomain(): void
    {
        $key = new RecipientKey($this->encryptor());
        self::assertSame($key->digest(3, 'δοκιμή@Example.test'), $key->digest(3, 'δοκιμή@example.test'));
        self::assertNotSame($key->digest(3, 'Example@example.test'), $key->digest(3, 'example@example.test'));
        self::assertNotSame($key->digest(3, 'example@example.test'), $key->digest(4, 'example@example.test'));
        self::assertNull($key->digest(3, 'example@'));
    }

    public function testRecordUsesAllowlistedEvidenceAndIndexesAllEnvelopeRecipients(): void
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn('30');
        $config->method('isSetFlag')->willReturn(true);
        $policy = new Policy($config);
        $keys = new RecipientKey($this->encryptor());
        $address = new Address('Mail+Sales@Example.test', 'Synthetic recipient');
        $message = $this->createStub(EmailMessageInterface::class);
        $message->method('getTo')->willReturn([$address]);
        $message->method('getCc')->willReturn([new Address('accounts@example.test', '')]);
        $message->method('getBcc')->willReturn([new Address('archive@example.test', '')]);
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('getMessage')->willReturn($message);

        $order = $this->createStub(OrderInterface::class);
        $order->method('getEntityId')->willReturn(91);
        $order->method('getStoreId')->willReturn(2);
        $builder = $this->createStub(TransportBuilder::class);
        $templates = new HistoryTemplate();
        $templates->beforeSetTemplateIdentifier($builder, 'sales_email_order_template');
        $templates->beforeSetTemplateVars($builder, ['order' => $order, 'secret' => 'private template variable']);
        $templates->aroundGetTransport($builder, static fn () => $transport);
        $unrelated = $this->createStub(TransportInterface::class);
        $templates->aroundGetTransport($builder, static fn () => $unrelated);
        self::assertNull($templates->context($unrelated)->orderId);

        $repository = $this->createMock(Repository::class);
        $repository->expects(self::once())->method('append')->willReturnCallback(
            static function (array $data, array $digests, array $links) use ($keys): void {
                self::assertSame(91, $data['order_id']);
                self::assertSame('order', $data['template_class']);
                self::assertSame('none', $data['relay_role']);
                self::assertSame('failed', $data['status']);
                self::assertSame('preflight', $data['stage']);
                self::assertNull($data['smtp_code']);
                self::assertSame([
                    $keys->digest(2, 'Mail+Sales@example.test'), $keys->digest(2, 'accounts@example.test'),
                    $keys->digest(2, 'archive@example.test'),
                ], $digests);
                self::assertSame([], $links);
                self::assertStringNotContainsString('private', json_encode($data, JSON_THROW_ON_ERROR));
            }
        );
        $recorder = new Recorder($policy, $repository, $templates, $keys, $this->createStub(EmailStudio::class), new NullLogger());
        $recorder->record(2, str_repeat('a', 24), 'private role', new Result('private status', 'private reason', 700), 10, $transport);
    }

    public function testHistoryErrorsDoNotAlterDelivery(): void
    {
        $policy = $this->createStub(Policy::class);
        $policy->method('enabled')->willReturn(true);
        $repository = $this->createMock(Repository::class);
        $repository->expects(self::once())->method('append')->willThrowException(new \RuntimeException('Synthetic failure'));
        $recorder = new Recorder($policy, $repository, new HistoryTemplate(), new RecipientKey($this->encryptor()),
            $this->createStub(EmailStudio::class), new NullLogger());
        $recorder->record(1, str_repeat('b', 24), 'primary', new Result('accepted', 'confirmation', 250), 12);
        $recorder->record(1, 'foreign header', 'primary', new Result('accepted', 'confirmation', 250), 12);
    }

    private function encryptor(): EncryptorInterface
    {
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('hash')->willReturnCallback(static fn (string $data): string => hash_hmac(
            'sha256',
            $data,
            'history-fixture-only'
        ));
        return $encryptor;
    }
}
