<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Correction;

use KramKit\AdminActivityLog\Model\EventRecorder;
use Magento\Backend\Model\Auth\Session;
use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Framework\Acl\Builder;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\User\Model\ResourceModel\User as UserResource;
use Magento\User\Model\UserFactory;
use Psr\Log\LoggerInterface;

class Plans
{
    public function __construct(
        private readonly Policy $policy,
        private readonly Revision $guard,
        private readonly ResourceConnection $resource,
        private readonly Session $session,
        private readonly UserFactory $users,
        private readonly UserResource $userResource,
        private readonly Builder $acl,
        private readonly SettingChecker $deployment,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly TypeListInterface $cache,
        private readonly EventRecorder $events,
        private readonly LoggerInterface $logger
    ) {
    }

    public function preview(int $sourceId): array
    {
        $this->requireAccess($this->actor(), Policy::REQUEST_PERMISSION);

        return $this->run(fn (): array => $this->snapshot($sourceId));
    }

    public function propose(int $sourceId, string $reason, string $reviewed): int
    {
        $requester = $this->actor();
        if (!isset($this->policy->reasons()[$reason])) {
            throw new LocalizedException(__('Choose a correction reason.'));
        }

        return $this->run(function () use ($sourceId, $reason, $requester, $reviewed): int {
            $this->requireAccess($requester, Policy::REQUEST_PERMISSION);
            $review = $this->snapshot($sourceId);
            if (!hash_equals($this->policy->fingerprint($review), $reviewed)) {
                throw new LocalizedException(__('The reviewed configuration changed. Open the source event again.'));
            }

            $db = $this->resource->getConnection();
            $serialized = json_encode($review, JSON_THROW_ON_ERROR);
            $existing = $db->fetchOne(
                $db->select()->from($this->table(), 'plan_id')
                    ->where('source_event_id = ?', $sourceId)->where('requester_id = ?', $requester)
                    ->where('reason_code = ?', $reason)->where('status = ?', 'pending')
                    ->where('expires_at > ?', gmdate('Y-m-d H:i:s'))->where('review = ?', $serialized)
                    ->order('plan_id DESC')->limit(1)->forUpdate(true)
            );
            if ($existing !== false) {
                return (int) $existing;
            }

            $db->insert($this->table(), [
                'source_event_id' => $sourceId,
                'requester_id' => $requester,
                'expected_revision' => $review['revision'],
                'reason_code' => $reason,
                'status' => 'pending',
                'created_at' => gmdate('Y-m-d H:i:s'),
                'expires_at' => gmdate('Y-m-d H:i:s', time() + Policy::PLAN_LIFETIME),
                'review' => $serialized,
            ]);

            return (int) $db->lastInsertId($this->table());
        });
    }

    public function detail(int $id): array
    {
        $plan = $this->load($id);
        if ((int) $plan['requester_id'] !== $this->actor()) {
            $this->requireAccess($this->actor(), Policy::APPROVE_PERMISSION);
        } else {
            $this->requireAccess($this->actor(), Policy::REQUEST_PERMISSION);
        }

        return $plan;
    }

    public function pending(int $before): array
    {
        $this->requireAccess($this->actor(), Policy::APPROVE_PERMISSION);
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->table(), [
            'plan_id', 'source_event_id', 'requester_id', 'reason_code', 'expires_at', 'review',
        ])->where('status = ?', 'pending')->where('expires_at > ?', gmdate('Y-m-d H:i:s'))
            ->order('plan_id DESC')->limit(51);
        if ($before > 0) {
            $query->where('plan_id < ?', $before);
        }

        $rows = $db->fetchAll($query);
        foreach ($rows as &$row) {
            $review = json_decode($row['review'], true, flags: JSON_THROW_ON_ERROR);
            $row['path'] = $review['path'] ?? Revision::PATH;
            $row['website_code'] = $review['websiteCode'];
            unset($row['review']);
        }
        return $rows;
    }

    public function approve(int $id, string $fingerprint): int
    {
        return $this->resolve($id, $fingerprint, true);
    }

    public function reject(int $id, string $fingerprint): int
    {
        return $this->resolve($id, $fingerprint, false);
    }

    private function resolve(int $id, string $fingerprint, bool $apply): int
    {
        $approverId = $this->actor();
        $this->requireAccess($approverId, Policy::APPROVE_PERMISSION);

        $receipt = $this->run(function () use ($id, $approverId, $fingerprint, $apply): int {
            $plan = $this->load($id, true);
            if (!hash_equals($this->policy->fingerprint($plan['review']), $fingerprint)) {
                throw new LocalizedException(__('Open the correction plan and review it again.'));
            }
            if ($approverId === (int) $plan['requester_id']) {
                throw new LocalizedException(__('A different administrator must review this correction.'));
            }
            $status = $apply ? 'applied' : 'rejected';
            if ($plan['status'] === $status && (int) $plan['approver_id'] === $approverId) {
                return (int) $plan['receipt_event_id'];
            }
            if ($plan['status'] !== 'pending' || $this->expired($plan)) {
                throw new LocalizedException(__('The correction plan has already been resolved or expired.'));
            }

            $this->requireAccess($approverId, Policy::APPROVE_PERMISSION);
            if (!$apply) {
                // A stale or unavailable configuration can still be declined without writing to it.
                $receipt = $this->events->record(
                    'correction.rejected',
                    'success',
                    $approverId,
                    entityType: 'correction',
                    entityId: (string) $id,
                    parentEventId: (int) $plan['source_event_id']
                );
                return $this->complete($id, $approverId, $status, $receipt);
            }

            $this->requireAccess((int) $plan['requester_id'], Policy::REQUEST_PERMISSION);
            $review = $this->snapshot((int) $plan['source_event_id']);
            if ($review !== $plan['review'] || $review['revision'] !== (int) $plan['expected_revision']
                || $this->expired($plan)
            ) {
                throw new LocalizedException(__('The correction no longer matches the reviewed state.'));
            }

            $this->apply($review);
            $receipt = $this->events->record(
                'config.corrected',
                'success',
                $approverId,
                entityType: 'config',
                entityId: $review['path'] ?? Revision::PATH,
                changes: ['value' => [
                    'before' => $review['recordedAfter'],
                    'after' => $review['recordedBefore'],
                    'before_exists' => $review['recordedAfter'] !== null,
                    'after_exists' => $review['recordedBefore'] !== null,
                ]],
                scope: 'websites/' . $review['websiteId'],
                parentEventId: (int) $plan['source_event_id']
            );
            return $this->complete($id, $approverId, $status, $receipt);
        });

        if (!$apply) {
            return $receipt;
        }

        try {
            $this->cache->cleanType('config');
        } catch (\Throwable $error) {
            $this->logger->error('Correction committed but Magento configuration cache refresh failed.', [
                'type' => $error::class,
                'receipt_id' => $receipt,
            ]);
            throw new LocalizedException(
                __('Correction recorded as event #%1. Retry this approval to refresh the configuration cache.', $receipt)
            );
        }

        return $receipt;
    }

    private function complete(int $id, int $reviewer, string $status, ?int $receipt): int
    {
        if ($receipt === null || $receipt < 1) {
            throw new LocalizedException(__('The correction receipt could not be saved.'));
        }
        $count = $this->resource->getConnection()->update($this->table(), [
            'receipt_event_id' => $receipt,
            'approver_id' => $reviewer,
            'status' => $status,
            'resolved_at' => gmdate('Y-m-d H:i:s'),
        ], ['plan_id = ?' => $id, 'status = ?' => 'pending']);
        if ($count !== 1) {
            throw new LocalizedException(__('The correction plan has already been resolved.'));
        }
        return $receipt;
    }

    private function actor(): int
    {
        return (int) $this->session->getUser()?->getId();
    }

    private function requireAccess(int $userId, string $permission): void
    {
        $user = $this->users->create();
        if ($userId > 0) {
            $this->userResource->load($user, $userId);
        }
        $role = $user->getId() && $user->getIsActive() ? $user->getAclRole() : null;
        $acl = $this->acl->resetRuntimeAcl()->getAcl();
        if (!$role || !$acl->hasRole($role)
            || !$acl->isAllowed($role, $permission)
            || !$acl->isAllowed($role, Policy::WRITE_PERMISSION)
        ) {
            throw new LocalizedException(__('This action requires activity correction and Magento shipping permissions.'));
        }
    }

    private function load(int $id, bool $lock = false): array
    {
        $db = $this->resource->getConnection();
        $plan = $db->fetchRow($db->select()->from($this->table())->where('plan_id = ?', $id)->forUpdate($lock));
        if ($plan === false) {
            throw new LocalizedException(__('The requested correction plan is unavailable.'));
        }
        $plan['review'] = json_decode($plan['review'], true, flags: JSON_THROW_ON_ERROR);

        return $plan;
    }

    private function snapshot(int $sourceId): array
    {
        $db = $this->resource->getConnection();
        $source = $db->fetchRow(
            $db->select()->from($this->resource->getTableName('kramkit_admin_activity_event'))
                ->where('event_id = ?', $sourceId)->forUpdate(true)
        );
        if ($source === false) {
            throw new LocalizedException(__('The source event is unavailable.'));
        }

        $review = $this->policy->source($source);
        $path = $review['path'] ?? Revision::PATH;
        $guard = $this->guard->forPath($path);
        $epoch = $guard->requireEpoch();
        $id = $review['websiteId'];
        $websiteCode = $db->fetchOne(
            $db->select()->from($this->resource->getTableName('store_website'), 'code')
                ->where('website_id = ?', $id)->forUpdate(true)
        );
        if ($websiteCode === false
            || $this->deployment->isReadOnly($path, 'default')
            || $this->deployment->isReadOnly($path, 'websites', $websiteCode)
        ) {
            throw new LocalizedException(__('The website is unavailable or its shipping setting is deployment-managed.'));
        }

        // Core rows precede their revision rows in the same lock order used by the triggers.
        $parent = $this->configValue($path, 'default', 0);
        $current = $this->configValue($path, 'websites', $id);
        $review['parentRevision'] = $guard->value('default', 0, true);
        if ($review['epoch'] !== $epoch || $review['revision'] !== $guard->value('websites', $id, true)
            || $review['recordedAfter'] !== $current
        ) {
            throw new LocalizedException(__('The source event no longer matches the current configuration revision.'));
        }

        $review['websiteCode'] = (string) $websiteCode;
        $fallback = $parent ?? $this->scopeConfig->getValue($path);
        // The Free Shipping module can have no configured minimum. Do not invent a numeric default.
        $review['parentValue'] = $path === Revision::THRESHOLD && $fallback === null
            ? null : $this->policy->numeric($fallback);

        return $review;
    }

    private function configValue(string $path, string $scope, int $id): ?string
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow(
            $db->select()->from($this->resource->getTableName('core_config_data'), 'value')
                ->where('scope = ?', $scope)->where('scope_id = ?', $id)->where('path = ?', $path)
                ->forUpdate(true)
        );

        return $row === false ? null : $this->policy->numeric($row['value']);
    }

    private function apply(array $review): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('core_config_data');
        $path = $review['path'] ?? Revision::PATH;
        $guard = $this->guard->forPath($path);
        $where = [
            'scope = ?' => 'websites',
            'scope_id = ?' => $review['websiteId'],
            'path = ?' => $path,
        ];
        if ($review['recordedBefore'] === null) {
            $count = $db->delete($table, $where + ['BINARY value = ?' => $review['recordedAfter']]);
        } elseif ($review['recordedAfter'] === null) {
            $count = $db->insert($table, [
                'scope' => 'websites',
                'scope_id' => $review['websiteId'],
                'path' => $path,
                'value' => $review['recordedBefore'],
            ]);
        } else {
            $count = $db->update(
                $table,
                ['value' => $review['recordedBefore']],
                $where + ['BINARY value = ?' => $review['recordedAfter']]
            );
        }
        if ($count !== 1 || $guard->value('websites', $review['websiteId'], true) <= $review['revision']) {
            throw new LocalizedException(__('The guarded configuration change was not committed.'));
        }
    }

    private function run(callable $callback): mixed
    {
        return $this->guard->synchronized(function () use ($callback): mixed {
            $db = $this->resource->getConnection();
            $db->beginTransaction();
            try {
                $result = $callback();
                $db->commit();

                return $result;
            } catch (\Throwable $exception) {
                $db->rollBack();
                throw $exception;
            }
        });
    }

    private function expired(array $plan): bool
    {
        return $plan['expires_at'] <= gmdate('Y-m-d H:i:s');
    }

    private function table(): string
    {
        return $this->resource->getTableName('kramkit_admin_activity_correction');
    }
}
