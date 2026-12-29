<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Integration;

use KramKit\AdminActivityLog\Model\Evidence\Detector;
use KramKit\AdminActivityLog\Model\Evidence\EmailNotices;
use KramKit\AdminActivityLog\Model\Evidence\FindingEmailMessage;
use KramKit\AdminActivityLog\Model\Evidence\Policy;
use KramKit\AdminActivityLog\Model\Evidence\Rules;
use KramKit\AdminActivityLog\Model\Evidence\WorkerState;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Backend\App\Area\FrontNameResolver;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Mail\TransportInterfaceFactory;
use Magento\Store\Model\Store;
use PHPUnit\Framework\TestCase;

class FindingEmailTest extends TestCase
{
    private AdapterInterface $db;
    private ResourceConnection $base;
    private ResourceConnection $resource;
    private array $tables = [];
    private array $users = [];
    private array $roles = [];
    private array $recipients = [];
    private bool $enabled = false;
    private array $messages = [];
    private int $preparationFailures = 0;
    private bool $failHandoff = false;
    private ?\Closure $afterPreparation = null;

    protected function setUp(): void
    {
        if (getenv('KRAMKIT_ACTIVITY_INTEGRATION') !== '1') {
            self::markTestSkipped('Use a disposable Magento integration database.');
        }
        $this->base = ObjectManager::getInstance()->get(ResourceConnection::class);
        $this->db = $this->base->getConnection();
        self::assertSame(0, $this->db->getTransactionLevel());
        foreach (['event', 'signal', 'evidence_state', 'finding', 'finding_event', 'notice', 'email_notice'] as $suffix) {
            $name = 'kramkit_admin_activity_' . $suffix;
            $table = 'finding_email_' . bin2hex(random_bytes(8));
            $source = $this->db->quoteIdentifier($this->base->getTableName($name));
            $this->db->query('CREATE TEMPORARY TABLE ' . $this->db->quoteIdentifier($table) . ' LIKE ' . $source);
            $this->tables[$name] = $table;
        }
        $this->resource = $this->createStub(ResourceConnection::class);
        $this->resource->method('getConnection')->willReturn($this->db);
        $this->resource->method('getTableName')->willReturnCallback(fn (string $name): string =>
            $this->tables[$name] ?? $this->base->getTableName($name)
        );
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        if ($this->roles) {
            $this->db->delete($this->base->getTableName('authorization_role'), ['role_id IN (?)' => $this->roles]);
        }
        if ($this->users) {
            $this->db->delete($this->base->getTableName('admin_user'), ['user_id IN (?)' => $this->users]);
        }
        foreach ($this->tables as $table) {
            $this->db->dropTemporaryTable($table);
        }
    }

    public function testOptInRendersMinimalEmailAndEnforcesIndependentRecipientQuotas(): void
    {
        [$first, , $firstEmail] = $this->recipient();
        [$second, , $secondEmail] = $this->recipient();
        $this->recipients = [$first, $second];
        [$detector, $worker] = $this->workers();

        $this->detect($detector, 100);
        $worker->deliver();
        self::assertSame([], $this->messages);
        self::assertSame([], $this->statuses($first));

        $this->enabled = true;
        $this->detect($detector, 101);
        $this->detect($detector, 102);
        $worker->deliver();
        $worker->deliver();
        self::assertSame(['handed_off', 'pending'], $this->statuses($first));
        self::assertSame(['handed_off', 'pending'], $this->statuses($second));
        self::assertSame([$firstEmail, $secondEmail], array_map(
            static fn (EmailMessageInterface $message): string => $message->getTo()[0]->getEmail(),
            $this->messages
        ));

        $message = $this->messages[0];
        $part = $message->getSymfonyMessage()->getBody();
        self::assertInstanceOf(\Symfony\Component\Mime\Part\TextPart::class, $part);
        $body = $part->getBody();
        $findingId = (int) $this->db->fetchOne(
            $this->db->select()->from($this->table('finding'), 'finding_id')->where('trigger_event_id = ?', 101)
        );
        self::assertSame('Admin Activity Log finding', $message->getSubject());
        self::assertStringContainsString("Finding #$findingId: Security setting changed.", $body);
        self::assertStringContainsString(
            "https://admin.example.test/platform/manager/kramkit_adminactivity/finding/email/finding_id/$findingId/",
            $body
        );
        foreach (['key/', 'SID', $firstEmail, 'synthetic-evidence-東京'] as $excluded) {
            self::assertStringNotContainsString($excluded, $body);
        }

        $this->ageHandoff($first);
        $worker->deliver();
        self::assertCount(3, $this->messages);
        self::assertSame(['handed_off', 'handed_off'], $this->statuses($first));
        self::assertSame(['handed_off', 'pending'], $this->statuses($second));
    }

    public function testEligibilityIsRecheckedAfterPreparingTheMessage(): void
    {
        [$revoked, $role] = $this->recipient();
        [$inactive] = $this->recipient();
        [$removed] = $this->recipient();
        $this->enabled = true;
        $this->recipients = [$revoked, $inactive, $removed];
        [$detector, $worker] = $this->workers();
        $this->detect($detector, 100);
        $this->db->update($this->base->getTableName('admin_user'), ['is_active' => 0], ['user_id = ?' => $inactive]);
        $this->recipients = [$revoked, $inactive];
        $this->afterPreparation = function () use ($role): void {
            $this->db->delete($this->base->getTableName('authorization_rule'), [
                'role_id = ?' => $role, 'resource_id = ?' => 'KramKit_AdminActivityLog::findings',
            ]);
        };
        $worker->deliver();
        self::assertSame([], $this->messages);
        foreach ([$revoked, $inactive, $removed] as $id) {
            self::assertSame(['suppressed'], $this->statuses($id));
        }

        [$eligible] = $this->recipient();
        $this->recipients = [$eligible];
        $this->detect($detector, 101);
        $this->enabled = false;
        $worker->deliver();
        $this->enabled = true;
        $worker->deliver();
        self::assertSame(['suppressed'], $this->statuses($eligible));
        self::assertSame([], $this->messages);
    }

    public function testOnlyPreparationFailuresRetryAndUncertainHandoffsUseQuota(): void
    {
        [$recipient] = $this->recipient();
        $this->enabled = true;
        $this->recipients = [$recipient];
        [$detector, $worker] = $this->workers();
        $this->detect($detector, 100);
        $this->detect($detector, 101);
        $this->preparationFailures = 1;
        $this->failHandoff = true;
        $worker->deliver();
        $worker->deliver();
        self::assertCount(1, $this->messages);
        self::assertSame(['pending', 'uncertain'], $this->statuses($recipient));

        $this->db->update($this->table('email_notice'), ['retry_at' => null], ['status = ?' => 'pending']);
        $worker->deliver();
        self::assertCount(1, $this->messages);

        $this->ageHandoff($recipient);
        $this->failHandoff = false;
        $worker->deliver();
        $worker->deliver();
        self::assertCount(2, $this->messages);
        self::assertSame(['handed_off', 'uncertain'], $this->statuses($recipient));

        $this->detect($detector, 102);
        $this->db->update($this->table('email_notice'), [
            'status' => 'sending', 'handoff_at' => gmdate('Y-m-d H:i:s', time() - 1800),
        ], ['status = ?' => 'pending']);
        $worker->deliver();
        self::assertSame(['handed_off', 'uncertain', 'uncertain'], $this->statuses($recipient));
        self::assertCount(2, $this->messages);
    }

    private function workers(): array
    {
        $policy = $this->createStub(Policy::class);
        $policy->method('emailEnabled')->willReturnCallback(fn (): bool => $this->enabled);
        $policy->method('emailRecipientIds')->willReturnCallback(fn (): array => $this->recipients);
        $policy->method('alertLimit')->willReturn(1);
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnMap([
            [FrontNameResolver::XML_PATH_CUSTOM_ADMIN_URL, ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
                null, 'https://admin.example.test/platform/'],
        ]);
        $config->method('isSetFlag')->willReturnCallback(static fn (string $key): bool =>
            in_array($key, [Store::XML_PATH_USE_REWRITES, FrontNameResolver::XML_PATH_USE_CUSTOM_ADMIN_URL], true)
        );
        $frontName = $this->createStub(FrontNameResolver::class);
        $frontName->method('getFrontName')->willReturn('manager');
        $om = ObjectManager::getInstance();
        $fakeTransport = $this->createStub(TransportInterfaceFactory::class);
        $fakeTransport->method('create')->willReturnCallback(function (array $data): TransportInterface {
            if ($this->preparationFailures > 0) {
                --$this->preparationFailures;
                throw new \RuntimeException('Synthetic preparation error.');
            }
            if ($this->afterPreparation !== null) {
                ($this->afterPreparation)();
                $this->afterPreparation = null;
            }
            $transport = $this->createStub(TransportInterface::class);
            $transport->method('sendMessage')->willReturnCallback(function () use ($data): void {
                self::assertSame(0, $this->db->getTransactionLevel());
                $this->messages[] = $data['message'];
                if ($this->failHandoff) {
                    throw new \RuntimeException('Synthetic error after relay acceptance.');
                }
            });
            return $transport;
        });
        $builders = $this->createStub(TransportBuilderFactory::class);
        $builders->method('create')->willReturnCallback(
            static fn (): TransportBuilder => $om->create(TransportBuilder::class, ['mailTransportFactory' => $fakeTransport])
        );
        $message = $om->create(FindingEmailMessage::class, [
            'config' => $config, 'admin' => $frontName, 'transport' => $builders,
        ]);
        $state = new WorkerState($this->resource);
        return [
            new Detector($this->resource, $policy, new Rules(), $state),
            new EmailNotices($this->resource, $policy, $state, $message),
        ];
    }

    private function recipient(): array
    {
        $users = $this->base->getTableName('admin_user');
        $roles = $this->base->getTableName('authorization_role');
        $rules = $this->base->getTableName('authorization_rule');
        $name = 'fixture-' . bin2hex(random_bytes(8));
        $email = $name . '@example.test';
        $this->db->insert($users, ['username' => $name, 'email' => $email, 'password' => '*', 'is_active' => 1]);
        $this->users[] = $user = (int) $this->db->lastInsertId($users);
        $this->db->insert($roles, ['role_type' => 'G', 'tree_level' => 1, 'role_name' => $name]);
        $this->roles[] = $role = (int) $this->db->lastInsertId($roles);
        $this->db->insert($roles, [
            'parent_id' => $role, 'tree_level' => 2, 'role_type' => 'U', 'user_id' => $user,
            'user_type' => UserContextInterface::USER_TYPE_ADMIN, 'role_name' => $name,
        ]);
        $this->roles[] = (int) $this->db->lastInsertId($roles);
        foreach (['KramKit_AdminActivityLog::view', 'KramKit_AdminActivityLog::findings'] as $grant) {
            $this->db->insert($rules, ['role_id' => $role, 'resource_id' => $grant, 'permission' => 'allow']);
        }
        return [$user, $role, $email];
    }

    private function detect(Detector $detector, int $event): void
    {
        $this->db->insert($this->table('signal'), [
            'event_id' => $event, 'rule_code' => Rules::SECURITY, 'bucket' => 'synthetic-evidence-東京',
            'occurred_at' => gmdate('Y-m-d H:i:s'),
        ]);
        self::assertFalse($detector->execute());
    }

    private function statuses(int $recipient): array
    {
        return $this->db->fetchCol($this->db->select()->from($this->table('email_notice'), 'status')
            ->where('recipient_id = ?', $recipient)->order('finding_id ASC'));
    }

    private function ageHandoff(int $recipient): void
    {
        $this->db->update($this->table('email_notice'), ['handoff_at' => gmdate('Y-m-d H:i:s', time() - 3700)], [
            'recipient_id = ?' => $recipient, 'handoff_at IS NOT NULL',
        ]);
    }

    private function table(string $suffix): string
    {
        return $this->tables['kramkit_admin_activity_' . $suffix];
    }
}
