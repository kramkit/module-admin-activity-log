<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Investigation;

use KramKit\AdminActivityLog\Model\Investigation\RecordedChange;
use PHPUnit\Framework\TestCase;

class RecordedChangeTest extends TestCase
{
    public function testMissingAndStoredValuesAreDistinct(): void
    {
        self::assertSame('No stored row', RecordedChange::format(null, false));
        self::assertSame('Stored NULL', RecordedChange::format(null, true));
        self::assertSame('Empty string', RecordedChange::format('', true));
        self::assertSame('0', RecordedChange::format('0', true));
        self::assertSame('false', RecordedChange::format(false, true));
        self::assertSame('["東京"]', RecordedChange::format(['東京'], true));
    }

    public function testOnlyCompleteDeltasHaveDisplayableValues(): void
    {
        $delta = ['before' => null, 'after' => '0', 'before_exists' => false, 'after_exists' => true];
        $payload = ['valid' => $delta, 'invalid' => ['before_exists' => 0] + $delta, 'partial' => ['after' => '0']];
        self::assertSame(['valid' => $delta], RecordedChange::decode(json_encode($payload, JSON_THROW_ON_ERROR)));
        self::assertSame([], RecordedChange::decode(null));
        self::assertSame([], RecordedChange::decode('{'));
    }
}
