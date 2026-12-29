<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Integration;

use KramKit\AdminActivityLog\Plugin\Capture\ProductInventory;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Eav\Model\ResourceModel\AttributeLoader;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;

class AttributeCodesTest extends TestCase
{
    public function testNativeIdentityAndLiveMembershipInsideOneProductWrite(): void
    {
        if (getenv('KRAMKIT_ACTIVITY_INTEGRATION') !== '1') {
            self::markTestSkipped('Use the disposable Magento integration database.');
        }

        $om = ObjectManager::getInstance();
        $resource = $om->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $products = $om->get(ProductResource::class);
        $inventory = $om->get(ProductInventory::class);
        $loader = $om->get(AttributeLoader::class);
        $product = $om->create(Product::class);
        $set = (int) $product->getDefaultAttributeSetId();
        $sku = 'set-' . bin2hex(random_bytes(6));
        $db->beginTransaction();
        try {
            $product->setTypeId('simple')->setAttributeSetId($set)->setName('Test set')
                ->setSku($sku)->setUrlKey($sku)->setStoreId(0)->setPrice('21.00')->save();
            $native = $loader->getAttributes(ProductInterface::class, $set);
            self::assertGreaterThan(1, count($native));
            $inventory->aroundSave($products, function (Product $model) use (
                $inventory, $loader, $set, $native, $resource, $db
            ): void {
                $inventory->snapshot($model, true);
                self::assertSame($set, $inventory->activeAttributeSet());
                self::assertSame($native, $loader->getAttributes(ProductInterface::class, $set));
                self::assertSame($native, $loader->getAttributes(ProductInterface::class, (string) $set));
                $removed = $native[0];
                $affected = $db->delete($resource->getTableName('eav_entity_attribute'), [
                    'attribute_set_id = ?' => $set,
                    'attribute_id = ?' => $removed->getId(),
                ]);
                self::assertSame(1, $affected);
                $remaining = $loader->getAttributes(ProductInterface::class, $set);
                self::assertCount(count($native) - 1, $remaining);
                self::assertNotContains($removed, $remaining);
            }, $product);
            self::assertNull($inventory->activeAttributeSet());
        } finally {
            $db->rollBack();
        }
        self::assertSame($native, $loader->getAttributes(ProductInterface::class, $set));
    }
}
