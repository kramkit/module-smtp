<?php
declare(strict_types=1);

namespace KramKit\Smtp\Plugin;

use KramKit\Smtp\Model\History\EmailStudio;

class HistoryStudioRepository
{
    public function __construct(private readonly EmailStudio $studio)
    {
    }

    public function afterStart(object $subject, array $result, #[\SensitiveParameter] array $rows): array
    {
        $this->studio->register($result, $rows);
        return $result;
    }

    public function afterProvider(
        object $subject,
        mixed $result,
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $email,
        string $status,
        string $provider = 'postmark'
    ): mixed {
        $this->studio->observeReceipt($token, $email, $status, $provider);
        return $result;
    }
}
