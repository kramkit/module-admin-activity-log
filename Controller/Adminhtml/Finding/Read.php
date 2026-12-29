<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Finding;

use KramKit\AdminActivityLog\Model\Evidence\Notices;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;

class Read extends CaseAction implements HttpPostActionInterface
{
    public function __construct(
        Action\Context $context,
        private readonly Notices $notices,
        private readonly Session $session
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $id = $this->positiveId('finding_id');
        $userId = (int) $this->session->getUser()?->getId();
        if ($id !== null && $userId > 0) {
            $this->notices->markRead($userId, $id);
        }
        return $this->resultRedirectFactory->create()->setPath('kramkit_adminactivity/finding/index');
    }
}
