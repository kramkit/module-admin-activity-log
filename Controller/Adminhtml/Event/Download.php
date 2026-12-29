<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Event;

use KramKit\AdminActivityLog\Model\Investigation\JournalExport;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

class Download extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = JournalExport::RESOURCE;

    public function __construct(
        Action\Context $context,
        private readonly JournalExport $export,
        private readonly RawFactory $raw,
        private readonly Session $session
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE);
    }

    public function execute(): Raw|Redirect
    {
        $user = $this->session->getUser();
        try {
            // Magento's Admin dispatcher validates the form key before the action executes.
            $formKey = $this->getRequest()->getPostValue('form_key');
            if (!is_string($formKey) || $formKey === '' || $formKey !== $this->getRequest()->getParam('form_key')) {
                throw new LocalizedException(__('Invalid Form Key. Please refresh the page.'));
            }
            if ($user === null) {
                throw new LocalizedException(__('Sign in to export the activity journal.'));
            }
            $csv = $this->export->generate(
                $this->getRequest()->getPostValue('journal_query'),
                (int) $user->getId(),
                (string) $user->getUserName()
            );
            return $this->raw->create()
                ->setHeader('Content-Type', 'text/csv; charset=UTF-8', true)
                ->setHeader('Content-Disposition', 'attachment; filename="activity-journal.csv"', true)
                ->setHeader('Cache-Control', 'no-store, private', true)
                ->setHeader('X-Content-Type-Options', 'nosniff', true)
                ->setContents($csv);
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('The journal export could not be generated.'));
        }
        return $this->resultRedirectFactory->create()->setPath('kramkit_adminactivity/event/index');
    }
}
