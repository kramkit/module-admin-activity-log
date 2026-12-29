<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin;

use Magento\Backend\App\Action;
use Magento\Framework\Exception\AuthorizationException;

class CaseExportsOnly
{
    public function beforeExecute(Action $subject): void
    {
        if ($subject->getRequest()->getParam('namespace') === 'kramkit_admin_activity_event_listing') {
            throw new AuthorizationException(__('Use Export Filtered CSV in the Admin Activity Log to download journal entries.'));
        }
    }
}
