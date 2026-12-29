<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Correction;

use KramKit\AdminActivityLog\Model\Correction\Plans;
use KramKit\AdminActivityLog\Model\Correction\Policy;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = Policy::APPROVE_PERMISSION;

    public function __construct(
        Action\Context $context,
        private readonly PageFactory $pages,
        private readonly Plans $plans
    ) {
        parent::__construct($context);
    }

    public function execute(): Page|Redirect
    {
        $before = filter_var($this->getRequest()->getParam('before'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        try {
            $pending = $this->plans->pending($before ?: 0);
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
            return $this->resultRedirectFactory->create()->setPath('kramkit_adminactivity/event/index');
        }
        $page = $this->pages->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Pending Activity Corrections'));
        $page->getLayout()->getBlock('kramkit.adminactivity.correction.queue')->setData('pending', $pending);

        return $page;
    }
}
