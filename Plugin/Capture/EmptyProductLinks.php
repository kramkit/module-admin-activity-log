<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Capture;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Link;
use Magento\Catalog\Model\ProductLink\CollectionProvider\LinkedMapProvider;
use Magento\Catalog\Model\ResourceModel\Product\Link\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\Link\Product\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Event\ConfigInterface as EventConfig;
use Magento\Framework\Interception\DefinitionInterface;
use Magento\Framework\Interception\PluginListInterface;
use Magento\Framework\ObjectManager\ConfigInterface;

/** Prove all three native link collections empty with a single fresh read during an Admin save. */
class EmptyProductLinks
{
    private const PLUGIN = 'kramkit_activity_empty_links';
    private const TYPES = [
        'related' => Link::LINK_TYPE_RELATED,
        'crosssell' => Link::LINK_TYPE_CROSSSELL,
        'upsell' => Link::LINK_TYPE_UPSELL,
    ];
    private const KEYS = ['cross_sell_products', 'up_sell_products', 'related_products'];

    public function __construct(
        private readonly ProductInventory $inventory,
        private readonly ResourceConnection $resource,
        private readonly MetadataPool $metadata,
        private readonly ConfigInterface $config,
        private readonly PluginListInterface $plugins,
        private readonly EventConfig $events,
        private readonly Link $link
    ) {
    }

    public function aroundFetchMap(
        LinkedMapProvider $subject,
        callable $proceed,
        array $products,
        array $linkTypes
    ): array {
        $product = count($products) === 1 ? reset($products) : null;
        if (!$product instanceof Product || !$this->inventory->tracks($product)
            || $linkTypes !== self::TYPES || !$this->native($subject, $product)
        ) {
            return $proceed($products, $linkTypes);
        }
        foreach (self::KEYS as $key) {
            if ($product->hasData($key)) {
                return $proceed($products, $linkTypes);
            }
        }

        $id = (int) $product->getData('entity_id');
        $db = $this->resource->getConnection();
        if ($id < 1 || $id !== (int) $product->getId() || $db->getTransactionLevel() < 1) {
            return $proceed($products, $linkTypes);
        }

        // The provider reads after any link deletions. Do not reuse the earlier pre-delete count.
        $table = $db->quoteIdentifier($this->resource->getTableName('catalog_product_link'));
        if ($db->fetchOne("SELECT 1 FROM {$table} WHERE product_id = ? LIMIT 1", [$id]) !== false) {
            return $proceed($products, $linkTypes);
        }

        // Match the empty map, final link type and per-product caches of the standard provider.
        $this->link->setLinkTypeId(Link::LINK_TYPE_UPSELL);
        foreach (self::KEYS as $key) {
            $product->setData($key, []);
        }
        return [];
    }

    private function native(LinkedMapProvider $subject, Product $product): bool
    {
        $class = LinkedMapProvider::class;
        if (!in_array($subject::class, [$class, $class . '\Interceptor'], true)
            || !in_array($product::class, [Product::class, Product::class . '\Interceptor'], true)
            || !in_array($this->link::class, [Link::class, Link::class . '\Interceptor'], true)
            || $this->plugins->getNext($class, 'fetchMap') !== [DefinitionInterface::LISTENER_AROUND => self::PLUGIN]
            || $this->plugins->getNext($class, 'fetchMap', self::PLUGIN)
            || $this->metadata->getMetadata(ProductInterface::class)->getLinkField() !== 'entity_id'
        ) {
            return false;
        }
        foreach ([Collection::class, CollectionFactory::class, Link::class] as $type) {
            if (!in_array($this->config->getPreference($type), [$type, $type . '\Interceptor'], true)) {
                return false;
            }
        }
        if ($this->plugins->getNext(CollectionFactory::class, 'create')
            || $this->plugins->getNext(Link::class, 'getAttributes')
            || $this->plugins->getNext(Link::class, 'setData')
        ) {
            return false;
        }
        foreach (['getItems', 'load', 'getData', 'getSelect', 'setLinkModel', 'setIsStrongMode',
            'getLinkModel', 'getLinkAttributes', 'joinAttributes', 'addFieldToFilter', 'getConnection'] as $method
        ) {
            if ($this->plugins->getNext(Collection::class, $method)) {
                return false;
            }
        }
        foreach (['catalog_product_collection_load_before', 'catalog_product_collection_load_after',
            'catalog_product_collection_apply_limitations_after', 'catalog_prepare_price_select',
            'core_collection_abstract_load_before', 'core_collection_abstract_load_after',
            'eav_collection_abstract_load_before', 'eav_collection_abstract_load_after'] as $event
        ) {
            if ($this->events->getObservers($event)) {
                return false;
            }
        }
        return true;
    }
}
