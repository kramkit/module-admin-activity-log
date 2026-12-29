<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Integration;

use KramKit\AdminActivityLog\Model\Evidence\Detector;
use KramKit\AdminActivityLog\Model\Evidence\Policy;
use KramKit\AdminActivityLog\Model\Evidence\Rules;
use KramKit\AdminActivityLog\Model\Evidence\WorkerState;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

class DetectorSingleEventLoadTest extends TestCase
{
    private const AT = '2026-10-01 12:00:00';

    public function testFiveHundredSingleEventSignalsUseBoundedStatementsAndKeepExactEvidence(): void
    {
        if (getenv('KRAMKIT_ACTIVITY_INTEGRATION') !== '1') {
            self::markTestSkipped('Use a disposable Magento integration database.');
        }
        $resource = ObjectManager::getInstance()->get(ResourceConnection::class);
        $db = $resource->getConnection();
        self::assertSame(0, $db->getTransactionLevel());
        $tables = [];
        try {
            foreach (['event', 'signal', 'evidence_state', 'finding', 'finding_event', 'notice', 'email_notice', 'admin_user']
                as $key
            ) {
                $name = $key === 'admin_user' ? $key : 'kramkit_admin_activity_' . $key;
                $table = 'detector_' . bin2hex(random_bytes(8));
                $source = $db->quoteIdentifier($resource->getTableName($name));
                $db->query('CREATE TEMPORARY TABLE ' . $db->quoteIdentifier($table) . ' LIKE ' . $source);
                $tables[$key] = $table;
            }
            $detector = $this->detector($db, $tables);
            $this->seedRecipients($db, $tables['admin_user']);
            $expected = $this->seedBurst($db, $tables);
            // Exercise the database rule comparison independent of the site's default collation.
            $db->query('ALTER TABLE ' . $db->quoteIdentifier($tables['finding'])
                . ' MODIFY rule_code VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL');
            $db->insertMultiple($tables['finding'], [
                $this->existingFinding(31, 4, strtoupper(Rules::SECURITY), self::AT),
                $this->existingFinding(73, 8, Rules::EXPORT, null),
            ]);
            $db->insert($tables['finding_event'], ['finding_id' => 31, 'event_id' => 4]);
            $db->insert($tables['notice'], ['finding_id' => 31, 'recipient_id' => 1, 'created_at' => self::AT]);
            $db->insert($tables['email_notice'], [
                'finding_id' => 31, 'recipient_id' => 2, 'created_at' => self::AT, 'status' => 'sent',
            ]);

            $this->checkStatementCount($detector, $db, $tables);
            $this->checkFindings($db, $tables, $expected);
            $allCount = $this->rowCount($db, $tables['finding']);
            $inboxCount = $this->rowCount($db, $tables['notice']);
            $emailCount = $this->rowCount($db, $tables['email_notice']);
            self::assertSame(500, $allCount);
            self::assertSame(498 * 32 + 1, $inboxCount);
            self::assertSame(498 * 32 + 1, $emailCount);

            // Replay both a pre-existing and a newly created trigger. Only the new rule can add a finding.
            $db->update($tables['admin_user'], ['is_active' => 0], ['user_id = ?' => 32]);
            $db->update($tables['signal'], ['evaluated_at' => null], ['event_id = ?' => 4]);
            $db->insert($tables['signal'], [
                'event_id' => 4, 'rule_code' => Rules::CHECKOUT, 'bucket' => 'site/second', 'occurred_at' => self::AT,
            ]);
            self::assertFalse($detector->execute());
            self::assertSame($allCount + 1, $this->rowCount($db, $tables['finding']));
            self::assertSame($inboxCount + 31, $this->rowCount($db, $tables['notice']));
            self::assertSame($emailCount + 31, $this->rowCount($db, $tables['email_notice']));
            $newId = $db->fetchOne($db->select()->from($tables['finding'], 'finding_id')
                ->where('trigger_event_id = ?', 4)->where('rule_code = ?', Rules::CHECKOUT));
            self::assertSame(range(1, 31), $this->recipients($db, $tables['notice'], (int) $newId));
            self::assertSame([...range(2, 31), 33], $this->recipients($db, $tables['email_notice'], (int) $newId));
            self::assertSame('sent', $db->fetchOne($db->select()->from($tables['email_notice'], 'status')
                ->where('finding_id = ?', 31)->where('recipient_id = ?', 2)));
            self::assertSame(0, (int) $db->fetchOne($db->select()->from($tables['signal'], 'COUNT(*)')
                ->where('evaluated_at IS NULL')));
        } finally {
            foreach ($tables as $table) {
                $db->dropTemporaryTable($table);
            }
        }
    }

    private function detector(AdapterInterface $db, array $tables): Detector
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnCallback(static function (string $name) use ($tables): string {
            $key = $name === 'admin_user' ? $name : substr($name, strlen('kramkit_admin_activity_'));
            return $tables[$key];
        });
        $policy = $this->createStub(Policy::class);
        $policy->method('recipientIds')->willReturn(range(1, 32));
        $policy->method('emailEnabled')->willReturn(true);
        $policy->method('emailRecipientIds')->willReturn(range(2, 33));
        return new Detector($resource, $policy, new Rules(), new WorkerState($resource));
    }

    private function seedRecipients(AdapterInterface $db, string $table): void
    {
        $db->insertMultiple($table, array_map(static fn (int $id): array => [
            'user_id' => $id,
            'username' => 'reviewer-' . $id,
            'password' => 'fixture',
            'is_active' => 1,
        ], range(1, 33)));
    }

    private function seedBurst(AdapterInterface $db, array $tables): array
    {
        $rules = [Rules::CHECKOUT, Rules::SECURITY, Rules::EXPORT];
        $events = [];
        $expected = [];
        foreach (range(1, 499) as $index) {
            $id = $index * 4;
            $rule = $rules[$index % count($rules)];
            $bucket = 'site/' . ($index % 2);
            $events[] = [
                'event_id' => $id,
                'event_type' => 'config.updated',
                'occurred_at' => self::AT,
                'outcome' => 'success',
                'correlation_id' => bin2hex(random_bytes(16)),
                'detection_pending' => 1,
                'pending_rule' => $rule,
                'pending_bucket' => $bucket,
            ];
            $expected[$id][$rule] = $bucket;
        }
        $db->insertMultiple($tables['event'], $events);
        $db->insert($tables['signal'], [
            'event_id' => 4, 'rule_code' => Rules::EXPORT, 'bucket' => 'legacy', 'occurred_at' => self::AT,
        ]);
        $expected[4][Rules::EXPORT] = 'legacy';
        return $expected;
    }

    private function existingFinding(int $id, int $trigger, string $rule, ?string $resolved): array
    {
        return [
            'finding_id' => $id,
            'rule_code' => $rule,
            'bucket' => 'stored',
            'trigger_event_id' => $trigger,
            'window_start' => self::AT,
            'window_end' => self::AT,
            'created_at' => self::AT,
            'resolved_at' => $resolved,
        ];
    }

    private function checkStatementCount(Detector $detector, AdapterInterface $db, array $tables): void
    {
        $profiler = $db->getProfiler();
        $enabled = $profiler->getEnabled();
        $profiler->clear()->setEnabled(true);
        try {
            self::assertFalse($detector->execute());
            self::assertLessThanOrEqual(65, $profiler->getTotalNumQueries());
            $queries = array_map(static fn ($query): string => $query->getQuery(), $profiler->getQueryProfiles());
            foreach (['finding', 'finding_event', 'notice', 'email_notice'] as $key) {
                $table = preg_quote($db->quoteIdentifier($tables[$key]), '/');
                $inserts = array_filter(
                    $queries,
                    static fn (string $sql): bool => preg_match('/^INSERT\s+INTO\s+' . $table . '\s/i', $sql) === 1
                );
                self::assertCount(8, $inserts, $key);
            }
            $lookups = array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'submitted_groups'));
            self::assertCount(16, $lookups);
        } finally {
            $profiler->clear()->setEnabled($enabled);
        }
    }

    private function checkFindings(AdapterInterface $db, array $tables, array $expected): void
    {
        $findings = $db->fetchAll($db->select()->from($tables['finding'])->order('finding_id ASC'));
        $links = $db->fetchPairs($db->select()->from($tables['finding_event'], ['finding_id', 'event_id']));
        $lastTrigger = 0;
        $lastRule = '';
        foreach ($findings as $finding) {
            $id = (int) $finding['finding_id'];
            $eventId = (int) $finding['trigger_event_id'];
            $rule = $id === 31 ? strtolower($finding['rule_code']) : $finding['rule_code'];
            self::assertArrayHasKey($rule, $expected[$eventId]);
            if ($id === 31 || $id === 73) {
                self::assertSame('stored', $finding['bucket']);
                self::assertSame($id === 31 ? self::AT : null, $finding['resolved_at']);
                if ($id === 31) {
                    self::assertSame(strtoupper(Rules::SECURITY), $finding['rule_code']);
                    self::assertSame(4, (int) $links[$id]);
                } else {
                    self::assertArrayNotHasKey($id, $links);
                }
            } else {
                self::assertSame($expected[$eventId][$rule], $finding['bucket']);
                self::assertSame($eventId, (int) $links[$id]);
                self::assertTrue($eventId > $lastTrigger || ($eventId === $lastTrigger && $rule > $lastRule));
                $lastTrigger = $eventId;
                $lastRule = $rule;
            }
            self::assertSame(self::AT, $finding['window_start']);
            self::assertSame(self::AT, $finding['window_end']);
            unset($expected[$eventId][$rule]);
        }
        self::assertSame([], array_filter($expected));
        self::assertCount(499, $links);
        self::assertSame(0, (int) $db->fetchOne($db->select()->from($tables['event'], 'COUNT(*)')
            ->where('detection_pending = 1')));
    }

    private function recipients(AdapterInterface $db, string $table, int $findingId): array
    {
        return array_map('intval', $db->fetchCol($db->select()->from($table, 'recipient_id')
            ->where('finding_id = ?', $findingId)->order('recipient_id ASC')));
    }

    private function rowCount(AdapterInterface $db, string $table): int
    {
        return (int) $db->fetchOne($db->select()->from($table, 'COUNT(*)'));
    }
}
