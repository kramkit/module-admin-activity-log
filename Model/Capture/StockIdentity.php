<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Capture;

use Magento\Catalog\Model\ResourceModel\GetProductTypeById;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Interception\DefinitionInterface;
use Magento\Framework\Interception\PluginListInterface;
use Magento\InventoryCatalog\Model\Cache\ProductIdsBySkusStorage;
use Magento\InventoryCatalog\Model\Cache\ProductSkusByIdsStorage;
use Magento\InventoryCatalog\Model\Cache\ProductTypesBySkusStorage;

/** Supply the three native InventoryCatalog request caches from one post-write product row. */
class StockIdentity
{
    private const PLUGIN = 'kramkit_activity_stock_type';

    private ?\Closure $lookup = null;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ProductSkusByIdsStorage $skus,
        private readonly ProductIdsBySkusStorage $ids,
        private readonly ProductTypesBySkusStorage $types,
        private readonly PluginListInterface $plugins,
        private readonly \Magento\Framework\ObjectManager\ConfigInterface $config
    ) {
    }

    public function during(int $id, string $sku, \Closure $sync): mixed
    {
        if ($this->lookup !== null) {
            // A nested synchronization cannot consume a pending outer lookup.
            $this->lookup = null;
            return $sync();
        }

        $type = null;
        $this->lookup = function (int $requested) use ($id, $sku, &$type): ?string {
            if ($requested !== $id) {
                return null;
            }
            $db = $this->resource->getConnection();
            if ($db->getTransactionLevel() < 1 || $this->skus->get($id) !== null
                || $this->ids->get($sku) !== null || $this->types->get($sku) !== null
            ) {
                return null;
            }

            // Read at the native type lookup, after persistence and any database-side edits.
            $table = $db->quoteIdentifier($this->resource->getTableName('catalog_product_entity'));
            $row = $db->fetchRow("SELECT sku, type_id FROM {$table} WHERE entity_id = ? FOR UPDATE", [$id]);
            if (!$row || $row['sku'] !== $sku || empty($row['type_id'])) {
                return null;
            }
            $type = (string) $row['type_id'];
            $this->skus->set($id, $sku);
            $this->ids->set($sku, $id);
            $this->types->set($sku, $type);
            return $type;
        };

        try {
            return $sync();
        } finally {
            $this->lookup = null;
            if ($type !== null) {
                $this->release($id, $sku, $type);
            }
        }
    }

    /** Share only the first unmodified native lookup. Preferences and extension chains keep their own implementation. */
    public function aroundExecute(GetProductTypeById $subject, callable $proceed, int $productId): string
    {
        $lookup = $this->lookup;
        if ($lookup === null) {
            return $proceed($productId);
        }
        $this->lookup = null;
        $class = GetProductTypeById::class;
        if (!in_array($subject::class, [$class, $class . '\\Interceptor'], true)
            || $this->plugins->getNext($class, 'execute') !== [DefinitionInterface::LISTENER_AROUND => self::PLUGIN]
            || $this->plugins->getNext($class, 'execute', self::PLUGIN) || !$this->nativeResolvers()
        ) {
            return $proceed($productId);
        }
        return $lookup($productId) ?? $proceed($productId);
    }

    private function nativeResolvers(): bool
    {
        if ($this->skus::class !== ProductSkusByIdsStorage::class || $this->ids::class !== ProductIdsBySkusStorage::class
            || $this->types::class !== ProductTypesBySkusStorage::class
        ) {
            return false;
        }
        foreach ([
            \Magento\InventoryCatalogApi\Model\GetProductIdsBySkusInterface::class =>
                \Magento\InventoryCatalog\Model\GetProductIdsBySkusCache::class,
            \Magento\InventoryCatalogApi\Model\GetProductTypesBySkusInterface::class =>
                \Magento\InventoryCatalog\Model\ResourceModel\GetProductTypesBySkusCache::class,
            \Magento\InventoryCatalogApi\Model\GetSkusByProductIdsInterface::class =>
                \Magento\InventoryCatalog\Model\GetSkusByProductIdsCache::class,
        ] as $contract => $native) {
            if ($this->config->getPreference($contract) !== $native || $this->plugins->getNext($native, 'execute')) {
                return false;
            }
        }
        return true;
    }

    private function release(int $id, string $sku, string $type): void
    {
        if ($this->skus->get($id) === $sku) {
            $this->skus->delete($id);
        }
        if ($this->ids->get($sku) === $id) {
            $this->ids->delete($sku);
        }
        if ($this->types->get($sku) === $type) {
            $this->types->delete($sku);
        }
    }
}
