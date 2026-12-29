<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Capture;

use KramKit\AdminActivityLog\Model\Capture\ImportState;
use KramKit\AdminActivityLog\Model\Capture\ProductBatch;
use KramKit\AdminActivityLog\Model\EventRecorder;
use Magento\ImportExport\Model\ResourceModel\Import\Data;

class CaptureImportBunch
{
    public function __construct(
        private readonly ImportState $state,
        private readonly ProductBatch $products,
        private readonly EventRecorder $recorder
    ) {
    }

    public function afterGetEntityTypeCode(Data $subject, mixed $result): mixed
    {
        if (is_string($result)) {
            $this->state->setEntity($result);
        }
        return $result;
    }

    public function afterGetNextUniqueBunch(Data $subject, mixed $result): mixed
    {
        if ($this->state->isProductImport()) {
            $this->state->takePending();
            try {
                if (is_array($result) && $result !== []) {
                    $this->state->setPending($this->products->bySku($this->state->skus($result)));
                }
            } catch (\Throwable $error) {
                $this->recorder->reportFailure($error);
                $this->state->setPending(['unavailable' => true]);
            }
        }
        return $result;
    }
}
