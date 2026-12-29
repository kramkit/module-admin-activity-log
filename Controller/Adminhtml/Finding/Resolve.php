<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Finding;

use KramKit\AdminActivityLog\Model\Evidence\Cases;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;

class Resolve extends CaseAction implements HttpPostActionInterface
{
    public function __construct(
        Action\Context $context,
        private readonly Cases $cases,
        private readonly Session $session
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $id = $this->positiveId('finding_id');
        $user = $this->session->getUser();
        if ($id === null || $user === null) {
            return $this->resultRedirectFactory->create()->setPath('kramkit_adminactivity/finding/index');
        }

        try {
            if ($this->cases->resolve($id, (int) $user->getId(), (string) $user->getUserName())) {
                $this->messageManager->addSuccessMessage(__('The case was resolved.'));
            } else {
                $this->messageManager->addNoticeMessage(__('The case is already resolved or unavailable.'));
            }
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('The case could not be resolved. Try again.'));
        }
        return $this->resultRedirectFactory->create()->setPath('kramkit_adminactivity/finding/view', ['finding_id' => $id]);
    }
}
