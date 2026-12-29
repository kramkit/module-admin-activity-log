<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Capture;

use KramKit\AdminActivityLog\Model\Capture\AtomicCapture;
use KramKit\AdminActivityLog\Model\Capture\ChangeWriter;
use KramKit\AdminActivityLog\Model\Capture\Context;
use Magento\Framework\App\ResourceConnection;
use Magento\Inventory\Model\ResourceModel\SourceItem\DeleteMultiple;
use Magento\Inventory\Model\ResourceModel\SourceItem\SaveMultiple;
use Magento\InventoryApi\Api\Data\SourceItemInterface;

class CaptureSourceItems
{
    public function __construct(
        private readonly Context $context,
        private readonly ResourceConnection $resource,
        private readonly AtomicCapture $atomic,
        private readonly ProductInventory $inventory,
        private readonly ChangeWriter $writer
    ) {
    }

    public function aroundExecute(SaveMultiple|DeleteMultiple $subject, callable $proceed, array $sourceItems): mixed
    {
        if (!$this->context->canCapture() || $sourceItems === []) {
            $this->inventory->interrupt();
            return $proceed($sourceItems);
        }

        // Avoid partitioning the most frequent native product synchronization. Capture the original
        // SKU now, so a later plugin changing the DTO cannot redirect a pending fallback read.
        $item = $subject instanceof SaveMultiple && count($sourceItems) === 1 ? reset($sourceItems) : null;
        if ($item instanceof SourceItemInterface) {
            $sku = $item->getSku();
            if ($this->inventory->pair($item, fn () => $this->read([['default' => [$sku]]]))) {
                try {
                    return $proceed($sourceItems);
                } catch (\Throwable $error) {
                    $this->inventory->failed();
                    throw $error;
                }
            }
        } else {
            $this->inventory->interrupt();
        }

        $sources = [];
        foreach ($sourceItems as $item) {
            if (!$item instanceof SourceItemInterface) {
                continue;
            }
            $source = $item->getSourceCode();
            $sku = $item->getSku();
            if (is_string($source) && preg_match('/^[a-zA-Z0-9_-]{1,255}$/D', $source)
                && is_string($sku) && $sku !== ''
            ) {
                $sources[$source][] = $sku;
            }
        }
        if ($sources === []) {
            return $proceed($sourceItems);
        }
        $batches = $this->batches($sources);
        return $this->atomic->execute(
            $this->resource->getConnection(),
            fn () => $this->read($batches),
            fn () => $proceed($sourceItems),
            function (array $before, array $after): void {
                foreach ($before + $after as $id => $value) {
                    $this->writer->write('source_item', (string) $id, $before[$id] ?? [], $after[$id] ?? []);
                }
            }
        );
    }

    /** Prepare each source/SKU pair once and reuse the same partition for both locked reads. */
    private function batches(array $sources): array
    {
        ksort($sources, SORT_STRING);
        $batches = [];
        $count = 0;
        foreach ($sources as $source => $skus) {
            $skus = array_unique($skus);
            sort($skus, SORT_STRING);
            foreach ($skus as $sku) {
                $batches[intdiv($count++, 500)][$source][] = $sku;
            }
        }
        return $batches;
    }

    private function read(array $batches): array
    {
        $db = $this->resource->getConnection();
        $table = $db->quoteIdentifier($this->resource->getTableName('inventory_source_item'));
        $values = [];
        foreach ($batches as $groups) {
            // Independent IN lists would lock unrelated inventory.
            $conditions = $bind = [];
            foreach ($groups as $source => $skus) {
                $list = implode(',', array_fill(0, count($skus), '?'));
                $conditions[] = "(source_code = ? AND sku IN ({$list}))";
                $bind[] = (string) $source;
                array_push($bind, ...$skus);
            }
            $query = "SELECT source_item_id, source_code, sku, quantity, status FROM {$table} WHERE "
                . implode(' OR ', $conditions) . ' ORDER BY source_code, sku FOR UPDATE';
            foreach ($db->fetchAll($query, $bind) as $row) {
                $values[(int) $row['source_item_id']]['source/' . $row['source_code']] = [
                    'sku' => $row['sku'],
                    'quantity' => (string) $row['quantity'],
                    'status' => (string) $row['status'],
                ];
            }
        }
        return $values;
    }
}
