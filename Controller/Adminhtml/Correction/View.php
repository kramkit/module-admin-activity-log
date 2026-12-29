<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Correction;

use KramKit\AdminActivityLog\Model\Correction\Plans;
use KramKit\AdminActivityLog\Model\Correction\Policy;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class View extends Action implements HttpGetActionInterface
{
    public function __construct(
        Action\Context $context,
        private readonly PageFactory $pages,
        private readonly Plans $plans
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed(): bool
    {
        return $this->_authorization->isAllowed(Policy::REQUEST_PERMISSION)
            || $this->_authorization->isAllowed(Policy::APPROVE_PERMISSION);
    }

    public function execute(): Page|Redirect
    {
        $id = filter_var($this->getRequest()->getParam('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        try {
            if (!$id) {
                throw new LocalizedException(__('Choose a correction plan to review.'));
            }
            $plan = $this->plans->detail($id);
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
            return $this->resultRedirectFactory->create()->setPath('kramkit_adminactivity/event/index');
        }

        $page = $this->pages->create();
        $page->getConfig()->getTitle()->prepend(__('Correction Plan #%1', $id));
        $page->getLayout()->getBlock('kramkit.adminactivity.correction.review')->addData([
            'source_event_id' => $plan['source_event_id'],
            'review' => $plan['review'],
            'plan' => $plan,
        ]);

        return $page;
    }
}
