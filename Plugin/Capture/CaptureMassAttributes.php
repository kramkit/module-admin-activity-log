<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Capture;

use KramKit\AdminActivityLog\Model\Capture\AtomicCapture;
use KramKit\AdminActivityLog\Model\Capture\ChangeWriter;
use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\Capture\OperationJournal;
use KramKit\AdminActivityLog\Model\Capture\ProductBatch;
use Magento\Catalog\Model\ResourceModel\Product\Action;
use Magento\Framework\App\ResourceConnection;

class CaptureMassAttributes
{
    public function __construct(
        private readonly Context $context,
        private readonly AtomicCapture $atomic,
        private readonly ProductBatch $products,
        private readonly ChangeWriter $writer,
        private readonly ResourceConnection $resource,
        private readonly OperationJournal $operations
    ) {
    }

    public function aroundUpdateAttributes(
        Action $subject,
        callable $proceed,
        $entityIds,
        $attrData,
        $storeId
    ): mixed {
        $operation = static fn () => $proceed($entityIds, $attrData, $storeId);
        if (!is_array($entityIds) || !is_array($attrData) || $entityIds === []
            || !array_intersect(ProductBatch::FIELDS, array_keys($attrData))
            || !$this->context->canCapture() || $subject->getConnection() !== $this->resource->getConnection()
        ) {
            return $operation();
        }

        return $this->operations->run('mass_attributes', function () use ($subject, $entityIds, $operation) {
            return $this->atomic->execute(
                $subject->getConnection(),
                fn () => $this->products->byId($entityIds, true),
                $operation,
                $this->writer->writeProducts(...)
            );
        });
    }
}
