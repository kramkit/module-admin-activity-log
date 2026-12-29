<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Finding;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;

class Email extends CaseAction implements HttpGetActionInterface
{
    public const ROUTE = 'kramkit_adminactivity/finding/email';

    // This route only redirects. CaseAction still requires Admin authentication and both grants.
    protected $_publicActions = ['email'];

    public function execute(): Redirect
    {
        $id = $this->positiveId('finding_id');
        $redirect = $this->resultRedirectFactory->create()
            ->setHeader('Cache-Control', 'no-store', true)
            ->setHeader('Referrer-Policy', 'no-referrer', true);

        return $id === null
            ? $redirect->setPath('kramkit_adminactivity/finding/index')
            : $redirect->setPath('kramkit_adminactivity/finding/view', ['finding_id' => $id]);
    }
}
