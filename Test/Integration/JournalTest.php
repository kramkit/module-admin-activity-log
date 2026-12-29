<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Integration;

use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\EventRecorder;
use KramKit\AdminActivityLog\Model\Investigation\Timeline;
use KramKit\AdminActivityLog\Model\Investigation\TimelineFilters;
use KramKit\AdminActivityLog\Model\Retention;
use KramKit\AdminActivityLog\Model\StoredValues;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Config\Value;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

/** Run only with the isolated integration database. All fixture writes use an outer rollback. */
class JournalTest extends TestCase
{
    private AdapterInterface $db;
    private string $table;
    private string $correlation;
    private int $level;

    protected function setUp(): void
    {
        if (getenv('KRAMKIT_ACTIVITY_INTEGRATION') !== '1') {
            self::markTestSkipped('Enable the activity fixture only on an isolated Magento integration database.');
        }
        $resource = ObjectManager::getInstance()->get(ResourceConnection::class);
        $this->db = $resource->getConnection();
        $this->table = $resource->getTableName('kramkit_admin_activity_event');
        $this->correlation = bin2hex(random_bytes(16));
        $this->level = $this->db->getTransactionLevel();
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (!isset($this->level)) {
            return;
        }
        while ($this->db->getTransactionLevel() > $this->level) {
            $this->db->rollBack();
        }
        if (!$this->level) {
            self::assertSame([], $this->events());
        }
    }

    public function testExplicitZeroAndInheritanceRemainDistinctAcrossNoOpAndRollback(): void
    {
        $om = ObjectManager::getInstance();
        $scopeId = (int) $om->get(\Magento\Store\Model\StoreManagerInterface::class)
            ->getDefaultStoreView()->getWebsiteId();
        $existing = $om->get(\KramKit\AdminActivityLog\Model\StoredValues::class)
            ->config('carriers/flatrate/price', 'websites/' . $scopeId);
        if ($existing) {
            self::markTestSkipped('Use a disposable website that inherits the flat rate price.');
        }
        $om->get(Context::class)->run(function () use ($om, $scopeId): void {
            $value = $om->create(Value::class);
            $value->setScope('websites')->setScopeId($scopeId)->setPath('carriers/flatrate/price');
            $value->setValue('0')->save();
            $value->setValue('0')->save();
            $value->setValue('12.30')->save();
            $value->delete();
            $om->create(Value::class)->setScope('websites')->setScopeId($scopeId)
                ->setPath('example/private/secret')->setValue('excluded-fixture')->save();
        }, 'queue', $this->correlation, null, 'integration:7');

        $events = $this->events();
        self::assertSame(['config.created', 'config.updated', 'config.deleted'], array_column($events, 'event_type'));
        self::assertSame('websites/' . $scopeId, $events[0]['scope']);
        self::assertSame('integration:7', $events[1]['initiator']);
        self::assertNull($events[1]['actor_id']);
        self::assertSame('queue', $events[1]['executor']);
        self::assertNotEmpty($events[1]['scope_label']);
        self::assertMatchesRegularExpression('/^[A-Z]{3}$/D', $events[1]['base_currency']);
        $changes = array_map(static fn (array $event) => json_decode(
            $event['changes'], true, flags: JSON_THROW_ON_ERROR
        )['value'], $events);
        self::assertFalse($changes[0]['before_exists']);
        self::assertSame('0', $changes[1]['before']);
        self::assertSame('12.30', $changes[2]['before']);
        self::assertFalse($changes[2]['after_exists']);
        self::assertStringNotContainsString('excluded-fixture', json_encode($events, JSON_THROW_ON_ERROR));
    }

    public function testCheckoutSignalsCarryPhysicalScopeThroughRemovalAndRollback(): void
    {
        $om = ObjectManager::getInstance();
        $store = $om->get(\Magento\Store\Model\StoreManagerInterface::class)->getDefaultStoreView();
        $scope = 'stores/' . $store->getId();
        $path = 'checkout/options/guest_checkout';
        $om->get(Context::class)->run(function () use ($om, $store, $path): void {
            $resource = $om->get(ResourceConnection::class);
            // The enclosing test transaction restores any pre-existing fixture override.
            $this->db->delete($resource->getTableName('core_config_data'), [
                'scope = ?' => 'stores', 'scope_id = ?' => (int) $store->getId(), 'path = ?' => $path,
            ]);
            $setting = $om->create(Value::class);
            $setting->setScope('stores')->setScopeId((int) $store->getId())->setPath($path);
            $setting->setValue('0')->save();
            $setting->setValue('0')->save();
            $setting->setValue('1')->save();
            $setting->delete();
        }, 'queue', $this->correlation, null, 'integration:7');

        $events = $this->events();
        self::assertSame(['config.created', 'config.updated', 'config.deleted'], array_column($events, 'event_type'));
        foreach ($events as $event) {
            self::assertSame($path, $event['entity_id']);
            self::assertSame($scope, $event['scope']);
            self::assertSame('checkout_configuration', $event['pending_rule']);
            self::assertSame($scope . ':' . $path, $event['pending_bucket']);
            self::assertSame(1, (int) $event['detection_pending']);
        }
    }

    private function checkSourceProjection(int $id, string $sku): void
    {
        $om = ObjectManager::getInstance();
        $values = $om->get(StoredValues::class);
        $table = $om->get(ResourceConnection::class)->getTableName('inventory_source_item');
        $where = ['source_code = ?' => 'default', 'sku = ?' => $sku];
        $row = $this->db->fetchRow(
            $this->db->select()->from($table)->where('source_code = ?', 'default')->where('sku = ?', $sku)
        );
        self::assertIsArray($row);
        $baseline = $values->product($id, true);
        try {
            foreach (['50.3750', '0.0000'] as $quantity) {
                $this->db->update($table, ['quantity' => $quantity, 'status' => 0], $where);
                self::assertSame($baseline, $values->product($id, true, $sku, $stock));
                self::assertSame([(int) $row['source_item_id'] => [
                    'source/default' => ['sku' => $sku, 'quantity' => $quantity, 'status' => '0'],
                ]], $stock);
            }
            $values->_resetState();
            self::assertSame($baseline, $values->product($id, true, 'missing-' . $sku, $stock));
            self::assertSame([], $stock);
        } finally {
            $this->db->update($table, ['quantity' => $row['quantity'], 'status' => $row['status']], $where);
        }
    }

    public function testNativePriceAndStockWritesPreserveOnlyRealChanges(): void
    {
        $om = ObjectManager::getInstance();
        $website = (int) $om->get(\Magento\Store\Model\StoreManagerInterface::class)
            ->getDefaultStoreView()->getWebsiteId();
        $sku = 'coffee-' . bin2hex(random_bytes(6));
        $model = $om->create(Product::class);
        $model->setTypeId('simple')->setAttributeSetId($model->getDefaultAttributeSetId())
            ->setSku($sku)->setUrlKey($sku)->setName('Café 東京')->setWebsiteIds([$website])
            ->setStoreId(0)->setStatus(1)->setVisibility(4)->setPrice('23.95')
            ->setStockData(['qty' => 100, 'is_in_stock' => 1, 'manage_stock' => 1, 'use_config_manage_stock' => 0]);
        $context = $om->get(Context::class);
        $context->run(static fn () => $model->save(), 'queue', bin2hex(random_bytes(16)), null, 'integration:7');
        $id = (int) $model->getId();
        $this->checkSourceProjection($id, $sku);
        $repository = $om->get(ProductRepositoryInterface::class);
        $load = static fn () => $repository->getById($id, false, 0, true);
        $context->run(function () use ($load): void {
            $load()->setPrice('17.25')->save();
            $load()->setPrice('17.25')->save();
            $load()->setStockData(['qty' => 82, 'is_in_stock' => 1])->save();
            $load()->setStockData(['qty' => 82, 'is_in_stock' => 1])->save();
        }, 'queue', $this->correlation, null, 'integration:7');

        $events = $this->events();
        self::assertSame(['product.updated', 'source_item.updated'], array_column($events, 'event_type'));
        self::assertSame(['default/0', 'source/default'], array_column($events, 'scope'));
        self::assertSame(['integration:7', 'integration:7'], array_column($events, 'initiator'));
        self::assertSame((string) $id, $events[0]['entity_id']);
        self::assertSame($sku, $events[0]['product_sku']);
        foreach ([['price', 23.95, 17.25], ['quantity', 100.0, 82.0]] as $index => [$field, $before, $after]) {
            $changes = json_decode($events[$index]['changes'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([$field], array_keys($changes));
            self::assertSame($before, (float) $changes[$field]['before']);
            self::assertSame($after, (float) $changes[$field]['after']);
        }
        $inventory = $om->get(ResourceConnection::class)->getTableName('inventory_source_item');
        $quantity = $this->db->fetchOne($this->db->select()->from($inventory, 'quantity')
            ->where('sku = ?', $sku)->where('source_code = ?', 'default'));
        self::assertSame(82.0, (float) $quantity);
    }

    public function testHoldAndReleaseEmitLinkedReceipts(): void
    {
        $om = ObjectManager::getInstance();
        $om->get(Context::class)->run(function () use ($om): void {
            $id = $om->get(EventRecorder::class)->record('operation.started', 'observed');
            self::assertGreaterThan(0, $id);
            $retention = $om->get(Retention::class);
            $retention->hold($id, true, 7, 'Example');
            self::assertSame(1, (int) $this->events()[0]['held']);
            $retention->hold($id, false, 7, 'Example');
            $events = $this->events();
            self::assertSame(0, (int) $events[0]['held']);
            self::assertSame(['operation.started', 'policy.hold', 'policy.release'], array_column($events, 'event_type'));
            self::assertSame($id, (int) $events[1]['parent_event_id']);
            self::assertSame($id, (int) $events[2]['parent_event_id']);
        }, 'queue', $this->correlation, null, null);
    }

    public function testTimelineFiltersMatchExactKeysAndKeepScopeAcrossPages(): void
    {
        $om = ObjectManager::getInstance();
        $timeline = $om->get(Timeline::class);
        $record = 'Case-' . $this->correlation;
        $ids = $om->get(Context::class)->run(function () use ($om, $record): array {
            $insert = fn (string $id, string $field, int $actor) => $om->get(EventRecorder::class)->record(
                'product.updated', 'success', $actor, 'Example', 'product', $id,
                [$field => ['before' => '20.00', 'after' => '25.00']], 'default/0'
            );
            $ids = [];
            for ($i = 0; $i < 31; ++$i) {
                $ids[] = $insert($record, 'price', 7);
            }
            $insert(strtolower($record), 'price', 7);
            $insert($record, 'price', 8);
            $insert($record, 'special_price', 7);
            $insert($record, 'Price', 7);
            $insert($record, '税, rate', 7);
            return $ids;
        }, 'queue', $this->correlation, null, null);

        $source = $timeline->findSource($ids[30]);
        $events = $this->events();
        $input = [
            'changed_field' => 'price', 'channel' => 'queue', 'actor_id' => '7',
            'from_utc' => $events[0]['occurred_at'], 'to_utc' => $events[30]['occurred_at'],
        ];
        $filters = TimelineFilters::fromInput($input);
        $page = $timeline->page($source, Timeline::RECORD, null, null, $filters);
        self::assertCount(25, $page['rows']);
        self::assertArrayNotHasKey('changes', $page['rows'][0]);
        $rest = $timeline->page($source, Timeline::RECORD, $page['older'], Timeline::OLDER, $filters);
        self::assertNull($rest['older']);
        self::assertSame(array_reverse($ids), array_map(
            'intval',
            array_column([...$page['rows'], ...$rest['rows']], 'event_id')
        ));

        $single = $timeline->page($source, Timeline::REQUEST, null, null, TimelineFilters::fromInput([
            'changed_field' => '税, rate',
        ]));
        self::assertCount(1, $single['rows']);
        self::assertSame('税, rate', $single['rows'][0]['changed_fields']);
        $excluded = $timeline->page($source, Timeline::REQUEST, null, null, TimelineFilters::fromInput([
            'channel' => 'admin',
        ]));
        self::assertSame([], $excluded['rows']);
    }

    private function events(): array
    {
        return $this->db->fetchAll($this->db->select()->from($this->table)
            ->where('correlation_id = ?', $this->correlation)->order('event_id'));
    }
}
