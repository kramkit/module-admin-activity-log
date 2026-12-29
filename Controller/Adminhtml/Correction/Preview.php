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

class Preview extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = Policy::REQUEST_PERMISSION;

    public function __construct(
        Action\Context $context,
        private readonly PageFactory $pages,
        private readonly Plans $plans
    ) {
        parent::__construct($context);
    }

    public function execute(): Page|Redirect
    {
        $id = filter_var($this->getRequest()->getParam('event_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        try {
            if (!$id) {
                throw new LocalizedException(__('Choose an activity event to review.'));
            }
            $review = $this->plans->preview($id);
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
            return $this->resultRedirectFactory->create()->setPath('kramkit_adminactivity/event/index');
        }

        $page = $this->pages->create();
        $page->getConfig()->getTitle()->prepend(__('Review Correction for Event #%1', $id));
        $page->getLayout()->getBlock('kramkit.adminactivity.correction.review')->addData([
            'source_event_id' => $id,
            'review' => $review,
        ]);

        return $page;
    }
}
