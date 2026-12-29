<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Correction;

use KramKit\AdminActivityLog\Model\Correction\Policy;
use KramKit\AdminActivityLog\Model\Correction\Revision;
use KramKit\AdminActivityLog\Model\Correction\Targets;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class PolicyTest extends TestCase
{
    public function testPreservesAbsenceAndZeroAsDistinctStates(): void
    {
        $policy = new Policy();
        $review = $policy->source($this->event());

        self::assertSame(7, $review['websiteId']);
        self::assertSame(9, $review['revision']);
        self::assertSame(3, $review['epoch']);
        self::assertNull($review['recordedBefore']);
        self::assertSame('0.00', $review['recordedAfter']);
        self::assertNotSame($policy->fingerprint($review), $policy->fingerprint(
            array_replace($review, ['revision' => 11])
        ));
    }

    public function testThresholdCannotReuseAFlatRateReview(): void
    {
        $policy = new Policy();
        $flat = $policy->source($this->event());
        $threshold = $policy->source(array_replace($this->event(), ['entity_id' => Revision::THRESHOLD]));
        self::assertSame([
            'websiteId' => 7, 'epoch' => 3, 'revision' => 9, 'recordedBefore' => null, 'recordedAfter' => '0.00',
        ], $flat);
        self::assertSame(['path' => Revision::THRESHOLD] + $flat, $threshold);
        self::assertNotSame($policy->fingerprint($flat), $policy->fingerprint($threshold));
    }

    public function testRejectsCaptureWithoutRevisionEvidence(): void
    {
        $this->expectException(LocalizedException::class);
        (new Policy())->source(array_replace($this->event(), ['config_revision_epoch' => null]));
    }

    public function testRejectsOtherConfigurationTargets(): void
    {
        $this->expectException(LocalizedException::class);
        (new Policy())->source(array_replace($this->event(), ['entity_id' => 'payment/checkmo/active']));
    }

    public function testRejectsNullInAnExistingRow(): void
    {
        $this->expectException(LocalizedException::class);
        (new Policy())->source(array_replace($this->event(), [
            'event_type' => 'config.updated',
            'changes' => '{"value":{"before":null,"after":"0.00","before_exists":true,"after_exists":true}}',
        ]));
    }

    public function testFlagTargetsUseNativePermissionsAndPreserveExplicitNo(): void
    {
        $policy = new Policy();
        foreach ([
            Targets::FLAT_RATE_ENABLED => 'Magento_Shipping::carriers',
            Targets::FREE_SHIPPING_ENABLED => 'Magento_Shipping::carriers',
            Targets::GUEST_CHECKOUT => 'Magento_Checkout::checkout',
            Targets::MINIMUM_ORDER_ENABLED => 'Magento_Sales::config_sales',
        ] as $path => $permission) {
            $review = $policy->source(array_replace($this->event(), [
                'entity_id' => $path,
                'changes' => '{"value":{"before_exists":false,"after_exists":true,"after":"0"}}',
            ]));
            self::assertSame($path, $review['path']);
            self::assertNull($review['recordedBefore']);
            self::assertSame('0', $review['recordedAfter']);
            self::assertSame($permission, Targets::permission($path));
            self::assertSame('No', (string) $policy->labelValue($path, '0'));
            self::assertSame('Yes', (string) $policy->labelValue($path, '1'));
            self::assertNotEmpty((string) $policy->impact($path));
        }
        self::assertNull($policy->defaultValue(Targets::MINIMUM_ORDER_ENABLED, null));
        self::assertSame('No', (string) $policy->labelValue(Targets::MINIMUM_ORDER_ENABLED, null, true));
    }

    public function testTypedValuesRejectUnsupportedSpellingsAndRanges(): void
    {
        $policy = new Policy();
        $this->rejectValues($policy, Targets::GUEST_CHECKOUT, ['', '2', 'true', '00', '1.0', null, 1, true]);
        $this->rejectValues($policy, Targets::MINIMUM_ORDER_AMOUNT, [
            null, 12.0, '0', '00.000000', '1e3', '-1', '+1', '1,2', '1.0000001', '1000000000000', '1 ', '',
        ]);
        self::assertSame('0.000001', $policy->storedValue(Targets::MINIMUM_ORDER_AMOUNT, '0.000001'));
        self::assertSame('999999999999.999999', $policy->storedValue(
            Targets::MINIMUM_ORDER_AMOUNT,
            '999999999999.999999'
        ));
        self::assertNull($policy->defaultValue(Targets::MINIMUM_ORDER_AMOUNT, null));
        self::assertNull($policy->defaultValue(Targets::FREE_SHIPPING, null));
    }

    public function testOnlyGuardedWebsiteChangesCanBeSources(): void
    {
        $policy = new Policy();
        foreach ([
            ['scope' => 'default/0'],
            ['scope' => 'stores/7'],
            ['scope' => 'websites/0'],
            ['scope' => 'websites/07'],
            ['event_type' => 'config.corrected'],
            ['event_type' => 'config.deleted'],
        ] as $change) {
            try {
                $policy->source(array_replace($this->event(), $change));
                self::fail('Only an ordinary website configuration change should be eligible.');
            } catch (LocalizedException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    private function rejectValues(Policy $policy, string $path, array $values): void
    {
        foreach ($values as $value) {
            try {
                $policy->storedValue($path, $value);
                self::fail('An unsupported stored value was accepted.');
            } catch (LocalizedException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    private function event(): array
    {
        return [
            'event_type' => 'config.created',
            'outcome' => 'success',
            'entity_type' => 'config',
            'entity_id' => Revision::PATH,
            'scope' => 'websites/7',
            'config_revision' => 9,
            'config_revision_epoch' => 3,
            'changes' => '{"value":{"before":null,"after":"0.00","before_exists":false,"after_exists":true}}',
        ];
    }
}
