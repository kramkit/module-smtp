<?php
declare(strict_types=1);

namespace KramKit\Smtp\Controller\Adminhtml\Profile;

use KramKit\Smtp\Model\Config\ManagedProfiles;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use KramKit\Smtp\Model\OperatorError;

class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Smtp::profiles';

    public function __construct(Action\Context $context, private readonly ManagedProfiles $profiles, private readonly Session $auth)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            $this->profiles->save((array) $this->getRequest()->getPostValue(), (int) $this->auth->getUser()->getId());
            $this->messageManager->addSuccessMessage(__('Profile saved. Check the connection before enabling the route.'));
        } catch (OperatorError $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('Unable to save the profile. Check its settings and revision.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }
}
