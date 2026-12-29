<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Session;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Exception\AuthenticationException;
use Magento\User\Model\Backend\Config\ObserverConfig;
use Magento\User\Model\ResourceModel\User as UserResource;
use Magento\User\Model\User;
use Magento\User\Model\UserFactory;
use Magento\User\Observer\Backend\AuthObserver;

class IdentityCheck
{
    public function __construct(
        private readonly Session $session,
        private readonly UserFactory $users,
        private readonly UserResource $userResource,
        private readonly AuthObserver $nativeAuthObserver,
        private readonly ObserverConfig $passwordPolicy
    ) {
    }

    public function verify(mixed $password): User
    {
        $identity = $this->session->getUser();
        if (!$identity || !$identity->getId() || !is_string($password) || $password === '' || strlen($password) > 4096) {
            throw new AuthenticationException(__('Enter the password for your current Admin account.'));
        }

        $db = $this->userResource->getConnection();
        $db->beginTransaction();
        try {
            $userId = (int) $identity->getId();
            $db->fetchOne(
                $db->select()->from($this->userResource->getMainTable(), 'user_id')
                    ->where('user_id = ?', $userId)->forUpdate(true)
            );
            $verified = $this->checkAccount($userId, $password);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        if ($verified === null) {
            throw new AuthenticationException(__('The password for your current Admin account was incorrect.'));
        }

        return $verified;
    }

    private function checkAccount(int $userId, string $password): ?User
    {
        $user = $this->users->create();
        $this->userResource->load($user, $userId);
        if (!$user->getId() || !$user->getIsActive()
            || ($user->getLockExpires() && strtotime((string) $user->getLockExpires()) > time())
            || $this->session->getPciAdminUserIsPasswordExpired()
            || ($this->passwordPolicy->isPasswordChangeForced()
                && $this->passwordPolicy->_isLatestPasswordExpired($this->userResource->getLatestPassword($user->getId())))
        ) {
            throw new AuthenticationException(__('Your Admin account is unavailable for this identity check.'));
        }

        if (!$user->verifyIdentity($password)) {
            // Apply Magento's lockout policy directly. No credential is published to observers.
            $this->nativeAuthObserver->execute(new Observer([
                'event' => new Event(['user' => $user, 'result' => false]),
            ]));
            return null;
        }

        return $user;
    }
}
