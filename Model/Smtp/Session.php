<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Smtp;

use KramKit\Smtp\Model\Config\Profile;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\Auth\LoginAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\PlainAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/** One TLS session per submission. Keep only the protocol stage, never the transcript. */
final class Session extends EsmtpTransport
{
    private string $stage = 'connection';
    private bool $authenticated = false;
    private bool $encrypted = false;
    private bool $startingTls = false;
    private int $greetingCode = 0;

    public function __construct(#[\SensitiveParameter] Profile $profile, #[\SensitiveParameter] ?string $access = null)
    {
        parent::__construct($profile->host, $profile->port, $profile->security === 'implicit');
        if (method_exists($this, 'setRequireTls')) {
            $this->setRequireTls(true);
        }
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
        if (!$this->encrypted) {
            $this->stage = 'negotiation';
            throw new TransportException('A verified TLS connection is required.', $this->greetingCode);
        }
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
            $this->encrypted = $this->getStream()->isTLS();
            $this->startingTls = false;
            $this->greetingCode = 0;
        }
        $isEhlo = str_starts_with($command, 'EHLO ');
        $isStartTls = $command === "STARTTLS\r\n";
        $isAuth = str_starts_with($command, 'AUTH ');
        if ($isAuth && !$this->encrypted) {
            $this->stage = 'negotiation';
            throw new TransportException('A verified TLS connection is required before SMTP authentication.');
        }
        $this->stage = match (true) {
            $isEhlo, $isStartTls => 'negotiation',
            $isAuth => 'authentication',
            str_starts_with($command, 'MAIL FROM:') => 'sender',
            str_starts_with($command, 'RCPT TO:') => 'recipient',
            $command === "DATA\r\n" => 'data',
            $command === "\r\n.\r\n" => 'confirmation',
            default => $this->stage,
        };
        try {
            $response = parent::executeCommand($command, $codes);
        } catch (TransportExceptionInterface $error) {
            if ($isEhlo && !$this->encrypted && !$this->startingTls) {
                // Keep the EHLO reply if Symfony 6.4 falls back to a plain HELO.
                $this->greetingCode = (int) $error->getCode();
            }
            throw $error;
        }
        if ($isStartTls) {
            if ($this->getStream()->hasPendingData()) {
                throw new TransportException('Unexpected SMTP data before the TLS handshake.');
            }
            $this->startingTls = true;
        } elseif ($isEhlo && $this->startingTls) {
            // Symfony sends this second EHLO only after the verified TLS handshake succeeds.
            $this->encrypted = true;
            $this->startingTls = false;
        }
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
