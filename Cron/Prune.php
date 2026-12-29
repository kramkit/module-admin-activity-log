<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Cron;

use KramKit\AdminActivityLog\Model\Diagnostics;
use KramKit\AdminActivityLog\Model\Retention;

class Prune
{
    public function __construct(
        private readonly Retention $retention,
        private readonly Diagnostics $diagnostics
    ) {
    }

    public function execute(): void
    {
        try {
            $this->retention->prune();
        } catch (\Throwable $error) {
            $this->diagnostics->increment('retention_failure');
            throw $error;
        }
    }
}
