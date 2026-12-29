<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Authentication;

use KramKit\AdminActivityLog\Model\EventRecorder;
use Magento\Backend\Controller\Adminhtml\Auth\Logout;
use Magento\Backend\Model\Auth;
use Magento\User\Model\User;
use Throwable;

class RecordLogout
{
    public function __construct(
        private readonly Auth $auth,
        private readonly EventRecorder $recorder
    ) {
    }

    public function aroundExecute(Logout $subject, callable $proceed): mixed
    {
        try {
            $user = $this->auth->getUser();
            $actorId = $user instanceof User ? (int) $user->getId() : 0;
            $username = $actorId > 0 ? $user->getUserName() : null;
        } catch (Throwable) {
            return $proceed();
        }

        $result = $proceed();
        if ($actorId <= 0) {
            return $result;
        }

        try {
            if (!$this->auth->isLoggedIn()) {
                $this->recorder->record('auth.logout', 'success', $actorId, is_string($username) ? $username : null);
            }
        } catch (Throwable) {
            // The audit check must preserve the completed logout response.
        }

        return $result;
    }
}
