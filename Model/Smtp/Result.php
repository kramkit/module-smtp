<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Smtp;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

final readonly class Result
{
    public function __construct(public string $status, public string $stage, public ?int $code = null)
    {
    }

    public static function failure(string $stage, #[\SensitiveParameter] \Throwable $exception): self
    {
        $code = $exception instanceof TransportExceptionInterface ? (int) $exception->getCode() : 0;
        if ($stage === 'negotiation' && !$code && $exception->getPrevious() instanceof TransportExceptionInterface) {
            $code = (int) $exception->getPrevious()->getCode();
        }
        $code = $code >= 400 && $code <= 599 ? $code : null;
        $status = match (true) {
            $code >= 400 && $code < 500 => 'temporary_failure',
            $stage === 'authentication' => 'authentication_failed',
            $stage === 'negotiation' => 'negotiation_failed',
            $code >= 500 => 'rejected',
            $stage === 'connection' => 'connection_failed',
            in_array($stage, ['body', 'confirmation'], true) => 'uncertain',
            default => 'submission_failed',
        };
        return new self($status, $stage, $code);
    }

    public function canUseStandby(): bool
    {
        return $this->stage === 'connection'
            && in_array($this->status, ['connection_failed', 'temporary_failure'], true);
    }

    public function fields(): array
    {
        return ['status' => $this->status, 'stage' => $this->stage, 'smtp_code' => $this->code];
    }
}
