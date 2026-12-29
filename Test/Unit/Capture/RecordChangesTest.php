<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Capture;

use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\EventRecorder;
use KramKit\AdminActivityLog\Model\FieldChanges;
use KramKit\AdminActivityLog\Model\StoredValues;
use KramKit\AdminActivityLog\Observer\RecordChanges;
use KramKit\AdminActivityLog\Plugin\Capture\ProductInventory;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RecordChangesTest extends TestCase
{
    private const ACTOR_ID = 42;
    private const ACTOR_NAME = 'Opérateur';
    private const PRODUCT_ID = 41;

    #[DataProvider('multiScopeEvents')]
    public function testStreamsProductEventsWithThePreSaveActor(
        string $operation,
        array $before,
        array $after,
        array $expected
    ): void {
        $recorder = $this->createMock(EventRecorder::class);
        $recorder->expects(self::never())->method('record');
        $recorder->expects(self::once())->method('recordProducts')
            ->with(self::isInstanceOf(\Generator::class), self::ACTOR_ID, self::ACTOR_NAME)
            ->willReturnCallback(static function (\Generator $events) use ($expected): void {
                self::assertSame($expected, iterator_to_array($events, false));
            });

        $this->observe($recorder, $before, $after, $operation);
    }

    public static function multiScopeEvents(): iterable
    {
        $before = [
            'default/0' => ['sku' => 'ancien-é'],
            'stores/2' => ['special_price' => null],
        ];
        $after = [
            'default/0' => ['sku' => 'nouveau-é'],
            'stores/3' => ['special_price' => null],
        ];
        yield 'renamed product with a removed and an added override' => ['save', $before, $after, [
            ['product.updated', '41', ['sku' => self::transition('ancien-é', 'nouveau-é')], 'default/0', 'nouveau-é'],
            ['product.updated', '41', ['special_price' => self::transition(null, null, true, false)],
                'stores/2', 'nouveau-é'],
            ['product.updated', '41', ['special_price' => self::transition(null, null, false)],
                'stores/3', 'nouveau-é'],
        ]];
        yield 'created product uses the ID assigned by the save' => ['save', [], $after, [
            ['product.created', '41', ['sku' => self::transition(null, 'nouveau-é', false)],
                'default/0', 'nouveau-é'],
            ['product.created', '41', ['special_price' => self::transition(null, null, false)],
                'stores/3', 'nouveau-é'],
        ]];
        yield 'deleted product uses its original ID and SKU' => ['delete', $before, [], [
            ['product.deleted', '41', ['sku' => self::transition('ancien-é', null, true, false)],
                'default/0', 'ancien-é'],
            ['product.deleted', '41', ['special_price' => self::transition(null, null, true, false)],
                'stores/2', 'ancien-é'],
        ]];
    }

    public function testOneChangedScopeKeepsTheDirectInsertPath(): void
    {
        $before = ['default/0' => ['sku' => 'coffee', 'price' => '7.250000'], 'stores/2' => ['status' => '1']];
        $after = $before;
        $after['default/0']['price'] = '12.500000';
        $recorder = $this->createMock(EventRecorder::class);
        $recorder->expects(self::never())->method('recordProducts');
        $recorder->expects(self::once())->method('record')->with(
            'product.updated',
            'success',
            self::ACTOR_ID,
            self::ACTOR_NAME,
            'product',
            '41',
            ['price' => self::transition('7.250000', '12.500000')],
            'default/0',
            'coffee'
        );

        $this->observe($recorder, $before, $after);
    }

    public function testDeadlockFromTheBatchReachesMagento(): void
    {
        $before = ['default/0' => ['sku' => 'coffee', 'price' => '7.250000'], 'stores/2' => ['status' => '1']];
        $after = ['default/0' => ['sku' => 'coffee', 'price' => '12.500000'], 'stores/2' => ['status' => '2']];
        $recorder = $this->createMock(EventRecorder::class);
        $recorder->expects(self::never())->method('record');
        $recorder->expects(self::never())->method('reportFailure');
        $recorder->expects(self::once())->method('recordProducts')->willThrowException(new DeadlockException());

        $this->expectException(DeadlockException::class);
        $this->observe($recorder, $before, $after);
    }

    private function observe(EventRecorder $recorder, array $before, array $after, string $operation = 'save'): void
    {
        $db = $this->createStub(AdapterInterface::class);
        $db->method('getTransactionLevel')->willReturn(1);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $productResource = $this->createStub(ProductResource::class);
        $productResource->method('getConnection')->willReturn($db);
        $product = $this->createStub(Product::class);
        $product->method('getResource')->willReturn($productResource);
        $assigned = $before ? self::PRODUCT_ID : null;
        $product->method('getId')->willReturnCallback(static function () use (&$assigned): ?int {
            return $assigned;
        });

        $context = $this->createMock(Context::class);
        $context->expects(self::once())->method('captureActor')->willReturn([self::ACTOR_ID, self::ACTOR_NAME]);
        $context->expects(self::never())->method('actorId');
        $context->expects(self::never())->method('actorName');
        $inventory = $this->createMock(ProductInventory::class);
        $inventory->expects(self::exactly(2))->method('snapshot')->willReturnCallback(
            static fn (Product $model, bool $starting): array => $starting ? $before : $after
        );
        $observer = new RecordChanges(
            $resource,
            $context,
            $this->createStub(StoredValues::class),
            new FieldChanges(),
            $inventory,
            $recorder
        );
        foreach (['before', 'after'] as $phase) {
            if ($phase === 'after') {
                $assigned = self::PRODUCT_ID;
            }
            $event = new Event([
                'name' => 'catalog_product_' . $operation . '_' . $phase,
                'data_object' => $product,
            ]);
            $observer->execute(new Observer(['event' => $event]));
        }
    }

    private static function transition(
        ?string $before,
        ?string $after,
        bool $beforeExists = true,
        bool $afterExists = true
    ): array {
        return ['before' => $before, 'after' => $after, 'before_exists' => $beforeExists, 'after_exists' => $afterExists];
    }
}
