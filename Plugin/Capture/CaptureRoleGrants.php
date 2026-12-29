<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Capture;

use KramKit\AdminActivityLog\Model\Capture\AtomicCapture;
use KramKit\AdminActivityLog\Model\Capture\ChangeWriter;
use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\Capture\EntityValues;
use Magento\Authorization\Model\ResourceModel\Rules as Resource;
use Magento\Authorization\Model\Rules;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\ResourceConnection;

class CaptureRoleGrants
{
    public function __construct(
        private readonly Context $context,
        private readonly ResourceConnection $resource,
        private readonly AtomicCapture $atomic,
        private readonly EntityValues $values,
        private readonly ChangeWriter $writer
    ) {
    }

    public function aroundSaveRel(Resource $subject, callable $proceed, Rules $rule): mixed
    {
        $roleId = (int) $rule->getRoleId();
        if ($roleId < 1 || !$this->context->canCapture()) {
            return $proceed($rule);
        }

        $connection = $subject->getConnection();
        if ($connection !== $this->resource->getConnection()) {
            return $proceed($rule);
        }

        $read = function () use ($connection, $roleId): array {
            $role = $connection->fetchRow($connection->select()->from(
                $this->resource->getTableName('authorization_role'),
                ['user_type', 'user_id']
            )->where('role_id = ?', $roleId)->forUpdate(true));
            if ($role === false) {
                return [];
            }
            return ['role' => $role, 'values' => ['default/0' => $this->values->roleGrants($roleId, true)]];
        };
        return $this->atomic->execute(
            $connection,
            $read,
            fn () => $proceed($rule),
            function (array $before, array $after) use ($roleId): void {
                if ($before === [] || $after === []) {
                    return;
                }
                $isIntegration = (int) $after['role']['user_type'] === UserContextInterface::USER_TYPE_INTEGRATION;
                $type = $isIntegration ? 'integration' : 'role';
                $id = $isIntegration ? (int) $after['role']['user_id'] : $roleId;
                $this->writer->write($type, (string) $id, $before['values'], $after['values'], $type . '.grants_updated');
            }
        );
    }
}
