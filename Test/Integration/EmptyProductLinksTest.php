<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Integration;

use KramKit\AdminActivityLog\Plugin\Capture\ProductInventory;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ProductLink\CollectionProvider\LinkedMapProvider;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;

class EmptyProductLinksTest extends TestCase
{
    private const TYPES = ['related' => 1, 'crosssell' => 5, 'upsell' => 4];
    private const KEYS = ['related_products', 'cross_sell_products', 'up_sell_products'];

    public function testOnlyAnEmptyUncachedSetOnTheTrackedProductCanShareOneRead(): void
    {
        if (getenv('KRAMKIT_ACTIVITY_INTEGRATION') !== '1') {
            self::markTestSkipped('Use an isolated Magento integration database.');
        }
        $om = ObjectManager::getInstance();
        $resource = $om->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $provider = $om->get(LinkedMapProvider::class);
        $inventory = $om->get(ProductInventory::class);
        $table = $resource->getTableName('catalog_product_link');
        $db->beginTransaction();
        try {
            $first = $this->createProduct();
            $second = $this->createProduct();
            $this->clearLinks($first);
            $native = $provider->fetchMap([$first], self::TYPES);
            self::assertSame([], $native);
            $this->clearLinks($first);
            $inventory->aroundSave(
                $om->get(ProductResource::class),
                function (Product $product) use ($inventory, $provider, $second, $db, $table): void {
                    $inventory->snapshot($product, true);
                    self::assertTrue($inventory->tracks($product));
                    self::assertFalse($inventory->tracks($second));
                    $profiler = $db->getProfiler();
                    $enabled = $profiler->getEnabled();
                    $profiler->setEnabled(true);
                    $start = $profiler->getTotalNumQueries();
                    try {
                        self::assertSame([], $provider->fetchMap([$product], self::TYPES));
                        self::assertSame(1, $profiler->getTotalNumQueries() - $start);
                    } finally {
                        $profiler->setEnabled($enabled);
                    }
                    foreach (self::KEYS as $key) {
                        self::assertSame([], $product->getData($key));
                    }

                    // Pending in-memory changes take priority, including when the database is empty.
                    $product->setData('related_products', [$second]);
                    $sku = $product->getSku();
                    self::assertSame([$second], $provider->fetchMap([$product], self::TYPES)[$sku]['related']);
                    $this->clearLinks($product);

                    // A later lookup within the very same transaction must see newly persisted links.
                    foreach (self::TYPES as $type) {
                        $db->insert($table, [
                            'product_id' => $product->getId(),
                            'linked_product_id' => $second->getId(),
                            'link_type_id' => $type,
                        ]);
                    }
                    $map = $provider->fetchMap([$product], self::TYPES);
                    foreach (array_keys(self::TYPES) as $name) {
                        self::assertSame($second->getSku(), $map[$sku][$name][0]->getSku());
                    }
                    $this->clearLinks($product);
                    $db->delete($table, ['product_id = ?' => $product->getId()]);
                    self::assertSame([], $provider->fetchMap([$product], self::TYPES));
                },
                $first
            );
            self::assertFalse($inventory->tracks($first));
        } finally {
            $db->rollBack();
        }
    }

    private function createProduct(): Product
    {
        $product = ObjectManager::getInstance()->create(Product::class);
        $sku = 'links-' . bin2hex(random_bytes(6));
        return $product->setTypeId('simple')->setAttributeSetId($product->getDefaultAttributeSetId())
            ->setName('Link check')->setSku($sku)->setUrlKey($sku)->setStoreId(0)->setPrice('29.99')->save();
    }

    private function clearLinks(Product $product): void
    {
        foreach (self::KEYS as $key) {
            $product->unsetData($key);
        }
    }
}
