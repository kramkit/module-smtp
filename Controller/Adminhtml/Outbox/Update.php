<?php
declare(strict_types=1);

namespace KramKit\Smtp\Controller\Adminhtml\Outbox;

use KramKit\Smtp\Model\Outbox\Queue;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey\Validator;
use Psr\Log\LoggerInterface;

class Update extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Smtp::recovery';

    public function __construct(
        Action\Context $context,
        private readonly Queue $queue,
        private readonly Validator $formKey,
        private readonly Session $auth,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $redirect = $this->resultRedirectFactory->create()->setPath('*/*/index');
        $request = $this->getRequest();
        if (!$this->formKey->validate($request)) {
            $this->messageManager->addErrorMessage(__('Your session expired. Reload the outbox page and try again.'));
            return $redirect;
        }

        $mode = $request->getParam('mode');
        $decision = $request->getParam('decision');
        $event = filter_var($request->getParam('event_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $operator = (int) $this->auth->getUser()?->getId();

        try {
            if (in_array($mode, Queue::MODES, true)) {
                $this->queue->setMode($mode);
                $this->logger->notice('SMTP outbox mode changed', ['mode' => $mode, 'operator_id' => $operator]);
                $this->messageManager->addSuccessMessage(__('Outbox mode updated.'));
                return $redirect;
            }
            $valid = $decision === 'cancel' || (in_array($decision, ['confirm-accepted', 'confirm-not-accepted'], true)
                && $request->getParam('provider_confirmed') === '1');
            if ($event && $valid && $this->queue->review($event, $decision)) {
                $this->logger->notice('SMTP outbox event reviewed', [
                    'event_id' => $event, 'decision' => $decision, 'operator_id' => $operator,
                ]);
                $this->messageManager->addSuccessMessage(__('Outbox event updated.'));
                return $redirect->setPath('*/*/index', ['event' => $event]);
            }
            $this->messageManager->addErrorMessage(__('This action is unavailable for the current event state.'));
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('The outbox operation failed. Check application health.'));
        }
        return $redirect;
    }
}
