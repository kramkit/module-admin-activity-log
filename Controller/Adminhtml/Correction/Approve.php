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

class Approve extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;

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
        $id = filter_var($request->getPostValue('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $fingerprint = $request->getPostValue('review');
        $decision = $request->getPostValue('decision');
        $redirect = $this->resultRedirectFactory->create();
        if (!$this->formKey->validate($request) || !$id || !is_string($fingerprint)
            || !in_array($decision, ['approve', 'reject'], true)
        ) {
            $this->messageManager->addErrorMessage(__('Open the correction plan and review it again.'));
            return $redirect->setPath('kramkit_adminactivity/correction/index');
        }

        try {
            if ($decision === 'reject') {
                $receipt = $this->plans->reject($id, $fingerprint);
                $this->messageManager->addSuccessMessage(__('Rejection recorded as activity event #%1.', $receipt));
            } else {
                $receipt = $this->plans->approve($id, $fingerprint);
                $this->messageManager->addSuccessMessage(__('Correction recorded as activity event #%1.', $receipt));
            }
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Failed to resolve an activity correction.', ['type' => $error::class]);
            $this->messageManager->addErrorMessage(__('The correction decision could not be recorded.'));
        }

        return $redirect->setPath('kramkit_adminactivity/correction/view', ['id' => $id]);
    }
}
