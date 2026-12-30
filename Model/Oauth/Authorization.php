<?php
declare(strict_types=1);

namespace KramKit\Smtp\Model\Oauth;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\Stdlib\DateTime\DateTime;

class Authorization
{
    private const PENDING = 'kramkit_smtp_oauth_pending';
    private const LIFETIME = 600;

    public function __construct(
        private readonly Session $session,
        private readonly Configuration $configuration,
        private readonly CallbackUrl $callback,
        private readonly Tokens $tokens,
        private readonly DateTime $clock
    ) {
    }

    public function start(string $key): string
    {
        $session = $this->sessionBinding();
        $account = $this->configuration->get($key);
        $redirect = $this->callback->get();
        $state = bin2hex(random_bytes(32));
        $nonce = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        $this->session->setData(self::PENDING, [
            'profile' => $key,
            'binding' => $account->binding(),
            'session' => $session,
            'generation' => $this->tokens->generation($account),
            'state' => hash('sha256', $state),
            'nonce' => $nonce,
            'verifier' => $verifier,
            'redirect' => $redirect,
            'expires_at' => $this->clock->gmtTimestamp() + self::LIFETIME,
        ]);
        return $this->tokens->provider($account)->authorizationUrl($account, $redirect, $state, $nonce, $verifier);
    }

    public function complete(
        #[\SensitiveParameter] mixed $state,
        #[\SensitiveParameter] mixed $code,
        bool $denied
    ): void {
        $attempt = $this->session->getData(self::PENDING);
        if (!is_array($attempt) || !is_string($state) || !preg_match('/^[a-f0-9]{64}$/D', $state)
            || !hash_equals($attempt['state'], hash('sha256', $state))
        ) {
            throw new OAuthError('state');
        }
        $this->session->unsetData(self::PENDING);
        if ($attempt['session'] !== $this->sessionBinding()
            || $attempt['expires_at'] <= $this->clock->gmtTimestamp()
            || $attempt['redirect'] !== $this->callback->get()
        ) {
            throw new OAuthError('state');
        }
        $account = $this->configuration->get($attempt['profile']);
        if ($attempt['binding'] !== $account->binding()) {
            throw new OAuthError('state');
        }
        if ($denied) {
            throw new OAuthError('denied');
        }
        if (!is_string($code) || strlen($code) > 4096 || !preg_match('/^[!-~]+$/D', $code)) {
            throw new OAuthError('state');
        }
        $this->tokens->authorize(
            $account,
            $attempt['generation'],
            $attempt['redirect'],
            $code,
            $attempt['verifier'],
            $attempt['nonce']
        );
    }

    private function sessionBinding(): string
    {
        $user = $this->session->getUser();
        $session = $this->session->getSessionId();
        if (!$user || !$user->getId() || !is_string($session) || $session === '') {
            throw new OAuthError('state');
        }
        return hash('sha256', $user->getId() . "\0" . $session);
    }
}
