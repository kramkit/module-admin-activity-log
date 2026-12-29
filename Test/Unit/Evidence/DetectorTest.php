<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Evidence;

use KramKit\AdminActivityLog\Model\Evidence\Detector;
use KramKit\AdminActivityLog\Model\Evidence\Policy;
use KramKit\AdminActivityLog\Model\Evidence\Rules;
use KramKit\AdminActivityLog\Model\Evidence\WorkerState;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;

class DetectorTest extends TestCase
{
    private const EVENTS = 'kramkit_admin_activity_event';
    private const SIGNALS = 'kramkit_admin_activity_signal';
    private const FINDINGS = 'kramkit_admin_activity_finding';
    private const LINKS = 'kramkit_admin_activity_finding_event';
    private const AT = '2026-10-01 12:00:00';

    public function testDenseRepricingBatchUsesOneEvidenceLookupAndOneFindingLookup(): void
    {
        $batch = [];
        for ($id = 1; $id <= 500; ++$id) {
            $offset = intdiv($id - 1, 10);
            $batch[] = $this->signal($id, gmdate('Y-m-d H:i:s', strtotime(self::AT . ' UTC') + $offset));
        }
        $before = array_map(fn (int $id): array => $this->signal($id, self::AT), range(10, 2));
        $db = $this->database();
        $db->expects($this->exactly(3))->method('fetchAll')->willReturnOnConsecutiveCalls($batch, $batch, $before);
        $db->expects($this->once())->method('fetchOne')->willReturn(501);
        $db->expects($this->once())->method('fetchRow')->willReturn(false);
        $db->expects($this->once())->method('insert')->with(self::FINDINGS, $this->callback(
            static fn (array $finding): bool => $finding['trigger_event_id'] === 1
                && $finding['window_start'] === '2026-10-01 11:55:00'
                && $finding['window_end'] === self::AT
        ));
        $db->method('lastInsertId')->willReturn('12');
        $linked = $this->links([...range(2, 10), 1]);
        $db->expects($this->exactly(2))->method('insertMultiple')->willReturnCallback(
            function (string $table, array $rows) use ($batch, $linked): int {
                $this->assertSame($table === self::SIGNALS ? $batch : $linked, $rows);
                return count($rows);
            }
        );
        $db->expects($this->exactly(2))->method('update')->willReturnCallback(
            function (string $table, array $values, array $where): int {
                $this->assertContains($table, [self::EVENTS, self::SIGNALS]);
                $this->assertSame(range(1, 500), $where['event_id IN (?)']);
                return 500;
            }
        );

        $this->detector($db)->execute();
    }

    public function testLateTriggerUsesFutureEvidenceAndDropsEventsOutsideItsWindow(): void
    {
        $signal = $this->signal(4, self::AT);
        $before = [$this->signal(3, '2026-10-01 11:55:00')];
        $future = array_map(fn (int $id): array => $this->signal($id, '2026-10-01 12:00:01'), range(5, 13));
        $db = $this->database();
        $db->expects($this->exactly(4))->method('fetchAll')->willReturnOnConsecutiveCalls([], [$signal], $before, $future);
        $db->expects($this->once())->method('fetchOne')->willReturn(14);
        $db->expects($this->once())->method('fetchRow')->willReturn(false);
        $db->expects($this->once())->method('insert')->with(self::FINDINGS, $this->callback(
            static fn (array $finding): bool => $finding['trigger_event_id'] === 4
                && $finding['window_start'] === '2026-10-01 11:55:01'
                && $finding['window_end'] === '2026-10-01 12:00:01'
        ));
        $db->method('lastInsertId')->willReturn('12');
        $db->expects($this->once())->method('insertMultiple')->with(self::LINKS, $this->links(range(4, 13)));

        $this->detector($db)->execute();
    }

    public function testReusesExistingOverlapAndPrunesExactSignalKeysByRule(): void
    {
        $batch = [
            $this->signal(2, self::AT),
            $this->signal(3, '2026-10-01 12:00:30'),
            $this->signal(4, '2026-10-01 12:06:00'),
            $this->signal(5, '2026-10-01 12:06:01'),
        ];
        $before = array_map(fn (int $id): array => $this->signal($id, self::AT), range(19, 11));
        $later = array_map(fn (int $id): array => $this->signal($id, '2026-10-01 12:05:30'), range(29, 21));
        $afterOverlap = [$batch[2], ...array_slice($later, 0, 8)];
        $expired = [
            ['event_id' => 20, 'rule_code' => Rules::REPRICING, 'evaluated_at' => '2000-01-01 00:00:00'],
            ['event_id' => 21, 'rule_code' => Rules::REPRICING, 'evaluated_at' => '2000-01-01 00:00:00'],
            ['event_id' => 20, 'rule_code' => Rules::SIGN_IN, 'evaluated_at' => '2000-01-01 00:00:00'],
        ];
        $db = $this->database();
        $db->expects($this->exactly(6))->method('fetchAll')->willReturnOnConsecutiveCalls(
            [],
            $batch,
            $before,
            $later,
            $afterOverlap,
            $expired
        );
        $db->expects($this->exactly(3))->method('fetchOne')->willReturn(false);
        $db->expects($this->exactly(2))->method('fetchRow')->willReturnOnConsecutiveCalls([
            'window_start' => '2026-10-01 11:56:00',
            'window_end' => '2026-10-01 12:01:00',
        ], false);
        $db->expects($this->once())->method('insert')->with(self::FINDINGS, $this->callback(
            static fn (array $finding): bool => $finding['trigger_event_id'] === 5
                && $finding['window_start'] === '2026-10-01 12:01:01'
                && $finding['window_end'] === '2026-10-01 12:06:01'
        ));
        $db->method('lastInsertId')->willReturn('12');
        $db->expects($this->once())->method('insertMultiple')->with(self::LINKS, $this->links([...range(22, 29), 4, 5]));
        $db->expects($this->exactly(2))->method('delete')->willReturnCallback(function (string $table, array $where): int {
            $this->assertSame(self::SIGNALS, $table);
            $ids = $where['rule_code = ?'] === Rules::REPRICING ? [20, 21] : [20];
            $this->assertSame($ids, $where['event_id IN (?)']);
            return count($ids);
        });

        $detector = $this->detector($db);
        $this->assertFalse($detector->execute());
        $this->assertFalse($detector->prune());
    }

    public function testLegacyBacklogPreservesTheNextRuleOfTheSameEvent(): void
    {
        $batch = [];
        foreach (range(1, 500) as $id) {
            $batch[] = $this->signal($id, self::AT);
        }
        $batch[] = ['event_id' => 500, 'rule_code' => Rules::SIGN_IN, 'bucket' => 'other', 'occurred_at' => self::AT];
        $db = $this->database();
        $db->expects(self::exactly(4))->method('fetchAll')->willReturnOnConsecutiveCalls([], $batch, [], []);
        $db->method('fetchRow')->willReturn(false);
        $db->expects(self::once())->method('update')->with(self::SIGNALS, self::anything(), [
            'event_id IN (?)' => range(1, 500), 'rule_code = ?' => Rules::REPRICING, 'evaluated_at IS NULL',
        ]);
        $this->assertTrue($this->detector($db)->execute());
    }

    public function testCleanupProtectsEvidenceForBothSourcesDuringBacklog(): void
    {
        $db = $this->database();
        $rows = [];
        foreach (range(1, 4) as $day) {
            $rows[] = $this->signal($day, self::AT) + ['evaluated_at' => '2001-02-0' . $day . ' 00:00:00'];
        }
        $db->expects(self::exactly(2))->method('fetchAll')->willReturn($rows);
        $db->expects(self::exactly(4))->method('fetchOne')->willReturnOnConsecutiveCalls(
            '2001-02-03 00:00:00', '2001-02-06 00:00:00', '2001-02-06 00:00:00', '2001-02-03 00:00:00'
        );
        $db->expects(self::exactly(2))->method('delete')->with(self::SIGNALS, [
            'event_id IN (?)' => [1], 'rule_code = ?' => Rules::REPRICING,
        ]);
        $detector = $this->detector($db);
        self::assertFalse($detector->prune());
        self::assertFalse($detector->prune());
    }

    private function detector(AdapterInterface $db): Detector
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getTableName')->willReturnArgument(0);
        $policy = $this->createStub(Policy::class);
        $policy->method('recipientIds')->willReturn([]);
        $policy->method('findingDays')->willReturn(180);
        $state = $this->createStub(WorkerState::class);
        $state->method('execute')->willReturnCallback(static function (string $worker, callable $work) use ($db): void {
            $work($db);
        });
        return new Detector($resource, $policy, new Rules(), $state);
    }

    private function database(): AdapterInterface
    {
        $db = $this->createMock(Mysql::class);
        $db->method('select')->willReturnCallback(function (): Select {
            $select = $this->createStub(Select::class);
            foreach (['from', 'where', 'order', 'limit'] as $method) {
                $select->method($method)->willReturnSelf();
            }
            return $select;
        });
        $db->method('fetchCol')->willReturn([]);
        return $db;
    }

    private function signal(int $id, string $at): array
    {
        return ['event_id' => $id, 'rule_code' => Rules::REPRICING, 'bucket' => 'admin/7', 'occurred_at' => $at];
    }

    private function links(array $ids): array
    {
        return array_map(static fn (int $id): array => ['finding_id' => 12, 'event_id' => $id], $ids);
    }
}
