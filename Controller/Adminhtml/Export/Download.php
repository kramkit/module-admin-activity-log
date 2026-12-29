<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Export;

use KramKit\AdminActivityLog\Controller\Adminhtml\Finding\CaseAction;
use KramKit\AdminActivityLog\Model\Evidence\CaseExport;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

class Download extends CaseAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;

    public function __construct(
        Action\Context $context,
        private readonly CaseExport $export,
        private readonly RawFactory $raw,
        private readonly Session $session
    ) {
        parent::__construct($context);
    }

    public function execute(): Raw|Redirect
    {
        $id = $this->positiveId('finding_id');
        $user = $this->session->getUser();
        if ($id === null || $user === null) {
            return $this->resultRedirectFactory->create()->setPath('kramkit_adminactivity/finding/index');
        }
        try {
            $csv = $this->export->generate(
                $id,
                $this->getRequest()->getParam('fields'),
                $this->getRequest()->getParam('scope'),
                (int) $user->getId(),
                (string) $user->getUserName()
            );
            return $this->raw->create()
                ->setHeader('Content-Type', 'text/csv; charset=UTF-8', true)
                ->setHeader('Content-Disposition', 'attachment; filename="activity-case-' . $id . '.csv"', true)
                ->setHeader('Cache-Control', 'no-store, private', true)
                ->setHeader('X-Content-Type-Options', 'nosniff', true)
                ->setContents($csv);
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('The case export could not be generated.'));
        }
        return $this->resultRedirectFactory->create()->setPath('kramkit_adminactivity/export/index', ['finding_id' => $id]);
    }
}
