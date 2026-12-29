<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Session;

use KramKit\AdminActivityLog\Model\Session\Sessions;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class Confirm extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_AdminActivityLog::terminate';

    public function __construct(
        Action\Context $context,
        private readonly PageFactory $pages,
        private readonly Sessions $sessions
    ) {
        parent::__construct($context);
    }

    public function execute(): Page|Redirect
    {
        $id = filter_var($this->getRequest()->getParam('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id || !$this->_authorization->isAllowed(Index::ADMIN_RESOURCE) || !$this->sessions->target($id)) {
            $this->messageManager->addErrorMessage(__('This Admin session is unavailable for termination.'));
            return $this->resultRedirectFactory->create()->setPath('kramkit_adminactivity/session/index');
        }

        $page = $this->pages->create();
        $page->setActiveMenu(Index::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Terminate Admin Session #%1', $id));
        $page->getLayout()->getBlock('kramkit.adminactivity.session.confirm')->setData('session_row_id', $id);

        return $page;
    }
}
