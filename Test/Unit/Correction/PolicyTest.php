<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Correction;

use KramKit\AdminActivityLog\Model\Correction\Policy;
use KramKit\AdminActivityLog\Model\Correction\Revision;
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
        (new Policy())->source(array_replace($this->event(), ['entity_id' => 'carriers/freeshipping/active']));
    }

    public function testRejectsNullInAnExistingRow(): void
    {
        $this->expectException(LocalizedException::class);
        (new Policy())->source(array_replace($this->event(), [
            'changes' => '{"value":{"before":null,"after":"0.00","before_exists":true,"after_exists":true}}',
        ]));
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
