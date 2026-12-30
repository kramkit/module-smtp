<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Outbox;

use Magento\Framework\Encryption\EncryptorInterface;
use Symfony\Component\Mime\Address;

class RecipientProof
{
    public function __construct(private readonly EncryptorInterface $encryptor)
    {
    }

    public function sign(
        EventKind $kind,
        int $entity,
        int $order,
        int $store,
        #[\SensitiveParameter] string $address
    ): string {
        // Address also accepts UTF-8 addresses supported by Magento's mail library.
        $normalized = (new Address($address))->getEncodedAddress();
        return $this->encryptor->hash("kramkit-smtp-outbox\n{$kind->value}\n$entity\n$order\n$store\n$normalized");
    }
}
