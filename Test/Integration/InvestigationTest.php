<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Integration;

use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\EventRecorder;
use KramKit\AdminActivityLog\Model\Investigation\RecordUpdates;
use KramKit\AdminActivityLog\Model\Investigation\Timeline;
use KramKit\AdminActivityLog\Model\Investigation\TimelineFilters;
use KramKit\AdminActivityLog\Model\Target;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use PHPUnit\Framework\TestCase;

class InvestigationTest extends TestCase
{
    public function testJournalAndNativeRecordAccessWithInterleavedScopesAndNewerRows(): void
    {
        if (getenv('KRAMKIT_ACTIVITY_INTEGRATION') !== '1') {
            self::markTestSkipped('Use an isolated Magento integration database.');
        }
        $om = ObjectManager::getInstance();
        $resource = $om->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $recorder = $om->get(EventRecorder::class);
        $access = $this->createStub(AuthorizationInterface::class);
        $access->method('isAllowed')->willReturnCallback(
            static fn (string $name): bool => $name === 'KramKit_AdminActivityLog::view'
        );
        $timeline = new Timeline($resource, $access);
        $denied = new RecordUpdates($resource, new Target($access));
        $editor = $this->createStub(AuthorizationInterface::class);
        $editor->method('isAllowed')->willReturn(true);
        $updates = new RecordUpdates($resource, new Target($editor));
        $id = random_int(1000000000, 2000000000);
        $db->beginTransaction();
        try {
            $ids = $om->get(Context::class)->run(static function () use ($recorder, $id): array {
                $ids = [];
                for ($i = 0; $i < 57; ++$i) {
                    $ids[] = $recorder->record(
                        'product.updated', 'success', 42, 'PrivateName', 'product', (string) $id,
                        ['price' => ['before' => '8', 'after' => '9', 'before_exists' => true, 'after_exists' => true]],
                        $i % 2 ? 'stores/1' : 'default/0'
                    );
                }
                return $ids;
            }, 'queue', bin2hex(random_bytes(16)), null, 'admin:42');
            $anchor = $timeline->findSource($ids[28]);
            $center = $timeline->page($anchor, Timeline::REQUEST, null, null);
            self::assertCount(25, $center['rows']);
            self::assertSame(42, (int) $center['rows'][0]['actor_id']);
            self::assertArrayNotHasKey('actor_name', $center['rows'][0]);
            self::assertArrayNotHasKey('initiator', $center['rows'][0]);
            self::assertArrayNotHasKey('changes', $center['rows'][0]);
            self::assertArrayNotHasKey('before', $center['rows'][0]);
            $filters = TimelineFilters::fromInput(['changed_field' => 'price']);
            foreach ([Timeline::REQUEST, Timeline::RECORD] as $mode) {
                $filtered = $timeline->page($anchor, $mode, null, null, $filters);
                self::assertCount(25, $filtered['rows']);
                self::assertSame(['8'], array_unique(array_column($filtered['rows'], 'before')));
                self::assertSame(['9'], array_unique(array_column($filtered['rows'], 'after')));
                self::assertArrayNotHasKey('changes', $filtered['rows'][0]);
                self::assertArrayNotHasKey('actor_name', $filtered['rows'][0]);
            }
            $seen = array_column($center['rows'], 'event_id');
            foreach ([Timeline::NEWER, Timeline::OLDER] as $direction) {
                $page = $timeline->page($anchor, Timeline::REQUEST, $center[$direction], $direction);
                self::assertNull($page[$direction]);
                $seen = array_merge($seen, array_column($page['rows'], 'event_id'));
            }
            sort($seen, SORT_NUMERIC);
            self::assertSame($ids, array_map('intval', $seen));
            $scoped = $timeline->page($anchor, Timeline::RECORD, null, null);
            self::assertSame(['default/0'], array_unique(array_column($scoped['rows'], 'scope')));
            self::assertNull($denied->recent('product', $id));
            self::assertNull($updates->recent('unknown', $id));
            self::assertNull($updates->recent('product', $id, -1));
            self::assertSame([], $updates->recent('product', $id, $ids[56]));
            $changes = $updates->recent('product', $id, $ids[28]);
            self::assertSame(array_reverse(array_slice($ids, -5)), array_map('intval', array_column($changes, 'event_id')));
            self::assertArrayNotHasKey('actor_name', $changes[0]);
            self::assertArrayNotHasKey('changes', $changes[0]);
        } finally {
            $db->rollBack();
        }
    }
}
