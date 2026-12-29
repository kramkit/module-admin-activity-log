<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Correction;

use KramKit\AdminActivityLog\Model\Correction\Revision;
use KramKit\AdminActivityLog\Model\Correction\Targets;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class RevisionTest extends TestCase
{
    public function testAcceptsOnlyIntactDefinitionsAndReadyEpoch(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::exactly(4))->method('fetchOne')->willReturnOnConsecutiveCalls(8, 8, 8, 14);
        $revision = $this->service($db);

        $db->method('fetchAll')->willReturn($this->metadata($revision));

        self::assertSame(['epoch' => 8, 'revision' => 14], $revision->capture('websites/4'));
    }

    public function testGuardsUseSeparatePathsCountersAndTriggers(): void
    {
        $flat = $this->service($this->createStub(AdapterInterface::class));
        $threshold = $flat->forPath(Revision::THRESHOLD);
        $original = $this->metadata($flat);
        $alternative = $this->metadata($threshold);
        self::assertCount(3, $alternative);
        self::assertSame([], array_intersect(
            array_column($original, 'TRIGGER_NAME'),
            array_column($alternative, 'TRIGGER_NAME')
        ));
        foreach ($alternative as $row) {
            self::assertStringContainsString(Revision::THRESHOLD, $row['ACTION_STATEMENT']);
            self::assertStringContainsString('fixture_kramkit_admin_activity_threshold_revision', $row['ACTION_STATEMENT']);
            self::assertStringNotContainsString(Revision::PATH, $row['ACTION_STATEMENT']);
        }
        self::assertSame($original, $this->metadata($threshold->forPath(Revision::PATH)));
        $this->expectException(LocalizedException::class);
        $flat->forPath('carriers/freeshipping/name');
    }

    public function testNewTargetsUsePathKeyedCountersAndIndependentTriggerNames(): void
    {
        $db = $this->createStub(AdapterInterface::class);
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('forUpdate')->willReturnSelf();
        $pathBindings = [];
        $select->method('where')->willReturnCallback(function (string $where, mixed $value) use ($select, &$pathBindings) {
            if ($where === 'path = ?') {
                $pathBindings[] = $value;
            }
            return $select;
        });
        $root = $this->service($db, $select);
        $names = [];
        foreach (array_diff(array_keys(Targets::all()), [Revision::PATH, Revision::THRESHOLD]) as $path) {
            $revision = $root->forPath($path);
            $revision->value('websites', 7, true);
            foreach ($this->metadata($revision) as $row) {
                self::assertStringStartsWith(
                    'INSERT INTO `fixture_kramkit_admin_activity_setting_revision` (path, scope, scope_id, revision)',
                    $row['ACTION_STATEMENT']
                );
                self::assertStringContainsString("SELECT '$path', ", $row['ACTION_STATEMENT']);
                self::assertStringContainsString(".path = '$path'", $row['ACTION_STATEMENT']);
                self::assertArrayNotHasKey($row['TRIGGER_NAME'], $names);
                $names[$row['TRIGGER_NAME']] = true;
            }
        }
        self::assertSame([
            Targets::FLAT_RATE_ENABLED, Targets::FREE_SHIPPING_ENABLED,
            Targets::GUEST_CHECKOUT, Targets::MINIMUM_ORDER_ENABLED, Targets::MINIMUM_ORDER_AMOUNT,
        ], $pathBindings);
    }

    public function testMissingTriggerRejectsCurrentEpoch(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('fetchOne')->willReturn(8);
        $revision = $this->service($db);
        $rows = $this->metadata($revision);
        array_pop($rows);
        $db->method('fetchAll')->willReturn($rows);

        $this->expectException(LocalizedException::class);
        $revision->requireEpoch();
    }

    public function testLocksMissingDefaultCounterWithoutOverwritingAConcurrentRevision(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::exactly(2))->method('fetchOne')->willReturnOnConsecutiveCalls(false, '1');
        $db->expects(self::once())->method('insertOnDuplicate')->with(
            'fixture_kramkit_admin_activity_setting_revision',
            ['scope' => 'default', 'scope_id' => 0, 'revision' => 0, 'path' => Targets::GUEST_CHECKOUT],
            ['scope_id']
        );
        $revision = $this->service($db)->forPath(Targets::GUEST_CHECKOUT);

        self::assertSame(1, $revision->value('default', 0, true));
    }

    public function testAlteredTriggerMakesObservedEventsIneligible(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::never())->method('fetchOne');
        $revision = $this->service($db);
        $rows = $this->metadata($revision);
        $rows[0]['ACTION_STATEMENT'] = str_replace('flatrate', 'flat rate', $rows[0]['ACTION_STATEMENT']);
        $db->method('fetchAll')->willReturn($rows);

        self::assertNull($revision->capture('websites/9'));
    }

    private function service(AdapterInterface $db, ?Select $select = null): Revision
    {
        if ($select === null) {
            $select = $this->createStub(Select::class);
            $select->method('from')->willReturnSelf();
            $select->method('where')->willReturnSelf();
            $select->method('forUpdate')->willReturnSelf();
        }
        $db->method('select')->willReturn($select);
        $db->method('quoteIdentifier')->willReturnCallback(static fn (string $id): string => "`$id`");
        $db->method('quoteInto')->willReturn('TRIGGER_NAME IN (\'fixture\')');
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name): string => 'fixture_' . $name);

        return new Revision($resource);
    }

    private function metadata(Revision $revision): array
    {
        $definitions = (new \ReflectionMethod($revision, 'definitions'))->invoke($revision);
        $rows = [];
        foreach ($definitions as $name => [$event, $body]) {
            $rows[] = [
                'TRIGGER_NAME' => $name,
                'EVENT_MANIPULATION' => $event,
                'ACTION_TIMING' => 'AFTER',
                'EVENT_OBJECT_TABLE' => 'fixture_core_config_data',
                'ACTION_STATEMENT' => $body,
            ];
        }

        return $rows;
    }
}
