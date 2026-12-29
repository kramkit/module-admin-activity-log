<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Block\Adminhtml\Correction;

use KramKit\AdminActivityLog\Model\Correction\Policy;
use Magento\Backend\Block\Template;
use Magento\Backend\Model\Auth\Session;

class Review extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Policy $policy,
        private readonly Session $session,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function reasons(): array
    {
        return $this->policy->reasons();
    }

    public function fingerprint(): string
    {
        return $this->policy->fingerprint($this->getData('review'));
    }

    public function canApprove(array $plan): bool
    {
        return $plan['status'] === 'pending' && $plan['expires_at'] > gmdate('Y-m-d H:i:s')
            && (int) $plan['requester_id'] !== (int) $this->session->getUser()?->getId()
            && $this->canAccessApprovalQueue();
    }

    public function canRetryCacheRefresh(array $plan): bool
    {
        return $plan['status'] === 'applied'
            && (int) $plan['approver_id'] === (int) $this->session->getUser()?->getId()
            && $this->canAccessApprovalQueue();
    }

    public function canAccessApprovalQueue(): bool
    {
        return $this->_authorization->isAllowed(Policy::APPROVE_PERMISSION)
            && $this->_authorization->isAllowed(Policy::WRITE_PERMISSION);
    }

    public function canViewLedger(): bool
    {
        return $this->_authorization->isAllowed('KramKit_AdminActivityLog::view');
    }
}
