<?php
declare(strict_types=1);

namespace KramKit\Smtp\Controller\Adminhtml\Oauth;

use KramKit\Smtp\Model\Guard\Environment;
use KramKit\Smtp\Model\Oauth\Authorization;
use KramKit\Smtp\Model\Oauth\OAuthError;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;

class Connect extends Manage implements HttpPostActionInterface
{
    public function __construct(
        Context $context,
        private readonly Authorization $authorization,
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
            return $this->redirect($this->authorization->start($key));
        } catch (\Throwable $error) {
            $this->showError($error);
            return $this->redirect();
        }
    }
}
