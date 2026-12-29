<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Capture;

use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\Capture\OperationJournal;
use Magento\Cron\Observer\ProcessCronQueueObserver;
use Magento\Framework\Event\Observer;

class CaptureCron
{
    public function __construct(
        private readonly Context $context,
        private readonly OperationJournal $operations
    ) {
    }

    public function aroundExecute(ProcessCronQueueObserver $subject, callable $proceed, Observer $observer): mixed
    {
        $correlation = bin2hex(random_bytes(16));
        return $this->context->run(
            fn () => $this->operations->run('cron_cycle', static fn () => $proceed($observer), recordTerminal: false),
            'cron',
            $correlation,
            null,
            null
        );
    }
}
