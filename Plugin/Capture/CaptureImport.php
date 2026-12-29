<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Capture;

use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\Capture\ImportState;
use KramKit\AdminActivityLog\Model\Capture\OperationJournal;
use KramKit\AdminActivityLog\Model\EventRecorder;
use Magento\ImportExport\Model\Import;
use Magento\ImportExport\Model\Import\AbstractSource;

class CaptureImport
{
    private \WeakMap $validationErrors;

    public function __construct(
        private readonly Context $context,
        private readonly ImportState $state,
        private readonly OperationJournal $operations,
        private readonly EventRecorder $recorder
    ) {
        $this->validationErrors = new \WeakMap();
    }

    public function aroundValidateSource(Import $subject, callable $proceed, AbstractSource $source): mixed
    {
        if (!$this->context->canCapture() || $subject->getEntity() !== 'catalog_product') {
            return $proceed($source);
        }
        return $this->operations->run('import_validation', function () use ($subject, $proceed, $source) {
            try {
                return $proceed($source);
            } finally {
                $this->recordRejectedRows($subject, true);
            }
        });
    }

    public function aroundImportSource(Import $subject, callable $proceed): mixed
    {
        if (!$this->context->canCapture() || $this->state->active()) {
            return $proceed();
        }

        return $this->operations->run(
            'import',
            fn () => $this->state->run(function () use ($subject, $proceed) {
                try {
                    return $proceed();
                } finally {
                    if ($this->state->isProductImport()) {
                        $this->recordRejectedRows($subject);
                    }
                }
            })
        );
    }

    private function recordRejectedRows(Import $subject, bool $validation = false): void
    {
        try {
            $rows = [];
            $errors = $subject->getErrorAggregator();
            foreach ($errors->getAllErrors() as $error) {
                $row = $error->getRowNumber();
                if ($row !== null && (int) $row >= 0 && $errors->isRowInvalid($row)) {
                    $rows[(int) $row] = true;
                }
            }
            $reported = $validation ? [] : ($this->validationErrors[$errors] ?? []);
            $this->validationErrors[$errors] = $rows;
            foreach (array_keys(array_diff_key($rows, $reported)) as $row) {
                $this->recorder->record(
                    'import.row_rejected',
                    'failure',
                    $this->context->actorId(),
                    $this->context->actorName(),
                    'import_row',
                    (string) $row
                );
            }
        } catch (\Throwable $error) {
            $this->recorder->reportFailure($error);
        }
    }
}
