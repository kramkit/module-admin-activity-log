<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Event;

use KramKit\AdminActivityLog\Model\Impact\PriceEvent;
use KramKit\AdminActivityLog\Model\Impact\Report;
use Magento\Backend\App\Action;
use Magento\Catalog\Controller\Adminhtml\Product;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class Impact extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;

    public function __construct(
        Action\Context $context,
        private readonly PageFactory $pageFactory,
        private readonly Report $report
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Product::ADMIN_RESOURCE);
    }

    public function execute(): Page|Redirect
    {
        $eventId = PriceEvent::positiveId($this->getRequest()->getParam('event_id'));
        $report = $eventId === null ? null : $this->report->forEvent($eventId);
        if ($report === null) {
            $this->messageManager->addErrorMessage(__('The requested event has no available product price investigation.'));
            return $this->resultRedirectFactory->create()->setPath('kramkit_adminactivity/event/index');
        }

        $page = $this->pageFactory->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Product Price Impact for Event #%1', $eventId));
        $page->getLayout()->getBlock('kramkit.adminactivity.impact')->setData('report', $report);
        return $page;
    }
}
