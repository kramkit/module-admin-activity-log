<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Block\Adminhtml\Session;

use KramKit\AdminActivityLog\Model\Session\Sessions;
use Magento\Backend\Block\Template;

class Listing extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Sessions $sessions,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function rows(): array
    {
        return $this->sessions->active((int) $this->getRequest()->getParam('before', 0));
    }

    public function isCurrent(int $id): bool
    {
        return $this->sessions->isCurrent($id);
    }

    public function canTerminate(): bool
    {
        return $this->_authorization->isAllowed('KramKit_AdminActivityLog::terminate');
    }

    public function canViewPersonal(): bool
    {
        return $this->_authorization->isAllowed('KramKit_AdminActivityLog::personal');
    }
}
