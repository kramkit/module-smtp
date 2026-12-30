<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\History;

use Magento\Framework\Encryption\EncryptorInterface;

class RecipientKey
{
    public function __construct(private readonly EncryptorInterface $encryptor)
    {
    }

    public function digest(int $storeId, #[\SensitiveParameter] string $email): ?string
    {
        if (strlen($email) > 320 || !mb_check_encoding($email, 'UTF-8')) {
            return null;
        }

        $at = strrpos($email, '@');
        if ($at === false || $at === 0 || $at === strlen($email) - 1) {
            return null;
        }
        $domain = mb_strtolower(substr($email, $at + 1), 'UTF-8');
        $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) : false;
        $canonical = substr($email, 0, $at + 1) . ($ascii ?: $domain);
        if (!filter_var($canonical, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE)) {
            return null;
        }

        return $this->encryptor->hash('kramkit:smtp:recipient:' . $storeId . ':' . $canonical);
    }
}
