<?php
declare(strict_types=1);

namespace KramKit\Smtp\Controller\Adminhtml\Route;

use KramKit\Smtp\Model\Onboarding\TestDelivery;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use KramKit\Smtp\Model\OperatorError;

class Test extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Smtp::test';

    public function __construct(Action\Context $context, private readonly TestDelivery $tests, private readonly Session $auth)
    {
        parent::__construct($context);
    }

    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed('KramKit_Smtp::config');
    }

    public function execute()
    {
        $pending = $this->auth->getData('smtp_test_preview');
        $this->auth->unsetData('smtp_test_preview');
        try {
            $post = $this->getRequest()->getPostValue();
            $actor = (int) $this->auth->getUser()->getId();
            if (($post['step'] ?? '') === 'preview') {
                $preview = $this->tests->preview((string) $post['store'], (string) $post['to']);
                $this->auth->setData('smtp_test_preview', ['message' => $preview, 'actor' => $actor,
                    'until' => time() + 300, 'nonce' => bin2hex(random_bytes(24))]);
            } elseif (($post['step'] ?? '') === 'confirm' && $pending && $pending['actor'] === $actor
                && $pending['until'] > time() && hash_equals($pending['nonce'], (string) ($post['nonce'] ?? ''))
            ) {
                $status = $this->tests->send($pending['message'], $actor);
                if ($status === 'accepted') {
                    $this->messageManager->addSuccessMessage(__('The relay accepted the test. Check the authorized mailbox.'));
                } else {
                    $this->messageManager->addWarningMessage(__('Test status is %1. Check the provider before retrying.', $status));
                }
            } elseif (($post['step'] ?? '') !== 'cancel') {
                throw new OperatorError(__('Preview this test before confirming it.'));
            }
        } catch (OperatorError $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('The test could not be verified. Check the audit before retrying.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }
}
