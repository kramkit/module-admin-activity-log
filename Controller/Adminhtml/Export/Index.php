<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Export;

use KramKit\AdminActivityLog\Controller\Adminhtml\Finding\CaseAction;
use KramKit\AdminActivityLog\Model\Evidence\CaseExport;
use KramKit\AdminActivityLog\Model\Evidence\Cases;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class Index extends CaseAction implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_AdminActivityLog::export';

    public function __construct(
        Action\Context $context,
        private readonly PageFactory $pages,
        private readonly Cases $cases,
        private readonly CaseExport $exports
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

        $events = array_filter($this->cases->events($id, ['scope']), static fn (array $event): bool => $event['event_id'] !== null);
        $scopes = array_unique(array_map(static fn (array $event): string => $event['scope'] ?? 'unscoped', $events));
        sort($scopes, SORT_STRING);

        $page = $this->pages->create();
        $page->setActiveMenu(self::MENU_ID);
        $page->getConfig()->getTitle()->prepend(__('Export Activity Case #%1', $id));
        $block = $page->getLayout()->getBlock('kramkit.adminactivity.export.index');
        $block->setData('finding_id', $id);
        $block->setData('fields', $this->exports->fields());
        $block->setData('scopes', $scopes);
        return $page;
    }
}
