<?php
declare(strict_types=1);

namespace KramKit\Smtp\Controller\Adminhtml\Profile;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Smtp::profiles';

    public function __construct(Action\Context $context, private readonly PageFactory $pages)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        $page = $this->pages->create();
        $page->setActiveMenu('KramKit_Smtp::profiles');
        $page->getConfig()->getTitle()->prepend(__('SMTP Profiles'));
        return $page;
    }
}
