<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Session;

use KramKit\AdminActivityLog\Model\EventRecorder;
use Magento\Backend\Model\Auth\Session as AdminSession;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Security\Model\AdminSessionInfo;
use Magento\Security\Model\ConfigInterface;

class Sessions
{
    public const PAGE_SIZE = 50;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ConfigInterface $config,
        private readonly AdminSession $session,
        private readonly AuthorizationInterface $authorization,
        private readonly IdentityCheck $identityCheck,
        private readonly EventRecorder $recorder
    ) {
    }

    public function active(int $beforeId): array
    {
        $this->requirePermission('sessions');
        $select = $this->activeSelect()
            ->order('id DESC')
            ->limit(self::PAGE_SIZE + 1);
        if ($beforeId > 0) {
            $select->where('id < ?', $beforeId);
        }

        return $this->resource->getConnection()->fetchAll($select);
    }

    public function target(int $id): ?array
    {
        $this->requirePermission('sessions');
        $this->requirePermission('terminate');
        $row = $this->resource->getConnection()->fetchRow($this->activeSelect()->where('id = ?', $id));

        return $row === false || $this->isCurrent($id) ? null : $row;
    }

    public function isCurrent(int $id): bool
    {
        return (int) $this->session->getAdminSessionInfoId() === $id;
    }

    public function terminate(int $id, mixed $password): void
    {
        $this->requirePermission('sessions');
        $this->requirePermission('terminate');

        if ($this->isCurrent($id)) {
            throw new LocalizedException(__('Use the Admin sign-out action to end your current session.'));
        }
        $verifiedUser = $this->identityCheck->verify($password);

        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('admin_user_session');
        $db->beginTransaction();
        try {
            $count = $db->update($table, ['status' => AdminSessionInfo::LOGGED_OUT_MANUALLY], [
                'id = ?' => $id,
                'status = ?' => AdminSessionInfo::LOGGED_IN,
                'updated_at > ?' => $this->cutoff(),
            ]);
            if ($count !== 1) {
                throw new LocalizedException(__('This Admin session is no longer active.'));
            }
            $receipt = $this->recorder->record(
                'auth.session_terminated',
                'success',
                (int) $verifiedUser->getId(),
                entityType: 'admin_session',
                entityId: (string) $id
            );
            if ($receipt === null || $receipt < 1) {
                throw new LocalizedException(__('The termination receipt could not be saved.'));
            }
            $db->commit();
        } catch (\Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }
    }

    private function activeSelect(): Select
    {
        $db = $this->resource->getConnection();

        return $db->select()
            ->from($this->resource->getTableName('admin_user_session'), ['id', 'user_id', 'created_at', 'updated_at'])
            ->where('status = ?', AdminSessionInfo::LOGGED_IN)
            ->where('updated_at > ?', $this->cutoff());
    }

    private function cutoff(): string
    {
        return gmdate('Y-m-d H:i:s', time() - (int) $this->config->getAdminSessionLifetime());
    }

    private function requirePermission(string $permission): void
    {
        if (!$this->authorization->isAllowed('KramKit_AdminActivityLog::' . $permission)) {
            throw new LocalizedException(__('You do not have permission to manage this Admin session.'));
        }
    }
}
