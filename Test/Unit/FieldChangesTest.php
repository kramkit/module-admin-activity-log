<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit;

use KramKit\AdminActivityLog\Model\FieldChanges;
use PHPUnit\Framework\TestCase;

final class FieldChangesTest extends TestCase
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
}
