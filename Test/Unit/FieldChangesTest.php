<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit;

use KramKit\AdminActivityLog\Model\FieldChanges;
use PHPUnit\Framework\TestCase;

class FieldChangesTest extends TestCase
{
    public function testPreservesAbsenceNullBlankAndZeroAsDistinctStates(): void
    {
        $changes = (new FieldChanges())->compare(
            ['removed' => null, 'blank' => '', 'zero' => '0', 'same' => '0'],
            ['added' => null, 'blank' => null, 'zero' => '', 'same' => '0']
        );

        self::assertSame([
            'removed' => ['before' => null, 'after' => null, 'before_exists' => true, 'after_exists' => false],
            'blank' => ['before' => '', 'after' => null, 'before_exists' => true, 'after_exists' => true],
            'zero' => ['before' => '0', 'after' => '', 'before_exists' => true, 'after_exists' => true],
            'added' => ['before' => null, 'after' => null, 'before_exists' => false, 'after_exists' => true],
        ], $changes);
    }

    public function testKeepsDatabasePrecisionAndInternationalSkus(): void
    {
        $before = ['sku' => 'Café-東京', 'price' => '123456789012.000001'];
        $after = ['sku' => 'Café-東京-2', 'price' => '123456789012.000002'];
        $changes = (new FieldChanges())->compare($before, $after);

        self::assertSame($before['sku'], $changes['sku']['before']);
        self::assertSame($after['sku'], $changes['sku']['after']);
        self::assertSame($before['price'], $changes['price']['before']);
        self::assertSame($after['price'], $changes['price']['after']);
        self::assertSame([], (new FieldChanges())->compare($after, $after));
    }

    public function testScopeStreamPreservesRemovalsAdditionsAndNullsAcrossManyStores(): void
    {
        $before = ['default/0' => ['sku' => 'oak', 'price' => '8.00']];
        for ($store = 1; $store <= 1000; $store++) {
            $before['stores/' . $store] = ['price' => '0.00'];
        }
        $after = $before;
        $after['default/0'] = array_reverse($before['default/0'], true);
        $after['stores/2'] = ['price' => null];
        unset($after['stores/999']);
        $after['stores/1001'] = ['price' => null];
        $changes = iterator_to_array((new FieldChanges())->byScope($before, $after));
        self::assertSame(['stores/2', 'stores/999', 'stores/1001'], array_keys($changes));
        self::assertTrue($changes['stores/2']['price']['after_exists']);
        self::assertNull($changes['stores/2']['price']['after']);
        self::assertSame('0.00', $changes['stores/999']['price']['before']);
        self::assertFalse($changes['stores/999']['price']['after_exists']);
        self::assertFalse($changes['stores/1001']['price']['before_exists']);
        self::assertTrue($changes['stores/1001']['price']['after_exists']);
    }
}
