<?php
declare(strict_types=1);

namespace KramKit\Smtp\Block\Adminhtml\Oauth;

use KramKit\Smtp\Model\Guard\Environment;
use KramKit\Smtp\Model\Oauth\CallbackUrl;
use KramKit\Smtp\Model\Oauth\Configuration;
use KramKit\Smtp\Model\Oauth\OAuthError;
use KramKit\Smtp\Model\Oauth\Tokens;
use Magento\Backend\Block\Template;
use Magento\Framework\Phrase;

class Connections extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Configuration $configuration,
        private readonly CallbackUrl $callback,
        private readonly Tokens $tokens,
        private readonly Environment $environment,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function profiles(): array
    {
        $profiles = [];
        foreach ($this->configuration->profiles() as $key => $provider) {
            $profiles[$key] = ['provider' => $provider] + $this->tokens->status($key);
        }
        return $profiles;
    }

    public function callbackUrl(): ?string
    {
        try {
            return $this->callback->get();
        } catch (OAuthError) {
            return null;
        }
    }

    public function canChange(): bool
    {
        return $this->environment->mode() === 'live';
    }

    public function statusLabel(string $status): Phrase
    {
        return match ($status) {
            'connected' => __('Connected'),
            'refresh_due' => __('Refresh due on next connection'),
            'expired' => __('Access token expired. The next connection will attempt refresh.'),
            'refresh_delayed' => __('Refresh temporarily delayed'),
            'reauthorize' => __('Reconnect required'),
            'configuration' => __('Review deployment settings'),
            'provider_configuration' => __('Review provider application credentials and permissions'),
            'storage' => __('Grant storage unavailable'),
            default => __('Disconnected'),
        };
    }
}
