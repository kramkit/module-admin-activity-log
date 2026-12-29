<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Cron\Evidence;

use KramKit\AdminActivityLog\Model\Evidence\Forwarder;

class Forward
{
    public function __construct(private readonly Forwarder $forwarder)
    {
    }

    public function execute(): void
    {
        $this->forwarder->deliver();
    }
}
