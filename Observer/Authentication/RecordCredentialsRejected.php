<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Observer\Authentication;

use KramKit\AdminActivityLog\Model\EventRecorder;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class RecordCredentialsRejected implements ObserverInterface
{
    public function __construct(private readonly EventRecorder $recorder)
    {
    }

    public function execute(Observer $observer): void
    {
        $this->recorder->record('auth.credentials_rejected', 'failure');
    }
}
