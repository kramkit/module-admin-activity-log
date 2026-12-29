<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit;

use KramKit\AdminActivityLog\Console\Command\ActivityHealthCommand;
use KramKit\AdminActivityLog\Model\Evidence\Forwarder;
use KramKit\AdminActivityLog\Model\Health;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use PHPUnit\Framework\TestCase;

class HealthCommandTest extends TestCase
{
    public function testChecksBothBacklogsAndPreviousForwardingEvenWhileDisabled(): void
    {
        $health = $this->createMock(Health::class);
        $health->expects(self::once())->method('snapshot')->with(false)->willReturn([
            'detection' => true, 'forwarding' => false, 'pending_delivery' => 1, 'pending_detection' => 7,
            'workers' => [[
                'worker' => 'forwarding', 'status' => 'integrity_error',
                'delivered_sequence' => '42', 'verified_sequence' => '39',
            ]],
        ]);
        $tester = new CommandTester(new ActivityHealthCommand($health, $this->createStub(Forwarder::class)));
        self::assertSame(Command::FAILURE, $tester->execute(['--require-drained' => true]));
        self::assertSame([
            'pending_delivery', 'pending_detection', 'detection_not_initialized',
            'forwarding_not_ready', 'verification_incomplete',
        ], json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['drain_blockers']);
    }

    public function testOnlyExplicitStandaloneDeliveryCanRunTheWorker(): void
    {
        $health = $this->createMock(Health::class);
        $health->expects(self::once())->method('snapshot')->with(false)->willReturn([
            'detection' => false, 'forwarding' => false, 'pending_delivery' => 0, 'pending_detection' => 0,
            'workers' => [[
                'worker' => 'forwarding', 'status' => 'ready',
                'delivered_sequence' => '12', 'verified_sequence' => '12',
            ]],
        ]);
        $worker = $this->createMock(Forwarder::class);
        $worker->expects(self::once())->method('drain');
        $tester = new CommandTester(new ActivityHealthCommand($health, $worker));
        foreach (['--apply', '--self-test', '--require-drained'] as $conflict) {
            self::assertSame(Command::INVALID, $tester->execute(['--drain-delivery' => true, $conflict => true]));
        }
        self::assertSame(Command::INVALID, $tester->execute(['--drain-delivery' => true, '--max-pending-age' => '0']));
        self::assertSame(Command::SUCCESS, $tester->execute(['--drain-delivery' => true]));
    }

    public function testCheckNeverAppliesRetention(): void
    {
        $health = $this->createMock(Health::class);
        $health->expects(self::never())->method('snapshot');
        $health->expects(self::never())->method('selfTest');
        $tester = new CommandTester(new ActivityHealthCommand($health, $this->createStub(Forwarder::class)));
        self::assertSame(Command::INVALID, $tester->execute([
            '--require-drained' => true, '--apply' => true, '--self-test' => true,
        ]));
    }

    public function testCombinedCheckIsOneJsonDocumentAndRetainsTheSelfTestResult(): void
    {
        foreach ([true, false] as $passed) {
            $health = $this->createMock(Health::class);
            $health->expects(self::once())->method('selfTest')->willReturn($passed);
            $health->expects(self::once())->method('snapshot')->with(false)->willReturn([
                'detection' => false, 'forwarding' => true, 'pending_delivery' => 0, 'pending_detection' => 0,
                'workers' => [[
                    'worker' => 'forwarding', 'status' => 'ready',
                    'delivered_sequence' => '42', 'verified_sequence' => '42',
                ]],
            ]);
            $tester = new CommandTester(new ActivityHealthCommand($health, $this->createStub(Forwarder::class)));
            self::assertSame($passed ? Command::SUCCESS : Command::FAILURE, $tester->execute([
                '--require-drained' => true, '--self-test' => true,
            ]));
            $report = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($passed, $report['self_test']);
            self::assertSame([], $report['drain_blockers']);
        }
    }

    public function testAgeLimitNeverRunsWriteOptionsAndRejectsInvalidInput(): void
    {
        $health = $this->createMock(Health::class);
        $health->expects(self::never())->method('snapshot');
        $health->expects(self::never())->method('selfTest');
        $forwarder = $this->createMock(Forwarder::class);
        $forwarder->expects(self::never())->method('drain');
        $tester = new CommandTester(new ActivityHealthCommand($health, $forwarder));
        foreach (['-1', '1.5', '1e3', ' 7', '', PHP_INT_MAX . '0'] as $invalid) {
            self::assertSame(Command::INVALID, $tester->execute(['--max-pending-age' => $invalid]));
        }
        foreach (['--apply', '--self-test'] as $conflict) {
            self::assertSame(Command::INVALID, $tester->execute(['--max-pending-age' => '0', $conflict => true]));
        }
    }

    public function testQueueAgesAtTheLimitPassAndDrainCheckRemainsIndependent(): void
    {
        $health = $this->createMock(Health::class);
        $health->expects(self::exactly(4))->method('snapshot')->with(false)->willReturn([
            'detection' => true,
            'forwarding' => false,
            'pending_delivery' => 1,
            'oldest_pending_delivery_age_seconds' => 120,
            'pending_detection' => 1,
            'oldest_pending_detection_age_seconds' => 0,
            'workers' => [['worker' => 'detection', 'status' => 'ready']],
            'worker_heartbeats' => [
                'detection' => ['status' => 'current'],
                'forwarding' => ['status' => 'disabled'],
                'verification' => ['status' => 'disabled'],
            ],
        ]);
        $health->expects(self::never())->method('selfTest');
        $tester = new CommandTester(new ActivityHealthCommand($health, $this->createStub(Forwarder::class)));
        self::assertSame(Command::SUCCESS, $tester->execute(['--max-pending-age' => '120']));
        $report = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(120, $report['max_pending_age_seconds']);
        self::assertSame([], $report['pending_age_blockers']);

        self::assertSame(Command::FAILURE, $tester->execute(['--max-pending-age' => '0']));
        $report = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $report['max_pending_age_seconds']);
        self::assertSame(['pending_delivery_age_exceeded'], $report['pending_age_blockers']);

        self::assertSame(Command::FAILURE, $tester->execute([
            '--max-pending-age' => '120', '--require-drained' => true,
        ]));
        $report = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], $report['pending_age_blockers']);
        self::assertSame(['pending_delivery', 'pending_detection'], $report['drain_blockers']);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $report = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('pending_age_blockers', $report);
    }

    public function testAgeCheckSurfacesMissingAndStalledWorkersAndIntegrityErrors(): void
    {
        $health = $this->createStub(Health::class);
        $health->method('snapshot')->willReturn([
            'detection' => true,
            'forwarding' => true,
            'pending_delivery' => 4,
            'oldest_pending_delivery_age_seconds' => null,
            'pending_detection' => 0,
            'oldest_pending_detection_age_seconds' => null,
            'workers' => [['worker' => 'forwarding', 'status' => 'integrity_error']],
            'worker_heartbeats' => [
                'detection' => ['status' => 'missing'],
                'forwarding' => ['status' => 'current'],
                'verification' => ['status' => 'stalled'],
            ],
        ]);
        $tester = new CommandTester(new ActivityHealthCommand($health, $this->createStub(Forwarder::class)));
        self::assertSame(Command::FAILURE, $tester->execute(['--max-pending-age' => '120']));
        self::assertSame([
            'pending_delivery_age_unavailable', 'detection_heartbeat_missing', 'verification_heartbeat_stalled',
            'detection_not_initialized', 'forwarding_integrity_error',
        ], json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['pending_age_blockers']);
    }

    public function testEarlierIntegrityErrorFailsAgeCheckAfterForwardingIsDisabled(): void
    {
        $health = $this->createStub(Health::class);
        $health->method('snapshot')->willReturn([
            'detection' => false,
            'forwarding' => false,
            'pending_delivery' => 0,
            'pending_detection' => 0,
            'workers' => [['worker' => 'forwarding', 'status' => 'integrity_error']],
            'worker_heartbeats' => [
                'detection' => ['status' => 'disabled'],
                'forwarding' => ['status' => 'disabled'],
                'verification' => ['status' => 'disabled'],
            ],
        ]);
        $tester = new CommandTester(new ActivityHealthCommand($health, $this->createStub(Forwarder::class)));
        self::assertSame(Command::FAILURE, $tester->execute(['--max-pending-age' => (string) PHP_INT_MAX]));
        $report = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['forwarding_integrity_error'], $report['pending_age_blockers']);
    }
}
