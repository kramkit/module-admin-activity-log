<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Evidence;

use KramKit\AdminActivityLog\Cron\Evidence\Detect;
use KramKit\AdminActivityLog\Model\Evidence\Detector;
use KramKit\AdminActivityLog\Model\Evidence\Notices;
use PHPUnit\Framework\TestCase;

class DetectCronTest extends TestCase
{
    public function testDrainStopsWhenCaughtUpAndDeliversOnce(): void
    {
        $detector = $this->createMock(Detector::class);
        $detector->expects(self::exactly(3))->method('execute')->willReturn(true, true, false);
        $detector->expects(self::exactly(3))->method('prune')->willReturn(true, true, false);
        $notices = $this->createMock(Notices::class);
        $notices->expects(self::once())->method('deliver');
        (new Detect($detector, $notices))->execute();
    }

    public function testUninterruptedBacklogStillYieldsToOtherScheduledJobs(): void
    {
        $detector = $this->createMock(Detector::class);
        $detector->expects(self::exactly(20))->method('execute')->willReturn(true);
        $detector->expects(self::exactly(40))->method('prune')->willReturn(true);
        $notices = $this->createMock(Notices::class);
        $notices->expects(self::once())->method('deliver');
        (new Detect($detector, $notices))->execute();
    }
}
