<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Cron\Evidence;

use KramKit\AdminActivityLog\Model\Evidence\Forwarder;

class Verify
{
    public function __construct(private readonly Forwarder $forwarder)
    {
    }

    public function execute(): void
    {
        $this->forwarder->verify();
    }
}
