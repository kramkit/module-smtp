<?php
declare(strict_types=1);

namespace KramKit\Smtp\Controller\Adminhtml\History;

use KramKit\Smtp\Model\History\FilterState;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use KramKit\Smtp\Model\OperatorError;

class Filter extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Smtp::history';

    public function __construct(Action\Context $context, private readonly FilterState $filters)
    {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $posted = $this->getRequest()->getPostValue();
        try {
            match ($posted['intent'] ?? 'apply') {
                'apply' => $this->filters->apply($posted),
                'clear' => $this->filters->clear(),
                'save' => $this->filters->saveView($posted['view_name'] ?? null),
                'load' => $this->filters->loadView($posted['view_name'] ?? null),
                'remove' => $this->filters->removeView($posted['view_name'] ?? null),
                default => throw new OperatorError(__('Choose a valid history action.')),
            };
        } catch (OperatorError $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('The history filters could not be updated.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }
}
