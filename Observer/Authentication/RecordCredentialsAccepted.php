<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Observer\Authentication;

use KramKit\AdminActivityLog\Model\EventRecorder;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\User\Model\User;
use Throwable;

class RecordCredentialsAccepted implements ObserverInterface
{
    public function __construct(private readonly EventRecorder $recorder)
    {
    }

    public function execute(Observer $observer): void
    {
        try {
            $user = $observer->getEvent()->getData('user');
            $actorId = $user instanceof User ? (int) $user->getId() : 0;
            $username = $actorId > 0 ? $user->getUserName() : null;
        } catch (Throwable) {
            return;
        }

        if ($actorId > 0) {
            $this->recorder->record(
                'auth.credentials_accepted',
                'success',
                $actorId,
                is_string($username) ? $username : null
            );
        }
    }
}
