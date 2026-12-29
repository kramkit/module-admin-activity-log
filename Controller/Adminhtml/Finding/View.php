<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Finding;

use KramKit\AdminActivityLog\Model\Evidence\Cases;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class View extends CaseAction implements HttpGetActionInterface
{
    public function __construct(
        Action\Context $context,
        private readonly PageFactory $pages,
        private readonly Cases $cases
    ) {
        parent::__construct($context);
    }

    public function execute(): Page|Redirect
    {
        $id = $this->positiveId('finding_id');
        $case = $id === null ? null : $this->cases->find($id);
        if ($case === null) {
            $this->messageManager->addErrorMessage(__('The requested case could not be found.'));
            return $this->resultRedirectFactory->create()->setPath('kramkit_adminactivity/finding/index');
        }

        $fields = ['event_type', 'occurred_at', 'outcome', 'entity_type', 'entity_id', 'scope'];
        $personal = $this->_authorization->isAllowed('KramKit_AdminActivityLog::personal');
        if ($personal) {
            $fields[] = 'actor_name';
        }

        $page = $this->pages->create();
        $page->setActiveMenu(self::MENU_ID);
        $page->getConfig()->getTitle()->prepend(__('Activity Finding #%1', $id));
        $block = $page->getLayout()->getBlock('kramkit.adminactivity.finding.view');
        $block->setData('case', $case);
        $block->setData('events', $this->cases->events($id, $fields));
        $block->setData('personal', $personal);
        $block->setData('export', $this->_authorization->isAllowed('KramKit_AdminActivityLog::export'));
        return $page;
    }
}
