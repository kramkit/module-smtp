<?php
declare(strict_types=1);

namespace KramKit\Smtp\Controller\Adminhtml\History;

use KramKit\Smtp\Model\History\AdminAccess;
use KramKit\Smtp\Model\History\Repository;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;

class Purge extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Smtp::retention';

    public function __construct(
        Action\Context $context,
        private readonly AdminAccess $access,
        private readonly Repository $repository
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed('KramKit_Smtp::history');
    }

    public function execute(): Redirect
    {
        try {
            $removed = $this->repository->purge(array_keys($this->access->stores()));
            $this->messageManager->addSuccessMessage(__('Deleted %1 expired transport observations and %2 expired receipts.',
                $removed['attempts'], $removed['receipts']));
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('Expired SMTP history could not be cleared.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }
}
