<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Integration;

use KramKit\AdminActivityLog\Cron\Evidence\Detect;
use KramKit\AdminActivityLog\Model\Evidence\Detector;
use KramKit\AdminActivityLog\Model\Evidence\Notices;
use KramKit\AdminActivityLog\Model\Evidence\Policy;
use KramKit\AdminActivityLog\Model\Evidence\Rules;
use KramKit\AdminActivityLog\Model\Evidence\WorkerState;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;

class DetectorLoadTest extends TestCase
{
    public function testMixedRulePageBoundaryAndExpiryUnderContinuousIntake(): void
    {
        if (getenv('KRAMKIT_ACTIVITY_INTEGRATION') !== '1') {
            self::markTestSkipped('Use a disposable Magento integration database.');
        }
        $base = ObjectManager::getInstance()->get(ResourceConnection::class);
        $db = $base->getConnection();
        self::assertSame(0, $db->getTransactionLevel());
        $tables = [];
        try {
            foreach (['event', 'signal', 'evidence_state', 'finding', 'finding_event', 'notice'] as $suffix) {
                $name = 'kramkit_admin_activity_' . $suffix;
                $table = 'queue_' . bin2hex(random_bytes(8));
                // Native LIKE omits foreign keys that cannot reference a session-local table.
                $source = $db->quoteIdentifier($base->getTableName($name));
                $db->query('CREATE TEMPORARY TABLE ' . $db->quoteIdentifier($table) . ' LIKE ' . $source);
                $tables[$name] = $table;
            }
            $resource = $this->createStub(ResourceConnection::class);
            $resource->method('getConnection')->willReturn($db);
            $resource->method('getTableName')->willReturnCallback(static fn (string $name) => $tables[$name]);
            $policy = $this->createStub(Policy::class);
            $policy->method('recipientIds')->willReturn([]);
            $policy->method('findingDays')->willReturn(180);
            $state = new WorkerState($resource);
            $detector = new Detector($resource, $policy, new Rules(), $state);
            $signals = $tables['kramkit_admin_activity_signal'];
            $events = $tables['kramkit_admin_activity_event'];
            $findings = $tables['kramkit_admin_activity_finding'];
            $now = gmdate('Y-m-d H:i:s');
            $older = gmdate('Y-m-d H:i:s', time() - 4 * 86400);
            $data = [];
            foreach (range(1, 500) as $id) {
                $data[] = [
                    'event_id' => $id, 'rule_code' => Rules::REPRICING, 'bucket' => 'queue', 'occurred_at' => $now,
                ];
            }
            $data[] = [
                'event_id' => 500, 'rule_code' => Rules::SIGN_IN, 'bucket' => 'installation', 'occurred_at' => $now,
            ];
            $db->insertMultiple($signals, $data);
            self::assertTrue($detector->execute());
            self::assertSame(Rules::SIGN_IN, $db->fetchOne(
                $db->select()->from($signals, 'rule_code')->where('evaluated_at IS NULL')
            ));
            self::assertFalse($detector->execute());
            self::assertSame(1, (int) $db->fetchOne($db->select()->from($findings, 'COUNT(*)')));
            $db->insert($events, [
                'event_id' => 501, 'occurred_at' => $now, 'event_type' => 'product.updated',
                'outcome' => 'success', 'correlation_id' => bin2hex(random_bytes(16)),
                'detection_pending' => 1, 'pending_rule' => Rules::REPRICING, 'pending_bucket' => 'queue',
            ]);
            $expired = [];
            foreach (range(502, 1801) as $id) {
                $expired[] = [
                    'event_id' => $id, 'rule_code' => Rules::REPRICING, 'bucket' => 'other',
                    'occurred_at' => $older, 'evaluated_at' => $older,
                ];
            }
            $db->insertMultiple($signals, $expired);
            self::assertTrue($detector->prune());
            self::assertSame(800, (int) $db->fetchOne(
                $db->select()->from($signals, 'COUNT(*)')->where('event_id > 501')
            ));
            $cron = new Detect($detector, new Notices($resource, $policy, $state));
            $cron->execute();
            $cron->execute();
            self::assertSame(502, (int) $db->fetchOne($db->select()->from($signals, 'COUNT(*)')));
            self::assertSame(0, (int) $db->fetchOne($db->select()->from($events, 'detection_pending')));
            self::assertSame(1, (int) $db->fetchOne($db->select()->from($findings, 'COUNT(*)')));
        } finally {
            foreach ($tables as $table) {
                $db->dropTemporaryTable($table);
            }
        }
    }
}
