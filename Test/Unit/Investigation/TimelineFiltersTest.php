<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Investigation;

use KramKit\AdminActivityLog\Model\Investigation\TimelineFilters;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TimelineFiltersTest extends TestCase
{
    public function testRoundTripRetainsCanonicalUtcRangeAndExactFieldName(): void
    {
        $input = [
            'changed_field' => 'färg.鞋',
            'actor_id' => '4294967295',
            'channel' => 'rest',
            'from_utc' => '2028-02-29T12:30',
            'to_utc' => '2028-02-29T12:30',
        ];
        $values = TimelineFilters::fromInput($input)->values();

        self::assertSame(array_replace($input, [
            'from_utc' => '2028-02-29 12:30:00',
            'to_utc' => '2028-02-29 12:30:59',
        ]), $values);
        self::assertSame($values, TimelineFilters::fromInput($values)->values());
        self::assertSame([], TimelineFilters::fromInput(array_fill_keys(TimelineFilters::PARAMETERS, ''))->values());
    }

    #[DataProvider('invalidInput')]
    public function testRejectsInvalidFilters(array $input): void
    {
        $this->expectException(LocalizedException::class);
        TimelineFilters::fromInput($input);
    }

    public static function invalidInput(): array
    {
        return [
            'array filter' => [['changed_field' => ['price']]],
            'oversized field' => [['changed_field' => str_repeat('a', TimelineFilters::FIELD_MAX_LENGTH + 1)]],
            'multiline field' => [['changed_field' => "pri\nce"]],
            'invalid UTF-8' => [['changed_field' => "\xFF"]],
            'floating-point actor' => [['actor_id' => '4.2']],
            'zero actor' => [['actor_id' => '0']],
            'actor exceeds schema' => [['actor_id' => '4294967296']],
            'unknown channel' => [['channel' => 'storefront']],
            'invalid date' => [['from_utc' => '2026-02-29T12:00']],
            'invalid hour' => [['from_utc' => '2026-12-29T24:00']],
            'NUL in date' => [['from_utc' => "2026-12-29T12:00:0\0"]],
            'time zone offset' => [['from_utc' => '2026-12-29T12:00:00+01:00']],
            'reversed range' => [['from_utc' => '2026-12-29T12:00', 'to_utc' => '2026-12-29T11:59']],
        ];
    }
}
