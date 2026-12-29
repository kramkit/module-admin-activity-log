<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Finding;

use Magento\Backend\App\Action;

abstract class CaseAction extends Action
{
    public const ADMIN_RESOURCE = 'KramKit_AdminActivityLog::findings';
    public const MENU_ID = 'KramKit_AdminActivityLog::finding';

    protected function _isAllowed(): bool
    {
        return parent::_isAllowed()
            && $this->_authorization->isAllowed('KramKit_AdminActivityLog::view')
            && $this->_authorization->isAllowed('KramKit_AdminActivityLog::findings');
    }

    protected function positiveId(string $parameter): ?int
    {
        $value = $this->getRequest()->getParam($parameter);
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $value = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $value === false ? null : $value;
    }
}
