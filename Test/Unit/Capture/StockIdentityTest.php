<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Capture;

use KramKit\AdminActivityLog\Model\Capture\StockIdentity;
use Magento\Catalog\Model\ResourceModel\GetProductTypeById;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Interception\DefinitionInterface;
use Magento\Framework\Interception\PluginListInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\InventoryCatalog\Model\Cache\ProductIdsBySkusStorage;
use Magento\InventoryCatalog\Model\Cache\ProductSkusByIdsStorage;
use Magento\InventoryCatalog\Model\Cache\ProductTypesBySkusStorage;
use PHPUnit\Framework\TestCase;

class StockIdentityTest extends TestCase
{
    public function testTemporaryIdentityIsRemovedOnFailureWithoutRevertingANestedEdit(): void
    {
        [$sync, $skus, $ids, $types, $subject] = $this->fixture(1, 'Café', true);
        try {
            $sync->during(19, 'Café', static function () use ($sync, $skus, $ids, $types, $subject): void {
                self::assertNull($skus->get(19));
                self::assertSame('simple', $sync->aroundExecute($subject, static fn () => 'fallback', 19));
                self::assertSame('fallback', $sync->aroundExecute($subject, static fn () => 'fallback', 19));
                self::assertSame('Café', $skus->get(19));
                self::assertSame(19, $ids->get('Café'));
                self::assertSame('simple', $types->get('Café'));
                $types->set('Café', 'virtual');
                throw new \RuntimeException('Sync failed.');
            });
            self::fail('The original failure must propagate.');
        } catch (\RuntimeException $error) {
            self::assertSame('Sync failed.', $error->getMessage());
        }
        self::assertNull($skus->get(19));
        self::assertNull($ids->get('Café'));
        self::assertSame('virtual', $types->get('Café'));
    }

    public function testMissingTransactionAndPrepopulatedCachesSkipTheLookup(): void
    {
        foreach ([0, 1] as $level) {
            [$sync, $skus, $ids, $types, $subject] = $this->fixture($level, 'A', false);
            if ($level) {
                $ids->set('A', 37);
            }
            self::assertSame(4, $sync->during(19, 'A', static function () use ($sync, $skus, $types, $subject): int {
                self::assertSame('native', $sync->aroundExecute($subject, static fn () => 'native', 19));
                self::assertNull($skus->get(19));
                self::assertNull($types->get('A'));
                return 4;
            }));
            self::assertSame($level ? 37 : null, $ids->get('A'));
        }
    }

    public function testStoredRenameCannotPrimeAnEarlierIdentity(): void
    {
        [$sync, $skus, $ids, $types, $subject] = $this->fixture(1, 'CAFÉ', true);
        $sync->during(19, 'Café', static function () use ($sync, $skus, $ids, $types, $subject): void {
            self::assertNull($skus->get(19));
            self::assertSame('native', $sync->aroundExecute($subject, static fn () => 'native', 19));
            self::assertNull($ids->get('Café'));
            self::assertNull($types->get('Café'));
        });
    }

    public function testForeignPluginsAndOtherProductsKeepTheNativeLookup(): void
    {
        foreach (['before', 'after', 'different', 'nested', 'preference', 'resolver', 'extension', 'storage'] as $mode) {
            [$sync, $skus, , , $subject] = $this->fixture(1, 'A', false, $mode);
            if ($mode === 'preference') {
                $subject = $this->createStub(GetProductTypeById::class);
            }
            $native = static fn (int $id): string => 'native-' . $id;
            $sync->during(19, 'A', static function () use ($mode, $subject, $sync, $native, $skus): void {
                if ($mode === 'nested') {
                    $sync->during(20, 'B', static fn () => $sync->aroundExecute($subject, $native, 19));
                }
                $id = $mode === 'different' ? 20 : 19;
                self::assertSame('native-' . $id, $sync->aroundExecute($subject, $native, $id));
                self::assertNull($skus->get(19));
            });
            self::assertSame('native-19', $sync->aroundExecute($subject, $native, 19));
        }
    }

    private function fixture(int $level, string $sku, bool $read, string $mode = ''): array
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('getTransactionLevel')->willReturn($level);
        $db->method('quoteIdentifier')->willReturn('product');
        $db->expects($read ? self::once() : self::never())->method('fetchRow')
            ->with('SELECT sku, type_id FROM product WHERE entity_id = ? FOR UPDATE', [19])
            ->willReturn(['sku' => $sku, 'type_id' => 'simple']);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturn('product');
        $skus = $mode === 'storage'
            ? $this->createStub(ProductSkusByIdsStorage::class) : new ProductSkusByIdsStorage();
        $ids = new ProductIdsBySkusStorage();
        $types = new ProductTypesBySkusStorage();
        $plugins = $this->createStub(PluginListInterface::class);
        $plugins->method('getNext')->willReturnCallback(
            static function ($class, $method, $plugin = null) use ($mode): ?array {
                if ($class !== GetProductTypeById::class) {
                    return $mode === 'extension' ? [DefinitionInterface::LISTENER_BEFORE => ['foreign']] : null;
                }
                if ($plugin !== null) {
                    return $mode === 'after' ? [DefinitionInterface::LISTENER_AFTER => ['foreign']] : null;
                }
                $chain = [DefinitionInterface::LISTENER_AROUND => 'kramkit_activity_stock_type'];
                return $mode === 'before' ? $chain + [DefinitionInterface::LISTENER_BEFORE => ['foreign']] : $chain;
            }
        );
        $config = $this->createStub(\Magento\Framework\ObjectManager\ConfigInterface::class);
        $resolvers = [
            \Magento\InventoryCatalogApi\Model\GetProductIdsBySkusInterface::class =>
                \Magento\InventoryCatalog\Model\GetProductIdsBySkusCache::class,
            \Magento\InventoryCatalogApi\Model\GetProductTypesBySkusInterface::class =>
                \Magento\InventoryCatalog\Model\ResourceModel\GetProductTypesBySkusCache::class,
            \Magento\InventoryCatalogApi\Model\GetSkusByProductIdsInterface::class =>
                \Magento\InventoryCatalog\Model\GetSkusByProductIdsCache::class,
        ];
        $config->method('getPreference')->willReturnCallback(
            static fn ($type) => $mode === 'resolver' ? 'CustomResolver' : $resolvers[$type]
        );
        $sync = new StockIdentity($resource, $skus, $ids, $types, $plugins, $config);
        return [$sync, $skus, $ids, $types, new GetProductTypeById($resource)];
    }
}
