<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Investigation;

use KramKit\AdminActivityLog\Model\Investigation\Timeline;
use KramKit\AdminActivityLog\Model\Investigation\TimelineFilters;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use PHPUnit\Framework\TestCase;

class TimelineTest extends TestCase
{
    private const SOURCE = [
        'event_id' => 51,
        'correlation_id' => 'test-request',
        'entity_type' => 'product',
        'entity_id' => '42',
        'scope' => 'stores/2',
    ];

    public function testSourceLookupUsesOnlyThePrimaryKeyAndTechnicalColumns(): void
    {
        $db = $this->adapter();
        $db->expects(self::once())->method('fetchRow')->willReturnCallback(function (Select $query): array {
            self::assertSame(['(event_id = 51)'], $query->getPart(Select::WHERE));
            self::assertSame(array_keys(self::SOURCE), array_column($query->getPart(Select::COLUMNS), 1));
            self::assertSame(1, $query->getPart(Select::LIMIT_COUNT));
            return self::SOURCE;
        });

        self::assertSame(self::SOURCE, $this->timeline($db, false)->findSource(51));
    }

    public function testRequestStartsAroundTheSourceWithTheJournalAclProjection(): void
    {
        $db = $this->adapter();
        $calls = 0;
        $db->expects(self::exactly(2))->method('fetchAll')->willReturnCallback(function (Select $query) use (&$calls): array {
            $where = $query->getPart(Select::WHERE);
            self::assertSame("(correlation_id = 'test-request')", $where[0]);
            self::assertSame(0, (int) $query->getPart(Select::LIMIT_OFFSET));
            $columns = array_column($query->getPart(Select::COLUMNS), 1);
            self::assertContains('changed_fields', $columns);
            self::assertContains('parent_event_id', $columns);
            self::assertContains('actor_id', $columns);
            self::assertSame([], array_intersect(['actor_name', 'initiator', 'admin_session_ref',
                'network_address', 'changes', 'product_sku'], $columns));
            if ($calls++ === 0) {
                self::assertSame('AND (event_id > 51)', $where[1]);
                self::assertSame([['event_id', 'ASC']], $query->getPart(Select::ORDER));
                self::assertSame(13, $query->getPart(Select::LIMIT_COUNT));
                return $this->rows(range(52, 64));
            }
            self::assertSame('AND (event_id <= 51)', $where[1]);
            self::assertSame([['event_id', 'DESC']], $query->getPart(Select::ORDER));
            self::assertSame(14, $query->getPart(Select::LIMIT_COUNT));
            return $this->rows(range(51, 38));
        });

        $page = $this->timeline($db, false)->page(self::SOURCE, Timeline::REQUEST, null, null);

        self::assertSame(range(63, 39), array_column($page['rows'], 'event_id'));
        self::assertFalse($page['canViewPersonal']);
        self::assertSame(63, $page['newer']);
        self::assertSame(39, $page['older']);
    }

    public function testNewerRecordPageUsesTheExactRecordScopeAndReversesTheNearestRows(): void
    {
        $db = $this->adapter();
        $calls = 0;
        $db->expects(self::exactly(2))->method('fetchAll')->willReturnCallback(function (Select $query) use (&$calls): array {
            $where = $query->getPart(Select::WHERE);
            self::assertSame(["(entity_type = 'product')", "AND (entity_id = '42')", "AND (scope = 'stores/2')"],
                array_slice($where, 0, 3));
            self::assertSame([
                "AND (CAST(entity_type AS BINARY) = CAST('product' AS BINARY))",
                "AND (CAST(entity_id AS BINARY) = CAST('42' AS BINARY))",
                "AND (CAST(scope AS BINARY) = CAST('stores/2' AS BINARY))",
            ], array_slice($where, 3, 3));
            $columns = array_column($query->getPart(Select::COLUMNS), 1);
            if ($calls++ === 0) {
                self::assertSame('AND (event_id > 63)', $where[6]);
                self::assertSame([['event_id', 'ASC']], $query->getPart(Select::ORDER));
                self::assertSame(26, $query->getPart(Select::LIMIT_COUNT));
                self::assertSame(['actor_id', 'actor_name', 'initiator'], array_slice($columns, -3));
                return $this->rows(range(64, 89));
            }
            self::assertSame('AND (event_id < 64)', $where[6]);
            self::assertSame(['event_id'], $columns);
            self::assertSame(1, $query->getPart(Select::LIMIT_COUNT));
            return $this->rows([60]);
        });

        $page = $this->timeline($db, true)->page(self::SOURCE, Timeline::RECORD, 63, Timeline::NEWER);

        self::assertSame(range(88, 64), array_column($page['rows'], 'event_id'));
        self::assertTrue($page['canViewPersonal']);
        self::assertSame(88, $page['newer']);
        self::assertSame(64, $page['older']);
    }

    public function testOlderPageDoesNotRequireTheIncomingCursorToExist(): void
    {
        $db = $this->adapter();
        $calls = 0;
        $db->expects(self::exactly(2))->method('fetchAll')->willReturnCallback(function (Select $query) use (&$calls): array {
            if ($calls++ === 0) {
                self::assertSame('AND (event_id < 39)', $query->getPart(Select::WHERE)[1]);
                self::assertSame([['event_id', 'DESC']], $query->getPart(Select::ORDER));
                return $this->rows([36, 28]);
            }
            self::assertSame('AND (event_id > 36)', $query->getPart(Select::WHERE)[1]);
            return $this->rows([40]);
        });

        $page = $this->timeline($db, false)->page(self::SOURCE, Timeline::REQUEST, 39, Timeline::OLDER);

        self::assertSame([36, 28], array_column($page['rows'], 'event_id'));
        self::assertSame(36, $page['newer']);
        self::assertNull($page['older']);
    }

    public function testFiltersApplyToEachSideOfAnUnmatchedSourceWithOnlySelectedValues(): void
    {
        $db = $this->adapter();
        $calls = 0;
        $db->expects(self::exactly(2))->method('fetchAll')->willReturnCallback(function (Select $query) use (&$calls): array {
            $where = $query->getPart(Select::WHERE);
            self::assertSame([
                "(correlation_id = 'test-request')",
                'AND (actor_id = 42)',
                "AND (channel = 'queue')",
                "AND (occurred_at >= '2026-12-29 12:15:00')",
                "AND (occurred_at <= '2026-12-29 12:17:59')",
            ], array_slice($where, 0, 5));
            self::assertStringContainsString("JSON_CONTAINS(JSON_KEYS(changes), JSON_QUOTE('pr?ce'))", $where[5]);
            self::assertStringContainsString("LOCATE(CAST(', pr?ce, ' AS BINARY)", $where[5]);
            self::assertContains('changes', array_column($query->getPart(Select::COLUMNS), 1));
            if ($calls++ === 0) {
                self::assertSame('AND (event_id > 51)', $where[6]);
                $delta = ['before' => null, 'after' => '0', 'before_exists' => true, 'after_exists' => true];
                return [
                    ['event_id' => 52, 'changes' => null],
                    ['event_id' => 54, 'changes' => json_encode(['pr?ce' => $delta, 'other' => ['after' => 'secret']])],
                ];
            }
            self::assertSame('AND (event_id <= 51)', $where[6]);
            return [['event_id' => 49, 'changes' => '{'], ['event_id' => 47, 'changes' => null]];
        });
        $filters = TimelineFilters::fromInput([
            'changed_field' => 'pr?ce',
            'actor_id' => '42',
            'channel' => 'queue',
            'from_utc' => '2026-12-29T12:15',
            'to_utc' => '2026-12-29T12:17',
        ]);

        $page = $this->timeline($db, false)->page(self::SOURCE, Timeline::REQUEST, null, null, $filters);

        self::assertSame(['Stored NULL', null, null, null], array_column($page['rows'], 'before'));
        self::assertSame(['0', null, null, null], array_column($page['rows'], 'after'));
        self::assertSame([], array_column($page['rows'], 'changes'));
        self::assertSame([54, 52, 49, 47], array_column($page['rows'], 'event_id'));
    }

    public function testOppositePageProbeRetainsTheSameFilters(): void
    {
        $db = $this->adapter();
        $calls = 0;
        $db->expects(self::exactly(2))->method('fetchAll')->willReturnCallback(function (Select $query) use (&$calls): array {
            $where = $query->getPart(Select::WHERE);
            self::assertSame(["(correlation_id = 'test-request')", 'AND (actor_id = 42)'], array_slice($where, 0, 2));
            if ($calls++ === 0) {
                self::assertSame('AND (event_id < 39)', $where[2]);
                return $this->rows([35]);
            }
            self::assertSame('AND (event_id > 35)', $where[2]);
            return [];
        });

        $filters = TimelineFilters::fromInput(['actor_id' => '42']);
        $page = $this->timeline($db, false)->page(self::SOURCE, Timeline::REQUEST, 39, Timeline::OLDER, $filters);

        self::assertNull($page['newer']);
        self::assertNull($page['older']);
    }

    public function testIncompleteRecordScopeFailsClosed(): void
    {
        $db = $this->adapter();
        $db->expects(self::never())->method('fetchAll');
        $source = array_replace(self::SOURCE, ['scope' => null]);
        self::assertFalse(Timeline::hasRecord($source));

        $this->expectException(\InvalidArgumentException::class);
        $this->timeline($db, false)->page($source, Timeline::RECORD, null, null);
    }

    private function adapter(): Mysql
    {
        $db = $this->createMock(Mysql::class);
        $db->method('quoteInto')->willReturnCallback(static fn (string $text, int|string $value): string =>
            str_replace('?', is_int($value) ? (string) $value : "'" . $value . "'", $text));
        $db->method('select')->willReturnCallback(fn (): Select => new Select($db, $this->createStub(SelectRenderer::class)));
        return $db;
    }

    private function timeline(Mysql $db, bool $personal): Timeline
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturn('test_kramkit_admin_activity_event');
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnMap([['KramKit_AdminActivityLog::personal', null, $personal]]);
        return new Timeline($resource, $authorization);
    }

    private function rows(array $ids): array
    {
        return array_map(static fn (int $id): array => ['event_id' => $id], $ids);
    }
}
