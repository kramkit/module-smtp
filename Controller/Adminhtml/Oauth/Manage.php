<?php
declare(strict_types=1);

namespace KramKit\Smtp\Controller\Adminhtml\Oauth;

use KramKit\Smtp\Model\Oauth\OAuthError;
use Magento\Backend\App\Action;
use Magento\Framework\Controller\Result\Redirect;

abstract class Manage extends Action
{
    public const ADMIN_RESOURCE = 'KramKit_Smtp::oauth';

    protected function redirect(?string $providerUrl = null): Redirect
    {
        /** @var Redirect $result */
        $result = $this->resultFactory->create(\Magento\Framework\Controller\ResultFactory::TYPE_REDIRECT);
        $result->setHttpResponseCode(303);
        $result->setHeader('Cache-Control', 'no-store', true);
        $result->setHeader('Referrer-Policy', 'no-referrer', true);
        return $providerUrl === null
            ? $result->setPath('kramkit_smtp/oauth/index', ['_secure' => true])
            : $result->setUrl($providerUrl);
    }

    protected function showError(#[\SensitiveParameter] \Throwable $error): void
    {
        $reason = $error instanceof OAuthError ? $error->reason : null;
        $this->messageManager->addErrorMessage(match ($reason) {
            'blocked' => __('OAuth changes are blocked by the environment policy.'),
            'configuration' => __('Review this profile’s deployment settings.'),
            'provider_configuration' => __('Review the OAuth application credentials and permissions at the provider.'),
            'reauthorize' => __('Connect the profile again and grant the required SMTP access.'),
            'redirect' => __('Configure the canonical HTTPS Admin URL and register the displayed redirect URI.'),
            'identity' => __('Sign in with the mailbox and organization configured for this profile.'),
            'missing_refresh' => __('The provider did not grant offline access. Review consent and connect again.'),
            'state' => __('Start a new connection from this Admin session. Finish any other connection first.'),
            'denied' => __('The provider did not complete authorization. Review its consent policy and try again.'),
            'storage' => __('Review grant storage and the Magento encryption key.'),
            'provider_unavailable' => __('The provider did not return usable credentials. Try again shortly.'),
            'busy' => __('This profile is busy. Try again shortly.'),
            default => __('The SMTP OAuth operation could not be completed.'),
        });
    }
}
