<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Observer\Capture;

use KramKit\AdminActivityLog\Model\Capture\ChangeWriter;
use KramKit\AdminActivityLog\Model\Capture\ImportState;
use KramKit\AdminActivityLog\Model\Capture\ProductBatch;
use KramKit\AdminActivityLog\Model\EventRecorder;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class RecordImportBunch implements ObserverInterface
{
    public function __construct(
        private readonly ImportState $state,
        private readonly ProductBatch $products,
        private readonly ChangeWriter $writer,
        private readonly EventRecorder $recorder
    ) {
    }

    public function execute(Observer $observer): void
    {
        if (!$this->state->isProductImport()) {
            return;
        }
        $event = $observer->getEvent();
        $before = $this->state->takePending();
        if (isset($before['unavailable'])) {
            return;
        }
        try {
            $deletedIds = $event->getData('ids_to_delete');
            if (is_array($deletedIds)) {
                foreach ($deletedIds as $id) {
                    if (isset($before[(int) $id])) {
                        $this->writer->write('product', (string) (int) $id, $before[(int) $id], []);
                    }
                }
                return;
            }

            $after = $this->products->bySku($this->state->skus((array) $event->getData('bunch')));
            foreach ($after as $id => $stored) {
                $this->writer->write('product', (string) $id, $before[$id] ?? [], $stored);
            }
        } catch (\Throwable $error) {
            $this->recorder->reportFailure($error);
        }
    }
}
