<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Impact;

use KramKit\AdminActivityLog\Model\Impact\PriceEvent;
use KramKit\AdminActivityLog\Model\Impact\PriceSource;
use PHPUnit\Framework\TestCase;

final class PriceImpactTest extends TestCase
{
    public function testUnconfiguredCatalogUsesGlobalPricesAndUnknownSettingsDoNotGuess(): void
    {
        self::assertTrue(PriceSource::isGlobal(null));
        self::assertTrue(PriceSource::isGlobal('0'));
        self::assertTrue(PriceSource::isGlobal(0));
        self::assertFalse(PriceSource::isGlobal('1'));
        self::assertFalse(PriceSource::isGlobal(1));
        self::assertNull(PriceSource::isGlobal('invalid'));
    }

    public function testOnlyPositiveIntegerIdsAreAccepted(): void
    {
        foreach ([false, true, 0, -2, '0', '01', '1e2', "2\n", [], '999999999999999999999'] as $value) {
            self::assertNull(PriceEvent::positiveId($value));
        }
        self::assertSame(7, PriceEvent::positiveId('7'));
        self::assertSame(7, PriceEvent::positiveId(7));
    }

    public function testRecordedPriceChangeRequiresPhysicalValueEvidence(): void
    {
        $event = [
            'entity_type' => 'product',
            'entity_id' => '21',
            'scope' => 'stores/3',
            'outcome' => 'success',
            'changes' => '{"special_price":{"before":null,"after":"0.000000","before_exists":false,"after_exists":true}}',
        ];
        self::assertTrue(PriceEvent::supports($event));
        self::assertSame(3, PriceEvent::storeId($event));
        self::assertSame('0.000000', PriceEvent::changes($event)['special_price']['after']);
        self::assertFalse(PriceEvent::supports(array_replace($event, ['scope' => 'websites/3'])));
        self::assertFalse(PriceEvent::supports(array_replace($event, ['outcome' => 'failed'])));
        self::assertFalse(PriceEvent::supports(array_replace($event, [
            'changes' => str_replace('"0.000000"', '{"raw":"0"}', $event['changes']),
        ])));
    }

    public function testWebsiteInheritanceDistinguishesAbsentNullAndZero(): void
    {
        $stored = [
            'default/0' => ['price' => '30.000000', 'special_price' => '24.000000'],
            'stores/3' => ['price' => '0.000000', 'special_price' => null],
        ];
        $override = PriceSource::fields($stored, 3, false);
        $inherits = PriceSource::fields($stored, 4, false);
        $global = PriceSource::fields($stored, 3, true);

        self::assertSame('0.000000', $override['price']['source']);
        self::assertSame(3, $override['price']['source_store_id']);
        self::assertTrue($override['special_price']['source_exists']);
        self::assertNull($override['special_price']['source']);
        self::assertFalse($inherits['price']['stored_exists']);
        self::assertSame('30.000000', $inherits['price']['source']);
        self::assertTrue($global['price']['stored_exists']);
        self::assertSame('0.000000', $global['price']['stored']);
        self::assertSame(0, $global['price']['source_store_id']);
        self::assertSame('30.000000', $global['price']['source']);
    }

    public function testIndexFreshnessDistinguishesMissingStaleAndMismatchedRows(): void
    {
        $indexed = ['available' => true, 'price' => '30.000000', 'final_price' => '24.000000'];
        $source = ['source' => '30.00'];

        self::assertSame('ready', PriceSource::indexState($indexed, 'ready', $source));
        self::assertSame('stale', PriceSource::indexState($indexed, 'stale', $source));
        self::assertSame('unknown', PriceSource::indexState($indexed, 'unknown', $source));
        self::assertSame('missing_stale', PriceSource::indexState(['available' => true], 'stale', $source));
        self::assertSame('missing', PriceSource::indexState(['available' => true], 'ready', $source));
        self::assertSame('unavailable', PriceSource::indexState(['available' => false], 'ready', $source));
        self::assertSame('different', PriceSource::indexState($indexed, 'ready', ['source' => '31.00']));
        self::assertSame('unknown', PriceSource::indexState($indexed, 'ready', ['source' => null]));
    }
}
