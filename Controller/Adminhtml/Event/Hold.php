<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Event;

use KramKit\AdminActivityLog\Model\Retention;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;

class Hold extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_AdminActivityLog::policy';

    public function __construct(
        Action\Context $context,
        private readonly Validator $formKey,
        private readonly Retention $retention,
        private readonly Auth $auth
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $request = $this->getRequest();
        $id = filter_var($request->getPostValue('event_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $hold = $request->getPostValue('held');
        $user = $this->auth->getUser();
        $redirect = $this->resultRedirectFactory->create();
        if (!$this->_authorization->isAllowed(Index::ADMIN_RESOURCE) || !$this->formKey->validate($request)
            || !$id || !$user || !in_array($hold, ['0', '1'], true)
        ) {
            $this->messageManager->addErrorMessage(__('Reload the event before changing its retention hold.'));
            return $redirect->setPath('kramkit_adminactivity/event/index');
        }
        try {
            $this->retention->hold($id, $hold === '1', (int) $user->getId(), (string) $user->getUserName());
            $this->messageManager->addSuccessMessage(__('The retention hold was updated.'));
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }
        return $redirect->setPath('kramkit_adminactivity/event/view', ['event_id' => $id]);
    }
}
