<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Session;

use KramKit\AdminActivityLog\Model\Session\Sessions;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Terminate extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = Confirm::ADMIN_RESOURCE;

    public function __construct(
        Action\Context $context,
        private readonly Validator $formKey,
        private readonly Sessions $sessions,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $request = $this->getRequest();
        $id = filter_var($request->getPostValue('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $redirect = $this->resultRedirectFactory->create()->setPath('kramkit_adminactivity/session/index');
        if (!$this->formKey->validate($request) || !$id || !$this->_authorization->isAllowed(Index::ADMIN_RESOURCE)) {
            $this->messageManager->addErrorMessage(__('Reload the active sessions page before trying again.'));
            return $redirect;
        }

        try {
            $password = $request->getPostValue('identity_password');
            $request->setPostValue('identity_password', null);
            $this->sessions->terminate($id, $password);
            $this->messageManager->addSuccessMessage(__('The Admin session was terminated.'));
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Admin session termination failed.', ['type' => $error::class]);
            $this->messageManager->addErrorMessage(__('The Admin session could not be terminated.'));
        }

        return $redirect;
    }
}
