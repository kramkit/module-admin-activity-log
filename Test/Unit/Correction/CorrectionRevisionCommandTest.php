<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Correction;

use KramKit\AdminActivityLog\Console\Command\CorrectionRevisionCommand;
use KramKit\AdminActivityLog\Model\Correction\Revision;
use KramKit\AdminActivityLog\Model\Correction\Targets;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class CorrectionRevisionCommandTest extends TestCase
{
    public function testCommandRequiresConfirmationBeforeChangingATrigger(): void
    {
        $revision = $this->createMock(Revision::class);
        $revision->expects(self::never())->method('forPath');
        $tester = new CommandTester(new CorrectionRevisionCommand($revision));

        self::assertSame(Command::INVALID, $tester->execute(['operation' => 'install', '--target' => 'guest-checkout']));
        self::assertStringContainsString('require --confirm', $tester->getDisplay());
        self::assertSame(Command::INVALID, $tester->execute(['--target' => 'payment/checkmo/active']));
    }

    public function testStatusAndConfirmedChangesUseOnlyTheSelectedTarget(): void
    {
        $revision = $this->createMock(Revision::class);
        $revision->expects(self::exactly(3))->method('forPath')->with(Targets::GUEST_CHECKOUT)->willReturnSelf();
        $revision->expects(self::once())->method('contractStatus')->willReturn('installed');
        $revision->expects(self::exactly(2))->method('changeInstallation')->willReturnCallback(
            static fn (bool $install): string => $install ? 'installed' : 'missing'
        );
        $tester = new CommandTester(new CorrectionRevisionCommand($revision));

        self::assertSame(Command::SUCCESS, $tester->execute(['operation' => 'status', '--target' => 'guest-checkout']));
        self::assertStringContainsString(Targets::GUEST_CHECKOUT, $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->execute([
            'operation' => 'install', '--target' => 'guest-checkout', '--confirm' => true,
        ]));
        self::assertStringContainsString('Correction guard: installed', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->execute([
            'operation' => 'remove', '--target' => 'guest-checkout', '--confirm' => true,
        ]));
        self::assertStringContainsString('Correction guard: missing', $tester->getDisplay());
    }
}
