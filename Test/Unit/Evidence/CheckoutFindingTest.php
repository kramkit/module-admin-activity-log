<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Evidence;

use KramKit\AdminActivityLog\Block\Adminhtml\Finding\Summary;
use KramKit\AdminActivityLog\Model\Evidence\Intake;
use KramKit\AdminActivityLog\Model\Evidence\Policy;
use KramKit\AdminActivityLog\Model\Evidence\RedactedEvent;
use KramKit\AdminActivityLog\Model\Evidence\Rules;
use KramKit\AdminActivityLog\Model\FieldChanges;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CheckoutFindingTest extends TestCase
{
    #[DataProvider('checkoutSettings')]
    public function testEachSettingGetsItsOwnMarkerAndReview(string $path, string $scope, string $setting): void
    {
        $rules = new Rules();
        $case = (new \ReflectionClass(Summary::class))->newInstanceWithoutConstructor();
        $policy = $this->createStub(Policy::class);
        $policy->method('detect')->willReturn(true);
        $intake = new Intake($policy, $rules, new RedactedEvent());
        $changes = new FieldChanges();

        $bucket = $scope . ':' . $path;
        self::assertLessThanOrEqual(64, strlen($bucket));
        self::assertSame([
            'detection_pending' => 1,
            'pending_rule' => Rules::CHECKOUT,
            'pending_bucket' => $bucket,
        ], $intake->detection([
            'event_type' => 'config.created',
            'outcome' => 'success',
            'entity_type' => 'config',
            'entity_id' => $path,
            'scope' => $scope,
            'changes' => $changes->compare([], ['value' => '0']),
        ]));
        $review = $case->checkoutReview(['rule_code' => Rules::CHECKOUT, 'bucket' => $bucket]);
        self::assertNotNull($review);
        self::assertSame($scope, $review['scope']);
        self::assertStringContainsString($setting, (string) $review['storefront']);
        self::assertStringContainsString('inherit', (string) $review['inheritance']);
    }

    public static function checkoutSettings(): array
    {
        return [
            ['checkout/options/guest_checkout', 'stores/42', 'Allow Guest Checkout'],
            ['carriers/flatrate/active', 'websites/2', 'Flat Rate availability'],
            ['carriers/flatrate/price', 'websites/2', 'Flat Rate price'],
            ['carriers/freeshipping/active', 'default/0', 'Free Shipping availability'],
            ['carriers/freeshipping/free_shipping_subtotal', 'websites/4294967295', 'Free Shipping minimum order amount'],
            ['payment/checkmo/active', 'default/0', 'Check / Money Order'],
            ['payment/banktransfer/active', 'websites/2', 'Bank Transfer Payment'],
            ['payment/cashondelivery/active', 'websites/2', 'Cash On Delivery Payment'],
            ['sales/minimum_order/active', 'websites/2', 'Minimum Order Amount validation'],
            ['sales/minimum_order/amount', 'default/0', 'Minimum Order Amount'],
        ];
    }

    public function testUpdatesRemovalsAndApprovedCorrectionsRetainExactScope(): void
    {
        $rules = new Rules();
        $changes = new FieldChanges();
        $path = 'checkout/options/guest_checkout';
        $update = $changes->compare(['value' => '0'], ['value' => '1']);
        $removal = $changes->compare(['value' => '0'], []);
        foreach (['default/0', 'websites/42', 'stores/42'] as $scope) {
            $event = ['outcome' => 'success', 'entity_type' => 'config', 'entity_id' => $path, 'scope' => $scope];
            $expected = [Rules::CHECKOUT, $scope . ':' . $path];
            self::assertSame($expected, $rules->signal($event + [
                'event_type' => 'config.updated', 'changes' => $update,
            ]));
            self::assertSame($expected, $rules->signal($event + [
                'event_type' => 'config.deleted', 'changes' => json_encode($removal, JSON_THROW_ON_ERROR),
            ]));
        }
        self::assertSame([Rules::CHECKOUT, 'websites/42:' . $path], $rules->signal([
            'event_type' => 'config.corrected', 'outcome' => 'success', 'entity_type' => 'config',
            'entity_id' => $path, 'scope' => 'websites/42', 'changes' => $removal, 'parent_event_id' => 71,
        ]));
        self::assertSame(1, $rules->threshold(Rules::CHECKOUT));
        self::assertSame(0, $rules->windowSeconds(Rules::CHECKOUT));
    }

    public function testIgnoresUnchangedFailedAndUnrelatedEvents(): void
    {
        $rules = new Rules();
        $event = [
            'event_type' => 'config.updated', 'outcome' => 'success', 'entity_type' => 'config',
            'entity_id' => 'checkout/options/guest_checkout', 'scope' => 'stores/42',
            'changes' => (new FieldChanges())->compare(['value' => '0'], ['value' => '1']),
        ];
        foreach ([
            ['outcome' => 'failure'],
            ['outcome' => 'rolled_back'],
            ['event_type' => 'config.deleted'],
            ['event_type' => 'correction.rejected'],
            ['entity_id' => 'checkout/options/enable_agreements'],
            ['entity_type' => 'product'],
            ['scope' => 'stores/0'],
            ['scope' => null],
            ['changes' => []],
            ['changes' => ['value' => [
                'before_exists' => true, 'after_exists' => true, 'before' => '0', 'after' => '0',
            ]]],
        ] as $replacement) {
            self::assertNull($rules->signal($replacement + $event));
        }
    }
}
