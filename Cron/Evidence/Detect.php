<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Cron\Evidence;

use KramKit\AdminActivityLog\Model\Evidence\Detector;
use KramKit\AdminActivityLog\Model\Evidence\Notices;

class Detect
{
    private const MAX_BATCHES = 20;
    private const PRUNE_BATCHES = 40;
    private const PRUNE_BUDGET_NS = 1_000_000_000;
    private const BUDGET_NS = 2_000_000_000;

    public function __construct(
        private readonly Detector $detector,
        private readonly Notices $notices
    ) {
    }

    public function execute(): void
    {
        // Bound time between batches without interrupting an in-flight transaction.
        $deadline = hrtime(true) + self::BUDGET_NS;
        for ($batch = 0; $batch < self::MAX_BATCHES; ++$batch) {
            if (!$this->detector->execute() || hrtime(true) >= $deadline) {
                break;
            }
        }
        $this->notices->deliver();

        $deadline = hrtime(true) + self::PRUNE_BUDGET_NS;
        for ($batch = 0; $batch < self::PRUNE_BATCHES; ++$batch) {
            if (!$this->detector->prune() || hrtime(true) >= $deadline) {
                break;
            }
        }
    }
}
