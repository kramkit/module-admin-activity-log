<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Capture;

use KramKit\AdminActivityLog\Model\Capture\ChangeWriter;
use KramKit\AdminActivityLog\Model\Capture\StockIdentity;
use KramKit\AdminActivityLog\Model\StoredValues;
use KramKit\AdminActivityLog\Plugin\Capture\ProductInventory;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\CatalogInventory\Model\Stock\Item;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryCatalog\Model\UpdateSourceItemBasedOnLegacyStockItem;
use PHPUnit\Framework\TestCase;

class ProductInventoryTest extends TestCase
{
    public function testPersistsAnUnexpectedPhysicalChangeDuringNominallyUnchangedSync(): void
    {
        $writer = $this->createMock(ChangeWriter::class);
        $writer->expects(self::once())->method('write')->with(
            'source_item', '8', $this->row('12.0000'), $this->row('9.0000')
        );
        [$scope, $resource, $product, $item] = $this->fixture($writer);
        $result = $scope->aroundSave($resource, function ($model) use ($scope, $item): int {
            $scope->snapshot($model, true);
            self::assertTrue($this->pair($scope, $item, static fn () => self::fail('Unexpected fallback.')));
            $scope->snapshot($model, false);
            return 17;
        }, $product);
        self::assertSame(17, $result);
        self::assertFalse($scope->pair($item, static fn () => []));
    }

    public function testSecondWriteFlushesFirstAndReturnsToNormalCapture(): void
    {
        $writer = $this->createMock(ChangeWriter::class);
        $writer->expects(self::once())->method('write')->with(
            'source_item', '8', $this->row('12.0000'), $this->row('7.0000')
        );
        [$scope, $resource, $product, $item] = $this->fixture($writer);
        $scope->aroundSave($resource, function ($model) use ($scope, $item): void {
            $scope->snapshot($model, true);
            self::assertTrue($this->pair($scope, $item, fn () => [8 => $this->row('7.0000')]));
            self::assertFalse($scope->pair($item, static fn () => []));
            self::assertFalse($scope->pair($item, static fn () => []));
        }, $product);
    }

    public function testFailedSaveCannotLeakItsPairIntoAnotherOperation(): void
    {
        $writer = $this->createMock(ChangeWriter::class);
        $writer->expects(self::never())->method('write');
        [$scope, $resource, $product, $item] = $this->fixture($writer);
        try {
            $scope->aroundSave($resource, function ($model) use ($scope, $item): void {
                $scope->snapshot($model, true);
                self::assertTrue($this->pair($scope, $item, static fn () => self::fail('Rolled back.')));
                throw new \RuntimeException('Product save failed.');
            }, $product);
            self::fail('A native exception must reach the caller.');
        } catch (\RuntimeException $error) {
            self::assertSame('Product save failed.', $error->getMessage());
        }
        self::assertFalse($scope->pair($item, static fn () => []));
    }

    public function testUnrelatedOrFailedSynchronizationDoesNotEnableReuse(): void
    {
        $writer = $this->createMock(ChangeWriter::class);
        $writer->expects(self::never())->method('write');
        [$scope, $resource, $product, $item] = $this->fixture($writer);
        $scope->aroundSave($resource, function ($model) use ($scope, $item): void {
            $scope->snapshot($model, true);
            self::assertNull($scope->lookupSku());
            self::assertTrue($this->pair($scope, $item, static fn () => self::fail('No pending write.')));
            $scope->failed();
            $scope->interrupt();
            self::assertFalse($scope->pair($item, static fn () => []));
        }, $product);
    }

    private function pair(ProductInventory $scope, SourceItemInterface $item, \Closure $read): bool
    {
        $legacy = $this->createStub(Item::class);
        $legacy->method('getProductId')->willReturn(41);
        return $scope->aroundExecute(
            $this->createStub(UpdateSourceItemBasedOnLegacyStockItem::class),
            static function () use ($scope, $item, $read): bool {
                self::assertSame('fixture-41', $scope->lookupSku());
                $scope->observed($item, [
                    'source_item_id' => 8, 'source_code' => 'default', 'sku' => 'fixture-41',
                    'quantity' => '12.0000', 'status' => 1,
                ]);
                return $scope->pair($item, $read);
            },
            $legacy
        );
    }

    private function fixture(ChangeWriter $writer): array
    {
        $db = $this->createStub(AdapterInterface::class);
        $db->method('getTransactionLevel')->willReturn(2);
        $connection = $this->createStub(ResourceConnection::class);
        $connection->method('getConnection')->willReturn($db);
        $resource = $this->createStub(ProductResource::class);
        $resource->method('getConnection')->willReturn($db);
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(41);
        $product->method('getSku')->willReturn('fixture-41');
        $item = $this->createStub(SourceItemInterface::class);
        $item->method('getSku')->willReturn('fixture-41');
        $item->method('getQuantity')->willReturn(12.0);
        $item->method('getStatus')->willReturn(1);
        $item->method('getSourceCode')->willReturn('default');
        $values = $this->createStub(StoredValues::class);
        $before = true;
        $values->method('product')->willReturnCallback(
            function ($id, $lock, $sku = null, &$stock = null) use (&$before): array {
                self::assertSame([41, true, $before ? null : 'fixture-41'], [$id, $lock, $sku]);
                $stock = $before ? [] : [8 => $this->row('9.0000')];
                $before = false;
                return ['default/0' => ['sku' => 'fixture-41']];
            }
        );
        $identity = $this->createStub(StockIdentity::class);
        $identity->method('during')->willReturnCallback(static fn ($id, $sku, $sync) => $sync());
        return [new ProductInventory($connection, $values, $writer, $identity), $resource, $product, $item];
    }

    private function row(string $quantity): array
    {
        return ['source/default' => ['sku' => 'fixture-41', 'quantity' => $quantity, 'status' => '1']];
    }
}
