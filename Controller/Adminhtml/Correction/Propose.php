<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Correction;

use KramKit\AdminActivityLog\Model\Correction\Plans;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Propose extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = Preview::ADMIN_RESOURCE;

    public function __construct(
        Action\Context $context,
        private readonly Plans $plans,
        private readonly Validator $formKey,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $request = $this->getRequest();
        $id = filter_var($request->getPostValue('event_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $reason = $request->getPostValue('reason');
        $fingerprint = $request->getPostValue('review');
        $redirect = $this->resultRedirectFactory->create();
        if (!$this->formKey->validate($request) || !$id || !is_string($reason) || !is_string($fingerprint)) {
            $this->messageManager->addErrorMessage(__('Open the activity event and review the correction again.'));
            return $redirect->setPath('kramkit_adminactivity/event/index');
        }

        try {
            $plan = $this->plans->propose($id, $reason, $fingerprint);
            $this->messageManager->addSuccessMessage(__('The correction is awaiting review by another administrator.'));

            return $redirect->setPath('kramkit_adminactivity/correction/view', ['id' => $plan]);
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Failed to archive a correction plan.', ['type' => $error::class]);
            $this->messageManager->addErrorMessage(__('The correction plan could not be saved.'));
        }

        return $redirect->setPath('kramkit_adminactivity/event/view', ['event_id' => $id]);
    }
}
