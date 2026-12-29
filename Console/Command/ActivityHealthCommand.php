<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Console\Command;

use KramKit\AdminActivityLog\Model\Evidence\Forwarder;
use KramKit\AdminActivityLog\Model\Evidence\SinkException;
use KramKit\AdminActivityLog\Model\Health;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ActivityHealthCommand extends Command
{
    public function __construct(
        private readonly Health $health,
        private readonly Forwarder $forwarder
    ) {
        parent::__construct('kramkit:activity:health');
    }

    protected function configure(): void
    {
        $this->setDescription('Show queue ages, cron heartbeats, capture diagnostics and retention (UTC).')
            ->addOption('self-test', null, InputOption::VALUE_NONE, 'Test a journal insert, read and rollback.')
            ->addOption('require-drained', null, InputOption::VALUE_NONE, 'Require empty queues and verified receipts.')
            ->addOption(
                'max-pending-age',
                null,
                InputOption::VALUE_REQUIRED,
                'Require queue ages within this limit in seconds and healthy enabled workers.'
            )
            ->addOption(
                'drain-delivery',
                null,
                InputOption::VALUE_NONE,
                'Send queued evidence to the configured sink and verify receipts, even when forwarding is off.'
            )
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Expire addresses and apply enabled retention once.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $check = $input->getOption('require-drained');
        $apply = $input->getOption('apply');
        $drain = $input->getOption('drain-delivery');
        $selfTest = $input->getOption('self-test');
        $ageOption = $input->getOption('max-pending-age');
        $maxAge = null;
        if ($ageOption !== null) {
            $ageOption = (string) $ageOption;
            if (!preg_match('/^[0-9]+\z/', $ageOption)
                || ($maxAge = filter_var(ltrim($ageOption, '0') ?: '0', FILTER_VALIDATE_INT)) === false
            ) {
                $output->writeln('Use a nonnegative whole number of seconds for --max-pending-age.');
                return Command::INVALID;
            }
        }
        if ($drain && ($apply || $check || $selfTest || $maxAge !== null)) {
            $output->writeln('Run --drain-delivery separately from other health options.');
            return Command::INVALID;
        }
        if ($check && $apply) {
            $output->writeln('Use --require-drained separately from --apply.');
            return Command::INVALID;
        }
        if ($maxAge !== null && ($apply || $selfTest)) {
            $output->writeln('Use --max-pending-age separately from --apply and --self-test.');
            return Command::INVALID;
        }
        if ($drain) {
            $this->forwarder->drain();
        }
        $test = !$selfTest || $this->health->selfTest();
        $report = $this->health->snapshot($test && $apply);
        if ($check || $drain) {
            $report['drain_blockers'] = $this->blockers($report);
            if ($selfTest) {
                $report['self_test'] = $test;
            }
        } elseif ($selfTest) {
            $output->writeln($test ? 'Self-test passed.' : 'Self-test failed.');
        }
        if ($maxAge !== null) {
            $report['max_pending_age_seconds'] = $maxAge;
            $report['pending_age_blockers'] = $this->pendingAgeBlockers($report, $maxAge);
        }
        $output->writeln(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        return $test && empty($report['drain_blockers']) && empty($report['pending_age_blockers'])
            ? Command::SUCCESS : Command::FAILURE;
    }

    private function pendingAgeBlockers(array $report, int $maxAge): array
    {
        $blockers = [];
        foreach (['delivery', 'detection'] as $queue) {
            if ($report['pending_' . $queue] > 0) {
                $age = $report['oldest_pending_' . $queue . '_age_seconds'];
                if ($age === null) {
                    $blockers[] = 'pending_' . $queue . '_age_unavailable';
                } elseif ($age > $maxAge) {
                    $blockers[] = 'pending_' . $queue . '_age_exceeded';
                }
            }
        }
        foreach ($report['worker_heartbeats'] as $name => $heartbeat) {
            if (!in_array($heartbeat['status'], ['current', 'disabled'], true)) {
                $blockers[] = $name . '_heartbeat_' . $heartbeat['status'];
            }
        }
        $workers = array_column($report['workers'], null, 'worker');
        foreach (['detection', 'forwarding'] as $name) {
            $status = $workers[$name]['status'] ?? null;
            if ($status === SinkException::INTEGRITY_ERROR) {
                $blockers[] = $name . '_integrity_error';
            } elseif ($report[$name] && $status !== 'ready') {
                $blockers[] = isset($workers[$name]) ? $name . '_not_ready' : $name . '_not_initialized';
            }
        }
        return $blockers;
    }

    /** A worker can be disabled while earlier deliveries still need acknowledgement or verification. */
    private function blockers(array $report): array
    {
        $blockers = [];
        foreach (['pending_delivery', 'pending_detection'] as $key) {
            if ($report[$key] > 0) {
                $blockers[] = $key;
            }
        }
        $workers = array_column($report['workers'], null, 'worker');
        foreach (['detection', 'forwarding'] as $name) {
            if (!isset($workers[$name])) {
                if ($report[$name]) {
                    $blockers[] = $name . '_not_initialized';
                }
                continue;
            }
            $worker = $workers[$name];
            if ($worker['status'] !== 'ready') {
                $blockers[] = $name . '_not_ready';
            }
            if ($name === 'forwarding'
                && (int) $worker['verified_sequence'] !== (int) $worker['delivered_sequence']
            ) {
                $blockers[] = 'verification_incomplete';
            }
        }
        return $blockers;
    }
}
