<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Integration;

use KramKit\AdminActivityLog\Model\Correction\Targets;
use KramKit\AdminActivityLog\Model\Evidence\Rules;
use KramKit\AdminActivityLog\Model\Impact\CheckoutReport;
use KramKit\AdminActivityLog\Model\Impact\CheckoutValue;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class CheckoutImpactTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('KRAMKIT_ACTIVITY_INTEGRATION') !== '1') {
            self::markTestSkipped('Use an isolated Magento integration database.');
        }
    }

    public function testWebsiteAndStoreEventsUseCurrentRowsAndNeverIncludeSiblingWebsites(): void
    {
        $resource = ObjectManager::getInstance()->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $table = $resource->getTableName('core_config_data');
        $path = Targets::GUEST_CHECKOUT;
        $code = 'impact_' . bin2hex(random_bytes(4));
        $db->beginTransaction();
        try {
            [$website, $inheriting, $overridden] = $this->website($resource, $code . '_a', 2);
            [, $other] = $this->website($resource, $code . '_b', 1);

            $db->insertMultiple($table, [
                ['path' => $path, 'scope' => 'websites', 'scope_id' => $website, 'value' => '1'],
                ['path' => $path, 'scope' => 'stores', 'scope_id' => $overridden, 'value' => '0'],
                ['path' => $path, 'scope' => 'stores', 'scope_id' => $other, 'value' => '0'],
                ['path' => 'payment/checkmo/payable_to', 'scope' => 'stores', 'scope_id' => $overridden, 'value' => 'PRIVATE'],
            ]);

            $stores = $this->createStub(StoreRepositoryInterface::class);
            $stores->method('getById')->willReturnCallback(
                function (int $id) use ($website, $code, $inheriting): StoreInterface {
                    $store = $this->createStub(StoreInterface::class);
                    $store->method('getId')->willReturn($id);
                    $store->method('getCode')->willReturn($code . ($id === $inheriting ? '_a_0' : '_a_1'));
                    $store->method('getWebsiteId')->willReturn($website);
                    return $store;
                }
            );
            $config = $this->createStub(ScopeConfigInterface::class);
            $config->method('getValue')->willReturn('1');
            $reporter = new CheckoutReport(new Rules(), $resource, $stores, $config);
            $websiteReport = $reporter->forEvent($this->event('websites/' . $website));
            self::assertSame('available', $websiteReport['state']);
            self::assertSame([$inheriting, $overridden], array_map('intval', array_column($websiteReport['views'], 'store_id')));
            self::assertSame(['recorded', 'override'], array_column($websiteReport['views'], 'relation'));
            self::assertSame(['same', 'different'], array_column($websiteReport['views'], 'comparison'));
            self::assertSame('0', $websiteReport['views'][1]['stored']['value']);
            self::assertSame(0, (int) $websiteReport['views'][1]['is_active']);
            self::assertStringNotContainsString('PRIVATE', json_encode($websiteReport, JSON_THROW_ON_ERROR));

            $db->delete($table, ['path = ?' => $path, 'scope = ?' => 'stores', 'scope_id = ?' => $overridden]);
            $storeEvent = $this->event('stores/' . $overridden);
            $storeEvent['event_type'] = 'config.deleted';
            $storeEvent['changes'] = ['value' => [
                'before_exists' => true, 'before' => '0', 'after_exists' => false, 'after' => null,
            ]];
            $storeReport = $reporter->forEvent($storeEvent);
            self::assertSame('same', $storeReport['history_comparison']);
            self::assertSame(CheckoutValue::MISSING, $storeReport['current']);
            self::assertCount(1, $storeReport['views']);
            self::assertSame($overridden, (int) $storeReport['views'][0]['store_id']);
            self::assertSame('websites/' . $website, $storeReport['views'][0]['source']);
            self::assertSame('inherited', $storeReport['views'][0]['relation']);
            self::assertSame('different', $reporter->forEvent($this->event('stores/' . $overridden))['history_comparison']);

            $db->delete($resource->getTableName('store'), ['store_id = ?' => $overridden]);
            self::assertSame('missing', $reporter->forEvent($storeEvent)['state']);
        } finally {
            $db->rollBack();
        }
    }

    public function testWebsiteReportPaginatesInStoreIdOrder(): void
    {
        $resource = ObjectManager::getInstance()->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $db->beginTransaction();
        try {
            $storeIds = $this->website(
                $resource,
                'impact_' . bin2hex(random_bytes(4)),
                CheckoutReport::VIEW_LIMIT + 1
            );
            $website = array_shift($storeIds);
            $stores = $this->createStub(StoreRepositoryInterface::class);
            $stores->method('getById')->willThrowException(new NoSuchEntityException());
            $reporter = new CheckoutReport(
                new Rules(),
                $resource,
                $stores,
                $this->createStub(ScopeConfigInterface::class)
            );
            $event = $this->event('websites/' . $website);
            $first = $reporter->forEvent($event);
            $second = $reporter->forEvent($event, '2');
            $empty = $reporter->forEvent($event, '3');
            self::assertTrue($first['has_next']);
            self::assertFalse($second['has_next']);
            self::assertCount(CheckoutReport::VIEW_LIMIT, $first['views']);
            self::assertCount(1, $second['views']);
            self::assertSame($storeIds, array_map('intval', array_merge(
                array_column($first['views'], 'store_id'),
                array_column($second['views'], 'store_id')
            )));
            self::assertSame('available', $empty['state']);
            self::assertSame([], $empty['views']);
        } finally {
            $db->rollBack();
        }
    }

    public function testReportReadsMagentoScopedConfigurationForAnExistingStoreView(): void
    {
        $om = ObjectManager::getInstance();
        $stores = $om->get(StoreManagerInterface::class)->getStores();
        $store = reset($stores);
        self::assertInstanceOf(StoreInterface::class, $store);
        $storeId = (int) $store->getId();
        $report = $om->get(CheckoutReport::class)->forEvent($this->event('stores/' . $storeId));
        self::assertSame('available', $report['state']);
        self::assertCount(1, $report['views']);
        $effective = $om->get(ScopeConfigInterface::class)->getValue(
            Targets::GUEST_CHECKOUT,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        self::assertSame(CheckoutValue::resolved('flag', $effective), $report['views'][0]['resolved']);
    }

    private function website(ResourceConnection $resource, string $code, int $views): array
    {
        $db = $resource->getConnection();
        $websiteTable = $resource->getTableName('store_website');
        $groupTable = $resource->getTableName('store_group');
        $storeTable = $resource->getTableName('store');
        $db->insert($websiteTable, ['code' => $code, 'name' => 'Checkout Test ' . $code]);
        $websiteId = (int) $db->lastInsertId($websiteTable);
        $db->insert($groupTable, ['website_id' => $websiteId, 'code' => $code, 'name' => 'Checkout Test']);
        $groupId = (int) $db->lastInsertId($groupTable);
        $ids = [$websiteId];
        for ($i = 0; $i < $views; $i++) {
            $db->insert($storeTable, [
                'code' => $code . '_' . $i,
                'name' => 'Checkout Test View ' . ($i + 1),
                'website_id' => $websiteId,
                'group_id' => $groupId,
                'is_active' => $i === 0 ? 1 : 0,
            ]);
            $ids[] = (int) $db->lastInsertId($storeTable);
        }
        return $ids;
    }

    private function event(string $scope): array
    {
        return [
            'entity_type' => 'config',
            'entity_id' => Targets::GUEST_CHECKOUT,
            'event_type' => 'config.updated',
            'outcome' => 'success',
            'scope' => $scope,
            'changes' => '{"value":{"before_exists":true,"before":"0","after_exists":true,"after":"1"}}',
        ];
    }
}
