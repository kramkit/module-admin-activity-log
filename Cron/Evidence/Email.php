<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Cron\Evidence;

use KramKit\AdminActivityLog\Model\Evidence\EmailNotices;

class Email
{
    public function __construct(private readonly EmailNotices $notices)
    {
    }

    public function execute(): void
    {
        $this->notices->deliver();
    }
}
