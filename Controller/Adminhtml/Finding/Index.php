<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Finding;

use KramKit\AdminActivityLog\Model\Evidence\Cases;
use KramKit\AdminActivityLog\Model\Evidence\Notices;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class Index extends CaseAction implements HttpGetActionInterface
{
    public function __construct(
        Action\Context $context,
        private readonly PageFactory $pages,
        private readonly Cases $cases,
        private readonly Notices $notices,
        private readonly Session $session
    ) {
        parent::__construct($context);
    }

    public function execute(): Page
    {
        $findings = $this->cases->recent($this->positiveId('before'));
        $page = $this->pages->create();
        $page->setActiveMenu(self::MENU_ID);
        $page->getConfig()->getTitle()->prepend(__('Activity Findings'));
        $block = $page->getLayout()->getBlock('kramkit.adminactivity.finding.index');
        $block->setData('cases', array_slice($findings, 0, Cases::PAGE_SIZE));
        $block->setData('has_older', count($findings) > Cases::PAGE_SIZE);
        $block->setData('notices', $this->notices->unread((int) $this->session->getUser()?->getId()));
        return $page;
    }
}
