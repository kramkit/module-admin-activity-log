<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Block\Adminhtml\Correction;

use KramKit\AdminActivityLog\Model\Correction\Policy;
use KramKit\AdminActivityLog\Model\Correction\Targets;
use Magento\Backend\Block\Template;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\Phrase;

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
        return $this->policy->reasons($this->path());
    }

    public function path(): string
    {
        return $this->getData('review')['path'] ?? Targets::FLAT_RATE;
    }

    public function settingLabel(): Phrase
    {
        return $this->policy->label($this->path());
    }

    public function impact(): ?Phrase
    {
        return $this->policy->impact($this->path());
    }

    public function valueLabel(?string $value, bool $effective = false): string|Phrase
    {
        return $this->policy->labelValue($this->path(), $value, $effective);
    }

    public function fingerprint(): string
    {
        return $this->policy->fingerprint($this->getData('review'));
    }

    public function canApprove(array $plan): bool
    {
        return $plan['status'] === 'pending' && $plan['expires_at'] > gmdate('Y-m-d H:i:s')
            && (int) $plan['requester_id'] !== (int) $this->session->getUser()?->getId()
            && $this->canApproveSetting();
    }

    public function canRetryCacheRefresh(array $plan): bool
    {
        return $plan['status'] === 'applied'
            && (int) $plan['approver_id'] === (int) $this->session->getUser()?->getId()
            && $this->canApproveSetting();
    }

    public function canAccessApprovalQueue(): bool
    {
        if ($this->_authorization->isAllowed(Policy::APPROVE_PERMISSION)) {
            foreach (array_unique(array_column(Targets::all(), 'permission')) as $permission) {
                if ($this->_authorization->isAllowed($permission)) {
                    return true;
                }
            }
        }
        return false;
    }

    public function canViewLedger(): bool
    {
        return $this->_authorization->isAllowed('KramKit_AdminActivityLog::view');
    }

    private function canApproveSetting(): bool
    {
        $permission = Targets::permission($this->path());
        return $permission !== null && $this->_authorization->isAllowed(Policy::APPROVE_PERMISSION)
            && $this->_authorization->isAllowed($permission);
    }
}
