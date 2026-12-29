<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Integration;

use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\Correction\Plans;
use KramKit\AdminActivityLog\Model\Correction\Policy;
use KramKit\AdminActivityLog\Model\Correction\Revision;
use KramKit\AdminActivityLog\Model\Correction\Targets;
use KramKit\AdminActivityLog\Model\EventRecorder;
use Magento\Authorization\Model\Acl\Role\Group;
use Magento\Authorization\Model\Role;
use Magento\Authorization\Model\Rules;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Magento\User\Model\User;
use PHPUnit\Framework\TestCase;

/** Run only on a disposable Magento database with CREATE and DROP TRIGGER privileges. */
class CorrectionTest extends TestCase
{
    private ObjectManager $om;
    private ResourceConnection $resource;
    private AdapterInterface $db;
    private Session $session;
    private User $actor;
    private string $correlation;
    private string $websiteCode;
    private int $websiteId = 0;
    private int $storeId = 0;
    private array $guards = [];
    private array $actors = [];
    private array $roles = [];

    protected function setUp(): void
    {
        if (getenv('KRAMKIT_ACTIVITY_CORRECTION_INTEGRATION') !== '1') {
            self::markTestSkipped('Enable only on a disposable Magento database with trigger privileges.');
        }
        $this->om = ObjectManager::getInstance();
        $this->resource = $this->om->get(ResourceConnection::class);
        $connection = $this->resource->getConnection();
        if ($connection->getTransactionLevel() !== 0) {
            self::markTestSkipped('Trigger and committed-approval tests require a bootstrap without an outer transaction.');
        }
        $this->db = $connection;
        $this->correlation = bin2hex(random_bytes(16));
        $this->websiteCode = 'correction_' . substr($this->correlation, 0, 10);
        $this->session = new class (fn (): User => $this->actor) extends Session {
            public function __construct(private readonly \Closure $actor)
            {
            }

            public function getUser(): User
            {
                return ($this->actor)();
            }
        };

        $websiteTable = $this->table('store_website');
        $this->db->insert($websiteTable, ['code' => $this->websiteCode, 'name' => 'Correction Website']);
        $this->websiteId = (int) $this->db->lastInsertId($websiteTable);
        $groupTable = $this->table('store_group');
        $root = (int) $this->om->get(StoreManagerInterface::class)->getDefaultStoreView()->getRootCategoryId();
        $this->db->insert($groupTable, [
            'code' => $this->websiteCode, 'website_id' => $this->websiteId,
            'name' => 'Correction Store Group', 'root_category_id' => $root,
        ]);
        $groupId = (int) $this->db->lastInsertId($groupTable);
        $storeTable = $this->table('store');
        $this->db->insert($storeTable, [
            'code' => $this->websiteCode, 'website_id' => $this->websiteId, 'group_id' => $groupId,
            'name' => 'Correction Store View', 'is_active' => 1,
        ]);
        $this->storeId = (int) $this->db->lastInsertId($storeTable);
        $this->db->update($groupTable, ['default_store_id' => $this->storeId], ['group_id = ?' => $groupId]);
        $this->db->update($websiteTable, ['default_group_id' => $groupId], ['website_id = ?' => $this->websiteId]);
        $this->om->get(StoreManagerInterface::class)->reinitStores();
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        $removed = [];
        $triggerFailure = null;
        foreach ($this->guards as $path => $guard) {
            try {
                self::assertSame('missing', $guard->changeInstallation(false));
                $removed[] = $path;
            } catch (\Throwable $error) {
                $triggerFailure ??= $error;
            }
        }
        $events = $this->eventIds();
        if ($events) {
            $this->db->delete($this->table('kramkit_admin_activity_correction'), ['source_event_id IN (?)' => $events]);
            $this->db->delete($this->table('kramkit_admin_activity_outbox'), ['event_id IN (?)' => $events]);
            $this->db->delete($this->table('kramkit_admin_activity_event'), ['event_id IN (?)' => $events]);
        }
        if ($this->storeId) {
            $this->db->delete($this->table('core_config_data'), ['scope = ?' => 'stores', 'scope_id = ?' => $this->storeId]);
        }
        if ($this->websiteId) {
            $this->db->delete($this->table('core_config_data'), ['scope = ?' => 'websites', 'scope_id = ?' => $this->websiteId]);
            $this->db->delete($this->table('store_website'), ['website_id = ?' => $this->websiteId]);
        }
        foreach ($this->actors as $actor) {
            $this->db->delete($this->table('authorization_role'), ['user_id = ?' => $actor, 'role_type = ?' => 'U']);
            $this->db->delete($this->table('admin_user'), ['user_id = ?' => $actor]);
        }
        foreach ($this->roles as $role) {
            $this->db->delete($this->table('authorization_role'), ['role_id = ?' => $role]);
        }
        foreach ($removed as $path) {
            $this->db->delete($this->table('kramkit_admin_activity_setting_revision'), ['path = ?' => $path]);
        }
        $this->om->get(StoreManagerInterface::class)->reinitStores();
        $this->om->get(ReinitableConfigInterface::class)->reinit();
        if ($triggerFailure !== null) {
            throw $triggerFailure;
        }
        self::assertSame([], $this->eventIds());
    }

    public function testRestoresFiveNativeSettingsAndRefreshesMagentoConfiguration(): void
    {
        $native = array_unique(array_column(Targets::all(), 'permission'));
        $requester = $this->createActor([Policy::REQUEST_PERMISSION, ...$native]);
        $reviewer = $this->createActor([Policy::APPROVE_PERMISSION, ...$native]);
        $plans = $this->plans();
        $runtime = $this->om->get(ReinitableConfigInterface::class);

        foreach ([
            Targets::FLAT_RATE_ENABLED => ['1', '0'],
            Targets::FREE_SHIPPING_ENABLED => ['0', '1'],
            Targets::GUEST_CHECKOUT => [null, '0'],
            Targets::MINIMUM_ORDER_ENABLED => ['0', '1'],
            Targets::MINIMUM_ORDER_AMOUNT => ['37.50', '48.25'],
        ] as $path => [$before, $after]) {
            $guard = $this->install($path);
            if ($before !== null) {
                $this->write($path, $before);
            }
            $source = $this->write($path, $after);
            $runtime->reinit();
            self::assertSame($after, $runtime->getValue($path, 'website', $this->websiteCode));

            $this->actor = $requester;
            $review = $plans->preview($source);
            self::assertSame($before, $review['recordedBefore']);
            self::assertSame($after, $review['recordedAfter']);
            [$id, $token] = $this->proposal($plans, $source, $review);

            $this->actor = $reviewer;
            $receipt = $this->withContext(fn (): int => $plans->approve($id, $token));
            self::assertSame($receipt, $plans->approve($id, $token));
            self::assertSame($before, $this->physicalValue($path));
            self::assertSame($before ?? $review['parentValue'], $runtime->getValue($path, 'website', $this->websiteCode));
            self::assertGreaterThan($review['revision'], $guard->value('websites', $this->websiteId));

            $row = $this->db->fetchRow($this->db->select()->from($this->table('kramkit_admin_activity_event'))
                ->where('event_id = ?', $receipt));
            self::assertSame('config.corrected', $row['event_type']);
            self::assertSame($source, (int) $row['parent_event_id']);
            self::assertSame($path, $row['entity_id']);
            $this->actor = $requester;
            $this->denied(fn () => $plans->preview($receipt), 'outside the reviewed correction workflow');
        }

        $this->write(Targets::GUEST_CHECKOUT, '0', 'stores', $this->storeId);
        $source = $this->write(Targets::GUEST_CHECKOUT, '1');
        [$id, $token] = $this->proposal($plans, $source, $plans->preview($source));
        $this->actor = $reviewer;
        $this->withContext(fn (): int => $plans->approve($id, $token));
        self::assertNull($this->physicalValue(Targets::GUEST_CHECKOUT));
        self::assertSame('0', $runtime->getValue(Targets::GUEST_CHECKOUT, 'store', $this->websiteCode));

        $this->write(Targets::GUEST_CHECKOUT, '1');
        $source = $this->write(Targets::GUEST_CHECKOUT, null);
        $this->actor = $requester;
        [$id, $token] = $this->proposal($plans, $source, $plans->preview($source));
        $this->actor = $reviewer;
        $this->withContext(fn (): int => $plans->approve($id, $token));
        self::assertSame('1', $this->physicalValue(Targets::GUEST_CHECKOUT));
        self::assertSame('0', $runtime->getValue(Targets::GUEST_CHECKOUT, 'store', $this->websiteCode));
    }

    public function testDeniesUnpermittedAndStalePlansAndRollsBackWithoutAReceipt(): void
    {
        $path = Targets::GUEST_CHECKOUT;
        $guard = $this->install($path);
        $requester = $this->createActor([Policy::REQUEST_PERMISSION, Policy::APPROVE_PERMISSION, Targets::permission($path)]);
        $reviewer = $this->createActor([Policy::APPROVE_PERMISSION, Targets::permission($path)]);
        $shipping = $this->createActor([Policy::APPROVE_PERMISSION, Targets::permission(Targets::FLAT_RATE)]);
        $plans = $this->plans();

        $this->actor = $requester;
        $source = $this->write($path, '0');
        [$id, $token] = $this->proposal($plans, $source, $plans->preview($source));
        $this->denied(fn () => $plans->approve($id, $token), 'different administrator');
        $this->actor = $shipping;
        self::assertNotContains($id, array_map('intval', array_column($plans->pending(0), 'plan_id')));
        $this->denied(fn () => $plans->detail($id), 'permission for the selected setting');
        $this->denied(fn () => $plans->approve($id, $token), 'permission for the selected setting');
        $this->denied(fn () => $plans->reject($id, $token), 'permission for the selected setting');
        $this->actor = $reviewer;
        self::assertContains($id, array_map('intval', array_column($plans->pending(0), 'plan_id')));
        $this->denied(fn () => $plans->approve($id, str_repeat('a', 64)), 'review it again');

        $this->rawWrite($path, '1');
        $this->rawWrite($path, '0');
        $this->denied(fn () => $plans->approve($id, $token), 'no longer matches the current configuration revision');
        $receipt = $this->withContext(fn (): int => $plans->reject($id, $token));
        self::assertSame($receipt, $plans->reject($id, $token));
        self::assertSame('0', $this->physicalValue($path));

        $this->actor = $requester;
        $source = $this->write($path, '1');
        $review = $plans->preview($source);
        [$id, $token] = $this->proposal($plans, $source, $review);
        $this->actor = $reviewer;
        $this->revokeWhileCheckingApproval($requester, $plans, $id, $token, $path);
        $requesterRow = ['user_id = ?' => (int) $requester->getId()];
        $this->db->update($this->table('admin_user'), ['is_active' => 0], $requesterRow);
        try {
            $this->denied(fn () => $plans->approve($id, $token), 'requires activity correction');
        } finally {
            $this->db->update($this->table('admin_user'), ['is_active' => 1], $requesterRow);
        }
        $recorder = $this->createMock(EventRecorder::class);
        $recorder->expects(self::once())->method('record')->willReturn(null);
        $this->denied(fn () => $this->plans($recorder)->approve($id, $token), 'receipt could not be saved');
        self::assertSame('1', $this->physicalValue($path));
        self::assertSame($review['revision'], $guard->value('websites', $this->websiteId));
        self::assertSame('pending', $plans->detail($id)['status']);

        self::assertSame('missing', $guard->changeInstallation(false));
        self::assertSame('installed', $guard->changeInstallation(true));
        self::assertGreaterThan($review['epoch'], $guard->requireEpoch());
        $this->denied(fn () => $plans->approve($id, $token), 'no longer matches the current configuration revision');

        $this->actor = $requester;
        $source = $this->write($path, '0');
        [$id, $token] = $this->proposal($plans, $source, $plans->preview($source));
        $this->changeAndRestoreDefault($path);
        $this->actor = $reviewer;
        $this->denied(fn () => $plans->approve($id, $token), 'no longer matches the reviewed state');
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }

    private function plans(?EventRecorder $recorder = null): Plans
    {
        $args = ['session' => $this->session];
        if ($recorder !== null) {
            $args['events'] = $recorder;
        }
        return $this->om->create(Plans::class, $args);
    }

    private function install(string $path): Revision
    {
        $guard = $this->om->get(Revision::class)->forPath($path);
        self::assertSame('missing', $guard->contractStatus(), 'Use an isolated database with fresh guards.');
        $existing = $this->db->fetchAll($this->db->select()->from($this->table('kramkit_admin_activity_setting_revision'))
            ->where('path = ?', $path));
        self::assertSame([], $existing, 'Use an isolated database without prior correction evidence for this path.');
        $this->guards[$path] = $guard;
        self::assertSame('installed', $guard->changeInstallation(true));
        return $guard;
    }

    private function createActor(array $permissions): User
    {
        $name = $this->websiteCode . '_' . count($this->actors);
        $role = $this->om->create(Role::class)->setRoleName($name)->setRoleType(Group::ROLE_TYPE)
            ->setUserType(UserContextInterface::USER_TYPE_ADMIN);
        $this->withContext(fn () => $role->save());
        $this->roles[] = (int) $role->getId();
        $rules = $this->om->create(Rules::class)->setRoleId($role->getId())->setResources($permissions);
        $this->withContext(fn () => $rules->saveRel());
        $user = $this->om->create(User::class)->setFirstname('Correction')->setLastname('Reviewer')
            ->setUsername($name)->setEmail($name . '@example.com')->setIsActive(1)->setRoleId($role->getId())
            ->setPassword('F9!' . bin2hex(random_bytes(12)));
        $this->withContext(fn () => $user->save());
        $this->actors[] = (int) $user->getId();
        return $user;
    }

    private function proposal(Plans $plans, int $source, array $review): array
    {
        $policy = $this->om->get(Policy::class);
        $token = $policy->fingerprint($review);
        $id = $plans->propose($source, 'accidental_override', $token);
        self::assertSame($id, $plans->propose($source, 'accidental_override', $token));
        return [$id, $token];
    }

    private function write(string $path, ?string $value, string $scope = 'websites', ?int $scopeId = null): int
    {
        $scopeId ??= $this->websiteId;
        $config = $this->om->create(Value::class);
        $existing = $this->db->fetchOne($this->db->select()->from($this->table('core_config_data'), 'config_id')
            ->where('scope = ?', $scope)->where('scope_id = ?', $scopeId)->where('path = ?', $path));
        if ($existing !== false) {
            $config->load($existing);
        }
        if ($value === null) {
            self::assertNotFalse($existing);
            $this->withContext(fn () => $config->delete());
        } else {
            $config->setPath($path)->setScope($scope)->setScopeId($scopeId)->setValue($value);
            $this->withContext(fn () => $config->save());
        }
        $event = $this->db->fetchOne($this->db->select()->from($this->table('kramkit_admin_activity_event'), 'event_id')
            ->where('correlation_id = ?', $this->correlation)->where('entity_id = ?', $path)
            ->where('scope = ?', "$scope/$scopeId")->order('event_id DESC')->limit(1));
        self::assertGreaterThan(0, (int) $event, 'The native write must create a journal event.');
        return (int) $event;
    }

    private function rawWrite(string $path, string $value): void
    {
        $this->db->update($this->table('core_config_data'), ['value' => $value], [
            'scope = ?' => 'websites', 'scope_id = ?' => $this->websiteId, 'path = ?' => $path,
        ]);
    }

    private function revokeWhileCheckingApproval(User $requester, Plans $plans, int $id, string $token, string $path): void
    {
        $table = $this->table('authorization_rule');
        $rule = $this->db->fetchRow($this->db->select()->from($table)
            ->where('role_id = ?', (int) $requester->getAclRole())
            ->where('resource_id = ?', Targets::permission($path)));
        self::assertIsArray($rule);
        // Bypass Magento's cache invalidation to verify that approval reads current grants.
        $this->db->delete($table, ['rule_id = ?' => $rule['rule_id']]);
        try {
            $this->denied(fn () => $plans->approve($id, $token), 'requires activity correction');
        } finally {
            $this->db->insert($table, $rule);
        }
    }

    private function changeAndRestoreDefault(string $path): void
    {
        $table = $this->table('core_config_data');
        $original = $this->db->fetchRow($this->db->select()->from($table, 'value')
            ->where('path = ?', $path)->where('scope = ?', 'default')->where('scope_id = ?', 0));
        $change = $original !== false && $original['value'] === '0' ? '1' : '0';
        try {
            $this->db->insertOnDuplicate($table, [
                'scope' => 'default', 'scope_id' => 0, 'path' => $path, 'value' => $change,
            ], ['value']);
        } finally {
            $where = ['scope = ?' => 'default', 'scope_id = ?' => 0, 'path = ?' => $path];
            if ($original === false) {
                $this->db->delete($table, $where);
            } else {
                $this->db->update($table, ['value' => $original['value']], $where);
            }
        }
    }

    private function physicalValue(string $path): ?string
    {
        $row = $this->db->fetchRow($this->db->select()->from($this->table('core_config_data'), 'value')
            ->where('path = ?', $path)->where('scope = ?', 'websites')->where('scope_id = ?', $this->websiteId));
        return $row === false ? null : $row['value'];
    }

    private function eventIds(): array
    {
        return $this->db->fetchCol($this->db->select()->from($this->table('kramkit_admin_activity_event'), 'event_id')
            ->where('correlation_id = ?', $this->correlation));
    }

    private function withContext(callable $operation): mixed
    {
        return $this->om->get(Context::class)->run($operation, 'queue', $this->correlation, null, 'integration:correction');
    }

    private function denied(callable $operation, string $message): void
    {
        try {
            $operation();
            self::fail('The action should be unavailable.');
        } catch (LocalizedException $error) {
            self::assertStringContainsString($message, $error->getMessage());
        }
    }
}
