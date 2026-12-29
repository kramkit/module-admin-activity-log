<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Integration;

use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\Evidence\Policy;
use KramKit\AdminActivityLog\Model\Evidence\Rules;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Action;
use Magento\Eav\Model\Config;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

/** Run on an isolated Magento database. Catalog and evidence rows are rolled back together. */
class MassUpdateTest extends TestCase
{
    private const ACTOR_ID = 42;
    private const ACTOR_NAME = 'Opérateur';

    public function testNativeMassUpdateBatchesChildrenAndSharesTheCatalogTransaction(): void
    {
        if (getenv('KRAMKIT_ACTIVITY_INTEGRATION') !== '1') {
            self::markTestSkipped('Use an isolated Magento integration database.');
        }
        $om = ObjectManager::getInstance();
        $resource = $om->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $table = $resource->getTableName('kramkit_admin_activity_event');
        $productTable = $resource->getTableName('catalog_product_entity');
        $priceTable = $resource->getTableName('catalog_product_entity_decimal');
        $correlation = bin2hex(random_bytes(16));
        $entity = $om->get(Config::class)->getEntityType(Product::ENTITY);
        $priceId = (int) $om->get(Config::class)->getAttribute(Product::ENTITY, 'price')->getId();
        self::assertGreaterThan(0, $priceId);
        $action = $om->get(Action::class);
        $policy = $om->get(Policy::class);
        $entryLevel = $db->getTransactionLevel();
        $db->beginTransaction();
        try {
            $skus = $this->seedProducts($db, $productTable, (int) $entity->getDefaultAttributeSetId(), $correlation);
            $ids = array_map('intval', array_keys($skus));
            $db->insertMultiple($priceTable, array_map(static fn (int $id): array => [
                'attribute_id' => $priceId, 'store_id' => 0, 'entity_id' => $id, 'value' => '7.25',
            ], $ids));
            $prices = $db->select()->from($priceTable, ['entity_id', 'value'])
                ->where('attribute_id = ?', $priceId)->where('store_id = 0')->where('entity_id IN (?)', $ids)
                ->order('entity_id');
            $before = $db->fetchPairs($prices);
            self::assertSame(array_fill(0, 501, 7.25), array_values(array_map('floatval', $before)));
            $update = static fn () => $action->updateAttributes($ids, ['price' => '12.50'], 0);
            $run = static fn () => $om->get(Context::class)->run(
                $update,
                'admin',
                $correlation,
                null,
                'admin:' . self::ACTOR_ID,
                self::ACTOR_ID,
                self::ACTOR_NAME
            );

            self::assertSame(5, $this->journalInserts($db, $table, $run));
            $after = $db->fetchPairs($prices);
            self::assertSame(array_fill(0, 501, 12.50), array_values(array_map('floatval', $after)));
            $events = $this->events($db, $table, $correlation);
            self::assertCount(503, $events);
            $this->assertChildren($events, $skus, $before, $after, $policy);

            self::assertSame(2, $this->journalInserts($db, $table, $run));
            $afterReplay = $this->events($db, $table, $correlation);
            self::assertSame($events, array_slice($afterReplay, 0, count($events)));
            self::assertSame(['operation.started', 'operation.completed'], array_column(
                array_slice($afterReplay, count($events)),
                'event_type'
            ));
            self::assertSame($after, $db->fetchPairs($prices));
        } finally {
            while ($db->getTransactionLevel() > $entryLevel) {
                $db->rollBack();
            }
        }

        self::assertSame($entryLevel, $db->getTransactionLevel());
        self::assertSame([], $this->events($db, $table, $correlation));
        self::assertSame([], $db->fetchPairs($prices));
        self::assertSame([], $db->fetchCol($db->select()->from($productTable, 'sku')->where('entity_id IN (?)', $ids)));
    }

    private function seedProducts(AdapterInterface $db, string $table, int $attributeSet, string $key): array
    {
        self::assertGreaterThan(0, $attributeSet);
        $products = [];
        foreach (range(1, 501) as $index) {
            $products[] = ['attribute_set_id' => $attributeSet, 'type_id' => 'simple', 'sku' => $key . '-' . $index];
        }
        $db->insertMultiple($table, $products);
        return $db->fetchPairs($db->select()->from($table, ['entity_id', 'sku'])
            ->where('sku IN (?)', array_column($products, 'sku'))->order('entity_id'));
    }

    private function journalInserts(AdapterInterface $db, string $table, callable $operation): int
    {
        $profiler = $db->getProfiler();
        $enabled = $profiler->getEnabled();
        $offset = count($profiler->getQueryProfiles() ?: []);
        $profiler->setEnabled(true);
        try {
            $operation();
            $queries = array_slice($profiler->getQueryProfiles() ?: [], $offset);
        } finally {
            $profiler->setEnabled($enabled);
        }
        $pattern = '/^INSERT\s+INTO\s+' . preg_quote($db->quoteIdentifier($table), '/') . '\s/i';
        return count(array_filter($queries, static fn ($query): bool => preg_match($pattern, $query->getQuery()) === 1));
    }

    private function assertChildren(array $events, array $skus, array $before, array $after, Policy $policy): void
    {
        $parent = $events[0];
        self::assertSame('operation.started', $parent['event_type']);
        self::assertSame('operation.completed', $events[502]['event_type']);
        $children = array_slice($events, 1, 501);
        self::assertSame(array_map('strval', array_keys($skus)), array_column($children, 'entity_id'));
        $detection = $policy->detect();
        $forwarding = $policy->forward();
        foreach ($children as $row) {
            $id = (int) $row['entity_id'];
            self::assertSame('product.updated', $row['event_type']);
            self::assertSame($skus[$id], $row['product_sku']);
            self::assertNull($row['prior_sku']);
            self::assertSame('default/0', $row['scope']);
            self::assertSame(self::ACTOR_ID, (int) $row['actor_id']);
            self::assertSame(self::ACTOR_NAME, $row['actor_name']);
            self::assertSame('admin:' . self::ACTOR_ID, $row['initiator']);
            self::assertSame('admin', $row['executor']);
            self::assertSame((int) $parent['event_id'], (int) $row['parent_event_id']);
            self::assertSame($parent['correlation_id'], $row['correlation_id']);
            self::assertSame('price', $row['changed_fields']);
            self::assertSame(['price' => [
                'before' => (string) $before[$id], 'after' => (string) $after[$id],
                'before_exists' => true, 'after_exists' => true,
            ]], json_decode($row['changes'], true, flags: JSON_THROW_ON_ERROR));
            self::assertSame($detection, (bool) $row['detection_pending']);
            self::assertSame($detection ? Rules::REPRICING : null, $row['pending_rule']);
            self::assertSame($detection ? 'admin/' . self::ACTOR_ID : null, $row['pending_bucket']);
            self::assertSame($forwarding, (bool) $row['forwarding_pending']);
            if ($forwarding) {
                self::assertSame([
                    'occurred_at_utc' => $row['occurred_at'],
                    'operation' => 'product.updated',
                    'outcome' => 'success',
                    'channel' => 'admin',
                    'parent_event_id' => (int) $parent['event_id'],
                ], json_decode($row['pending_evidence'], true, flags: JSON_THROW_ON_ERROR));
            } else {
                self::assertNull($row['pending_evidence']);
            }
        }
    }

    private function events(AdapterInterface $db, string $table, string $correlation): array
    {
        return $db->fetchAll($db->select()->from($table)->where('correlation_id = ?', $correlation)->order('event_id'));
    }
}
