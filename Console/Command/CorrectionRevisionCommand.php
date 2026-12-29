<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Console\Command;

use KramKit\AdminActivityLog\Model\Correction\Revision;
use KramKit\AdminActivityLog\Model\Correction\Targets;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class CorrectionRevisionCommand extends Command
{
    public function __construct(private readonly Revision $revision)
    {
        parent::__construct('kramkit:activity:correction-guard');
    }

    protected function configure(): void
    {
        $this->setDescription('Inspect or manage the database guard for reviewed website configuration corrections.')
            ->addArgument('operation', InputArgument::OPTIONAL, 'status, install or remove', 'status')
            ->addOption(
                'target',
                null,
                InputOption::VALUE_REQUIRED,
                'Available targets: ' . implode(', ', array_column(Targets::all(), 'command')),
                'flat-rate'
            )
            ->addOption('confirm', null, InputOption::VALUE_NONE, 'Confirm the requested trigger change.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $operation = $input->getArgument('operation');
        if (!in_array($operation, ['status', 'install', 'remove'], true)) {
            $output->writeln('<error>Choose status, install or remove.</error>');
            return self::INVALID;
        }
        if ($operation !== 'status' && !$input->getOption('confirm')) {
            $output->writeln('<error>Trigger changes require --confirm.</error>');
            return self::INVALID;
        }

        $targets = array_map(static fn (array $setting): string => $setting['command'], Targets::all());
        $path = array_search($input->getOption('target'), $targets, true);
        if ($path === false) {
            $output->writeln('<error>Choose a target from --help.</error>');
            return self::INVALID;
        }
        try {
            $guard = $this->revision->forPath($path);
            $status = $operation === 'status'
                ? $guard->contractStatus()
                : $guard->changeInstallation($operation === 'install');
        } catch (LocalizedException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');
            return self::FAILURE;
        } catch (\Throwable) {
            $output->writeln('<error>The database guard could not be verified or changed.</error>');
            return self::FAILURE;
        }

        $output->writeln('Configuration path: ' . $path);
        $output->writeln('Correction guard: ' . $status);
        $desired = $operation === 'remove' ? 'missing' : 'installed';

        return $status === $desired ? self::SUCCESS : self::FAILURE;
    }
}
