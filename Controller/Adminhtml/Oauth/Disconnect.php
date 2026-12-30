<?php
declare(strict_types=1);

namespace KramKit\Smtp\Controller\Adminhtml\Oauth;

use KramKit\Smtp\Model\Guard\Environment;
use KramKit\Smtp\Model\Oauth\OAuthError;
use KramKit\Smtp\Model\Oauth\Tokens;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;

class Disconnect extends Manage implements HttpPostActionInterface
{
    public function __construct(
        Context $context,
        private readonly Tokens $tokens,
        private readonly Environment $environment
    )
    {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        try {
            if ($this->environment->mode() !== 'live') {
                throw new OAuthError('blocked');
            }
            $key = $this->getRequest()->getPost('profile');
            if (!is_string($key) || !$this->getRequest()->isSecure()) {
                throw new OAuthError(is_string($key) ? 'redirect' : 'configuration');
            }
            if ($this->tokens->disconnect($key)) {
                $this->messageManager->addSuccessMessage(__('OAuth disconnected and provider access revoked.'));
            } else {
                $this->messageManager->addNoticeMessage(__('OAuth disconnected in Magento. Review and revoke the application’s consent at the provider.'));
            }
        } catch (\Throwable $error) {
            $this->showError($error);
        }
        return $this->redirect();
    }
}
