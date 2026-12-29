<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Evidence;

use KramKit\AdminActivityLog\Model\Evidence\Notices;
use KramKit\AdminActivityLog\Model\Evidence\Policy;
use KramKit\AdminActivityLog\Model\Evidence\WorkerState;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;

class NoticesTest extends TestCase
{
    private const TABLE = 'fixture_kramkit_admin_activity_notice';

    public function testReadsOneIndependentQuotaSnapshotPerDelivery(): void
    {
        $started = time();
        $cutoffs = [];
        $counts = $this->createMock(Select::class);
        $counts->expects(self::exactly(2))->method('from')->with(self::TABLE, ['recipient_id', 'COUNT(*)'])
            ->willReturnSelf();
        $counts->expects(self::exactly(4))->method('where')->willReturnCallback(
            static function (string $clause, mixed $value) use ($counts, $started, &$cutoffs): Select {
                if ($clause === 'recipient_id IN (?)') {
                    self::assertSame([7, 8, 10], $value);
                } else {
                    self::assertSame('delivered_at > ?', $clause);
                    self::assertContains(strtotime($value . ' UTC'), range($started - 3600, time() - 3600));
                    $cutoffs[] = $value;
                }
                return $counts;
            }
        );
        $counts->expects(self::exactly(2))->method('group')->with('recipient_id')->willReturnSelf();
        $partiallyUsed = $this->pending(8, 1);
        $unused = $this->pending(10, 2);

        $db = $this->createMock(Mysql::class);
        $db->expects(self::exactly(4))->method('select')->willReturnOnConsecutiveCalls(
            $counts,
            $partiallyUsed,
            $unused,
            $counts
        );
        $db->expects(self::exactly(2))->method('fetchPairs')->with($counts)->willReturnOnConsecutiveCalls(
            [7 => '2', 8 => '1'],
            [7 => '2', 8 => '2', 10 => '2']
        );
        $db->expects(self::never())->method('fetchOne');
        $db->expects(self::exactly(2))->method('fetchCol')->willReturnCallback(
            static fn (Select $query): array => match ($query) {
                $partiallyUsed => [201],
                $unused => [201, 202],
            }
        );
        $delivered = [];
        $db->expects(self::exactly(2))->method('update')
            ->with(self::TABLE, self::callback('is_array'), self::callback('is_array'))
            ->willReturnCallback(static function (string $table, array $update, array $where) use (
                &$cutoffs,
                &$delivered
            ): int {
                self::assertSame(strtotime($cutoffs[0] . ' UTC') + 3600, strtotime($update['delivered_at'] . ' UTC'));
                $delivered[] = $where;
                return count($where['finding_id IN (?)']);
            });

        $policy = $this->createMock(Policy::class);
        $policy->method('recipientIds')->willReturn([7, '08', 8, 10]);
        $policy->expects(self::exactly(2))->method('alertLimit')->willReturn(2);
        $notices = $this->notices($db, $policy, 2);
        $notices->deliver();
        $notices->deliver();

        self::assertCount(2, $cutoffs);
        self::assertSame([
            ['finding_id IN (?)' => [201], 'recipient_id = ?' => 8, 'delivered_at IS NULL'],
            ['finding_id IN (?)' => [201, 202], 'recipient_id = ?' => 10, 'delivered_at IS NULL'],
        ], $delivered);
    }

    public function testEmptyRecipientListStillCompletesWorkerWithoutReadingQuotas(): void
    {
        $db = $this->createMock(Mysql::class);
        $db->expects(self::never())->method('select');
        $policy = $this->createMock(Policy::class);
        $policy->method('recipientIds')->willReturn([]);
        $policy->expects(self::never())->method('alertLimit');

        $this->notices($db, $policy, 1)->deliver();
    }

    private function pending(int $recipient, int $limit): Select
    {
        $query = $this->createMock(Select::class);
        $query->expects(self::once())->method('from')->with(self::TABLE, ['finding_id'])->willReturnSelf();
        $query->expects(self::exactly(2))->method('where')->willReturnCallback(
            static function (string $clause, mixed $value = null) use ($query, $recipient): Select {
                if ($clause === 'recipient_id = ?') {
                    self::assertSame($recipient, $value);
                } else {
                    self::assertSame('delivered_at IS NULL', $clause);
                    self::assertNull($value);
                }
                return $query;
            }
        );
        $query->expects(self::once())->method('order')->with(['created_at ASC', 'finding_id ASC'])->willReturnSelf();
        $query->expects(self::once())->method('limit')->with($limit)->willReturnSelf();
        return $query;
    }

    private function notices(AdapterInterface $db, Policy $policy, int $runs): Notices
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getTableName')->willReturn(self::TABLE);
        $state = $this->createMock(WorkerState::class);
        $running = false;
        $state->expects(self::exactly($runs))->method('execute')->with('notices', self::isInstanceOf(\Closure::class))
            ->willReturnCallback(static function (string $worker, callable $operation) use ($db, &$running): void {
                $running = true;
                try {
                    $operation($db);
                } finally {
                    $running = false;
                }
            });
        $state->expects(self::exactly($runs))->method('update')->with($db, 'notices', ['status' => 'ready'])
            ->willReturnCallback(static function () use (&$running): void {
                self::assertTrue($running);
            });
        return new Notices($resource, $policy, $state);
    }
}
