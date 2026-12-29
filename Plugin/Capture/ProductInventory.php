<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Capture;

use KramKit\AdminActivityLog\Model\Capture\ChangeWriter;
use KramKit\AdminActivityLog\Model\Capture\StockIdentity;
use KramKit\AdminActivityLog\Model\StoredValues;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\CatalogInventory\Model\ResourceModel\Stock\Item as StockResource;
use Magento\CatalogInventory\Model\Stock\Item;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Model\AbstractModel;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryCatalog\Model\UpdateSourceItemBasedOnLegacyStockItem;

/** Share locked reads only for a single unchanged default-source sync inside a product transaction. */
class ProductInventory
{
    private ?Product $owner = null;
    private ?string $sku = null;
    private array $before = [];
    private ?SourceItemInterface $item = null;
    private bool $sync = false;
    private ?\Closure $pending = null;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoredValues $values,
        private readonly ChangeWriter $writer,
        private readonly StockIdentity $identity
    ) {
    }

    public function aroundSave(
        ProductResource|StockResource $subject,
        callable $proceed,
        AbstractModel $object
    ): mixed {
        if ($subject instanceof StockResource) {
            // InventoryCatalog resolves SKU and type before it decides to synchronize the source.
            if ($this->sku === null || !$object instanceof Item || $this->sync || $this->pending
                || (int) $object->getProductId() !== (int) $this->owner->getId()
                || $this->owner->getSku() !== $this->sku
                || $subject->getConnection() !== $this->resource->getConnection()
            ) {
                return $proceed($object);
            }
            return $this->identity->during(
                (int) $object->getProductId(),
                $this->sku,
                static fn () => $proceed($object)
            );
        }

        // A nested save ends any opportunity to reuse the outer snapshot.
        $this->interrupt();
        $this->owner = $object instanceof Product && $object->getId()
            && $subject->getConnection() === $this->resource->getConnection() ? $object : null;
        try {
            return $proceed($object);
        } finally {
            $this->clear();
        }
    }

    public function snapshot(Product $product, bool $starting): array
    {
        $id = (int) $product->getId();
        if ($this->owner !== $product || $this->resource->getConnection()->getTransactionLevel() < 1) {
            return $this->values->product($id, true);
        }
        if ($starting) {
            $sku = (string) $product->getSku();
            $values = $this->values->product($id, true);
            if ($sku !== '' && ($values['default/0']['sku'] ?? null) === $sku) {
                $this->sku = $sku;
            }
            return $values;
        }

        $values = $this->values->product($id, true, $this->pending ? $this->sku : null, $stock);
        if ($this->pending) {
            $this->finish($stock);
        }
        $this->clear();
        return $values;
    }

    /** Allow reuse only during Magento's own legacy stock synchronization, after the legacy lock. */
    public function aroundExecute(
        UpdateSourceItemBasedOnLegacyStockItem $subject,
        callable $proceed,
        Item $legacyStockItem
    ): mixed {
        if ($this->sku === null || $this->sync || $this->pending
            || (int) $legacyStockItem->getProductId() !== (int) $this->owner->getId()
        ) {
            $this->interrupt();
            return $proceed($legacyStockItem);
        }

        $this->sync = true;
        try {
            return $proceed($legacyStockItem);
        } finally {
            $this->sync = false;
            $this->item = null;
            if (!$this->pending) {
                $this->before = [];
            }
        }
    }

    /** Only the locked, existing product may share the native attribute-set lookup. */
    public function activeAttributeSet(): ?int
    {
        if ($this->sku === null || $this->sync || $this->pending || $this->owner?->getSku() !== $this->sku) {
            return null;
        }
        return (int) $this->owner->getAttributeSetId() ?: null;
    }

    /** Only the exact object currently being audited can share auxiliary product reads. */
    public function tracks(Product $product): bool
    {
        return $this->owner === $product && $this->sku !== null && !$this->sync && !$this->pending
            && $product->getSku() === $this->sku;
    }

    public function lookupSku(): ?string
    {
        return $this->sync && !$this->pending && !$this->before ? $this->sku : null;
    }

    public function observed(SourceItemInterface $item, array $row): void
    {
        if ($this->lookupSku() === null || $row['sku'] !== $this->sku || $row['source_code'] !== 'default') {
            return;
        }
        $this->item = $item;
        $this->before[(int) $row['source_item_id']]['source/default'] = [
            'sku' => $row['sku'], 'quantity' => (string) $row['quantity'], 'status' => (string) $row['status'],
        ];
    }

    public function pair(?SourceItemInterface $item, \Closure $read): bool
    {
        if ($this->sku === null) {
            return false;
        }
        $row = reset($this->before)['source/default'] ?? null;
        if (!$this->sync || $this->pending || !$row || !$item || $item !== $this->item
            || $item->getSourceCode() !== 'default'
            || $item->getSku() !== $this->sku || $row['sku'] !== $this->sku
            || (float) $row['quantity'] !== $item->getQuantity() || (int) $row['status'] !== $item->getStatus()
            || $this->resource->getConnection()->getTransactionLevel() < 1
        ) {
            $this->interrupt();
            return false;
        }

        // The native write still executes. Its persisted result is checked even for an apparent no-op.
        $this->pending = $read;
        return true;
    }

    public function failed(): void
    {
        $this->clear();
    }

    public function interrupt(): void
    {
        try {
            if ($this->pending) {
                $this->finish(($this->pending)());
            }
        } finally {
            $this->clear();
        }
    }

    private function finish(array $after): void
    {
        if ($this->before === $after) {
            return;
        }
        foreach ($this->before + $after as $id => $row) {
            $this->writer->write('source_item', (string) $id, $this->before[$id] ?? [], $after[$id] ?? []);
        }
    }

    private function clear(): void
    {
        $this->sync = false;
        $this->item = null;
        $this->owner = null;
        $this->sku = null;
        $this->before = [];
        $this->pending = null;
    }
}
