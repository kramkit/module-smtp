<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Smtp;

use KramKit\Smtp\Model\Config\Profile;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\Auth\LoginAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\PlainAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/** One TLS session per submission. Keep only the protocol stage, never the transcript. */
final class Session extends EsmtpTransport
{
    private string $stage = 'connection';
    private bool $authenticated = false;

    public function __construct(#[\SensitiveParameter] Profile $profile, #[\SensitiveParameter] ?string $access = null)
    {
        parent::__construct($profile->host, $profile->port, $profile->security === 'implicit');
        $this->setRequireTls(true);
        // This is a fresh, single-use session. Do not let a liveness check reconnect before MAIL.
        $this->setPingThreshold(PHP_INT_MAX);
        $this->setAuthenticators([match ($profile->auth) {
            'login' => new LoginAuthenticator(),
            'plain' => new PlainAuthenticator(),
            'google', 'microsoft' => new XOAuth2Authenticator(),
        }]);
        $this->setUsername($profile->username());
        $this->setPassword($access ?? $profile->password());
        $this->getStream()->setTimeout($profile->timeout)->setStreamOptions(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]]);
    }

    public function start(): void
    {
        parent::start();
        // Symfony can open a session without AUTH when the relay omits the capability.
        if (!$this->authenticated) {
            $this->stage = 'authentication';
            throw new TransportException('SMTP authentication was not confirmed.');
        }
        $this->stage = 'ready';
    }

    public function executeCommand(#[\SensitiveParameter] string $command, array $codes): string
    {
        if (str_starts_with($command, 'HELO ')) {
            $this->authenticated = false;
        }
        $this->stage = match (true) {
            str_starts_with($command, 'EHLO '), $command === "STARTTLS\r\n" => 'negotiation',
            str_starts_with($command, 'AUTH ') => 'authentication',
            str_starts_with($command, 'MAIL FROM:') => 'sender',
            str_starts_with($command, 'RCPT TO:') => 'recipient',
            $command === "DATA\r\n" => 'data',
            $command === "\r\n.\r\n" => 'confirmation',
            default => $this->stage,
        };
        $response = parent::executeCommand($command, $codes);
        if ($codes === [235] && $this->stage === 'authentication') {
            $this->authenticated = true;
        }
        if ($command === "DATA\r\n") {
            $this->stage = 'body';
        }
        return $response;
    }

    public function stage(): string
    {
        return $this->stage;
    }
}
