<?php
declare(strict_types=1);

namespace KramKit\Smtp\Controller\Adminhtml\Oauth;

use KramKit\Smtp\Model\Guard\Environment;
use KramKit\Smtp\Model\Oauth\Authorization;
use KramKit\Smtp\Model\Oauth\CallbackUrl;
use KramKit\Smtp\Model\Oauth\OAuthError;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;

class Callback extends Manage implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        private readonly Authorization $authorization,
        private readonly CallbackUrl $callback,
        private readonly Environment $environment
    ) {
        parent::__construct($context);
    }

    public function _processUrlKeys(): bool
    {
        // This is the registered provider callback. The current Admin session, ACL, and
        // single-use OAuth state secure the GET without a Magento form key in the redirect URI.
        $this->getResponse()->setHeader('Cache-Control', 'no-store', true);
        $this->getResponse()->setHeader('Referrer-Policy', 'no-referrer', true);
        return $this->getRequest()->isGet();
    }

    public function execute(): Redirect
    {
        try {
            if ($this->environment->mode() !== 'live') {
                throw new OAuthError('blocked');
            }
            $request = $this->getRequest();
            if (!$this->callback->matches($request)) {
                throw new OAuthError('redirect');
            }
            $this->authorization->complete(
                $request->getQuery('state'),
                $request->getQuery('code'),
                $request->getQuery('error') !== null
            );
            $this->messageManager->addSuccessMessage(__('OAuth connected. Check the saved SMTP connection to verify provider SMTP access.'));
        } catch (\Throwable $error) {
            $this->showError($error);
        }
        return $this->redirect();
    }
}
