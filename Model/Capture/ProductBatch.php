<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Capture;

use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config;
use Magento\Framework\App\ResourceConnection;

class ProductBatch
{
    public const FIELDS = ['price', 'special_price', 'status', 'visibility', 'sku'];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $eav
    ) {
    }

    public function byId(array $ids, bool $lock): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id) => $id > 0)));
        sort($ids, SORT_NUMERIC);
        $products = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $products += $this->read($chunk, 'entity_id', $lock);
        }
        return $products;
    }

    public function bySku(array $skus): array
    {
        $skus = array_values(array_unique(array_filter($skus, static fn ($sku) => is_string($sku) && $sku !== '')));
        $products = [];
        foreach (array_chunk($skus, 500) as $chunk) {
            $products += $this->read($chunk, 'sku', false);
        }
        return $products;
    }

    private function read(array $keys, string $keyField, bool $lock): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from(
            $this->resource->getTableName('catalog_product_entity'),
            ['entity_id', 'sku']
        )->where($keyField . ' IN (?)', $keys)->order('entity_id')->forUpdate($lock);
        $products = [];
        foreach ($db->fetchPairs($query) as $id => $sku) {
            $products[(int) $id]['default/0'] = ['sku' => $sku];
        }
        if ($products === []) {
            return [];
        }

        $attributes = ['decimal' => [], 'int' => []];
        foreach (self::FIELDS as $field) {
            if ($field === 'sku') {
                continue;
            }
            $attribute = $this->eav->getAttribute(Product::ENTITY, $field);
            $backend = $attribute->getBackendType();
            if (isset($attributes[$backend]) && $attribute->getId()) {
                $attributes[$backend][(int) $attribute->getId()] = $field;
            }
        }
        foreach ($attributes as $backend => $fields) {
            if ($fields === []) {
                continue;
            }
            $query = $db->select()->from(
                $this->resource->getTableName('catalog_product_entity_' . $backend),
                ['entity_id', 'store_id', 'attribute_id', 'value']
            )->where('entity_id IN (?)', array_keys($products))->where('attribute_id IN (?)', array_keys($fields))
                ->order(['entity_id', 'attribute_id', 'store_id'])->forUpdate($lock);
            foreach ($db->fetchAll($query) as $row) {
                $scope = (int) $row['store_id'] === 0 ? 'default/0' : 'stores/' . (int) $row['store_id'];
                $products[(int) $row['entity_id']][$scope][$fields[(int) $row['attribute_id']]] =
                    $row['value'] === null ? null : (string) $row['value'];
            }
        }
        return $products;
    }
}
